<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * ATM、超商代碼、超商條碼的繳費資訊：格式檢查、帳單頁顯示與通知信內容。
 *
 * @see https://developers.ecpay.com.tw/2881/
 */
final class PaymentInfo
{
    /** 三段式條碼每一段的格式（Code 39 可表示的字元）。 */
    public const BARCODE_PATTERN = '/\A[0-9A-Z\-.$\/+%]{1,20}\z/';

    /** 無卡分期送出申請後，帳單頁顯示審核提示的時間（秒）。 */
    private const BNPL_REVIEW_SECONDS = 7 * 86400;

    /**
     * 從已通過驗證的取號通知取出繳費資訊；格式不符時拒收。
     *
     * @param array<string, string> $post
     *
     * @return array{data: array<string, string>, expireAt: int}|null
     */
    public static function fromNotification(PaymentMethod $method, array $post, int $now): ?array
    {
        if ($method === PaymentMethod::Bnpl) {
            // 無卡分期的申請結果沒有繳費資訊與期限，僅記錄期數。
            // https://developers.ecpay.com.tw/37517/
            $data = [];
            if (preg_match('/\A[0-9]{1,2}\z/', $post['BNPLInstallment'] ?? '') === 1) {
                $data['BNPLInstallment'] = $post['BNPLInstallment'];
            }

            return ['data' => $data, 'expireAt' => $now + self::BNPL_REVIEW_SECONDS];
        }

        $expireAt = self::parseExpire($post['ExpireDate'] ?? '');
        if ($expireAt === null) {
            return null;
        }

        $data = match ($method) {
            PaymentMethod::Atm => self::pick($post, [
                'BankCode' => '/\A[0-9]{3}\z/',
                'vAccount' => '/\A[0-9]{6,16}\z/',
            ]),
            PaymentMethod::Cvs => self::pick($post, [
                'PaymentNo' => '/\A[0-9A-Za-z]{4,14}\z/',
            ]),
            PaymentMethod::Barcode => self::pick($post, [
                'Barcode1' => self::BARCODE_PATTERN,
                'Barcode2' => self::BARCODE_PATTERN,
                'Barcode3' => self::BARCODE_PATTERN,
            ]),
            default => null,
        };

        return $data === null ? null : ['data' => $data, 'expireAt' => $expireAt];
    }

    /**
     * 將繳費期限轉為時間戳（臺灣時間）。
     * ATM 僅有日期（yyyy/MM/dd），以當日 23:59:59 計；超商含時分秒。
     */
    public static function parseExpire(string $value): ?int
    {
        $pattern = '#\A(\d{4})/(\d{2})/(\d{2})(?: (\d{2}):(\d{2}):(\d{2}))?\z#';
        if (preg_match($pattern, $value, $m) !== 1) {
            return null;
        }
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return null;
        }

        $hasTime = isset($m[4]);
        $hour = $hasTime ? (int) $m[4] : 23;
        $minute = $hasTime ? (int) $m[5] : 59;
        $second = $hasTime ? (int) $m[6] : 59;
        if ($hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        return (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Taipei')))
            ->setDate((int) $m[1], (int) $m[2], (int) $m[3])
            ->setTime($hour, $minute, $second)
            ->getTimestamp();
    }

    /**
     * @param array<string, string> $data
     */
    public static function render(PaymentMethod $method, array $data, int $amount, int $expireAt, string $locale): string
    {
        $t = static fn (string $key, array $vars = []): string => Checkout::e(Lang::get($locale, $key, $vars));
        $row = static fn (string $label, string $value): string
            => '<p><strong>' . $label . '</strong><br><code style="font-size:1.15em">' . Checkout::e($value) . '</code></p>';

        $rows = '';
        switch ($method) {
            case PaymentMethod::Atm:
                $rows .= $row($t('bank_code'), $data['BankCode'] ?? '');
                $rows .= $row($t('account'), trim(chunk_split($data['vAccount'] ?? '', 4, ' ')));
                break;

            case PaymentMethod::Cvs:
                $rows .= $row($t('payment_no'), $data['PaymentNo'] ?? '');
                break;

            case PaymentMethod::Barcode:
                foreach ([1, 2, 3] as $n) {
                    $code = $data['Barcode' . $n] ?? '';
                    $rows .= '<p><strong>' . $t('barcode', ['n' => $n]) . '</strong><br>'
                        . Code39::svg($code)
                        . '<br><code>' . Checkout::e($code) . '</code></p>';
                }
                break;

            default:
                return '';
        }

        $deadline = (new \DateTimeImmutable('@' . $expireAt))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');

        $html = '<div class="alert alert-info text-left ecpay-payment-info" style="text-align:left">';
        $html .= '<p><strong>' . $t('info_title_' . $method->value) . '</strong></p>';
        $html .= $rows;
        $html .= $row($t('amount'), 'NT$ ' . number_format($amount));
        $html .= $row($t('deadline'), $deadline . Lang::get($locale, 'deadline_tz'));
        if ($method === PaymentMethod::Barcode) {
            $html .= '<p><button type="button" class="btn btn-default btn-sm" onclick="window.print()">'
                . $t('print') . '</button></p>';
        }
        $html .= '</div>';

        return $html;
    }

    /**
     * 超商代碼轉出的三段式條碼，供客戶於超商櫃檯出示。
     *
     * @param array<string, string> $codes Barcode1～3
     * @param int $validUntil 條碼的有效時間
     */
    public static function renderCvsBarcodes(array $codes, int $validUntil, string $locale): string
    {
        $t = static fn (string $key, array $vars = []): string => Checkout::e(Lang::get($locale, $key, $vars));

        $time = (new \DateTimeImmutable('@' . $validUntil))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('H:i');

        $html = '<div class="alert alert-info text-left ecpay-payment-info" style="text-align:left">';
        $html .= '<p><strong>' . $t('cvs_barcode_title') . '</strong></p>';
        foreach ([1, 2, 3] as $n) {
            $code = $codes['Barcode' . $n] ?? '';
            $html .= '<p><strong>' . $t('barcode', ['n' => $n]) . '</strong><br>'
                . Code39::svg($code)
                . '<br><code>' . Checkout::e($code) . '</code></p>';
        }
        $html .= '<p>' . $t('cvs_barcode_valid', ['time' => $time]) . '</p>';
        $html .= '</div>';

        return $html;
    }

    /**
     * 取號後寄給客戶的信件內容；$reminder 為 true 時為繳費期限提醒。
     *
     * @param array<string, string> $data
     *
     * @return array{subject: string, html: string}|null 此付款方式沒有繳費資訊時回傳 null
     */
    public static function mail(
        PaymentMethod $kind,
        array $data,
        int $invoiceId,
        int $amount,
        int $expireAt,
        string $locale,
        string $invoiceUrl = '',
        bool $reminder = false
    ): ?array {
        if (!$kind->hasPaymentInfo()) {
            return null;
        }

        $t = static fn (string $key, array $vars = []): string => Checkout::e(Lang::get($locale, $key, $vars));
        $row = static fn (string $label, string $value): string
            => '<p>' . $label . '<br><strong>' . Checkout::e($value) . '</strong></p>';

        $rows = match ($kind) {
            PaymentMethod::Atm => $row($t('bank_code'), $data['BankCode'] ?? '')
                . $row($t('account'), trim(chunk_split($data['vAccount'] ?? '', 4, ' '))),
            PaymentMethod::Cvs => $row($t('payment_no'), $data['PaymentNo'] ?? ''),
            default => $row($t('barcode', ['n' => 1]), $data['Barcode1'] ?? '')
                . $row($t('barcode', ['n' => 2]), $data['Barcode2'] ?? '')
                . $row($t('barcode', ['n' => 3]), $data['Barcode3'] ?? ''),
        };

        $deadline = (new \DateTimeImmutable('@' . $expireAt))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');

        $html = '<p>' . $t($reminder ? 'remind_intro' : 'mail_intro', ['invoice' => $invoiceId]) . '</p>';
        $html .= '<p>' . $t('info_title_' . $kind->value) . '</p>';
        $html .= $rows;
        $html .= $row($t('amount'), 'NT$ ' . number_format($amount));
        $html .= $row($t('deadline'), $deadline . Lang::get($locale, 'deadline_tz'));
        if ($kind === PaymentMethod::Barcode) {
            $html .= '<p>' . $t('mail_barcode_note') . '</p>';
        }
        if ($invoiceUrl !== '') {
            $html .= '<p>' . $t('mail_invoice_link') . '<br><a href="' . Checkout::e($invoiceUrl) . '">'
                . Checkout::e($invoiceUrl) . '</a></p>';
        }
        $html .= '<p>' . $t('mail_paid_note') . '</p>';

        return [
            'subject' => Lang::get($locale, $reminder ? 'remind_subject' : 'mail_subject', ['invoice' => $invoiceId]),
            'html' => $html,
        ];
    }

    /**
     * 依客戶的語系與模組設定的系統網址產生信件內容。
     *
     * @param array<string, string> $data
     *
     * @return array{subject: string, html: string}|null
     */
    public static function mailFor(
        Settings $settings,
        TradeStore $store,
        PaymentMethod $kind,
        array $data,
        int $invoiceId,
        int $amount,
        int $expireAt,
        int $clientId,
        bool $reminder = false
    ): ?array {
        $clientLanguage = $store->clientLanguage($clientId);
        $locale = Lang::locale($clientLanguage !== '' ? $clientLanguage : Lang::whmcsLanguage([]));
        $invoiceUrl = Checkout::notifyUrl($settings->systemUrl, '/viewinvoice.php');

        return self::mail(
            $kind,
            $data,
            $invoiceId,
            $amount,
            $expireAt,
            $locale,
            $invoiceUrl === null ? '' : $invoiceUrl . '?id=' . $invoiceId,
            $reminder
        );
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $rules 欄位名稱 => 正規表示式
     *
     * @return array<string, string>|null
     */
    private static function pick(array $post, array $rules): ?array
    {
        $data = [];
        foreach ($rules as $field => $pattern) {
            $value = $post[$field] ?? '';
            if (preg_match($pattern, $value) !== 1) {
                return null;
            }
            $data[$field] = $value;
        }

        return $data;
    }
}
