<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 各模組檔、通知檔與排程 hook 的進入點。
 *
 * PHP 版本不足時回傳說明，不載入模組的其餘程式。
 * 本檔、bootstrap.php、各模組檔與通知檔須維持 PHP 7.2 可解析的語法。
 */
final class Entry
{
    /** 本模組需要的最低 PHP 版本（PHP_VERSION_ID 格式）。 */
    const MIN_PHP_VERSION_ID = 80100;
    const MIN_PHP_VERSION = '8.1';

    public static function supported(): bool
    {
        return \PHP_VERSION_ID >= self::MIN_PHP_VERSION_ID;
    }

    /**
     * @return array<string, string>
     */
    public static function metaData(string $module): array
    {
        if (!self::supported()) {
            return [
                'DisplayName' => self::fallbackName($module),
                'APIVersion' => '1.1',
            ];
        }

        return Gateway::metaData(PaymentMethod::fromModule($module));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function config(string $module): array
    {
        if (!self::supported()) {
            return [
                'FriendlyName' => [
                    'Type' => 'System',
                    'Value' => self::fallbackName($module),
                ],
                'PhpVersion' => [
                    'FriendlyName' => '系統需求',
                    'Type' => 'dropdown',
                    'Options' => [
                        'unsupported' => self::requirement(),
                    ],
                    'Description' => '目前的 PHP 版本無法使用本模組。',
                ],
            ];
        }

        return Gateway::config(PaymentMethod::fromModule($module));
    }

    /**
     * @param mixed $params
     */
    public static function link(string $module, $params): string
    {
        if (!self::supported()) {
            return '<div class="alert alert-warning">目前無法使用此付款方式，請聯絡客服。'
                . ' This payment method is currently unavailable.</div>';
        }

        return Gateway::link(PaymentMethod::fromModule($module), is_array($params) ? $params : []);
    }

    /**
     * @param mixed $params
     *
     * @return array<string, mixed>
     */
    public static function refund(string $module, $params): array
    {
        if (!self::supported()) {
            return [
                'status' => 'error',
                'rawdata' => ['Result' => self::requirement()],
            ];
        }

        return self::inSourceLanguage(static function () use ($module, $params) {
            return Gateway::refund(PaymentMethod::fromModule($module), is_array($params) ? $params : []);
        });
    }

    /**
     * @param mixed $params
     *
     * @return \WHMCS\Billing\Payment\Transaction\Information
     */
    public static function transactionInformation(string $module, $params)
    {
        if (!self::supported()) {
            return new \WHMCS\Billing\Payment\Transaction\Information();
        }

        return Gateway::transactionInformation(PaymentMethod::fromModule($module), is_array($params) ? $params : []);
    }

    /**
     * 付款結果通知（ReturnURL）。
     *
     * @return void
     */
    public static function notifyPayment(string $module, string $rawBody)
    {
        self::notify($module, 'payment', $rawBody);
    }

    /**
     * 取號或申請結果通知（PaymentInfoURL）。
     *
     * @return void
     */
    public static function notifyInfo(string $module, string $rawBody)
    {
        self::notify($module, 'info', $rawBody);
    }

    /**
     * 繳費信件中的超商條碼圖片。
     *
     * @return void
     */
    public static function barcodeImage()
    {
        if (self::supported()) {
            BarcodeImage::serve();
        }

        self::unsupported();
    }

    /**
     * 排程工作：漏接通知的查詢、繳費期限提醒與每日對帳。
     *
     * @return void
     */
    public static function reconcile(int $now)
    {
        if (!self::supported()) {
            return;
        }

        self::inSourceLanguage(static function () use ($now) {
            Cron::run($now);
        });
    }

    /**
     * PreDeleteClient hook：清除該客戶交易紀錄中的繳費資訊與付款明細。
     *
     * @param mixed $vars
     *
     * @return void
     */
    public static function clientDeleted($vars)
    {
        if (!self::supported() || !is_array($vars)) {
            return;
        }

        self::inSourceLanguage(static function () use ($vars) {
            Retention::clientDeleted($vars);
        });
    }

    /**
     * 後台帳單頁顯示的綠界交易紀錄。
     *
     * @param mixed $vars
     *
     * @return string
     */
    public static function adminInvoice($vars)
    {
        if (!self::supported()) {
            return '';
        }

        return AdminPanel::render(is_array($vars) ? $vars : [], time());
    }

    /**
     * 後台總覽頁的內容。
     *
     * @param mixed $vars
     *
     * @return string
     */
    public static function overview($vars)
    {
        if (!self::supported()) {
            return '<div class="errorbox">' . htmlspecialchars(self::requirement(), ENT_QUOTES, 'UTF-8') . '</div>';
        }

        $raw = file_get_contents('php://input');

        return Overview::render(is_array($vars) ? $vars : [], $_GET, time(), $_POST, is_string($raw) ? $raw : '');
    }

    /**
     * 總覽 addon 模組的排程工作：寄送每日摘要與月結報表，並依設定查詢新版本。
     *
     * @return void
     */
    public static function overviewCron()
    {
        if (!self::supported()) {
            return;
        }

        try {
            self::inSourceLanguage(static function () {
                Digest::runFromWhmcs(time());
            });
        } catch (\Throwable $e) {
            self::logError('digest', $e);
        }

        try {
            self::inSourceLanguage(static function () {
                MonthlyNotice::runFromWhmcs(time());
            });
        } catch (\Throwable $e) {
            self::logError('monthly report', $e);
        }

        try {
            self::inSourceLanguage(static function () {
                PaidNotice::runFromWhmcs(time());
            });
        } catch (\Throwable $e) {
            self::logError('paid notice', $e);
        }

        try {
            UpdateCheck::runFromWhmcs(time());
        } catch (\Throwable $e) {
            self::logError('update check', $e);
        }
    }

    /**
     * 後台首頁 widget 的資料。
     *
     * @return array<string, mixed>
     */
    public static function widgetData()
    {
        if (!self::supported()) {
            return ['unsupported' => true];
        }

        try {
            return Widget::fromWhmcs()->data(time());
        } catch (\Throwable $e) {
            self::logError('widget', $e);

            return ['failed' => true];
        }
    }

    /**
     * 後台首頁 widget 的內容。
     *
     * @param mixed $data widgetData() 的回傳值
     *
     * @return string
     */
    public static function widgetOutput($data)
    {
        if (!self::supported() || !is_array($data) || !empty($data['unsupported'])) {
            return '<div class="widget-content-padded">' . htmlspecialchars(self::requirement(), ENT_QUOTES, 'UTF-8') . '</div>';
        }
        if (!empty($data['failed'])) {
            return Widget::unavailable();
        }

        return Widget::html($data);
    }

    /**
     * 後台總覽頁的交易紀錄匯出。網址要求匯出時送出檔案並結束執行。
     *
     * @return void
     */
    public static function overviewExport()
    {
        if (!self::supported()) {
            return;
        }

        try {
            self::download(Overview::export($_GET, time()));
        } catch (\Throwable $e) {
            self::logError('overview export', $e);
        }
    }

    /**
     * 總覽 addon 模組的設定。無法產生時回傳 null，由主檔提供內容。
     *
     * @return array<string, mixed>|null
     */
    public static function overviewConfig()
    {
        if (!self::supported()) {
            return null;
        }

        try {
            return Overview::config();
        } catch (\Throwable $e) {
            self::logError('overview config', $e);

            return null;
        }
    }

    /**
     * 電子發票 addon 模組的設定。
     *
     * @return array<string, mixed>
     */
    public static function invoiceConfig()
    {
        if (!self::supported()) {
            return [
                'name' => '綠界 ECPay 電子發票',
                'description' => self::requirement(),
                'version' => '1.0',
                'author' => 'Kevin28576',
                'language' => 'chinese',
                'fields' => [],
            ];
        }

        return Invoice\Module::config();
    }

    /**
     * 啟用電子發票 addon 模組。
     *
     * @return array<string, string>
     */
    public static function invoiceActivate()
    {
        if (!self::supported()) {
            return ['status' => 'error', 'description' => self::requirement()];
        }

        return Invoice\Module::activate();
    }

    /**
     * 停用電子發票 addon 模組時的訊息。無法產生時回傳 null，由主檔提供內容。
     *
     * @return array<string, string>|null
     */
    public static function invoiceDeactivate()
    {
        if (!self::supported()) {
            return null;
        }

        try {
            return Invoice\Module::deactivate();
        } catch (\Throwable $e) {
            self::logError('invoice deactivate', $e);

            return null;
        }
    }

    /**
     * 停用總覽 addon 模組時的訊息。無法產生時回傳 null，由主檔提供內容。
     *
     * @return array<string, string>|null
     */
    public static function overviewDeactivate()
    {
        if (!self::supported()) {
            return null;
        }

        try {
            return Overview::deactivate();
        } catch (\Throwable $e) {
            self::logError('overview deactivate', $e);

            return null;
        }
    }

    /**
     * addon 模組的下拉選項以選項文字儲存。將已儲存的值改寫為目前後台語言的選項文字，
     * 使 Addon Modules 設定頁於切換語言後仍選中原本的項目。
     *
     * @param string $module ecpay_invoice 或 ecpay_overview
     *
     * @return void
     */
    public static function alignAddonOptions($module)
    {
        if (!self::supported()) {
            return;
        }

        try {
            if ($module === 'ecpay_invoice') {
                Invoice\Module::alignOptions();
            } elseif ($module === 'ecpay_overview') {
                Overview::alignOptions();
            }
        } catch (\Throwable $e) {
            self::logError('align options', $e);
        }
    }

    /**
     * 電子發票 addon 模組後台頁面的內容。
     *
     * @param mixed $vars
     *
     * @return string
     */
    public static function invoiceOutput($vars)
    {
        if (!self::supported()) {
            return '<div class="errorbox">' . htmlspecialchars(self::requirement(), ENT_QUOTES, 'UTF-8') . '</div>';
        }

        return Invoice\Module::output(is_array($vars) ? $vars : [], $_GET, $_POST, time());
    }

    /**
     * 電子發票紀錄的匯出。網址要求匯出時送出檔案並結束執行。
     *
     * @param mixed $vars
     *
     * @return void
     */
    public static function invoiceExport($vars)
    {
        if (!self::supported()) {
            return;
        }

        try {
            self::download(Invoice\Module::export(is_array($vars) ? $vars : [], $_GET, time()));
        } catch (\Throwable $e) {
            self::logError('invoice export', $e);
        }
    }

    /**
     * 電子發票 addon 模組的客戶中心頁面。
     *
     * @return array<string, mixed>
     */
    public static function invoiceClientArea()
    {
        if (!self::supported()) {
            return [
                'pagetitle' => 'E-Invoices',
                'breadcrumb' => ['index.php?m=ecpay_invoice' => 'E-Invoices'],
                'templatefile' => 'invoices',
                'requirelogin' => true,
                'vars' => [
                    'ecpayTitle' => 'E-Invoices',
                    'ecpayInvoices' => [],
                    'ecpayText' => ['empty' => ''],
                    'ecpayListed' => true,
                    'ecpayChoice' => null,
                    'ecpayChoiceForm' => '',
                    'ecpayChoiceMoved' => null,
                ],
            ];
        }

        $raw = file_get_contents('php://input');
        $result = Invoice\Module::clientArea($_POST, is_string($raw) ? $raw : '', time(), $_GET);

        // 帳戶資料頁的開立方式表單送出後，轉回帳戶資料頁。
        if (is_string($result['redirect'] ?? null)) {
            if (!headers_sent()) {
                header('Location: ' . $result['redirect'], true, 303);
                exit;
            }

            // 標頭已送出而無法轉址時顯示電子發票頁；儲存結果於下次開啟帳戶資料頁時顯示。
            $result = Invoice\Module::clientArea([], '', time(), $_GET);
        }

        return $result;
    }

    /**
     * 客戶中心選單的電子發票項目。未啟用時回傳 null。
     *
     * @return array<string, string>|null
     */
    public static function invoiceClientMenu()
    {
        return self::supported() ? Invoice\Module::clientMenu() : null;
    }

    /**
     * 電子發票線上折讓的買方同意通知（ReturnURL）。
     *
     * @return void
     */
    public static function invoiceNotify(string $rawBody)
    {
        if (self::supported()) {
            self::inSourceLanguage(static function () use ($rawBody) {
                Invoice\Module::notify($rawBody, time());
            });
        }

        self::unsupported();
    }

    /**
     * 電子發票 addon 模組的 hook。
     *
     * @param string $hook InvoicePaid、AfterCronJob、AdminInvoicesControlsOutput、ClientAreaPageViewInvoice、
     *                     ClientAreaPageProfile 或 PreDeleteClient
     * @param mixed  $vars
     *
     * @return string|array<string, mixed> AdminInvoicesControlsOutput 為輸出內容，
     *                                     ClientAreaPageViewInvoice 與 ClientAreaPageProfile 為樣板變數
     */
    public static function invoiceHook($hook, $vars)
    {
        if (!self::supported()) {
            return '';
        }

        $vars = is_array($vars) ? $vars : [];
        if ($hook === 'AdminInvoicesControlsOutput') {
            return Invoice\Module::adminInvoice($vars);
        }
        if ($hook === 'ClientAreaPageViewInvoice') {
            return Invoice\Module::clientInvoice($vars);
        }
        if ($hook === 'ClientAreaPageProfile') {
            return Invoice\Module::clientProfile($_GET, time());
        }

        // 入帳可能發生於後台頁面的操作中；紀錄與信件不隨頁面的語言改變。
        self::inSourceLanguage(static function () use ($hook, $vars) {
            if ($hook === 'InvoicePaid') {
                Invoice\Module::invoicePaid($vars, time());
            } elseif ($hook === 'AfterCronJob') {
                Invoice\Module::cron(time());
            } elseif ($hook === 'PreDeleteClient') {
                Invoice\Module::clientDeleted($vars);
            }
        });

        return '';
    }

    /**
     * @return void
     */
    private static function notify(string $module, string $kind, string $rawBody)
    {
        if (self::supported()) {
            self::inSourceLanguage(static function () use ($module, $kind, $rawBody) {
                Callback::run($module, $kind, $rawBody);
            });
        }

        self::unsupported();
    }

    /**
     * 以原文執行。排程、通知、退款與 hook 產生的紀錄及信件不受後台語言影響。
     *
     * @param \Closure $work
     *
     * @return mixed
     */
    private static function inSourceLanguage($work)
    {
        return AdminText::with(AdminText::ZH, $work);
    }

    /**
     * 送出下載檔並結束執行。沒有檔案或標頭已送出時不處理。
     *
     * @param array<string, string>|null $file
     *
     * @return void
     */
    private static function download($file)
    {
        if (!is_array($file) || headers_sent()) {
            return;
        }

        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . preg_replace('/[^0-9A-Za-z._\-]/', '', $file['name']) . '"');
        header('Content-Length: ' . strlen($file['content']));
        header('Cache-Control: no-store');
        header('X-Content-Type-Options: nosniff');

        echo $file['content'];
        exit;
    }

    /**
     * @param \Throwable $e
     *
     * @return void
     */
    private static function logError(string $where, $e)
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay (' . $where . '): ' . get_class($e));
        }
    }

    /**
     * @return void
     */
    private static function unsupported()
    {
        while (ob_get_level() > 0) {
            if (!@ob_end_clean()) {
                break;
            }
        }
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }

        echo '0|Unsupported PHP Version';
        exit;
    }

    private static function fallbackName(string $module): string
    {
        return '綠界 ECPay (' . $module . ')';
    }

    private static function requirement(): string
    {
        return '本模組需要 PHP ' . self::MIN_PHP_VERSION . ' 以上，目前為 ' . \PHP_VERSION;
    }
}
