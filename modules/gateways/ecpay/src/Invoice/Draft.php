<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 依帳單內容決定發票的金額、課稅類別與品項。
 *
 * 課稅類別為固定值時，整張發票使用同一類別。依 WHMCS 的稅額判定時，
 * 帳單項目有課稅（Taxed 且帳單稅率大於 0）者為應稅，其餘為設定的零稅率或免稅；
 * 兩者並存時為混合稅率（TaxType 9），須經綠界核可。
 *
 * 外幣帳單以經由綠界換算收款的新臺幣金額開立，品項金額依同一比例換算。
 *
 * 滯納金為含稅金額，計入發票金額並另列一個品項。依 WHMCS 的稅額判定時，滯納金一律為應稅。
 *
 * @see https://developers.ecpay.com.tw/7896/
 */
final class Draft
{
    public const MIXED_ZERO = '92';
    public const MIXED_FREE = '93';
    /** 混合稅率，但應稅金額不明（由綠界查得的發票）。 */
    public const MIXED_UNKNOWN = '9';

    /** 營業稅率（%）。依 WHMCS 的稅額判定時，帳單的稅率須與此相同。 */
    public const TAX_RATE = 5.0;

    /** 滯納金的品名。 */
    public const LATE_FEE_NAME = '逾期滯納金';

    /**
     * @param string                     $taxCode       1、2、3；混合稅率為 92（應稅與零稅率）或 93（應稅與免稅）
     * @param int                        $taxableAmount 混合稅率時的應稅金額，其餘為 0
     * @param int                        $baseCents     外幣帳單的帳單幣別金額（分），新臺幣帳單為 0
     * @param list<array<string, mixed>> $items
     */
    private function __construct(
        public readonly int $amount,
        public readonly string $taxCode,
        public readonly int $taxableAmount,
        public readonly int $baseCents,
        public readonly array $items,
    ) {
    }

    /** 綠界的 TaxType。 */
    public function taxType(): string
    {
        return $this->taxCode[0];
    }

    public function hasZeroRate(): bool
    {
        return str_contains($this->taxCode, Config::TAX_ZERO);
    }

    /** 課稅類別於後台目前語言的名稱。 */
    public static function label(string $taxCode): string
    {
        return match ($taxCode) {
            Config::TAX_TAXABLE => AdminText::t('應稅'),
            Config::TAX_ZERO => AdminText::t('零稅率'),
            Config::TAX_FREE => AdminText::t('免稅'),
            self::MIXED_ZERO => AdminText::t('混合（應稅與零稅率）'),
            self::MIXED_FREE => AdminText::t('混合（應稅與免稅）'),
            self::MIXED_UNKNOWN => AdminText::t('混合'),
            default => '',
        };
    }

    /** 課稅類別的中文名稱，用於發票品項與寫入紀錄的說明。 */
    private static function taxName(string $taxCode): string
    {
        return AdminText::with(AdminText::ZH, static fn (): string => self::label($taxCode));
    }

    public static function isMixed(string $taxCode): bool
    {
        return $taxCode !== '' && $taxCode[0] === '9';
    }

    /**
     * @param array{id: int, total: string, subtotal: string, credit: string, tax: string, tax2: string, taxRate: string, taxRate2: string} $invoice
     * @param list<array{description: string, amount: string, taxed: bool}>                                                               $lines
     * @param bool                                                                                                                         $taxEnabled WHMCS 是否啟用稅務設定
     * @param string                                                                                                                       $currency   帳單的幣別代碼
     * @param array{twd: int, cents: int, currency: string}|null                                                                           $paid       外幣帳單經由綠界換算收款的合計
     * @param string                                                                                                                       $lateFee    帳單的滯納金（帳單幣別，含稅）
     *
     * @throws Rejected 無法開立時
     */
    public static function build(
        Config $config,
        array $invoice,
        array $lines,
        bool $taxEnabled,
        string $currency = 'TWD',
        ?array $paid = null,
        string $lateFee = '0',
    ): self {
        $factor = 1.0;
        $baseCents = 0;
        $fee = is_numeric($lateFee) ? max(0.0, round((float) $lateFee, 2)) : 0.0;
        $charged = $fee > 0 ? number_format((float) $invoice['total'] + $fee, 2, '.', '') : $invoice['total'];
        $amount = Payload::amount($charged);

        if ($currency !== 'TWD') {
            $total = (int) round((float) $charged * 100);
            if ($paid === null || $paid['cents'] < 1 || $paid['twd'] < 1 || $paid['currency'] !== $currency) {
                throw new Rejected(AdminText::zh(
                    '帳單以 %s 計價，且查無經由綠界換算為新臺幣的收款紀錄，未開立。',
                    $currency === '' ? AdminText::zh('未知幣別') : $currency
                ));
            }
            if ($paid['cents'] !== $total) {
                throw new Rejected(AdminText::zh('帳單以 %s 計價，經由綠界換算收款的金額與帳單總額不符，未開立。', $currency));
            }

            $amount = $paid['twd'];
            $baseCents = $paid['cents'];
            $factor = $paid['twd'] * 100 / $paid['cents'];
        }
        if ($amount < 1) {
            throw new Rejected(AdminText::zh('帳單金額為 0，不開立發票。'));
        }

        $rate = (float) $invoice['taxRate'] + (float) $invoice['taxRate2'];
        $rows = self::rows($invoice, $lines, $factor, $rate / 100);
        $feeCents = (int) round($fee * $factor * 100);
        if ($feeCents > 0) {
            $rows[] = ['name' => self::LATE_FEE_NAME, 'cents' => $feeCents, 'taxed' => true];
        }
        $listable = $config->listItems && (float) $invoice['credit'] <= 0.004
            && count($lines) + ($feeCents > 0 ? 1 : 0) <= Payload::MAX_ITEMS;

        if ($config->taxMode !== Config::TAX_AUTO) {
            return new self($amount, $config->taxMode, 0, $baseCents, self::listed($config, $listable ? $rows : [], $amount, $config->taxMode));
        }

        if (!$taxEnabled) {
            throw new Rejected(AdminText::zh('WHMCS 未啟用 Tax Configuration 的 Tax Support，無法依稅額判定課稅類別。'));
        }
        if ($rate > 0 && abs($rate - self::TAX_RATE) > 0.005) {
            throw new Rejected(AdminText::zh(
                '帳單的稅率為 %s%%，與營業稅率 5%% 不同，未開立。',
                rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.')
            ));
        }

        $taxable = 0;
        $untaxed = 0;
        foreach ($rows as $row) {
            if ($row['taxed']) {
                $taxable += $row['cents'];
            } else {
                $untaxed += $row['cents'];
            }
        }

        if ($taxable <= 0 && $untaxed <= 0) {
            $type = $rate > 0 ? Config::TAX_TAXABLE : $config->untaxedType;

            return new self($amount, $type, 0, $baseCents, self::listed($config, [], $amount, $type));
        }
        if ($taxable <= 0 || $untaxed <= 0 || $amount < 2) {
            $type = $taxable >= $untaxed ? Config::TAX_TAXABLE : $config->untaxedType;

            return new self($amount, $type, 0, $baseCents, self::listed($config, $listable ? $rows : [], $amount, $type));
        }

        if (!$config->mixedTax) {
            throw new Rejected(AdminText::zh('帳單同時含應稅與%s的項目，尚未啟用混合稅率發票，未開立。', self::taxName($config->untaxedType)));
        }

        $taxableAmount = min($amount - 1, max(1, (int) round($amount * $taxable / ($taxable + $untaxed))));

        return new self(
            $amount,
            Config::TAX_MIXED . $config->untaxedType,
            $taxableAmount,
            $baseCents,
            self::mixed($config, $listable ? $rows : [], $amount, $taxableAmount)
        );
    }

    /**
     * 帳單各項目換算為含稅的新臺幣金額。未稅計價的課稅項目加上稅額；金額為 0 的項目不列入。
     *
     * @param array{id: int, total: string, subtotal: string, credit: string, tax: string, tax2: string, taxRate: string, taxRate2: string} $invoice
     * @param list<array{description: string, amount: string, taxed: bool}>                                                               $lines
     *
     * @return list<array{name: string, cents: int, taxed: bool}>
     */
    private static function rows(array $invoice, array $lines, float $factor, float $rate): array
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += (float) $line['amount'];
        }

        $tax = (float) $invoice['tax'] + (float) $invoice['tax2'];
        $exclusive = $tax > 0.004 && abs($sum - (float) $invoice['subtotal']) < 0.006;

        $rows = [];
        foreach ($lines as $line) {
            $value = (float) $line['amount'];
            if ($exclusive && $line['taxed']) {
                $value *= 1 + $rate;
            }

            $cents = (int) round($value * $factor * 100);
            if ($cents !== 0) {
                $rows[] = ['name' => $line['description'], 'cents' => $cents, 'taxed' => $line['taxed'] && $rate > 0];
            }
        }

        return $rows;
    }

    /**
     * 單一課稅類別的品項。各項合計與發票金額的尾差併入金額最大的項目；
     * 沒有可列出的項目或差距超過尾差時，合併為單一品項。
     *
     * @param list<array{name: string, cents: int, taxed: bool}> $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function listed(Config $config, array $rows, int $amount, string $taxType): array
    {
        $rows = self::fit($rows, $amount * 100);
        if ($rows === null) {
            return [Payload::item($config, 1, $config->itemName, $amount * 100, $taxType)];
        }

        $items = [];
        foreach ($rows as $index => $row) {
            $items[] = Payload::item($config, $index + 1, self::name($config, $row['name']), $row['cents'], $taxType);
        }

        return $items;
    }

    /**
     * 混合稅率的品項。應稅與非應稅的項目各自調整至該類別的金額；
     * 任一類別無法逐項列出時，每個類別合併為一個品項。
     *
     * @param list<array{name: string, cents: int, taxed: bool}> $rows
     *
     * @return list<array<string, mixed>>
     */
    private static function mixed(Config $config, array $rows, int $amount, int $taxableAmount): array
    {
        $taxed = self::fit(array_filter($rows, static fn (array $row): bool => $row['taxed']), $taxableAmount * 100);
        $other = self::fit(array_filter($rows, static fn (array $row): bool => !$row['taxed']), ($amount - $taxableAmount) * 100);

        if ($taxed === null || $other === null) {
            return [
                Payload::item($config, 1, $config->itemName . '（應稅）', $taxableAmount * 100, Config::TAX_TAXABLE),
                Payload::item(
                    $config,
                    2,
                    $config->itemName . '（' . self::taxName($config->untaxedType) . '）',
                    ($amount - $taxableAmount) * 100,
                    $config->untaxedType
                ),
            ];
        }

        // 維持帳單項目原本的順序。
        $merged = $taxed + $other;
        ksort($merged);

        $items = [];
        foreach ($merged as $row) {
            $items[] = Payload::item(
                $config,
                count($items) + 1,
                self::name($config, $row['name']),
                $row['cents'],
                $row['taxed'] ? Config::TAX_TAXABLE : $config->untaxedType
            );
        }

        return $items;
    }

    /**
     * 將尾差併入金額最大的一列，使合計等於目標金額。
     *
     * @param array<int, array{name: string, cents: int, taxed: bool}> $rows
     *
     * @return array<int, array{name: string, cents: int, taxed: bool}>|null 沒有資料或差距超過尾差時為 null
     */
    private static function fit(array $rows, int $target): ?array
    {
        if ($rows === []) {
            return null;
        }

        $difference = $target - array_sum(array_column($rows, 'cents'));
        if (abs($difference) > 100 + count($rows)) {
            return null;
        }
        if ($difference !== 0) {
            $largest = array_key_first($rows);
            foreach ($rows as $index => $row) {
                if (abs($row['cents']) > abs($rows[$largest]['cents'])) {
                    $largest = $index;
                }
            }
            $rows[$largest]['cents'] += $difference;
            if ($rows[$largest]['cents'] === 0) {
                return null;
            }
        }

        return $rows;
    }

    private static function name(Config $config, string $name): string
    {
        $name = Payload::text($name, Payload::ITEM_NAME_MAX);

        return $name === '' ? $config->itemName : $name;
    }
}
