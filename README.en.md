# ECPay Payment Gateway for WHMCS

A payment gateway module for ECPay All-In-One (AIO) payments in WHMCS, for WHMCS 8.x and 9.x running on PHP 8.1 or later.

Two addon modules are also included, the [admin overview page](#admin-overview-page) and [B2C e-invoices](#e-invoices); each can be activated separately.

This document is the English translation of [README.md](README.md) (Traditional Chinese). Changes in each version are listed in [CHANGELOG.md](CHANGELOG.md). To report a vulnerability, see [SECURITY.md](SECURITY.md).

This is a community module and not an official ECPay product. It is written against ECPay's public [AIO payment API documentation](https://developers.ecpay.com.tw/2509/) and [B2C e-invoice API documentation](https://developers.ecpay.com.tw/7854/); the specifications follow the documentation as of December 2026.

## Payment methods

Each payment method is a separate WHMCS gateway module and can be activated independently.

| Module | Payment method | Crediting time | Notes |
|---|---|---|---|
| `ecpay_credit` | Credit card (one-time payment) | Immediately after payment | Refunds from the admin area; optional UnionPay, bonus point redemption and stored card; for amounts of NT$ 1,000 or more, the ECPay payment page also offers [flexible installments](#flexible-credit-card-installments) |
| `ecpay_installment` | Credit card installments | Immediately after payment | Configurable periods; full refunds from the admin area |
| `ecpay_applepay` | Apple Pay | Immediately after payment | Requires a device that supports Apple Pay |
| `ecpay_twqr` | TWQR mobile payment | Immediately after payment | Amounts from NT$ 6 to NT$ 49,999 |
| `ecpay_weixin` | WeChat Pay | Immediately after payment | Amounts from NT$ 6 to NT$ 500,000 |
| `ecpay_digitalpayment` | E-payment (JKOPay, iPASS MONEY) | Immediately after payment | One of the two can be specified |
| `ecpay_gwpay` | ECPay PAY (綠界PAY) | Depends on the payment method the client chooses in the app | Requires the ECPay PAY app; credit card payments can be refunded from the admin area |
| `ecpay_bnpl` | BNPL cardless installments | After approval | Amounts from NT$ 50 to NT$ 500,000 |
| `ecpay_atm` | ATM virtual account | After the transfer | A bank can be specified; payment details can be e-mailed after the account is issued |
| `ecpay_cvs` | Convenience store code | After payment at the store | A store can be specified; payment details can be e-mailed after the code is issued; when a store is specified, the code can be [converted to a convenience store barcode](#convenience-store-code-to-barcode) |
| `ecpay_barcode` | Convenience store barcode | About 2 days after payment (store processing time) | Payment details can be e-mailed after the barcode is issued |
| `ecpay_webatm` | WebATM | Immediately after payment | Requires a computer and a chip card reader; a bank can be specified |
| `ecpay_all` | All payment methods | Depends on the payment method the client chooses on the ECPay payment page | The client chooses on the ECPay payment page; some methods can be hidden; see [All payment methods](#all-payment-methods) |

Optional features:

- [Scheduled query](#scheduled-query): when a payment notification does not arrive, the WHMCS cron queries ECPay for the order and credits the invoice once the payment is confirmed.
- [Refunds from the admin area](#refunds-from-the-admin-area): credit card and credit card installment transactions, and transactions paid by card through ECPay PAY or All payment methods, can be refunded from the WHMCS admin area. When the Merchant check code is set, the status of the transaction is queried at ECPay before the refund.
- [Transaction information in the admin area](#transaction-information-in-the-admin-area): the order status, amount, fee and extra payment information reported by ECPay are shown in the Transactions List of the WHMCS admin area.
- [Payment details e-mail](#payment-details-e-mail): after the client obtains an ATM account, a convenience store code or a convenience store barcode, an e-mail with the payment details and deadline is sent.
- [Payment deadline reminder](#payment-deadline-reminder): for invoices with issued payment details that remain unpaid, one reminder e-mail is sent before the payment deadline.
- [Convenience store code to barcode](#convenience-store-code-to-barcode): the invoice page can convert a convenience store code into a three-segment barcode that can be scanned at the counter.
- [Transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page): the invoice page of the WHMCS admin area shows the ECPay transactions, payment details and status of the invoice, with an immediate query of a single order at ECPay and resending of payment details.
- [Administrator alerts](#administrator-alerts): when ECPay has received a payment that is not credited, crediting fails, a refund result is unknown or an e-mail is not sent, an e-mail is sent to administrators. Each type of alert e-mail has its own setting; see [List of e-mails](#list-of-e-mails).
- [Daily reconciliation](#daily-reconciliation): the ECPay reconciliation file is downloaded each day and compared with the payments recorded in WHMCS, and the discrepancies are listed.
- [Transaction record retention](#transaction-record-retention): transaction records older than the specified number of months are deleted automatically by the WHMCS cron.
- Environment check and [key verification](#key-verification): the settings page lists the status of the PHP version, required extensions, notification endpoint files, hook file and database tables, and confirms the entered Merchant ID and keys with ECPay.
- [Client-facing languages](#client-facing-languages): the invoice page and e-mails are available in Traditional Chinese, Simplified Chinese, Japanese and English.
- [Admin overview page](#admin-overview-page) (addon module): consolidates the transaction statistics, configuration status, daily reconciliation progress and recent alert records of each payment method in the admin area.
- [E-invoices](#e-invoices) (addon module): issues B2C e-invoices through ECPay after an invoice is paid, with lookup, voiding and allowances in the admin area.

ECPay AIO does not provide Google Pay or Samsung Pay.

## Requirements

- PHP 8.1 or later with the `pdo` and `mbstring` extensions
- WHMCS 8.x or 9.x, on a version that supports the PHP version above (WHMCS 9.1 requires PHP 8.2 or later). WHMCS versions that support only PHP 7 cannot use this module
- MySQL or MariaDB
- A site that uses HTTPS and is reachable by ECPay (see [Notification URL and firewall](#notification-url-and-firewall))
- An ECPay merchant account with the intended payment methods enabled
- Scheduled query, refunds from the admin area and transaction information in the admin area additionally require the `curl` extension and HTTPS access from the server to `payment.ecpay.com.tw`
- Convenience store code to barcode additionally requires the `curl` and `openssl` extensions and HTTPS access from the server to `ecpayment.ecpay.com.tw`
- Daily reconciliation additionally requires the `curl` extension, HTTPS access from the server to `vendor.ecpay.com.tw`, and the public IP of the server added under "系統介接設定" (system integration settings) in the ECPay merchant portal
- Transaction information in the admin area requires WHMCS 8.2 or later
- E-invoices additionally require the `curl` and `openssl` extensions, HTTPS access from the server to `einvoice.ecpay.com.tw`, an application to ECPay for the e-invoice service, and a completed number range setup

When the PHP version is below 8.1, the module does not load the rest of its code: the Payment Gateways settings page shows only the version requirement, the invoice page shows no payment button, the notification endpoints respond with `0|Unsupported PHP Version`, cron tasks do not run, and the admin invoice page shows no transaction records.

## Installation

1. Upload the `modules` directory to the WHMCS root directory and merge it with the existing `modules`. `modules/gateways` contains the gateway modules, and `modules/addons` contains the admin overview page and e-invoices; both addon modules use the code in `modules/gateways/ecpay/` and cannot be uploaded on their own.
2. When scheduled query, payment deadline reminders, daily reconciliation, transaction record retention or the transaction records on the admin invoice page are used, upload the `includes` directory as well and merge it with the existing `includes`. It contains a single file, `includes/hooks/ecpay.php`.
3. In the WHMCS admin area, activate the required "綠界 ECPay - …" gateways (the default display names of the modules; 綠界 is the Chinese name of ECPay) under "System Settings → Payment Gateways".
4. Enter the Merchant ID, HashKey and HashIV for each payment method.
5. Check "Environment check" at the bottom of the settings page. When "Items need attention" is shown, the description lists the missing extensions or files.
6. Enable "Test mode" on a test site and complete the flow tests before using the module on a production site.
7. To use the admin overview page or e-invoices, activate the corresponding module under "System Settings → Addon Modules" and select the administrator roles allowed to use it under "Access Control" in "Configure". For the e-invoice settings, see [E-invoices](#e-invoices).

To upgrade, overwrite the files (including `includes/hooks/ecpay.php`). The tables `mod_ecpay_trades` and `mod_ecpay_state` are created automatically on first use, and new columns are added automatically when upgrading from an earlier version.

### Upgrading from the legacy ECPay module

The file names and module names are the same as those of the WHMCS module ECPay released in 2021. After the files are overwritten, the existing Merchant ID, HashKey and HashIV are kept; the other settings must be checked again (the payment deadline of convenience store codes is in minutes). The legacy `modules/gateways/ecpay/ecpay.php` is no longer used and should be deleted.

ATM and convenience store orders that were created with the legacy version and are not yet paid are not credited automatically when they are paid after the upgrade, because these orders lack the fields this module uses for verification. Upgrading after all legacy orders have expired is recommended; alternatively, credit them manually after the upgrade by checking against the ECPay merchant portal.

## Checks before activation

The following payment methods require a separate application to ECPay. When a method is not enabled, the client sees an error message on the ECPay payment page.

| Payment method | Description | ECPay documentation |
|---|---|---|
| Credit card installments | Available periods depend on the contract; ECPay processes a period that is not enabled as a one-time payment. UnionPay does not support installments. | [2870](https://developers.ecpay.com.tw/2870/) |
| UnionPay | Requires an application to ECPay. Installments, bonus point redemption and stored cards are not supported. | [2866](https://developers.ecpay.com.tw/2866/) |
| Credit card bonus point redemption | Confirm the applicable scope with ECPay. Transactions that use redemption can only be refunded in full. | [2866](https://developers.ecpay.com.tw/2866/), [2885](https://developers.ecpay.com.tw/2885/) |
| Stored card | ECPay identifies the cardholder by the Merchant ID and the member ID. Visa, Mastercard and JCB only. Confirm the applicable scope with ECPay. | [2866](https://developers.ecpay.com.tw/2866/) |
| Apple Pay | The client must use Safari, or an iPhone or iPad running iOS 16 or later. | [7328](https://developers.ecpay.com.tw/7328/) |
| TWQR mobile payment | Requires an application to ECPay and O'Pay. NT$ 6 to NT$ 49,999 per transaction. | [36991](https://developers.ecpay.com.tw/36991/) |
| WeChat Pay | Requires an application to ECPay. NT$ 6 to NT$ 500,000 per transaction. | [56448](https://developers.ecpay.com.tw/56448/) |
| BNPL cardless installments | The client applies on the ECPay page, and ECPay sends the payment result only after approval; the documented approval time is 1 to 3 business days. NT$ 50 to NT$ 500,000 per transaction; the minimum for Yu Fu (URICH) cardless installments is NT$ 1,000. | [36659](https://developers.ecpay.com.tw/36659/) |
| E-payment | JKOPay and iPASS MONEY. The ECPay documentation does not state amount limits or how to apply; confirm with ECPay before activation. | [2862](https://developers.ecpay.com.tw/2862/), [5679](https://developers.ecpay.com.tw/5679/) |
| ECPay PAY | The client pays with the ECPay PAY app: on a computer by scanning the QR code on the payment page, and on a phone by opening the app from the payment page. The payment methods available in the app depend on the services enabled for the ECPay account. | [53379](https://developers.ecpay.com.tw/53379/) |

The amount ranges in the table are always applied by the module, and the payment button is not shown when the invoice amount is outside the range. The settings can narrow the range further but cannot widen it.

### All payment methods

`ecpay_all` creates orders with `ChoosePayment=ALL`, and the client chooses the payment method on the ECPay payment page. The methods offered are those enabled for the ECPay account.

- "Hidden payment methods" corresponds to ECPay's `IgnorePayment` parameter. Accepted values are Credit, WebATM, ATM, CVS, BARCODE, ApplePay, TWQR, BNPL and WeiXin. JKOPay, iPASS MONEY and ECPay PAY have no corresponding value and cannot be hidden here.
- The ECPay [documentation](https://developers.ecpay.com.tw/2862/) recommends specifying the payment method when the order is created. When a payment deadline, installment periods, a bank or an amount range must be set individually, use the modules of the individual payment methods.
- This module has no settings for installment periods, UnionPay, bonus point redemption, stored card, bank, convenience store or payment deadline; the ECPay defaults apply. The amount ranges of the individual payment methods are not applied either.
- When the client chooses ATM, convenience store code or convenience store barcode, the invoice page shows the payment details after they are issued and keeps the payment button so that the client can switch to another payment method.
- When the client chooses cardless installments, the invoice page shows a notice that the application is pending approval.
- Refunds from the admin area apply only to transactions actually paid by credit card.
- When this module is activated together with the modules of individual payment methods, clients see several ECPay options in WHMCS; using one or the other is recommended.

### Other payment methods on the ECPay payment page

The ECPay payment page may also list payment methods other than the one specified. According to the ECPay documentation, the credit card payment page also shows Apple Pay; in the ECPay test environment, the credit card payment page also has tabs for JKOPay, iPASS MONEY and ECPay PAY. The methods actually listed in the production environment depend on the services enabled for the ECPay account.

Whichever method the client pays with, the module credits the invoice according to the ECPay notification. Refunds from the admin area apply only to transactions actually paid by credit card; the actual payment method is shown in `PaymentType` in the Gateway Log.

### Flexible credit card installments

Flexible installments (also called consumer-paid installments) are an add-on service of the ECPay credit card payment page; the handling fee for the installments is paid by the cardholder. According to the ECPay [documentation](https://developers.ecpay.com.tw/41284/):

- For purchases of NT$ 1,000 or more, the cardholder can select flexible installments on the ECPay credit card payment page, pay the handling fee once, and split the payment into 6, 12, 24 or 30 installments depending on the amount.
- Flexible installments cannot be used on their own, and no parameter specifies or disables them when an order is created. They therefore appear on the ECPay payment page of credit card (`ecpay_credit`) and are not a separate payment method.
- Contracted merchants that need the service disabled should contact their ECPay sales representative; general members cannot apply to disable it.
- Debit cards are not supported.

The credit card settings provide the "Flexible installment note on the invoice page" option. When enabled, invoices of NT$ 1,000 or more show a note beside the payment button. The option affects only the text on the invoice page and does not change what is sent to ECPay; confirm that the ECPay account provides the service before enabling it.

The behavior in the ECPay test environment is as follows; the applicable banks, periods and rates in the production environment depend on the ECPay account:

- An order of NT$ 999 is not offered flexible installments; orders of NT$ 1,000 and NT$ 1,500 can be split into 6 or 12 installments; an order of NT$ 30,000 can be split into 6, 12, 24 or 30 installments.
- The payment page shows the handling fee amount and states that the fee is not split into installments and that the cardholder will receive two credit card transactions.
- The payment page of credit card installments with specified periods (`ecpay_installment`) does not offer flexible installments.

## Settings

| Field | Description |
|---|---|
| Merchant ID (特店編號), HashKey, HashIV | Available in the ECPay merchant portal under "系統開發管理 → 系統介接設定" (system development management → system integration settings). |
| Trade number prefix (交易編號前綴) | Optional; letters and digits only. The trade number is the prefix followed by a 10-digit timestamp and the invoice ID, up to 20 characters. The prefix is shortened automatically when the limit is exceeded. |
| Item name (商品名稱) | Shown on the ECPay payment page; `{company}` and `{invoiceid}` may be used. ECPay does not accept special symbols, so symbols are removed. |
| Installment periods (分期期數) | Credit card installments only. Periods offered to clients, separated by commas; the default is `3,6,12`. Accepted values: 3, 5, 6, 8, 9, 10, 12, 18, 24, 30. |
| Flexible installment note on the invoice page (帳單頁提示彈性分期) | Credit card only; off by default. See [Flexible credit card installments](#flexible-credit-card-installments). |
| UnionPay (銀聯卡) | Credit card only. "ECPay default" (the default; no parameter is sent), "Let the client choose whether to use UnionPay", "UnionPay only" or "Hide UnionPay". With "UnionPay only", bonus point redemption and stored card are not sent. |
| Bonus point redemption (紅利折抵) | Credit card only; off by default. Offers credit card bonus point redemption on the ECPay payment page. |
| Stored card (記憶卡號) | Credit card only; off by default. Clients can store a card on the ECPay payment page for later payments. The identifier is the Merchant ID followed by the WHMCS client ID; the client ID is that of the client who owns the invoice. |
| Bank (指定銀行) | ATM and WebATM only. By default the client chooses on the ECPay payment page; once set, clients are sent to this bank directly and cannot choose another. ATM can be set to Bank of Taiwan, CTBC Bank, First Bank, Land Bank of Taiwan, Cathay United Bank or Bank of Panhsin; WebATM can be set to Bank of Taiwan, CTBC Bank, First Bank or Land Bank of Taiwan. Available banks depend on the services enabled for the ECPay account; orders cannot be created during the monthly maintenance window of Bank of Panhsin. |
| Convenience store (指定超商) | Convenience store code only. By default the client chooses on the ECPay payment page; once set, clients receive a payment code for this store directly and cannot choose another. 7-ELEVEN (ibon), FamilyMart, Hi-Life or OK Mart can be set. Available stores depend on the services enabled for the ECPay account. |
| E-payment type (電子支付種類) | E-payment only. By default the client chooses JKOPay or iPASS MONEY on the ECPay payment page; when one of them is set, clients are sent to that payment page directly. |
| Payment methods available in ECPay PAY (綠界PAY 可用的付款方式) | ECPay PAY only. "Credit card" (default) or "All". With "All", clients can use the enabled payment methods in the app; for ATM and convenience store payments, the payment details are shown only in ECPay PAY, and the invoice is credited once the payment is made. |
| Hidden payment methods (隱藏的付款方式) | All payment methods only. Payment methods not shown on the ECPay payment page, separated by commas, for example `ATM,CVS`. See [All payment methods](#all-payment-methods). |
| Merchant check code (商家檢查碼) | Credit card, credit card installments, ECPay PAY and All payment methods only; optional. Available in the ECPay merchant portal under "信用卡收單 → 信用卡授權資訊" (credit card acquiring → credit card authorization information). When set, a refund from the admin area first queries ECPay for the transaction status; see [Refunds from the admin area](#refunds-from-the-admin-area). Test mode uses ECPay's public test value. |
| E-mail payment details after a code is issued (取號後寄送繳費資訊) | ATM, convenience store code, convenience store barcode and All payment methods only; off by default. See [Payment details e-mail](#payment-details-e-mail). |
| Reminder before the payment deadline (hours) (繳費期限前提醒（小時）) | ATM, convenience store code, convenience store barcode and All payment methods only; optional; the maximum is 720. See [Payment deadline reminder](#payment-deadline-reminder). |
| Notify administrators of undelivered e-mails (信件未寄出時通知管理員) | ATM, convenience store code, convenience store barcode and All payment methods only; off by default. An e-mail is sent when a payment details e-mail or a payment deadline reminder cannot be sent. |
| Convenience store barcode on the invoice page (帳單頁提供超商條碼) | Convenience store code only; off by default. See [Convenience store code to barcode](#convenience-store-code-to-barcode). |
| Payment deadline (繳費期限) | 1 to 60 days for ATM; in minutes for convenience store code, with a maximum of 43200; 1 to 30 days for convenience store barcode. |
| Minimum amount (最低金額), Maximum amount (最高金額) | Optional. The payment button is not shown when the invoice amount is outside the range. The actual limits of each payment method are set by the ECPay contract. |
| Amounts with decimals (金額含小數時) | ECPay accepts integer amounts only. Either "Round up and charge" (the default; the invoice page shows the amount actually charged) or "Do not offer this payment method". |
| Notification URL (通知網址) | Optional. See [Notification URL and firewall](#notification-url-and-firewall). The field description lists the notification endpoint paths of the payment method. |
| Notification source IPs (通知來源 IP) | Optional. Only notifications from these IPs are accepted; multiple IPs or CIDR ranges may be entered. Contact ECPay support for the source IPs of its notifications. This is an additional restriction; notifications must still pass CheckMacValue verification. The address compared is the connection source seen by the server; leave blank when notifications pass through a CDN or a reverse proxy. Not applied in test mode. |
| Query ECPay for missed notifications (漏接通知時向綠界查詢) | Off by default. See [Scheduled query](#scheduled-query). |
| Notify administrators of payment issues (異常時通知管理員) | Off by default. An e-mail is sent when a payment is not credited, crediting fails or a refund result is unknown. When unchecked, events are still recorded on the overview page. See [Administrator alerts](#administrator-alerts). |
| Daily reconciliation (每日對帳) | Off by default. Enable this on one payment method per Merchant ID. See [Daily reconciliation](#daily-reconciliation). |
| Notify administrators of reconciliation results (對帳結果通知管理員) | Off by default. An e-mail is sent when the daily reconciliation finds discrepancies or cannot be completed. When unchecked, results are still recorded in the Gateway Log and on the overview page. |
| Transaction record retention (months) (交易紀錄保留月數) | Optional; 6 to 120; leave blank to keep records indefinitely. See [Transaction record retention](#transaction-record-retention). |
| Test mode (測試模式) | Uses the ECPay test environment and the public test merchant instead of the entered Merchant ID and keys. Notifications received are logged only and do not credit invoices. |
| Allow crediting in test mode (測試模式允許入帳) | Lets test-mode notifications credit invoices as well, for verifying the complete flow on a test site. The test keys are public; do not enable this on a production site. |
| Admin language (後台語言) | Traditional Chinese or English; the default is Traditional Chinese. See [Admin language](#admin-language). |
| Environment check (環境檢查) | Read-only. Lists the status of the PHP version, the `curl` extension (and `openssl` for convenience store code), the notification endpoint files, the hook file and the transaction table, together with the result of [key verification](#key-verification). "Items need attention" is shown when an extension or file is missing or the keys fail verification. |

### Key verification

After the Merchant ID and keys are saved, "Environment check" on the settings page gains a "Key verification" line. The module uses the saved settings to [query](https://developers.ecpay.com.tw/2890/) ECPay for an order that does not exist and decides from the reply:

| Display | Description |
|---|---|
| passed | ECPay accepts this Merchant ID and these keys. |
| failed; the HashKey or HashIV does not match the records at ECPay | CheckMacValue verification failed; check both fields again. |
| failed; ECPay has no such Merchant ID | The Merchant ID does not exist, or the merchant does not belong to this environment. |
| unable to connect to ECPay; not yet confirmed | The server cannot connect to ECPay, or the reply cannot be interpreted. This is not counted as an item that needs attention. |

- Runs only in the admin area. Test mode uses ECPay's public test keys and is not checked.
- A passed result is kept for 24 hours; when verification fails or cannot be confirmed, at most one query is sent every 5 minutes. Payment methods that use the same Merchant ID and keys share the result, and a new query is sent after the settings change.
- The cached record is named with a hash of the Merchant ID and keys and does not contain the keys themselves.
- Requires the `curl` extension. The line is not shown when the extension is not installed.

### Client-facing languages

Invoice page text, payment details and e-mails sent to clients are shown in the language the client has set in WHMCS, or in the system default language when none is set.

| WHMCS language | Displayed text | ECPay payment page language |
|---|---|---|
| `chinese`, `chinese-tw` and other names beginning with `chinese` | Traditional Chinese | Traditional Chinese (default) |
| Names beginning with `chinese` that contain `cn`, `hans` or `simplified`, for example `chinese-cn` | Simplified Chinese | `CHI` |
| Names beginning with `japanese` | Japanese | `JPN` |
| `korean` | English | `KOR` |
| Others | English | `ENG` for `english`; Traditional Chinese for the rest |

The language of the admin screens is set separately; see [Admin language](#admin-language).

### Admin language

The settings pages and admin pages can be shown in Traditional Chinese or English. The language is determined by the "Admin language" setting of each module, defaults to Traditional Chinese, and does not follow the language of the WHMCS administrator.

| Where it is set | Applies to |
|---|---|
| Settings of each payment method (Payment Gateways) | The settings page and environment check of the payment method, the transaction information in the admin area, and the transaction records on the admin invoice page. When an invoice has several ECPay transactions, the payment method of the most recent transaction applies. |
| Settings of "ECPay Overview" (綠界 ECPay 總覽) (Addon Modules → Configure) | The overview page, the CSV export of transaction records and the Dashboard summary. |
| Settings of "ECPay E-Invoice" (綠界 ECPay 電子發票) (Addon Modules → Configure) | The e-invoice settings page, the admin pages, the CSV export of e-invoice records and the e-invoice status on the admin invoice page. |

- The following content is not affected by this setting and is always in Traditional Chinese: alert e-mails and daily digest e-mails sent to administrators, the Gateway Log, the Activity Log, the activation messages of the addon modules, and the title of the admin home widget, "綠界 ECPay".
- Notes stored in database tables (for example, in e-invoice records, the reason issuing failed or the reason a refund could not be processed automatically) are stored in Traditional Chinese and converted to English when shown on English screens. Messages returned by ECPay and content entered by administrators (for example, a void reason or an allowance reason) are kept in the original text; a note that cannot be matched is shown as stored.
- E-mails sent to clients, the invoice page and the client area follow [Client-facing languages](#client-facing-languages) and are unrelated to this setting.
- The default display names of the payment methods (for example "綠界 ECPay - 信用卡", the credit card gateway) do not change with this setting and can be changed in Display Name under Payment Gateways.
- On English screens, menu names of the ECPay merchant portal are kept in the original text for cross-reference.
- Dropdown settings of the addon modules are stored by WHMCS as the option text. After the language is switched, the module rewrites the saved options into the text of that language when the Addon Modules settings page is opened; the option text of both languages is recognized, and each setting has the same effect before and after the switch. After switching the language and saving, open the settings page again and confirm that each dropdown still shows the original option before changing other settings.
- When a dropdown setting of the e-invoice addon module holds a value that is not among its options, the admin page lists the name of the setting and the first option is used. Select the option again under Addon Modules and save. The zero tax rate reason is read from its leading code; when the code is valid, that code is used and the setting is not listed.

## Notification URL and firewall

After a payment is completed, the ECPay server connects directly to WHMCS to send the payment result, and the module credits the invoice only after verification passes.

- The notification URL can use only port 80 or 443, and domain names in Chinese characters cannot be used.
- The server firewall must allow inbound connections from ECPay. Notifications come from `postgate.ecpay.com.tw` (`postgate-stage.ecpay.com.tw` in the test environment) over TCP 443.
- When the site uses a CDN (for example Cloudflare), the ECPay documentation requires the notification URL to be the URL of the server itself. Set up a separate domain that does not pass through the CDN and points directly to the server, and enter it in "Notification URL", for example `https://notify.example.com`. The domain must point to the same WHMCS installation.
- When a WAF (ModSecurity, Imunify360 and others) blocks notifications, allow only the paths below; site-wide protection does not need to be disabled.

Notification endpoints (only those of the activated payment methods need to be allowed):

```
/modules/gateways/callback/ecpay_credit.php
/modules/gateways/callback/ecpay_installment.php
/modules/gateways/callback/ecpay_applepay.php
/modules/gateways/callback/ecpay_twqr.php
/modules/gateways/callback/ecpay_weixin.php
/modules/gateways/callback/ecpay_digitalpayment.php
/modules/gateways/callback/ecpay_gwpay.php
/modules/gateways/callback/ecpay_webatm.php
/modules/gateways/callback/ecpay_bnpl.php
/modules/gateways/callback/ecpay_bnpl_info.php
/modules/gateways/callback/ecpay_atm.php
/modules/gateways/callback/ecpay_atm_info.php
/modules/gateways/callback/ecpay_cvs.php
/modules/gateways/callback/ecpay_cvs_info.php
/modules/gateways/callback/ecpay_barcode.php
/modules/gateways/callback/ecpay_barcode_info.php
/modules/gateways/callback/ecpay_all.php
/modules/gateways/callback/ecpay_all_info.php
```

When [online allowances](#online-allowance) of e-invoices are used, `/modules/gateways/callback/ecpay_invoice.php` must be allowed as well. Notifications to this endpoint come from the ECPay e-invoice server.

When no notification is received, check "Billing → Gateway Log" in the WHMCS admin area first. An entry means that ECPay can connect, and the result column states the reason for the rejection; when there is no entry at all, the notification is usually blocked by a firewall, CDN or WAF.

## Payment flow

1. The client opens the invoice and clicks the payment button to go to the ECPay payment page.
2. For ATM, convenience store code and convenience store barcode, payment details are issued first. After ECPay sends the result, the invoice page shows the transfer account, payment code or barcode until it expires, the payment is completed or the invoice amount changes.
3. For cardless installments, an application is submitted first. After ECPay notifies that the application was received, the invoice page shows a pending-approval notice for 7 days.
4. ECPay PAY shows a QR code to be scanned with the app (on a phone, a button that opens the app); the payment method is chosen in the app.
5. With All payment methods, the client chooses on the ECPay payment page, and the rest of the flow depends on the chosen payment method.
6. After the client pays (for cardless installments, after approval), ECPay sends the payment result, and the module credits the invoice in WHMCS once verification passes.

### Payment details e-mail

The settings of ATM, convenience store code, convenience store barcode and All payment methods provide "E-mail payment details after a code is issued". When enabled, the module sends one e-mail when it receives the payment details notification. The e-mail contains the payment details, the amount due, the payment deadline and a link to the invoice.

- The e-mail is sent through the WHMCS `SendEmail` API with the invoice as the related item; the recipient, sender and e-mail wrapper follow the WHMCS mail settings.
- Sent once per transaction; when ECPay resends the payment details notification, the e-mail is not sent again. When the client obtains new payment details (which creates a new transaction), another e-mail is sent.
- The e-mail language follows the language the client has set in WHMCS, or the system default language when none is set. See [Client-facing languages](#client-facing-languages).
- The e-mail for convenience store barcode lists only the three barcode numbers; the barcode image is printed by the client from the invoice page.
- No e-mail is sent for the application notification of cardless installments.
- A delivery failure does not affect the issuing of payment details; the result is recorded in the Gateway Log.

### Payment deadline reminder

The settings of ATM, convenience store code, convenience store barcode and All payment methods provide "Reminder before the payment deadline (hours)". When set, the WHMCS cron sends one reminder e-mail when a transaction with issued payment details that remains unpaid enters this period before the payment deadline. The e-mail contains the payment details, the amount due, the payment deadline and a link to the invoice.

- Requires `includes/hooks/ecpay.php` to be uploaded and the WHMCS system cron to run normally. Reminders are sent when the cron runs, so the actual sending time depends on the cron interval.
- Each transaction is reminded once. A failed delivery is not retried; the result is recorded in the Gateway Log.
- No reminder is sent in the following cases: the invoice is no longer Unpaid; the unpaid amount of the invoice differs from the amount when the payment details were issued; the client has obtained new payment details (only the payment details currently shown on the invoice page are reminded); the payment period is shorter than twice the reminder hours, for example a payment deadline of 1 day with a reminder of 24 hours.
- Cardless installment applications are not reminded.
- At most 20 transactions are processed per cron run.
- No reminder is sent in test mode unless "Allow crediting in test mode" is checked.
- This setting is independent of "E-mail payment details after a code is issued". The delivery method and language of the e-mail are the same as for the [payment details e-mail](#payment-details-e-mail).

### Convenience store code to barcode

The settings of convenience store code (`ecpay_cvs`) provide "Convenience store barcode on the invoice page". When enabled, the invoice page with an issued payment code shows the "Show barcodes" button. When the client clicks it, the module [queries](https://developers.ecpay.com.tw/39086/) ECPay for the three-segment barcode of the payment code and draws it on the invoice page in Code 39, to be presented at the store counter.

- Applies only to payment codes of 7-ELEVEN, FamilyMart and Hi-Life, that is, transactions whose "Convenience store" setting is one of these three. Codes issued without a specified store and OK Mart codes are not supported.
- Each barcode is valid for 10 minutes, and the invoice page shows the validity time. Reloading the page within the validity time does not send another query.
- When the barcode cannot be retrieved, the invoice page shows a notice; the payment code can still be used.
- The query content is AES-encrypted with the HashKey and HashIV, each of which must be 16 characters.

## Foreign-currency invoices

ECPay collects payments in New Taiwan dollars only. When the invoice currency is not TWD, the module accepts the invoice through the WHMCS "Convert To For Processing" setting: WHMCS converts the invoice amount to TWD with the rates under Currencies, the module creates the ECPay order with the converted amount, and after payment the invoice is credited with the amount in the invoice currency.

### Activation

1. Add TWD under "System Settings → Currencies" and maintain the Base Conv. Rate of each currency.
2. In the settings of each payment method under "System Settings → Payment Gateways", set "Convert To For Processing" to TWD.

When "Convert To For Processing" is not set, foreign-currency invoices show no payment button. TWD invoices are not affected by this setting.

### Processing

- When an order is created, the module reads the balance (Balance) and currency of the invoice, sends them to ECPay with the order (`CustomField3`; for example, `1000USD` means USD 10.00) and stores them in the transaction record. The field is covered by the CheckMacValue and cannot be tampered with during payment.
- The module recalculates the converted amount passed by WHMCS with the rates under Currencies. When the difference exceeds 1% (a threshold below NT$ 1 counts as NT$ 1) or the rate cannot be read, the payment button is not shown and an entry is written to the Activity Log.
- A converted amount with decimals is rounded up to an integer regardless of the "Amounts with decimals" setting. The invoice page shows the pricing currency and the TWD amount actually charged.
- The amount range of the payment method is checked against the converted TWD amount.
- The payment notification or the scheduled query result returns the amount in the invoice currency, and the module credits the invoice with that amount; the ECPay fee is converted to the invoice currency at the same ratio. The Gateway Log records both amounts.
- When the currency of the order does not match the invoice, the invoice-currency amount has an invalid format, or the order of a TWD invoice carries an invoice-currency amount, the invoice is not credited and the case is listed as requiring manual confirmation.
- When the invoice balance changes after ATM, convenience store code or convenience store barcode payment details are issued, the original payment details are no longer shown and the client must obtain new ones; the payment deadline reminder is not sent either.
- The credited amount is the invoice balance at the time the order was created. Exchange rate changes during the payment period do not affect the credited amount.

### Refunds

Refunds from the admin area return the TWD amount of the original transaction to the cardholder:

- When WHMCS passes an amount in the invoice currency, the refund amount is calculated with the conversion ratio of the original transaction; a full refund returns the TWD amount of the original transaction.
- When WHMCS passes a TWD amount, it is rounded to the nearest integer; a difference of less than NT$ 1 from the original transaction amount is treated as a full refund.
- When the refund amount exceeds the original transaction amount, or the currency differs from that of the original transaction, no request is sent.
- When the exchange rate is adjusted after payment, the full refund amount WHMCS calculates with the new rate may differ from the original transaction amount, and the module treats it as a partial refund; installment transactions and transactions that used bonus point redemption are then rejected and must be handled in the ECPay merchant portal.

### E-invoices for foreign-currency invoices

When a foreign-currency invoice is collected through the conversion of this module, the e-invoice is issued for the TWD amount actually charged. See [Amounts and items](#amounts-and-items).

The WHMCS developer documentation does not state how "Convert To For Processing" passes the amount and currency to the gateway module, which currency is passed for refunds, or the currency of the credited amount. The flow above is not verified on an actual WHMCS installation; before activation, complete a payment, crediting and a refund with a foreign-currency invoice on a test site.

## Scheduled query

ECPay resends payment notifications that are not delivered, but only a limited number of times. When notifications keep being blocked by a firewall or WAF, invoices that clients have paid remain Unpaid. With "Query ECPay for missed notifications" enabled, the module [queries ECPay for orders](https://developers.ecpay.com.tw/2890/) and credits the paid ones.

### Activation

1. Confirm that `includes/hooks/ecpay.php` is uploaded.
2. Check "Query ECPay for missed notifications" in the settings of the payment method.
3. Confirm that the WHMCS system cron runs normally. Queries run at the end of each cron run. When the cron runs with command-line PHP, its version and extensions may differ from those of the website; it likewise requires PHP 8.1 or later and the `curl` extension, and must be able to connect to ECPay.

### Query schedule

When the module creates a payment form, it records the trade number in `mod_ecpay_trades`, keeping the latest 10 for each invoice and payment method. The WHMCS cron queries ECPay at the following times and credits the invoice only after the payment is confirmed.

| Case | Query times |
|---|---|
| Credit card, installments, Apple Pay, TWQR, WeChat Pay, e-payment, WebATM | 15 minutes, 2 hours, 1 day and 3 days after the form is created |
| ECPay PAY, All payment methods | 15 minutes, 2 hours, 1 day, 3 days, 7 days and 14 days |
| ATM, convenience store and cardless installments, before the payment details (application) notification is received | 1 hour, 1 day, 3 days, 7 days and 14 days |
| ATM and convenience store with payment details issued; cardless installments applied for (including those issued through All payment methods) | Every 12 hours, until 3 days after the payment deadline (for cardless installments, 7 days after the application) |

- At most 10 transactions are queried per cron run, and the payment methods take priority in turn.
- When ECPay responds that queries are too frequent (HTTP 403), queries for all payment methods pause for about 35 minutes.
- When ECPay reports no such order twice, the times in between are skipped and one more query is sent only at the last time point of the schedule.
- When ECPay cannot be reached, queries for that payment method are postponed by 15 minutes and do not count toward the number of queries.
- When the response from ECPay fails verification (commonly because the keys are set incorrectly), the transaction counts as queried once; other transactions are not affected.
- The crediting process is the same as for payment notifications, and a notification that arrives late does not credit the invoice a second time.
- Payment form records that received no notification are kept for 30 days; queries stop once a transaction is more than 90 days old.

### Cases that are not credited automatically

When the query result is paid but any of the following applies, the module only records "需人工確認" (manual confirmation required) in the Gateway Log and does not credit the invoice; when "Notify administrators of payment issues" is checked, an e-mail is also sent:

- The invoice is no longer Unpaid (for example, the payment was collected manually or the invoice was changed to Cancelled).
- The invoice ID, payment method or amount reported by ECPay does not match the record made when the form was created.
- The currency of the invoice does not match the order, or the invoice no longer exists.

### Notes

- ECPay query results cannot distinguish simulated payments. Once the module receives a simulated payment notification, it marks the transaction: scheduled queries stop, the admin invoice page offers no query, and daily reconciliation does not list it as a discrepancy. However, when a simulated payment is run against a production order and its notification is not delivered, a query treats the order as paid. Simulated payments must not be used on production invoices.
- In test mode without "Allow crediting in test mode" checked, transactions are not recorded and not queried.
- Scheduled query is a fallback for notifications that are not delivered and does not replace notifications. For ATM, convenience store and similar payment methods, the ECPay documentation states that the notification is authoritative.

## Refunds from the admin area

Credit card (`ecpay_credit`), credit card installments (`ecpay_installment`), ECPay PAY (`ecpay_gwpay`) and All payment methods (`ecpay_all`) can be refunded through the gateway on the Refund tab of an invoice in the WHMCS admin area. The module calls ECPay's [credit card capture and refund API](https://developers.ecpay.com.tw/2885/).

### Scope

- Limited to credit card transactions credited by this module. Payments recorded manually, credited by the legacy module or made with other payment methods must be handled in the ECPay merchant portal.
- For ECPay PAY and All payment methods, the payment method notified by ECPay must be credit card.
- When the Merchant ID is changed after crediting, transactions of the former merchant cannot be refunded here.
- One-time payment transactions can be refunded in full or in part; installment transactions can only be refunded in full.
- Transactions that use bonus point redemption can only be refunded in full.
- When an order is created, the module asks ECPay to return the [extra payment information](https://developers.ecpay.com.tw/5675/) in the notification. When this information shows that the transaction is an installment or used bonus point redemption, a partial refund is rejected before it is sent. For transactions credited by an earlier version, which have no such information, when ECPay rejects a partial refund, refund in full instead or handle the refund in the ECPay merchant portal.
- A transaction for which flexible installments were selected on the ECPay payment page is the same as an ordinary credit card transaction in WHMCS. The ECPay documentation states that installment transactions can only be refunded in full, but does not say whether this includes flexible installments; when a partial refund is rejected, refund in full instead or handle the refund in the ECPay merchant portal. The handling fee is charged to the cardholder separately by ECPay; confirm with ECPay how it is handled on a refund.

### Processing

Refunds are not accepted from 20:10 to 20:35 Taiwan time each day. ECPay runs settlement from 20:15 to 20:30, during which the capture and refund API must not be called.

Without a Merchant check code:

- The "refund" action is sent first.
- When a full refund is rejected (commonly because a same-day transaction is not yet settled), the "abandon" action is sent instead to cancel the authorization. Both return the full amount to the cardholder.
- When a partial refund is rejected, no further action is taken. A same-day transaction that is not yet settled cannot be partially refunded; try again the next day.

With a Merchant check code, and when the notification that credited the transaction carried an authorization number, the module first [queries the credit card transaction details](https://developers.ecpay.com.tw/2894/) at ECPay and then sends the action that matches the transaction status:

| Status reported by ECPay | Full refund | Partial refund |
|---|---|---|
| Authorized (not yet settled), settlement cancelled | Abandon | Rejected; try again after settlement |
| Pending settlement | Cancel settlement, then abandon | Refund |
| Settled | Refund | Refund |
| Cancelled, not authorized | Rejected; nothing to refund | Rejected; nothing to refund |

- When the amount already refunded according to ECPay plus the amount of this refund exceeds the transaction amount, the refund is rejected and the refundable balance is shown.
- When the query fails (no connection, queries too frequent, or a response that does not match the transaction), the flow without a Merchant check code is used.
- The queried status and the action sent are recorded in `CreditState` and `Action` in the Gateway Log.

### Refund results

| Shown in WHMCS | Description |
|---|---|
| Success | ECPay accepted the refund, and WHMCS records a refund transaction. |
| Declined | No money moved. The reason and the reply from ECPay are recorded in the Gateway Log. |
| Error: no definite reply from ECPay | The request was sent, but the connection was interrupted or timed out; the refund may have succeeded. See the description below. |
| Error: the refund request was not sent | The server could not connect to ECPay (the host could not be resolved, the connection was refused, certificate verification failed, or cURL is not installed). No money moved; retry directly after the problem is resolved. |

When the result is unknown, handling depends on whether the previous request can be confirmed with ECPay:

- Without a Merchant check code, or when the credit card transaction details could not be obtained before sending: the same transaction cannot be refunded from WHMCS again for one hour. After the lock is released, confirm in the ECPay merchant portal whether the previous refund succeeded before deciding whether to retry; when a partial refund is sent twice, ECPay treats it as another partial refund.
- With a Merchant check code, and when the credit card transaction details were obtained before sending: after two minutes the refund can be run again with the same amount. The module first queries the credit card transaction details. When the previous request took effect at ECPay, the module reports success and records the refund transaction without sending another request; when it did not, the request is sent again. When the details cannot be queried on the second attempt, no request is sent.
- When the previous request took effect but the amount of the second refund is different, the module rejects it; run the refund once with the same amount first so that WHMCS records the previous refund.

Responses from the ECPay capture and refund API and from the credit card transaction detail query carry no CheckMacValue. The module connects only to the ECPay hosts fixed in code, verifies the HTTPS certificate and does not follow redirects; details whose authorization number or amount does not match the transaction are not used.

### Other payment methods

| Payment method | Refund method |
|---|---|
| ATM, convenience store code, convenience store barcode, WebATM | Not credit card transactions; the capture and refund API does not apply. Handle the refund in the ECPay merchant portal, or contact ECPay |
| TWQR | According to the ECPay documentation, handled in the O'Pay portal |
| Apple Pay, WeChat Pay, e-payment, cardless installments | The ECPay documentation does not state whether the capture and refund API applies, so the module does not offer refunds. Confirm the refund method with ECPay |

After a refund is completed at ECPay or O'Pay, record it manually in WHMCS.

## Transaction information in the admin area

On WHMCS 8.2 or later, when a transaction ID is clicked under "Billing → Transactions List" in the admin area, the module shows information on that transaction.

- The module matches the transaction ID against the payment records in `mod_ecpay_trades`, then [queries ECPay for the order](https://developers.ecpay.com.tw/2890/) and shows the order status, amount, fee and creation time reported by ECPay, together with the invoice ID, MerchantTradeNo, payment method and payment time.
- When the notification that credited the transaction carried [extra payment information](https://developers.ecpay.com.tw/5675/), it is shown as well: for credit card, the last four card digits, authorization code, authorization number, installment periods and bonus point redemption; for ATM, the bank code and the last five digits of the payer account; for convenience store code, the store where the payment was made. For Apple Pay transactions, the last four card digits are those of the device account number.
- When ECPay cannot be reached, or the response from ECPay fails verification, only the payment record of the module is shown.
- When the Merchant ID is changed after crediting, transactions of the former merchant are not queried at ECPay.
- Refund transactions show the data of the original transaction.
- Transactions recorded manually, credited by the legacy module or processed by other gateways show that no payment record was found.
- ECPay is queried once each time the information is opened. ECPay limits the query frequency, so opening many transactions within a short time may make queries temporarily unavailable.

## Transaction records on the admin invoice page

After `includes/hooks/ecpay.php` is uploaded, the invoice page in the WHMCS admin area shows the ECPay transaction records of the invoice (the latest 20); nothing is shown when the invoice has no ECPay transactions. The content is output through the WHMCS `AdminInvoicesControlsOutput` hook, and its position depends on the WHMCS version.

- Items shown: trade number, ECPay trade number, payment method, amount, status, payment details (bank code and account, payment code or barcode numbers, payment deadline), extra payment information, and the times of creation, payment and the next scheduled query.
- Transaction records come from `mod_ecpay_trades`. For payment methods without "Query ECPay for missed notifications" enabled, a record exists only after a payment details notification or a payment notification is received.
- Transactions that are not yet credited offer "Query ECPay". The module [queries ECPay for the order](https://developers.ecpay.com.tw/2890/) immediately and credits the invoice when the order is paid, the invoice is Unpaid, and the invoice ID, payment method and amount all match the record; the result is shown above the transaction records. The crediting process is the same as for payment notifications and does not credit the invoice twice.
- "Query ECPay" does not require "Query ECPay for missed notifications" to be enabled and does not change the scheduled query timetable. It requires the `curl` extension and a connection from the server to ECPay.
- No query is offered in the following cases: the transaction is credited or is being credited; the transaction has received a simulated payment notification; the payment method is not active or has no keys configured; test mode is on without "Allow crediting in test mode" checked.
- ATM, convenience store code and convenience store barcode transactions with issued payment details that have not expired offer "Resend payment details", which e-mails the payment details of the transaction to the client once more. The content is the same as the [payment details e-mail](#payment-details-e-mail), and "E-mail payment details after a code is issued" does not need to be enabled. Nothing is sent when the invoice is no longer Unpaid, the unpaid amount differs from the amount when the payment details were issued, or the client has obtained new payment details. The payment details of a transaction are not sent again within 5 minutes; the result is recorded in the Gateway Log.
- The query and resend links carry a verification token that is bound to the action, invoice, transaction and administrator session and is invalid in other sessions.
- ECPay limits the query frequency, so many queries within a short time may make the function temporarily unavailable.

## Administrator alerts

When any of the following occurs, the module records an event and, depending on the settings of the payment method, sends an e-mail through the WHMCS `SendAdminEmail` API to the administrators who receive system notifications. The three settings are independent of each other and all off by default.

| Event | When it occurs | Setting that sends the e-mail |
|---|---|---|
| Payment not credited; manual confirmation required | A payment notification is received, but the invoice is not found or the currency of the invoice does not match the order; or the scheduled query result is paid, but the invoice is no longer Unpaid, the invoice does not exist, or the invoice ID, payment method or amount does not match the record. | Notify administrators of payment issues |
| Crediting failed | An error occurred while crediting, or WHMCS did not write the payment record. | Notify administrators of payment issues |
| Refund result unknown | The refund request was sent, but no definite reply was obtained from ECPay. | Notify administrators of payment issues |
| E-mail not sent | A payment details e-mail or a payment deadline reminder e-mail could not be sent. | Notify administrators of undelivered e-mails |
| Daily reconciliation found discrepancies, Daily reconciliation not completed | See [Daily reconciliation](#daily-reconciliation). | Notify administrators of reconciliation results |

- The e-mail contains the invoice ID, trade number, ECPay trade number, amount, payment method, environment and suggested handling, and does not contain the keys.
- The same event of the same transaction is recorded and notified once. The alert e-mails of the three settings are limited to a combined 20 per hour, and e-mails over the limit are not sent later; each event is still recorded in the Gateway Log.
- Alerts are triggered only by notifications that pass CheckMacValue verification, responses from ECPay APIs and the processes of the module itself. Requests that fail verification do not trigger alerts.
- The settings are per payment method and must be checked for each one. Recipients follow the notification settings of the WHMCS administrator accounts.
- Events are recorded in `mod_ecpay_state` whether or not an e-mail is sent, kept for 60 days, and listed under "Recent events" on the [admin overview page](#admin-overview-page), which states whether the alert e-mail was sent. When the alert settings are not checked, events can be seen on the overview page, in the [Dashboard summary](#dashboard-summary) or in the [daily digest e-mail](#daily-digest-e-mail).

### List of e-mails

The e-mails the module sends through WHMCS are listed below. Each has its own setting, and none is sent by default; when the server limits the number of e-mails sent (for example, an SMTP service with a daily cap), only the necessary ones need to be enabled.

| E-mail | Recipient | Setting | Volume |
|---|---|---|---|
| Payment details e-mail | Client | "E-mail payment details after a code is issued" of the payment method | One each time payment details are issued. |
| Payment deadline reminder | Client | "Reminder before the payment deadline (hours)" of the payment method; not sent when blank | One for each unpaid set of issued payment details. |
| Resend payment details | Client | None; run by an administrator on the admin invoice page | One per action. |
| Payment not credited, crediting failed, refund result unknown | Administrators | "Notify administrators of payment issues" of the payment method | One per event per transaction. |
| E-mail not sent | Administrators | "Notify administrators of undelivered e-mails" of the payment method | One per event per transaction. |
| Daily reconciliation found discrepancies, daily reconciliation not completed | Administrators | "Notify administrators of reconciliation results" of the payment method | At most one per Merchant ID per day. |
| E-invoice issuing failed | Administrators | "Notify administrators when issuing fails" of the e-invoice addon module | One each time an e-invoice is marked as Failed. |
| E-invoice not processed automatically after a refund | Administrators | "Notify administrators when a refund cannot be processed automatically" of the e-invoice addon module | One per refunded amount. |
| Number range stock low, no number range set for the next period | Administrators | "Notify administrators when number ranges run low" of the e-invoice addon module | One per period for each. |
| Daily digest | Administrators | "Daily digest e-mail" of the overview addon module | At most one per day. |

- The three administrator alerts of the payment methods are limited to a combined 20 per hour.
- Turning off any alert does not affect the feature itself: events, reconciliation results, e-invoice status and number range stock are still recorded as usual and shown on the corresponding admin pages.
- Notices of e-invoice issuing, voiding and allowances are sent to clients by ECPay; they do not go through the WHMCS mail settings and are not counted in the volumes above.
- When the number of e-mails is limited, the immediate alerts can be turned off, with only "Send only when items need attention" of the [daily digest e-mail](#daily-digest-e-mail) enabled.

## Daily reconciliation

The settings of the payment method provide "Daily reconciliation". When enabled, the WHMCS cron downloads ECPay's [merchant reconciliation file](https://developers.ecpay.com.tw/2896/) each day and compares it with the transaction records of the module and the payments recorded in WHMCS. The result is written to the Gateway Log; when "Notify administrators of reconciliation results" is checked, an e-mail is also sent when discrepancies are found.

### Activation

1. Add the public IP of the server under "系統開發管理 → 系統介接設定" in the ECPay merchant portal. The reconciliation file cannot be downloaded until the IP is added.
2. Confirm that `includes/hooks/ecpay.php` is uploaded and that the WHMCS system cron runs normally.
3. Check "Daily reconciliation" in the settings of the payment method. Reconciliation is per Merchant ID and covers the transactions of every payment method under that Merchant ID. It needs to be enabled on only one payment method per Merchant ID; when several payment methods have it enabled, only one of them runs it.
4. When e-mail alerts are needed, check "Notify administrators of reconciliation results" on the same payment method.

### What is reconciled

Reconciliation runs on the first cron run after 03:00 Taiwan time each day and covers transactions paid in the previous three days (by payment date). The discrepancies listed are:

| Discrepancy | Description |
|---|---|
| Paid at ECPay, not credited in WHMCS | The module has a record of the transaction but has not credited it, and WHMCS has no payment record with that ECPay trade number. |
| Amount mismatch | The module credited the transaction, but the amount differs from the reconciliation file. |
| Paid at ECPay, no module record | The trade number matches the format of this module (prefix, timestamp and invoice ID) and the corresponding invoice exists, but neither the module nor WHMCS has a record of the transaction. |
| Credited in WHMCS, absent from the ECPay statement | A transaction that the module credited within the reconciliation range does not appear in the reconciliation file. |

- Each discrepancy is reported once. Records are stored in `mod_ecpay_state` and kept for 60 days.
- The reconciliation file has no CheckMacValue. Results are for reference only, and the module does not credit, refund or change the status of transactions based on them. When "Paid at ECPay, not credited in WHMCS" appears, use "Query ECPay" on the admin invoice page, or handle the case manually after confirming it in the ECPay merchant portal.
- When the same Merchant ID is also used by other systems, transactions whose trade number does not match the format of this module are not listed as discrepancies. After "Trade number prefix" is changed, transactions created with the old prefix that the module has no record of are not listed either.
- Transactions that received a simulated payment notification are not listed as discrepancies.
- The ECPay reconciliation file does not include credit card refunds, so refunds are outside the comparison.
- The size limit of the reconciliation file is 8 MB, about 40,000 transactions; when the transactions paid within three days exceed this number, the download is treated as failed and reconciliation cannot run.
- ECPay allows only one reconciliation file download per minute, and the module downloads at most once per cron run. A failed download is retried after about 30 minutes, at most 3 times per day; on the third failure, administrators of payment methods with "Notify administrators of reconciliation results" checked receive "每日對帳未完成" (Daily reconciliation not completed).
- Test mode downloads from the ECPay test environment and requires "Allow crediting in test mode" to be checked. The public test merchant is shared by all developers, so download rate limits may be encountered.

## Admin overview page

`ecpay_overview` is an addon module that consolidates information on the payment methods and e-invoices in the WHMCS admin area. The page only reads the tables and settings of the module and sends no requests to ECPay.

Activate "ECPay Overview" under "System Settings → Addon Modules" and select the administrator roles allowed to view it under "Access Control"; the page is then opened from the "Addons" menu.

| Section | Content |
|---|---|
| Transaction statistics | For each payment method, the credited count and amount and the expired unpaid count in the last 7, 30 or 90 days, together with the current count and amount awaiting payment and the count of refunds whose result is not yet confirmed. |
| E-invoices | Shown when the [E-invoices](#e-invoices) addon module is activated. The number and amount of e-invoices issued and the number voided in the statistics period, together with the current Queued, Failed and Needs attention counts and the most recently queried number range stock. |
| Active payment methods | For each payment method, the environment (live or test), the time of the last notification received, and the settings of scheduled query, administrator alert e-mails (payment issues, e-mail not sent, reconciliation results), daily reconciliation, payment deadline reminder and transaction record retention in months. |
| Daily reconciliation | The date and result of the latest reconciliation for each Merchant ID. |
| Recent events | The latest 20 events listed under [Administrator alerts](#administrator-alerts), stating whether the alert e-mail was sent. |
| Recent discrepancies | The latest 20 discrepancies found by [daily reconciliation](#daily-reconciliation). |

- Statistics come from `mod_ecpay_trades`; records deleted under [Transaction record retention](#transaction-record-retention) are not counted.
- "Last notification received" is the time of the most recent notification of the payment method that passed verification and was processed, including payment notifications and payment details notifications. When clients have paid or obtained payment details but this column has not been updated for a long time, check the settings described in [Notification URL and firewall](#notification-url-and-firewall). The record is kept for 60 days and is shown as none received after that.
- "Export transactions (CSV)" exports the transactions created or paid within the statistics period. The columns are MerchantTradeNo, TradeNo, Invoice ID, Payment method, Merchant ID, Amount, ECPay payment type, Status, Created at, Paid at and Payment deadline; at most 10,000 rows are exported. Times are in Taiwan time.
- Records of events and discrepancies are kept for 60 days.
- The page and the export file do not contain the HashKey or HashIV.

### Dashboard summary

After "ECPay Overview" is activated, the WHMCS admin home page (Dashboard) gains the "綠界 ECPay" widget, registered by `modules/addons/ecpay_overview/hooks.php` through the `AdminHomeWidgets` hook.

| Item | Content |
|---|---|
| Credited today | The count and amount credited since midnight Taiwan time. |
| Awaiting payment, Refund unconfirmed | The current count and amount of issued payment details that have not expired, and the count of refunds whose result is not yet confirmed. |
| Last notification received | The time of the most recent verified ECPay notification across the payment methods. |
| Events in the last 24 hours, Discrepancies in the last 24 hours | The number of events listed under [Administrator alerts](#administrator-alerts) (including those whose alert e-mail was not sent) and the number of discrepancies found by [daily reconciliation](#daily-reconciliation). |
| E-invoices | Shown when the [E-invoices](#e-invoices) addon module is configured. The number of e-invoices issued today and the Queued, Failed and Needs attention counts, each linked to the corresponding filter. |

- The widget only reads the tables of the module and sends no requests to ECPay; WHMCS caches the data for 5 minutes.
- The widget is visible only to administrator roles with the "View Income Totals" permission and can be hidden from the widget menu of the Dashboard.

### Daily digest e-mail

The settings of "ECPay Overview" (Addon Modules → Configure) provide "Daily digest e-mail" (每日摘要信), which is not sent by default. When enabled, on the first WHMCS cron run after the "Digest delivery hour" (摘要的寄送時刻; 0 to 23, Taiwan time; the default is 8) each day, one e-mail is sent through the `SendAdminEmail` API to the administrators who receive system notifications.

| Option | Description |
|---|---|
| Do not send | The default. |
| Send daily | One e-mail per day. |
| Send only when items need attention | Sent only when any of the following applies at the time of the check: a refund result is not yet confirmed, events or discrepancies occurred in the last 24 hours, or e-invoices are Failed or Needs attention. |

- The content covers the count and amount credited in the last 24 hours, the current counts awaiting payment and of unconfirmed refunds, the time of the last notification received, the events and discrepancies of the last 24 hours (at most 10 of each are listed, including those whose alert e-mail was not sent), and the number of e-invoices issued together with the Queued, Failed and Needs attention counts.
- The check and the delivery take place once per day. A failed delivery is recorded in the Activity Log and is not retried on the same day.
- "Send only when items need attention" is evaluated at the delivery hour; items that occur later on the same day are included in the digest of the next day.
- This e-mail is independent of the immediate alerts in [List of e-mails](#list-of-e-mails), and the content may overlap.
- The e-mail is triggered by the `AfterCronJob` hook in `modules/addons/ecpay_overview/hooks.php`; the addon module must be activated and the WHMCS system cron must run normally.

## E-invoices

`ecpay_invoice` is an addon module that issues B2C e-invoices through ECPay after an invoice is paid, with lookup, printing, voiding, void and reissue, and allowances in the WHMCS admin area. The module calls ECPay's [B2C e-invoice API](https://developers.ecpay.com.tw/7896/). E-invoices with a tax ID are issued through the same API; a separate application for B2B e-invoices is not required.

E-invoices and payments are two separate ECPay services, and the HashKey and HashIV used for integration are different. Before use, apply to ECPay for the e-invoice service and complete the number range setup in the ECPay merchant portal. This module is independent of the payment methods; e-invoices can also be issued for invoices collected through other gateways or credited manually.

Confirm with an accountant before activation whether the issuing time, the tax types and the allowance procedure comply with tax regulations.

### Activation

1. Upload `modules/addons/ecpay_invoice/` and `modules/gateways/ecpay/`. No ECPay payment method needs to be activated.
2. Activate "ECPay E-Invoice" under "System Settings → Addon Modules", enter the settings under "Configure", and select the administrator roles allowed to use it under "Access Control".
3. Check "Test mode" first and confirm the issuing, voiding and allowance flows on a test site.
4. Open the admin page from "Addons → ECPay E-Invoice". While the settings are incomplete, the top of the page lists the outstanding items.

Automatic issuing requires the WHMCS system cron to run normally.

### E-invoice settings

| Setting | Description |
|---|---|
| Merchant ID (特店編號), HashKey, HashIV | The integration credentials of ECPay e-invoices, available in the ECPay merchant portal under "系統介接設定". |
| Test mode (測試模式) | Uses the ECPay test environment and ECPay's public test merchant instead of the entered Merchant ID and keys. E-invoices issued in the test environment are not uploaded to the Ministry of Finance. |
| Admin language (後台語言) | Traditional Chinese or English; the default is Traditional Chinese. See [Admin language](#admin-language). |
| Issue automatically after payment (付款後自動開立) | Paid invoices are queued and issued by the WHMCS cron. When unchecked, e-invoices can only be issued manually on the admin page. |
| Days to delay issuing after payment (付款後延遲開立天數) | 0 to 30; the default is 0. The number of days after payment on which automatically issued e-invoices are issued; when the invoice has been refunded or cancelled by the due date, the e-invoice is not issued. Manual issuing on the admin page is not affected by this setting. |
| Tax type (課稅類別) | Taxable, Zero-rated, Tax-exempt, or Determined by WHMCS tax. Amounts are always sent as tax-inclusive amounts, and the tax of taxable e-invoices is calculated by ECPay. See [Tax type](#tax-type). |
| Tax type for untaxed items (未課稅項目的課稅類別) | When the tax type is "Determined by WHMCS tax", untaxed items are issued as Zero-rated (the default) or Tax-exempt. |
| Mixed tax e-invoices (混合稅率發票) | Issues a mixed tax e-invoice when one invoice contains both taxable and untaxed items. A prior application to ECPay is required. |
| Zero tax rate reason (零稅率原因) | Used for zero-rated e-invoices and for mixed tax e-invoices with zero-rated items. Codes 71 to 79 correspond to Article 7, Subparagraphs 1 to 9 of the Business Tax Act. When not specified, the field is not sent and the ECPay merchant portal setting applies. |
| Customs clearance (通關方式) | The customs clearance mark of zero-rated and mixed tax e-invoices: Not exported through customs (the default) or Exported through customs. |
| E-invoice items (發票品項) | List each invoice item, or Combine into a single item. |
| Name of the single item (單一品項的品名), Item unit (品項單位) | The name and unit used when items are combined into a single item. The name is also the default item name for allowances. |
| Product service ID (產品服務別代號) | Optional. When number range categories are set up by product service at ECPay, enter the corresponding code. |
| Field name for the tax ID (統一編號的欄位名稱) | Optional. The field name of a field in "Custom Client Fields". When blank, the Tax ID field of the client profile is used. |
| Field name for the mobile barcode (手機條碼的欄位名稱), Field name for the donation code (捐贈碼的欄位名稱), Field name for the citizen digital certificate (自然人憑證的欄位名稱) | Optional. The field name of a field in "Custom Client Fields". When blank, nothing is read from that field. |
| Allow clients to choose the issuing method in the client area (客戶可於客戶中心選擇開立方式) | Provides a form in the client area where clients choose a carrier, a donation or a tax ID. See [Client choice of issuing method](#client-choice-of-issuing-method). |
| Verify mobile barcodes and donation codes before issuing (開立前驗證手機條碼與捐贈碼) | "Do not verify", "Use the ECPay carrier when not found" or "Mark as Failed when not found". See [Buyer details](#buyer-details). |
| Process e-invoices automatically after refunds (退款後自動處理發票) | "Do not process automatically" (the default), "Void when possible; otherwise issue an allowance" or "Always issue an allowance". See [E-invoices after a refund](#e-invoices-after-a-refund). |
| Automatic allowance method (自動折讓的方式) | Automatic allowances after a refund use Paper allowance (the default) or Online allowance. |
| Record the e-invoice number in the invoice notes (於帳單備註記錄發票號碼) | After issuing, adds the e-invoice number to the Notes of the invoice. |
| Notify administrators when issuing fails (開立失敗時通知管理員) | Off by default. An e-mail is sent when an e-invoice is marked as Failed. When unchecked, it is only listed under "Failed" and recorded in the Activity Log. |
| Notify administrators when a refund cannot be processed automatically (退款後未能自動處理時通知管理員) | Off by default. An e-mail is sent when "Process e-invoices automatically after refunds" is enabled and an e-invoice cannot be voided or given an allowance automatically. When unchecked, it is only listed under "Needs attention" and recorded in the Activity Log. See [E-invoices after a refund](#e-invoices-after-a-refund). |
| Notify administrators when number ranges run low (字軌不足時通知管理員) | Off by default. An e-mail is sent when the number range stock is below the threshold, or when no number range exists for the next period at the end of a period, once per period for each case. When unchecked, only the admin page shows a notice. See [Number range stock](#number-range-stock). |
| Low number range threshold (字軌存量提醒門檻) | Optional. See [Number range stock](#number-range-stock). |
| Show e-invoices in the client area (於客戶中心顯示發票) | See [Client area](#client-area). |
| Notification URL (通知網址) | Optional. The URL used for buyer consent notifications of [online allowances](#online-allowance); the WHMCS System URL is used when blank. Enter it when WHMCS is behind a reverse proxy and the System URL differs from the public URL. |
| Custom number prefix (自訂編號前綴) | The prefix of the custom number (RelateNumber) sent to ECPay; the default is `WH`. Set different prefixes when several WHMCS installations share one Merchant ID. |

### Buyer details

The module decides the issuing method from the client profile, checking the table below from top to bottom:

| Client profile | Issuing method |
|---|---|
| Has a tax ID and an address | An e-invoice with a tax ID is issued and marked for printing (`Print=1`). The buyer name is the Company Name, or the client name when the Company Name is blank. |
| Has a tax ID and no address | An e-invoice with a tax ID is issued and stored in the ECPay e-invoice carrier. |
| Has a donation code | Donation. |
| Has a mobile barcode | Stored in the mobile barcode carrier. |
| Has a citizen digital certificate barcode | Stored in the citizen digital certificate carrier (`CarrierType=2`). |
| None of the above | Stored in the ECPay e-invoice carrier. |

- The client must have an e-mail address; without one, no e-invoice is issued.
- The tax ID must be 8 digits with a correct check digit. When the Tax ID field is used, content that is not 8 digits (for example, a tax number of another country) is treated as no tax ID; when a field in "Custom Client Fields" is specified, the e-invoice is not issued when the content is invalid.
- The donation code must be 3 to 7 digits; the mobile barcode must be "/" followed by 7 letters, digits or symbols; the citizen digital certificate barcode must be 2 letters followed by 14 digits. Lowercase letters are converted to uppercase.
- ECPay provides no verification API for citizen digital certificate barcodes, so the module checks the format only.
- When "Allow clients to choose the issuing method in the client area" is enabled and the client has saved a choice, the e-invoice is issued according to that choice and the table above is not applied.
- When "Verify mobile barcodes and donation codes before issuing" is enabled, the module calls ECPay's [mobile barcode verification](https://developers.ecpay.com.tw/7886/) or [donation code verification](https://developers.ecpay.com.tw/7891/) API before issuing. When no data is found, depending on the setting, the e-invoice is stored in the ECPay e-invoice carrier instead (with the reason noted in the buyer column) or the record is marked as Failed. Verification goes through the Ministry of Finance system; when the connection fails or no result is available, the e-invoice is issued as usual.
- When the data is invalid, no request is sent and the record is marked as Failed; it can be issued again after the client profile is corrected.

### Tax type

| Setting | Issuing method |
|---|---|
| Taxable | All invoices are issued as taxable e-invoices (`TaxType=1`). |
| Zero-rated | All invoices are issued as zero-rated e-invoices (`TaxType=2`), with the customs clearance mark and the zero tax rate reason. |
| Tax-exempt | All invoices are issued as tax-exempt e-invoices (`TaxType=3`). |
| Determined by WHMCS tax | Decided for each invoice from its content; see the description below. |

With "Determined by WHMCS tax":

- Invoice items marked Taxed on an invoice whose tax rate is above 0 are taxable. When the invoice tax rate is 0 (for example, a Tax Exempt client) or the item is not marked Taxed, the item is issued as zero-rated or tax-exempt according to "Tax type for untaxed items".
- When all items are taxable, a taxable e-invoice is issued; when no item is taxed, a zero-rated or tax-exempt e-invoice is issued.
- When both kinds exist, a mixed tax e-invoice (`TaxType=9`) is issued and each item states its tax type. When "Mixed tax e-invoices" is unchecked, the record is marked as Failed.
- Tax Support under "Tax Configuration" in WHMCS must be enabled, and the invoice tax rate must be 5%. When Tax Support is not enabled or the rate is different, the record is marked as Failed.
- When a mixed tax e-invoice is issued with combined items (for example, the invoice has credit applied), one item is issued for each tax type and the applied credit is apportioned by amount.

Other points:

- According to the ECPay documentation, mixed tax is limited to two combinations, taxable with tax-exempt or taxable with zero-rated, and requires a prior application to ECPay.
- The zero tax rate reason is sent only with e-invoices that contain zero-rated items. ECPay does not issue an e-invoice that carries a zero tax rate reason when its tax types do not include zero-rated.
- An allowance on a mixed tax e-invoice requires the tax type of the allowance to be selected, and the allowance balance is calculated separately for each tax type.
- The list, the detail page and the export file show the tax type of the e-invoice; for mixed tax e-invoices, the amount of each tax type is shown as well.
- The conditions for each tax type, the zero tax rate reason and the customs clearance method are determined under the Business Tax Act; confirm them with an accountant before activation.

### Amounts and items

- The e-invoice amount is the invoice Total rounded to the nearest integer, that is, the amount actually charged after applied credit (Credit) is deducted. Invoices with an amount of 0 are not issued, for example invoices paid in full with credit.
- A foreign-currency invoice is issued only when it was collected in TWD through the conversion of this module (see [Foreign-currency invoices](#foreign-currency-invoices)) and the invoice-currency amounts collected add up to the invoice Total. The e-invoice amount is the TWD amount actually charged, and the items are converted proportionally. Foreign-currency invoices collected by other means are not queued.
- When a foreign-currency invoice is refunded, the refunded amount is converted to TWD by the ratio of the e-invoice amount to the invoice amount and used for the notice described in [E-invoices after a refund](#e-invoices-after-a-refund).
- Add Funds invoices are issued as well after payment.
- When items are listed individually, taxable items priced exclusive of tax are converted to tax-inclusive amounts, discounts are listed as items with negative amounts, and the rounding difference between the item total and the e-invoice amount is added to the item with the largest amount.
- Items are always combined into a single item in the following cases: the invoice has credit applied; the invoice has no item with a non-zero amount; the difference between the item total and the e-invoice amount exceeds a rounding difference; there are more than 999 items.
- Line breaks and control characters are removed from item names, and item names are truncated to 100 characters.

### Issuing flow

1. After an invoice is paid, the module adds a Queued record in the WHMCS `InvoicePaid` hook. No connection to ECPay is made at this point, and the payment flow is not affected.
2. Each WHMCS cron run (`AfterCronJob` hook) processes the Queued records that are due, at most 20 per run.
3. After issuing succeeds, the e-invoice number, issue time and random code are recorded.

- An invoice has only one Queued or Issued record at a time. It can be issued again only after the e-invoice is voided or issuing has failed.
- The custom number (RelateNumber) is fixed when the record is created and reused on retries. Before a retry, the module [queries the e-invoice](https://developers.ecpay.com.tw/7923/) at ECPay by RelateNumber; when the e-invoice is already issued, it is recorded and not issued again.
- When the connection fails, ECPay has no usable number range or requests are rate limited, the record stays Queued and is retried at intervals of 5 minutes, 15 minutes, 1 hour, 6 hours and 24 hours; when the 6th attempt still fails, the record is marked as Failed.
- When the buyer details are invalid or ECPay replies with another error, the record is marked as Failed directly, and the reason is shown on the admin page.
- The invoice must be Paid when the e-invoice is issued. When the invoice has been refunded or cancelled after queuing, the e-invoice is not issued.
- With "Days to delay issuing after payment" set, automatically issued records become due only after that number of days from payment. The delay is handled by the Queued records of the module; ECPay's delayed issuing API is not used.
- E-invoice issue notices are sent by ECPay according to the merchant portal settings; the module sends no e-mail of its own.

### Admin page

The admin page lists the e-invoice records, which can be filtered by status or searched by invoice ID or e-invoice number. The number range stock is shown above the list; the invoice page in the WHMCS admin area also shows the e-invoice status of the invoice and a management link.

| Action | Description |
|---|---|
| Issue | Issues the e-invoice immediately after an invoice ID is entered, regardless of the "Issue automatically after payment" setting. |
| Issue now, Retry issuing | Processes a Queued record immediately, or issues a Failed record again. |
| Query ECPay | Looks up the e-invoice by RelateNumber. When ECPay has issued the e-invoice and the module has not recorded it, it is recorded; when it is voided at ECPay, the record is updated to Voided; the allowance records are synchronized as well. |
| Void e-invoice | Calls the [void e-invoice API](https://developers.ecpay.com.tw/7906/); a reason is required (up to 20 characters). After voiding, an e-invoice can be issued for the same invoice again. |
| Void and reissue | Calls the [void and reissue API](https://developers.ecpay.com.tw/7918/) and reissues the e-invoice from the current client profile and invoice content; the e-invoice number and issue time stay the same. For use when the buyer details are wrong; a reason is required (up to 20 characters). |
| Issue allowance (paper) | Calls the [general allowance API](https://developers.ecpay.com.tw/7901/); an amount and a reason are required. After issuing, the allowance note must be signed by the buyer and kept on file. When the client has an e-mail address, the allowance notice is sent by ECPay. |
| Submit online allowance | Calls the [online allowance API](https://developers.ecpay.com.tw/15391/). See [Online allowance](#online-allowance). |
| Void allowance, Cancel allowance | Calls the [void allowance API](https://developers.ecpay.com.tw/7911/) or, for an online allowance awaiting buyer consent, the [cancel online allowance API](https://developers.ecpay.com.tw/7913/); a reason is required. |
| Get print URL | Calls the [e-invoice print API](https://developers.ecpay.com.tw/7949/) to obtain the URL of the ECPay print page, valid for 1 hour. The format can be Standard (single-sided or double-sided), Thermal paper, A4 or A5. |
| Resend notice | Calls the [e-invoice notification API](https://developers.ecpay.com.tw/7938/); ECPay sends the e-invoice issue notice, e-invoice void notice, allowance notice or allowance consent notice to the current e-mail address of the client. |
| Check number ranges | Queries the [number range stock](#number-range-stock) immediately. |
| Batch actions | After records are selected in the list, "Retry issuing (Failed only)" or "Query ECPay" runs on each record in turn, and the numbers of records that succeeded, were not completed and were skipped are shown. |
| Issuing method of the client | Available when "Allow clients to choose the issuing method in the client area" is checked. Enter a client ID above the list, or open the page from the link on the e-invoice detail page, to view, change or clear the issuing method of the client. See [Client choice of issuing method](#client-choice-of-issuing-method). |
| Export CSV | Exports the e-invoice records according to the current filter and search conditions. |

- When an e-invoice has an allowance that is not voided or is awaiting buyer consent, the allowance must be voided or cancelled before the e-invoice can be voided or voided and reissued.
- According to the ECPay documentation, e-invoices of the previous period cannot be voided after the 13th of each odd-numbered month; issue an allowance instead.
- For void and reissue, the invoice must be Paid and the items are limited to 200. After void and reissue, the e-invoice can be voided or given an online allowance only once ECPay has updated its upload status.
- The allowance form carries the allowance balance at the time the page was rendered; when the balance has changed (for example, the same form is submitted again after a reload), nothing is sent, which prevents a duplicate allowance.
- "Query ECPay" compares the allowance balance reported by ECPay with the record of the module and notes a difference in the result.
- Only e-invoices marked for printing when issued can be printed, that is, e-invoices with a tax ID whose client has an address. ECPay does not provide printing for e-invoices stored in a carrier or donated.
- The ECPay test environment does not send notice e-mails.
- The columns of the export file are invoice ID, e-invoice number, issue time, amount, tax type, allowance amount, buyer, status, Merchant ID, RelateNumber and note; at most 5,000 rows are exported, without the random code. The file is UTF-8 with a byte order mark and opens directly in Excel; content beginning with `=`, `+`, `-` or `@` is prefixed with a single quote so that spreadsheets do not treat it as a formula.
- Batch actions process at most 20 records at a time and connect to ECPay for each record; when ECPay replies that requests are too frequent, processing stops immediately and the remaining records are not processed. Voiding, allowances and void and reissue are not available as batch actions.
- The actions above are limited to e-invoices issued under the currently configured Merchant ID.
- ECPay limits the request rate; on an HTTP 403 reply, try again after 30 minutes as stated in the ECPay documentation.

### E-invoices after a refund

The following e-invoices are listed under the "Needs attention" filter and flagged in the list, on the detail page and on the invoice page in the WHMCS admin area:

- The invoice is refunded, cancelled or deleted, and the e-invoice is not yet fully covered by allowances.
- The invoice is still Paid, but the refunded amount is higher than the allowance amount (partial refund).

The allowance form on the detail page is prefilled with the refunded amount not yet covered by an allowance, to be submitted after confirmation. For a full refund still within the voiding period, the e-invoice can be voided instead. The refunded amount is taken from the WHMCS transaction records (Transactions).

#### Automatic processing

"Process e-invoices automatically after refunds" defaults to "Do not process automatically". With another option selected, each WHMCS cron run processes e-invoices that have refund transactions and whose refunded amount is higher than the allowance amount, at most 5 per run:

| Setting | Processing |
|---|---|
| Void when possible; otherwise issue an allowance | The e-invoice is voided when the refund is in full, the e-invoice has no allowances and it is still within the voiding period; in all other cases an allowance is issued for the refunded amount not yet covered by an allowance. When ECPay does not accept the void, an allowance is issued instead. |
| Always issue an allowance | An allowance is issued for the refunded amount not yet covered by an allowance. |

- The voiding period ends at midnight (Taiwan time) on the 13th of the period that follows the period of the e-invoice; for example, e-invoices of November and December are no longer voided automatically from 13 January of the following year.
- The allowance reason is "帳單退款" (invoice refund), and the item name is the "Name of the single item" setting. The allowance method follows "Automatic allowance method": after a paper allowance is issued, the allowance note must still be signed by the buyer and kept on file; an [online allowance](#online-allowance) takes effect only after the buyer consents.
- Only refunds in the WHMCS transaction records are processed. An invoice that is cancelled or deleted without a refund transaction is not processed and stays under "Needs attention".
- When the refunded amount is higher than the e-invoice amount, the e-invoice amount is the limit. Refunds of foreign-currency invoices are converted to TWD by the ratio of the e-invoice amount to the invoice-currency amount.
- A mixed tax e-invoice is processed only when the refunded amount equals the entire allowance balance, with a separate allowance for the balance of each tax type; for a partial refund the tax type cannot be determined, so it is not processed automatically.
- Each refunded amount is processed once. When the request definitely did not reach ECPay, or ECPay replies that requests are too frequent, processing is tried again on the next cron run. When ECPay does not accept the request, or no response is received after it is sent (result unknown), it is not retried: the reason is recorded in the note of the record, the record is listed under "Needs attention", and an e-mail is also sent when "Notify administrators when a refund cannot be processed automatically" is checked. When the invoice later has a new refund, the entire amount not yet covered by allowances is processed again.
- The module does not connect to ECPay at the moment of the refund. Refunds from the WHMCS admin area, and refund transactions added manually after a refund in the ECPay merchant portal, are both processed by the WHMCS cron.
- Only e-invoices issued under the currently configured Merchant ID are processed.
- The results of automatic processing are recorded in the Activity Log. Confirm with an accountant before activation whether voiding and allowances comply with tax regulations, and how signed allowance notes are collected.

### Online allowance

For an online allowance, ECPay e-mails the buyer, and the allowance takes effect only after the buyer consents in the e-mail; no paper allowance note needs to be collected.

1. Enter the amount and the reason on the detail page and submit. The allowance is listed as "Awaiting buyer consent", and its amount counts toward the allowance amount immediately.
2. ECPay sends the consent notice. The buyer must consent within 72 hours; "Resend consent notice" sends the notice again.
3. After the buyer consents, ECPay notifies `modules/gateways/callback/ecpay_invoice.php`, and the module verifies the CheckMacValue and updates the allowance to Issued.
4. When the buyer does not consent in time, the WHMCS cron first queries ECPay and marks the allowance as "Expired without consent" after confirming that it did not take effect; the allowance can also be cancelled while it is awaiting buyer consent.

- The notification URL is the WHMCS System URL (or the "Notification URL" setting) followed by the path above. It must be reachable by ECPay and use HTTPS on port 443. When a firewall or WAF is in place, allow this path as described in [Notification URL and firewall](#notification-url-and-firewall).
- When no notification is received, "Query ECPay" synchronizes the allowance status.
- Allowances awaiting buyer consent are not listed in the allowance query of ECPay and are reflected only in the allowance balance. When no response is received from ECPay on submission, use "Query ECPay" first to confirm that the balance matches the record of the module before deciding whether to resubmit; when the buyer later consents and the module has no record of the allowance, the module adds the record from the allowance balance in the notification.
- When ECPay rejects a cancellation, the module queries ECPay: when the buyer has consented, the record is updated to Issued; when ECPay no longer holds the allowance, the record is updated to Cancelled.
- The client must have an e-mail address.
- The ECPay test environment does not send consent notices, so the buyer consent flow cannot be completed in the test environment.

### Number range stock

With "Low number range threshold" set, the WHMCS cron calls the [number range query API](https://developers.ecpay.com.tw/7881/) each day:

- When the remaining numbers of the range in use for the current period fall below the threshold, the admin page shows a notice; when "Notify administrators when number ranges run low" is checked, an e-mail is also sent to administrators, once per period.
- Within 10 days of the end of the period, the next period is queried as well; when no number range is set for the next period, a notice is shown in the same way, and when the alert is checked a separate e-mail is sent, once per period.
- The most recently queried stock is shown on the e-invoice admin page and the overview page; when the alert is not checked, the stock is still queried and updated each day. Without a threshold, no automatic query runs; "Check number ranges" on the admin page queries the stock on demand.

Only number ranges for general tax whose product service ID matches the setting are counted. The stock is the figure at the time of the query.

### Client area

With "Show e-invoices in the client area" checked:

- An e-invoice list page (`index.php?m=ecpay_invoice`) is added to the Billing menu of the client area. It lists the issued and voided e-invoices of the logged-in client: invoice ID, e-invoice number, issue time, amount, buyer type and status. The page text is shown in Traditional Chinese, Simplified Chinese, Japanese or English according to the language of the client.
- The invoice page (`viewinvoice.tpl`) can use the template variable `{$ecpayInvoice}`, with the fields `number`, `date`, `amount`, `buyer`, `status` and `void`. The variable is provided only when the logged-in client owns the invoice. The module does not modify themes; add the variable to the template where needed, for example:

```smarty
{if $ecpayInvoice}<p>{$ecpayInvoice.number|escape} ({$ecpayInvoice.date|escape})</p>{/if}
```

The template of the list page is at `modules/addons/ecpay_invoice/templates/invoices.tpl`. The page does not show the random code.

E-invoice data is provided to users who can operate the client account; the module does not additionally check the individual permissions of users (Users).

### Client choice of issuing method

With "Allow clients to choose the issuing method in the client area" checked, the e-invoice page of the client area (`index.php?m=ecpay_invoice`) shows a form where the client chooses one of the following:

| Issuing method | Content to enter |
|---|---|
| ECPay e-invoice carrier | None. |
| Mobile barcode carrier | The mobile barcode. |
| Citizen digital certificate carrier | The citizen digital certificate barcode. |
| Donation | The donation code. |
| Tax ID | The tax ID; a buyer name may also be entered (up to 60 characters). When it is blank, the Company Name is used, or the client name when the Company Name is also blank. |

- The format is checked on saving, with the same rules as in [Buyer details](#buyer-details). When "Verify mobile barcodes and donation codes before issuing" is enabled, ECPay is also queried before saving to check that the mobile barcode or donation code exists, and nothing is saved when no data is found. Each client is limited to 5 queries within 10 minutes; when the limit is exceeded or ECPay cannot respond, only the format is checked.
- Once a client has saved a choice, the e-invoices of the client are issued accordingly, and the Tax ID field and the "Custom Client Fields" fields are no longer read. Clients who have not saved a choice still follow the rules in [Buyer details](#buyer-details).
- A change applies from the next e-invoice. Queued and Failed records read the choice in effect at the time they are actually issued; issued e-invoices are not affected and are [voided and reissued](#admin-page) by an administrator when a change is needed.
- When the tax ID is chosen and the client profile has an address, the e-invoice is marked for printing (`Print=1`).
- When only this setting is checked and "Show e-invoices in the client area" is not, the page shows only the form; the page is still added to the Billing menu.
- Administrators can set or clear the issuing method for a client on the e-invoice admin page, which also shows the buyer type that the next e-invoice of the client will use. The admin area checks the format only and does not query ECPay. Changes are recorded in the Activity Log, and the entry contains only the client ID and the kind of issuing method. After the issuing method is cleared, the client follows the rules in [Buyer details](#buyer-details) again.
- When a client is deleted in WHMCS, the module deletes the stored issuing method of the client through the `PreDeleteClient` hook. Setting a client to Closed does not delete it.
- After the setting is unchecked, saved choices remain in the table but are no longer applied.
- The form text is shown in Traditional Chinese, Simplified Chinese, Japanese or English according to the language of the client.

## Security

### Notifications

- The CheckMacValue of every notification is verified first, with a constant-time comparison. Notifications that fail verification are not read, and nothing is written to the database.
- Notification content is parsed directly from the raw request and does not use input values processed by WHMCS; notifications with duplicate fields, an invalid format or oversized content are rejected.
- A notification must match the configured Merchant ID, and the order must have been created by the same payment method.
- The invoice ID is taken from a field that is written when the order is created and protected by the CheckMacValue; it is not derived from the trade number.
- The order form and the notifications use the same keys, and the form content is visible to the client; content that carries order-creation fields is not treated as a notification even when its CheckMacValue is correct.
- Simulated payments (`SimulatePaid=1`) and test-mode notifications are not credited.
- When ECPay's public test merchant or test keys are entered without test mode enabled, the module treats the payment method as not configured: no payment button is shown, no notification is accepted, no query is sent and no refund is made.
- The credited amount is the amount actually received as reported by ECPay and must be an integer greater than 0.
- Each transaction is credited only once. This covers resent notifications, notifications that arrive at the same time, a payment found by a notification and a scheduled query at the same time, and notifications resent after the payment record is deleted in the admin area.
- Payment details and extra payment information are format-checked before they are stored and fully escaped when displayed. Extra payment information keeps only fields such as the last four card digits and the authorization code; the first six card digits are not stored.
- For notifications that fail verification, only a few fields are logged, and only letters and digits are kept; requests whose CheckMacValue has an invalid format are not logged.
- The source IPs of notifications can additionally be restricted.

### Scheduled query and refunds

- The URLs of the ECPay hosts are fixed in code and cannot be changed through settings or input. Only HTTPS is used, certificates are verified, redirects are not followed, and both the connection time and the response size are limited.
- A query response must pass CheckMacValue verification, and its Merchant ID and trade number must match the request.
- Only trade numbers recorded by the module are queried; when the query result is paid, the invoice is credited only when the invoice ID, payment method and amount all match the record.
- Refunds are limited to transactions credited by the module, and the amount cannot exceed the original transaction amount.
- Transaction information in the admin area queries only transactions credited by the module; when the trade number reported by ECPay does not match the record, its content is not used.
- A refund with an unknown result temporarily locks the transaction; the transaction is left unlocked only when the request definitely did not reach ECPay.
- When the previous request is confirmed with ECPay before another refund, it is treated as having taken effect only when the increase in the refunded amount matches the previous request (or the authorization of the transaction has been cancelled).
- The Merchant check code is stored as a password field and does not appear on pages or in logs.
- The response of the convenience store barcode query must be decryptable with the merchant keys, and its Merchant ID and payment code must match the request; the barcode content is format-checked before display.

### Admin invoice page, administrator alerts and daily reconciliation

- The transaction records on the admin invoice page are fully escaped before output, and no script is output.
- The "Query ECPay" and "Resend payment details" links carry a verification token that is calculated with the merchant keys and bound to the action, invoice ID, trade number and administrator session; nothing runs when verification fails. Queries are limited to the transactions the module recorded under that invoice, and the crediting conditions are the same as for scheduled queries.
- Administrator alerts are triggered only by notifications that pass CheckMacValue verification, responses from ECPay APIs and the processes of the module itself, and are subject to an hourly limit.
- The download URL of the reconciliation file is fixed in code; only HTTPS is used, with certificate verification, and the response size is limited to 8 MB.
- The reconciliation file has no CheckMacValue. Its content is used only for comparison, records and alerts, and never to credit, refund or change the status of transactions; control characters and markup are removed and the length is limited before it is written to records and e-mails.

### Admin overview page and e-invoices

- The pages of both addon modules are restricted to the permitted administrator roles by the WHMCS "Access Control" setting, and the content is fully escaped before output.
- Actions on the e-invoice admin page are always sent by POST and carry a verification token that is calculated with the e-invoice keys and bound to the administrator session; nothing runs when verification fails. The forms also carry the WHMCS form token.
- The hosts of the e-invoice API are fixed in code; only HTTPS is used, with certificate verification, and responses must be decryptable with the e-invoice HashKey and HashIV.
- When an invoice is paid, only a Queued record is added; no connection to ECPay is made during the payment flow.
- The e-invoice record table does not store the name, address or e-mail address of the buyer; only the buyer type and the tax ID or donation code are recorded.
- The CheckMacValue of an online allowance consent notification is verified first (MD5 according to the ECPay specification), with a constant-time comparison; notifications that fail verification are not read. A notification acts only on an e-invoice that was issued under the currently configured Merchant ID and has a matching e-invoice number: it updates a recorded allowance to Issued, or adds an allowance that the module has no record of; it does not change the amounts of the e-invoice or of existing allowances.
- A print URL is shown only when it is an HTTPS URL under the `ecpay.com.tw` domain, and it opens in a new tab.
- Export is a read-only GET request limited to administrators who can use the addon module; the export file contains no keys or random codes and guards against spreadsheet formula injection.
- The e-invoice list in the client area and the template variable on the invoice page provide only the e-invoices of the logged-in client.
- The issuing method form in the client area is sent by POST and carries a verification token bound to the client ID and the session; nothing is saved when verification fails. The record saved always belongs to the logged-in client, and the form does not accept a client ID. The content is format-checked before saving and fully escaped on output.
- The queries the form sends to ECPay are limited per client, so that ECPay does not suspend service because of too many requests.
- Automatic processing after refunds is run only by the WHMCS cron, and a record is locked while it is processed; when the result is unknown after the request is sent, it is not retried, which prevents a duplicate allowance.
- The Dashboard widget outputs only statistics and times, without keys, buyer details or trade numbers.
- The form for setting the issuing method of a client in the admin area is sent by POST and carries a verification token bound to the administrator session; the Activity Log does not record barcodes, donation codes or tax IDs.
- The daily digest e-mail contains only statistics, event names, trade numbers or invoice IDs, and times, without keys, buyer details or payment details.

### Other

- The HashKey and HashIV never appear on pages, in e-mails or in logs.
- The content of the payment details e-mail is composed by the module, and the payment details are fully escaped; the invoice link uses only the WHMCS System URL.
- Program files other than the notification endpoints cannot be executed directly by URL.

Each request that fails verification but resembles a notification leaves one entry in the Gateway Log, which helps in tracing problems such as incorrectly set keys. To guard against large numbers of requests, set a rate limit on the notification paths in the WAF or CDN.

## Limitations

- ECPay collects payments in New Taiwan dollars (TWD) only. Invoices in other currencies require the WHMCS "Convert To For Processing" setting; without it, no payment button is shown. See [Foreign-currency invoices](#foreign-currency-invoices).
- Refunds from the admin area support only credit card and credit card installment transactions, and transactions paid by card through ECPay PAY or All payment methods.
- When ATM, convenience store or cardless installments is chosen in ECPay PAY, the payment details and the application progress are shown only in the app and not on the WHMCS invoice page.
- WebATM requires a computer and a chip card reader and does not support phones.
- E-invoices support only general tax e-invoices of the B2C e-invoice API. Special tax, EasyCard and iPASS carriers, and the B2B e-invoice API (exchange and storage modes) are not supported. "Determined by WHMCS tax" applies only to invoices with a tax rate of 5%; second-level tax rates (Level 2) and compound tax are not supported. Delayed issuing is handled by the Queued records of the module; ECPay's delayed issuing API is not used.
- Automatic voiding or allowances after a refund must be enabled separately and apply only to invoices with refund transactions. Cancelled or deleted invoices, partial refunds of mixed tax e-invoices, and all cases in which automatic processing is not enabled are only listed as Needs attention.
- E-invoices with a tax ID cannot be stored in a mobile barcode carrier or a citizen digital certificate carrier; with an address they are marked for printing, and otherwise they are stored in the ECPay e-invoice carrier.
- ECPay in-page payment 2.0, recurring credit card payments and card binding are not supported. Recurring charges are handled by the billing cycles of WHMCS.
- The built-in browsers of apps such as LINE and Facebook may be unable to complete a payment. This is a limitation of the ECPay payment page; open the page in the browser of the phone instead.
- ECPay blocks parameters that contain system command keywords (see the [integration notes](https://developers.ecpay.com.tw/2858/)). The module removes symbols from the item name; when orders cannot be created in the production environment for this reason, adjust the "Item name" setting.
- Convenience store barcodes are drawn on the invoice page in Code 39 and should be printed and paid at the counter; a phone screen cannot always be read by the scanner. The same applies to barcodes converted from convenience store codes.
- All payment methods cannot set the payment deadline, installment periods or amount range individually, and convenience store codes issued through it cannot be converted to barcodes.

## Verification scope

Automated tests cover a range of cases for the CheckMacValue, notification handling, prevention of duplicate crediting, scheduled query, refunds, transaction information in the admin area, the payment details e-mail, convenience store barcodes, the payment deadline reminder, administrator alerts, transaction records on the admin invoice page, daily reconciliation, key verification, resending of payment details, transaction record retention and the text of each language. The order content of the twelve payment methods and of All payment methods, and options such as UnionPay, bonus point redemption, stored card, bank, convenience store and hidden payment methods, were sent to the ECPay test environment and confirmed to be accepted; order queries, credit card transaction detail queries, convenience store barcode queries and reconciliation file downloads were also verified against actual responses from the ECPay test environment.

The admin overview page, and e-invoice encryption, tax ID checks, buyer details, amounts and items, issuing and retries, voiding, allowances, synchronization, admin pages and hooks, are likewise covered by automated tests. E-invoice issuing (ECPay carrier, tax ID with printing, donation, mobile barcode, tax-exempt, conversion of tax-exclusive pricing, discount items), queries, paper allowances, allowance queries, voiding of allowances and voiding of e-invoices were run with the code of the module in the ECPay e-invoice test environment.

Printing, resending of notices, void and reissue, online allowances and consent notifications, number range stock, mobile barcode and donation code verification, delayed issuing, notices after refunds, CSV export and the client area pages are likewise covered by automated tests; the CheckMacValue of consent notifications was checked against the example in the ECPay documentation. Of these, number range queries, mobile barcode and donation code verification, e-invoice printing, sending of notices, online allowances, cancellation of online allowances and void and reissue were run in the ECPay e-invoice test environment.

Converted collection, crediting, scheduled query and refunds for foreign-currency invoices, and tax type determination, mixed tax allowances and e-invoices for foreign-currency invoices, are likewise covered by automated tests. Issuing of zero-rated, tax-exempt and mixed tax (taxable with zero-rated, taxable with tax-exempt) e-invoices, paper allowances by tax type, online allowances, voiding of allowances and voiding of e-invoices, and void and reissue of tax-exempt e-invoices, were run in the ECPay e-invoice test environment.

The citizen digital certificate carrier, the issuing method form in the client area, automatic voiding and allowances after refunds, batch actions on the e-invoice list and the Dashboard widget are likewise covered by automated tests. Of these, issuing and querying of e-invoices with a citizen digital certificate carrier, issuing with the tax ID and buyer name chosen by the client, automatic voiding after a full refund and automatic paper allowances after a partial refund were run in the ECPay e-invoice test environment.

Switching of the admin language, completeness of the English text map (every piece of admin text has an English counterpart with matching format parameters), the content of the English screens, the conversion of stored notes on English screens, and the fact that content written to tables, logs and alert e-mails is not affected by the admin language, are likewise covered by automated tests.

The automated tests run on SQLite and were run once each on PHP 8.1, 8.2, 8.3 and 8.4. The same test suite was also run on MariaDB 10.11.20, 11.4.14 and 11.8.9 (without emulated prepared statements; 11.4.14 and 11.8.9 with default, strict and empty `sql_mode`, and 11.8.9 also with the server default collation `utf8mb4_uca1400_ai_ci`); table creation, the addition of columns to tables of earlier versions, and all queries passed. Behavior on PHP versions below 8.1 was run on PHP 7.4: the settings page shows only the version requirement, the invoice page outputs no payment form, the notification endpoints reply `0|Unsupported PHP Version`, and the hooks and addon modules load no other code.

The following items are not yet fully verified in an actual environment; confirm them on a test site before production use:

- The actual display of the Dashboard widget in WHMCS: whether the `hooks.php` of the addon module can register `AdminHomeWidgets`, the name of the "View Income Totals" permission, data caching and refresh. The widget is written against the `AbstractWidget` interface in the WHMCS documentation and is verified only by automated tests with a stand-in class.
- The actual operation of the issuing method form in the client area in WHMCS: receipt of POST requests by the client area page of the addon module, retrieval of the session, the layout under each theme, and the permissions of the users (Users) of the client.
- The actual triggering of automatic processing after refunds in WHMCS: how each refund method (Refund in the admin area, manually added transactions, refund to Credit) is recorded in `tblaccounts`, and execution in the WHMCS cron.
- Whether the voiding period used for automatic voiding matches the period actually allowed by the Ministry of Finance. The module uses the 13th of the following period as the cutoff; when ECPay does not accept the void, an allowance is issued instead.
- Validation of citizen digital certificate barcodes in the ECPay production environment. The test environment accepts any barcode with a valid format.
- The results, in the production environment, of the mobile barcode and donation code queries sent before the form is saved. The test environment replies that any content exists; the not-found case is verified only by automated tests.

- The actual behavior of WHMCS "Convert To For Processing": the amount and currency passed to the gateway module, the currency of the credited amount, the amount and currency passed for refunds from the admin area, and how the rates under Currencies are expressed. The foreign-currency invoice flow of the module is verified only by automated tests.
- Zero-rated and mixed tax e-invoices in the ECPay production environment: the outcome of the mixed tax application, handling when the zero tax rate reason is not specified, and the result of the upload to the Ministry of Finance. The test environment still accepts issuing when no zero tax rate reason is specified.
- The results of "Determined by WHMCS tax" under the various tax settings of WHMCS (tax-inclusive pricing, Tax Exempt, Taxed set per product, Level 2 tax rates).
- An actual payment in the ECPay test environment, with receipt of the ECPay notification.
- The flow of a successful refund (requires a paid credit card test order).
- Actual payments and notification content of Apple Pay, TWQR, WeChat Pay, e-payment, ECPay PAY and cardless installments.
- Refunds of ECPay PAY transactions from the admin area.
- Notification content (amount, payment method) and refunds after flexible installments are selected on the ECPay payment page.
- Whether convenience store barcodes can be read by counter scanners.
- Actual payments, notification content and refunds of UnionPay, bonus point redemption and stored card. The payment page of the ECPay test environment no longer lists UnionPay when "Hide UnionPay" is selected; how stored cards are presented on the payment page is not yet confirmed.
- The issued payment details and the notification content after a bank or convenience store is specified. The ECPay test environment accepted the orders and skipped the payment method selection page.
- The actual content shown by the transaction information in the WHMCS admin area.
- The extra payment information fields in actual ECPay notifications. The module parses them according to the ECPay documentation; this is not yet confirmed with actual notifications.
- The flow that selects the refund action from the credit card transaction details, and the reconfirmation after an unknown result. In the ECPay test environment only the detail response of an "authorized" transaction was confirmed; the detail content after settlement and the representation of refund records are inferred from the documentation.
- The actual delivery result and layout of the payment details e-mail in WHMCS.
- Whether barcodes converted from convenience store codes can be read by counter scanners, and the barcode query in the production environment.
- Actual payments and notification content of All payment methods, including the notifications when payment details are issued or cardless installments are applied for through this module.
- The actual display of "Environment check" on the settings page in the WHMCS admin area.
- The actual execution of key verification on the WHMCS settings page, and the replies of the production environment to incorrect keys and an incorrect Merchant ID. The reply content was confirmed in the ECPay test environment.
- The Simplified Chinese and Japanese text has not been proofread by native speakers. Confirm on a test site whether the names of the built-in WHMCS language files match the table under Client-facing languages.
- The actual delivery result of "Resend payment details" in WHMCS.
- The actual position and layout of the transaction records on the admin invoice page in the WHMCS admin area, and the operation of the "Query ECPay" link on the invoice page. The link points to `invoices.php?action=edit&id=`, and the verification token uses the administrator session.
- The actual delivery result, recipients and layout of administrator alerts in WHMCS.
- The actual delivery result of the payment deadline reminder e-mail in WHMCS.
- The reconciliation file in the production environment: the download after the server IP is added, the file size and column content, and whether simulated payment transactions are listed in the file. Download and comparison were confirmed in the ECPay test environment.
- PHP versions below 8.1 other than 7.4, and versions 8.5 and later. Behavior below 8.1 was run only on PHP 7.4.
- Activation, saving of settings, "Access Control", display of the admin pages and form submission of both addon modules in WHMCS.
- Triggering of the e-invoice `InvoicePaid` hook under the various crediting methods (gateway notification, manual crediting, applied credit, combined payment), and loading of the `hooks.php` of the addon module in the WHMCS cron.
- How WHMCS stores the settings of addon modules. The WHMCS cron reads the e-invoice settings from `tbladdonmodules`; when the keys it reads differ from the settings page, the admin page shows "The settings read by the cron differ from this page".
- Recording of the e-invoice number in the invoice Notes, and the actual result of the issuing failure alert in WHMCS.
- E-invoices in the ECPay production environment: number ranges, the various error codes, checks of mobile barcodes and donation codes, negative items, e-invoices marked for printing, and the e-invoice and allowance notices sent by ECPay.
- Creation and querying of the tables on MySQL. The automated tests use SQLite and MariaDB (10.11.20, 11.4.14, 11.8.9).
- The buyer consent flow of online allowances and the consent notification actually sent by ECPay. The ECPay test environment sends no consent notices, and the handling of the notification is verified only by automated tests based on the documentation; how the allowance appears in the allowance query of ECPay after the buyer consents is also not confirmed.
- Mobile barcode and donation code verification results in the ECPay production environment. The test environment replies that any content exists.
- The URL of the ECPay print page in the production environment and the layout of each print format.
- The point in time at which voiding or an online allowance becomes possible after void and reissue. The test environment replies after void and reissue that the upload status must be updated first.
- The various reply codes when the cancellation of an online allowance is rejected. The test environment replies `5070250` when a cancelled allowance is cancelled again; the module does not decide by code and confirms through the allowance query and the allowance balance instead.
- For client accounts with several users (Users), the range of e-invoices each user can see in the client area.
- The actual download result of CSV export in the WHMCS admin area. The module clears the output buffer and sends the file before the addon module outputs the page; when page output has already started, a notice is shown instead.
- The actual display of the e-invoice list page in the client area, the Billing menu item and the `{$ecpayInvoice}` template variable in WHMCS, and the layout under each theme.
- The update of "Last notification received" after an actual notification.
- The actual delivery result, recipients and layout of the daily digest e-mail in WHMCS, and loading of the `hooks.php` of the overview addon module in the WHMCS cron.
- The actual triggering of the `PreDeleteClient` hook when a client is deleted in WHMCS.
- The actual display and form submission of the page for setting the issuing method of a client in the WHMCS admin area.
- The syntax check and release workflows of GitHub Actions (`.github/workflows/`) have not been run on GitHub.
- The actual display and layout of the English admin screens in WHMCS.
- Reading of the "Admin language" setting of the payment methods in WHMCS. The module queries `tblpaymentgateways` directly and shows Traditional Chinese when the value cannot be read or is not recognized.
- The selected state of each dropdown on the Addon Modules settings page after the language of an addon module is switched. The module rewrites the saved option text when `hooks.php` is loaded; whether WHMCS reloads the page after the settings are saved is not verified.
- The result of converting actual stored notes on English screens. The conversion matches the fixed text of the module and is verified by automated tests only.
- Reading of the language setting when the overview addon module is deactivated. When it cannot be read, the deactivation message is in Traditional Chinese.

## Database tables

`mod_ecpay_trades` records the orders, issued payment details and payments created by the module. Its columns include the trade number, invoice ID, payment method, amount, payment details and deadline, status, next query time, extra payment information, sending times of the payment details e-mail and the reminder e-mail, payment time, simulated payment flag, invoice-currency amount of foreign-currency invoices, cached convenience store barcode, and refund requests with an unknown result.

`mod_ecpay_state` records events and whether their alert e-mails were sent, reported discrepancies, the sending date of the daily digest e-mail, the progress of daily reconciliation and cleanup, key verification results, the time payment details were resent, the time of the last notification received for each payment method, and the most recently queried number range stock. The content consists only of event names, trade numbers, statuses and times and is kept for 60 days.

E-invoices use two more tables, which are created when the addon module is activated and kept when it is deactivated:

- `mod_ecpay_invoices`: for each e-invoice, the invoice ID, RelateNumber, Merchant ID, status, amount, tax type, taxable amount of mixed tax e-invoices, invoice-currency amount of foreign-currency invoices, buyer type, e-invoice number, issue time, random code, note, retry time, and the time of automatic processing after a refund together with the refunded amount at that time.
- `mod_ecpay_invoice_allowances`: for each allowance, the allowance number, amount, tax type, reason and status (Issued, Voided, Awaiting buyer consent, Cancelled, Expired without consent).

After "Allow clients to choose the issuing method in the client area" is enabled and a client saves a choice or an administrator sets one in the admin area, `mod_ecpay_invoice_choices` is created as well: one row per client, recording the issuing method, the corresponding mobile barcode, citizen digital certificate barcode, donation code or tax ID, the buyer name, the update time, and the number of queries sent to ECPay. Mobile barcodes and citizen digital certificate barcodes are personal data; manage database backups and access permissions in the same way as for client data. When a client is deleted in WHMCS, the record of that client is deleted as well.

When upgrading from an earlier version, the module adds new columns automatically when the admin page is opened or the WHMCS cron runs.

E-invoice records are not affected by "Transaction record retention (months)" and are never deleted automatically by the module.

### Transaction record retention

The settings of the payment method provide "Transaction record retention (months)". When set, the WHMCS cron deletes each day the records in `mod_ecpay_trades` whose creation time and last update time are both older than this number of months: credited transactions, and uncredited transactions past their payment deadline. Leave blank to keep records indefinitely.

- Accepted values are 6 to 120. Values below 6 are treated as 6, and values above 120 as 120.
- The setting is per payment method and deletes only the records of that payment method. At most 500 records are deleted per payment method per day, and the number deleted is recorded in the Gateway Log.
- Transactions that are being credited, and transactions with a refund in progress or a refund with an unknown result, are not deleted.
- A deleted transaction can no longer be refunded from the WHMCS admin area, and it no longer appears in the transaction information in the admin area or in the transaction records on the admin invoice page. The retention period should be longer than the period in which refunds may be made.
- WHMCS invoices, payment records and the Gateway Log are not affected.
- Requires `includes/hooks/ecpay.php` to be uploaded and the WHMCS system cron to run normally.

After the module is removed, the two tables of the gateway modules can be deleted manually. After `mod_ecpay_trades` is deleted, clients who have not yet paid can no longer view the account or code they obtained earlier, and payments credited earlier can no longer be refunded from the WHMCS admin area.

## License

[MIT](LICENSE)

"綠界科技" and "ECPay" are trademarks of Green World FinTech Service Co., Ltd.; "WHMCS" is a trademark of WHMCS Limited.
