<?php

declare(strict_types=1);

namespace WhmcsEcpay;

use PDO;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 診斷報告：供回報問題時附上的環境、設定狀態、資料表摘要與資料表結構的檢查結果。
 *
 * 內容為純文字，欄位名稱固定為英文。不含特店編號、金鑰、網址、IP、交易編號與客戶資料；
 * 這類設定僅列出是否已填寫。
 */
final class Diagnostics
{
    private const EXTENSIONS = ['curl', 'openssl', 'mbstring', 'json', 'pdo_mysql'];

    /**
     * 各資料表應有的欄位、索引與定序；不限定定序時為 null。
     * 特店交易編號與狀態名稱區分大小寫，所在的資料表應為二進位定序。
     */
    private const SCHEMA = [
        TradeStore::TABLE => [TradeStore::COLUMNS, TradeStore::INDEXES, 'utf8mb4_bin'],
        StateStore::TABLE => [StateStore::COLUMNS, StateStore::INDEXES, 'utf8mb4_bin'],
        Invoice\Store::TABLE => [Invoice\Store::COLUMNS, Invoice\Store::INDEXES, null],
        Invoice\Store::ALLOWANCE_TABLE => [Invoice\Store::ALLOWANCE_COLUMNS, Invoice\Store::ALLOWANCE_INDEXES, null],
        Invoice\Choices::TABLE => [Invoice\Choices::COLUMNS, Invoice\Choices::INDEXES, null],
    ];

    /**
     * @param \Closure(string): ?Settings $settings 依模組名稱取得設定；未啟用時回傳 null
     * @param array<string, string>      $overview 總覽 addon 模組的設定；未啟用時為空陣列
     * @param string                     $root     WHMCS 安裝目錄
     */
    public function __construct(
        private readonly PDO $pdo,
        private readonly StateStore $state,
        private readonly \Closure $settings,
        private readonly array $overview,
        private readonly string $root,
    ) {
    }

    public function report(int $now): string
    {
        $lines = [
            'ECPay gateway for WHMCS - diagnostic report',
            'generated: ' . self::time($now) . ' (Asia/Taipei)',
            'module: ' . UpdateCheck::VERSION,
            'php: ' . PHP_VERSION . ' (' . PHP_SAPI . ', ' . (PHP_INT_SIZE * 8) . '-bit)',
            'extensions: ' . implode(' ', array_map(
                static fn (string $name): string => $name . '=' . self::flag(extension_loaded($name)),
                self::EXTENSIONS
            )),
            'whmcs: ' . $this->whmcsVersion(),
            'database: ' . $this->database(),
            'hook file: ' . self::flag(is_file($this->root . Environment::HOOK_PATH)),
            '',
            '[gateways]',
        ];

        $merchants = [];
        $active = 0;
        foreach (PaymentMethod::cases() as $method) {
            try {
                $settings = ($this->settings)($method->module());
            } catch (\Throwable) {
                $settings = null;
            }
            if ($settings === null) {
                continue;
            }

            $active++;
            if ($settings->merchantId !== '') {
                $merchants[$settings->merchantId] = true;
            }
            $lines[] = $method->module() . ': ' . implode(' ', $this->gateway($method, $settings));
        }
        if ($active === 0) {
            $lines[] = 'none active';
        }
        $lines[] = 'distinct merchants: ' . count($merchants);

        $lines[] = '';
        $lines[] = '[overview addon]';
        array_push($lines, ...$this->overview());

        $lines[] = '';
        $lines[] = '[invoice addon]';
        array_push($lines, ...$this->invoice());

        $lines[] = '';
        $lines[] = '[state]';
        array_push($lines, ...$this->state($now));

        $lines[] = '';
        $lines[] = '[tables]';
        $lines[] = TradeStore::TABLE . ': ' . $this->counts(TradeStore::TABLE, 'status');
        $lines[] = StateStore::TABLE . ': ' . $this->counts(StateStore::TABLE, null);
        $lines[] = Invoice\Store::TABLE . ': ' . $this->counts(Invoice\Store::TABLE, 'status');
        $lines[] = Invoice\Store::ALLOWANCE_TABLE . ': ' . $this->counts(Invoice\Store::ALLOWANCE_TABLE, null);

        $lines[] = '';
        $lines[] = '[schema]';
        foreach (self::SCHEMA as $table => [$columns, $indexes, $collation]) {
            $lines[] = $table . ': ' . $this->schema($table, $columns, $indexes, $collation);
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @return list<string>
     */
    private function gateway(PaymentMethod $method, Settings $settings): array
    {
        $missing = 0;
        foreach (Gateway::notifyPaths($method) as $path) {
            if (!is_file($this->root . $path)) {
                $missing++;
            }
        }

        return [
            'test=' . self::flag($settings->testMode),
            'configured=' . self::flag($settings->isConfigured()),
            'callback_files=' . ($missing === 0 ? 'ok' : 'missing:' . $missing),
            'notify_url=' . ($settings->notifyBaseUrl === '' ? 'default' : 'custom'),
            'allowed_ips=' . ($settings->allowedIps === '' ? 'default' : 'custom'),
            'auto_query=' . self::flag($settings->autoQuery),
            'info_email=' . self::flag($settings->infoEmail),
            'remind_hours=' . $settings->remindHours,
            'expired_email=' . self::flag($settings->expiredEmail),
            'admin_alert=' . self::flag($settings->adminAlert),
            'mail_alert=' . self::flag($settings->mailAlert),
            'daily_statement=' . self::flag($settings->dailyStatement),
            'funding_statement=' . self::flag($settings->fundingStatement),
            'statement_alert=' . self::flag($settings->statementAlert),
            'keep_months=' . $settings->keepMonths,
        ];
    }

    /**
     * @return list<string>
     */
    private function overview(): array
    {
        if ($this->overview === []) {
            return ['enabled: no'];
        }

        $values = $this->overview;
        $url = trim($values[Webhook::URL_SETTING] ?? '');
        $token = trim($values[Webhook::TOKEN_SETTING] ?? '');
        $chat = trim($values[Webhook::CHAT_SETTING] ?? '');
        $heartbeat = trim($values[Heartbeat::URL_SETTING] ?? '');
        $custom = trim($values[Webhook::CUSTOM_URL_SETTING] ?? '');
        $secret = trim($values[Webhook::CUSTOM_SECRET_SETTING] ?? '');
        $on = static fn (string $name): bool
            => in_array(strtolower(trim($values[$name] ?? '')), ['on', 'yes', '1', 'true'], true);

        $categories = [];
        foreach (Webhook::CATEGORIES as $category) {
            if ($on($category)) {
                $categories[] = $category;
            }
        }

        return [
            'enabled: yes',
            'language: ' . AdminText::locale($values[AdminText::SETTING] ?? ''),
            'digest mail: ' . (Digest::mode($values['Digest'] ?? null) ?: 'off'),
            'webhook: ' . ($url === '' ? 'none' : (Webhook::service($url) ?? 'invalid')),
            'telegram: ' . ($token === '' && $chat === '' ? 'none' : (Webhook::telegram($token, $chat) ? 'set' : 'invalid')),
            'custom webhook: ' . match (true) {
                $custom === '' => 'none',
                !Webhook::custom($custom) || !Webhook::secret($secret) => 'invalid',
                $secret === '' => 'unsigned',
                default => 'signed',
            },
            'custom webhook retry: ' . self::flag($on(Webhook::RETRY_SETTING)),
            'operator roles: ' . (Operators::parse($values[Operators::SETTING] ?? '') === [] ? 'any' : 'restricted'),
            'webhook categories: ' . ($categories === [] ? 'none' : implode(',', $categories)),
            'webhook digest: ' . (Digest::mode($values['WebhookDigest'] ?? null) ?: 'off'),
            'paid webhook: ' . self::flag(MonthlyNotice::enabled($values[PaidNotice::SETTING] ?? null)),
            'paid webhook minimum: ' . (PaidNotice::minAmount($values[PaidNotice::MIN_SETTING] ?? null) > 0 ? 'set' : 'none'),
            'monthly report mail: ' . self::flag(MonthlyNotice::enabled($values[MonthlyNotice::MAIL_SETTING] ?? null)),
            'monthly report webhook: ' . self::flag(MonthlyNotice::enabled($values[MonthlyNotice::WEBHOOK_SETTING] ?? null)),
            'heartbeat: ' . ($heartbeat === '' ? 'none' : (Heartbeat::valid($heartbeat) ? 'set' : 'invalid')),
            'update check: ' . self::flag(UpdateCheck::enabled($values[UpdateCheck::SETTING] ?? null)),
        ];
    }

    /**
     * @return list<string>
     */
    private function invoice(): array
    {
        try {
            $config = Invoice\Config::fromWhmcs($this->pdo);
        } catch (\Throwable) {
            return ['configured: unknown'];
        }

        return [
            'configured: ' . self::flag($config->isConfigured()),
            'test: ' . self::flag($config->testMode),
            'auto issue: ' . self::flag($config->autoIssue),
            'delay days: ' . $config->delayDays,
            'client choice: ' . self::flag($config->clientChoice),
            'choice place: ' . $config->choicePlace,
            'client area: ' . self::flag($config->clientArea),
            'refund action: ' . ($config->refundAction === '' ? 'none' : $config->refundAction),
            'online allowance: ' . self::flag($config->refundOnline),
            'note on invoice: ' . self::flag($config->noteOnInvoice),
            'notify failure: ' . self::flag($config->notifyFailure),
            'notify refund: ' . self::flag($config->notifyRefund),
            'notify tracks: ' . self::flag($config->notifyTracks),
            'operator roles: ' . ($config->operatorRoles === '' || Operators::parse($config->operatorRoles) === [] ? 'any' : 'restricted'),
        ];
    }

    /**
     * @return list<string>
     */
    private function state(int $now): array
    {
        $ran = Heartbeat::lastRun($this->state);
        $beat = Heartbeat::lastBeat($this->state);
        $notified = $this->state->recent(Callback::STATE_PREFIX, 1);
        $reach = ReachCheck::last($this->state, []);

        return [
            'cron last run: ' . ($ran === null ? 'never' : self::time($ran) . ' (' . self::ago($now - $ran) . ')'),
            'heartbeat: ' . ($beat === null ? 'never' : ($beat['ok'] ? 'ok' : 'failed') . ' at ' . self::time($beat['at'])),
            'last notification: ' . ($notified === [] ? 'never' : self::time($notified[0]['updatedAt'])),
            'outbound check: ' . ($reach === null
                ? 'never'
                : 'checked ' . $reach['checked'] . ', failed ' . $reach['failed'] . ' at ' . self::time($reach['at'])),
            'alerts in 24h: ' . $this->state->countSince(Alerts::STATE_PREFIX, $now - 86400),
            'differences in 24h: ' . $this->state->countSince(StatementCheck::STATE_PREFIX, $now - 86400),
            'webhook messages in 1h: ' . $this->state->countSince(Webhook::STATE_PREFIX, $now - 3600),
            'custom webhook queued: ' . Webhook::pending($this->state)['count'],
        ];
    }

    private function whmcsVersion(): string
    {
        try {
            $statement = $this->pdo->prepare('SELECT value FROM tblconfiguration WHERE setting = ? LIMIT 1');
            $statement->execute(['Version']);
            $value = $statement->fetchColumn();
        } catch (\Throwable) {
            return 'unknown';
        }

        return is_string($value) && preg_match('/\A[0-9A-Za-z.\-]{1,30}\z/', $value) === 1 ? $value : 'unknown';
    }

    private function database(): string
    {
        try {
            $driver = (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
            $version = (string) $this->pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        } catch (\Throwable) {
            return 'unknown';
        }

        return $driver . ' ' . substr((string) preg_replace('/[^0-9A-Za-z.\-+~:]/', '', $version), 0, 60);
    }

    /**
     * 資料表的筆數；指定欄位時另列出各個值的筆數。資料表不存在時為 missing。
     */
    private function counts(string $table, ?string $column): string
    {
        try {
            if ($column === null) {
                return 'total ' . (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
            }

            $rows = $this->pdo
                ->query('SELECT ' . $column . ' AS name, COUNT(*) AS total FROM ' . $table . ' GROUP BY ' . $column . ' ORDER BY ' . $column)
                ->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return 'missing';
        }

        $total = 0;
        $parts = [];
        foreach ($rows as $row) {
            $total += (int) $row['total'];
            $parts[] = preg_replace('/[^0-9A-Za-z_\-]/', '', (string) $row['name']) . '=' . (int) $row['total'];
        }

        return 'total ' . $total . ($parts === [] ? '' : ' (' . implode(' ', $parts) . ')');
    }

    /**
     * 資料表的結構：欄位是否齊全；MySQL 與 MariaDB 另列出索引是否齊全與資料表的定序。
     * 資料表不存在時為 missing。僅讀取，不變更資料表。
     *
     * @param list<string> $columns   應有的欄位
     * @param list<string> $indexes   應有的索引
     * @param string|null  $collation 應有的定序；不限定時為 null
     */
    private function schema(string $table, array $columns, array $indexes, ?string $collation): string
    {
        if (!$this->selectable($table, ['COUNT(*)'])) {
            return 'missing';
        }

        $missing = [];
        if (!$this->selectable($table, $columns)) {
            foreach ($columns as $column) {
                if (!$this->selectable($table, [$column])) {
                    $missing[] = $column;
                }
            }
        }
        $parts = ['columns=' . ($missing === [] ? 'ok' : 'missing:' . implode(',', $missing))];

        try {
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        } catch (\Throwable) {
            $mysql = false;
        }
        if (!$mysql) {
            return $parts[0];
        }

        try {
            $found = [];
            foreach ($this->pdo->query('SHOW INDEX FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $found[(string) (array_change_key_case($row, CASE_LOWER)['key_name'] ?? '')] = true;
            }
            $absent = array_values(array_filter($indexes, static fn (string $index): bool => !isset($found[$index])));
            $parts[] = 'indexes=' . ($absent === [] ? 'ok' : 'missing:' . implode(',', $absent));
        } catch (\Throwable) {
            $parts[] = 'indexes=unknown';
        }

        try {
            $statement = $this->pdo->prepare(
                'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?'
            );
            $statement->execute([$table]);
            $actual = $statement->fetchColumn();
            $statement->closeCursor();
        } catch (\Throwable) {
            $actual = null;
        }
        $actual = is_string($actual) && preg_match('/\A[0-9A-Za-z_]{1,64}\z/', $actual) === 1 ? $actual : 'unknown';
        $parts[] = 'collation=' . $actual
            . ($collation === null || $actual === $collation || $actual === 'unknown' ? '' : ' (expected ' . $collation . ')');

        return implode(' ', $parts);
    }

    /**
     * 資料表是否可查詢所列的欄位。不讀取任何資料列。
     *
     * @param list<string> $columns
     */
    private function selectable(string $table, array $columns): bool
    {
        try {
            $statement = $this->pdo->query('SELECT ' . implode(', ', $columns) . ' FROM ' . $table . ' WHERE 1 = 0');
            if ($statement === false) {
                return false;
            }
            $statement->fetchAll();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function flag(bool $value): string
    {
        return $value ? 'yes' : 'no';
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y-m-d H:i');
    }

    private static function ago(int $seconds): string
    {
        $seconds = max(0, $seconds);

        return match (true) {
            $seconds < 3600 => intdiv($seconds, 60) . ' min ago',
            $seconds < 172800 => intdiv($seconds, 3600) . ' h ago',
            default => intdiv($seconds, 86400) . ' d ago',
        };
    }
}
