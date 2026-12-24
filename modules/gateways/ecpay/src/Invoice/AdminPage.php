<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;
use WhmcsEcpay\AdminUi;
use WhmcsEcpay\ApiException;
use WhmcsEcpay\Checkout;
use WhmcsEcpay\Csv;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 電子發票 addon 模組的後台頁面：發票列表、單筆紀錄與管理員操作。
 *
 * 操作以 POST 送出，並驗證綁定管理員登入階段的驗證碼。匯出為唯讀的 GET 請求。
 *
 * @see https://developers.whmcs.com/addon-modules/admin-area-output/
 */
final class AdminPage
{
    public const ACTION = 'ecpay_action';
    public const TOKEN = 'ecpay_token';

    public const EXPORT = 'export';

    private const PAGE_SIZE = 50;

    /** 列表勾選欄位的名稱前綴，其後為紀錄編號。 */
    private const PICK = 'pick_';

    /** 批次操作每次處理的筆數上限。 */
    private const BATCH_LIMIT = 20;

    /** 匯出的筆數上限。 */
    private const EXPORT_LIMIT = 5000;

    /** 發票紀錄各狀態的標籤種類。 */
    private const KINDS = [
        Store::QUEUED => AdminUi::PENDING,
        Store::FAILED => AdminUi::CLOSED,
        Store::ISSUED => AdminUi::ACTIVE,
        Store::VOID => AdminUi::INACTIVE,
    ];

    /**
     * @param string       $sessionKey 管理員登入階段的識別值，空字串時不提供操作
     * @param string       $whmcsToken WHMCS 的表單驗證碼，隨表單一併送出
     * @param list<string> $warnings   顯示於頁面上方的提醒
     * @param bool         $readOnly   目前的管理員是否僅可檢視；此時 $sessionKey 為空字串
     */
    public function __construct(
        private readonly Store $store,
        private readonly Issuer $issuer,
        private readonly WhmcsData $data,
        private readonly Config $config,
        private readonly string $sessionKey,
        private readonly string $whmcsToken = '',
        private readonly array $warnings = [],
        private readonly ?Followup $followup = null,
        private readonly ?Tracks $tracks = null,
        private readonly ?Choices $choices = null,
        private readonly bool $readOnly = false,
    ) {
    }

    /**
     * @param array<mixed> $query
     * @param array<mixed> $post
     */
    public function html(string $moduleLink, array $query, array $post, int $now): string
    {
        $notice = $this->handle($post, $now);

        $html = '<div class="ecpay-invoice">';
        foreach ($this->warnings as $warning) {
            $html .= AdminUi::box(AdminUi::INFO, '', Checkout::e($warning));
        }
        if ($notice !== null) {
            $html .= AdminUi::box(
                $notice['ok'] ? AdminUi::SUCCESS : AdminUi::ERROR,
                '',
                Checkout::e($notice['message']) . (isset($notice['url'])
                    ? ' <a href="' . Checkout::e($notice['url']) . '" target="_blank" rel="noopener noreferrer">' . AdminText::t('開啟列印頁面') . '</a>'
                    : '')
            );
        }

        $clientId = self::number($query['client'] ?? null);
        if ($clientId > 0 && $this->choices !== null) {
            return $html . $this->clientPage($moduleLink, $clientId) . '</div>';
        }

        $recordId = self::number($query['record'] ?? $post['id'] ?? null);
        $record = $recordId > 0 ? $this->store->find($recordId) : null;

        $html .= $record === null
            ? $this->listing($moduleLink, $query, $now)
            : $this->detail($moduleLink, $record);

        return $html . '</div>';
    }

    /**
     * 依列表的篩選與搜尋條件匯出發票紀錄。
     *
     * @param array<mixed> $query
     */
    public function csv(array $query): string
    {
        $filter = is_string($query['filter'] ?? null) && isset(self::filters()[$query['filter']]) ? $query['filter'] : '';
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 40, 'UTF-8') : '';

        $statuses = self::statuses();
        $rows = [];
        for ($offset = 0; $offset < self::EXPORT_LIMIT; $offset += 200) {
            $records = $this->store->page($filter, $search, 200, $offset);
            $allowed = $this->store->allowanceTotals(array_column($records, 'id'));

            foreach ($records as $record) {
                $rows[] = [
                    $record['invoiceId'],
                    $record['invoiceNo'],
                    $record['invoiceDate'],
                    $record['amount'],
                    Draft::label($record['taxType']),
                    $allowed[$record['id']] ?? 0,
                    Buyer::shown($record['buyer']),
                    $statuses[$record['status']] ?? $record['status'],
                    $record['merchantId'],
                    $record['relateNumber'],
                    AdminText::shown($record['message']),
                ];
            }
            if (count($records) < 200) {
                break;
            }
        }

        return Csv::build(
            [
                AdminText::t('帳單編號'),
                AdminText::t('發票號碼'),
                AdminText::t('開立時間'),
                AdminText::t('金額'),
                AdminText::t('課稅類別'),
                AdminText::t('折讓金額（含待買方同意）'),
                AdminText::t('買方'),
                AdminText::t('狀態'),
                AdminText::t('特店編號'),
                AdminText::t('自訂編號'),
                AdminText::t('說明'),
            ],
            $rows
        );
    }

    /**
     * @param array<mixed> $post
     *
     * @return array{ok: bool, message: string, url?: string}|null 沒有操作時回傳 null
     */
    private function handle(array $post, int $now): ?array
    {
        $action = is_string($post[self::ACTION] ?? null) ? $post[self::ACTION] : '';
        if ($action === '') {
            return null;
        }

        if ($this->readOnly) {
            return ['ok' => false, 'message' => \WhmcsEcpay\Operators::denied()];
        }

        $token = is_string($post[self::TOKEN] ?? null) ? $post[self::TOKEN] : '';
        if ($this->sessionKey === '' || !hash_equals($this->token(), $token)) {
            return ['ok' => false, 'message' => AdminText::t('頁面已逾時，請重新整理後再試。')];
        }

        $id = self::number($post['id'] ?? null);
        $reason = is_string($post['reason'] ?? null) ? $post['reason'] : '';
        $amount = self::number($post['amount'] ?? null);
        $item = is_string($post['item'] ?? null) ? $post['item'] : '';
        $part = is_string($post['tax'] ?? null) ? $post['tax'] : '';
        $allowanceId = self::number($post['allowance'] ?? null);

        // 折讓表單帶有產生時的可折讓餘額；餘額已變動（例如重新送出同一份表單）時不執行。
        if ($action === 'allowance' || $action === 'online_allowance') {
            $record = $this->store->find($id);
            $shown = $post['remaining'] ?? null;
            if (
                $record === null || !is_string($shown) || preg_match('/\A[0-9]{1,9}\z/', $shown) !== 1
                || (int) $shown !== $record['amount'] - $this->store->allowanceTotal($id)
            ) {
                return ['ok' => false, 'message' => AdminText::t('可折讓餘額已變動，未送出折讓。請確認下方的折讓紀錄後再試。')];
            }
        }

        if ($this->followup !== null) {
            $result = match ($action) {
                'print' => $this->followup->printUrl($id, self::number($post['style'] ?? null), $now),
                'notify' => $this->followup->notify($id, $allowanceId, $now),
                'reissue' => $this->followup->reissue($id, $reason, $now),
                'online_allowance' => $this->followup->onlineAllowance($id, $amount, $reason, $item, $now, $part),
                'cancel_allowance' => $this->followup->cancelAllowance($allowanceId, $reason, $now),
                default => null,
            };
            if ($result !== null) {
                return $result;
            }
        }
        if (isset(self::batchActions()[$action])) {
            return $this->batch($action, $post, $now);
        }
        if ($action === 'choice_save' || $action === 'choice_clear') {
            return $this->choose($action, $post, $now);
        }
        if ($action === 'tracks' && $this->tracks !== null) {
            try {
                return ['ok' => true, 'message' => Tracks::describe($this->tracks->check($now)) . AdminText::t('。')];
            } catch (ApiException $e) {
                return ['ok' => false, 'message' => Issuer::describe($e)];
            }
        }

        return match ($action) {
            'issue' => $this->issue(self::number($post['invoiceid'] ?? null), $now),
            'retry' => $this->issuer->retry($id, $now),
            'sync' => $this->issuer->sync($id, $now),
            'void' => $this->issuer->void($id, $reason, $now),
            'allowance' => $this->issuer->allowance($id, $amount, $reason, $item, $now, $part),
            'void_allowance' => $this->issuer->voidAllowance($allowanceId, $reason, $now),
            default => ['ok' => false, 'message' => AdminText::t('不支援的操作。')],
        };
    }

    /**
     * 儲存或清除客戶的發票開立方式。內容僅檢查格式。
     *
     * @param array<mixed> $post
     *
     * @return array{ok: bool, message: string}
     */
    private function choose(string $action, array $post, int $now): array
    {
        if ($this->choices === null || !$this->config->clientChoice) {
            return ['ok' => false, 'message' => AdminText::t('尚未啟用「%s」。', AdminText::t('客戶可於客戶中心選擇開立方式'))];
        }

        $clientId = self::number($post['client'] ?? null);
        if ($clientId < 1 || $this->data->client($clientId) === null) {
            return ['ok' => false, 'message' => AdminText::t('查無此客戶。')];
        }

        if ($action === 'choice_clear') {
            $this->choices->delete($clientId);
            self::log('已清除客戶 #' . $clientId . ' 的發票開立方式');

            return ['ok' => true, 'message' => AdminText::t('已清除客戶 #%d 的開立方式，之後依客戶資料判斷。', $clientId)];
        }

        $choice = Choices::normalize(
            is_string($post['kind'] ?? null) ? $post['kind'] : '',
            is_string($post['value'] ?? null) ? $post['value'] : '',
            is_string($post['title'] ?? null) ? $post['title'] : ''
        );
        if (is_string($choice)) {
            $errors = self::choiceErrors();

            return ['ok' => false, 'message' => $errors[$choice] ?? $errors['kind']];
        }

        $this->choices->save($clientId, $choice, $now);
        $kind = $choice['kind'];
        // Activity Log 的內容固定為中文。
        $recorded = AdminText::with(AdminText::ZH, static fn (): string => self::choiceKinds()[$kind]);
        self::log('已變更客戶 #' . $clientId . ' 的發票開立方式（' . $recorded . '）');

        return ['ok' => true, 'message' => AdminText::t('已儲存客戶 #%1$d 的開立方式：%2$s。', $clientId, self::choiceKinds()[$kind])];
    }

    /**
     * 客戶的發票開立方式與修改表單。
     */
    private function clientPage(string $moduleLink, int $clientId): string
    {
        $html = '<p><a href="' . Checkout::e($moduleLink) . '">&laquo; ' . AdminText::t('返回列表') . '</a></p>';

        $client = $this->data->client($clientId);
        if ($client === null || $this->choices === null) {
            return $html . '<p>' . AdminText::t('查無此客戶。') . '</p>';
        }

        $name = trim($client['companyname'] ?? '');
        if ($name === '') {
            $name = trim(($client['firstname'] ?? '') . ' ' . ($client['lastname'] ?? ''));
        }
        $html .= '<h2>' . AdminText::t(
            '客戶 %1$s %2$s 的發票開立方式',
            '<a href="clientssummary.php?userid=' . $clientId . '">#' . $clientId . '</a>',
            Checkout::e($name)
        ) . '</h2>';

        if (!$this->config->clientChoice) {
            return $html . '<p>'
                . AdminText::t('尚未啟用「%s」，發票依客戶資料判斷開立方式。', AdminText::t('客戶可於客戶中心選擇開立方式'))
                . '</p>';
        }

        $choice = $this->choices->find($clientId);
        try {
            $current = Buyer::shown($this->issuer->buyer($client, $clientId)->label());
        } catch (Rejected $e) {
            $current = AdminText::t('無法開立：%s', AdminText::shown($e->getMessage()));
        }

        $status = AdminUi::row([[AdminText::t('下一張發票的買方'), Checkout::e($current)]])
            . AdminUi::row([[
                AdminText::t('依據'),
                $choice === null ? AdminText::t('客戶資料（Tax ID 與 Custom Client Fields）') : AdminText::t('已指定的開立方式'),
            ]]);

        if ($this->sessionKey === '') {
            return $html . AdminUi::FORM_OPEN . $status . AdminUi::FORM_CLOSE;
        }

        $shown = $choice ?? ['kind' => Buyer::MEMBER, 'value' => '', 'title' => ''];
        $options = '';
        foreach (self::choiceKinds() as $kind => $label) {
            $options .= '<option value="' . $kind . '"' . ($kind === $shown['kind'] ? ' selected' : '') . '>' . $label . '</option>';
        }
        $action = Checkout::e($moduleLink . '&client=' . $clientId);
        $owner = '<input type="hidden" name="client" value="' . $clientId . '">';

        $html .= '<form method="post" action="' . $action . '">'
            . $this->hidden('choice_save') . $owner
            . AdminUi::FORM_OPEN
            . $status
            . AdminUi::row([[AdminText::t('開立方式'), '<select name="kind" class="form-control select-inline">' . $options . '</select>']])
            . AdminUi::row([[
                AdminText::t('內容'),
                '<input type="text" name="value" class="form-control input-inline input-200" maxlength="16" value="' . Checkout::e($shown['value']) . '"> '
                . AdminText::t('依開立方式填寫手機條碼、自然人憑證條碼、捐贈碼或統一編號；綠界電子發票載具不需填寫。'),
            ]])
            . AdminUi::row([[
                AdminText::t('發票抬頭'),
                '<input type="text" name="title" class="form-control input-inline input-300" maxlength="' . Buyer::NAME_MAX
                . '" value="' . Checkout::e($shown['title']) . '"> '
                . AdminText::t('僅用於統一編號，未填寫時使用 Company Name。'),
            ]])
            . AdminUi::FORM_CLOSE
            . AdminUi::buttons('<input type="submit" class="btn btn-primary" value="' . AdminText::t('儲存') . '">')
            . '</form>'
            . '<p>' . AdminText::t('此處僅檢查格式，不向綠界驗證。變更自下一張發票起適用。') . '</p>';

        if ($choice !== null) {
            $html .= '<form method="post" action="' . $action . '">'
                . $this->hidden('choice_clear') . $owner
                . '<input type="submit" class="btn btn-default" value="' . AdminText::t('清除，改依客戶資料判斷') . '">'
                . '</form>';
        }

        return $html;
    }

    /**
     * 對勾選的紀錄逐筆執行。綠界限制請求頻率時停止。
     *
     * @param array<mixed> $post
     *
     * @return array{ok: bool, message: string}
     */
    private function batch(string $action, array $post, int $now): array
    {
        $ids = [];
        foreach ($post as $name => $value) {
            if (is_string($name) && str_starts_with($name, self::PICK)) {
                $id = self::number(substr($name, strlen(self::PICK)));
                if ($id > 0) {
                    $ids[$id] = $id;
                }
            }
        }
        if ($ids === []) {
            return ['ok' => false, 'message' => AdminText::t('請先勾選要處理的紀錄。')];
        }

        $this->issuer->clearLimit();
        $done = 0;
        $skipped = 0;
        $failures = [];
        $handled = 0;

        foreach (array_slice(array_values($ids), 0, self::BATCH_LIMIT) as $id) {
            $handled++;
            $record = $this->store->find($id);
            if ($record === null || ($action === 'batch_retry' && $record['status'] !== Store::FAILED)) {
                $skipped++;

                continue;
            }

            $result = $action === 'batch_retry' ? $this->issuer->retry($id, $now) : $this->issuer->sync($id, $now);
            if ($result['ok']) {
                $done++;
            } else {
                $failures[] = AdminText::t('帳單 #%1$s：%2$s', $record['invoiceId'], $result['message']);
            }
            if ($this->issuer->limited()) {
                break;
            }
        }

        $message = $skipped > 0
            ? AdminText::t('成功 %1$d 筆，未成功 %2$d 筆，略過 %3$d 筆（不是開立失敗的紀錄）。', $done, count($failures), $skipped)
            : AdminText::t('成功 %1$d 筆，未成功 %2$d 筆。', $done, count($failures));
        $left = count($ids) - $handled;
        if ($this->issuer->limited()) {
            $message = AdminText::sentences($message, $left > 0
                ? AdminText::t('綠界限制請求頻率，其餘 %d 筆未處理，請於 30 分鐘後再試。', $left)
                : AdminText::t('綠界限制請求頻率，請於 30 分鐘後再試。'));
        } elseif ($left > 0) {
            $message = AdminText::sentences($message, AdminText::t('每次最多處理 %1$d 筆，其餘 %2$d 筆未處理。', self::BATCH_LIMIT, $left));
        }
        if ($failures !== []) {
            $message .= ' ' . implode(' ', array_slice($failures, 0, 5))
                . (count($failures) > 5 ? ' ' . AdminText::t('其餘請查看各筆的說明。') : '');
        }

        return ['ok' => $failures === [] && !$this->issuer->limited() && $done > 0, 'message' => $message];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function issue(int $invoiceId, int $now): array
    {
        if ($invoiceId < 1) {
            return ['ok' => false, 'message' => AdminText::t('請輸入帳單編號。')];
        }

        $queued = $this->issuer->enqueue($invoiceId, $now);
        if (!$queued['ok'] || !isset($queued['id'])) {
            return ['ok' => false, 'message' => AdminText::t('帳單 #%1$s：%2$s', $invoiceId, $queued['message'])];
        }

        $result = $this->issuer->process($queued['id'], $now);

        return ['ok' => $result['ok'], 'message' => AdminText::t('帳單 #%1$s：%2$s', $invoiceId, $result['message'])];
    }

    /**
     * @param array<mixed> $query
     */
    private function listing(string $moduleLink, array $query, int $now): string
    {
        $filters = self::filters();
        $filter = is_string($query['filter'] ?? null) && isset($filters[$query['filter']]) ? $query['filter'] : '';
        $search = is_string($query['search'] ?? null) ? mb_substr(trim($query['search']), 0, 40, 'UTF-8') : '';
        $page = max(1, self::number($query['page'] ?? null));

        $tabs = [];
        foreach ($filters as $key => $label) {
            $tabs[] = [
                'id' => (string) $key,
                'title' => AdminText::t('%1$s（%2$s）', $label, number_format($this->store->count((string) $key))),
                'href' => $moduleLink . ($key === '' ? '' : '&filter=' . $key),
            ];
        }
        $head = AdminUi::tabs($tabs, $filter);

        $html = AdminUi::FORM_OPEN;
        if ($this->sessionKey !== '') {
            $prefill = self::number($query['invoice'] ?? null);
            $html .= AdminUi::row([[
                AdminText::t('開立帳單的發票'),
                '<form method="post" action="' . Checkout::e($moduleLink) . '" style="margin:0">'
                . $this->hidden('issue')
                . '<input type="text" name="invoiceid" class="form-control input-inline input-150" inputmode="numeric" placeholder="'
                . AdminText::t('帳單編號') . '" value="' . ($prefill > 0 ? $prefill : '') . '"> '
                . '<input type="submit" class="btn btn-primary" value="' . AdminText::t('開立') . '">'
                . '</form>',
            ]]);
        }
        $html .= AdminUi::row([[
            AdminText::t('搜尋'),
            '<form method="get" action="addonmodules.php" style="margin:0">'
            . '<input type="hidden" name="module" value="' . Config::MODULE . '">'
            . ($filter === '' ? '' : '<input type="hidden" name="filter" value="' . Checkout::e($filter) . '">')
            . '<input type="text" name="search" class="form-control input-inline input-250" placeholder="' . AdminText::t('帳單編號或發票號碼')
            . '" value="' . Checkout::e($search) . '"> '
            . '<input type="submit" class="btn btn-default" value="' . AdminText::t('搜尋') . '">'
            . ' <a class="btn btn-default" href="'
            . Checkout::e($moduleLink . '&' . self::EXPORT . '=csv'
                . ($filter === '' ? '' : '&filter=' . $filter) . ($search === '' ? '' : '&search=' . rawurlencode($search)))
            . '">' . AdminText::t('匯出 CSV') . '</a></form>',
        ]]);
        if ($this->choices !== null && $this->config->clientChoice) {
            $html .= AdminUi::row([[
                AdminText::t('客戶的開立方式'),
                '<form method="get" action="addonmodules.php" style="margin:0">'
                . '<input type="hidden" name="module" value="' . Config::MODULE . '">'
                . '<input type="text" name="client" class="form-control input-inline input-150" inputmode="numeric" placeholder="'
                . AdminText::t('客戶編號') . '"> '
                . '<input type="submit" class="btn btn-default" value="' . AdminText::t('查看') . '">'
                . '</form>',
            ]]);
        }
        $tracks = $this->trackLine($moduleLink);
        if ($tracks !== '') {
            $html .= AdminUi::row([[AdminText::t('字軌存量'), $tracks]]);
        }
        $html .= AdminUi::FORM_CLOSE;

        $total = $this->store->count($filter, $search);
        $records = $this->store->page($filter, $search, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);
        if ($records === []) {
            return $head . AdminUi::pane($html . '<p>' . AdminText::t('沒有符合條件的紀錄。') . '</p>');
        }

        $invoiceIds = array_values(array_unique(array_column($records, 'invoiceId')));
        $statuses = $this->data->statuses($invoiceIds);
        $refunded = $this->data->refunded($invoiceIds);
        $allowed = $this->store->allowanceTotals(array_column($records, 'id'));

        $batch = $this->sessionKey !== '';
        $base = $moduleLink . ($filter === '' ? '' : '&filter=' . $filter) . ($search === '' ? '' : '&search=' . rawurlencode($search));
        if ($batch) {
            $html .= '<form method="post" action="' . Checkout::e($base . ($page > 1 ? '&page=' . $page : '')) . '">'
                . '<input type="hidden" name="' . self::TOKEN . '" value="' . $this->token() . '">'
                . ($this->whmcsToken === '' ? '' : '<input type="hidden" name="token" value="' . Checkout::e($this->whmcsToken) . '">');
        }

        $html .= AdminUi::TABLE_OPEN . '<tr>'
            . ($batch
                ? '<th width="20"><input type="checkbox" title="' . AdminText::t('全選') . '" aria-label="' . AdminText::t('全選')
                    . '" onclick="var b=this.form.querySelectorAll(\'input[data-ecpay-pick]\');'
                    . 'for(var i=0;i<b.length;i++){b[i].checked=this.checked;}"></th>'
                : '')
            . '<th>' . AdminText::t('帳單') . '</th><th>' . AdminText::t('發票號碼') . '</th><th>' . AdminText::t('開立時間')
            . '</th><th>' . AdminText::t('金額') . '</th>'
            . '<th>' . AdminText::t('買方') . '</th><th>' . AdminText::t('狀態') . '</th><th>' . AdminText::t('說明')
            . '</th><th></th></tr>';
        $labels = self::statuses();
        foreach ($records as $record) {
            $invoiceStatus = $statuses[$record['invoiceId']] ?? '';
            $note = AdminText::shown($record['message']);
            $covered = $allowed[$record['id']] ?? 0;
            $back = Store::refundedTwd($record, $refunded[$record['invoiceId']] ?? 0.0);
            $pending = $back - $covered;
            if ($record['status'] === Store::ISSUED && $pending >= 1) {
                $note = trim(AdminText::sentences(
                    AdminText::t('帳單已退款 NT$ %1$s，尚有 NT$ %2$s 未折讓。', number_format($back), number_format($pending)),
                    $note
                ));
            } elseif ($record['status'] === Store::ISSUED && $invoiceStatus !== 'Paid' && $covered < $record['amount']) {
                $note = trim(AdminText::sentences(
                    AdminText::t('帳單狀態為 %s，請確認是否作廢或折讓。', $invoiceStatus === '' ? AdminText::t('已刪除') : $invoiceStatus),
                    $note
                ));
            } elseif ($record['status'] === Store::QUEUED && $record['nextTryAt'] !== null && $record['nextTryAt'] > $now) {
                $note = trim($note . ' ' . AdminText::t('下次嘗試：%s', self::time($record['nextTryAt'])));
            }

            $html .= '<tr>'
                . ($batch
                    ? '<td><input type="checkbox" data-ecpay-pick="1" name="' . self::PICK . $record['id'] . '" value="1" aria-label="'
                        . AdminText::t('選取帳單 #%s', $record['invoiceId']) . '"></td>'
                    : '')
                . '<td><a href="invoices.php?action=edit&amp;id=' . $record['invoiceId'] . '">#' . $record['invoiceId'] . '</a></td>'
                . '<td>' . Checkout::e($record['invoiceNo']) . '</td>'
                . '<td>' . Checkout::e($record['invoiceDate']) . '</td>'
                . '<td>' . ($record['amount'] > 0 ? 'NT$ ' . number_format($record['amount']) : '') . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e(Buyer::shown($record['buyer'])) . '</td>'
                . '<td>' . AdminUi::label($labels[$record['status']] ?? $record['status'], self::KINDS[$record['status']] ?? AdminUi::INACTIVE) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($note) . '</td>'
                . '<td><a href="' . Checkout::e($moduleLink . '&record=' . $record['id']) . '">' . AdminText::t('管理') . '</a></td>'
                . '</tr>';
        }
        $html .= AdminUi::TABLE_CLOSE;
        if ($batch) {
            $options = '';
            foreach (self::batchActions() as $value => $label) {
                $options .= '<option value="' . $value . '">' . $label . '</option>';
            }
            $html .= '<div style="margin:10px 0">' . AdminText::t('勾選的紀錄：')
                . '<select name="' . self::ACTION . '" class="form-control select-inline">' . $options . '</select> '
                . '<input type="submit" class="btn btn-default" value="' . AdminText::t('執行') . '"> '
                . AdminText::t('每次最多 %d 筆。', self::BATCH_LIMIT) . '</div></form>';
        }

        $pages = (int) ceil($total / self::PAGE_SIZE);
        if ($pages > 1) {
            $step = static fn (string $class, bool $usable, int $target, string $text): string => '<li class="' . $class . ($usable ? '' : ' disabled') . '">'
                . ($usable ? '<a href="' . Checkout::e($base . '&page=' . $target) . '">' . $text . '</a>' : '<span>' . $text . '</span>')
                . '</li>';
            $html .= '<ul class="pager">'
                . $step('previous', $page > 1, $page - 1, '&laquo; ' . AdminText::t('上一頁'))
                . '<li>' . AdminText::t('第 %1$d / %2$d 頁', $page, $pages) . '</li>'
                . $step('next', $page < $pages, $page + 1, AdminText::t('下一頁') . ' &raquo;')
                . '</ul>';
        }

        return $head . AdminUi::pane($html . '<p>' . AdminText::sentences(
            AdminText::t('開立時間為臺灣時間。待開立的發票由 WHMCS 排程開立。'),
            AdminText::t('「待處理」為已開立，但帳單已退款且尚未折讓，或帳單已不是 Paid 狀態的發票。')
        ) . '</p>');
    }

    private function trackLine(string $moduleLink): string
    {
        if ($this->tracks === null || !$this->config->isConfigured()) {
            return '';
        }

        $latest = $this->tracks->latest();
        $text = $latest === null
            ? AdminText::t('尚未查詢字軌存量。')
            : AdminText::t('%1$s（%2$s 查詢）', Tracks::describe($latest), self::time($latest['checkedAt']));
        $low = $latest !== null && $this->config->trackThreshold > 0 && $latest['active'] < $this->config->trackThreshold;

        $html = '<span' . ($low ? ' class="textred"' : '') . '>' . Checkout::e($text) . '</span> ';
        if ($this->sessionKey !== '') {
            $html .= '<form method="post" action="' . Checkout::e($moduleLink) . '" style="display:inline-block;margin:0">'
                . $this->hidden('tracks')
                . '<input type="submit" class="btn btn-default btn-sm" value="' . AdminText::t('查詢字軌') . '">'
                . '</form>';
        }

        return $html;
    }

    /**
     * @param array<string, mixed> $record
     */
    private function detail(string $moduleLink, array $record): string
    {
        $statuses = $this->data->statuses([$record['invoiceId']]);
        $invoiceStatus = $statuses[$record['invoiceId']] ?? AdminText::t('已刪除');
        $allowances = $this->store->allowances($record['id']);
        $covered = $this->store->allowanceTotal($record['id']);
        $remaining = $record['amount'] - $covered;
        $own = $record['merchantId'] === $this->config->merchantId;
        $refunded = Store::refundedTwd($record, $this->data->refunded([$record['invoiceId']])[$record['invoiceId']] ?? 0.0);
        $parts = $record['status'] === Store::ISSUED ? $this->taxParts($record) : [];
        $suggest = $record['status'] === Store::ISSUED ? min($remaining, max(0, $refunded - $covered)) : 0;
        $action = Checkout::e($moduleLink . '&record=' . $record['id']);

        $rows = [
            [AdminText::t('帳單'), AdminText::t(
                '%1$s（%2$s）',
                '<a href="invoices.php?action=edit&amp;id=' . $record['invoiceId'] . '">#' . $record['invoiceId'] . '</a>',
                Checkout::e($invoiceStatus)
            )],
            [AdminText::t('狀態'), AdminUi::label(self::statuses()[$record['status']] ?? $record['status'], self::KINDS[$record['status']] ?? AdminUi::INACTIVE)],
            [AdminText::t('發票號碼'), Checkout::e($record['invoiceNo'])],
            [AdminText::t('隨機碼'), Checkout::e($record['randomNumber'])],
            [AdminText::t('開立時間'), Checkout::e($record['invoiceDate'])],
            [AdminText::t('金額'), $record['amount'] > 0 ? 'NT$ ' . number_format($record['amount']) : ''],
            [AdminText::t('課稅類別'), Checkout::e(self::taxSummary($record))],
            [AdminText::t('買方'), Checkout::e(Buyer::shown($record['buyer'])) . $this->choiceLink($moduleLink, $record['invoiceId'])],
            [AdminText::t('特店編號'), Checkout::e($record['merchantId'])],
            [AdminText::t('自訂編號'), Checkout::e($record['relateNumber'])],
            [AdminText::t('嘗試次數'), (string) $record['attempts']],
            [AdminText::t('說明'), Checkout::e(AdminText::shown($record['message']))],
        ];

        $html = '<p><a href="' . Checkout::e($moduleLink) . '">&laquo; ' . AdminText::t('返回列表') . '</a></p>';
        if ($suggest > 0) {
            $html .= AdminUi::box(AdminUi::INFO, '', AdminText::t(
                '此帳單已退款 NT$ %1$s，已折讓 NT$ %2$s，尚有 NT$ %3$s 未處理。請開立折讓；全額退款且發票尚未跨期時，亦可作廢發票。',
                number_format($refunded),
                number_format($covered),
                number_format($suggest)
            ));
        }
        $html .= AdminUi::FORM_OPEN;
        foreach (array_chunk(array_values(array_filter($rows, static fn (array $row): bool => $row[1] !== '')), 2) as $pair) {
            $html .= AdminUi::row($pair);
        }
        $html .= AdminUi::FORM_CLOSE;

        if ($allowances !== []) {
            $html .= '<h2>' . AdminText::t('折讓') . '</h2>'
                . AdminUi::TABLE_OPEN . '<tr>'
                . '<th>' . AdminText::t('折讓單號') . '</th><th>' . AdminText::t('金額') . '</th><th>'
                . AdminText::t('原因') . '</th><th>' . AdminText::t('狀態') . '</th><th></th></tr>';
            $states = self::allowanceStatuses();
            foreach ($allowances as $allowance) {
                $form = '';
                $usable = $own && $record['status'] === Store::ISSUED && $this->sessionKey !== '';
                if ($usable && $allowance['status'] === Store::ISSUED) {
                    $form = $this->allowanceForm(
                        $action,
                        'void_allowance',
                        $record['id'],
                        $allowance['id'],
                        AdminText::t('作廢原因'),
                        AdminText::t('作廢折讓')
                    );
                } elseif ($usable && $allowance['status'] === Store::PENDING && $this->followup !== null) {
                    $form = $this->allowanceForm(
                        $action,
                        'cancel_allowance',
                        $record['id'],
                        $allowance['id'],
                        AdminText::t('取消原因'),
                        AdminText::t('取消折讓')
                    );
                }
                if ($usable && $this->followup !== null && in_array($allowance['status'], [Store::ISSUED, Store::PENDING], true)) {
                    $form .= ' <form method="post" action="' . $action . '" style="display:inline-block;margin:0">'
                        . $this->hidden('notify', $record['id'])
                        . '<input type="hidden" name="allowance" value="' . $allowance['id'] . '">'
                        . '<input type="submit" class="btn btn-default btn-sm" value="'
                        . ($allowance['status'] === Store::PENDING ? AdminText::t('重寄同意通知') : AdminText::t('寄送通知')) . '">'
                        . '</form>';
                }

                $status = $states[$allowance['status']] ?? $allowance['status'];
                if ($allowance['status'] === Store::PENDING) {
                    $status .= AdminText::t('（期限 %s）', self::time($allowance['createdAt'] + Followup::CONSENT_SECONDS));
                }

                $html .= '<tr><td>' . Checkout::e($allowance['allowanceNo']) . '</td>'
                    . '<td>NT$ ' . number_format($allowance['amount'])
                    . ($parts !== [] && $allowance['taxType'] !== '' ? AdminText::t('（%s）', Checkout::e(Draft::label($allowance['taxType']))) : '')
                    . '</td>'
                    . '<td' . AdminUi::LEFT . '>' . Checkout::e(AdminText::phrase($allowance['reason'], [RefundHandler::REASON, AllowanceNotice::REASON])) . '</td>'
                    . '<td>' . Checkout::e($status) . '</td>'
                    . '<td>' . $form . '</td></tr>';
            }
            $html .= AdminUi::TABLE_CLOSE;
        }

        if ($this->sessionKey === '') {
            return $html . ($this->readOnly ? '' : '<p>' . AdminText::t('取不到管理員的登入階段，無法提供操作。') . '</p>');
        }

        $form = fn (string $name, string $body): string => '<form method="post" action="' . $action . '" style="margin:0">'
            . $this->hidden($name, $record['id']) . $body . '</form>';
        $text = static fn (string $name, int $width, int $max, string $placeholder, string $value = ''): string
            => '<input type="text" name="' . $name . '" class="form-control input-inline input-' . $width . '" maxlength="' . $max
            . '" placeholder="' . $placeholder . '"' . ($value === '' ? '' : ' value="' . Checkout::e($value) . '"') . '> ';
        $submit = static fn (string $label, string $class = 'btn-default'): string
            => '<input type="submit" class="btn ' . $class . '" value="' . $label . '"> ';

        $html .= '<h2>' . AdminText::t('操作') . '</h2>' . AdminUi::FORM_OPEN;

        $html .= AdminUi::row([[
            AdminText::t('查詢'),
            $form('sync', $submit(AdminText::t('向綠界查詢')) . AdminText::t('以自訂編號查詢發票，並更新作廢狀態與折讓紀錄。')),
        ]]);

        if ($record['status'] === Store::QUEUED || $record['status'] === Store::FAILED) {
            $html .= AdminUi::row([[
                AdminText::t('開立'),
                $form('retry', $submit($record['status'] === Store::FAILED ? AdminText::t('重新開立') : AdminText::t('立即開立'), 'btn-primary')),
            ]]);
        }

        if ($record['status'] === Store::ISSUED && $own) {
            $html .= AdminUi::row([[
                AdminText::t('作廢'),
                $form(
                    'void',
                    $text('reason', 250, 20, AdminText::t('作廢原因（20 字以內）')) . $submit(AdminText::t('作廢發票'), 'btn-danger')
                    . AdminText::t('已折讓的發票須先作廢折讓才能作廢。跨期的發票無法作廢時請改開折讓。')
                ),
            ]]);

            if ($remaining > 0) {
                $fields = '<input type="hidden" name="remaining" value="' . $remaining . '">'
                    . '<input type="text" name="amount" class="form-control input-inline input-100" inputmode="numeric" placeholder="'
                    . AdminText::t('金額') . '" value="' . ($suggest > 0 ? $suggest : '') . '"> '
                    . $text('reason', 200, 50, AdminText::t('折讓原因'))
                    . $text('item', 200, 100, AdminText::t('品名'), $this->config->itemName);
                $balance = AdminText::t('可折讓餘額 NT$ %s', number_format($remaining));
                if ($parts !== []) {
                    $options = '';
                    $balances = [];
                    foreach ($parts as $code => $part) {
                        $options .= '<option value="' . $code . '">' . Checkout::e($part['label']) . '</option>';
                        $balances[] = $part['label'] . ' NT$ ' . number_format(max(0, $part['remaining']));
                    }
                    $fields .= '<select name="tax" class="form-control select-inline" title="' . AdminText::t('折讓的課稅別') . '">' . $options . '</select> ';
                    $balance .= AdminText::t('（%s）', Checkout::e(implode(AdminText::t('、'), $balances)));
                }

                $html .= AdminUi::row([[
                    AdminText::t('紙本折讓'),
                    $form('allowance', $fields . $submit(AdminText::t('開立折讓')) . $balance)
                    . '<div style="margin-top:4px">' . AdminText::t('紙本折讓開立後須將折讓單交買方簽回留存。') . '</div>',
                ]]);

                if ($this->followup !== null && $this->followup->onlineAllowanceAvailable()) {
                    $html .= AdminUi::row([[
                        AdminText::t('線上折讓'),
                        $form('online_allowance', $fields . $submit(AdminText::t('送出線上折讓')))
                        . '<div style="margin-top:4px">'
                        . AdminText::t('線上折讓由綠界寄送通知信至客戶的電子信箱，買方於 72 小時內同意後才成立，同意前可取消。') . '</div>',
                    ]]);
                }
            }

            if ($this->followup !== null) {
                $html .= AdminUi::row([[
                    AdminText::t('註銷重開'),
                    $form('reissue', $text('reason', 250, 20, AdminText::t('註銷原因（20 字以內）')) . $submit(AdminText::t('註銷重開')))
                    . '<div style="margin-top:4px">' . AdminText::sentences(
                        AdminText::t('以客戶目前的資料與帳單內容重新開立，發票號碼與開立時間不變。用於買方資料有誤時。'),
                        AdminText::t('註銷重開後，須待綠界更新上傳狀態才能作廢。')
                    ) . '</div>',
                ]]);
            }
        }

        if ($this->followup !== null && $own && in_array($record['status'], [Store::ISSUED, Store::VOID], true)) {
            if ($record['status'] === Store::ISSUED && Followup::printable($record['buyer'])) {
                $options = '';
                foreach (Followup::printStyles() as $style => $label) {
                    $options .= '<option value="' . $style . '">' . Checkout::e($label) . '</option>';
                }
                $html .= AdminUi::row([[
                    AdminText::t('列印發票'),
                    $form(
                        'print',
                        '<select name="style" class="form-control select-inline">' . $options . '</select> '
                        . $submit(AdminText::t('取得列印網址')) . AdminText::t('網址由綠界產生，1 小時內有效。')
                    ),
                ]]);
            }

            $html .= AdminUi::row([[
                AdminText::t('通知信'),
                $form(
                    'notify',
                    $submit($record['status'] === Store::ISSUED ? AdminText::t('重寄發票開立通知') : AdminText::t('重寄發票作廢通知'))
                    . AdminText::t('由綠界寄至客戶目前的電子信箱。綠界測試環境不寄送通知。')
                ),
            ]]);
        }
        $html .= AdminUi::FORM_CLOSE;

        if ($record['status'] === Store::ISSUED && !$own) {
            $html .= '<p>'
                . AdminText::t('此發票由特店編號 %s 開立，與目前的設定不同，無法於此作廢或折讓。', Checkout::e($record['merchantId']))
                . '</p>';
        }

        return $html;
    }

    /**
     * 混合稅率發票可折讓的課稅別與各自的餘額。非混合稅率時為空陣列。
     *
     * @param array<string, mixed> $record
     *
     * @return array<int, array{label: string, remaining: int}> 以課稅別為鍵
     */
    private function taxParts(array $record): array
    {
        if (!Draft::isMixed($record['taxType'])) {
            return [];
        }

        $parts = [];
        foreach ([Config::TAX_TAXABLE, Config::TAX_ZERO, Config::TAX_FREE] as $code) {
            $scope = $this->issuer->allowanceScope($record, $code);
            if (is_array($scope)) {
                $parts[$code] = ['label' => $scope['label'], 'remaining' => $scope['remaining']];
            }
        }

        return $parts;
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function taxSummary(array $record): string
    {
        $label = Draft::label($record['taxType']);
        if ($label === '' || strlen($record['taxType']) !== 2) {
            return $label;
        }

        return AdminText::t(
            '%1$s：應稅 NT$ %2$s、%3$s NT$ %4$s',
            $label,
            number_format($record['taxableAmount']),
            Draft::label($record['taxType'][1]),
            number_format($record['amount'] - $record['taxableAmount'])
        );
    }

    private function allowanceForm(string $action, string $name, int $recordId, int $allowanceId, string $placeholder, string $button): string
    {
        return '<form method="post" action="' . $action . '" style="display:inline-block;margin:0">'
            . $this->hidden($name, $recordId)
            . '<input type="hidden" name="allowance" value="' . $allowanceId . '">'
            . '<input type="text" name="reason" class="form-control input-inline input-150" maxlength="20" placeholder="' . $placeholder . '"> '
            . '<input type="submit" class="btn btn-default btn-sm" value="' . $button . '">'
            . '</form>';
    }

    private function hidden(string $action, int $id = 0): string
    {
        return '<input type="hidden" name="' . self::ACTION . '" value="' . $action . '">'
            . '<input type="hidden" name="' . self::TOKEN . '" value="' . $this->token() . '">'
            . ($id > 0 ? '<input type="hidden" name="id" value="' . $id . '">' : '')
            . ($this->whmcsToken === '' ? '' : '<input type="hidden" name="token" value="' . Checkout::e($this->whmcsToken) . '">');
    }

    /** 驗證碼綁定管理員的登入階段。 */
    private function token(): string
    {
        return hash_hmac(
            'sha256',
            Config::MODULE . '|' . $this->sessionKey,
            $this->config->merchantId . '|' . $this->config->hashKey . '|' . $this->config->hashIv
        );
    }

    /** 明細頁連至客戶開立方式的連結；未啟用或查無帳單時為空字串。 */
    private function choiceLink(string $moduleLink, int $invoiceId): string
    {
        if ($this->choices === null || !$this->config->clientChoice) {
            return '';
        }

        $clientId = $this->data->invoiceOwner($invoiceId);

        return $clientId < 1
            ? ''
            : ' - <a href="' . Checkout::e($moduleLink . '&client=' . $clientId) . '">' . AdminText::t('客戶的開立方式') . '</a>';
    }

    /** @return array<string, string> 批次操作 */
    private static function batchActions(): array
    {
        return [
            'batch_retry' => AdminText::t('重新開立（限開立失敗）'),
            'batch_sync' => AdminText::t('向綠界查詢'),
        ];
    }

    /** @return array<string, string> 列表的篩選條件 */
    private static function filters(): array
    {
        return [
            '' => AdminText::t('全部'),
            Store::QUEUED => AdminText::t('待開立'),
            Store::FAILED => AdminText::t('開立失敗'),
            Store::ISSUED => AdminText::t('已開立'),
            Store::VOID => AdminText::t('已作廢'),
            Store::ATTENTION => AdminText::t('待處理'),
        ];
    }

    /** @return array<string, string> 發票紀錄的狀態 */
    private static function statuses(): array
    {
        return [
            Store::QUEUED => AdminText::t('待開立'),
            Store::FAILED => AdminText::t('開立失敗'),
            Store::ISSUED => AdminText::t('已開立'),
            Store::VOID => AdminText::t('已作廢'),
        ];
    }

    /** @return array<string, string> 折讓的狀態 */
    private static function allowanceStatuses(): array
    {
        return [
            Store::ISSUED => AdminText::t('已開立'),
            Store::VOID => AdminText::t('已作廢'),
            Store::PENDING => AdminText::t('待買方同意'),
            Store::CANCELLED => AdminText::t('已取消'),
            Store::EXPIRED => AdminText::t('逾期未同意'),
        ];
    }

    /** @return array<string, string> 客戶可指定的開立方式 */
    private static function choiceKinds(): array
    {
        return [
            Buyer::MEMBER => AdminText::t('綠界電子發票載具'),
            Buyer::MOBILE => AdminText::t('手機條碼載具'),
            Buyer::CITIZEN => AdminText::t('自然人憑證載具'),
            Buyer::DONATION => AdminText::t('捐贈'),
            Buyer::COMPANY => AdminText::t('統一編號'),
        ];
    }

    /** @return array<string, string> Choices::normalize() 的錯誤代碼對應的說明 */
    private static function choiceErrors(): array
    {
        return [
            'barcode' => AdminText::t('手機條碼格式不符，須為「/」加 7 碼英數字或符號。'),
            'certificate' => AdminText::t('自然人憑證條碼格式不符，須為 2 碼英文字母加 14 碼數字。'),
            'love_code' => AdminText::t('捐贈碼格式不符，須為 3 至 7 碼數字。'),
            'tax_id' => AdminText::t('統一編號格式不符或檢查碼錯誤。'),
            'kind' => AdminText::t('請選擇開立方式。'),
        ];
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 電子發票：' . $message);
        }
    }

    private static function number(mixed $value): int
    {
        $text = is_scalar($value) ? trim((string) $value) : '';

        return ctype_digit($text) && strlen($text) <= 9 ? (int) $text : 0;
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
