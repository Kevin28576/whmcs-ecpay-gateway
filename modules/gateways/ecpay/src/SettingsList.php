<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 設定清單：列出各模組的設定，供兩個站台之間比對，例如測試站與正式站。
 *
 * 清單為純文字。特店編號、金鑰與商家檢查碼不列入；密碼欄位、網址、IP 與通知對象僅列出是否已填寫。
 * 比對僅讀取設定並列出差異，不寫入任何資料。貼入的清單為不可信的輸入，僅接受固定格式的內容。
 */
final class SettingsList
{
    public const HEADER = 'ECPay gateway for WHMCS - settings list';

    /** 貼入清單的長度上限（位元組）。 */
    public const MAX_BYTES = 65536;

    /** WHMCS 的付款方式設定於清單中的名稱。 */
    public const VISIBLE = 'whmcs.visible';
    public const CONVERT = 'whmcs.convertto';

    private const MAX_SECTIONS = 40;
    private const MAX_ENTRIES = 100;
    private const MAX_VALUE = 300;

    /** 貼入清單單行的長度上限（位元組），超過者不採用。 */
    private const MAX_LINE = 2048;

    /** 不列入清單的設定：特店編號、金鑰、顯示語言與環境檢查的結果。 */
    private const SKIPPED = ['MerchantID', 'HashKey', 'HashIV', 'CreditCheckCode', AdminText::SETTING, 'EnvironmentCheck'];

    /** 僅列出是否已填寫的設定；密碼欄位亦同。 */
    private const PRESENCE = ['NotifyUrl', 'AllowedIps', Webhook::CHAT_SETTING, self::CONVERT];

    /** 留空與預設值意義不同的文字設定：已儲存為空白時列為空白。 */
    private const BLANKABLE = ['Donees'];

    /** 名稱含下列字樣的文字設定，同樣僅列出是否已填寫。 */
    private const PRESENCE_PATTERN = '/(?:Url|Uri|Token|Secret|Password|Key|Ips?|Chat|Email|Phone|Address)(?![a-z])/';

    private const FLAG = 'flag';
    private const PRESENT = 'present';
    private const OPTION = 'option';
    private const TEXT = 'text';

    /**
     * @param list<array{name: string, title: string, fields: array<string, array<string, mixed>>, values: array<mixed>, options?: array<string, string>}> $sections
     *        已啟用的各模組：設定欄位、已儲存的值，以及以選項文字儲存的 dropdown 設定的選項清單（原文）
     * @param array<string, string> $titles 模組名稱 => 顯示名稱，含未啟用的模組
     */
    public function __construct(
        private readonly array $sections,
        private readonly array $titles = [],
    ) {
    }

    public function export(int $now): string
    {
        $lines = [
            self::HEADER,
            'module: ' . UpdateCheck::VERSION,
            'generated: ' . (new \DateTimeImmutable('@' . $now))
                ->setTimezone(new \DateTimeZone('Asia/Taipei'))
                ->format('Y/m/d H:i') . ' (Asia/Taipei)',
        ];

        foreach ($this->sections as $section) {
            $lines[] = '';
            $lines[] = '[' . $section['name'] . ']';
            foreach (self::entries($section) as $key => $value) {
                $lines[] = rtrim($key . ' = ' . $value);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * 解析貼入的清單。不是設定清單、編碼不符或超過上限時回傳 null。
     *
     * @return array{version: string, sections: array<string, array<string, string>>}|null
     */
    public static function parse(string $text): ?array
    {
        if (strlen($text) > self::MAX_BYTES || !mb_check_encoding($text, 'UTF-8')) {
            return null;
        }

        $started = false;
        $version = '';
        $sections = [];
        $current = null;
        $skipped = false;
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            if (strlen($line) > self::MAX_LINE) {
                if (!$started) {
                    return null;
                }
                if (ltrim($line)[0] === '[') {
                    $current = null;
                    $skipped = true;
                }
                continue;
            }

            $line = self::strip($line);
            if ($line === '') {
                continue;
            }
            if (!$started) {
                if ($line !== self::HEADER) {
                    return null;
                }
                $started = true;
                continue;
            }

            if (preg_match('/\A\[([a-z][a-z0-9_]{0,39})\]\z/', $line, $match) === 1) {
                $current = $match[1];
                $skipped = false;
                if (!isset($sections[$current])) {
                    if (count($sections) >= self::MAX_SECTIONS) {
                        return null;
                    }
                    $sections[$current] = [];
                }
                continue;
            }
            if ($line[0] === '[') {
                // 名稱不合格式的模組及其設定不採用。
                $current = null;
                $skipped = true;
                continue;
            }

            if ($current === null) {
                if ($skipped) {
                    continue;
                }
                if (preg_match('/\Amodule: ([0-9A-Za-z.\-]{1,20})\z/', $line, $match) === 1) {
                    $version = $match[1];
                }
                continue;
            }

            if (preg_match('/\A([A-Za-z][A-Za-z0-9_.]{0,63}) =(?: (.*))?\z/su', $line, $match) === 1
                && (isset($sections[$current][$match[1]]) || count($sections[$current]) < self::MAX_ENTRIES)
            ) {
                $sections[$current][$match[1]] = self::line($match[2] ?? '');
            }
        }

        return $started ? ['version' => $version, 'sections' => $sections] : null;
    }

    /**
     * 與另一站的清單比對。
     *
     * @param array<string, array<string, string>> $theirs parse() 回傳的各模組設定
     *
     * @return list<array{module: string, setting: string, here: string, there: string}> 各項差異，內容為顯示用的文字
     */
    public function compare(array $theirs): array
    {
        $rows = [];
        $mine = [];
        foreach ($this->sections as $section) {
            $name = $section['name'];
            $mine[$name] = true;
            if (!isset($theirs[$name])) {
                $rows[] = self::row($section['title'], AdminText::t('啟用狀態'), AdminText::t('已啟用'), AdminText::t('未啟用'));
                continue;
            }

            $entries = self::entries($section);
            foreach ($entries as $key => $value) {
                $other = $theirs[$name][$key] ?? null;
                if ($other === $value) {
                    continue;
                }

                $field = $section['fields'][$key];
                $label = is_string($field['FriendlyName'] ?? null) && $field['FriendlyName'] !== '' ? $field['FriendlyName'] : $key;
                $rows[] = self::row(
                    $section['title'],
                    $label,
                    self::shown($key, $field, $value),
                    $other === null ? AdminText::t('（無此設定）') : self::shown($key, $field, $other)
                );
            }

            foreach ($theirs[$name] as $key => $other) {
                if (!array_key_exists($key, $entries)) {
                    $rows[] = self::row(
                        $section['title'],
                        (string) $key,
                        AdminText::t('（無此設定）'),
                        $other === '' ? AdminText::t('（空白）') : $other
                    );
                }
            }
        }

        foreach (array_keys($theirs) as $name) {
            if (!isset($mine[$name])) {
                $rows[] = self::row(
                    $this->titles[$name] ?? (string) $name,
                    AdminText::t('啟用狀態'),
                    AdminText::t('未啟用'),
                    AdminText::t('已啟用')
                );
            }
        }

        return $rows;
    }

    /**
     * @return array{module: string, setting: string, here: string, there: string}
     */
    private static function row(string $module, string $setting, string $here, string $there): array
    {
        return ['module' => $module, 'setting' => $setting, 'here' => $here, 'there' => $there];
    }

    /**
     * 模組各項設定於清單中的值。
     *
     * @param array{fields: array<string, array<string, mixed>>, values: array<mixed>, options?: array<string, string>} $section
     *
     * @return array<string, string>
     */
    private static function entries(array $section): array
    {
        $entries = [];
        foreach ($section['fields'] as $key => $field) {
            $key = (string) $key;
            $kind = self::kind($key, $field);
            if ($kind === null) {
                continue;
            }

            $raw = $section['values'][$key] ?? '';
            $raw = is_scalar($raw) ? self::strip((string) $raw) : '';
            $default = is_scalar($field['Default'] ?? null) ? self::strip((string) $field['Default']) : '';

            $entries[$key] = match ($kind) {
                self::FLAG => in_array(strtolower($raw), ['on', 'yes', '1', 'true'], true) ? 'on' : 'off',
                self::PRESENT => $raw === '' ? 'unset' : 'set',
                self::OPTION => self::option($field['Options'] ?? null, $section['options'][$key] ?? null, $raw),
                // 未填寫的文字設定依預設值處理。
                default => self::line(
                    $raw !== '' || (in_array($key, self::BLANKABLE, true) && isset($section['values'][$key])) ? $raw : $default
                ),
            };
        }

        return $entries;
    }

    /**
     * 設定於清單中的呈現方式。不列入清單時回傳 null。
     *
     * @param array<string, mixed> $field
     */
    private static function kind(string $key, array $field): ?string
    {
        $type = is_string($field['Type'] ?? null) ? strtolower($field['Type']) : '';
        if ($type === 'system'
            || in_array($key, self::SKIPPED, true)
            || preg_match('/\A[A-Za-z][A-Za-z0-9_.]{0,63}\z/', $key) !== 1
        ) {
            return null;
        }

        return match (true) {
            $type === 'password', in_array($key, self::PRESENCE, true) => self::PRESENT,
            $type === 'yesno' => self::FLAG,
            $type === 'dropdown' => self::OPTION,
            preg_match(self::PRESENCE_PATTERN, $key) === 1 => self::PRESENT,
            default => self::TEXT,
        };
    }

    /**
     * dropdown 設定於清單中的值：以選項鍵儲存者為選項鍵，以選項文字儲存者為選項的位置。
     * 儲存值不在選項內時為第一個選項。
     *
     * @param mixed       $options 設定欄位的選項
     * @param string|null $source  以選項文字儲存時的選項清單（原文）
     */
    private static function option(mixed $options, ?string $source, string $raw): string
    {
        if (is_array($options)) {
            return array_key_exists($raw, $options) ? $raw : (string) (array_key_first($options) ?? '');
        }

        return (string) (AdminText::optionIndex($source ?? (is_string($options) ? $options : ''), $raw) ?? 0);
    }

    /**
     * 清單中的值於目前後台語言的顯示文字。無法辨識的值照原樣顯示。
     *
     * @param array<string, mixed> $field
     */
    private static function shown(string $key, array $field, string $value): string
    {
        $text = match (self::kind($key, $field)) {
            self::FLAG => ['on' => AdminText::t('開啟'), 'off' => AdminText::t('關閉')][$value] ?? null,
            self::PRESENT => ['set' => AdminText::t('已填寫'), 'unset' => AdminText::t('未填寫')][$value] ?? null,
            self::OPTION => self::optionLabel($field['Options'] ?? null, $value),
            default => null,
        };

        return $text ?? ($value === '' ? AdminText::t('（空白）') : $value);
    }

    private static function optionLabel(mixed $options, string $value): ?string
    {
        if (is_array($options)) {
            return is_string($options[$value] ?? null) ? $options[$value] : null;
        }

        $labels = is_string($options) ? explode(',', $options) : [];

        return preg_match('/\A[0-9]{1,3}\z/', $value) === 1 ? ($labels[(int) $value] ?? null) : null;
    }

    /** 單行的值：控制字元以空白取代，並限制長度。 */
    private static function line(string $value): string
    {
        $value = self::strip((string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value));

        return mb_strlen($value, 'UTF-8') > self::MAX_VALUE
            ? self::strip(mb_substr($value, 0, self::MAX_VALUE, 'UTF-8'))
            : $value;
    }

    /** 去除前後的空白字元（含全形空白）與開頭的位元組順序記號。編碼不是 UTF-8 時為空字串。 */
    private static function strip(string $value): string
    {
        return preg_match('/\A[\s\x{FEFF}]*+(.*\S)/su', $value, $match) === 1 ? $match[1] : '';
    }
}
