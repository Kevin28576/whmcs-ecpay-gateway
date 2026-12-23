<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 營利事業統一編號的檢查碼驗證。
 *
 * 各碼依序乘以 1、2、1、2、1、2、4、1，乘積的十位數與個位數相加後加總，
 * 總和可被 5 整除為正確；第 7 碼為 7 時，總和加 1 後可被 5 整除亦為正確。
 */
final class TaxId
{
    private const WEIGHTS = [1, 2, 1, 2, 1, 2, 4, 1];

    public static function valid(string $id): bool
    {
        if (preg_match('/\A[0-9]{8}\z/', $id) !== 1) {
            return false;
        }

        $sum = 0;
        foreach (self::WEIGHTS as $index => $weight) {
            $product = (int) $id[$index] * $weight;
            $sum += intdiv($product, 10) + $product % 10;
        }

        return $sum % 5 === 0 || ($id[6] === '7' && ($sum + 1) % 5 === 0);
    }
}
