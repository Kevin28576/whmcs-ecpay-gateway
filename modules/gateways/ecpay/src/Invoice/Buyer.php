<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;
use WhmcsEcpay\Lang;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 發票的買方資料：統一編號、捐贈、手機條碼、自然人憑證或綠界電子發票載具。
 *
 * @see https://developers.ecpay.com.tw/7896/
 */
final class Buyer
{
    public const COMPANY = 'company';
    public const DONATION = 'donation';
    public const MOBILE = 'mobile';
    public const CITIZEN = 'citizen';
    public const MEMBER = 'member';

    public const NAME_MAX = 60;

    private const ADDRESS_MAX = 100;
    private const EMAIL_MAX = 80;

    private function __construct(
        public readonly string $kind,
        public readonly string $email,
        public readonly string $identifier = '',
        public readonly string $name = '',
        public readonly string $address = '',
        public readonly string $loveCode = '',
        public readonly string $barcode = '',
        public readonly string $certificate = '',
    ) {
    }

    /**
     * 客戶已於客戶中心選擇開立方式時依其選擇；否則依序判斷統一編號、捐贈碼、手機條碼、自然人憑證，
     * 皆未提供時存入綠界電子發票載具。
     *
     * @param array<string, string> $client 客戶資料（tblclients 的欄位）
     * @param array<string, string> $fields 客戶的 Custom Client Fields，以小寫的欄位名稱為鍵
     * @param array{kind: string, value: string, title: string}|null $choice 客戶於客戶中心選擇的開立方式
     *
     * @throws Rejected 資料格式不符
     */
    public static function from(Config $config, array $client, array $fields, ?array $choice = null): self
    {
        $email = trim($client['email'] ?? '');
        if ($email === '' || strlen($email) > self::EMAIL_MAX || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new Rejected(AdminText::zh('客戶沒有可用的電子信箱，無法開立發票。'));
        }

        if ($choice !== null) {
            return self::chosen($client, $email, $choice);
        }

        $taxId = self::taxId($config, $client, $fields);
        if ($taxId !== '') {
            return self::company($client, $email, $taxId, '');
        }

        $loveCode = self::field($fields, $config->loveCodeField);
        if ($loveCode !== '') {
            if (!self::validLoveCode($loveCode)) {
                throw new Rejected(AdminText::zh('捐贈碼須為 3 至 7 碼數字。'));
            }

            return new self(self::DONATION, $email, loveCode: $loveCode);
        }

        $barcode = self::field($fields, $config->barcodeField);
        if ($barcode !== '') {
            return new self(self::MOBILE, $email, barcode: self::barcode($barcode)
                ?? throw new Rejected(AdminText::zh('手機條碼格式不符，須為「/」加 7 碼英數字或符號。')));
        }

        $certificate = self::field($fields, $config->citizenField);
        if ($certificate !== '') {
            return new self(self::CITIZEN, $email, certificate: self::certificate($certificate)
                ?? throw new Rejected(AdminText::zh('自然人憑證條碼格式不符，須為 2 碼英文字母加 14 碼數字。')));
        }

        return new self(self::MEMBER, $email);
    }

    /** 手機條碼轉為大寫；格式不符時回傳 null。 */
    public static function barcode(string $value): ?string
    {
        $value = strtoupper(trim($value));

        return preg_match('/\A\/[0-9A-Z+\-.]{7}\z/', $value) === 1 ? $value : null;
    }

    /** 自然人憑證條碼轉為大寫；格式不符時回傳 null。 */
    public static function certificate(string $value): ?string
    {
        $value = strtoupper(trim($value));

        return preg_match('/\A[A-Z]{2}[0-9]{14}\z/', $value) === 1 ? $value : null;
    }

    public static function validLoveCode(string $value): bool
    {
        return preg_match('/\A[0-9]{3,7}\z/', $value) === 1;
    }

    /**
     * 開立發票 API 的買方欄位。
     *
     * 有統一編號時，有地址即列印紙本（Print=1），沒有地址則存入綠界電子發票載具。
     *
     * @return array<string, string>
     */
    public function fields(): array
    {
        $print = $this->kind === self::COMPANY && $this->name !== '' && $this->address !== '';

        return [
            'CustomerIdentifier' => $this->identifier,
            'CustomerName' => $this->name,
            'CustomerAddr' => $print ? $this->address : '',
            'CustomerPhone' => '',
            'CustomerEmail' => $this->email,
            'Print' => $print ? '1' : '0',
            'Donation' => $this->kind === self::DONATION ? '1' : '0',
            'LoveCode' => $this->loveCode,
            'CarrierType' => match (true) {
                $print, $this->kind === self::DONATION => '',
                $this->kind === self::MOBILE => '3',
                $this->kind === self::CITIZEN => '2',
                default => '1',
            },
            'CarrierNum' => $this->kind === self::CITIZEN ? $this->certificate : $this->barcode,
        ];
    }

    /** 改存綠界電子發票載具，用於手機條碼或捐贈碼不存在時。 */
    public function asMember(): self
    {
        return new self(self::MEMBER, $this->email);
    }

    /**
     * 顯示於客戶中心的開立方式，依客戶的語言。自然人憑證條碼僅顯示末 4 碼。
     *
     * @param list<array{code: string, name: string}> $donees 「捐贈機構」設定的清單
     */
    public function describe(string $locale, array $donees): string
    {
        switch ($this->kind) {
            case self::COMPANY:
                return $this->name === ''
                    ? Lang::get($locale, 'choice_line_company', ['value' => $this->identifier])
                    : Lang::get($locale, 'choice_line_company_title', ['value' => $this->identifier, 'title' => $this->name]);
            case self::DONATION:
                foreach ($donees as $donee) {
                    if ($donee['code'] === $this->loveCode) {
                        return Lang::get($locale, 'choice_line_donee', ['name' => $donee['name'], 'value' => $this->loveCode]);
                    }
                }

                return Lang::get($locale, 'choice_line_donation', ['value' => $this->loveCode]);
            case self::MOBILE:
                return Lang::get($locale, 'choice_line_mobile', ['value' => $this->barcode]);
            case self::CITIZEN:
                return Lang::get($locale, 'choice_line_citizen', ['value' => substr($this->certificate, -4)]);
            default:
                return Lang::get($locale, 'choice_line_member');
        }
    }

    /** 顯示於後台的買方類型。 */
    public function label(): string
    {
        return match ($this->kind) {
            self::COMPANY => '統一編號 ' . $this->identifier,
            self::DONATION => '捐贈 ' . $this->loveCode,
            self::MOBILE => '手機條碼',
            self::CITIZEN => '自然人憑證',
            default => '綠界載具',
        };
    }

    /**
     * 紀錄的買方類型於後台目前語言的文字。存入資料表的內容固定為 label() 的格式。
     */
    public static function shown(string $label): string
    {
        $note = '';
        foreach (['手機條碼' => AdminText::t('（手機條碼不存在）'), '捐贈碼' => AdminText::t('（捐贈碼不存在）')] as $what => $text) {
            $suffix = '（' . $what . '不存在）';
            if (str_ends_with($label, $suffix)) {
                $label = substr($label, 0, -strlen($suffix));
                $note = $text;
            }
        }

        return match (true) {
            str_starts_with($label, '統一編號 ') => AdminText::t('統一編號 %s', substr($label, strlen('統一編號 '))),
            str_starts_with($label, '捐贈 ') => AdminText::t('捐贈 %s', substr($label, strlen('捐贈 '))),
            $label === '手機條碼' => AdminText::t('手機條碼'),
            $label === '自然人憑證' => AdminText::t('自然人憑證'),
            $label === '綠界載具' => AdminText::t('綠界載具'),
            default => $label,
        } . $note;
    }

    /** 由後台顯示的買方類型還原種類。 */
    public static function kindOf(string $label): string
    {
        return match (true) {
            str_starts_with($label, '統一編號') => self::COMPANY,
            str_starts_with($label, '捐贈') => self::DONATION,
            str_starts_with($label, '手機條碼') => self::MOBILE,
            str_starts_with($label, '自然人憑證') => self::CITIZEN,
            default => self::MEMBER,
        };
    }

    /**
     * @param array<string, string>                            $client
     * @param array{kind: string, value: string, title: string} $choice
     *
     * @throws Rejected
     */
    private static function chosen(array $client, string $email, array $choice): self
    {
        $value = trim($choice['value']);

        switch ($choice['kind']) {
            case self::COMPANY:
                if (!TaxId::valid($value)) {
                    throw new Rejected(AdminText::zh('統一編號須為 8 碼數字且檢查碼正確。'));
                }

                return self::company($client, $email, $value, $choice['title']);
            case self::DONATION:
                if (!self::validLoveCode($value)) {
                    throw new Rejected(AdminText::zh('捐贈碼須為 3 至 7 碼數字。'));
                }

                return new self(self::DONATION, $email, loveCode: $value);
            case self::MOBILE:
                return new self(self::MOBILE, $email, barcode: self::barcode($value)
                    ?? throw new Rejected(AdminText::zh('手機條碼格式不符，須為「/」加 7 碼英數字或符號。')));
            case self::CITIZEN:
                return new self(self::CITIZEN, $email, certificate: self::certificate($value)
                    ?? throw new Rejected(AdminText::zh('自然人憑證條碼格式不符，須為 2 碼英文字母加 14 碼數字。')));
            default:
                return new self(self::MEMBER, $email);
        }
    }

    /**
     * @param array<string, string> $client
     */
    private static function company(array $client, string $email, string $taxId, string $title): self
    {
        $title = Payload::text($title, self::NAME_MAX);
        $company = Payload::text($client['companyname'] ?? '', self::NAME_MAX);
        $person = Payload::text(self::personName($client), self::NAME_MAX);

        return new self(
            self::COMPANY,
            $email,
            identifier: $taxId,
            name: match (true) {
                $title !== '' => $title,
                $company !== '' => $company,
                default => $person,
            },
            address: self::address($client),
        );
    }

    /**
     * 客戶的姓名。
     *
     * 姓與名皆為漢字時姓在前，中間不加空格；其他情況為名、空格、姓。僅有其中一欄時使用該欄。
     *
     * @param array<string, string> $client
     */
    public static function personName(array $client): string
    {
        $first = Payload::text($client['firstname'] ?? '', self::NAME_MAX);
        $last = Payload::text($client['lastname'] ?? '', self::NAME_MAX);

        if (preg_match('/\A\p{Han}+\z/u', $first) === 1 && preg_match('/\A\p{Han}+\z/u', $last) === 1) {
            return $last . $first;
        }

        return trim($first . ' ' . $last);
    }

    /**
     * 指定 Custom Client Fields 的欄位時，內容須為正確的統一編號。
     * 使用客戶資料的 Tax ID 欄位時，僅 8 碼數字視為統一編號，其他內容（如其他國家的稅籍編號）略過。
     *
     * @param array<string, string> $client
     * @param array<string, string> $fields
     */
    private static function taxId(Config $config, array $client, array $fields): string
    {
        if ($config->taxIdField !== '') {
            $value = self::field($fields, $config->taxIdField);
            if ($value === '') {
                return '';
            }
            if (!TaxId::valid($value)) {
                throw new Rejected(AdminText::zh('統一編號須為 8 碼數字且檢查碼正確。'));
            }

            return $value;
        }

        $value = trim($client['tax_id'] ?? '');
        if (preg_match('/\A[0-9]{8}\z/', $value) !== 1) {
            return '';
        }
        if (!TaxId::valid($value)) {
            throw new Rejected(AdminText::zh('統一編號的檢查碼不正確。'));
        }

        return $value;
    }

    /**
     * @param array<string, string> $fields
     */
    private static function field(array $fields, string $name): string
    {
        if ($name === '') {
            return '';
        }

        return trim($fields[mb_strtolower($name, 'UTF-8')] ?? '');
    }

    /**
     * @param array<string, string> $client
     */
    private static function address(array $client): string
    {
        $parts = [];
        foreach (['postcode', 'state', 'city', 'address1', 'address2'] as $key) {
            $part = trim($client[$key] ?? '');
            if ($part !== '') {
                $parts[] = $part;
            }
        }

        return Payload::text(implode(' ', $parts), self::ADDRESS_MAX);
    }
}
