{* 客戶中心的電子發票頁：發票列表與開立方式表單。變數由 ecpay_invoice_clientarea() 提供。 *}
{if $ecpayListed || !$ecpayChoice}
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

{if $ecpayChoice}
    <h3 id="ecpay-choice">{$ecpayChoice.text.heading|escape}</h3>
    <p>{$ecpayChoice.text.intro|escape}</p>
    {if $ecpayChoice.notice}
        <div class="alert alert-{if $ecpayChoice.notice.ok}success{else}danger{/if}" role="alert">{$ecpayChoice.notice.message|escape}</div>
    {/if}
    <form method="post" action="{$ecpayChoice.action|escape}#ecpay-choice" autocomplete="off">
        <input type="hidden" name="{$ecpayChoice.actionName|escape}" value="{$ecpayChoice.actionValue|escape}">
        <input type="hidden" name="{$ecpayChoice.tokenName|escape}" value="{$ecpayChoice.token|escape}">
        {foreach $ecpayChoice.options as $option}
            <div class="form-group">
                <label style="font-weight:600">
                    <input type="radio" name="kind" value="{$option.kind|escape}"{if $option.selected} checked{/if}>
                    {$option.label|escape}
                </label>
                <div class="text-muted small">{$option.hint|escape}</div>
                {if $option.field}
                    <input type="text" class="form-control" style="max-width:320px;margin-top:6px" name="{$option.field|escape}"
                        maxlength="{$option.maxlength|escape}" value="{$option.value|escape}"
                        placeholder="{$option.fieldLabel|escape}" aria-label="{$option.fieldLabel|escape}">
                {/if}
                {if $option.withTitle}
                    <input type="text" class="form-control" style="max-width:320px;margin-top:6px" name="title"
                        maxlength="60" value="{$ecpayChoice.title|escape}"
                        placeholder="{$ecpayChoice.text.titleLabel|escape}" aria-label="{$ecpayChoice.text.titleLabel|escape}">
                {/if}
            </div>
        {/foreach}
        <button type="submit" class="btn btn-primary">{$ecpayChoice.text.save|escape}</button>
    </form>
{/if}
