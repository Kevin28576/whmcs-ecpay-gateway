<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\ApiException;
use WhmcsEcpay\Lang;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 客戶中心的發票開立方式表單。
 *
 * 先選擇用途（個人、公司、捐贈），再填寫該用途的欄位；僅採用所選用途的欄位。
 * 由機構選單選擇的捐贈碼以設定的清單為準。
 * 儲存前檢查格式；啟用載具驗證時，另向綠界確認手機條碼與捐贈碼存在。
 * 綠界無法回應或該客戶的驗證次數已達上限時，僅檢查格式。
 *
 * 表單的欄位名稱皆加上 ecpay_，以免與同一頁其他表單的欄位相同。
 *
 * @see https://developers.ecpay.com.tw/7886/
 * @see https://developers.ecpay.com.tw/7891/
 */
final class ChoiceForm
{
    public const ACTION = 'ecpay_action';
    public const TOKEN = 'ecpay_token';
    public const SAVE = 'choice';

    /** 表單欄位名稱的開頭。 */
    public const PREFIX = 'ecpay_';

    /** 網址中帳單編號的參數名稱，用於顯示返回帳單的連結。 */
    public const INVOICE = 'ecpay_invoice';

    /** 表單送出的欄位，不含開頭。 */
    private const NAMES = ['use', 'carrier', 'barcode', 'certificate', 'tax_id', 'title', 'donee', 'love_code'];

    private const VALUE_MAX = 200;

    /** 發票用途。個人再依存放方式決定開立方式，公司與捐贈各對應一種。 */
    private const PERSONAL = 'personal';
    private const USES = [self::PERSONAL, Buyer::COMPANY, Buyer::DONATION];
    private const CARRIERS = [Buyer::MEMBER, Buyer::MOBILE, Buyer::CITIZEN];

    /** 機構選單中「其他機構」的值。 */
    private const OTHER = 'other';

    /** 各開立方式對應的輸入欄名稱。 */
    private const FIELDS = [
        Buyer::MOBILE => 'barcode',
        Buyer::CITIZEN => 'certificate',
        Buyer::DONATION => 'love_code',
        Buyer::COMPANY => 'tax_id',
    ];

    /** 樣板使用的文字，對應 Lang 的 choice_ 項目。 */
    private const TEXTS = [
        'intro', 'use', 'carrier', 'member_hint', 'barcode', 'barcode_hint', 'certificate', 'certificate_hint',
        'tax_id', 'tax_id_hint', 'invoice_title', 'title_hint', 'donee', 'donee_empty', 'love_code', 'love_code_hint',
        'donation_hint', 'save',
    ];

    /**
     * @param string $sessionKey 客戶登入階段的識別值，空字串時不提供表單
     */
    public function __construct(
        private readonly Choices $choices,
        private readonly Config $config,
        private readonly ?Api $api,
        private readonly string $sessionKey,
    ) {
    }

    /**
     * 處理送出的表單，並回傳樣板使用的變數。
     *
     * @param array<string, string> $post
     * @param int $invoiceId 客戶由帳單頁前來時的帳單編號；已確認屬於該客戶，否則為 0
     *
     * @return array<string, mixed>|null 無法提供表單時回傳 null
     */
    public function view(int $clientId, array $post, string $locale, int $now, int $invoiceId = 0): ?array
    {
        $result = $this->submit($clientId, $post, $locale, $now);

        return $this->show($clientId, $locale, $result['notice'] ?? null, $result['entered'] ?? null, $invoiceId);
    }

    /**
     * 處理送出的表單。
     *
     * @param array<string, string> $post
     * @param bool $permitted 登入的使用者是否可變更開立方式；否時不儲存
     *
     * @return array{notice: array{ok: bool, message: string}, entered: array<string, string>|null}|null
     *         非儲存的請求或無法提供表單時回傳 null；entered 為未儲存時客戶輸入的內容
     */
    public function submit(int $clientId, array $post, string $locale, int $now, bool $permitted = true): ?array
    {
        if ($clientId < 1 || $this->sessionKey === '' || ($post[self::ACTION] ?? '') !== self::SAVE) {
            return null;
        }

        $fields = self::fields($post);
        $error = $permitted ? $this->save($clientId, $post[self::TOKEN] ?? '', $fields, $now) : 'permission';

        return [
            'notice' => [
                'ok' => $error === null,
                'message' => Lang::get($locale, $error === null ? 'choice_saved' : 'choice_error_' . $error),
            ],
            'entered' => $error === null ? null : $fields,
        ];
    }

    /**
     * 樣板使用的變數，含表單的 HTML。
     *
     * @param array{ok: bool, message: string}|null $notice  儲存的結果
     * @param array<string, string>|null            $entered 未儲存時客戶輸入的內容；null 時顯示已儲存的選擇
     * @param int $invoiceId 客戶由帳單頁前來時的帳單編號；已確認屬於該客戶，否則為 0
     *
     * @return array<string, mixed>|null 無法提供表單時回傳 null
     */
    public function show(int $clientId, string $locale, ?array $notice = null, ?array $entered = null, int $invoiceId = 0): ?array
    {
        if ($clientId < 1 || $this->sessionKey === '') {
            return null;
        }

        $shown = $entered ?? $this->stored($clientId);
        $use = in_array($shown['use'] ?? '', self::USES, true) ? $shown['use'] : self::PERSONAL;
        $carrier = in_array($shown['carrier'] ?? '', self::CARRIERS, true) ? $shown['carrier'] : Buyer::MEMBER;
        $donee = $shown['donee'] ?? '';

        $uses = [];
        foreach (self::USES as $value) {
            $uses[] = ['value' => $value, 'label' => Lang::get($locale, 'choice_use_' . $value), 'selected' => $value === $use];
        }
        $carriers = [];
        foreach (self::CARRIERS as $value) {
            $carriers[] = ['value' => $value, 'label' => Lang::get($locale, 'invoice_buyer_' . $value), 'selected' => $value === $carrier];
        }
        $donees = [];
        foreach ($this->config->donees as $item) {
            $donees[] = [
                'value' => $item['code'],
                'label' => $item['name'] . '（' . $item['code'] . '）',
                'selected' => $item['code'] === $donee,
            ];
        }
        if ($donees !== []) {
            $donees[] = ['value' => self::OTHER, 'label' => Lang::get($locale, 'choice_donee_other'), 'selected' => $donee === self::OTHER];
        }

        $values = [];
        foreach ([...array_values(self::FIELDS), 'title'] as $field) {
            $values[$field] = $shown[$field] ?? '';
        }

        $text = ['heading' => Lang::get($locale, 'choice_title')];
        foreach (self::TEXTS as $key) {
            $text[$key] = Lang::get($locale, 'choice_' . $key);
        }

        $names = [];
        foreach (self::NAMES as $name) {
            $names[$name] = self::PREFIX . $name;
        }

        $view = [
            'action' => self::url($invoiceId) . '#' . ChoiceHtml::ANCHOR,
            'actionName' => self::ACTION,
            'actionValue' => self::SAVE,
            'tokenName' => self::TOKEN,
            'token' => $this->token($clientId),
            'names' => $names,
            'uses' => $uses,
            'carriers' => $carriers,
            'donees' => $donees,
            'values' => $values,
            'notice' => $notice,
            'back' => $invoiceId > 0
                ? ['url' => 'viewinvoice.php?id=' . $invoiceId, 'label' => Lang::get($locale, 'choice_back', ['invoice' => $invoiceId])]
                : null,
            'text' => $text,
        ];

        return $view + ['html' => ChoiceHtml::render($view)];
    }

    /** 電子發票頁的網址；帶帳單編號時頁面顯示返回帳單的連結。 */
    public static function url(int $invoiceId = 0): string
    {
        return 'index.php?m=' . Config::MODULE . ($invoiceId > 0 ? '&' . self::INVOICE . '=' . $invoiceId : '');
    }

    /**
     * 表單送出的欄位，去除名稱的開頭。
     *
     * @param array<string, string> $post
     *
     * @return array<string, string>
     */
    private static function fields(array $post): array
    {
        $fields = [];
        foreach (self::NAMES as $name) {
            if (isset($post[self::PREFIX . $name])) {
                $fields[$name] = mb_substr($post[self::PREFIX . $name], 0, self::VALUE_MAX, 'UTF-8');
            }
        }

        return $fields;
    }

    /**
     * 已儲存的選擇於表單各欄位的內容。
     *
     * @return array<string, string>
     */
    private function stored(int $clientId): array
    {
        $choice = $this->choices->find($clientId);
        if ($choice === null) {
            return [];
        }

        $kind = $choice['kind'];
        if ($kind === Buyer::DONATION && in_array($choice['value'], array_column($this->config->donees, 'code'), true)) {
            return ['use' => $kind, 'donee' => $choice['value']];
        }

        return [
            'use' => in_array($kind, self::CARRIERS, true) ? self::PERSONAL : $kind,
            'carrier' => $kind,
            'donee' => $kind === Buyer::DONATION ? self::OTHER : '',
            'title' => $choice['title'],
        ] + (isset(self::FIELDS[$kind]) ? [self::FIELDS[$kind] => $choice['value']] : []);
    }

    /**
     * 依用途取得開立方式與內容。其他用途的欄位不採用。
     *
     * @param array<string, string> $post
     *
     * @return array{kind: string, value: string, title: string}|string 無法儲存時回傳原因的代碼
     */
    private function chosen(array $post): array|string
    {
        $use = $post['use'] ?? '';
        $kind = $use === self::PERSONAL ? $post['carrier'] ?? '' : $use;
        if (!in_array($kind, $use === self::PERSONAL ? self::CARRIERS : self::USES, true)) {
            return 'kind';
        }

        $value = $post[self::FIELDS[$kind] ?? ''] ?? '';
        if ($kind === Buyer::DONATION && $this->config->donees !== []) {
            $donee = $post['donee'] ?? '';
            if ($donee !== self::OTHER) {
                if (!in_array($donee, array_column($this->config->donees, 'code'), true)) {
                    return 'donee';
                }
                $value = $donee;
            }
        }

        return Choices::normalize($kind, $value, $post['title'] ?? '');
    }

    /**
     * @param array<string, string> $post 表單送出的欄位，名稱不含開頭
     *
     * @return string|null 未儲存時回傳原因的代碼
     */
    private function save(int $clientId, string $token, array $post, int $now): ?string
    {
        if (!hash_equals($this->token($clientId), $token)) {
            return 'token';
        }

        $choice = $this->chosen($post);
        if (is_string($choice)) {
            return $choice;
        }

        try {
            $stored = $this->choices->find($clientId);
            $changed = $stored === null || $stored['kind'] !== $choice['kind'] || $stored['value'] !== $choice['value'];
            if ($changed && $this->missing($clientId, $choice, $now)) {
                return $choice['kind'] === Buyer::MOBILE ? 'barcode_missing' : 'love_code_missing';
            }

            $this->choices->save($clientId, $choice, $now);
        } catch (\Throwable) {
            return 'save';
        }

        return null;
    }

    /**
     * 綠界是否回覆此手機條碼或捐贈碼不存在。未驗證或無法確認時回傳 false。
     *
     * @param array{kind: string, value: string, title: string} $choice
     */
    private function missing(int $clientId, array $choice, int $now): bool
    {
        if (
            $this->api === null || $this->config->verifyMode === '' || !$this->config->isConfigured()
            || ($choice['kind'] !== Buyer::MOBILE && $choice['kind'] !== Buyer::DONATION)
            || !$this->choices->allowCheck($clientId, $now)
        ) {
            return false;
        }

        try {
            $reply = $choice['kind'] === Buyer::MOBILE
                ? $this->api->call($this->config, Api::CHECK_BARCODE, ['BarCode' => $choice['value']], $now)
                : $this->api->call($this->config, Api::CHECK_LOVE_CODE, ['LoveCode' => $choice['value']], $now);
        } catch (ApiException) {
            return false;
        }

        return $reply['RtnCode'] === 1 && ($reply['IsExist'] ?? null) === 'N';
    }

    /** 驗證碼綁定客戶的登入階段。 */
    private function token(int $clientId): string
    {
        return hash_hmac(
            'sha256',
            Config::MODULE . '|choice|' . $clientId . '|' . $this->sessionKey,
            $this->config->merchantId . '|' . $this->config->hashKey . '|' . $this->config->hashIv
        );
    }
}
