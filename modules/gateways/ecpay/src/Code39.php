<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * Code 39 條碼，輸出成 SVG 或 PNG。
 *
 * 綠界的超商條碼通知僅提供三段號碼，條碼圖需自行產生。
 * 帳單頁使用 SVG；信箱服務不顯示 SVG，信件使用 PNG。
 * @see https://developers.ecpay.com.tw/2876/
 */
final class Code39
{
    /** 每個字元 9 個元素（線與空白交錯，由線開始）；n 為窄、w 為寬。 */
    public const PATTERNS = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn',
        '4' => 'nnnwwnnnw', '5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw',
        '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn',
        'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw', 'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw',
        'E' => 'wnnnwwnnn', 'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn',
        'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn', 'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww',
        'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww', 'O' => 'wnnnwnnwn', 'P' => 'nnwnwnnwn',
        'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
        'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw',
        'Y' => 'wwnnwnnnn', 'Z' => 'nwwnwnnnn',
        '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '*' => 'nwnnwnwnn',
        '$' => 'nwnwnwnnn', '/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn', '%' => 'nnnwnwnwn',
    ];

    /** PNG 的窄元素寬度（像素）。 */
    public const PNG_SCALE = 3;

    /** PNG 的高度（像素）。 */
    public const PNG_HEIGHT = 150;

    private const NARROW = 1;
    private const WIDE = 3;
    private const QUIET = 10;
    private const HEIGHT = 50;

    /** 未壓縮的 deflate 區塊可容納的資料長度上限（位元組）。 */
    private const STORED_MAX = 65535;

    public static function isEncodable(string $text): bool
    {
        return preg_match('/\A[0-9A-Z\-. $\/+%]{1,40}\z/', $text) === 1;
    }

    /**
     * PNG 的寬度，以窄元素的寬度為單位，含兩側留白；內容無法編碼時為 0。
     *
     * 右側留白補至偶數個單位，圖片以一半的尺寸顯示時為整數像素。
     */
    public static function units(string $text): int
    {
        if (!self::isEncodable($text)) {
            return 0;
        }
        $width = self::layout($text)['width'];

        return $width + $width % 2;
    }

    /**
     * @return string SVG 標記；內容無法編碼時回傳空字串
     */
    public static function svg(string $text): string
    {
        if (!self::isEncodable($text)) {
            return '';
        }

        $layout = self::layout($text);
        $bars = '';
        foreach ($layout['bars'] as [$x, $width]) {
            $bars .= '<rect x="' . $x . '" y="0" width="' . $width . '" height="' . self::HEIGHT . '"/>';
        }
        $total = $layout['width'];

        return '<svg xmlns="http://www.w3.org/2000/svg" role="img" viewBox="0 0 ' . $total . ' ' . self::HEIGHT . '"'
            . ' width="' . ($total * 2) . '" height="' . (self::HEIGHT * 2) . '"'
            . ' style="max-width:100%;height:auto;background:#fff" shape-rendering="crispEdges" fill="#000">'
            . $bars . '</svg>';
    }

    /**
     * 1 位元灰階的 PNG，白底黑線。
     *
     * 不依賴 GD。有 zlib 擴充時壓縮影像資料，否則以未壓縮的 deflate 區塊輸出。
     *
     * @param bool $compress 為 false 時不使用 zlib 擴充
     *
     * @return string PNG 檔案內容；內容無法編碼時回傳空字串
     */
    public static function png(string $text, bool $compress = true): string
    {
        if (!self::isEncodable($text)) {
            return '';
        }

        $layout = self::layout($text);
        $width = self::units($text) * self::PNG_SCALE;

        // 位元值 1 為白、0 為黑；每列補滿至位元組邊界。
        $bits = str_repeat('1', (int) (ceil($width / 8) * 8));
        foreach ($layout['bars'] as [$x, $barWidth]) {
            $length = $barWidth * self::PNG_SCALE;
            $bits = substr_replace($bits, str_repeat('0', $length), $x * self::PNG_SCALE, $length);
        }

        // 每列開頭為濾波方式（0：無）。
        $row = "\0";
        foreach (str_split($bits, 8) as $byte) {
            $row .= chr((int) bindec($byte));
        }
        $raw = str_repeat($row, self::PNG_HEIGHT);

        $data = $compress && function_exists('gzcompress') ? gzcompress($raw, 9) : false;
        if ($data === false) {
            $data = self::stored($raw);
        }

        return "\x89PNG\r\n\x1a\n"
            . self::chunk('IHDR', pack('NNCCCCC', $width, self::PNG_HEIGHT, 1, 0, 0, 0, 0))
            . self::chunk('IDAT', $data)
            . self::chunk('IEND', '');
    }

    /**
     * 各線條的位置與寬度，以及含兩側留白的總寬度，單位為窄元素的寬度。
     *
     * @return array{bars: list<array{int, int}>, width: int}
     */
    private static function layout(string $text): array
    {
        $x = self::QUIET;
        $bars = [];
        foreach (str_split('*' . $text . '*') as $char) {
            foreach (str_split(self::PATTERNS[$char]) as $index => $element) {
                $width = $element === 'w' ? self::WIDE : self::NARROW;
                if ($index % 2 === 0) {
                    $bars[] = [$x, $width];
                }
                $x += $width;
            }
            // 字元間隔：一個窄空白
            $x += self::NARROW;
        }

        return ['bars' => $bars, 'width' => $x - self::NARROW + self::QUIET];
    }

    private static function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
    }

    /**
     * 以未壓縮的 deflate 區塊組成 zlib 資料流。
     */
    private static function stored(string $raw): string
    {
        $blocks = str_split($raw, self::STORED_MAX);
        $last = count($blocks) - 1;

        $stream = "\x78\x01";
        foreach ($blocks as $index => $block) {
            $length = strlen($block);
            $stream .= chr($index === $last ? 1 : 0) . pack('vv', $length, $length ^ 0xFFFF) . $block;
        }

        return $stream . hash('adler32', $raw, true);
    }
}
