<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 發票開立方式表單的 HTML。
 *
 * 電子發票頁與帳戶資料頁輸出相同的內容：樣式、標題、儲存結果、返回帳單的連結、表單與指令碼。
 * 表單為獨立的 form，欄位名稱與 id 皆以 ecpay 開頭。
 * 指令碼僅顯示所選用途的欄位；停用 JavaScript 時欄位全部顯示。
 * 網址的片段為區塊的 id 時，指令碼於頁面載入完成後將畫面捲動至區塊。
 */
final class ChoiceHtml
{
    /** 區塊的 id，供頁面內的連結定位。 */
    public const ANCHOR = 'ecpay-choice';

    private const STYLE = '.ecpay-choice-block{scroll-margin-top:1rem}'
        . '.ecpay-choice{max-width:640px;margin-bottom:24px;padding:24px;border:1px solid #dee2e6;border-radius:8px;background:#fff;color:#212529}'
        . '.ecpay-choice,.ecpay-choice *{box-sizing:border-box}'
        . '.ecpay-choice fieldset{min-width:0;margin:0 0 20px;padding:0;border:0}'
        . '.ecpay-choice legend,.ecpay-choice .ecpay-label{display:block;width:auto;margin:0 0 8px;padding:0;border:0;font-size:15px;font-weight:600;line-height:1.5;color:inherit}'
        . '.ecpay-choice .ecpay-uses{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}'
        . '.ecpay-choice .ecpay-uses label{position:relative;margin:0;cursor:pointer;font-weight:400}'
        . '.ecpay-choice .ecpay-uses input{position:absolute;top:0;left:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer}'
        . '.ecpay-choice .ecpay-uses span{display:block;height:100%;padding:12px 8px;border:1px solid #ced4da;border-radius:6px;text-align:center;overflow-wrap:anywhere}'
        . '.ecpay-choice .ecpay-uses input:checked+span{border-color:var(--primary,#007bff);box-shadow:inset 0 0 0 1px var(--primary,#007bff);color:var(--primary,#007bff);font-weight:600}'
        . '.ecpay-choice .ecpay-uses input:focus-visible+span{outline:3px solid var(--primary,#007bff);outline-offset:2px}'
        . '.ecpay-choice .ecpay-field{margin-bottom:16px}'
        . '.ecpay-choice .ecpay-hint{margin:6px 0 0;font-size:14px;color:#5c636a}'
        . '.ecpay-choice .ecpay-hint.ecpay-field{margin:0 0 16px}'
        . '.ecpay-choice [hidden]{display:none!important}'
        . '.ecpay-choice-notice{max-width:640px}'
        . '@media (max-width:575px){.ecpay-choice{padding:16px}.ecpay-choice .btn{width:100%}}';

    private const SCRIPT = '(function(){'
        . 'var block=document.getElementById("ecpay-choice");'
        . 'if(block&&location.hash==="#ecpay-choice"){'
        . 'var show=function(){setTimeout(function(){block.scrollIntoView();},0);};'
        . 'if(document.readyState==="complete"){show();}else{window.addEventListener("load",show);}'
        . '}'
        . 'var form=document.getElementById("ecpay-choice-form");'
        . 'if(!form){return;}'
        . 'var carrier=document.getElementById("ecpay-carrier");'
        . 'var donee=document.getElementById("ecpay-donee");'
        . 'function toggle(name,value){'
        . 'form.querySelectorAll("[data-"+name+"]").forEach(function(block){block.hidden=block.getAttribute("data-"+name)!==value;});'
        . '}'
        . 'function update(){'
        . 'var use=form.querySelector(".ecpay-uses input:checked");'
        . 'toggle("use",use?use.value:"");'
        . 'toggle("carrier",carrier.value);'
        . 'if(donee){toggle("donee",donee.value);}'
        . '}'
        . 'form.addEventListener("change",update);'
        . 'update();'
        . '})();';

    /**
     * @param array<string, mixed> $view ChoiceForm::view() 的內容
     */
    public static function render(array $view): string
    {
        $text = $view['text'];
        $names = $view['names'];
        $values = $view['values'];
        $t = static fn (string $key): string => self::e((string) ($text[$key] ?? ''));

        $html = '<div class="ecpay-choice-block" id="' . self::ANCHOR . '">'
            . '<style>' . self::STYLE . '</style>'
            . '<h3 class="ecpay-choice-heading">' . $t('heading') . '</h3>'
            . '<p class="text-muted">' . $t('intro') . '</p>';

        if (is_array($view['notice'] ?? null)) {
            $html .= '<div class="alert alert-' . ($view['notice']['ok'] ? 'success' : 'danger') . ' ecpay-choice-notice" role="alert">'
                . self::e((string) $view['notice']['message']) . '</div>';
        }
        if (is_array($view['back'] ?? null)) {
            $html .= '<p class="ecpay-choice-back"><a href="' . self::e((string) $view['back']['url']) . '">'
                . self::e((string) $view['back']['label']) . '</a></p>';
        }

        $html .= '<form method="post" action="' . self::e((string) $view['action']) . '" autocomplete="off" class="ecpay-choice" id="ecpay-choice-form">'
            . self::hidden((string) $view['actionName'], (string) $view['actionValue'])
            . self::hidden((string) $view['tokenName'], (string) $view['token']);

        $html .= '<fieldset><legend>' . $t('use') . '</legend><div class="ecpay-uses">';
        foreach ($view['uses'] as $option) {
            $html .= '<label><input type="radio" name="' . self::e($names['use']) . '" value="' . self::e((string) $option['value']) . '"'
                . ($option['selected'] ? ' checked' : '') . '><span>' . self::e((string) $option['label']) . '</span></label>';
        }
        $html .= '</div></fieldset>';

        // 個人
        $html .= '<div data-use="personal">'
            . '<div class="ecpay-field">'
            . '<label class="ecpay-label" for="ecpay-carrier">' . $t('carrier') . '</label>'
            . '<select class="form-control" id="ecpay-carrier" name="' . self::e($names['carrier']) . '">' . self::options($view['carriers']) . '</select>'
            . '<p class="ecpay-hint" data-carrier="member">' . $t('member_hint') . '</p>'
            . '</div>'
            . '<div class="ecpay-field" data-carrier="mobile">'
            . '<label class="ecpay-label" for="ecpay-barcode">' . $t('barcode') . '</label>'
            . '<input type="text" class="form-control" id="ecpay-barcode" name="' . self::e($names['barcode']) . '" maxlength="8" placeholder="/ABC1234"'
            . ' value="' . self::e((string) $values['barcode']) . '" aria-describedby="ecpay-barcode-hint">'
            . '<p class="ecpay-hint" id="ecpay-barcode-hint">' . $t('barcode_hint') . '</p>'
            . '</div>'
            . '<div class="ecpay-field" data-carrier="citizen">'
            . '<label class="ecpay-label" for="ecpay-certificate">' . $t('certificate') . '</label>'
            . '<input type="text" class="form-control" id="ecpay-certificate" name="' . self::e($names['certificate']) . '" maxlength="16" placeholder="AB12345678901234"'
            . ' value="' . self::e((string) $values['certificate']) . '" aria-describedby="ecpay-certificate-hint">'
            . '<p class="ecpay-hint" id="ecpay-certificate-hint">' . $t('certificate_hint') . '</p>'
            . '</div>'
            . '</div>';

        // 公司
        $html .= '<div data-use="company">'
            . '<div class="ecpay-field">'
            . '<label class="ecpay-label" for="ecpay-tax-id">' . $t('tax_id') . '</label>'
            . '<input type="text" class="form-control" id="ecpay-tax-id" name="' . self::e($names['tax_id']) . '" maxlength="8" inputmode="numeric"'
            . ' placeholder="' . $t('tax_id_hint') . '" value="' . self::e((string) $values['tax_id']) . '">'
            . '</div>'
            . '<div class="ecpay-field">'
            . '<label class="ecpay-label" for="ecpay-title">' . $t('invoice_title') . '</label>'
            . '<input type="text" class="form-control" id="ecpay-title" name="' . self::e($names['title']) . '" maxlength="60"'
            . ' value="' . self::e((string) $values['title']) . '" aria-describedby="ecpay-title-hint">'
            . '<p class="ecpay-hint" id="ecpay-title-hint">' . $t('title_hint') . '</p>'
            . '</div>'
            . '</div>';

        // 捐贈
        $html .= '<div data-use="donation">';
        if ($view['donees'] !== []) {
            $html .= '<div class="ecpay-field">'
                . '<label class="ecpay-label" for="ecpay-donee">' . $t('donee') . '</label>'
                . '<select class="form-control" id="ecpay-donee" name="' . self::e($names['donee']) . '">'
                . '<option value="">' . $t('donee_empty') . '</option>' . self::options($view['donees']) . '</select>'
                . '</div>';
        }
        $html .= '<div class="ecpay-field" data-donee="other">'
            . '<label class="ecpay-label" for="ecpay-love-code">' . $t('love_code') . '</label>'
            . '<input type="text" class="form-control" id="ecpay-love-code" name="' . self::e($names['love_code']) . '" maxlength="7" inputmode="numeric"'
            . ' placeholder="' . $t('love_code_hint') . '" value="' . self::e((string) $values['love_code']) . '">'
            . '</div>'
            . '<p class="ecpay-hint ecpay-field">' . $t('donation_hint') . '</p>'
            . '</div>';

        return $html
            . '<button type="submit" class="btn btn-primary">' . $t('save') . '</button>'
            . '</form>'
            . '<script>' . self::SCRIPT . '</script>'
            . '</div>';
    }

    /**
     * @param list<array{value: string, label: string, selected: bool}> $options
     */
    private static function options(array $options): string
    {
        $html = '';
        foreach ($options as $option) {
            $html .= '<option value="' . self::e((string) $option['value']) . '"' . ($option['selected'] ? ' selected' : '') . '>'
                . self::e((string) $option['label']) . '</option>';
        }

        return $html;
    }

    private static function hidden(string $name, string $value): string
    {
        return '<input type="hidden" name="' . self::e($name) . '" value="' . self::e($value) . '">';
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
