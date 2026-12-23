<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 將通知傳送至 Discord 或 Slack 的 Incoming Webhook、Telegram 的聊天，以及自訂的 Webhook 網址。
 *
 * 網址、Telegram 的 Bot Token、簽章金鑰與各類通知的開關設定於總覽 addon 模組，各對象可同時設定。
 * 「Webhook 網址」僅接受 Discord 與 Slack 的 HTTPS 位址；「自訂 Webhook 網址」為 HTTPS 的網域名稱網址，
 * 內容為 JSON，設定簽章金鑰時附上 HMAC-SHA256 簽章。網址、Bot Token 與簽章金鑰不寫入任何紀錄。
 * 傳送失敗不影響付款、入帳與其他通知。啟用重送時，未送達自訂 Webhook 的通知暫存於狀態紀錄表，由排程重送。
 *
 * @see https://discord.com/developers/docs/resources/webhook#execute-webhook
 * @see https://api.slack.com/messaging/webhooks
 * @see https://core.telegram.org/bots/api#sendmessage
 */
final class Webhook
{
    public const DISCORD = 'discord';
    public const SLACK = 'slack';
    public const TELEGRAM = 'telegram';
    public const CUSTOM = 'custom';

    /** 通知類別，值為總覽 addon 模組的設定名稱。 */
    public const PAYMENT = 'WebhookPayment';
    public const MAIL = 'WebhookMail';
    public const STATEMENT = 'WebhookStatement';
    public const INVOICE = 'WebhookInvoice';

    public const CATEGORIES = [self::PAYMENT, self::MAIL, self::STATEMENT, self::INVOICE];

    public const URL_SETTING = 'WebhookUrl';
    public const TOKEN_SETTING = 'TelegramToken';
    public const CHAT_SETTING = 'TelegramChat';
    public const CUSTOM_URL_SETTING = 'WebhookCustomUrl';
    public const CUSTOM_SECRET_SETTING = 'WebhookCustomSecret';
    public const RETRY_SETTING = 'WebhookCustomRetry';

    /** 自訂 Webhook 的簽章標頭，內容為 sha256= 加上以簽章金鑰對請求內容計算的 HMAC-SHA256（十六進位）。 */
    public const SIGNATURE_HEADER = 'X-Ecpay-Signature';

    /** 自訂 Webhook 的 source 欄位。 */
    public const SOURCE = 'whmcs-ecpay-gateway';

    /** 不屬於任何通知類別的訊息在自訂 Webhook 的 category 欄位。 */
    public const DIGEST = 'digest';
    public const MONTHLY = 'monthly';
    public const TEST = 'test';

    /** 通知類別在自訂 Webhook 的 category 欄位。 */
    private const NAMES = [
        self::PAYMENT => 'payment',
        self::MAIL => 'mail',
        self::STATEMENT => 'statement',
        self::INVOICE => 'invoice',
    ];

    private const SECRET_MIN = 16;
    private const SECRET_MAX = 128;

    /** 每小時傳送的事件通知數量上限，不含每日摘要。 */
    public const MAX_PER_HOUR = 30;

    public const STATE_PREFIX = 'webhook:';

    /** 待重送至自訂 Webhook 的通知在狀態紀錄表中的名稱前綴，以及逾期未更新的紀錄保留的時間（秒）。 */
    public const RETRY_PREFIX = 'webhook-retry:';
    public const RETRY_KEEP_SECONDS = 3 * 86400;

    /** 各次重送與前一次傳送的最短間隔（秒）。全部用盡後不再重送。 */
    private const RETRY_DELAYS = [300, 1800, 7200, 21600, 86400];

    /** 待重送的通知數量上限，以及單次排程重送的數量上限。 */
    private const RETRY_QUEUE_MAX = 50;
    private const RETRY_PER_RUN = 5;

    /** 單則訊息的長度。Discord 的上限為 2,000 字元，Telegram 為 4,096 字元。 */
    private const MAX_LENGTH = 1800;
    private const TELEGRAM_MAX_LENGTH = 3800;
    private const CUSTOM_MAX_LENGTH = 4000;

    /** Discord 的訊息旗標 SUPPRESS_EMBEDS：不產生連結預覽。 */
    private const DISCORD_NO_EMBEDS = 4;

    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 5;

    /** 有兩個或三個傳送對象時各自的逾時，合計不超過 6 秒。 */
    private const SHARED_CONNECT_TIMEOUT = 2;
    private const SHARED_TIMEOUT = 3;
    private const TRIPLE_CONNECT_TIMEOUT = 1;
    private const TRIPLE_TIMEOUT = 2;

    private const DISCORD_HOSTS = ['discord.com', 'discordapp.com', 'ptb.discord.com', 'canary.discord.com'];
    private const SLACK_HOST = 'hooks.slack.com';
    private const TELEGRAM_API = 'https://api.telegram.org/bot';

    /**
     * @param list<array{service: string, url: string, chat: string, secret?: string}> $targets    傳送的對象
     * @param list<string>                                                              $categories 啟用的通知類別
     * @param bool                                                                      $retry      自訂 Webhook 未送達時是否由排程重送
     */
    public function __construct(
        private readonly array $targets,
        private readonly array $categories,
        private readonly HttpClient $http,
        private readonly ?StateStore $state = null,
        private readonly bool $retry = false,
    ) {
    }

    /**
     * 由總覽 addon 模組的設定建立。沒有可用的傳送對象時回傳 null。
     *
     * @param array<string, string> $values
     */
    public static function fromValues(array $values, ?HttpClient $http = null, ?StateStore $state = null): ?self
    {
        $targets = [];

        $url = trim($values[self::URL_SETTING] ?? '');
        $service = self::service($url);
        if ($service !== null) {
            $targets[] = ['service' => $service, 'url' => $url, 'chat' => ''];
        }

        $token = trim($values[self::TOKEN_SETTING] ?? '');
        $chat = trim($values[self::CHAT_SETTING] ?? '');
        if (self::telegram($token, $chat)) {
            $targets[] = ['service' => self::TELEGRAM, 'url' => self::TELEGRAM_API . $token . '/sendMessage', 'chat' => $chat];
        }

        $custom = trim($values[self::CUSTOM_URL_SETTING] ?? '');
        $secret = trim($values[self::CUSTOM_SECRET_SETTING] ?? '');
        if (self::custom($custom) && self::secret($secret)) {
            $targets[] = ['service' => self::CUSTOM, 'url' => $custom, 'chat' => '', 'secret' => $secret];
        }

        if ($targets === []) {
            return null;
        }

        $categories = [];
        foreach (self::CATEGORIES as $category) {
            if (self::flag($values[$category] ?? '')) {
                $categories[] = $category;
            }
        }

        return new self(
            $targets,
            $categories,
            $http ?? match (count($targets)) {
                1 => new CurlHttpClient(self::CONNECT_TIMEOUT, self::TIMEOUT),
                2 => new CurlHttpClient(self::SHARED_CONNECT_TIMEOUT, self::SHARED_TIMEOUT),
                default => new CurlHttpClient(self::TRIPLE_CONNECT_TIMEOUT, self::TRIPLE_TIMEOUT),
            },
            $state,
            self::flag($values[self::RETRY_SETTING] ?? '')
        );
    }

    /** 讀取 WHMCS 儲存的設定。總覽 addon 模組未啟用時回傳 null。 */
    public static function fromWhmcs(): ?self
    {
        try {
            return self::fromValues(Digest::values(), null, StateStore::fromWhmcs());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 網址所屬的服務。不是 Discord 或 Slack 的 Incoming Webhook 網址時回傳 null。
     */
    public static function service(string $url): ?string
    {
        if (strlen($url) > 400 || preg_match('/\A[\x21-\x7E]+\z/', $url) !== 1 || !str_starts_with($url, 'https://')) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        $query = (string) ($parts['query'] ?? '');

        if (in_array($host, self::DISCORD_HOSTS, true)
            && preg_match('#\A/api(?:/v[0-9]{1,2})?/webhooks/[0-9]{5,25}/[0-9A-Za-z_\-]{20,200}\z#', $path) === 1
            && ($query === '' || preg_match('/\Athread_id=[0-9]{5,25}\z/', $query) === 1)
        ) {
            return self::DISCORD;
        }

        if ($host === self::SLACK_HOST
            && $query === ''
            && preg_match('#\A/services/[0-9A-Za-z]{1,20}/[0-9A-Za-z]{1,20}/[0-9A-Za-z]{1,64}\z#', $path) === 1
        ) {
            return self::SLACK;
        }

        return null;
    }

    /**
     * Telegram 的 Bot Token 與 Chat ID 是否皆符合格式。Chat ID 為數字或 @ 開頭的頻道名稱。
     */
    public static function telegram(string $token, string $chat): bool
    {
        return preg_match('/\A[0-9]{5,15}:[0-9A-Za-z_\-]{30,60}\z/', $token) === 1
            && preg_match('/\A(?:-?[0-9]{1,20}|@[A-Za-z][0-9A-Za-z_]{3,31})\z/', $chat) === 1;
    }

    /**
     * 網址是否可作為自訂 Webhook 網址：HTTPS、網域名稱、預設連接埠，不含帳號密碼。
     */
    public static function custom(string $url): bool
    {
        return Heartbeat::valid($url);
    }

    /**
     * 簽章金鑰是否可用：未填寫，或 16 至 128 個可見的 ASCII 字元。
     */
    public static function secret(string $secret): bool
    {
        return $secret === ''
            || preg_match('/\A[\x21-\x7E]{' . self::SECRET_MIN . ',' . self::SECRET_MAX . '}\z/', $secret) === 1;
    }

    /**
     * 已填寫但不符格式、因而不會使用的設定名稱。
     *
     * @param array<string, string> $values
     *
     * @return list<string>
     */
    public static function rejected(array $values): array
    {
        $rejected = [];

        $url = trim($values[self::URL_SETTING] ?? '');
        if ($url !== '' && self::service($url) === null) {
            $rejected[] = self::URL_SETTING;
        }

        $token = trim($values[self::TOKEN_SETTING] ?? '');
        $chat = trim($values[self::CHAT_SETTING] ?? '');
        if (($token !== '' || $chat !== '') && !self::telegram($token, $chat)) {
            $rejected[] = self::TOKEN_SETTING;
        }

        $custom = trim($values[self::CUSTOM_URL_SETTING] ?? '');
        if ($custom !== '' && !(self::custom($custom) && self::secret(trim($values[self::CUSTOM_SECRET_SETTING] ?? '')))) {
            $rejected[] = self::CUSTOM_URL_SETTING;
        }

        return $rejected;
    }

    public function wants(string $category): bool
    {
        return in_array($category, $this->categories, true);
    }

    /**
     * 傳送事件通知。類別未啟用或已達每小時上限時不傳送。
     *
     * @param string $html 通知內容（HTML），轉為純文字後傳送
     *
     * @return bool 是否已傳送
     */
    public function event(string $category, string $subject, string $html, int $now): bool
    {
        if (!$this->wants($category)) {
            return false;
        }

        try {
            if ($this->state !== null) {
                if ($this->state->countSince(self::STATE_PREFIX, $now - 3600) >= self::MAX_PER_HOUR) {
                    return false;
                }
                $this->state->claim(self::STATE_PREFIX . $now . '-' . bin2hex(random_bytes(4)), $now);
            }

            return $this->deliver($subject, $html, self::NAMES[$category] ?? $category, $now);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 以設定的 Webhook 傳送事件通知。未設定 Webhook 或傳送失敗時回傳 false，不拋出例外。
     *
     * @param (\Closure(): ?self)|null $resolver 取得 Webhook 的設定
     */
    public static function push(?\Closure $resolver, string $category, string $subject, string $html, int $now): bool
    {
        try {
            $webhook = $resolver === null ? null : $resolver();

            return $webhook instanceof self && $webhook->event($category, $subject, $html, $now);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 傳送一則訊息至各個對象，不檢查類別與數量上限。
     *
     * @param string   $category 自訂 Webhook 的 category 欄位
     * @param int|null $now      自訂 Webhook 的 timestamp 欄位；未指定時為目前時間
     *
     * @return bool 是否至少有一個對象回覆成功
     */
    public function deliver(string $subject, string $html, string $category = self::DIGEST, ?int $now = null, bool $spare = false): bool
    {
        $now ??= time();
        $sent = $this->dispatch($subject, $html, $category, $now);
        if ($sent['undelivered'] !== null) {
            $this->enqueue($sent['undelivered'], $now, $spare);
        }

        return in_array(true, $sent['results'], true);
    }

    /**
     * 傳送一則訊息至各個對象，不檢查類別與數量上限。
     *
     * @param string   $category 自訂 Webhook 的 category 欄位
     * @param int|null $now      自訂 Webhook 的 timestamp 欄位；未指定時為目前時間
     *
     * @return array<string, bool> 服務名稱 => 是否回覆成功
     */
    public function results(string $subject, string $html, string $category = self::TEST, ?int $now = null): array
    {
        return $this->dispatch($subject, $html, $category, $now ?? time())['results'];
    }

    /**
     * 重送先前未送達自訂 Webhook 的通知，較早的通知優先。
     *
     * 接收端仍未回覆成功時，該則通知延後至下一次重送的時間，其餘留待之後的排程。
     * 重送的次數用盡後刪除該則通知，並記錄於 Activity Log。未啟用重送或未設定自訂 Webhook 時不處理。
     *
     * @return array{sent: int, failed: int, dropped: int}
     */
    public function retry(int $now): array
    {
        $done = ['sent' => 0, 'failed' => 0, 'dropped' => 0];
        $target = $this->customTarget();
        if (!$this->retry || $this->state === null || $target === null) {
            return $done;
        }

        $due = [];
        foreach ($this->state->recent(self::RETRY_PREFIX, self::RETRY_QUEUE_MAX) as $record) {
            $saved = self::queued($record['value']);
            if ($saved === null) {
                $this->state->remove($record['name']);
            } elseif ($saved['next'] <= $now) {
                $due[$record['name']] = $saved;
            }
        }
        ksort($due, SORT_STRING);

        foreach (array_slice($due, 0, self::RETRY_PER_RUN, true) as $name => $saved) {
            $attempt = $saved['tries'] + 1;
            if ($this->sendCustom($target, ['attempt' => $attempt] + $saved, $now)) {
                $this->state->remove($name);
                $done['sent']++;

                continue;
            }

            $delay = self::RETRY_DELAYS[$attempt - 1] ?? null;
            if ($delay === null) {
                $this->state->remove($name);
                $done['dropped']++;
                if (function_exists('logActivity')) {
                    logActivity('ECPay：自訂 Webhook 的通知重送 ' . count(self::RETRY_DELAYS) . ' 次仍未送達，已停止重送（' . $saved['category'] . '）');
                }
            } else {
                $this->state->put($name, self::queueValue($saved, $attempt, $now + $delay), $now);
                $done['failed']++;
            }

            break;
        }

        return $done;
    }

    /**
     * 待重送至自訂 Webhook 的通知數量，以及其中最早一則的發生時間。
     *
     * @return array{count: int, oldest: ?int}
     */
    public static function pending(StateStore $state): array
    {
        $count = 0;
        $oldest = null;
        foreach ($state->recent(self::RETRY_PREFIX, self::RETRY_QUEUE_MAX) as $record) {
            $saved = self::queued($record['value']);
            if ($saved === null) {
                continue;
            }

            $count++;
            $oldest = $oldest === null ? $saved['occurred'] : min($oldest, $saved['occurred']);
        }

        return ['count' => $count, 'oldest' => $oldest];
    }

    /**
     * 傳送一則訊息至各個對象。
     *
     * @return array{results: array<string, bool>, undelivered: array{id: string, category: string, subject: string, text: string, occurred: int, attempt: int}|null}
     *         undelivered 為未送達自訂 Webhook 的訊息
     */
    private function dispatch(string $subject, string $html, string $category, int $now): array
    {
        $text = self::text($html);
        $results = [];
        $undelivered = null;

        foreach ($this->targets as $target) {
            $ok = false;
            try {
                if ($target['service'] === self::CUSTOM) {
                    $message = [
                        'id' => bin2hex(random_bytes(16)),
                        'category' => $category,
                        'subject' => trim((string) preg_replace('/\s+/u', ' ', $subject)),
                        'text' => self::cut($text, self::CUSTOM_MAX_LENGTH),
                        'occurred' => $now,
                        'attempt' => 1,
                    ];
                    $results[self::CUSTOM] = $this->sendCustom($target, $message, $now);
                    if (!$results[self::CUSTOM]) {
                        $undelivered = $message;
                    }

                    continue;
                }

                $response = $this->http->postJson($target['url'], self::payload($target, $subject, $text));
                $ok = $response['status'] >= 200 && $response['status'] < 300;
                if ($ok && $target['service'] === self::TELEGRAM) {
                    $answer = json_decode($response['body'], true);
                    $ok = is_array($answer) && ($answer['ok'] ?? null) === true;
                }
            } catch (\Throwable) {
                // 其餘對象照常傳送
            }
            $results[$target['service']] = $ok;
        }

        return ['results' => $results, 'undelivered' => $undelivered];
    }

    /**
     * 傳送一則訊息至自訂 Webhook。
     *
     * @param array{service: string, url: string, chat: string, secret?: string}                                 $target
     * @param array{id: string, category: string, subject: string, text: string, occurred: int, attempt: int, ...} $message
     *
     * @return bool 是否回覆 2xx
     */
    private function sendCustom(array $target, array $message, int $now): bool
    {
        try {
            $json = json_encode(
                [
                    'source' => self::SOURCE,
                    'id' => $message['id'],
                    'category' => $message['category'],
                    'subject' => $message['subject'],
                    'text' => $message['text'],
                    'timestamp' => $now,
                    'occurred' => $message['occurred'],
                    'attempt' => $message['attempt'],
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
            $secret = $target['secret'] ?? '';
            $response = $this->http->postJson(
                $target['url'],
                $json,
                $secret === '' ? [] : [self::SIGNATURE_HEADER . ': sha256=' . hash_hmac('sha256', $json, $secret)]
            );

            return $response['status'] >= 200 && $response['status'] < 300;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @return array{service: string, url: string, chat: string, secret?: string}|null
     */
    private function customTarget(): ?array
    {
        foreach ($this->targets as $target) {
            if ($target['service'] === self::CUSTOM) {
                return $target;
            }
        }

        return null;
    }

    /**
     * 將未送達自訂 Webhook 的訊息列入待重送。未啟用重送、已達數量上限或為測試訊息時不列入。
     *
     * @param array{id: string, category: string, subject: string, text: string, occurred: int, attempt: int} $message
     */
    private function enqueue(array $message, int $now, bool $spare = false): void
    {
        if (!$this->retry || $this->state === null || $message['category'] === self::TEST) {
            return;
        }

        try {
            // 可延後的訊息僅使用半數的名額，其餘保留給其他通知。
            $max = $spare ? intdiv(self::RETRY_QUEUE_MAX, 2) : self::RETRY_QUEUE_MAX;
            if ($this->state->countSince(self::RETRY_PREFIX, 0) >= $max) {
                return;
            }

            $this->state->put(
                self::RETRY_PREFIX . $message['occurred'] . '-' . substr($message['id'], 0, 12),
                self::queueValue($message, 1, $now + self::RETRY_DELAYS[0]),
                $now
            );
        } catch (\Throwable) {
            // 未能列入時不重送
        }
    }

    /**
     * @param array{id: string, category: string, subject: string, text: string, occurred: int, ...} $message
     * @param int                                                                                 $tries   已傳送的次數
     * @param int                                                                                 $next    下一次重送的最早時間
     */
    private static function queueValue(array $message, int $tries, int $next): string
    {
        return json_encode(
            [
                'id' => $message['id'],
                'category' => $message['category'],
                'subject' => $message['subject'],
                'text' => $message['text'],
                'occurred' => $message['occurred'],
                'tries' => $tries,
                'next' => $next,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * 待重送紀錄的內容。不符格式時回傳 null。
     *
     * @return array{id: string, category: string, subject: string, text: string, occurred: int, tries: int, next: int}|null
     */
    private static function queued(string $value): ?array
    {
        $saved = json_decode($value, true);
        if (!is_array($saved)
            || !is_string($saved['id'] ?? null) || preg_match('/\A[0-9a-f]{32}\z/', $saved['id']) !== 1
            || !is_string($saved['category'] ?? null) || preg_match('/\A[a-z]{1,20}\z/', $saved['category']) !== 1
            || !is_string($saved['subject'] ?? null)
            || !is_string($saved['text'] ?? null)
            || !is_int($saved['occurred'] ?? null)
            || !is_int($saved['tries'] ?? null) || $saved['tries'] < 1
            || !is_int($saved['next'] ?? null)
        ) {
            return null;
        }

        return [
            'id' => $saved['id'],
            'category' => $saved['category'],
            'subject' => $saved['subject'],
            'text' => $saved['text'],
            'occurred' => $saved['occurred'],
            'tries' => $saved['tries'],
            'next' => $saved['next'],
        ];
    }

    /** 將通知信的 HTML 內容轉為純文字：段落、表格的每一列與清單的每一項各一行。 */
    public static function text(string $html): string
    {
        $text = (string) preg_replace('#</t[dh]>\s*<t[dh][^>]*>#i', '：', $html);
        $text = (string) preg_replace('#<li[^>]*>#i', '・', $text);
        $text = (string) preg_replace('#</(?:p|tr|li|ul|ol|table|div|h[1-6])>|<br\s*/?>#i', "\n", $text);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', $text);
        $text = (string) preg_replace('/ ?\n ?/', "\n", $text);
        $text = (string) preg_replace('/\n{2,}/', "\n", $text);

        return trim($text);
    }

    /**
     * @param array{service: string, url: string, chat: string, secret?: string} $target
     */
    private static function payload(array $target, string $subject, string $text): string
    {
        $subject = trim((string) preg_replace('/\s+/u', ' ', $subject));

        if ($target['service'] === self::TELEGRAM) {
            // 未指定 parse_mode，內容以純文字顯示。
            return json_encode(
                [
                    'chat_id' => $target['chat'],
                    'text' => self::cut($subject . "\n" . $text, self::TELEGRAM_MAX_LENGTH),
                    'link_preview_options' => ['is_disabled' => true],
                ],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        if ($target['service'] === self::SLACK) {
            // Slack 以 <…> 表示連結與提及，內容中的 &、<、> 改以字元參照表示。
            $escape = static fn (string $value): string => strtr($value, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
            $message = '*' . $escape(str_replace('*', '', $subject)) . "*\n" . $escape($text);

            return json_encode(
                ['text' => self::cut($message)],
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }

        // 內容中的 Markdown 符號加上反斜線，以原樣顯示。
        // allowed_mentions 為空清單時，內容中的 @everyone、@here 與使用者提及不會通知任何人。
        $escape = static fn (string $value): string => (string) preg_replace('/([\\\\*_~`|\[\]])/', '\\\\$1', $value);

        return json_encode(
            [
                'content' => self::cut('**' . $escape(str_replace('*', '', $subject)) . "**\n" . $escape($text)),
                'allowed_mentions' => ['parse' => []],
                'flags' => self::DISCORD_NO_EMBEDS,
            ],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private static function cut(string $message, int $max = self::MAX_LENGTH): string
    {
        return mb_strlen($message, 'UTF-8') > $max
            ? mb_substr($message, 0, $max - 1, 'UTF-8') . '…'
            : $message;
    }

    private static function flag(string $value): bool
    {
        return in_array(strtolower(trim($value)), ['on', 'yes', '1', 'true'], true);
    }
}
