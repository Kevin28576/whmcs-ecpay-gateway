<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台頁面的共用元件。標記與類別沿用 WHMCS 後台佈景的分頁、資料表、設定表格、訊息方塊與狀態標籤，
 * 不另行載入樣式。
 */
final class AdminUi
{
    /** 狀態標籤的種類，對應 WHMCS 的 label 類別。 */
    public const ACTIVE = 'active';
    public const PENDING = 'pending';
    public const CLOSED = 'closed';
    public const INACTIVE = 'inactive';

    /** 訊息方塊的種類。 */
    public const INFO = 'info';
    public const SUCCESS = 'success';
    public const ERROR = 'error';

    public const TABLE_OPEN = '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3">';
    public const TABLE_CLOSE = '</table></div>';

    public const FORM_OPEN = '<table class="form" width="100%" border="0" cellspacing="2" cellpadding="3">';
    public const FORM_CLOSE = '</table>';

    /** 資料表中靠左對齊的儲存格；資料表的儲存格預設置中。 */
    public const LEFT = ' style="text-align:left"';

    /**
     * 分頁列。
     *
     * @param list<array{id: string, title: string, href?: string}> $tabs   有 href 的分頁為連結，其餘切換同一頁的內容
     * @param string                                                $active 目前的分頁
     */
    public static function tabs(array $tabs, string $active): string
    {
        $html = '';
        foreach ($tabs as $tab) {
            $link = isset($tab['href'])
                ? '<a href="' . Checkout::e($tab['href']) . '">'
                : '<a href="#' . self::paneId($tab['id']) . '" role="tab" data-toggle="tab">';
            $html .= '<li' . ($tab['id'] === $active ? ' class="active"' : '') . '>' . $link . Checkout::e($tab['title']) . '</a></li>';
        }

        return '<ul class="nav nav-tabs admin-tabs" role="tablist">' . $html . '</ul>';
    }

    /**
     * 分頁的內容。
     *
     * @param array<string, string> $panes  分頁代號 => 內容（HTML）
     * @param string                $active 目前的分頁
     */
    public static function panes(array $panes, string $active): string
    {
        $html = '';
        foreach ($panes as $id => $body) {
            $html .= '<div class="tab-pane' . ($id === $active ? ' active' : '') . '" id="' . self::paneId($id) . '">' . $body . '</div>';
        }

        return '<div class="tab-content admin-tabs">' . $html . '</div>';
    }

    /** 連結式分頁的內容：僅有目前分頁的內容。 */
    public static function pane(string $html): string
    {
        return '<div class="tab-content admin-tabs"><div class="tab-pane active">' . $html . '</div></div>';
    }

    /**
     * 訊息方塊。
     *
     * @param string $kind  INFO、SUCCESS 或 ERROR
     * @param string $title 標題（純文字）；空字串時不顯示
     * @param string $html  內容（HTML）
     */
    public static function box(string $kind, string $title, string $html): string
    {
        return '<div class="' . $kind . 'box">'
            . ($title === '' ? '' : '<strong><span class="title">' . Checkout::e($title) . '</span></strong>' . ($html === '' ? '' : '<br>'))
            . $html . '</div>';
    }

    /** 狀態標籤。 */
    public static function label(string $text, string $kind): string
    {
        return '<span class="label ' . $kind . '">' . Checkout::e($text) . '</span>';
    }

    /**
     * 設定表格的一列。
     *
     * @param list<array{0: string, 1: string}> $pairs 每組為欄位名稱（純文字）與內容（HTML）；一列一組或兩組
     */
    public static function row(array $pairs): string
    {
        $html = '';
        foreach ($pairs as $pair) {
            $html .= '<td class="fieldlabel" width="20%">' . Checkout::e($pair[0]) . '</td>'
                . '<td class="fieldarea"' . (count($pairs) === 1 ? ' colspan="3"' : ' width="30%"') . '>' . $pair[1] . '</td>';
        }

        return '<tr>' . $html . '</tr>';
    }

    /** 置中的按鈕列。 */
    public static function buttons(string $html): string
    {
        return $html === '' ? '' : '<div class="btn-container">' . $html . '</div>';
    }

    private static function paneId(string $id): string
    {
        return 'ecpayTab' . ucfirst($id);
    }
}
