<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminNotifier;
use WhmcsEcpay\AdminText;
use WhmcsEcpay\ApiException;
use WhmcsEcpay\Checkout;
use WhmcsEcpay\Webhook;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 發票的開立、作廢、折讓與狀態同步。
 *
 * 每筆紀錄於建立時決定自訂編號（RelateNumber），重試時沿用。
 * 結果不明的請求於下次處理前先向綠界查詢，已開立即登錄，不重複開立。
 * 開立失敗的帳單再次開立時沿用原紀錄與自訂編號，並先查詢該帳單其他失敗紀錄的自訂編號。
 *
 * @see https://developers.ecpay.com.tw/7896/
 * @see https://developers.ecpay.com.tw/7906/
 * @see https://developers.ecpay.com.tw/7901/
 */
final class Issuer
{
    /** 開立的嘗試次數上限，超過即列為失敗。 */
    public const MAX_ATTEMPTS = 6;

    /** 各次重試的間隔（秒）。 */
    private const RETRY_SECONDS = [300, 900, 3600, 21600, 86400];

    private const LOCK_SECONDS = 120;

    /** 開立前查詢同一張帳單其他失敗紀錄的筆數上限。 */
    private const EARLIER_LOOKUPS = 5;

    private const RTN_NOT_FOUND = 2;
    private const RTN_DUPLICATE_RELATE = 5070357;
    private const RTN_ALREADY_VOID = 5070453;
    private const RTN_ALLOWANCE_ALREADY_VOID = 2000063;
    /** 折讓查詢：查無資料 */
    private const RTN_NO_ALLOWANCE = 7;

    /** 字軌尚未設定、未啟用或號碼已用完：補上字軌後可再開立，保留於待開立。 */
    private const RTN_NO_NUMBERS = [5070350, 1500047];

    /** 帳單備註中發票號碼的前置文字與作廢後的標示。 */
    private const NOTE_PREFIX = '電子發票號碼：';
    private const NOTE_VOID = '（已作廢）';

    private const REASON_MAX = 20;
    private const ALLOWANCE_REASON_MAX = 50;

    private bool $limited = false;

    /** 開立過程中為頁面的語言，其餘時間為 null。 */
    private ?string $pageLocale = null;

    public function __construct(
        private readonly Store $store,
        private readonly WhmcsData $data,
        private readonly Api $api,
        private readonly Config $config,
        private readonly ?AdminNotifier $notifier = null,
        private readonly ?Choices $choices = null,
        private readonly ?\Closure $webhook = null,
    ) {
    }

    /**
     * 將帳單排入待開立。
     *
     * @param bool $delayed 是否套用「付款後延遲開立天數」
     *
     * @return array{ok: bool, message: string, id?: int}
     */
    public function enqueue(int $invoiceId, int $now, bool $delayed = false): array
    {
        if (!$this->config->isConfigured()) {
            return self::no(AdminText::t('尚未完成電子發票的設定。'));
        }

        $invoice = $this->data->invoice($invoiceId);
        if ($invoice === null) {
            return self::no(AdminText::t('查無此帳單。'));
        }
        if ($invoice['status'] !== 'Paid') {
            return self::no(AdminText::t('帳單不是 Paid 狀態。'));
        }
        if (Payload::amount($invoice['total']) < 1) {
            return self::no(AdminText::t('帳單金額為 0，不開立發票。'));
        }
        // 外幣帳單僅於經由綠界換算為新臺幣收款時開立。
        if ($this->data->currency($invoice['clientId']) !== 'TWD' && $this->data->convertedPayment($invoiceId) === null) {
            return self::no(AdminText::t('帳單幣別不是新臺幣，且查無經由綠界換算為新臺幣的收款紀錄。'));
        }

        $days = $delayed ? $this->config->delayDays : 0;
        $nextTryAt = $days > 0 ? $now + $days * 86400 : null;
        $note = $days > 0 ? AdminText::zh('付款後 %d 日開立。', $days) : '';

        // 先前開立失敗的紀錄可能已於綠界開立（結果不明）：沿用該筆紀錄與自訂編號，不另建一筆。
        $failed = $this->store->failedFor($invoiceId, $this->config->merchantId, 1);
        if ($failed !== []) {
            $id = $this->store->requeue($failed[0]['id'], $invoiceId, $now, $nextTryAt, $note) ? $failed[0]['id'] : null;
        } else {
            $id = $this->store->enqueue($invoiceId, $this->relateNumber($invoiceId, $now), $this->config->merchantId, $now, $nextTryAt, $note);
        }
        if ($id === null) {
            return self::no(AdminText::t('此帳單已有待開立或已開立的發票。'));
        }

        return [
            'ok' => true,
            'message' => $days > 0 ? AdminText::t('已排入待開立，將於 %d 日後開立。', $days) : AdminText::t('已排入待開立。'),
            'id' => $id,
        ];
    }

    /**
     * 處理到期的待開立紀錄。綠界限制請求頻率時停止。
     *
     * @return int 已處理的筆數
     */
    public function runQueue(int $now, int $limit): int
    {
        $this->limited = false;

        $handled = 0;
        foreach ($this->store->due($now, $limit) as $record) {
            $this->process($record['id'], $now);
            $handled++;
            if ($this->limited) {
                break;
            }
        }

        return $handled;
    }

    /** 最近的請求是否遭綠界限制頻率。 */
    public function limited(): bool
    {
        return $this->limited;
    }

    public function clearLimit(): void
    {
        $this->limited = false;
    }

    /**
     * 開立一筆待開立的紀錄。
     *
     * @return array{ok: bool, message: string}
     */
    public function process(int $id, int $now): array
    {
        if (!$this->store->claim($id, Store::QUEUED, $now, self::LOCK_SECONDS, true)) {
            return self::no(AdminText::t('此筆不是待開立狀態，或正在處理中。'));
        }

        $record = $this->store->find($id);
        if ($record === null) {
            return self::no(AdminText::t('查無此紀錄。'));
        }

        // 開立過程產生的說明會寫入紀錄，固定為中文；回傳的訊息由 shown() 依頁面的語言產生。
        $this->pageLocale = AdminText::current();
        try {
            return AdminText::with(AdminText::ZH, fn (): array => $this->run($record, $now));
        } finally {
            $this->pageLocale = null;
        }
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     */
    private function run(array $record, int $now): array
    {
        try {
            return $this->attempt($record, $now);
        } catch (ApiException $e) {
            $this->limited = $this->limited || $e->rateLimited;

            return $this->later($record, self::describe($e), $now);
        } catch (Rejected $e) {
            return $this->fail($record, $e->getMessage(), $now);
        } catch (\Throwable $e) {
            self::log('帳單 #' . $record['invoiceId'] . ' 處理時發生錯誤（' . get_class($e) . '）');

            return $this->later($record, AdminText::zh('處理時發生錯誤，請查看 WHMCS 的 Activity Log。'), $now);
        }
    }

    /**
     * 將開立失敗的紀錄改回待開立並立即處理；待開立的紀錄則立即處理。
     *
     * @return array{ok: bool, message: string}
     */
    public function retry(int $id, int $now): array
    {
        $record = $this->store->find($id);
        if ($record === null) {
            return self::no(AdminText::t('查無此紀錄。'));
        }
        if ($record['status'] === Store::FAILED && !$this->store->requeue($id, $record['invoiceId'], $now)) {
            return self::no(AdminText::t('此帳單已有其他待開立或已開立的發票。'));
        }

        return $this->process($id, $now);
    }

    /**
     * 作廢發票。
     *
     * @return array{ok: bool, message: string, retry?: bool, unknown?: bool}
     */
    public function void(int $id, string $reason, int $now): array
    {
        $record = $this->issuedRecord($id);
        if (is_string($record)) {
            return self::no($record);
        }

        $reason = Payload::text($reason, self::REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫作廢原因。'));
        }
        if ($this->store->allowanceTotal($id) > 0) {
            return self::no(AdminText::t('此發票有未作廢或待買方同意的折讓，請先作廢或取消該折讓。'));
        }
        if (!$this->store->claim($id, Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。')) + ['retry' => true];
        }

        // 取得鎖定後再確認一次：檢查與鎖定之間可能已有折讓寫入。
        if ($this->store->allowanceTotal($id) > 0) {
            $this->store->release($id, $now);

            return self::no(AdminText::t('此發票有未作廢或待買方同意的折讓，請先作廢或取消該折讓。'));
        }

        try {
            $reply = $this->api->call($this->config, Api::INVALID, [
                'InvoiceNo' => $record['invoiceNo'],
                'InvoiceDate' => self::dateOnly($record['invoiceDate']),
                'Reason' => $reason,
            ], $now);
        } catch (ApiException $e) {
            $this->store->release($id, $now);

            return self::no(AdminText::sentences(self::describe($e), AdminText::t('請稍後以「向綠界查詢」確認結果。'))) + self::outcome($e);
        }

        if ($reply['RtnCode'] !== 1 && $reply['RtnCode'] !== self::RTN_ALREADY_VOID) {
            $this->store->release($id, $now);

            return self::no(self::reply($reply));
        }

        $this->store->markVoid($id, AdminText::zh('作廢原因：%s', $reason), $now);
        $this->noteVoided($record['invoiceId'], $record['invoiceNo']);
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票 ' . $record['invoiceNo'] . ' 已作廢');

        return ['ok' => true, 'message' => AdminText::t('發票 %s 已作廢。', $record['invoiceNo'])];
    }

    /**
     * 開立折讓（紙本開立）。
     *
     * @return array{ok: bool, message: string, retry?: bool, unknown?: bool}
     */
    public function allowance(int $id, int $amount, string $reason, string $itemName, int $now, string $part = ''): array
    {
        $record = $this->issuedRecord($id);
        if (is_string($record)) {
            return self::no($record);
        }

        $reason = Payload::text($reason, self::ALLOWANCE_REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫折讓原因。'));
        }

        $scope = $this->allowanceScope($record, $part);
        if (is_string($scope)) {
            return self::no($scope);
        }
        if ($amount < 1 || $amount > $scope['remaining']) {
            return self::no(self::allowanceRange($scope));
        }

        $itemName = Payload::text($itemName, Payload::ITEM_NAME_MAX);
        $invoice = $this->data->invoice($record['invoiceId']);
        $client = $invoice === null ? null : $this->data->client($invoice['clientId']);
        $mail = trim($client['email'] ?? '');

        if (!$this->store->claim($id, Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。')) + ['retry' => true];
        }

        // 取得鎖定後再確認餘額，鎖定於折讓寫入後才釋放。
        $scope = $this->allowanceScope($record, $part);
        if (is_string($scope) || $amount > $scope['remaining']) {
            $this->store->release($id, $now);

            return self::no(is_string($scope) ? $scope : self::allowanceRange($scope));
        }

        try {
            $reply = $this->api->call($this->config, Api::ALLOWANCE, Payload::allowance(
                $this->config,
                $record['invoiceNo'],
                self::dateOnly($record['invoiceDate']),
                $amount,
                $reason,
                $itemName === '' ? $this->config->itemName : $itemName,
                filter_var($mail, FILTER_VALIDATE_EMAIL) === false ? '' : $mail,
                $scope['type']
            ), $now);
        } catch (ApiException $e) {
            $this->store->release($id, $now);

            return self::no(AdminText::sentences(self::describe($e), AdminText::t('請稍後以「向綠界查詢」確認結果。'))) + self::outcome($e);
        }

        $allowanceNo = is_scalar($reply['IA_Allow_No'] ?? null) ? (string) $reply['IA_Allow_No'] : '';
        if ($reply['RtnCode'] !== 1 || $allowanceNo === '') {
            $this->store->release($id, $now);

            return self::no(self::reply($reply));
        }

        $this->store->addAllowance($id, $allowanceNo, $amount, $reason, $now, Store::ISSUED, $scope['type']);
        $this->store->release($id, $now);
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票 ' . $record['invoiceNo'] . ' 已開立折讓 ' . $allowanceNo . '，NT$ ' . $amount);

        return ['ok' => true, 'message' => AdminText::t('已開立折讓 %1$s，金額 NT$ %2$s。', $allowanceNo, number_format($amount))];
    }

    /**
     * 作廢折讓。
     *
     * @return array{ok: bool, message: string}
     */
    public function voidAllowance(int $allowanceId, string $reason, int $now): array
    {
        $allowance = $this->store->findAllowance($allowanceId);
        if ($allowance === null || $allowance['status'] !== Store::ISSUED) {
            return self::no(AdminText::t('查無可作廢的折讓。'));
        }

        $record = $this->issuedRecord($allowance['recordId']);
        if (is_string($record)) {
            return self::no($record);
        }

        $reason = Payload::text($reason, self::REASON_MAX);
        if ($reason === '') {
            return self::no(AdminText::t('請填寫作廢原因。'));
        }
        if (!$this->store->claim($record['id'], Store::ISSUED, $now, self::LOCK_SECONDS)) {
            return self::no(AdminText::t('此筆正在處理中，請稍後再試。'));
        }

        try {
            $reply = $this->api->call($this->config, Api::ALLOWANCE_INVALID, [
                'InvoiceNo' => $record['invoiceNo'],
                'AllowanceNo' => $allowance['allowanceNo'],
                'Reason' => $reason,
            ], $now);
        } catch (ApiException $e) {
            $this->store->release($record['id'], $now);

            return self::no(AdminText::sentences(self::describe($e), AdminText::t('請稍後以「向綠界查詢」確認結果。')));
        }

        $this->store->release($record['id'], $now);
        if ($reply['RtnCode'] !== 1 && $reply['RtnCode'] !== self::RTN_ALLOWANCE_ALREADY_VOID) {
            return self::no(self::reply($reply));
        }

        $this->store->voidAllowance($allowanceId, $now);
        self::log('帳單 #' . $record['invoiceId'] . ' 的折讓 ' . $allowance['allowanceNo'] . ' 已作廢');

        return ['ok' => true, 'message' => AdminText::t('折讓 %s 已作廢。', $allowance['allowanceNo'])];
    }

    /**
     * 向綠界查詢並更新紀錄：登錄已開立的發票、作廢狀態與折讓。
     *
     * @return array{ok: bool, message: string}
     */
    public function sync(int $id, int $now): array
    {
        $result = $this->inspect($id, $now);

        return ['ok' => $result['ok'], 'message' => $result['message']];
    }

    /**
     * 向綠界查詢發票並同步紀錄。
     *
     * remaining 為綠界回報的可折讓餘額，已扣除待買方同意的線上折讓；未取得時為 null。
     * allowances 表示是否已取得綠界的折讓清單。
     *
     * @return array{ok: bool, message: string, remaining: ?int, allowances: bool}
     */
    public function inspect(int $id, int $now): array
    {
        $none = ['remaining' => null, 'allowances' => false];
        $listed = false;

        $record = $this->store->find($id);
        if ($record === null) {
            return self::no(AdminText::t('查無此紀錄。')) + $none;
        }
        if (!$this->config->isConfigured()) {
            return self::no(AdminText::t('尚未完成電子發票的設定。')) + $none;
        }
        if ($record['status'] !== Store::QUEUED && $record['merchantId'] !== $this->config->merchantId) {
            return self::no(AdminText::t('此紀錄屬於特店編號 %s，與目前的設定不同。', $record['merchantId'])) + $none;
        }

        try {
            $found = $this->lookup($record['relateNumber'], $now);
            if ($found === null) {
                return ($record['status'] === Store::ISSUED || $record['status'] === Store::VOID
                    ? self::no(AdminText::t('綠界查無此發票，請至綠界廠商管理後台確認。'))
                    : ['ok' => true, 'message' => AdminText::t('綠界沒有此自訂編號的發票。')]) + $none;
            }

            if ($record['status'] === Store::FAILED && !$this->store->requeue($id, $record['invoiceId'], $now)) {
                return self::no(AdminText::t('綠界已有此發票，但此帳單另有待開立或已開立的紀錄，請先處理該筆。')) + $none;
            }
            if ($record['status'] === Store::QUEUED || $record['status'] === Store::FAILED) {
                if (!$this->store->claim($id, Store::QUEUED, $now, self::LOCK_SECONDS)) {
                    return self::no(AdminText::t('此筆正在處理中，請稍後再試。')) + $none;
                }

                return $this->adopt($record, $found, $now) + $none;
            }

            if ($record['status'] === Store::ISSUED && self::string($found['IIS_Invalid_Status'] ?? null) === '1') {
                $this->store->markVoid($id, AdminText::zh('已於綠界作廢'), $now);
                $this->noteVoided($record['invoiceId'], $record['invoiceNo']);

                return ['ok' => true, 'message' => AdminText::t('發票 %s 已於綠界作廢，紀錄已更新。', $record['invoiceNo'])] + $none;
            }
            if ($record['status'] === Store::ISSUED) {
                $listed = $this->syncAllowances($record, $now);
            }
        } catch (ApiException $e) {
            $this->limited = $this->limited || $e->rateLimited;

            return self::no(self::describe($e)) + $none;
        }

        $reported = is_numeric($found['IIS_Remain_Allowance_Amt'] ?? null) ? (int) $found['IIS_Remain_Allowance_Amt'] : null;
        $message = AdminText::t(
            '發票 %1$s：%2$s、%3$s，可折讓餘額 NT$ %4$s。',
            self::string($found['IIS_Number'] ?? null),
            self::string($found['IIS_Invalid_Status'] ?? null) === '1' ? AdminText::t('已作廢') : AdminText::t('已開立'),
            self::string($found['IIS_Upload_Status'] ?? null) === '1' ? AdminText::t('已上傳') : AdminText::t('尚未上傳'),
            number_format($reported ?? 0)
        );

        if ($record['status'] === Store::ISSUED && !$listed) {
            $message = AdminText::sentences($message, AdminText::t('未能取得綠界的折讓清單，折讓紀錄未同步。'));
        } elseif ($record['status'] === Store::ISSUED && $reported !== null) {
            $local = $record['amount'] - $this->store->allowanceTotal($id);
            if ($local !== $reported) {
                $message = AdminText::sentences($message, AdminText::t(
                    '此餘額與模組的紀錄（NT$ %s）不同，可能有尚未登錄的線上折讓，或待買方同意的折讓已逾期；送出新的折讓前請先至綠界廠商管理後台確認。',
                    number_format($local)
                ));
            }
        }

        return ['ok' => true, 'message' => $message, 'remaining' => $reported, 'allowances' => $listed];
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     *
     * @throws ApiException
     * @throws Rejected
     */
    private function attempt(array $record, int $now): array
    {
        if (!$this->config->isConfigured()) {
            return $this->later($record, AdminText::zh('尚未完成電子發票的設定。'), $now);
        }

        // 先前的請求結果不明時，先確認綠界是否已開立。
        if ($record['attempts'] > 1) {
            $found = $this->lookup($record['relateNumber'], $now);
            if ($found !== null) {
                return $this->adopt($record, $found, $now);
            }
        }

        // 同一張帳單其他開立失敗的紀錄：綠界已依其自訂編號開立且未作廢時，由該筆紀錄登錄，不另開一張。
        foreach ($this->store->failedFor($record['invoiceId'], $this->config->merchantId, self::EARLIER_LOOKUPS) as $earlier) {
            $found = $this->lookup($earlier['relateNumber'], $now);
            if ($found !== null && self::string($found['IIS_Invalid_Status'] ?? null) !== '1') {
                return $this->handOver($record, $earlier, $found, $now);
            }
        }

        $invoice = $this->data->invoice($record['invoiceId']);
        if ($invoice === null) {
            throw new Rejected(AdminText::zh('查無此帳單。'));
        }
        if ($invoice['status'] !== 'Paid') {
            throw new Rejected(AdminText::zh('帳單已不是 Paid 狀態，未開立。'));
        }

        $client = $this->data->client($invoice['clientId']);
        if ($client === null) {
            throw new Rejected(AdminText::zh('查無客戶資料。'));
        }

        $draft = $this->draft($invoice);

        $buyer = $this->buyer($client, $invoice['clientId']);
        $label = $buyer->label();
        if ($this->config->verifyMode !== '' && $this->carrierExists($buyer, $now) === false) {
            $what = $buyer->kind === Buyer::MOBILE ? AdminText::zh('手機條碼') : AdminText::zh('捐贈碼');
            if ($this->config->verifyMode === Config::VERIFY_REJECT) {
                throw new Rejected(AdminText::zh('%s不存在（綠界驗證結果），未開立。', $what));
            }

            $buyer = $buyer->asMember();
            $label = $buyer->label() . '（' . $what . '不存在）';
        }

        $reply = $this->api->call(
            $this->config,
            Api::ISSUE,
            Payload::issue($this->config, $buyer, $record['relateNumber'], $draft, $record['invoiceId'], $invoice['clientId']),
            $now
        );

        $invoiceNo = self::string($reply['InvoiceNo'] ?? null);
        if ($reply['RtnCode'] === 1 && $invoiceNo !== '') {
            return $this->issuedNow(
                $record,
                $invoiceNo,
                self::string($reply['InvoiceDate'] ?? null),
                self::string($reply['RandomNumber'] ?? null),
                $draft->amount,
                $label,
                $now,
                $draft->taxCode,
                $draft->taxableAmount,
                $draft->baseCents
            );
        }

        if ($reply['RtnCode'] === self::RTN_DUPLICATE_RELATE) {
            $found = $this->lookup($record['relateNumber'], $now);

            return $found === null
                ? $this->later($record, AdminText::zh('綠界回覆自訂編號重複，但查無對應的發票。'), $now)
                : $this->adopt($record, $found, $now);
        }
        if (in_array($reply['RtnCode'], self::RTN_NO_NUMBERS, true)) {
            return $this->later($record, self::reply($reply) . AdminText::zh('請至綠界廠商管理後台確認當期字軌已新增並啟用。'), $now);
        }

        throw new Rejected(self::reply($reply));
    }

    /**
     * 向綠界驗證手機條碼或捐贈碼。
     *
     * 驗證經由財政部系統，無法取得結果時不影響開立。
     *
     * @return bool|null 不存在時為 false；存在、不需驗證或無法確認時為 true 或 null
     *
     * @throws ApiException 綠界限制請求頻率
     *
     * @see https://developers.ecpay.com.tw/7886/
     * @see https://developers.ecpay.com.tw/7891/
     */
    private function carrierExists(Buyer $buyer, int $now): ?bool
    {
        if ($buyer->kind !== Buyer::MOBILE && $buyer->kind !== Buyer::DONATION) {
            return null;
        }

        try {
            $reply = $buyer->kind === Buyer::MOBILE
                ? $this->api->call($this->config, Api::CHECK_BARCODE, ['BarCode' => $buyer->barcode], $now)
                : $this->api->call($this->config, Api::CHECK_LOVE_CODE, ['LoveCode' => $buyer->loveCode], $now);
        } catch (ApiException $e) {
            if ($e->rateLimited) {
                throw $e;
            }

            return null;
        }

        if ($reply['RtnCode'] !== 1) {
            return null;
        }

        return match (self::string($reply['IsExist'] ?? null)) {
            'Y' => true,
            'N' => false,
            default => null,
        };
    }

    /**
     * 以自訂編號查詢發票。
     *
     * @return array<string, mixed>|null 綠界沒有此發票時回傳 null
     *
     * @throws ApiException
     */
    private function lookup(string $relateNumber, int $now): ?array
    {
        $reply = $this->api->call($this->config, Api::GET_ISSUE, ['RelateNumber' => $relateNumber], $now);
        if ($reply['RtnCode'] === self::RTN_NOT_FOUND) {
            return null;
        }
        if ($reply['RtnCode'] !== 1 || self::string($reply['IIS_Number'] ?? null) === '') {
            throw new ApiException(AdminText::t('查詢發票未成功：%s', self::reply($reply)), answered: true);
        }

        return $reply;
    }

    /**
     * 依綠界的查詢結果登錄已開立的發票。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $found
     *
     * @return array{ok: bool, message: string}
     */
    private function adopt(array $record, array $found, int $now): array
    {
        $identifier = self::string($found['IIS_Identifier'] ?? null);
        $loveCode = self::string($found['IIS_Love_Code'] ?? null);
        $buyer = match (true) {
            $identifier !== '' && trim($identifier, '0') !== '' => '統一編號 ' . $identifier,
            $loveCode !== '' && $loveCode !== '0' => '捐贈 ' . $loveCode,
            self::string($found['IIS_Carrier_Type'] ?? null) === '3' => '手機條碼',
            default => '綠界載具',
        };

        $amount = is_numeric($found['IIS_Sales_Amount'] ?? null) ? (int) $found['IIS_Sales_Amount'] : 0;
        [$taxCode, $taxableAmount] = self::foundTax($found);
        $paid = $this->data->convertedPayment($record['invoiceId']);

        $result = $this->issuedNow(
            $record,
            self::string($found['IIS_Number'] ?? null),
            self::string($found['IIS_Create_Date'] ?? null),
            self::string($found['IIS_Random_Number'] ?? null),
            $amount,
            $buyer,
            $now,
            $taxCode,
            $taxableAmount,
            $paid !== null && $paid['twd'] === $amount ? $paid['cents'] : 0
        );

        if (self::string($found['IIS_Invalid_Status'] ?? null) === '1') {
            $this->store->markVoid($record['id'], AdminText::zh('已於綠界作廢'), $now);
            $this->noteVoided($record['invoiceId'], self::string($found['IIS_Number'] ?? null));

            return ['ok' => true, 'message' => $this->shown(static fn (): string => AdminText::t('綠界已有此發票且已作廢，紀錄已更新。'))];
        }

        return $result;
    }

    /**
     * 綠界已依同一張帳單另一筆失敗紀錄的自訂編號開立：本筆列為失敗，由該筆紀錄登錄發票。
     *
     * @param array<string, mixed> $record
     * @param array<string, mixed> $earlier
     * @param array<string, mixed> $found
     *
     * @return array{ok: bool, message: string}
     */
    private function handOver(array $record, array $earlier, array $found, int $now): array
    {
        $this->store->markFailed($record['id'], AdminText::zh('綠界已有此帳單的發票，由紀錄 #%d 登錄。', $earlier['id']), $now);
        if (!$this->store->requeue($earlier['id'], $record['invoiceId'], $now)) {
            return self::no($this->shown(static fn (): string => AdminText::t('此帳單已有其他待開立或已開立的發票。')));
        }

        return $this->adopt($this->store->find($earlier['id']) ?? $earlier, $found, $now);
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     */
    private function issuedNow(
        array $record,
        string $invoiceNo,
        string $invoiceDate,
        string $randomNumber,
        int $amount,
        string $buyer,
        int $now,
        string $taxCode = '',
        int $taxableAmount = 0,
        int $baseCents = 0,
    ): array {
        $this->store->markIssued(
            $record['id'],
            $this->config->merchantId,
            substr($invoiceNo, 0, 10),
            substr(str_replace('/', '-', $invoiceDate), 0, 19),
            substr($randomNumber, 0, 4),
            $amount,
            $buyer,
            $now,
            $taxCode,
            $taxableAmount,
            $baseCents
        );
        self::log('帳單 #' . $record['invoiceId'] . ' 已開立發票 ' . $invoiceNo . '，NT$ ' . $amount);

        if ($this->config->noteOnInvoice) {
            try {
                $this->data->appendNote($record['invoiceId'], self::NOTE_PREFIX . $invoiceNo);
            } catch (\Throwable $e) {
                self::log('帳單 #' . $record['invoiceId'] . ' 的備註未能更新（' . get_class($e) . '）');
            }
        }

        return ['ok' => true, 'message' => $this->shown(static fn (): string => AdminText::t('已開立發票 %s。', $invoiceNo))];
    }

    /**
     * 發票作廢後，於帳單備註的發票號碼加上已作廢的標示。備註沒有該發票號碼時不變更。
     */
    private function noteVoided(int $invoiceId, string $invoiceNo): void
    {
        if ($invoiceNo === '') {
            return;
        }

        try {
            $line = self::NOTE_PREFIX . substr($invoiceNo, 0, 10);
            $this->data->replaceNote($invoiceId, $line, $line . self::NOTE_VOID);
        } catch (\Throwable $e) {
            self::log('帳單 #' . $invoiceId . ' 的備註未能更新（' . get_class($e) . '）');
        }
    }

    /**
     * 保留於待開立，稍後重試；已達嘗試次數上限時列為失敗。
     *
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     */
    private function later(array $record, string $message, int $now): array
    {
        if ($record['attempts'] >= self::MAX_ATTEMPTS) {
            return $this->fail($record, $message . AdminText::zh('（已嘗試 %d 次）', $record['attempts']), $now);
        }

        $delay = self::RETRY_SECONDS[min(max($record['attempts'], 1), count(self::RETRY_SECONDS)) - 1];
        $this->store->reschedule($record['id'], $message, $now + $delay, $now);

        return self::no($this->shown(static fn (): string => AdminText::sentences(AdminText::shown($message), AdminText::t('將由排程自動重試。'))));
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{ok: bool, message: string}
     */
    private function fail(array $record, string $message, int $now): array
    {
        $this->store->markFailed($record['id'], $message, $now);
        self::log('帳單 #' . $record['invoiceId'] . ' 的發票開立失敗：' . $message);

        $subject = '綠界電子發票：開立失敗（帳單 #' . $record['invoiceId'] . '）';
        $html = '<p>帳單 #' . $record['invoiceId'] . ' 的電子發票未能開立。</p>'
            . '<p>原因：' . Checkout::e($message) . '</p>'
            . '<p>請至 WHMCS 後台「Addons → 綠界 ECPay 電子發票」確認，修正資料後可重新開立。</p>';

        if ($this->config->notifyFailure && $this->notifier !== null) {
            try {
                $this->notifier->notify($subject, $html);
            } catch (\Throwable $e) {
                self::log('開立失敗的通知未能寄出（' . get_class($e) . '）');
            }
        }
        Webhook::push($this->webhook, Webhook::INVOICE, $subject, $html, $now);

        return self::no($this->shown(static fn (): string => AdminText::shown($message)));
    }

    /**
     * 與綠界的折讓紀錄同步。
     *
     * @param array<string, mixed> $record
     *
     * @return bool 是否已取得綠界的折讓清單（含查無資料）
     *
     * @throws ApiException
     */
    private function syncAllowances(array $record, int $now): bool
    {
        $reply = $this->api->call($this->config, Api::GET_ALLOWANCE_LIST, [
            'SearchType' => '1',
            'InvoiceNo' => $record['invoiceNo'],
            'Date' => self::dateOnly($record['invoiceDate']),
        ], $now);
        if ($reply['RtnCode'] === self::RTN_NO_ALLOWANCE) {
            return true;
        }
        if ($reply['RtnCode'] !== 1 || !is_array($reply['AllowanceInfo'] ?? null)) {
            return false;
        }

        foreach ($reply['AllowanceInfo'] as $info) {
            $allowanceNo = is_array($info) ? self::string($info['IA_Allow_No'] ?? null) : '';
            if ($allowanceNo === '' || strlen($allowanceNo) > 16 || self::string($info['IA_Invoice_No'] ?? null) !== $record['invoiceNo']) {
                continue;
            }

            $this->store->syncAllowance(
                $record['id'],
                $allowanceNo,
                is_numeric($info['IA_Total_Tax_Amount'] ?? null) ? (int) $info['IA_Total_Tax_Amount'] : 0,
                self::string($info['IA_Invalid_Status'] ?? null) === '1',
                $now
            );
        }

        return true;
    }

    /**
     * 取得已開立、且屬於目前特店編號的紀錄。
     *
     * @return array<string, mixed>|string 不符條件時回傳說明文字
     */
    public function issuedRecord(int $id): array|string
    {
        if (!$this->config->isConfigured()) {
            return AdminText::t('尚未完成電子發票的設定。');
        }

        $record = $this->store->find($id);
        if ($record === null || $record['status'] !== Store::ISSUED) {
            return AdminText::t('查無已開立的發票紀錄。');
        }
        if ($record['merchantId'] !== $this->config->merchantId) {
            return AdminText::t('此發票由特店編號 %s 開立，與目前的設定不同。', $record['merchantId']);
        }

        return $record;
    }

    /**
     * 發票的買方資料。啟用客戶中心的開立方式選擇時，以客戶的選擇為準。
     *
     * @param array<string, string> $client
     *
     * @throws Rejected
     */
    public function buyer(array $client, int $clientId): Buyer
    {
        return self::buyerFor($this->config, $this->data, $this->choices, $client, $clientId);
    }

    /**
     * 開立發票與客戶中心顯示目前的開立方式共用的判斷。
     *
     * @param array<string, string> $client
     *
     * @throws Rejected
     */
    public static function buyerFor(Config $config, WhmcsData $data, ?Choices $choices, array $client, int $clientId): Buyer
    {
        return Buyer::from(
            $config,
            $client,
            $data->customFields($clientId),
            $config->clientChoice ? $choices?->find($clientId) : null
        );
    }

    /**
     * 依帳單內容決定發票的金額、課稅類別與品項。
     *
     * @param array<string, mixed> $invoice
     *
     * @throws Rejected
     */
    public function draft(array $invoice): Draft
    {
        $currency = $this->data->currency($invoice['clientId']);

        $fee = $this->data->lateFee($invoice['id']);
        if ((float) $fee['amount'] > 0 && $fee['credits'] > 0) {
            throw new Rejected(AdminText::zh('帳單有滯納金與貸項通知單，無法判定應計入的滯納金，未開立。'));
        }
        if ((float) $fee['amount'] > 0 && $fee['taxed']) {
            throw new Rejected(AdminText::zh('滯納金的借項通知單另計稅額，未開立。'));
        }

        return Draft::build(
            $this->config,
            $invoice,
            $this->data->items($invoice['id']),
            $this->config->taxMode === Config::TAX_AUTO && $this->data->taxEnabled(),
            $currency,
            $currency === 'TWD' ? null : $this->data->convertedPayment($invoice['id']),
            $fee['amount']
        );
    }

    /**
     * 折讓的課稅別與可折讓餘額。混合稅率的發票須指定課稅別，餘額依該課稅別的金額計算。
     *
     * @param array<string, mixed> $record
     * @param string               $part   混合稅率發票折讓的課稅別：1 應稅、2 零稅率、3 免稅
     *
     * @return array{type: string, remaining: int, label: string}|string 不符條件時回傳說明文字
     */
    public function allowanceScope(array $record, string $part): array|string
    {
        $used = $this->store->allowanceTotalsByTax($record['id']);
        $remaining = $record['amount'] - array_sum($used);
        $tax = $record['taxType'];

        if (!Draft::isMixed($tax)) {
            // 較早版本開立的發票沒有課稅類別的紀錄，依目前的設定。
            if (!in_array($tax, [Config::TAX_TAXABLE, Config::TAX_ZERO, Config::TAX_FREE], true)) {
                $tax = $this->config->taxMode === Config::TAX_AUTO ? Config::TAX_TAXABLE : $this->config->taxMode;
            }

            return ['type' => $tax, 'remaining' => $remaining, 'label' => ''];
        }

        $other = strlen($tax) === 2 ? $tax[1] : '';
        $allowed = $other === '' ? [Config::TAX_TAXABLE, Config::TAX_ZERO, Config::TAX_FREE] : [Config::TAX_TAXABLE, $other];
        if (!in_array($part, $allowed, true)) {
            return AdminText::t('此發票為混合稅率，請選擇折讓的課稅別。');
        }
        if ($other !== '') {
            $limit = $part === Config::TAX_TAXABLE ? $record['taxableAmount'] : $record['amount'] - $record['taxableAmount'];
            $remaining = min($remaining, $limit - ($used[$part] ?? 0));
        }

        return ['type' => $part, 'remaining' => $remaining, 'label' => Draft::label($part)];
    }

    /**
     * @param array{type: string, remaining: int, label: string} $scope
     */
    public static function allowanceRange(array $scope): string
    {
        $balance = number_format(max(0, $scope['remaining']));

        return $scope['label'] === ''
            ? AdminText::t('折讓金額須介於 1 與可折讓餘額 NT$ %s 之間。', $balance)
            : AdminText::t('折讓金額須介於 1 與%1$s的可折讓餘額 NT$ %2$s 之間。', $scope['label'], $balance);
    }

    /**
     * 由綠界查得的發票資料判定課稅類別與混合稅率的應稅金額。
     *
     * @param array<string, mixed> $found
     *
     * @return array{0: string, 1: int}
     */
    private static function foundTax(array $found): array
    {
        $type = self::string($found['IIS_Tax_Type'] ?? null);
        if (in_array($type, [Config::TAX_TAXABLE, Config::TAX_ZERO, Config::TAX_FREE], true)) {
            return [$type, 0];
        }
        if ($type !== Config::TAX_MIXED) {
            return ['', 0];
        }

        $taxable = 0.0;
        $others = [];
        foreach (is_array($found['Items'] ?? null) ? $found['Items'] : [] as $item) {
            $itemType = is_array($item) ? self::string($item['ItemTaxType'] ?? null) : '';
            $itemAmount = is_array($item) && is_numeric($item['ItemAmount'] ?? null) ? (float) $item['ItemAmount'] : null;
            if ($itemAmount === null || !in_array($itemType, [Config::TAX_TAXABLE, Config::TAX_ZERO, Config::TAX_FREE], true)) {
                return [Draft::MIXED_UNKNOWN, 0];
            }

            if ($itemType === Config::TAX_TAXABLE) {
                $taxable += $itemAmount;
            } else {
                $others[$itemType] = true;
            }
        }

        return count($others) === 1 && $taxable >= 1
            ? [Config::TAX_MIXED . array_key_first($others), (int) round($taxable)]
            : [Draft::MIXED_UNKNOWN, 0];
    }

    /** 自訂編號：前綴、帳單編號、時間與隨機字元，僅含大寫英數字。 */
    private function relateNumber(int $invoiceId, int $now): string
    {
        return $this->config->prefix . $invoiceId
            . 'T' . strtoupper(base_convert((string) $now, 10, 36))
            . strtoupper(bin2hex(random_bytes(2)));
    }

    public static function describe(ApiException $e): string
    {
        if ($e->answered) {
            return $e->getMessage();
        }

        return $e->notSent ? AdminText::t('無法連線至綠界，請求未送出。') : AdminText::t('連線逾時或中斷，結果尚未確認。');
    }

    /**
     * @param array<string, mixed> $reply
     */
    public static function reply(array $reply): string
    {
        return $reply['RtnMsg'] === ''
            ? AdminText::t('綠界回覆 %d。', $reply['RtnCode'])
            : AdminText::t('綠界回覆 %1$d：%2$s。', $reply['RtnCode'], $reply['RtnMsg']);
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
     * 請求失敗時可否重試：確定未送達或遭限制頻率時可重試，其餘為結果不明。
     *
     * @return array{retry?: bool, unknown?: bool}
     */
    public static function outcome(ApiException $e): array
    {
        return $e->notSent || $e->rateLimited ? ['retry' => true] : ['unknown' => true];
    }

    /**
     * 回傳給頁面的訊息。開立過程中以頁面的語言產生。
     *
     * @param \Closure(): string $text
     */
    private function shown(\Closure $text): string
    {
        return $this->pageLocale === null ? $text() : AdminText::with($this->pageLocale, $text);
    }

    /**
     * @return array{ok: false, message: string}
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
