<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台畫面的文字。
 *
 * 原文為繁體中文。語言設為英文時，以原文為鍵查表取得英文；查無對應時使用原文。
 * 僅用於設定頁與後台頁面。信件、Gateway Log、Activity Log 與存入資料表的說明固定為繁體中文：
 * 不經此類別、以 zh() 產生，或於產生時以 with(ZH) 取得原文。
 * 存入資料表的說明於後台頁面顯示時，以 shown() 轉為目前語言。
 *
 * @see Text\InvoiceEn 等對照表
 */
final class AdminText
{
    public const ZH = 'zh';
    public const EN = 'en';

    /** 各模組的語言設定鍵。 */
    public const SETTING = 'AdminLanguage';

    /** addon 模組設定頁的選項，依序對應 ZH、EN。 */
    public const OPTIONS = '繁體中文,English';

    private static string $locale = self::ZH;

    /** @var array<string, string>|null */
    private static ?array $map = null;

    /** @var list<array{string, string, string, list<array{int, string}>}>|null */
    private static ?array $patterns = null;

    /** @var array<string, string> */
    private static array $shown = [];

    /** shown() 比對巢狀說明的層數上限。 */
    private const SHOWN_DEPTH = 4;

    /** shown() 轉換單一說明時的比對次數上限；超過時顯示原文。 */
    private const SHOWN_WORK = 300;

    /** 代入的文字為綠界回覆的訊息；shown() 不轉換其代入值。 */
    private const VERBATIM = ['綠界回覆 %1$d：%2$s。', '綠界未接收請求（TransCode %1$d：%2$s）。'];

    /**
     * 代入的文字為管理員輸入的內容，格式為固定文字後接代入值。
     * shown() 僅於代入值為所列的固定用語時轉換，且不將其後的文字視為其他句子。
     *
     * @var array<string, list<string>>
     */
    private const INPUT = ['作廢原因：%s' => [Invoice\RefundHandler::REASON]];

    /** shown() 尚可進行的比對次數。 */
    private static int $work = 0;

    /** 是否正經由 WHMCS 讀取付款方式的設定。 */
    private static bool $reading = false;

    /** 設定值對應的語言；無法辨識時為繁體中文。 */
    public static function locale(mixed $value): string
    {
        $value = is_string($value) ? strtolower(trim($value)) : '';

        return $value === self::EN || $value === 'english' ? self::EN : self::ZH;
    }

    public static function current(): string
    {
        return self::$locale;
    }

    /**
     * 以指定的語言執行，結束後還原。
     *
     * @template T
     *
     * @param \Closure(): T $render
     *
     * @return T
     */
    public static function with(string $locale, \Closure $render): mixed
    {
        $previous = self::$locale;
        self::$locale = $locale === self::EN ? self::EN : self::ZH;

        try {
            return $render();
        } finally {
            self::$locale = $previous;
        }
    }

    /**
     * 取得目前語言的文字。帶有參數時，原文與譯文皆為 sprintf 的格式字串。
     */
    public static function t(string $text, string|int|float ...$args): string
    {
        $format = self::$locale === self::EN ? (self::map()[$text] ?? $text) : $text;

        return $args === [] ? $format : vsprintf($format, $args);
    }

    /**
     * 以原文產生寫入紀錄的說明，不受目前語言影響。帶有參數時為 sprintf 的格式字串。
     * 於後台頁面顯示時以 shown() 轉為目前語言。
     */
    public static function zh(string $text, string|int|float ...$args): string
    {
        return $args === [] ? $text : vsprintf($text, $args);
    }

    /**
     * 以原文寫入紀錄的說明於目前語言的文字。
     *
     * 依對照表的原文比對出代入值，再以譯文重組；說明可由多個句子組成。
     * 無法完整比對時回傳原文。綠界回覆的訊息與管理員輸入的內容維持原樣。
     */
    public static function shown(string $text): string
    {
        if (self::$locale !== self::EN || $text === '') {
            return $text;
        }

        if (!isset(self::$shown[$text])) {
            self::$work = self::SHOWN_WORK;
            $shown = self::translate($text, 0);
            self::$shown[$text] = $shown === null || self::$work < 0 ? $text : $shown;
        }

        return self::$shown[$text];
    }

    /**
     * 內容為所列的固定用語之一時回傳目前語言的文字，否則回傳原內容。
     * 用於管理員可自行輸入、模組亦會填入固定用語的欄位。
     *
     * @param list<string> $phrases
     */
    public static function phrase(string $text, array $phrases): string
    {
        return in_array($text, $phrases, true) ? self::t($text) : $text;
    }

    /**
     * 串接多個句子，略過空字串。英文以空白分隔。
     */
    public static function sentences(string ...$sentences): string
    {
        $sentences = array_filter($sentences, static fn (string $sentence): bool => $sentence !== '');

        return implode(self::$locale === self::EN ? ' ' : '', $sentences);
    }

    /**
     * 以逗號分隔的選項清單（addon 模組的 dropdown）於目前語言的內容。
     */
    public static function options(string $options): string
    {
        return implode(',', array_map(static fn (string $option): string => self::t($option), explode(',', $options)));
    }

    /**
     * 選項於清單中的位置。設定值可為任一語言的選項文字；不在清單內時回傳 null。
     */
    public static function optionIndex(string $options, mixed $value): ?int
    {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);
        foreach (explode(',', $options) as $index => $option) {
            if ($value === $option || $value === (self::map()[$option] ?? $option)) {
                return $index;
            }
        }

        return null;
    }

    /**
     * 將 addon 模組已儲存的 dropdown 設定值改寫為目前語言的選項文字。
     *
     * WHMCS 以選項文字儲存 addon 模組的 dropdown 設定；切換語言後，
     * 設定頁須有相同文字的選項才會選中原本的項目。讀取設定時兩種語言的文字皆可辨識。
     *
     * @param array<string, string> $fields 設定鍵 => 以逗號分隔的選項清單（原文）
     */
    public static function alignOptions(string $module, array $fields): void
    {
        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $rows = $pdo->prepare('SELECT setting, value FROM tbladdonmodules WHERE module = ?');
            $rows->execute([$module]);

            foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $options = $fields[(string) $row['setting']] ?? null;
                $index = $options === null ? null : self::optionIndex($options, $row['value']);
                if ($options === null || $index === null) {
                    continue;
                }

                $text = self::t(explode(',', $options)[$index]);
                if ($text !== (string) $row['value']) {
                    $pdo->prepare('UPDATE tbladdonmodules SET value = ? WHERE module = ? AND setting = ? AND value = ?')
                        ->execute([$text, $module, (string) $row['setting'], (string) $row['value']]);
                }
            }
        } catch (\Throwable) {
            // 無法讀寫設定時維持原狀。
        }
    }

    /**
     * 付款方式模組設定的語言。尚未儲存或無法讀取時為繁體中文。
     *
     * WHMCS 可能以加密形式儲存 tblpaymentgateways 的設定值；資料表中的值無法辨識時，
     * 改由 WHMCS 讀取。尚未儲存此設定的模組（含未啟用者）不經 WHMCS 讀取。
     */
    public static function forGateway(string $module): string
    {
        if (self::$reading) {
            return self::ZH;
        }

        try {
            $row = \WHMCS\Database\Capsule::connection()->getPdo()
                ->prepare('SELECT value FROM tblpaymentgateways WHERE gateway = ? AND setting = ? LIMIT 1');
            $row->execute([$module, self::SETTING]);
            $stored = $row->fetchColumn();
        } catch (\Throwable) {
            return self::ZH;
        }

        $plain = is_string($stored) ? strtolower(trim($stored)) : '';
        if ($plain === '' || $plain === self::ZH || $plain === self::EN) {
            return self::locale($plain);
        }

        return self::locale(self::gatewayVariables($module)[self::SETTING] ?? null);
    }

    /**
     * 經 WHMCS 讀取付款方式的設定。
     *
     * 讀取期間 WHMCS 再次呼叫模組的設定函式時不重複讀取。
     *
     * @return array<string, mixed>|null 無法讀取，或正在讀取時為 null
     */
    public static function gatewayVariables(string $module): ?array
    {
        if (self::$reading || !function_exists('getGatewayVariables')) {
            return null;
        }

        self::$reading = true;
        try {
            $params = getGatewayVariables($module);

            return is_array($params) ? $params : null;
        } catch (\Throwable) {
            return null;
        } finally {
            self::$reading = false;
        }
    }

    /** addon 模組設定的語言。無法讀取時為繁體中文。 */
    public static function forAddon(string $module): string
    {
        return self::stored('SELECT value FROM tbladdonmodules WHERE module = ? AND setting = ? LIMIT 1', $module);
    }

    /** @return array<string, string> */
    public static function map(): array
    {
        return self::$map ??= Text\GatewayEn::MAP + Text\OverviewEn::MAP + Text\InvoiceEn::MAP + Text\InvoiceConfigEn::MAP;
    }

    /**
     * 整段說明的譯文；無法完整比對時為 null。每次比對遞減 $work。
     *
     * @phpstan-impure
     */
    private static function translate(string $text, int $depth): ?string
    {
        if ($depth > self::SHOWN_DEPTH) {
            return null;
        }

        foreach (self::INPUT as $source => $phrases) {
            $prefix = (string) strstr($source, '%s', true);
            if (str_starts_with($text, $prefix)) {
                return sprintf(self::map()[$source], self::phrase(substr($text, strlen($prefix)), $phrases));
            }
        }

        // 多個句子：於句號處切分，前後兩段皆可比對時採用。結尾不是句號或括號的文字不視為多個句子。
        $offset = str_ends_with($text, '。') || str_ends_with($text, '）') ? 0 : strlen($text);
        while (($at = strpos($text, '。', $offset)) !== false && $at + strlen('。') < strlen($text)) {
            $offset = $at + strlen('。');
            $head = self::match(substr($text, 0, $offset), $depth);
            $tail = $head === null ? null : self::translate(substr($text, $offset), $depth + 1);
            if ($head !== null && $tail !== null) {
                return $head . ' ' . $tail;
            }
        }

        return self::match($text, $depth);
    }

    /**
     * 以單一原文比對的譯文；代入值為其他說明時一併轉換。
     */
    private static function match(string $text, int $depth): ?string
    {
        if (--self::$work < 0) {
            return null;
        }

        foreach (self::patterns() as [$prefix, $pattern, $source, $slots]) {
            if (($prefix !== '' && !str_starts_with($text, $prefix)) || preg_match($pattern, $text, $found) !== 1) {
                continue;
            }

            $verbatim = in_array($source, self::VERBATIM, true);
            $args = [];
            foreach ($slots as $group => [$index, $type]) {
                $value = $found[$group + 1];
                $args[$index] = match (true) {
                    $type === 'd' => (int) $value,
                    $verbatim => $value,
                    default => self::part($value, $depth + 1),
                };
            }
            ksort($args);

            if ($slots === []) {
                return self::map()[$source];
            }

            try {
                return vsprintf(self::map()[$source], array_values($args));
            } catch (\ValueError) {
                continue;
            }
        }

        return null;
    }

    /**
     * 代入值的譯文。嵌入其他句子的說明已移除句號，補回後比對。
     */
    private static function part(string $value, int $depth): string
    {
        $shown = self::translate($value, $depth);
        if ($shown === null && !str_ends_with($value, '。')) {
            $shown = self::translate($value . '。', $depth);
            $shown = $shown === null ? null : (string) preg_replace('/\.\z/', '', $shown);
        }

        return $shown ?? $value;
    }

    /**
     * 對照表各原文的比對樣式，文字較多者優先。
     *
     * 原文至少含兩個漢字才列入，避免僅由代入值與標點組成的格式比對到任意內容。
     *
     * @return list<array{string, string, string, list<array{int, string}>}> 開頭的固定文字、樣式、原文、各代入值的位置與型別
     */
    private static function patterns(): array
    {
        if (self::$patterns !== null) {
            return self::$patterns;
        }

        $patterns = [];
        foreach (array_keys(self::map()) as $source) {
            $source = (string) $source;
            $pattern = '';
            $literal = '';
            $prefix = null;
            $slots = [];
            foreach (preg_split('/(%(?:\d+\$)?[sd]|%%)/', $source, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [] as $i => $piece) {
                if ($i % 2 === 0 || $piece === '%%') {
                    $piece = $piece === '%%' ? '%' : $piece;
                    $prefix ??= $piece;
                    $pattern .= preg_quote($piece, '/');
                    $literal .= $piece;
                    continue;
                }

                $type = substr($piece, -1);
                $slots[] = [strlen($piece) > 2 ? (int) substr($piece, 1, -2) - 1 : count($slots), $type];
                $pattern .= $type === 'd' ? '(\d+)' : '(.+)';
            }

            if (preg_match_all('/\p{Han}/u', $literal) >= 2) {
                $patterns[] = [strlen($literal), (string) $prefix, '/\A' . $pattern . '\z/us', $source, $slots];
            }
        }

        usort($patterns, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return self::$patterns = array_map(static fn (array $row): array => array_slice($row, 1), $patterns);
    }

    private static function stored(string $sql, string $module): string
    {
        try {
            $row = \WHMCS\Database\Capsule::connection()->getPdo()->prepare($sql);
            $row->execute([$module, self::SETTING]);

            return self::locale($row->fetchColumn());
        } catch (\Throwable) {
            return self::ZH;
        }
    }
}
