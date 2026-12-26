{* 客戶中心的電子發票頁：發票列表與開立方式表單。變數由 ecpay_invoice_clientarea() 提供。 *}
{foreach $ecpayNotices as $line}
    <p class="ecpay-invoice-notice">{$line|escape}</p>
{/foreach}

{if $ecpayListed || (!$ecpayChoiceForm && !$ecpayChoiceMoved && !$ecpayNotices)}
    {if $ecpayInvoices}
        <div class="table-responsive">
            <table class="table table-striped">
                <thead>
                    <tr>
                        <th>{$ecpayText.bill|escape}</th>
                        <th>{$ecpayText.number|escape}</th>
                        <th>{$ecpayText.date|escape}</th>
                        <th class="text-right">{$ecpayText.amount|escape}</th>
                        <th>{$ecpayText.buyer|escape}</th>
                        <th>{$ecpayText.status|escape}</th>
                    </tr>
                </thead>
                <tbody>
                    {foreach $ecpayInvoices as $row}
                        <tr{if $row.void} class="text-muted"{/if}>
                            <td><a href="{$row.url|escape}">#{$row.invoiceId|escape}</a></td>
                            <td>{$row.number|escape}</td>
                            <td>{$row.date|escape}</td>
                            <td class="text-right">{$row.amount|escape}</td>
                            <td>{$row.buyer|escape}</td>
                            <td>{$row.status|escape}</td>
                        </tr>
                    {/foreach}
                </tbody>
            </table>
        </div>
        <p class="text-muted small">{$ecpayText.note|escape}</p>
    {else}
        <p>{$ecpayText.empty|escape}</p>
    {/if}
{/if}

{if $ecpayChoiceMoved}
    <p class="ecpay-choice-moved">{$ecpayChoiceMoved.text|escape} <a href="{$ecpayChoiceMoved.url|escape}">{$ecpayChoiceMoved.label|escape}</a></p>
{/if}

{* 開立方式表單的 HTML 由模組產生，內容已跳脫。 *}
{$ecpayChoiceForm nofilter}
