<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use PDO;
use WhmcsEcpay\BaseAmount;
use WhmcsEcpay\TradeStore;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 開立發票所需的 WHMCS 資料：帳單、帳單項目、滯納金、客戶與客戶的 Custom Client Fields。
 */
final class WhmcsData
{
    /** 滯納金於借項通知單項目的類型。 */
    private const LATE_FEE = 'invoice_late_fee';

    /** tblaccounts 是否有 billingnoteid 欄位（WHMCS 9 的借項與貸項通知單）；尚未查詢時為 null。 */
    private ?bool $billingNotes = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromWhmcs(): self
    {
        return new self(\WHMCS\Database\Capsule::connection()->getPdo());
    }

    /**
     * @return array{id: int, clientId: int, status: string, total: string, subtotal: string, credit: string, tax: string, tax2: string, taxRate: string, taxRate2: string}|null
     */
    public function invoice(int $invoiceId): ?array
    {
        $row = $this->row('SELECT * FROM tblinvoices WHERE id = ? LIMIT 1', [$invoiceId]);
        if ($row === null) {
            return null;
        }

        return [
            'id' => $invoiceId,
            'clientId' => (int) ($row['userid'] ?? 0),
            'status' => (string) ($row['status'] ?? ''),
            'total' => (string) ($row['total'] ?? '0'),
            'subtotal' => (string) ($row['subtotal'] ?? '0'),
            'credit' => (string) ($row['credit'] ?? '0'),
            'tax' => (string) ($row['tax'] ?? '0'),
            'tax2' => (string) ($row['tax2'] ?? '0'),
            'taxRate' => (string) ($row['taxrate'] ?? '0'),
            'taxRate2' => (string) ($row['taxrate2'] ?? '0'),
        ];
    }

    /**
     * @return list<array{description: string, amount: string, taxed: bool}>
     */
    public function items(int $invoiceId): array
    {
        $statement = $this->run('SELECT description, amount, taxed FROM tblinvoiceitems WHERE invoiceid = ? ORDER BY id ASC', [$invoiceId]);

        return array_map(static fn (array $row): array => [
            'description' => (string) ($row['description'] ?? ''),
            'amount' => (string) ($row['amount'] ?? '0'),
            'taxed' => (int) ($row['taxed'] ?? 0) === 1,
        ], $statement->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * 帳單的滯納金。WHMCS 9 將滯納金記於借項通知單，不計入帳單的 Total，也不在帳單項目內。
     *
     * 僅計入狀態為 closed 的借項通知單，同一張通知單只計一次。
     * 沒有借項通知單的 WHMCS 版本，金額為 0。
     *
     * @return array{amount: string, taxed: bool, credits: int} amount 為帳單幣別的金額；taxed 為通知單另計稅額；credits 為帳單的貸項通知單張數
     */
    public function lateFee(int $invoiceId): array
    {
        $none = ['amount' => '0.00', 'taxed' => false, 'credits' => 0];
        if (!$this->hasBillingNotes()) {
            return $none;
        }

        $notes = '(SELECT billingnoteid FROM tblaccounts WHERE invoiceid = ? AND billingnoteid > 0)';
        $rows = $this->run(
            'SELECT n.tax, n.tax2, i.amount
               FROM tblbillingnoteitems i
               JOIN tblbillingnotes n ON n.id = i.billingnote_id
              WHERE i.type = ? AND n.note_type = ? AND n.status = ? AND n.id IN ' . $notes,
            [self::LATE_FEE, 'debit', 'closed', $invoiceId]
        )->fetchAll(PDO::FETCH_ASSOC);

        $amount = 0.0;
        $taxed = false;
        foreach ($rows as $row) {
            $amount += (float) $row['amount'];
            $taxed = $taxed || abs((float) $row['tax']) + abs((float) $row['tax2']) > 0.004;
        }
        if (round($amount, 2) <= 0) {
            return $none;
        }

        $credits = $this->row(
            'SELECT COUNT(*) AS notes FROM tblbillingnotes n WHERE n.note_type = ? AND n.id IN ' . $notes,
            ['credit', $invoiceId]
        );

        return [
            'amount' => number_format(round($amount, 2), 2, '.', ''),
            'taxed' => $taxed,
            'credits' => $credits === null ? 0 : (int) $credits['notes'],
        ];
    }

    /**
     * @return array<string, string>|null 客戶資料，鍵為 tblclients 的欄位名稱
     */
    public function client(int $clientId): ?array
    {
        $row = $this->row('SELECT * FROM tblclients WHERE id = ? LIMIT 1', [$clientId]);
        if ($row === null) {
            return null;
        }

        $client = [];
        foreach ($row as $key => $value) {
            if (is_scalar($value)) {
                $client[$key] = (string) $value;
            }
        }

        return $client;
    }

    /** 客戶的幣別代碼；查不到時回傳空字串。 */
    public function currency(int $clientId): string
    {
        $row = $this->row(
            'SELECT c.code FROM tblclients u JOIN tblcurrencies c ON c.id = u.currency WHERE u.id = ? LIMIT 1',
            [$clientId]
        );

        return $row === null ? '' : strtoupper((string) $row['code']);
    }

    /**
     * 客戶的 Custom Client Fields。欄位名稱含「|」時取其前段，並轉為小寫作為鍵。
     *
     * @return array<string, string>
     */
    public function customFields(int $clientId): array
    {
        try {
            $rows = $this->run(
                "SELECT f.fieldname, v.value
                   FROM tblcustomfields f
                   JOIN tblcustomfieldsvalues v ON v.fieldid = f.id
                  WHERE f.type = 'client' AND v.relid = ?",
                [$clientId]
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        $fields = [];
        foreach ($rows as $row) {
            $name = trim(explode('|', (string) $row['fieldname'], 2)[0]);
            if ($name !== '') {
                $fields[mb_strtolower($name, 'UTF-8')] = (string) $row['value'];
            }
        }

        return $fields;
    }

    /**
     * 各帳單目前的狀態。
     *
     * @param list<int> $invoiceIds
     *
     * @return array<int, string>
     */
    public function statuses(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        $rows = $this->run(
            'SELECT id, status FROM tblinvoices WHERE id IN (' . implode(', ', array_fill(0, count($invoiceIds), '?')) . ')',
            $invoiceIds
        )->fetchAll(PDO::FETCH_ASSOC);

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[(int) $row['id']] = (string) $row['status'];
        }

        return $statuses;
    }

    /**
     * 各帳單已退款的金額（tblaccounts 的 amountout 合計）。讀取失敗時視為沒有退款。
     * 借項與貸項通知單的紀錄不計入。
     *
     * @param list<int> $invoiceIds
     *
     * @return array<int, float> 以帳單編號為鍵，金額為帳單的幣別，僅含有退款的帳單
     */
    public function refunded(array $invoiceIds): array
    {
        if ($invoiceIds === []) {
            return [];
        }

        try {
            $rows = $this->run(
                'SELECT invoiceid, SUM(amountout) AS total FROM tblaccounts
                  WHERE invoiceid IN (' . implode(', ', array_fill(0, count($invoiceIds), '?')) . ')'
                    . ($this->hasBillingNotes() ? ' AND billingnoteid = 0' : '') . '
                  GROUP BY invoiceid',
                $invoiceIds
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        $refunded = [];
        foreach ($rows as $row) {
            $amount = round((float) $row['total'], 2);
            if ($amount > 0) {
                $refunded[(int) $row['invoiceid']] = $amount;
            }
        }

        return $refunded;
    }

    /** WHMCS 的 Tax Configuration 是否啟用 Tax Support。 */
    public function taxEnabled(): bool
    {
        try {
            $row = $this->row('SELECT value FROM tblconfiguration WHERE setting = ? LIMIT 1', ['TaxEnabled']);
        } catch (\Throwable) {
            return false;
        }

        return $row !== null && in_array(strtolower(trim((string) $row['value'])), ['on', '1', 'true', 'yes'], true);
    }

    /**
     * 外幣帳單經由綠界換算為新臺幣收款的合計。
     *
     * @return array{twd: int, cents: int, currency: string}|null 沒有換算收款的紀錄，或各筆的幣別不一致時為 null
     */
    public function convertedPayment(int $invoiceId): ?array
    {
        try {
            $rows = $this->run(
                'SELECT trade_amt, base_amount FROM ' . TradeStore::TABLE . '
                  WHERE invoice_id = ? AND status IN (?, ?) AND base_amount <> ?',
                [$invoiceId, TradeStore::STATUS_PAID, TradeStore::STATUS_PROCESSING, '']
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        $twd = 0;
        $cents = 0;
        $currency = '';
        foreach ($rows as $row) {
            $base = BaseAmount::parse((string) $row['base_amount']);
            if ($base === null || ($currency !== '' && $base->currency !== $currency)) {
                return null;
            }

            $currency = $base->currency;
            $cents += $base->cents;
            $twd += (int) $row['trade_amt'];
        }

        return $currency === '' ? null : ['twd' => $twd, 'cents' => $cents, 'currency' => $currency];
    }

    /** 帳單所屬的客戶編號；查無帳單時為 0。 */
    public function invoiceOwner(int $invoiceId): int
    {
        $row = $this->row('SELECT userid FROM tblinvoices WHERE id = ? LIMIT 1', [$invoiceId]);

        return $row === null ? 0 : (int) ($row['userid'] ?? 0);
    }

    /**
     * 使用者（Users）對客戶帳戶是否具有指定的權限。帳戶擁有者具有全部權限。
     *
     * 讀取 tblusers_clients 的 owner 與 permissions（以逗號分隔的權限代碼）。
     * 查無關聯或無法讀取時回傳 false。
     */
    public function userPermitted(int $userId, int $clientId, string $permission): bool
    {
        if ($userId < 1 || $clientId < 1) {
            return false;
        }

        try {
            $row = $this->row(
                'SELECT owner, permissions FROM tblusers_clients WHERE auth_user_id = ? AND client_id = ? LIMIT 1',
                [$userId, $clientId]
            );
        } catch (\Throwable) {
            return false;
        }
        if ($row === null) {
            return false;
        }
        if ((int) ($row['owner'] ?? 0) === 1) {
            return true;
        }

        return in_array($permission, array_map('trim', explode(',', (string) ($row['permissions'] ?? ''))), true);
    }

    /** 於帳單備註加上一行文字；已有相同內容時不重複加入。 */
    public function appendNote(int $invoiceId, string $line): void
    {
        $row = $this->row('SELECT notes FROM tblinvoices WHERE id = ? LIMIT 1', [$invoiceId]);
        if ($row === null) {
            return;
        }

        $notes = (string) ($row['notes'] ?? '');
        if (str_contains($notes, $line)) {
            return;
        }

        $this->run('UPDATE tblinvoices SET notes = ? WHERE id = ?', [ltrim($notes . "\n" . $line, "\n"), $invoiceId]);
    }

    /** 將帳單備註中的一行文字換成另一行；備註沒有該行文字時不變更。 */
    public function replaceNote(int $invoiceId, string $line, string $replacement): void
    {
        $row = $this->row('SELECT notes FROM tblinvoices WHERE id = ? LIMIT 1', [$invoiceId]);
        $notes = $row === null ? '' : (string) ($row['notes'] ?? '');
        if ($line === '' || !str_contains($notes, $line) || str_contains($notes, $replacement)) {
            return;
        }

        $position = (int) strpos($notes, $line);
        $this->run(
            'UPDATE tblinvoices SET notes = ? WHERE id = ?',
            [substr($notes, 0, $position) . $replacement . substr($notes, $position + strlen($line)), $invoiceId]
        );
    }

    private function hasBillingNotes(): bool
    {
        return $this->billingNotes ??= self::billingNotes($this->pdo);
    }

    /**
     * tblaccounts 是否有 billingnoteid 欄位（WHMCS 9 的借項與貸項通知單）。
     *
     * @throws \Throwable 無法讀取 tblaccounts 時
     */
    public static function billingNotes(PDO $pdo): bool
    {
        $statement = $pdo->query('SELECT * FROM tblaccounts WHERE 1 = 0');
        if ($statement === false) {
            throw new \RuntimeException('Database query failed');
        }

        $found = false;
        for ($index = 0; $index < $statement->columnCount(); $index++) {
            $meta = $statement->getColumnMeta($index);
            $found = $found || (is_array($meta) && strtolower($meta['name']) === 'billingnoteid');
        }
        $statement->closeCursor();

        return $found;
    }

    /**
     * @param list<mixed> $args
     *
     * @return array<string, mixed>|null
     */
    private function row(string $sql, array $args): ?array
    {
        $row = $this->run($sql, $args)->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param list<mixed> $args
     */
    private function run(string $sql, array $args): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false || $statement->execute($args) === false) {
            throw new \RuntimeException('Database query failed');
        }

        return $statement;
    }
}
