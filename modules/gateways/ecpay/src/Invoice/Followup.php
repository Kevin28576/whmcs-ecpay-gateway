<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;
use WhmcsEcpay\ApiException;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 已開立發票的後續作業：列印、寄送通知、註銷重開與線上折讓。
 *
 * @see https://developers.ecpay.com.tw/7949/
 * @see https://developers.ecpay.com.tw/7938/
 * @see https://developers.ecpay.com.tw/7918/
 * @see https://developers.ecpay.com.tw/15391/
 * @see https://developers.ecpay.com.tw/7913/
 */
final class Followup
{
    /** 線上折讓的買方同意期限。 */
    public const CONSENT_SECONDS = 259200;

    private const LOCK_SECONDS = 120;
    private const REASON_MAX = 20;
    private const REISSUE_MAX_ITEMS = 200;
    private const ALLOWANCE_REASON_MAX = 50;
    private const URL_MAX = 2000;

    /**
     * @param string $notifyUrl 線上折讓的通知網址；空字串時不提供線上折讓
     */
    public function __construct(
        private readonly Store $store,
        private readonly WhmcsData $data,
        private readonly Api $api,
        private readonly Config $config,
        private readonly Issuer $issuer,
        private readonly string $notifyUrl = '',
    ) {
    }

    public function onlineAllowanceAvailable(): bool
    {
        return $this->notifyUrl !== '';
    }

    /**
     * 發票列印格式（PrintStyle）於後台目前語言的名稱。
     *
     * @return array<int, string>
     */
    public static function printStyles(): array
    {
        return [
            1 => AdminText::t('一般（單面）'),
            2 => AdminText::t('一般（雙面）'),
            3 => AdminText::t('熱感應紙'),
            4 => 'A4',
            5 => 'A5',
        ];
    }

    /** 僅開立時註記列印的發票可以列印，即有統一編號的發票；存於載具或已捐贈的發票綠界不提供列印。 */
    public static function printable(string $buyer): bool
    {
        return str_starts_with($buyer, '統一編號');
    }

    /**
     * 取得發票的列印網址。網址自取得起 1 小時內有效。
     *
     * @return array{ok: bool, message: string, url?: string}
     */
    public function printUrl(int $id, int $style, int $now): array
    {
        $record = $this->issuer->issuedRecord($id);
        if (is_string($record)) {
            return self::no($record);
        }

        if (!self::printable($record['buyer'])) {
            return self::no(AdminText::t('此發票存於載具或已捐贈，綠界不提供列印。'));
        }
        if (!isset(self::printStyles()[$style])) {
            $style = 1;
        }

        try {
            $reply = $this->api->call($this->config, Api::INVOICE_PRINT, [
                'InvoiceNo' => $record['invoiceNo'],
                'InvoiceDate' => self::dateOnly($record['invoiceDate']),
                'PrintStyle' => $style,
                'IsShowingDetail' => 1,
            ], $now);
        } catch (ApiException $e) {
            return self::no(Issuer::describe($e));
        }

        $url = self::string($reply['InvoiceHtml'] ?? null);
        if ($reply['RtnCode'] !== 1 || !self::trustedUrl($url)) {
            return self::no($reply['RtnCode'] === 1
                ? AdminText::t('綠界回傳的列印網址格式不符。')
                : AdminText::sentences(Issuer::reply($reply), AdminText::t('開立時未註記列印的發票無法列印。')));
        }

        return [
            'ok' => true,
            'message' => AdminText::t('已取得發票 %s 的列印網址，1 小時內有效。', $record['invoiceNo']),
            'url' => $url,
        ];
    }

    /**
     * 請綠界將通知寄至客戶的電子信箱。
     *
     * @param int $allowanceId 指定折讓時寄送該折讓的通知，0 為發票的通知
     *
     * @return array{ok: bool, message: string}
     */
    public function notify(int $id, int $allowanceId, int $now): array
    {
        if (!$this->config->isConfigured()) {
            return self::no(AdminText::t('尚未完成電子發票的設定。'));
        }

        $record = $this->store->find($id);
        if ($record === null || !in_array($record['status'], [Store::ISSUED, Store::VOID], true)) {
            return self::no(AdminText::t('查無已開立的發票紀錄。'));
        }
        if ($record['merchantId'] !== $this->config->merchantId) {
            return self::no(AdminText::t('此發票由特店編號 %s 開立，與目前的設定不同。', $record['merchantId']));
        }

        $data = ['InvoiceNo' => $record['invoiceNo']];
        $tag = $record['status'] === Store::ISSUED ? 'I' : 'II';
        $subject = $record['status'];

        if ($allowanceId > 0) {
            $allowance = $this->store->findAllowance($allowanceId);
            if ($allowance === null || $allowance['recordId'] !== $id) {
                return self::no(AdminText::t('查無此折讓。'));
            }

            $tag = match ($allowance['status']) {
                Store::ISSUED => 'A',
                Store::VOID => 'AI',
                Store::PENDING => 'OA',
                default => '',
            };
            if ($tag === '') {
                return self::no(AdminText::t('此折讓已取消或逾期，無法寄送通知。'));
            }

            $subject = $allowance['status'];
            $data['AllowanceNo'] = $allowance['allowanceNo'];
        }

        $mail = $this->clientMail($record['invoiceId']);
        if ($mail === '') {
            return self::no(AdminText::t('客戶沒有可用的電子信箱，無法寄送通知。'));
        }

        try {
            $reply = $this->api->call($this->config, Api::INVOICE_NOTIFY, $data + [
                'NotifyMail' => $mail,
                'Notify' => 'E',
                'InvoiceTag' => $tag,
                'Notified' => 'C',
            ], $now);
        } catch (ApiException $e) {
            return self::no(Issuer::describe($e));
        }

        if ($reply['RtnCode'] !== 1) {
            return self::no(Issuer::reply($reply));
        }

        // Activity Log 的內容固定為中文。
        $recorded = AdminText::with(AdminText::ZH, static fn (): string => self::noticeName($subject, $allowanceId > 0));
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票 ' . $record['invoiceNo'] . ' 已請綠界寄送' . $recorded);

        return ['ok' => true, 'message' => AdminText::t('已請綠界將%s寄至客戶的電子信箱。', self::noticeName($subject, $allowanceId > 0))];
    }

    /**
     * 通知於後台目前語言的名稱。
     *
     * @param string $status    發票或折讓的狀態
     * @param bool   $allowance 是否為折讓的通知
     */
    private static function noticeName(string $status, bool $allowance): string
    {
        if (!$allowance) {
            return $status === Store::ISSUED ? AdminText::t('發票開立通知') : AdminText::t('發票作廢通知');
        }

        return match ($status) {
            Store::ISSUED => AdminText::t('折讓通知'),
            Store::VOID => AdminText::t('折讓作廢通知'),
            Store::PENDING => AdminText::t('折讓同意通知'),
            default => '',
        };
    }

    /**
     * 註銷重開：以目前的客戶與帳單資料重新開立，發票的自訂編號與開立時間不變。
     *
     * @return array{ok: bool, message: string}
     */
    public function reissue(int $id, string $reason, int $now): array
    {
        $record = $this->issuer->issuedRecord($id);
        if (is_string($record)) {
            return self::no($record);
        }

        $reason = Payload::text($reason, self::REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫註銷原因。'));
        }
        if ($this->store->allowanceTotal($id) > 0) {
            return self::no(AdminText::t('此發票有未作廢或待買方同意的折讓，無法註銷重開。'));
        }

        $invoice = $this->data->invoice($record['invoiceId']);
        if ($invoice === null) {
            return self::no(AdminText::t('查無此帳單。'));
        }
        if ($invoice['status'] !== 'Paid') {
            return self::no(AdminText::t('帳單不是 Paid 狀態，無法註銷重開。'));
        }

        $client = $this->data->client($invoice['clientId']);
        if ($client === null) {
            return self::no(AdminText::t('查無客戶資料。'));
        }

        try {
            $draft = $this->issuer->draft($invoice);
            $buyer = $this->issuer->buyer($client, $invoice['clientId']);
        } catch (Rejected $e) {
            return self::no(AdminText::shown($e->getMessage()));
        }
        if (count($draft->items) > self::REISSUE_MAX_ITEMS) {
            return self::no(AdminText::t(
                '註銷重開的品項上限為 %1$d 項，請將「%2$s」改為%3$s後再試。',
                self::REISSUE_MAX_ITEMS,
                AdminText::t('發票品項'),
                AdminText::t('合併為單一品項')
            ));
        }

        $issue = Payload::issue($this->config, $buyer, $record['relateNumber'], $draft, $record['invoiceId'], $invoice['clientId']);
        unset($issue['ProductServiceID']);
        $issue['InvoiceDate'] = $record['invoiceDate'];

        if (!$this->store->claim($id, Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。'));
        }

        // 取得鎖定後再確認一次：檢查與鎖定之間可能已有折讓寫入。
        if ($this->store->allowanceTotal($id) > 0) {
            $this->store->release($id, $now);

            return self::no(AdminText::t('此發票有未作廢或待買方同意的折讓，無法註銷重開。'));
        }

        try {
            $reply = $this->api->call($this->config, Api::VOID_REISSUE, [
                'VoidModel' => ['InvoiceNo' => $record['invoiceNo'], 'VoidReason' => $reason],
                'IssueModel' => $issue,
            ], $now);
        } catch (ApiException $e) {
            $this->store->release($id, $now);

            return self::no(AdminText::sentences(Issuer::describe($e), AdminText::t('請稍後以「向綠界查詢」確認結果。')));
        }

        if ($reply['RtnCode'] !== 1) {
            $this->store->release($id, $now);

            return self::no(Issuer::reply($reply));
        }

        $invoiceNo = self::string($reply['InvoiceNo'] ?? null);
        $invoiceDate = self::string($reply['InvoiceDate'] ?? null);
        $random = self::string($reply['RandomNumber'] ?? null);

        $this->store->markIssued(
            $id,
            $this->config->merchantId,
            preg_match('/\A[A-Z]{2}[0-9]{8}\z/', $invoiceNo) === 1 ? $invoiceNo : $record['invoiceNo'],
            $invoiceDate === '' ? $record['invoiceDate'] : substr(str_replace('/', '-', $invoiceDate), 0, 19),
            $random === '' ? $record['randomNumber'] : substr($random, 0, 4),
            $draft->amount,
            $buyer->label(),
            $now,
            $draft->taxCode,
            $draft->taxableAmount,
            $draft->baseCents
        );
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票 ' . $record['invoiceNo'] . ' 已註銷重開');

        return [
            'ok' => true,
            'message' => AdminText::t('發票 %1$s 已註銷重開，買方改為「%2$s」。', $record['invoiceNo'], Buyer::shown($buyer->label())),
        ];
    }

    /**
     * 線上開立折讓。買方於通知信同意後，折讓才成立。
     *
     * @return array{ok: bool, message: string, retry?: bool, unknown?: bool}
     */
    public function onlineAllowance(int $id, int $amount, string $reason, string $itemName, int $now, string $part = ''): array
    {
        $record = $this->issuer->issuedRecord($id);
        if (is_string($record)) {
            return self::no($record);
        }
        if ($this->notifyUrl === '') {
            return self::no(AdminText::t('無法組成通知網址。請確認 WHMCS 的系統網址，或於模組設定填寫通知網址。'));
        }

        $reason = Payload::text($reason, self::ALLOWANCE_REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫折讓原因。'));
        }

        $scope = $this->issuer->allowanceScope($record, $part);
        if (is_string($scope)) {
            return self::no($scope);
        }
        if ($amount < 1 || $amount > $scope['remaining']) {
            return self::no(Issuer::allowanceRange($scope));
        }

        $mail = $this->clientMail($record['invoiceId']);
        if ($mail === '') {
            return self::no(AdminText::t('客戶沒有可用的電子信箱，無法使用線上折讓。'));
        }

        $itemName = Payload::text($itemName, Payload::ITEM_NAME_MAX);
        if (!$this->store->claim($id, Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。')) + ['retry' => true];
        }

        // 取得鎖定後再確認餘額，鎖定於折讓寫入後才釋放。
        $scope = $this->issuer->allowanceScope($record, $part);
        if (is_string($scope) || $amount > $scope['remaining']) {
            $this->store->release($id, $now);

            return self::no(is_string($scope) ? $scope : Issuer::allowanceRange($scope));
        }

        try {
            $reply = $this->api->call($this->config, Api::ALLOWANCE_ONLINE, Payload::onlineAllowance(
                $this->config,
                $record['invoiceNo'],
                self::dateOnly($record['invoiceDate']),
                $amount,
                $reason,
                $itemName === '' ? $this->config->itemName : $itemName,
                $mail,
                $this->notifyUrl,
                $scope['type']
            ), $now);
        } catch (ApiException $e) {
            $this->store->release($id, $now);

            // 待買方同意的折讓不在折讓清單內，僅能由可折讓餘額判斷綠界是否已受理。
            return self::no(AdminText::sentences(Issuer::describe($e), $e->notSent
                ? ''
                : AdminText::t('綠界可能已受理。重送前請先按「向綠界查詢」，確認綠界的可折讓餘額與模組的紀錄相同。'))) + Issuer::outcome($e);
        }

        $allowanceNo = self::string($reply['IA_Allow_No'] ?? null);
        if ($reply['RtnCode'] !== 1 || $allowanceNo === '' || strlen($allowanceNo) > 16) {
            $this->store->release($id, $now);

            return self::no(Issuer::reply($reply));
        }

        $this->store->addAllowance($id, $allowanceNo, $amount, $reason, $now, Store::PENDING, $scope['type']);
        $this->store->release($id, $now);
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票 ' . $record['invoiceNo'] . ' 已送出線上折讓 ' . $allowanceNo . '，NT$ ' . $amount);

        return [
            'ok' => true,
            'message' => AdminText::t(
                '已送出線上折讓 %1$s，金額 NT$ %2$s。買方須於 72 小時內由通知信同意，折讓才成立。',
                $allowanceNo,
                number_format($amount)
            ),
        ];
    }

    /**
     * 取消待買方同意的線上折讓。
     *
     * @return array{ok: bool, message: string}
     */
    public function cancelAllowance(int $allowanceId, string $reason, int $now): array
    {
        $allowance = $this->store->findAllowance($allowanceId);
        if ($allowance === null || $allowance['status'] !== Store::PENDING) {
            return self::no(AdminText::t('查無待買方同意的線上折讓。'));
        }

        $record = $this->issuer->issuedRecord($allowance['recordId']);
        if (is_string($record)) {
            return self::no($record);
        }

        $reason = Payload::text($reason, self::REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫取消原因。'));
        }
        if (!$this->store->claim($record['id'], Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。'));
        }

        try {
            $reply = $this->api->call($this->config, Api::ALLOWANCE_ONLINE_INVALID, [
                'InvoiceNo' => $record['invoiceNo'],
                'AllowanceNo' => $allowance['allowanceNo'],
                'Reason' => $reason,
            ], $now);
        } catch (ApiException $e) {
            $this->store->release($record['id'], $now);

            return self::no(AdminText::sentences(Issuer::describe($e), AdminText::t('請稍後以「向綠界查詢」確認結果。')));
        }

        $this->store->release($record['id'], $now);
        if ($reply['RtnCode'] !== 1) {
            return $this->settle($allowance, $record, Issuer::reply($reply), $now);
        }

        $this->store->setAllowanceStatus($allowanceId, Store::CANCELLED, $now, [Store::PENDING]);
        self::log('帳單 #' . $record['invoiceId'] . ' 的線上折讓 ' . $allowance['allowanceNo'] . ' 已取消');

        return ['ok' => true, 'message' => AdminText::t('線上折讓 %s 已取消。', $allowance['allowanceNo'])];
    }

    /**
     * 綠界拒絕取消時，向綠界查詢該折讓的實際狀態並更新紀錄。
     *
     * 綠界對已同意與已取消的折讓回覆相同的代碼，故以折讓清單與可折讓餘額判斷。
     *
     * @param array<string, mixed> $allowance
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     */
    private function settle(array $allowance, array $record, string $refusal, int $now): array
    {
        $before = $this->store->allowanceTotal($record['id']);
        $state = $this->issuer->inspect($record['id'], $now);
        $current = $this->store->findAllowance($allowance['id']);

        if ($current !== null && $current['status'] === Store::ISSUED) {
            return self::no(AdminText::sentences($refusal, AdminText::t('買方已同意此折讓，紀錄已更新為已開立；如需撤銷請作廢折讓。')));
        }
        if (
            $state['ok'] && $state['allowances'] && $state['remaining'] !== null
            && $current !== null && $current['status'] === Store::PENDING
            && $this->store->allowanceTotal($record['id']) === $before
            && $state['remaining'] === $record['amount'] - $before + $allowance['amount']
            && $this->store->setAllowanceStatus($allowance['id'], Store::CANCELLED, $now, [Store::PENDING])
        ) {
            self::log('帳單 #' . $record['invoiceId'] . ' 的線上折讓 ' . $allowance['allowanceNo'] . ' 於綠界已不存在，紀錄更新為已取消');

            return ['ok' => true, 'message' => AdminText::t('綠界已無此待同意的折讓，紀錄已更新為已取消。')];
        }

        return self::no(AdminText::sentences($refusal, AdminText::t('請以「向綠界查詢」確認此折讓的狀態。')));
    }

    /**
     * 處理已過同意期限的線上折讓：向綠界查詢後，仍未成立者標示為逾期。
     *
     * @return int 已處理的筆數
     */
    public function expirePending(int $now, int $limit): int
    {
        if (!$this->config->isConfigured()) {
            return 0;
        }

        $handled = 0;
        $pending = $this->store->pendingAllowances($now - self::CONSENT_SECONDS - 600, $limit, $this->config->merchantId);
        foreach ($pending as $allowance) {
            $handled++;

            // 未取得綠界的折讓清單時不判定，留待下次；最久未處理的優先。
            $state = $this->issuer->inspect($allowance['recordId'], $now);
            if (!$state['ok'] || !$state['allowances']) {
                $this->store->touchAllowance($allowance['id'], $now);

                continue;
            }

            if ($this->store->setAllowanceStatus($allowance['id'], Store::EXPIRED, $now, [Store::PENDING])) {
                self::log('線上折讓 ' . $allowance['allowanceNo'] . ' 逾期未經買方同意');
            }
        }

        return $handled;
    }

    private function clientMail(int $invoiceId): string
    {
        $invoice = $this->data->invoice($invoiceId);
        $client = $invoice === null ? null : $this->data->client($invoice['clientId']);
        $mail = trim($client['email'] ?? '');

        return $mail === '' || strlen($mail) > 80 || filter_var($mail, FILTER_VALIDATE_EMAIL) === false ? '' : $mail;
    }

    /** 列印網址須為綠界網域的 HTTPS 網址。 */
    private static function trustedUrl(string $url): bool
    {
        return strlen($url) <= self::URL_MAX
            && preg_match('#\Ahttps://[A-Za-z0-9.\-]+\.ecpay\.com\.tw(?::[0-9]{1,5})?/[^\s"\'<>\\\\]*\z#', $url) === 1;
    }

    private static function dateOnly(string $dateTime): string
    {
        return substr($dateTime, 0, 10);
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 電子發票：' . $message);
        }
    }
}
