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
 * 儲存前檢查格式；啟用載具驗證時，另向綠界確認手機條碼與捐贈碼存在。
 * 綠界無法回應或該客戶的驗證次數已達上限時，僅檢查格式。
 *
 * @see https://developers.ecpay.com.tw/7886/
 * @see https://developers.ecpay.com.tw/7891/
 */
final class ChoiceForm
{
    public const ACTION = 'ecpay_action';
    public const TOKEN = 'ecpay_token';
    public const SAVE = 'choice';

    /** 各開立方式對應的表單欄位名稱。 */
    private const FIELDS = [
        Buyer::MOBILE => 'barcode',
        Buyer::CITIZEN => 'certificate',
        Buyer::DONATION => 'love_code',
        Buyer::COMPANY => 'tax_id',
    ];

    private const LENGTHS = [
        Buyer::MOBILE => 8,
        Buyer::CITIZEN => 16,
        Buyer::DONATION => 7,
        Buyer::COMPANY => 8,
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
     *
     * @return array<string, mixed>|null 無法提供表單時回傳 null
     */
    public function view(int $clientId, array $post, string $locale, int $now): ?array
    {
        if ($clientId < 1 || $this->sessionKey === '') {
            return null;
        }

        $notice = null;
        $entered = null;
        if (($post[self::ACTION] ?? '') === self::SAVE) {
            $entered = [
                'kind' => $post['kind'] ?? '',
                'value' => $post[self::FIELDS[$post['kind'] ?? ''] ?? ''] ?? '',
                'title' => $post['title'] ?? '',
            ];
            $error = $this->save($clientId, $post[self::TOKEN] ?? '', $entered, $now);
            $notice = [
                'ok' => $error === null,
                'message' => Lang::get($locale, $error === null ? 'choice_saved' : 'choice_error_' . $error),
            ];
            if ($error === null) {
                $entered = null;
            }
        }

        $shown = $entered ?? $this->choices->find($clientId) ?? ['kind' => Buyer::MEMBER, 'value' => '', 'title' => ''];
        if (!in_array($shown['kind'], Choices::KINDS, true)) {
            $shown['kind'] = Buyer::MEMBER;
        }

        $options = [];
        foreach (Choices::KINDS as $kind) {
            $options[] = [
                'kind' => $kind,
                'label' => Lang::get($locale, 'invoice_buyer_' . $kind),
                'hint' => Lang::get($locale, 'choice_' . $kind . '_hint'),
                'field' => self::FIELDS[$kind] ?? '',
                'fieldLabel' => isset(self::FIELDS[$kind]) ? Lang::get($locale, 'choice_field_' . $kind) : '',
                'maxlength' => self::LENGTHS[$kind] ?? 0,
                'value' => $kind === $shown['kind'] ? $shown['value'] : '',
                'selected' => $kind === $shown['kind'],
                'withTitle' => $kind === Buyer::COMPANY,
            ];
        }

        return [
            'action' => 'index.php?m=' . Config::MODULE,
            'actionName' => self::ACTION,
            'actionValue' => self::SAVE,
            'tokenName' => self::TOKEN,
            'token' => $this->token($clientId),
            'options' => $options,
            'title' => $shown['kind'] === Buyer::COMPANY ? $shown['title'] : '',
            'notice' => $notice,
            'text' => [
                'heading' => Lang::get($locale, 'choice_title'),
                'intro' => Lang::get($locale, 'choice_intro'),
                'titleLabel' => Lang::get($locale, 'choice_field_title'),
                'save' => Lang::get($locale, 'choice_save'),
            ],
        ];
    }

    /**
     * @param array{kind: string, value: string, title: string} $entered
     *
     * @return string|null 未儲存時回傳原因的代碼
     */
    private function save(int $clientId, string $token, array $entered, int $now): ?string
    {
        if (!hash_equals($this->token($clientId), $token)) {
            return 'token';
        }

        $choice = Choices::normalize($entered['kind'], $entered['value'], $entered['title']);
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
