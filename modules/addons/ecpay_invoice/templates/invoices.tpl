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
    <style>
        {literal}
        .ecpay-choice{max-width:640px;margin-bottom:24px;padding:24px;border:1px solid #dee2e6;border-radius:8px;background:#fff;color:#212529}
        .ecpay-choice fieldset{min-width:0;margin:0 0 20px;padding:0;border:0}
        .ecpay-choice legend,.ecpay-choice .ecpay-label{display:block;width:auto;margin:0 0 8px;padding:0;border:0;font-size:15px;font-weight:600;line-height:1.5;color:inherit}
        .ecpay-choice .ecpay-uses{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
        .ecpay-choice .ecpay-uses label{position:relative;margin:0;cursor:pointer;font-weight:400}
        .ecpay-choice .ecpay-uses input{position:absolute;top:0;left:0;width:100%;height:100%;margin:0;opacity:0;cursor:pointer}
        .ecpay-choice .ecpay-uses span{display:block;height:100%;padding:12px 8px;border:1px solid #ced4da;border-radius:6px;text-align:center;overflow-wrap:anywhere}
        .ecpay-choice .ecpay-uses input:checked+span{border-color:var(--primary,#007bff);box-shadow:inset 0 0 0 1px var(--primary,#007bff);color:var(--primary,#007bff);font-weight:600}
        .ecpay-choice .ecpay-uses input:focus-visible+span{outline:3px solid var(--primary,#007bff);outline-offset:2px}
        .ecpay-choice .ecpay-field{margin-bottom:16px}
        .ecpay-choice .ecpay-hint{margin:6px 0 0;font-size:14px;color:#5c636a}
        .ecpay-choice .ecpay-hint.ecpay-field{margin:0 0 16px}
        .ecpay-choice [hidden]{display:none!important}
        @media (max-width:575px){.ecpay-choice{padding:16px}.ecpay-choice .btn{width:100%}}
        {/literal}
    </style>
    <h3 id="ecpay-choice">{$ecpayChoice.text.heading|escape}</h3>
    <p class="text-muted">{$ecpayChoice.text.intro|escape}</p>
    {if $ecpayChoice.notice}
        <div class="alert alert-{if $ecpayChoice.notice.ok}success{else}danger{/if}" role="alert" style="max-width:640px">{$ecpayChoice.notice.message|escape}</div>
    {/if}
    <form method="post" action="{$ecpayChoice.action|escape}#ecpay-choice" autocomplete="off" class="ecpay-choice" id="ecpay-choice-form">
        <input type="hidden" name="{$ecpayChoice.actionName|escape}" value="{$ecpayChoice.actionValue|escape}">
        <input type="hidden" name="{$ecpayChoice.tokenName|escape}" value="{$ecpayChoice.token|escape}">
        <fieldset>
            <legend>{$ecpayChoice.text.use|escape}</legend>
            <div class="ecpay-uses">
                {foreach $ecpayChoice.uses as $option}
                    <label><input type="radio" name="use" value="{$option.value|escape}"{if $option.selected} checked{/if}><span>{$option.label|escape}</span></label>
                {/foreach}
            </div>
        </fieldset>

        <div data-use="personal">
            <div class="ecpay-field">
                <label class="ecpay-label" for="ecpay-carrier">{$ecpayChoice.text.carrier|escape}</label>
                <select class="form-control" id="ecpay-carrier" name="carrier">
                    {foreach $ecpayChoice.carriers as $option}
                        <option value="{$option.value|escape}"{if $option.selected} selected{/if}>{$option.label|escape}</option>
                    {/foreach}
                </select>
                <p class="ecpay-hint" data-carrier="member">{$ecpayChoice.text.member_hint|escape}</p>
            </div>
            <div class="ecpay-field" data-carrier="mobile">
                <label class="ecpay-label" for="ecpay-barcode">{$ecpayChoice.text.barcode|escape}</label>
                <input type="text" class="form-control" id="ecpay-barcode" name="barcode" maxlength="8" placeholder="/ABC1234"
                    value="{$ecpayChoice.values.barcode|escape}" aria-describedby="ecpay-barcode-hint">
                <p class="ecpay-hint" id="ecpay-barcode-hint">{$ecpayChoice.text.barcode_hint|escape}</p>
            </div>
            <div class="ecpay-field" data-carrier="citizen">
                <label class="ecpay-label" for="ecpay-certificate">{$ecpayChoice.text.certificate|escape}</label>
                <input type="text" class="form-control" id="ecpay-certificate" name="certificate" maxlength="16" placeholder="AB12345678901234"
                    value="{$ecpayChoice.values.certificate|escape}" aria-describedby="ecpay-certificate-hint">
                <p class="ecpay-hint" id="ecpay-certificate-hint">{$ecpayChoice.text.certificate_hint|escape}</p>
            </div>
        </div>

        <div data-use="company">
            <div class="ecpay-field">
                <label class="ecpay-label" for="ecpay-tax-id">{$ecpayChoice.text.tax_id|escape}</label>
                <input type="text" class="form-control" id="ecpay-tax-id" name="tax_id" maxlength="8" inputmode="numeric"
                    placeholder="{$ecpayChoice.text.tax_id_hint|escape}" value="{$ecpayChoice.values.tax_id|escape}">
            </div>
            <div class="ecpay-field">
                <label class="ecpay-label" for="ecpay-title">{$ecpayChoice.text.invoice_title|escape}</label>
                <input type="text" class="form-control" id="ecpay-title" name="title" maxlength="60"
                    value="{$ecpayChoice.values.title|escape}" aria-describedby="ecpay-title-hint">
                <p class="ecpay-hint" id="ecpay-title-hint">{$ecpayChoice.text.title_hint|escape}</p>
            </div>
        </div>

        <div data-use="donation">
            {if $ecpayChoice.donees}
                <div class="ecpay-field">
                    <label class="ecpay-label" for="ecpay-donee">{$ecpayChoice.text.donee|escape}</label>
                    <select class="form-control" id="ecpay-donee" name="donee">
                        <option value="">{$ecpayChoice.text.donee_empty|escape}</option>
                        {foreach $ecpayChoice.donees as $option}
                            <option value="{$option.value|escape}"{if $option.selected} selected{/if}>{$option.label|escape}</option>
                        {/foreach}
                    </select>
                </div>
            {/if}
            <div class="ecpay-field" data-donee="other">
                <label class="ecpay-label" for="ecpay-love-code">{$ecpayChoice.text.love_code|escape}</label>
                <input type="text" class="form-control" id="ecpay-love-code" name="love_code" maxlength="7" inputmode="numeric"
                    placeholder="{$ecpayChoice.text.love_code_hint|escape}" value="{$ecpayChoice.values.love_code|escape}">
            </div>
            <p class="ecpay-hint ecpay-field">{$ecpayChoice.text.donation_hint|escape}</p>
        </div>

        <button type="submit" class="btn btn-primary">{$ecpayChoice.text.save|escape}</button>
    </form>
    {* 僅顯示所選用途的欄位。停用 JavaScript 時欄位全部顯示。 *}
    <script>
        {literal}
        (function () {
            var form = document.getElementById('ecpay-choice-form');
            var carrier = document.getElementById('ecpay-carrier');
            var donee = document.getElementById('ecpay-donee');
            function toggle(name, value) {
                form.querySelectorAll('[data-' + name + ']').forEach(function (block) {
                    block.hidden = block.getAttribute('data-' + name) !== value;
                });
            }
            function update() {
                var use = form.querySelector('[name="use"]:checked');
                toggle('use', use ? use.value : '');
                toggle('carrier', carrier.value);
                if (donee) {
                    toggle('donee', donee.value);
                }
            }
            form.addEventListener('change', update);
            update();
        })();
        {/literal}
    </script>
{/if}
