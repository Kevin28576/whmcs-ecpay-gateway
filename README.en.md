# ECPay Payment Gateway for WHMCS

**Unofficial, community-maintained module.** It is developed and maintained by the community and is not an official ECPay product.

A payment gateway module for ECPay All-In-One (AIO) payments in WHMCS, for WHMCS 8.x and 9.x running on PHP 8.1 or later.

Two addon modules are also included, the [admin overview page](#admin-overview-page) and [B2C e-invoices](#e-invoices); each can be activated separately.

This document is the English translation of [README.md](README.md) (Traditional Chinese). Changes in each version are listed in [CHANGELOG.md](CHANGELOG.md). To report a vulnerability, see [SECURITY.md](SECURITY.md).

The module is written against ECPay's public [AIO payment API documentation](https://developers.ecpay.com.tw/2509/) and [B2C e-invoice API documentation](https://developers.ecpay.com.tw/7854/); the specifications follow the documentation as of December 2026.

## Payment methods

Each payment method is a separate WHMCS gateway module and can be activated independently. In this document, "crediting" an invoice means recording the payment on the WHMCS invoice; it is unrelated to the WHMCS Credit balance.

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
- [Expiry notice](#expiry-notice): when issued payment details remain unpaid after the payment deadline, one e-mail is sent asking the client to obtain new payment details.
- [Convenience store code to barcode](#convenience-store-code-to-barcode): the invoice page can convert a convenience store code into a three-segment barcode that can be scanned at the counter.
- [Transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page): the invoice page of the WHMCS admin area shows the ECPay transactions, payment details and status of the invoice; a single order can be queried at ECPay on demand and the payment details can be resent.
- [Administrator alerts](#administrator-alerts): when ECPay has received a payment that is not credited, crediting fails, a refund result is unknown or an e-mail is not sent, an e-mail is sent to administrators. Each type of alert e-mail has its own setting; see [List of e-mails](#list-of-e-mails).
- [Payment notification](#payment-notification): after a payment is credited, the invoice ID, payment method and amount are posted to the configured webhook targets.
- [Webhook notifications](#webhook-notifications): administrator alerts and the daily digest can also be sent to Discord, Slack, Telegram or a [custom webhook URL](#custom-webhook) without using e-mail.
- [Cron stall detection](#cron-stall-detection): the overview page and the Dashboard show when the WHMCS cron last ran and display a notice when it has not run for some time; a heartbeat URL can be set so that an external monitoring service raises the alert.
- [Diagnostic report](#diagnostic-report): generates a text report without keys, URLs or client data, to be attached when reporting a problem.
- [Settings list](#settings-list): lists the settings of each module for comparison between two sites, such as a test site and a production site, without Merchant IDs or keys.
- [Outbound connection check](#outbound-connection-check): sends one request from the server to each ECPay host the module connects to, confirming that DNS, the firewall and TLS certificate verification all pass.
- [Setup wizard](#setup-wizard): checks each step from installation to go-live in order and lists the items that remain, with the action to take.
- [Notification URL test](#notification-url-test): sends a test request from the server to the notification endpoint of each payment method, to confirm that the endpoints respond before any real transaction exists.
- [Transaction search](#transaction-search): looks up transactions on the overview page by MerchantTradeNo, TradeNo or invoice ID.
- [Daily reconciliation](#daily-reconciliation): the ECPay reconciliation file is downloaded each day and compared with the payments recorded in WHMCS, and the discrepancies are listed.
- [Credit card funding reconciliation](#credit-card-funding-reconciliation): the ECPay credit card funding reconciliation file is downloaded each day, the funded amounts and fees are totalled, and the rows are compared with the transaction records.
- [Transaction record retention](#transaction-record-retention): transaction records older than the specified number of months are deleted automatically by the WHMCS cron.
- Environment check and [key verification](#key-verification): the settings page lists the status of the PHP version, required extensions, notification endpoint files, hook file and database tables, and confirms the entered Merchant ID and keys with ECPay.
- [Client-facing languages](#client-facing-languages): the invoice page and e-mails are available in Traditional Chinese, Simplified Chinese, Japanese and English.
- [Admin overview page](#admin-overview-page) (addon module): consolidates the transaction statistics, configuration status, daily reconciliation progress and recent issues of each payment method in the admin area.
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
- Credit card funding reconciliation also requires the public IP of the server to be added under "系統介接設定". Webhook notifications, Telegram notifications, the custom webhook, the cron heartbeat URL and the new version notice require HTTPS access from the server to `discord.com`, `hooks.slack.com`, `api.telegram.org`, the host of the custom webhook URL, the host of the heartbeat URL or `api.github.com`.
- Transaction information in the admin area requires WHMCS 8.2 or later
- E-invoices additionally require the `curl` and `openssl` extensions, HTTPS access from the server to `einvoice.ecpay.com.tw`, an application to ECPay for the e-invoice service, and a completed number range setup

When the PHP version is below 8.1, the module does not load the rest of its code: the Payment Gateways settings page shows only the version requirement, the invoice page shows no payment button, the notification endpoints respond with `0|Unsupported PHP Version`, cron tasks do not run, and the admin invoice page shows no transaction records.

## Installation

1. Upload the `modules` directory to the WHMCS root directory and merge it with the existing `modules`. `modules/gateways` contains the gateway modules, and `modules/addons` contains the admin overview page and e-invoices; both addon modules use the code in `modules/gateways/ecpay/` and cannot be uploaded on their own.
2. When scheduled query, payment deadline reminders, expiry notices, daily reconciliation, credit card funding reconciliation, transaction record retention, cron stall detection or the transaction records on the admin invoice page are used, or the payment details in the transaction records are to be cleared when a client is deleted, upload the `includes` directory as well and merge it with the existing `includes`. It contains a single file, `includes/hooks/ecpay.php`.
3. In the WHMCS admin area, activate the required "綠界 ECPay - …" gateways (the default display names of the modules; 綠界 is the Chinese name of ECPay) under "System Settings → Payment Gateways".
4. Enter the Merchant ID, HashKey and HashIV for each payment method.
5. Check "Environment check" at the bottom of the settings page. When "Items need attention" is shown, the description lists the missing extensions or files.
6. Enable "Test mode" on a test site and complete the flow tests before using the module on a production site.
7. To use the admin overview page or e-invoices, activate the corresponding module under "System Settings → Addon Modules" and select the administrator roles allowed to use it under "Access Control" in "Configure". For the e-invoice settings, see [E-invoices](#e-invoices).
8. Once the admin overview page is active, the [setup wizard](#setup-wizard) can be used to confirm the result of each step above in order.

To upgrade, overwrite the files (including `includes/hooks/ecpay.php`). The tables `mod_ecpay_trades` and `mod_ecpay_state` are created automatically on first use, and new columns are added automatically when upgrading from an earlier version.

### Verifying the download

The archive of each version is published under [Releases](https://github.com/Kevin28576/whmcs-ecpay-gateway/releases). It is packaged by GitHub Actions from the tag of that version and comes with the following files:

| File | Content |
|---|---|
| `whmcs-ecpay-gateway-<version>.zip` | The module files, laid out to match the WHMCS root directory. |
| `whmcs-ecpay-gateway-<version>.zip.sha256` | The SHA-256 of the archive, also listed in the notes of that version. |
| `whmcs-ecpay-gateway-<version>.zip.sig` | The signature of the archive made with the release key (ECDSA P-256, SHA-256). |

The public key is [`.github/release-signing-key.pem`](.github/release-signing-key.pem) in the repository. Place the archive, `.sha256`, `.sig` and the public key in the same directory and run:

```
sha256sum --check whmcs-ecpay-gateway-1.0.0.zip.sha256
openssl dgst -sha256 -verify release-signing-key.pem -signature whmcs-ecpay-gateway-1.0.0.zip.sig whmcs-ecpay-gateway-1.0.0.zip
```

- When the first line reports `OK` and the second reports `Verified OK`, the file is identical to the published one and was signed by the holder of the release key.
- On Windows, `Get-FileHash -Algorithm SHA256` returns the hash to compare with the content of `.sha256`; the `openssl` bundled with Git for Windows can be used.
- Obtain the public key from the repository, not from another source that came with the archive.
- The GitHub CLI can additionally confirm that the archive was produced by GitHub Actions of this repository: `gh attestation verify whmcs-ecpay-gateway-1.0.0.zip -R Kevin28576/whmcs-ecpay-gateway`.

### Upgrading from the legacy ECPay module

The file names and module names are the same as those of the WHMCS module ECPay released in 2021. After the files are overwritten, the existing Merchant ID, HashKey and HashIV are kept; the other settings must be checked again (the payment deadline of convenience store codes is in minutes). The legacy `modules/gateways/ecpay/ecpay.php` is no longer used and should be deleted.

ATM and convenience store orders that were created with the legacy version and are not yet paid are not credited automatically when they are paid after the upgrade, because these orders lack the fields this module uses for verification. Upgrading after all legacy orders have expired is recommended; alternatively, credit them manually after the upgrade by checking against the ECPay merchant portal.

## Checks before activation

The following payment methods require a separate application to ECPay. When a method is not enabled, the client sees an error message on the ECPay payment page.

| Payment method | Description | ECPay documentation |
|---|---|---|
| Credit card installments | Available periods depend on the contract; when a period is not enabled, ECPay charges the order as a one-time payment. UnionPay does not support installments. | [2870](https://developers.ecpay.com.tw/2870/) |
| UnionPay | Requires an application to ECPay. Installments, bonus point redemption and stored cards are not supported. | [2866](https://developers.ecpay.com.tw/2866/) |
| Credit card bonus point redemption | Confirm the applicable scope with ECPay. Transactions that use redemption can only be refunded in full. | [2866](https://developers.ecpay.com.tw/2866/), [2885](https://developers.ecpay.com.tw/2885/) |
| Stored card | ECPay identifies the cardholder by the Merchant ID and the member ID. Visa, Mastercard and JCB only. Confirm the applicable scope with ECPay. | [2866](https://developers.ecpay.com.tw/2866/) |
| Apple Pay | The client must use Safari, or an iPhone or iPad running iOS 16 or later. | [7328](https://developers.ecpay.com.tw/7328/) |
| TWQR mobile payment | Requires an application to ECPay and O'Pay. NT$ 6 to NT$ 49,999 per transaction. | [36991](https://developers.ecpay.com.tw/36991/) |
| WeChat Pay | Requires an application to ECPay. NT$ 6 to NT$ 500,000 per transaction. | [56448](https://developers.ecpay.com.tw/56448/) |
| BNPL cardless installments | The client applies on the ECPay page, and ECPay sends the payment result only after approval; the documented approval time is 1 to 3 business days. NT$ 50 to NT$ 500,000 per transaction; the minimum for URICH (裕富) cardless installments is NT$ 1,000. | [36659](https://developers.ecpay.com.tw/36659/) |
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
- Flexible installments cannot be used on their own, and no parameter specifies or disables them when an order is created. They therefore appear on the ECPay payment page for credit card payments (`ecpay_credit`) and are not a separate payment method.
- Contracted members that need the service disabled should contact their ECPay sales representative; general members cannot apply to disable it.
- Debit cards are not supported.

The credit card settings provide the "Flexible installment note on the invoice page" option. When enabled, invoices of NT$ 1,000 or more show a note beside the payment button. The option affects only the text on the invoice page and does not change what is sent to ECPay; confirm that the ECPay account provides the service before enabling it.

The behavior in the ECPay test environment is as follows; the applicable banks, periods and rates in the production environment depend on the ECPay account:

- An order of NT$ 999 is not offered flexible installments; orders of NT$ 1,000 and NT$ 1,500 can be split into 6 or 12 installments; an order of NT$ 30,000 can be split into 6, 12, 24 or 30 installments.
- The payment page shows the handling fee amount and states that the fee is not split into installments and that the cardholder will see two credit card transactions.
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
| E-mail payment details after they are issued (取號後寄送繳費資訊) | ATM, convenience store code, convenience store barcode and All payment methods only; off by default. See [Payment details e-mail](#payment-details-e-mail). |
| Reminder before the payment deadline (hours) (繳費期限前提醒（小時）) | ATM, convenience store code, convenience store barcode and All payment methods only; optional; the maximum is 720. See [Payment deadline reminder](#payment-deadline-reminder). |
| Notify the client after the payment deadline passes (繳費期限屆滿後通知客戶) | ATM, convenience store code, convenience store barcode and All payment methods only; off by default. See [Expiry notice](#expiry-notice). |
| Notify administrators of undelivered e-mails (信件未寄出時通知管理員) | ATM, convenience store code, convenience store barcode and All payment methods only; off by default. An e-mail is sent when a payment details e-mail, a payment deadline reminder or an expiry notice cannot be sent. |
| Convenience store barcode on the invoice page (帳單頁提供超商條碼) | Convenience store code only; off by default. See [Convenience store code to barcode](#convenience-store-code-to-barcode). |
| Payment deadline (繳費期限) | 1 to 60 days for ATM; in minutes for convenience store code, with a maximum of 43200; 1 to 30 days for convenience store barcode. |
| Minimum amount (最低金額), Maximum amount (最高金額) | Optional. The payment button is not shown when the invoice amount is outside the range. The actual limits of each payment method are set by the ECPay contract. |
| Amounts with decimals (金額含小數時) | ECPay accepts integer amounts only. Either "Round up and charge" (the default; the invoice page shows the amount actually charged) or "Do not offer this payment method". |
| Notification URL (通知網址) | Optional. See [Notification URL and firewall](#notification-url-and-firewall). The field description lists the notification endpoint paths of the payment method. |
| Notification source IPs (通知來源 IP) | Optional. Only notifications from these IPs are accepted; multiple IPs or CIDR ranges may be entered. Contact ECPay support for the source IPs of its notifications. This is an additional restriction; notifications must still pass CheckMacValue verification. The address compared is the connection source seen by the server; leave blank when notifications pass through a CDN or a reverse proxy. Not applied in test mode. |
| Query ECPay for missed notifications (漏接通知時向綠界查詢) | Off by default. See [Scheduled query](#scheduled-query). |
| Notify administrators of payment issues (異常時通知管理員) | Off by default. An e-mail is sent when a payment is not credited, crediting fails or a refund result is unknown. When unchecked, events are still recorded on the overview page. See [Administrator alerts](#administrator-alerts). |
| Daily reconciliation (每日對帳) | Off by default. Enable this on one payment method per Merchant ID. See [Daily reconciliation](#daily-reconciliation). |
| Credit card funding reconciliation (信用卡撥款對帳) | Off by default. Enable this on one payment method per Merchant ID; it does not run in test mode. See [Credit card funding reconciliation](#credit-card-funding-reconciliation). |
| Notify administrators of reconciliation results (對帳結果通知管理員) | Off by default. An e-mail is sent when the daily reconciliation or the credit card funding reconciliation finds discrepancies or cannot be completed. When unchecked, results are still recorded in the Gateway Log and on the overview page. |
| Transaction record retention (months) (交易紀錄保留月數) | Optional; 6 to 120; leave blank to keep records indefinitely. See [Transaction record retention](#transaction-record-retention). |
| Test mode (測試模式) | Uses the ECPay test environment and the public test merchant instead of the entered Merchant ID and keys. Notifications received are logged only and do not credit invoices. |
| Allow crediting in test mode (測試模式允許入帳) | Lets test-mode notifications credit invoices as well, for verifying the complete flow; intended for standalone test sites. The test keys are public, so a notification is processed only when the payment form was recorded by the module, the amount matches and the invoice is assigned to this payment method; see [Security](#security). When testing on a production site, leave Show on Order Form unticked and clear this setting when testing is complete. |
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
- Payment methods that have not been activated in Payment Gateways are not verified, and their settings are not read.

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

- The following content is not affected by this setting and is always in Traditional Chinese: alert e-mails, daily digest e-mails and monthly report e-mails sent to administrators, the Gateway Log, the Activity Log, the activation messages of the addon modules, and the title of the Dashboard widget, "綠界 ECPay".
- Notes stored in database tables (for example, in e-invoice records, the reason issuing failed or the reason a refund could not be processed automatically) are stored in Traditional Chinese and converted to English when shown on English screens. Messages returned by ECPay and content entered by administrators (for example, a void reason or an allowance reason) are kept in the original text; a note that cannot be matched is shown as stored.
- E-mails sent to clients, the invoice page and the client area follow [Client-facing languages](#client-facing-languages) and are unrelated to this setting.
- The default display names of the payment methods (for example "綠界 ECPay - 信用卡", the credit card gateway) do not change with this setting and can be changed in Display Name under Payment Gateways.
- On English screens, menu names of the ECPay merchant portal are kept in the original text for cross-reference.
- When WHMCS stores the settings of a payment method in encrypted form, the module reads this setting through the WHMCS `getGatewayVariables()` function instead. A payment method for which this setting has not been saved is shown in Traditional Chinese.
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

The convenience store barcode images in the [payment details e-mail](#payment-details-e-mail) and the [payment deadline reminder](#payment-deadline-reminder) are served by `/modules/gateways/callback/ecpay_code39.php`. Requests to this endpoint come from the mail client of the recipient or the image proxy of the mail service, not from ECPay; the URL uses the WHMCS System URL, not the "Notification URL" setting. When a WAF or CDN blocks this path, the barcode images in the e-mail are not displayed, and the client can still pay with the numbers in the e-mail or print the barcodes from the invoice page through the link.

When no notification is received, check "Billing → Gateway Log" in the WHMCS admin area first. An entry means that ECPay can connect, and the result column states the reason for the rejection; when there is no entry at all, the notification is usually blocked by a firewall, CDN or WAF.

## Payment flow

1. The client opens the invoice and clicks the payment button to go to the ECPay payment page.
2. For ATM, convenience store code and convenience store barcode, payment details are issued first. After ECPay sends the result, the invoice page shows the transfer account, payment code or barcode until it expires, the payment is completed or the invoice amount changes.
3. For cardless installments, an application is submitted first. After ECPay sends notice that the application was received, the invoice page shows a pending-approval notice for 7 days.
4. ECPay PAY shows a QR code to be scanned with the app (on a phone, a button that opens the app); the payment method is chosen in the app.
5. With All payment methods, the client chooses on the ECPay payment page, and the rest of the flow depends on the chosen payment method.
6. After the client pays (for cardless installments, after approval), ECPay sends the payment result, and the module credits the invoice in WHMCS once verification passes.

### Payment details e-mail

The settings of ATM, convenience store code, convenience store barcode and All payment methods provide "E-mail payment details after they are issued". When enabled, the module sends one e-mail when it receives the payment details notification. The e-mail contains the payment details, the amount due, the payment deadline and a link to the invoice.

- The e-mail is sent through the WHMCS `SendEmail` API with the invoice as the related item; the recipient, sender and e-mail wrapper follow the WHMCS mail settings.
- Sent once per transaction; when ECPay resends the payment details notification, the e-mail is not sent again. When the client obtains new payment details (which creates a new transaction), another e-mail is sent.
- The e-mail language follows the language the client has set in WHMCS, or the system default language when none is set. See [Client-facing languages](#client-facing-languages).
- The numbers, amount and payment deadline on the invoice page carry the `ecpay-value` class; their colour follows the surrounding text, and a theme can style them through this class.
- The ATM payment bank is shown as the code followed by the name, for example "004 Bank of Taiwan". The invoice page and the e-mail use the language of the client, and the transaction records on the admin invoice page follow the [admin language](#admin-language); a code that the module does not list is shown without a name.
- The e-mail for convenience store barcode contains the images of the three barcodes, with the number below each image, and a link labelled "Open invoice to print barcodes". The images are Code 39 PNG files generated by the image endpoint of the module, `/modules/gateways/callback/ecpay_code39.php`, from the barcode content in the URL; the GD extension is not required.
- Each image URL carries the payment deadline and a signature and stops working after the payment deadline; no image is output when the content has been altered. The signing key is generated randomly by the module and stored in `mod_ecpay_state`; it is unrelated to the ECPay keys.
- When the mail client does not load external images, the barcode images are not displayed, and the client can open the invoice page through the link in the e-mail to print them. When the image endpoint file has not been uploaded, the System URL is not a valid HTTPS or HTTP URL, or the signing key cannot be stored, the e-mail lists only the three numbers and refers to the invoice page for printing.
- No e-mail is sent for the application notification of cardless installments.
- A delivery failure does not affect the issuing of payment details; the result is recorded in the Gateway Log.

### Payment deadline reminder

The settings of ATM, convenience store code, convenience store barcode and All payment methods provide "Reminder before the payment deadline (hours)". When set, the WHMCS cron sends one reminder e-mail when a transaction with issued payment details that remains unpaid enters this period before the payment deadline. The e-mail contains the payment details, the amount due, the payment deadline and a link to the invoice.

- Requires `includes/hooks/ecpay.php` to be uploaded and the WHMCS system cron to run normally. Reminders are sent when the cron runs, so the actual sending time depends on the cron interval.
- One reminder is sent per transaction. A failed delivery is not retried; the result is recorded in the Gateway Log.
- No reminder is sent in the following cases: the invoice is no longer Unpaid; the unpaid amount of the invoice differs from the amount when the payment details were issued; the client has obtained new payment details (a reminder is sent only for the payment details currently shown on the invoice page); the payment period is shorter than twice the reminder hours, for example a payment deadline of 1 day with a reminder of 24 hours.
- No reminder is sent for cardless installment applications.
- At most 20 transactions are processed per cron run.
- No reminder is sent in test mode unless "Allow crediting in test mode" is checked.
- This setting is independent of "E-mail payment details after they are issued". The delivery method and language of the e-mail are the same as for the [payment details e-mail](#payment-details-e-mail).

### Expiry notice

The settings of ATM, convenience store code, convenience store barcode and All payment methods provide "Notify the client after the payment deadline passes" (繳費期限屆滿後通知客戶), off by default. When checked, the WHMCS cron sends one e-mail when a transaction with issued payment details remains unpaid 60 minutes after its payment deadline (3 days for convenience store barcodes). The e-mail states that the earlier payment details are no longer valid and contains the original payment deadline and a link to the invoice, where the client can obtain new payment details; the amount due is included when the unpaid amount of the invoice is the same as when the payment details were issued.

- Requires `includes/hooks/ecpay.php` to be uploaded and the WHMCS system cron to run normally. Notices are sent when the cron runs, so the actual sending time depends on the cron interval.
- The wait leaves time for the payment notification from ECPay to arrive. ECPay reports the result of a convenience store barcode payment two days after payment, so the wait for barcodes is 3 days. The e-mail does not contain the expired account number, payment code or barcode.
- One notice is sent per transaction. A failed delivery is not retried; the result is recorded in the Gateway Log, and administrators are also notified when "Notify administrators of undelivered e-mails" is checked.
- No notice is sent in the following cases: the invoice is no longer Unpaid; the same invoice has another set of issued payment details whose notice is due later (only the last one is notified; when the payment method of that set does not have this setting enabled, no notice is sent for the invoice); the payment deadline passed before the first cron run after this setting was checked.
- After a cron outage, only transactions whose notice became due within the last 24 hours are notified. After the setting is unchecked, the progress is cleared at the next cron run; checking it again starts from that time.
- No notice is sent for cardless installment applications.
- At most 20 transactions are processed per cron run; the rest are processed in the next run.
- No notice is sent in test mode unless "Allow crediting in test mode" is checked.
- The module does not change the status of the invoice or the transaction; expired payment details are no longer shown on the invoice page, and the client can obtain new ones.
- This setting is independent of "E-mail payment details after they are issued" and "Reminder before the payment deadline (hours)". The delivery method and language of the e-mail are the same as for the [payment details e-mail](#payment-details-e-mail).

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

The WHMCS developer documentation does not state how "Convert To For Processing" passes the amount and currency to the gateway module, which currency is passed for refunds, or the currency of the credited amount. The flow above has not been verified on an actual WHMCS installation; before activation, complete a payment, crediting and a refund with a foreign-currency invoice on a test site.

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

- At most 10 transactions are queried per cron run, with priority rotating among the payment methods.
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
- In test mode without "Allow crediting in test mode" checked, transactions are not recorded and not queried. With it checked, the trade number is recorded whenever a payment form is generated, whether or not scheduled query is enabled, so that notifications can be matched against it.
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
| Success | ECPay accepted the refund, and WHMCS records a refund transaction. For the fee reversed, see [Reversal of the transaction fee](#reversal-of-the-transaction-fee). |
| Declined | No money moved. The reason, the invoice ID, the transaction ID and the reply from ECPay are recorded in the Gateway Log. |
| Error: no definite reply from ECPay | The request was sent, but the connection was interrupted or timed out; the refund may have succeeded. See the description below. |
| Error: the refund request was not sent | The server could not connect to ECPay (the host could not be resolved, the connection was refused, certificate verification failed, or cURL is not installed). No money moved; retry directly after the problem is resolved. |

When the result is unknown, handling depends on whether the previous request can be confirmed with ECPay:

- Without a Merchant check code, or when the credit card transaction details could not be obtained before sending: the same transaction cannot be refunded from WHMCS again for one hour. After the lock is released, confirm in the ECPay merchant portal whether the previous refund succeeded before deciding whether to retry; when a partial refund is sent twice, ECPay treats it as another partial refund.
- With a Merchant check code, and when the credit card transaction details were obtained before sending: after two minutes the refund can be run again with the same amount. The module first queries the credit card transaction details. When the previous request took effect at ECPay, the module reports success and records the refund transaction without sending another request; when it did not, the request is sent again. When the details cannot be queried on the second attempt, no request is sent.
- When the previous request took effect but the amount of the second refund is different, the module rejects it; run the refund once with the same amount first so that WHMCS records the previous refund.

Responses from the ECPay capture and refund API and from the credit card transaction detail query carry no CheckMacValue. The module connects only to the ECPay hosts fixed in code, verifies the HTTPS certificate and does not follow redirects; details whose authorization number or amount does not match the transaction are not used.

### Reversal of the transaction fee

When a refund succeeds, the module returns the fee reversed by this refund in `fees`, and WHMCS records it in the Fees of the refund transaction:

- The amount is the original fee multiplied by the refund amount divided by the original transaction amount, rounded to two decimal places, in the currency of the invoice. For example, for a transaction of NT$ 200 with a fee of NT$ 6, a refund of NT$ 50 reverses NT$ 1.50.
- When no balance remains on the original transaction after the refund, all of the fee not yet reversed is reversed, so that the refunds add up to the original fee. A full refund reverses the whole fee.
- The amount never exceeds the fee not yet reversed. It is 0 when earlier refunds have already reversed the whole fee.
- When WHMCS has no payment record for the transaction, or `tblaccounts` cannot be read, `fees` is not returned, and WHMCS records all of the fee not yet reversed on that refund.
- The amount reversed is also recorded in `Fees` in the Gateway Log.

This value is used only for the transaction records and reports in WHMCS and does not affect the amount returned to the cardholder. The fee actually returned by ECPay on a refund is shown in the ECPay payout details; when it differs, edit the Fees of the refund transaction in WHMCS.

### Other payment methods

| Payment method | Refund method |
|---|---|
| ATM, convenience store code, convenience store barcode, WebATM | Not credit card transactions; the capture and refund API does not apply. Handle the refund in the ECPay merchant portal, or contact ECPay |
| TWQR | According to the ECPay documentation, handled in the O'Pay portal |
| Apple Pay, WeChat Pay, e-payment, cardless installments | The ECPay documentation does not state whether the capture and refund API applies, so the module does not offer refunds. Confirm the refund method with ECPay |

When "Refund through Gateway" is selected on the Refund tab for the payment methods above, the module always declines: no request is sent to ECPay, the invoice and the funds are unchanged, and WHMCS reports that the refund failed. When a gateway module does not define a refund function, WHMCS records "Refund through Gateway" as a successful refund; for this reason every payment method defines a refund function.

After a refund is completed at ECPay or O'Pay, record it on the Refund tab by selecting "Manual Refund Processed Externally" as the Refund Type.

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

- Items shown: MerchantTradeNo, ECPay trade number, payment method, amount, status, payment details (bank code, name and account; payment code or barcode numbers; payment deadline), extra payment information, and the times of creation, payment and the next scheduled query.
- Transaction records come from `mod_ecpay_trades`. For payment methods without "Query ECPay for missed notifications" enabled, a record exists only after a payment details notification or a payment notification is received.
- Transactions that are not yet credited offer "Query ECPay". The module [queries ECPay for the order](https://developers.ecpay.com.tw/2890/) immediately and credits the invoice when the order is paid, the invoice is Unpaid, and the invoice ID, payment method and amount all match the record; the result is shown above the transaction records. The crediting process is the same as for payment notifications and does not credit the invoice twice.
- "Query ECPay" does not require "Query ECPay for missed notifications" to be enabled and does not change the scheduled query timetable. It requires the `curl` extension and a connection from the server to ECPay.
- No query is offered in the following cases: the transaction is credited or is being credited; the transaction has received a simulated payment notification; the payment method is not active or has no keys configured; test mode is on without "Allow crediting in test mode" checked.
- ATM, convenience store code and convenience store barcode transactions with issued payment details that have not expired offer "Resend payment details", which e-mails the payment details of the transaction to the client once more. The content is the same as the [payment details e-mail](#payment-details-e-mail), and "E-mail payment details after they are issued" does not need to be enabled. Nothing is sent when the invoice is no longer Unpaid, the unpaid amount differs from the amount when the payment details were issued, or the client has obtained new payment details. The payment details of a transaction are not sent again within 5 minutes; the result is recorded in the Gateway Log. The [transactions](#transactions) tab of the overview page offers the same resend, and both share this interval.
- The query and resend links carry a verification token that is bound to the action, invoice, transaction and administrator session and is invalid in other sessions.
- ECPay limits the query frequency, so many queries within a short time may make the function temporarily unavailable.

## Administrator alerts

When any of the following occurs, the module records an event and, depending on the settings of the payment method, sends an e-mail through the WHMCS `SendAdminEmail` API to the administrators who receive system notifications. The three settings are independent of each other and all off by default.

| Event | When it occurs | Setting that sends the e-mail |
|---|---|---|
| Payment not credited; manual confirmation required | A payment notification is received, but the invoice is not found or the currency of the invoice does not match the order; or the scheduled query result is paid, but the invoice is no longer Unpaid, the invoice does not exist, or the invoice ID, payment method or amount does not match the record. | Notify administrators of payment issues |
| Crediting failed | An error occurred while crediting, or WHMCS did not write the payment record. | Notify administrators of payment issues |
| Refund result unknown | The refund request was sent, but no definite reply was obtained from ECPay. | Notify administrators of payment issues |
| E-mail not sent | A payment details e-mail, a payment deadline reminder e-mail or an expiry notice e-mail could not be sent. | Notify administrators of undelivered e-mails |
| Daily reconciliation found discrepancies, Daily reconciliation not completed | See [Daily reconciliation](#daily-reconciliation). | Notify administrators of reconciliation results |
| Funding reconciliation found discrepancies, Funding reconciliation not completed | See [Credit card funding reconciliation](#credit-card-funding-reconciliation). | Notify administrators of reconciliation results |

- The e-mail contains the invoice ID, trade number, ECPay trade number, amount, payment method, environment and suggested handling, and does not contain the keys.
- The same event of the same transaction is recorded once and triggers one notification. The alert e-mails of the three settings are limited to a combined 20 per hour, and e-mails over the limit are not sent later; each event is still recorded in the Gateway Log.
- Alerts are triggered only by notifications that pass CheckMacValue verification, responses from ECPay APIs and the processes of the module itself. Requests that fail verification do not trigger alerts.
- The settings are per payment method and must be checked for each one. Recipients follow the notification settings of the WHMCS administrator accounts.
- Events are recorded in `mod_ecpay_state` whether or not an e-mail is sent, kept for 60 days, and listed under "Recent issues" on the [admin overview page](#admin-overview-page), which states whether the alert e-mail was sent or the event was posted to the webhook. When the alert settings are not checked, events can be seen on the overview page, in the [Dashboard summary](#dashboard-summary) or in the [daily digest e-mail](#daily-digest-e-mail), or sent to Discord, Slack or Telegram through [Webhook notifications](#webhook-notifications). An event can be marked as handled on the overview page once it has been dealt with.

### List of e-mails

The e-mails the module sends through WHMCS are listed below. Each has its own setting, and none is sent by default; when the server limits the number of e-mails sent (for example, an SMTP service with a daily cap), only the necessary ones need to be enabled.

| E-mail | Recipient | Setting | Volume |
|---|---|---|---|
| Payment details e-mail | Client | "E-mail payment details after they are issued" of the payment method | One each time payment details are issued. |
| Payment deadline reminder | Client | "Reminder before the payment deadline (hours)" of the payment method; not sent when blank | One for each unpaid set of issued payment details. |
| Expiry notice | Client | "Notify the client after the payment deadline passes" of the payment method | One for each set of issued payment details that expires unpaid; when an invoice has several, only the last one. |
| Resend payment details | Client | None; run by an administrator on the admin invoice page or the "Transactions" tab of the overview page | One per action; at most one per transaction within 5 minutes. |
| Payment not credited, crediting failed, refund result unknown | Administrators | "Notify administrators of payment issues" of the payment method | One per event per transaction. |
| E-mail not sent | Administrators | "Notify administrators of undelivered e-mails" of the payment method | One per event per transaction. |
| Daily reconciliation found discrepancies, daily reconciliation not completed | Administrators | "Notify administrators of reconciliation results" of the payment method | At most one per Merchant ID per day. |
| Funding reconciliation found discrepancies, funding reconciliation not completed | Administrators | "Notify administrators of reconciliation results" of the payment method | Discrepancies: at most one per Merchant ID per funding date. Not completed: at most one per Merchant ID per day; one per funding date when the file contains rows that cannot be parsed; one for each distinct message replied by ECPay. |
| E-invoice issuing failed | Administrators | "Notify administrators when issuing fails" of the e-invoice addon module | One each time an e-invoice is marked as Failed. |
| E-invoice not processed automatically after a refund | Administrators | "Notify administrators when a refund cannot be processed automatically" of the e-invoice addon module | One per refunded amount. |
| Number range stock low, no number range set for the next period | Administrators | "Notify administrators when number ranges run low" of the e-invoice addon module | One per period for each. |
| Daily digest | Administrators | "Daily digest e-mail" of the overview addon module | At most one per day. |
| Monthly report | Administrators | "Monthly report e-mail" of the overview addon module | At most one per month. |

- The three administrator alerts of the payment methods are limited to a combined 20 per hour.
- Turning off any alert does not affect the feature itself: events, reconciliation results, e-invoice status and number range stock are still recorded as usual and shown on the corresponding admin pages.
- Notices of e-invoice issuing, voiding and allowances are sent to clients by ECPay; they do not go through the WHMCS mail settings and are not counted in the volumes above.
- When the number of e-mails is limited, the immediate alerts can be turned off, with only "Send only when items need attention" of the [daily digest e-mail](#daily-digest-e-mail) enabled.

### Webhook notifications

The settings of "ECPay Overview" (Addon Modules → Configure) provide "Webhook URL" (Webhook 網址). After a Discord or Slack Incoming Webhook URL is entered, the items checked below are also posted to that channel as plain-text messages, without using the WHMCS mail settings and without counting towards the number of e-mails. None of the items is posted by default. The same items can also be sent to Telegram or to a custom URL; see [Telegram notifications](#telegram-notifications) and [Custom webhook](#custom-webhook).

| Setting | Content posted |
|---|---|
| Webhook: payment issues (Webhook：款項異常) | Payment not credited, crediting failed, refund result unknown. |
| Webhook: e-mail not sent (Webhook：信件未寄出) | The payment details e-mail, the payment deadline reminder or the expiry notice could not be sent. |
| Webhook: reconciliation results (Webhook：對帳結果) | Discrepancies and incomplete runs of daily reconciliation and credit card funding reconciliation. |
| Webhook: e-invoices (Webhook：電子發票) | E-invoice issuing failed, not processed automatically after a refund, number range stock low, no number range set for the next period. |
| Webhook: payment received (Webhook：入帳通知) | The invoice ID, payment method and amount after a payment is credited, without client data. See [Payment notification](#payment-notification). |
| Webhook: daily digest (Webhook：每日摘要) | The content of the [daily digest e-mail](#daily-digest-e-mail). The options are the same as for the daily digest e-mail, and it is posted at the same hour. |
| Webhook: monthly report (Webhook：月結報表) | A summary of the [monthly report](#monthly-report) for the previous month, with the same content as the monthly report e-mail, posted once a month. See [Monthly delivery](#monthly-delivery). |

- These settings are independent of the e-mail settings: e-mail only, webhook only, or both may be enabled. The content is the same as that of the e-mails and contains no keys.
- The URL must be `https://discord.com/api/webhooks/…` or `https://hooks.slack.com/services/…`, with `https://` in lower case; a URL in any other format is not used, nothing is posted, and a notice is shown at the top of the overview page. The URL contains a token; it is stored in a password field and does not appear on pages or in records.
- The same event of the same transaction is posted only once. At most 30 event notifications are posted per hour and the excess is not posted later; the daily digest, the monthly report and payment notifications are not counted.
- A failed post is not retried; for the custom webhook, [Retry on failure](#retry-on-failure) can be enabled separately. The event is still recorded in `mod_ecpay_state` and listed on the overview page; a failed daily digest post is recorded in the Activity Log. A number range reminder is not repeated once either the e-mail or the webhook post has been delivered.
- Once configured, "Send test message" on the [admin overview page](#admin-overview-page) posts one message with fixed content to each configured target and shows whether each succeeded or failed. The test message is sent regardless of which of the above settings are checked and does not count towards the hourly limit; it can be sent at most once every 30 seconds, and the result is recorded in the Activity Log.
- The connection and response timeout for each destination is 5 seconds in total, 3 seconds each when two destinations are configured, and 2 seconds each when three are configured. When an issue occurs while a payment notification is being processed, the post is made before the reply to ECPay; when the services do not respond, that reply is delayed by at most 6 seconds.
- The overview addon module must be activated. The e-invoice items additionally require the e-invoice addon module.

### Telegram notifications

The settings of "ECPay Overview" provide "Telegram Bot Token" and "Telegram Chat ID". When both are set, the items checked under [Webhook notifications](#webhook-notifications) are also sent to that chat as plain-text messages; this can be used together with "Webhook URL". Nothing is sent by default.

- The Bot Token is issued by @BotFather on Telegram. The Chat ID is the numeric ID of the chat, group or channel that receives the notifications (negative for groups and channels), or the name of a public channel starting with `@`; the bot must have been added to the group or channel.
- The items sent follow the settings whose names start with "Webhook:"; Telegram has no separate set of switches, and none of the items is sent by default.
- Messages are sent to `api.telegram.org` through `sendMessage` of the Telegram Bot API as plain text, without formatting markup and with link previews disabled; content longer than 3,800 characters is truncated. Delivery is determined by the `ok` field of the response.
- When only one of the Bot Token and the Chat ID is set, or either is malformed, nothing is sent and a notice is shown at the top of the overview page. The Bot Token is stored in a password field and does not appear on pages, in records or in the [diagnostic report](#diagnostic-report).
- When both "Webhook URL" and Telegram are configured, each notification is sent to both, and it is treated as sent once either is delivered. The hourly limit, the handling of failed posts and the timeout are the same as for [Webhook notifications](#webhook-notifications).

### Custom webhook

The settings of "ECPay Overview" provide "Custom webhook URL" (自訂 Webhook 網址) and "Custom webhook signing secret" (自訂 Webhook 簽章金鑰). Once the URL is entered, the items checked under [Webhook notifications](#webhook-notifications) are also sent to that URL as a JSON POST, for an in-house system or another service to receive. It can be used together with "Webhook URL" and Telegram. Nothing is sent by default.

| Field | Content |
|---|---|
| `source` | Always `whmcs-ecpay-gateway`. |
| `id` | The identifier of the notification, 32 hexadecimal characters. It stays the same when the notification is retried. |
| `category` | `payment` (payment issues), `mail` (e-mail not sent), `statement` (reconciliation results), `invoice` (e-invoices), `paid` (payment received), `digest` (daily digest), `monthly` (monthly report) or `test` (test message). |
| `subject` | The subject of the notification. |
| `text` | The content of the notification as plain text, the same as the alert e-mail; content beyond 4,000 characters is truncated. |
| `timestamp` | The time this request is sent (Unix seconds). |
| `occurred` | The time the notification was created (Unix seconds). It stays the same when the notification is retried. |
| `attempt` | The number of the delivery attempt: 1 for the first post, increased by 1 on each retry. |

```json
{"source":"whmcs-ecpay-gateway","id":"3f9c2a7b5d1e48a6b0c4d2e8f1a37b59","category":"payment","subject":"…","text":"…","timestamp":1798000000,"occurred":1798000000,"attempt":1}
```

- The request is a POST with `Content-Type: application/json`, encoded in UTF-8. An HTTP 2xx status is treated as delivered; the response body is not used.
- The URL must be a domain-name URL starting with lowercase `https://` on the default port, without credentials; IP addresses are not accepted. A URL in any other format is not used, and a notice is shown at the top of the overview page. The URL is stored in a password field and does not appear on pages, in records or in the [diagnostic report](#diagnostic-report).
- When a signing secret is entered (16 to 128 letters, digits or symbols), the request carries an `X-Ecpay-Signature` header whose value is `sha256=` followed by the HMAC-SHA256 of the raw request body calculated with that secret, in lowercase hexadecimal. The receiver should calculate the same value, compare it in constant time, and reject requests whose `timestamp` is too far from the current time.
- Without a signing secret no signature is attached, and the receiver cannot confirm that a request comes from this module. Nothing is sent while the signing secret has an invalid format.
- The items sent follow the settings that start with "Webhook:"; there is no separate set of switches, and none of the items is sent by default.
- Redirects are not followed. The hourly limit and the timeout are the same as for [Webhook notifications](#webhook-notifications); when several destinations are configured, a notification is treated as sent once any of them is delivered.
- The content is the same as the alert e-mail: it contains the trade number or invoice number, and no keys.

#### Retry on failure

"Custom webhook: retry on failure" (自訂 Webhook：失敗時重送) is off by default. When checked, a notification for which the custom webhook did not return 2xx is sent again by later WHMCS cron runs. When unchecked, a failed post is not retried.

- A notification is retried at most 5 times, at least 5 minutes, 30 minutes, 2 hours, 6 hours and 24 hours after the previous attempt; the actual time depends on how often the WHMCS cron runs. When the fifth retry is still not delivered, retrying stops and the fact is recorded in the Activity Log.
- A retried request keeps the original `id`, `category`, `subject`, `text` and `occurred`; `timestamp` is the time of the retry and `attempt` increases. The signature is calculated again from the body of the retried request.
- When the receiver has processed a request and its response is lost, the same notification arrives again. The receiver should discard duplicates by `id`; when it checks how far `timestamp` is from the current time, the `timestamp` of the retried request applies.
- Each cron run retries at most 5 notifications, in the order in which they were created, and stops at the first one that is still not delivered; the rest are left for the next run, so an unresponsive receiver is not waited for once per notification.
- At most 50 notifications are held for retry; when the queue is full, further undelivered notifications are not added. Test messages are not retried, and notifications not sent because of the hourly limit are not queued.
- Only the custom webhook is retried. Discord, Slack and Telegram are not.
- The content of a notification awaiting retry (subject and text) is held in `mod_ecpay_state` and deleted when it is delivered, when retrying stops, or after 3 days. Once this setting is turned off or the custom webhook URL is cleared, nothing is retried and the held content is deleted after 3 days.
- The number of notifications awaiting retry and the time of the oldest one are shown on the "Overview" tab of the [admin overview page](#admin-overview-page); the number is also listed in the [diagnostic report](#diagnostic-report).
- The `hooks.php` of the overview addon module must be uploaded and the WHMCS system cron must be running.

### Payment notification

The settings of "ECPay Overview" provide "Webhook: payment received" (Webhook：入帳通知), off by default. When checked, the WHMCS cron posts one message for each credited transaction to the configured webhook targets (Discord, Slack, Telegram or the custom webhook), containing the invoice ID, payment method, MerchantTradeNo, ECPay trade number, amount and environment (live or test).

- The message contains no client data such as names or e-mail addresses, and no Merchant ID or keys.
- The message is not posted while the payment notification from ECPay is being handled and does not affect the response time to ECPay; it is posted at the next cron run after the payment is credited, so the actual time depends on the cron interval.
- One message is posted per transaction. At most 10 messages are posted per cron run, 0.4 seconds apart, and the rest follow in later runs; they are not counted towards the hourly limit of event notifications.
- "Minimum amount for payment notifications" (入帳通知的金額門檻) is optional. When set, only transactions of at least this amount (TWD) are posted; all are posted when it is blank or not in a valid format.
- Payments credited before the first cron run after the setting was checked are not posted. After a cron outage, only payments credited within the last 24 hours are posted. After the setting is unchecked or all webhook targets are cleared, the progress is cleared at the next cron run; enabling it again starts from that time.
- A failed delivery is not retried, and the number of undelivered messages is recorded in the Activity Log. When [Retry on failure](#retry-on-failure) of the custom webhook is enabled, undelivered messages are queued for retry; they are not queued once 25 notifications are awaiting retry, and the remaining places are kept for other notifications.
- Payments credited from an ECPay notification or by scheduled query are posted; payments added manually in the WHMCS admin area do not pass through the module and are not posted.
- The `category` of the custom webhook is `paid`.
- The overview addon module must be activated and its `hooks.php` uploaded, and the WHMCS system cron must run normally.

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
| Credited in WHMCS, absent from the ECPay reconciliation file | A transaction that the module credited within the reconciliation range does not appear in the reconciliation file. |

- Each discrepancy is reported once. Records are stored in `mod_ecpay_state` and kept for 60 days.
- The reconciliation file has no CheckMacValue. Results are for review only, and the module does not credit, refund or change the status of transactions based on them. When "Paid at ECPay, not credited in WHMCS" appears, use "Query ECPay" on the admin invoice page, or handle the case manually after confirming it in the ECPay merchant portal.
- When the same Merchant ID is also used by other systems, transactions whose trade number does not match the format of this module are not listed as discrepancies. After "Trade number prefix" is changed, transactions created with the old prefix that the module has no record of are not listed either.
- Transactions that received a simulated payment notification are not listed as discrepancies.
- The ECPay reconciliation file does not include credit card refunds, so refunds are outside the comparison.
- The size limit of the reconciliation file is 8 MB, about 40,000 transactions; when the transactions paid within three days exceed this number, the download is treated as failed and reconciliation cannot run.
- ECPay allows only one reconciliation file download per minute, and the module downloads at most once per cron run. A failed download is retried after about 30 minutes, at most 3 times per day; on the third failure, administrators of payment methods with "Notify administrators of reconciliation results" checked receive "每日對帳未完成" (Daily reconciliation not completed).
- Test mode downloads from the ECPay test environment and requires "Allow crediting in test mode" to be checked. The public test merchant is shared by all developers, so download rate limits may be encountered.

## Credit card funding reconciliation

The payment method settings provide "Credit card funding reconciliation" (信用卡撥款對帳). When enabled, the WHMCS cron downloads the ECPay [credit card funding reconciliation file](https://developers.ecpay.com.tw/2898/) each day, totals the transaction amounts, refunds, fees and funded amounts of that funding date, and compares the rows with the module transaction records. Results are written to the Gateway Log and shown on the [admin overview page](#admin-overview-page); when "Notify administrators of reconciliation results" is checked, an e-mail is also sent when discrepancies are found.

### Enabling

1. In the ECPay merchant portal, add the public IP of the server under "系統開發管理 → 系統介接設定". The file cannot be downloaded until the IP is added.
2. Confirm that `includes/hooks/ecpay.php` is uploaded and the WHMCS system cron runs normally.
3. Check "Credit card funding reconciliation" in the payment method settings. Reconciliation is per Merchant ID; enable it on one payment method per Merchant ID. When several payment methods have it enabled, only one of them runs it.
4. For e-mail alerts, check "Notify administrators of reconciliation results" on the same payment method.

### What is reconciled

The reconciliation runs after 15:00 Taiwan time each day. It works by the date on which funds are transferred to the merchant's ECPay account (`PayDateType=enter`), one date at a time starting from the previous day, and downloads at most one file per cron run. The discrepancies listed are:

| Discrepancy | Description |
|---|---|
| Transaction amount mismatch in the funding file | The transaction amount in the funding file differs from the amount recorded by the module. |
| Funded by ECPay, not credited in WHMCS | The module has a record of the transaction but has not credited it, and WHMCS has no payment with that ECPay trade number. |
| Refunded at ECPay, no refund transaction in WHMCS | The funding file contains a refund of the transaction (a negative transaction amount), but the invoice has no refund transaction in WHMCS. |

- The Gateway Log entry contains the totals of the number of rows, transaction amount, refund amount, fees, transaction processing fee and funded amount, which can be used to check the amount credited to the ECPay account.
- The funding reconciliation file has no CheckMacValue. Results are for review only; the module never credits, refunds or changes the status of transactions based on them.
- The order number in the funding reconciliation file is matched against the merchant trade number first and against the ECPay trade number when no match is found. Transactions without a module record are treated as belonging to another system; they are included in the totals only and are not listed as discrepancies. Transactions that received a simulated payment notification are not listed as discrepancies either.
- Each discrepancy is reported only once; the record is stored in `mod_ecpay_state` and kept for 60 days.
- ECPay provides the data after 14:00 on the next bank business day following the funding date; a query made on a holiday returns no data. A date without data is queried again on each following day, and is recorded as "此日期沒有撥款資料" (no funding data for this date) only after data for a later date has been obtained on the same day.
- A funding date can be queried for 14 days after it, and dates on which the cron did not run are reconciled within this period, dates not yet queried first. When the period has passed, the outcome is recorded in the Gateway Log: "此日期沒有撥款資料" (no funding data for this date) for a date that still has no data, "未能取得對帳檔，已超過可查詢的期間" (file not obtained, query period exceeded) for a date whose file could not be obtained, and "未及查詢，已超過可查詢的期間" (not queried in time, query period exceeded) for a date the cron did not reach.
- When ECPay replies with a message instead of funding data (for example, when the server IP is not added under "系統介接設定"), the message is written to the Gateway Log once a day per distinct message; when "Notify administrators of reconciliation results" is checked, the same message is notified once. A short reply without a header row (at most two lines) is likewise treated as a message from ECPay. The date is queried again on the next day.
- When the connection fails or the response is not a reconciliation file, the download is retried after about 30 minutes, at most 3 times on that day; when the file is still not obtained, that date is not tried again on that day, each remaining date is tried once on that day, and the dates are tried again daily from the next day until the query period has passed. "Funding reconciliation not completed" is sent when "Notify administrators of reconciliation results" is checked, at most once per Merchant ID per day.
- Before a download, the Merchant ID and the date are registered in `mod_ecpay_state`, and the same file is not downloaded again within 10 minutes; the period is measured from the actual time of execution. When WHMCS cron runs overlap, at most one of them downloads, and a run that did not download handles the date on a later run.
- When the file contains rows that cannot be parsed, those rows are excluded from the totals, the Gateway Log entry states their number, and the result is reported as "Funding reconciliation not completed" for manual review; the remaining rows are totalled and compared as usual.
- The ECPay stage environment does not provide this file, so the reconciliation does not run in test mode. This feature is written from the ECPay documentation and has not been verified against actual responses of the production environment; see [Verification scope](#verification-scope).

## Admin overview page

`ecpay_overview` is an addon module that consolidates information on the payment methods and e-invoices in the WHMCS admin area. Apart from the key verification of the [setup wizard](#setup-wizard), the page sends no requests to ECPay; apart from marking events and discrepancies, sending a test message, the [notification URL test](#notification-url-test) and resending payment details on the [transactions](#transactions) tab, it only reads the tables and settings of the module, and the [monthly report](#monthly-report) also reads the WHMCS Transactions.

Activate "ECPay Overview" under "System Settings → Addon Modules" and select the administrator roles allowed to view it under "Access Control"; the page is then opened from the "Addons" menu.

The page has nine tabs: "Overview", "Payment method", "Reconciliation" and "Issues" switch within the same page, while "Transactions", "Monthly report", "Setup wizard", "Settings list" and "Diagnostic report" are separate pages.

| Tab | Section | Content |
|---|---|---|
| Overview | Transaction statistics | For each payment method, the credited count and amount and the expired unpaid count in the last 7, 30 or 90 days, together with the current count and amount awaiting payment and the count of refunds whose result is not yet confirmed. |
| Overview | E-invoices | Shown when the [E-invoices](#e-invoices) addon module is activated. The number and amount of e-invoices issued and the number voided in the statistics period, together with the current Queued, Failed and Needs attention counts and the most recently queried number range stock. |
| Payment method | Active payment methods | For each payment method, the environment (live or test), the time of the last notification received, and the settings of scheduled query, administrator alert e-mails (payment issues, e-mail not sent, reconciliation results), daily reconciliation, payment deadline e-mails (payment deadline reminder and expiry notice) and transaction record retention in months. |
| Reconciliation | Daily reconciliation | The date and result of the latest reconciliation for each Merchant ID. |
| Reconciliation | Credit card funding reconciliation | Shown after [credit card funding reconciliation](#credit-card-funding-reconciliation) has obtained funding data. The most recent funding date with funding data for each Merchant ID, with the number of rows, transaction amount, refund amount, fees and funded amount of that date. |
| Issues | Recent issues | The latest 20 events listed under [Administrator alerts](#administrator-alerts), stating whether the alert e-mail was sent or the event was posted to the webhook. Each row can be marked as handled; handled events are listed separately under "Handled issues" and can be reopened. |
| Reconciliation | Recent discrepancies | The latest 20 discrepancies found by [daily reconciliation](#daily-reconciliation) and [credit card funding reconciliation](#credit-card-funding-reconciliation). Each row can be marked as handled; handled discrepancies are listed separately under "Handled discrepancies" and can be reopened. |

- Statistics come from `mod_ecpay_trades`; records deleted under [Transaction record retention](#transaction-record-retention) are not counted.
- "Last notification received" is the time of the most recent notification of the payment method that passed verification and was processed, including payment notifications and payment details notifications. When clients have paid or obtained payment details but this column has not been updated for a long time, check the settings described in [Notification URL and firewall](#notification-url-and-firewall).
- "Export transactions (CSV)" exports the transactions created or paid within the statistics period. The columns are MerchantTradeNo, TradeNo, Invoice ID, Payment method, Merchant ID, Amount, ECPay payment type, Status, Created at, Paid at and Payment deadline; at most 10,000 rows are exported. Times are in Taiwan time.
- Records of events and discrepancies are kept for 60 days.
- Events and discrepancies marked as handled no longer count towards the events and discrepancies in the [Dashboard summary](#dashboard-summary), the [daily digest e-mail](#daily-digest-e-mail) and the [diagnostic report](#diagnostic-report); the same event of the same transaction is not notified again, the same discrepancy is not reported again, and the record is still kept until the 60 days have passed. The Dashboard summary reflects the change once the WHMCS cache is refreshed. Marking and reopening are both recorded in the Activity Log.
- When a "Webhook URL", a "Custom webhook URL" or Telegram is configured under Addon Modules, "Send test message" is shown on the "Overview" tab; see [Webhook notifications](#webhook-notifications).
- The top of the "Overview" tab shows when the WHMCS cron last ran and the result of the last heartbeat; see [Cron stall detection](#cron-stall-detection). When custom webhook notifications are awaiting [retry](#retry-on-failure), their number and the time of the oldest one are shown as well. For the other five tabs, see [Transactions](#transactions), [Monthly report](#monthly-report), [Setup wizard](#setup-wizard), [Settings list](#settings-list) and [Diagnostic report](#diagnostic-report).
- In the transaction statistics, a credited count, an awaiting-payment count, an expired-unpaid count or a refund-unconfirmed count above 0 links to the corresponding list on the "Transactions" tab.
- The actions on the page can be restricted to specific Administrator Roles; see [Action permissions](#action-permissions).
- While basic setup items remain to be completed, the top of the "Overview" tab shows a notice and an "Open setup wizard" link.
- The `tab` parameter of the URL selects the tab to open (`gateways`, `statements`, `alerts`); after an event or a discrepancy is marked, the page returns to the same tab.
- The pages of both addon modules use the existing components of the WHMCS admin theme (tabs, data tables, settings tables, message boxes and status labels) and load no additional style sheet or JavaScript; switching tabs is handled by the scripts already present in the WHMCS admin area.
- For "Transaction search", see [Transaction search](#transaction-search).
- The page and the export file do not contain the HashKey or HashIV.

### Dashboard summary

After "ECPay Overview" is activated, the WHMCS admin home page (Dashboard) gains the "綠界 ECPay" widget, registered by `modules/addons/ecpay_overview/hooks.php` through the `AdminHomeWidgets` hook.

| Item | Content |
|---|---|
| Credited today | The amount and count credited since midnight Taiwan time. |
| Awaiting payment, Refund unconfirmed | The current amount and count of issued payment details that have not expired, and the count of refunds whose result is not yet confirmed. |
| Last notification received | The time of the most recent verified ECPay notification across the payment methods. |
| Cron last run | The time the WHMCS cron last ran, shown in red when it has not run for more than 2 hours. See [Cron stall detection](#cron-stall-detection). |
| Issues, Discrepancies | Within the last 24 hours, the number of events listed under [Administrator alerts](#administrator-alerts) (including those whose alert e-mail was not sent, excluding those marked as handled) and the number of discrepancies found by [daily reconciliation](#daily-reconciliation) and [credit card funding reconciliation](#credit-card-funding-reconciliation) (excluding those marked as handled). |
| E-invoices | Shown when the [E-invoices](#e-invoices) addon module is configured. The number of e-invoices issued today and the Queued, Failed and Needs attention counts, each linked to the corresponding filter. |

- The amounts are shown at the top and the counts below them. The Refund unconfirmed, Issues, Discrepancies, Failed and Needs attention counts are shown in red when greater than 0.
- The widget only reads the tables of the module and sends no requests to ECPay; WHMCS caches the data for 5 minutes.
- The widget is visible only to administrator roles with the "View Income Totals" permission and can be hidden from the widget menu of the Dashboard.

### Daily digest e-mail

The settings of "ECPay Overview" (Addon Modules → Configure) provide "Daily digest e-mail" (每日摘要信), which is not sent by default. When enabled, on the first WHMCS cron run after the "Digest delivery hour" (摘要的寄送時刻; 0 to 23, Taiwan time; the default is 8) each day, one e-mail is sent through the `SendAdminEmail` API to the administrators who receive system notifications.

| Option | Description |
|---|---|
| Do not send | The default. |
| Send daily | One e-mail per day. |
| Send only when items need attention | Sent only when any of the following applies at the time of the check: a refund result is not yet confirmed, events or discrepancies not marked as handled occurred in the last 24 hours, or e-invoices are Failed or Needs attention. |

- The content covers the count and amount credited in the last 24 hours, the current counts awaiting payment and of unconfirmed refunds, the time of the last notification received, the events and discrepancies of the last 24 hours (at most 10 of each are listed, including those whose alert e-mail was not sent and excluding events marked as handled), and the number of e-invoices issued together with the Queued, Failed and Needs attention counts.
- The check and the delivery take place once per day. A failed delivery is recorded in the Activity Log and is not retried on the same day.
- "Send only when items need attention" is evaluated at the delivery hour; items that occur later on the same day are included in the digest of the next day.
- This e-mail is independent of the immediate alerts in [List of e-mails](#list-of-e-mails), and the content may overlap.
- The e-mail is triggered by the `AfterCronJob` hook in `modules/addons/ecpay_overview/hooks.php`; the addon module must be activated and the WHMCS system cron must run normally.
- The digest can also be posted to Discord, Slack or Telegram; see [Webhook notifications](#webhook-notifications).

### New version notice

The settings of "ECPay Overview" provide "New version notice" (新版本提醒), which is off by default. When enabled, the WHMCS cron queries GitHub once a day for the latest release of this module (`https://api.github.com/repos/Kevin28576/whmcs-ecpay-gateway/releases/latest`); when that version is higher than the installed version, a notice with a link to the release page is shown at the top of the overview page.

- The request is a GET without parameters and contains no site URL, Merchant ID or transaction data. GitHub can see the public IP of the server.
- Only a notice is shown; no file is downloaded or installed. Updating follows the same steps as [Installation](#installation).
- When the query fails, the previous result is kept and the query is retried the next day. No notice is shown when the server cannot connect to `api.github.com`.
- The query is triggered by the `AfterCronJob` hook in `modules/addons/ecpay_overview/hooks.php`; the addon module must be activated and the WHMCS system cron must run normally.

### Cron stall detection

Scheduled query, payment deadline reminders, expiry notices, daily reconciliation, credit card funding reconciliation and all notifications are run by the WHMCS system cron; when the cron stalls, they all stop and no notification is produced. The module records the time of each cron run and shows it at the top of the overview page and in the [Dashboard summary](#dashboard-summary).

- When the cron has not run for more than 2 hours, a notice is shown at the top of the overview page and the time is shown in red in the Dashboard summary. When no run has been recorded yet, "No record yet" is shown without a notice.
- The time is recorded by the cron hook in `includes/hooks/ecpay.php`, which must be uploaded.
- The notice is shown only when an admin page is opened; the module sends no e-mail or notification because of a stalled cron. To be alerted when the cron stalls, set a heartbeat URL.

The settings of "ECPay Overview" also provide "Cron heartbeat URL" (排程心跳網址), which is empty by default. Once it is set, a GET request is sent to the URL after each run of the WHMCS cron, so that an external monitoring service can raise an alert when no request has arrived for some time.

- The URL must start with `https://` in lower case and use a domain name, with a length of at most 400 characters; IP addresses, credentials, ports other than 443 and fragments (`#`) are not accepted. A URL in any other format is not requested, and a notice is shown at the top of the overview page.
- Requests are at least 4 minutes apart. The request has no parameters and contains no site, merchant or transaction data; the monitoring service can see the public IP of the server.
- The connection and response timeout is 5 seconds in total and redirects are not followed. A 2xx response is treated as success, and the result and time are shown on the overview page; a failed request is not retried and the next request is made on the next cron run.
- The URL usually contains an identifier; it is stored in a password field and does not appear on pages, in records or in the diagnostic report.
- The heartbeat is sent after the cron jobs of the module have finished, including when an individual job fails. The URL detects whether the cron runs and does not indicate that every job succeeded.
- The overview addon module must be activated and `includes/hooks/ecpay.php` must be uploaded.

### Diagnostic report

The "Diagnostic report" tab of the overview page generates a plain-text report to be attached when reporting a problem. The report is generated when the page is opened; it is not stored and is not sent to any host.

| Section | Content |
|---|---|
| Environment | The versions of the module, PHP, WHMCS and the database, whether the required PHP extensions are loaded, and whether `includes/hooks/ecpay.php` exists. |
| `[gateways]` | Each active payment method: whether test mode is on, whether the keys are set, whether the notification endpoint files are present, the switches of the optional features and alerts, and the number of distinct Merchant IDs in use. |
| `[overview addon]`, `[invoice addon]` | The state of each setting of the two addon modules. The webhook URL, Telegram and the heartbeat URL are shown only as not set, set or malformed; the custom webhook additionally states whether requests are signed. When the settings of the e-invoice module cannot be read, `[invoice addon]` lists only `configured: unknown`. |
| `[state]` | The time of the last cron run, the heartbeat result, the time of the last notification received, the numbers of hosts checked and unreachable in the latest [outbound connection check](#outbound-connection-check), and the recent numbers of issues, discrepancies and webhook messages. |
| `[tables]` | The number of rows in each table of the module and the number per status; a table that does not exist is shown as `missing`. |
| `[schema]` | The structure of each table of the module: whether all columns are present; on MySQL or MariaDB, also whether all indexes are present and the collation of the table. Missing columns and indexes are listed by name. |

- The report contains no Merchant ID, HashKey, HashIV, webhook URL, custom webhook URL or signing secret, Bot Token, Chat ID, notification URL, IP address, trade number, file path or client data.
- `[schema]` compares the names of columns and indexes, not column types or lengths; indexes that cannot be read are shown as `unknown`. When the collation of `mod_ecpay_trades` or `mod_ecpay_state` is not `utf8mb4_bin`, the expected value is noted after the collation; trade numbers must be compared case-sensitively. The report is for inspection only and does not alter the tables.
- The report is in English regardless of the admin language setting.
- The page can be opened only by administrators who can use the overview addon module.

### Settings list

The "Settings list" tab of the overview page lists the current settings of each module for comparison between two sites, for example to confirm that the settings of the production site match those of the test site once acceptance testing is complete.

| Item | Content |
|---|---|
| Scope | Each active payment method, the overview addon module, and the e-invoice addon module when it is active. For payment methods, "Show on Order Form" under Payment Gateways and whether "Convert To For Processing" is set are listed as well. |
| Settings not included | Merchant ID, HashKey, HashIV, the merchant check code, the admin language and the environment check. |
| Listed only as filled in or not | Password fields (Webhook URL, custom webhook URL and signing secret, Telegram Bot Token, cron heartbeat URL), the notification URL, the notification source IPs, the Telegram Chat ID and "Convert To For Processing". When both sites have such a setting filled in with different content, it is not listed as a difference. |
| Other settings | Switches are listed as `on` or `off`; dropdowns are listed by the code or position of the option, regardless of the admin language; text fields are listed with their content (up to 300 characters), or with the default value when left empty, and are compared literally. |

- To compare, copy the list on one site, paste it into the same page on the other site and select "Compare". The page lists the settings that differ between the two sites and the modules that are active on only one of them.
- The comparison only reads the settings and changes none of them; the pasted content is not stored and is not sent to any host.
- Settings that are expected to differ between the two sites, such as "Test mode", are listed as well; whether a difference is expected is left to the administrator. Merchant IDs and keys are not part of the list and must be checked separately.
- The pasted content is limited to 64 KB. When the two sites run different module versions, a notice is shown, as the available settings may differ.
- The list contains the content of text fields, such as the item name, the trade number prefix and the custom field names of the e-invoice module; it should be checked before being passed to others.
- The page can be opened only by administrators who can use the overview addon module; the comparison form carries a verification token bound to the administrator session.

### Setup wizard

The "Setup wizard" tab of the overview page lists the seven steps from installation to go-live in order, each with the current check results and the action to take. The wizard only checks the current state and changes no settings; the settings are still entered on the Payment Gateways and Addon Modules pages of WHMCS, after which "Check again" in the wizard refreshes the results.

| Step | Checks |
|---|---|
| 1. Files and environment | The PHP extensions (cURL, OpenSSL, mbstring, JSON), whether `includes/hooks/ecpay.php` and the notification endpoint files of each payment method have been uploaded, the state of the transaction table, and the result of the latest [outbound connection check](#outbound-connection-check). |
| 2. Activate payment methods | The ECPay payment methods that are active. |
| 3. Merchant ID and keys | Whether the Merchant ID and keys have been entered for each payment method, and the result of [key verification](#key-verification); payment methods in test mode are listed separately. |
| 4. ECPay notifications | Whether the notification URL has a format with which orders can be created (a domain name without a port), whether each payment method has received a notification from ECPay, and the result of the latest [notification URL test](#notification-url-test). |
| 5. Cron | When the WHMCS cron last ran, and the setting and last result of the [cron heartbeat URL](#cron-stall-detection). |
| 6. Optional features | Whether scheduled query, admin notification e-mails, daily reconciliation, credit card funding reconciliation, payment deadline reminders, expiry notices, Webhook and Telegram notifications, payment notifications, the daily digest e-mail, the monthly report e-mail, the new version notice and e-invoices are enabled. |
| 7. Go-live check | A summary of the items of steps 1 to 5 that remain, and the payment methods and e-invoices still in test mode. When a real payment has been recorded in the production environment (through a payment notification or the scheduled query; transactions of the public test merchants and transactions that received a simulated payment notification are excluded), the time and payment method of the most recent one are listed; otherwise a suggestion to confirm with a small real payment is shown, which does not affect the status of the step. |

- Each item is marked "Done", "Needs attention", "To confirm" or "Note". "Needs attention" marks items that must be completed before go-live; "To confirm" marks items the module cannot determine, such as when no notification has been received yet; the items of step 6 are all optional and are never marked as needing attention.
- While steps 1 to 5 contain items marked "Needs attention", the top of the overview page shows a notice and an "Open setup wizard" link; once all are completed the notice is no longer shown, and the wizard remains available through the "Setup wizard" tab.
- When the wizard is opened and no verification result exists for a set of production keys, the module verifies the keys by querying ECPay for an order that does not exist, for at most 3 sets of keys each time the wizard is opened; results are kept for the same period as in [key verification](#key-verification). The overview page itself performs no verification.
- The notification URL in step 4 is assessed from its format, in the same way as when an order is created: a URL that specifies a port, has an invalid format, or points to a local or internal address is listed as "Needs attention", and any other IP address as "To confirm". Whether notifications arrive is determined from the record of received notifications; before any transaction exists, the [notification URL test](#notification-url-test) can be run first. For the firewall, WAF and CDN settings, see [Notification URL and firewall](#notification-url-and-firewall).
- The page does not show Merchant IDs, keys, the Webhook URL or the heartbeat URL.
- When [action permissions](#action-permissions) are set and the role of the current administrator is not on the list, the wizard shows a view-only notice at the top step 1 does not show the "Check outbound connections" button and step 4 does not show the "Test notification URLs" button; a role name on the list that does not exist is likewise reported at the top.
- The page can be opened only by administrators who can use the overview addon module.

### Notification URL test

The "Test notification URLs" button in step 4 of the setup wizard sends one test request from the server to each notification endpoint of the active payment methods, to confirm that the endpoint can be reached and that the module answers. It is intended for use before go-live, when no transaction exists yet, to find problems such as notification endpoint files that were not uploaded, a URL that is redirected, or a response replaced by a login page or a maintenance page.

| Result | Meaning |
|---|---|
| Responded as expected | The endpoint replied `0|Bad Request`, which shows that the request was handled by the notification endpoint of the module. |
| Redirect | The endpoint replied with HTTP 3xx. ECPay notifications do not follow redirects; the notification URL must be the final URL. |
| Other HTTP status | For example 403, 404 or 500. Check that the notification endpoint files are uploaded, and the rules of the web server, firewall or WAF. |
| Other reply from the endpoint | The reply is another rejection message of the module, for example when the payment method is not activated. |
| Response is not the reply of the module | The response may have been replaced by a login page, a maintenance page or a challenge page of a protection service. |
| Connection failed or timed out | The server cannot connect to the URL. Some hosts do not allow connections back to themselves; this result does not mean that ECPay cannot connect. |
| Not tested | The notification URL uses http or has an invalid format, or the time limit of the test was reached. |

- The request is a POST with the single field `ecpay-probe=1`. The field name does not match the format of ECPay notifications, so the endpoint replies `0|Bad Request` while parsing: no CheckMacValue is verified, no transaction or invoice is looked up or changed, and nothing is written to the Gateway Log.
- The test connects from the server to its own notification URLs; the request does not pass through ECPay and does not come from an ECPay IP address. **It cannot verify firewall, WAF or CDN rules that restrict external sources only**; whether notifications arrive is still determined from the record of received notifications after a real transaction.
- Only HTTPS notification URLs are tested, and redirects are not followed. Endpoints with the same URL are tested once; when a host cannot be reached, the remaining endpoints on that host are not tried.
- The connection timeout for each endpoint is 3 seconds, and 5 seconds in total for connection and response; once a test has run for more than 20 seconds, the remaining endpoints are listed as not tested. The test can be run at most once every 30 seconds.
- The result is shown at the top of the page, listing each endpoint that did not respond as expected with the reason. The number of endpoints and the number that did not respond as expected in the latest test are recorded in `mod_ecpay_state`, shown in step 4, and recorded in the Activity Log. An endpoint that did not respond as expected is marked "To confirm" and does not count towards the remaining basic setup items. The test must be run again after the notification URL changes.
- The form of the button is sent by POST and carries a verification token bound to the administrator session together with the WHMCS form token.

### Outbound connection check

The "Check outbound connections" button in step 1 of the setup wizard sends one request from the server to each ECPay host the module connects to, confirming that DNS resolution, outbound HTTPS (443) connections and TLS certificate verification all pass. It helps to find problems such as a server firewall that blocks outbound connections or an outdated CA certificate bundle, which prevent order queries, refunds, reconciliation file downloads and e-invoice requests from reaching ECPay.

| Host | Purpose | Included when |
|---|---|---|
| `payment.ecpay.com.tw` | Order queries, key verification and refunds | Any payment method is active. |
| `vendor.ecpay.com.tw` | Reconciliation file download | Daily reconciliation or credit card funding reconciliation is enabled. |
| `ecpayment.ecpay.com.tw` | Convenience store barcode | "Convenience store barcode on the invoice page" is checked for convenience store code. |
| `einvoice.ecpay.com.tw` | E-invoices | The e-invoice addon module is activated and its Merchant ID and keys are filled in. |

- Payment methods and e-invoices in test mode check the corresponding test hosts (`payment-stage`, `vendor-stage`, `ecpayment-stage`, `einvoice-stage`).
- The request is a HEAD request without a Merchant ID, keys or transaction data; the targets are fixed to the hosts above and cannot be customised. Any HTTP response counts as reachable; the status code and content are not checked.
- The check does not verify the keys or the connection from ECPay back to the notification URLs; see [Key verification](#key-verification) and [Notification URL test](#notification-url-test) for those.
- An unreachable host is reported by cause: the host name cannot be resolved, the connection cannot be established, the connection timed out, or the TLS handshake or certificate verification failed.
- The connection timeout for each host is 3 seconds and the total for connection and response is 5 seconds; once the whole check exceeds 20 seconds, the remaining hosts are listed as not checked and the check is reported as incomplete. The check can run at most once every 30 seconds.
- The result is shown at the top of the page; the numbers of hosts checked and unreachable in the latest check are recorded in `mod_ecpay_state`, shown in step 1 and in the [diagnostic report](#diagnostic-report), and recorded in the Activity Log. An unreachable host is listed as "To confirm" and is not counted among the items of the basic setup that need attention. The check must be run again after the hosts the module connects to change.
- The form of the button is sent by POST and carries a verification token bound to the administrator session together with the WHMCS form token; when [action permissions](#action-permissions) are set, only the listed roles can run it.
- The server also connects to Discord, Slack, Telegram, the custom webhook, the heartbeat URL and GitHub (new version notice); these are outside the scope of the check.

### Transaction search

"Transaction search" on the overview page looks up the transaction records of the module by MerchantTradeNo, TradeNo or WHMCS invoice ID. It is intended for cases where a client reports a payment while the invoice remains unpaid, to locate the transaction and invoice from the number the client provides.

- The number must match exactly and is case-sensitive; partial matches are not supported. An invoice ID may be prefixed with `#`. Input is limited to letters and digits, up to 20 characters.
- The results list the MerchantTradeNo, the TradeNo, the invoice ID with the status of that invoice in WHMCS, the payment method, the amount, the transaction status, and the creation time with the payment time or payment deadline, ordered from the most recently created, up to 20 entries.
- The invoice ID links to the WHMCS invoice page; querying ECPay for a single order, resending payment details and refunds are performed on that page, see [Transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page).
- The search covers `mod_ecpay_trades`; records already deleted under [Transaction record retention](#transaction-record-retention) are not included.
- The search only reads the table and sends no requests to ECPay.

### Transactions

The "Transactions" tab of the overview page lists the transaction records of the module by status, payment method and period. It is used to review orders that have not been paid yet and to export transactions by criteria.

| Status | Transactions listed | Order |
|---|---|---|
| All | Transactions created or paid within the period. | Most recently created first |
| Awaiting payment | ATM, convenience store code and convenience store barcode transactions with payment details issued that have not expired. Not limited by the period. | Earliest payment deadline first |
| Expired unpaid | Unpaid transactions whose payment deadline falls within the period and has passed. | Most recent payment deadline first |
| Credited | Transactions paid within the period. | Most recently paid first |
| Crediting in progress | Transactions for which a payment notification was received and crediting has not completed. Not limited by the period. | Most recently updated first |
| Refund unconfirmed | Transactions whose refund result is not yet confirmed. Not limited by the period. | Most recently updated first |

- The period is the last 7, 30, 90 or 365 days, 30 days by default; the payment method is all or a single payment method.
- Each page lists 50 transactions. Each row shows the MerchantTradeNo, the TradeNo, the invoice ID with the status of that invoice in WHMCS, the payment method, the amount, the transaction status, and the creation time with the payment time or payment deadline. Times are in Taiwan time.
- In the "Awaiting payment" list, a transaction whose payment deadline is within 24 hours is marked "Expires within 24 hours".
- ATM, convenience store code and convenience store barcode transactions with issued payment details that have not expired, on an invoice that is Unpaid, offer "Resend payment details" on each row, which e-mails the payment details of the transaction to the client of the invoice once more. The conditions, the content of the e-mail and the records are the same as for the resend of the [transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page), and "E-mail payment details after they are issued" does not need to be enabled; a sent e-mail is also recorded in the Activity Log.
- The payment details of a transaction are not sent again within 5 minutes, and this interval is shared with the resend on the admin invoice page. Resending is performed one transaction at a time, with no bulk action; after submission the page returns to the same filter and page number.
- No resend is offered in the following cases: the payment method is not active or has no keys; test mode without "Allow crediting in test mode" checked; the payment details are no longer in the transaction record. Nothing is sent when, at submission, the invoice is no longer Unpaid, the unpaid amount differs from the amount when the payment details were issued, or the client has obtained new payment details.
- The invoice ID links to the WHMCS invoice page; querying ECPay for a single order and refunds are performed on that page, see [Transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page).
- "Export filtered transactions (CSV)" exports all transactions matching the current filter, not only the current page, with the same columns as the export on the "Overview" tab, up to 10,000 rows.
- The list covers `mod_ecpay_trades`; records already deleted under [Transaction record retention](#transaction-record-retention) are not included.
- Apart from resending payment details, the tab only reads the table; it sends no requests to ECPay. The `status`, `gateway`, `days` and `page` parameters of the URL correspond to the filter and the page number; a value that is not a known one is replaced by the default.

### Monthly report

The "Monthly report" tab of the overview page summarizes credited payments, refunds and credit card funding by month, for checking against the accounting records at month end. The report period is the last 6, 12 or 24 months, 6 months by default; months follow Taiwan time and the current month runs from its first day to now.

| Section | Content | Source |
|---|---|---|
| Credited payments and refunds | The credited count and amount and the refund count and amount of each payment method in each month, with a monthly subtotal. | Credited payments come from `mod_ecpay_trades`; refunds come from the WHMCS Transactions. |
| Credit card funding | The funding days, rows, transaction amount, refund amount, fees and funded amount of each Merchant ID in each month. | The funding data obtained daily by [Credit card funding reconciliation](#credit-card-funding-reconciliation). |

- "Credited" is counted by payment time, in the New Taiwan dollar amount collected by ECPay; for a foreign currency invoice it is the converted New Taiwan dollar amount. Transactions of the public ECPay test merchants are not counted.
- "Refunds" are the WHMCS Transactions of this module's payment methods with an Amount Out above 0, counted by transaction date, in the currency of the invoice; when one month has several currencies they are listed separately. Refund transactions added manually in WHMCS are counted as well; a refund made in the ECPay merchant back office and not recorded in WHMCS is not.
- When a payment method has "Transaction record retention (months)" set, records older than that period have been deleted and the credited counts and amounts of earlier months are incomplete; a notice is shown at the top of the page. Refunds are not affected by this setting.
- "Credit card funding" accumulates from the time credit card funding reconciliation is enabled; earlier months have no data, and the section is not shown while no data has been accumulated. Months follow the funding date and fees include the transaction processing fee. The accumulated data is kept for 800 days.
- Credited payments are counted by payment time and funding by funding date, so the months do not necessarily match: a transaction paid at the end of a month and funded in the next month appears in different months.
- "Export credited payments and refunds (CSV)" has one row per month, payment method and refund currency, without subtotals; "Export credit card funding (CSV)" has one row per month and Merchant ID. Amounts carry no currency symbol.
- The tab only reads tables and sends no requests to ECPay.

#### Monthly delivery

The settings of "ECPay Overview" (Addon Modules → Configure) provide "Monthly report e-mail" (月結報表信) and "Webhook: monthly report" (Webhook：月結報表); neither is sent by default. When enabled, on the first WHMCS cron run after the "Digest delivery hour" (摘要的寄送時刻; 0 to 23, Taiwan time; the default is 8) from the 1st to the 7th of each month, the report for the previous month is sent once.

| Setting | Delivery |
|---|---|
| Monthly report e-mail (月結報表信) | Sent through the `SendAdminEmail` API to the administrators who receive system notifications. |
| Webhook: monthly report (Webhook：月結報表) | Posted to the configured Discord, Slack, Telegram and custom webhook targets; see [Webhook notifications](#webhook-notifications). |

- The content is the number and amount of credited payments and of refunds for each payment method in the previous month, with totals; when accumulated credit card funding data exists, it also lists the number of funding days and rows, the transaction amount, the refund amount, the fees and the funded amount. The figures are calculated as on the monthly report tab, where the details of each month and the exports remain available.
- The two settings are independent and either can be enabled alone; when both are enabled they are sent in the same cron run. The report for a month is sent only once: when the other setting is enabled after it has been sent, the report for that month is not sent again.
- When the cron does not run from the 1st to the 7th, or the setting is enabled after the 7th, the report for that month is not sent later.
- A failed delivery is recorded in the Activity Log and not retried for that month; for the custom webhook, [Retry on failure](#retry-on-failure) applies when it is enabled.
- The content is always in Traditional Chinese and contains no keys, buyer details or trade numbers; when credit card funding covers several Merchant IDs, each row states its Merchant ID.
- It is triggered by the `AfterCronJob` hook in `modules/addons/ecpay_overview/hooks.php`; this addon module must be activated and the WHMCS system cron must be running.

### Action permissions

The settings of both addon modules provide "Administrator Roles allowed to perform actions" (可執行操作的 Administrator Role). Once Administrator Role names are entered, only these roles may perform the actions on the pages of that module; other roles can only view. When left blank, there is no restriction; when the setting has content but no role name can be recognized (for example only commas, or a name longer than 100 characters), no role may perform actions and a notice is shown at the top of the page; the same applies when the overview module cannot read its settings. The settings of the e-invoice page are passed in by WHMCS and are not read separately.

| Module | Restricted actions |
|---|---|
| ECPay Overview | Marking events and discrepancies as handled or reopening them, sending a test message, testing the notification URL, checking outbound connections, "Resend payment details" on the [transactions](#transactions) tab, and "Query ECPay" and "Resend payment details" of the [transaction records on the admin invoice page](#transaction-records-on-the-admin-invoice-page). |
| ECPay E-Invoice | All actions on the admin page: issuing, voiding, allowances, void and reissue, resending notifications, querying, batch actions, and setting the issuing method of a client. |

- Role names are those listed under "System Settings → Administrator Roles", separated by commas and not case-sensitive, up to 20 names.
- For a role not on the list, the pages show no action buttons, and the overview page (including the "Transactions" tab and the setup wizard) and the e-invoice page show a view-only notice at the top. A request submitted directly is not performed either.
- When the list contains a name that is not an existing role, a notice is shown at the top of the page. When the list is set and the role of the current administrator cannot be determined, actions are not allowed.
- The settings of the two modules are independent. The transaction records on the admin invoice page follow the setting of the overview module; while the overview module is not activated, there is no restriction.
- This setting does not affect whether a page can be opened, viewed or exported, which is decided by the WHMCS "Access Control". Refunds from the admin area are decided by the WHMCS Administrator Role permissions and are not restricted by this setting. The comparison of the settings list is read-only and not restricted.
- Changing the settings of an addon module is controlled by the WHMCS "Configure Addon Modules" permission; an administrator with that permission can modify this list.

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
| Days to delay issuing after payment (付款後延遲開立天數) | 0 to 30; the default is 0. The number of days after payment on which automatically issued e-invoices are issued; when the invoice has been refunded or cancelled by the time the delay ends, no e-invoice is issued. Manual issuing on the admin page is not affected by this setting. |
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
| Location of the issuing method form (開立方式表單的位置) | E-invoice page (電子發票頁, default) or Account details page (帳戶資料頁). The active theme must add the template variable of the form before the account details page is selected. See [Location of the form](#location-of-the-form). |
| Donation recipients (捐贈機構) | The organisations offered when a client chooses to donate. One per line in the format `donation code\|name`; blank by default. Lines in any other format and duplicate donation codes are ignored. When blank, only the donation code field is shown. |
| Verify mobile barcodes and donation codes before issuing (開立前驗證手機條碼與捐贈碼) | "Do not verify", "Use the ECPay carrier when not found" or "Mark as Failed when not found". See [Buyer details](#buyer-details). |
| Process e-invoices automatically after refunds (退款後自動處理發票) | "Do not process automatically" (the default), "Void when possible; otherwise issue an allowance" or "Always issue an allowance". See [E-invoices after a refund](#e-invoices-after-a-refund). |
| Automatic allowance method (自動折讓的方式) | Automatic allowances after a refund use Paper allowance (the default) or Online allowance. |
| Record the e-invoice number in the invoice notes (於帳單備註記錄發票號碼) | After issuing, adds the e-invoice number to the Notes of the invoice; after the e-invoice is voided, "（已作廢）" (voided) is appended to that number. When the Notes already contain the e-invoice number, the mark is still appended on voiding after this setting is turned off. |
| Notify administrators when issuing fails (開立失敗時通知管理員) | Off by default. An e-mail is sent when an e-invoice is marked as Failed. When unchecked, it is only listed under "Failed" and recorded in the Activity Log. |
| Notify administrators when a refund cannot be processed automatically (退款後未能自動處理時通知管理員) | Off by default. An e-mail is sent when "Process e-invoices automatically after refunds" is enabled and an e-invoice cannot be voided or given an allowance automatically. When unchecked, it is only listed under "Needs attention" and recorded in the Activity Log. See [E-invoices after a refund](#e-invoices-after-a-refund). |
| Notify administrators when number ranges run low (字軌不足時通知管理員) | Off by default. An e-mail is sent when the number range stock is below the threshold, or when no number range exists for the next period at the end of a period, once per period for each case. When unchecked, only the admin page shows a notice. See [Number range stock](#number-range-stock). |
| Low number range threshold (字軌存量提醒門檻) | Optional. See [Number range stock](#number-range-stock). |
| Show e-invoices in the client area (於客戶中心顯示發票) | See [Client area](#client-area). |
| Notification URL (通知網址) | Optional. The URL used for buyer consent notifications of [online allowances](#online-allowance); the WHMCS System URL is used when blank. Enter it when WHMCS is behind a reverse proxy and the System URL differs from the public URL. |
| RelateNumber prefix (自訂編號前綴) | The prefix of the RelateNumber sent to ECPay; the default is `WH`. Set different prefixes when several WHMCS installations share one Merchant ID. |
| Administrator Roles allowed to perform actions (可執行操作的 Administrator Role) | Optional. When set, only these roles may perform the actions on the admin page; other roles can only view. See [Action permissions](#action-permissions). |

### Buyer details

The module decides the issuing method from the client profile, checking the table below from top to bottom:

| Client profile | Issuing method |
|---|---|
| Has a tax ID and an address | An e-invoice with a tax ID is issued and marked for printing (`Print=1`). The buyer name is the Company Name, or the client name when the Company Name is blank: when the First Name and the Last Name both consist of Han characters, the Last Name comes first without a space (for example "王小明"); otherwise it is the First Name, a space and the Last Name (for example "John Smith"). |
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
- An allowance on a mixed tax e-invoice requires the tax type of the allowance to be selected, and the remaining allowance amount is calculated separately for each tax type.
- The list, the detail page and the export file show the tax type of the e-invoice; for mixed tax e-invoices, the amount of each tax type is shown as well.
- The conditions for each tax type, the zero tax rate reason and the customs clearance method are determined under the Business Tax Act; confirm them with an accountant before activation.

### Amounts and items

- The e-invoice amount is the invoice Total rounded to the nearest integer, that is, the amount actually charged after applied credit (Credit) is deducted. No e-invoice is issued for an invoice with an amount of 0, for example an invoice paid in full with credit. In WHMCS 9 a payment with account credit is recorded as a transaction and a credit note (Credit Note), the invoice Total is not reduced, and the e-invoice amount includes the amount paid with account credit.
- WHMCS 9 records a late fee (Late Fee) on a debit note (Debit Note) and does not add it to the invoice Total. When the invoice has a late fee debit note with the status Closed, the e-invoice amount is the invoice Total plus the late fee, and one more item named "逾期滯納金" (late fee, quantity 1) is listed; when items are combined into a single item, the amount includes the late fee. The late fee is treated as a tax-inclusive amount, and no tax is added to it. Debit notes of other types are not included in the e-invoice amount.
- When the late fee has been written off by a credit note, only the amount not written off is included: the total of the late fee items on debit notes, minus the total of the credit note items of the late fee type (`invoice_late_fee`), with a minimum of 0. When the late fee is written off in full, the e-invoice is the same as for an invoice without a late fee. The credit note must also have the status Closed. Credit notes of other types do not affect the e-invoice amount, for example those WHMCS creates automatically for a refund and those created when the invoice is paid with account credit; when a late fee is waived with a credit note of another type, the e-invoice still includes that late fee.
- When the tax type is "Determined by WHMCS tax", the late fee is always taxable, regardless of the tax flag of the debit note item; with any other setting, the selected tax type applies.
- When a debit note or credit note of the late fee carries a separate tax amount and part of the late fee is not written off, the e-invoice is not issued and the record is marked Failed, to be handled manually after confirmation.
- An e-invoice is issued for a foreign-currency invoice only when the invoice was collected in TWD through the conversion of this module (see [Foreign-currency invoices](#foreign-currency-invoices)) and the invoice-currency amounts collected add up to the invoice Total (the Total plus the late fee when there is one). The e-invoice amount is the TWD amount actually charged, and the items are converted proportionally. Foreign-currency invoices collected by other means are not queued.
- When a foreign-currency invoice is refunded, the refunded amount is converted to TWD by the ratio of the e-invoice amount to the invoice amount and used for the notice described in [E-invoices after a refund](#e-invoices-after-a-refund).
- E-invoices are also issued for Add Funds invoices after payment.
- When items are listed individually, taxable items priced exclusive of tax are converted to tax-inclusive amounts, discounts are listed as items with negative amounts, and the rounding difference between the item total and the e-invoice amount is added to the item with the largest amount.
- Items are always combined into a single item in the following cases: the invoice has credit applied; the invoice has no item with a non-zero amount; the difference between the item total and the e-invoice amount exceeds a rounding difference; there are more than 999 items, the late fee included.
- Line breaks and control characters are removed from item names, and item names are truncated to 100 characters.

### Issuing flow

1. After an invoice is paid, the module adds a Queued record in the WHMCS `InvoicePaid` hook. No connection to ECPay is made at this point, and the payment flow is not affected.
2. Each WHMCS cron run (`AfterCronJob` hook) processes the Queued records that are due, at most 20 per run.
3. After issuing succeeds, the e-invoice number, issue time and random code are recorded.

- An invoice has only one Queued or Issued record at a time. An e-invoice can be issued for the invoice again only after the e-invoice is voided or issuing has failed.
- The RelateNumber is fixed when the record is created and reused on retries. Before a retry, the module [queries the e-invoice](https://developers.ecpay.com.tw/7923/) at ECPay by RelateNumber; when the e-invoice is already issued, it is recorded and not issued again.
- When an e-invoice is issued again for an invoice whose issuing has failed (automatically after payment, or by invoice ID on the admin page), the latest failed record of the same merchant and its RelateNumber are reused instead of creating a new record; when ECPay replies that the RelateNumber is duplicated, the e-invoice found by query is recorded and no second e-invoice is issued. When the invoice has other failed records for the same merchant, their RelateNumbers are queried first (up to 5 records): an e-invoice that is issued and not voided is recorded under that record, and when a query cannot be completed nothing is issued and the record is retried later.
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
- The allowance form carries the remaining allowance amount at the time the page was rendered; when the amount has changed (for example, the same form is submitted again after a reload), nothing is sent, which prevents a duplicate allowance.
- "Query ECPay" compares the remaining allowance amount reported by ECPay with the record of the module and notes a difference in the result.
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

The allowance form on the detail page is prefilled with the refunded amount not yet covered by an allowance, to be submitted after confirmation. For a full refund still within the voiding period, the e-invoice can be voided instead. The refunded amount is taken from the WHMCS transaction records (Transactions); records of debit notes and credit notes are not counted.

#### Automatic processing

"Process e-invoices automatically after refunds" defaults to "Do not process automatically". With another option selected, each WHMCS cron run processes e-invoices that have refund transactions and whose refunded amount is higher than the allowance amount, at most 5 per run:

| Setting | Processing |
|---|---|
| Void when possible; otherwise issue an allowance | The e-invoice is voided when the refund is in full, the e-invoice has no allowances and it is still within the voiding period; in all other cases an allowance is issued for the refunded amount not yet covered by an allowance. When ECPay does not accept the void, an allowance is issued instead. |
| Always issue an allowance | An allowance is issued for the refunded amount not yet covered by an allowance. |

- The voiding period ends at 00:00 (Taiwan time) on the 13th day of the first month of the period that follows the period of the e-invoice; for example, e-invoices of November and December are no longer voided automatically from 13 January of the following year.
- The allowance reason is "帳單退款" (invoice refund), and the item name is the "Name of the single item" setting. The allowance method follows "Automatic allowance method": after a paper allowance is issued, the allowance note must still be signed by the buyer and kept on file; an [online allowance](#online-allowance) takes effect only after the buyer consents.
- Only refunds in the WHMCS transaction records are processed. An invoice that is cancelled or deleted without a refund transaction is not processed and stays under "Needs attention".
- When the refunded amount is higher than the e-invoice amount, the e-invoice amount is the limit. Refunds of foreign-currency invoices are converted to TWD by the ratio of the e-invoice amount to the invoice-currency amount.
- A mixed tax e-invoice is processed only when the refunded amount equals the entire remaining allowance amount, with a separate allowance for the remaining amount of each tax type; for a partial refund the tax type cannot be determined, so it is not processed automatically.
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
- Allowances awaiting buyer consent are not listed in the allowance query of ECPay and are reflected only in the remaining allowance amount. When no response is received from ECPay on submission, use "Query ECPay" first to confirm that the amount matches the record of the module before deciding whether to resubmit; when the buyer later consents and the module has no record of the allowance, the module adds the record from the remaining allowance amount in the notification.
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

The e-invoice list and `{$ecpayInvoice}` are provided only to users (Users) who may view invoices: the account owner, users with the `invoices` (View & Pay Invoices) permission, and administrators logged in through Login as Owner. They are not provided in any other case or when the permission cannot be determined, and the list page shows an explanation instead. For the permissions of the issuing method form, see [Location of the form](#location-of-the-form).

### Client choice of issuing method

With "Allow clients to choose the issuing method in the client area" checked, the client area shows a form. It is on the e-invoice page (`index.php?m=ecpay_invoice`) by default and can be moved to the account details page; see [Location of the form](#location-of-the-form). The client chooses the purpose first and then fills in the fields for that purpose:

| Purpose | Content to enter |
|---|---|
| Personal: ECPay e-invoice carrier | None. |
| Personal: mobile barcode carrier | The mobile barcode. |
| Personal: citizen digital certificate carrier | The citizen digital certificate barcode. |
| Donation | An organisation from the list in "Donation recipients", or "Another organisation" with its donation code. |
| Company | The tax ID; a buyer name may also be entered (up to 60 characters). When it is blank, the Company Name is used, or the client name when the Company Name is also blank (composed as described in "Buyer details"). |

- Only the content of the chosen purpose is saved; the fields of the other purposes are ignored. No organisation is selected in advance, and nothing is saved until one is chosen.
- The HTML of the form is generated by the module and contains an inline style block and an inline script. Every field name starts with `ecpay_` and every `id` starts with `ecpay-`; the script only hides the fields of the other purposes. When JavaScript is disabled in the browser, or the content security policy of the site does not allow inline scripts, all fields are shown and the form can still be saved.
- "Donation recipients" is blank by default, and the form shows only the donation code field. The content below can be used as an example for the setting; the donation codes are those published on the website of each organisation. Check them with the Ministry of Finance or ECPay before use, and update the setting when an organisation changes its code. Saved choices do not change with the list.

  ```text
  919|創世基金會
  111|華山基金會
  590|弘道老人福利基金會
  885521|兒童福利聯盟
  8835|善牧基金會
  88432|喜憨兒基金會
  876|心路基金會
  13579|陽光基金會
  7505|聯合勸募
  ```

- The format is checked on saving, with the same rules as in [Buyer details](#buyer-details). When "Verify mobile barcodes and donation codes before issuing" is enabled, ECPay is also queried before saving to check that the mobile barcode or donation code exists, and nothing is saved when no data is found. Each client is limited to 5 queries within 10 minutes; when the limit is exceeded or ECPay cannot respond, only the format is checked.
- Once a client has saved a choice, the e-invoices of the client are issued accordingly, and the Tax ID field and the "Custom Client Fields" fields are no longer read. Clients who have not saved a choice still follow the rules in [Buyer details](#buyer-details).
- A change applies from the next e-invoice. Queued and Failed records read the choice in effect at the time they are actually issued, so a change made after the invoice is paid and before the e-invoice is issued (delayed issuing, or a retry after a failure) applies to that e-invoice; issued e-invoices are not affected and are [voided and reissued](#admin-page) by an administrator when a change is needed.
- When Company is chosen and the client profile has an address, the e-invoice is marked for printing (`Print=1`).
- When only this setting is checked and "Show e-invoices in the client area" is not, the page shows only the form; the page is still added to the Billing menu, except when the form is located on the account details page.
- Administrators can set or clear the issuing method for a client on the e-invoice admin page, which also shows the buyer type that the next e-invoice of the client will use. The admin area checks the format only and does not query ECPay. Changes are recorded in the Activity Log, and the entry contains only the client ID and the kind of issuing method. After the issuing method is cleared, the client follows the rules in [Buyer details](#buyer-details) again.
- When a client is deleted in WHMCS, the module deletes the stored issuing method of the client through the `PreDeleteClient` hook. Setting a client to Closed does not delete it. For the other data, see [Data when a client is deleted](#data-when-a-client-is-deleted).
- After the setting is unchecked, saved choices remain in the table but are no longer applied.
- The form text is shown in Traditional Chinese, Simplified Chinese, Japanese or English according to the language of the client.

### Location of the form

"Location of the issuing method form" decides the page that shows the form. It applies when "Allow clients to choose the issuing method in the client area" is checked.

| Value | Form | E-invoice page |
|---|---|---|
| E-invoice page (default) | Shown on the e-invoice page. | The e-invoice list and the form. |
| Account details page | Shown on the account details page (`clientarea.php?action=details`). | The e-invoice list and a link to the account details page. When "Show e-invoices in the client area" is not checked, the page is not added to the Billing menu. |

Before the account details page is selected, the content below must be added to `clientareadetails.tpl` of the active theme, after the `</form>` of the existing form. Without it, clients have nowhere to set the issuing method.

```smarty
{if $ecpayChoiceForm}{$ecpayChoiceForm nofilter}{/if}
```

- `{$ecpayChoiceForm}` is the HTML of the whole block: styles, heading, save result, the link back to the invoice, a separate `<form>` and the script. It is identical to the form on the e-invoice page. The content is already escaped and must be output with `nofilter`. The `id` of the block is `ecpay-choice`; themes can adjust the appearance through classes such as `.ecpay-choice-block` and `.ecpay-choice`, but cannot change the structure. When the URL fragment is `#ecpay-choice`, the script of the block scrolls the page to the block after the page has loaded; the block keeps `scroll-margin-top: 1rem`, which a theme with a fixed header can increase through the `#ecpay-choice` selector.
- The variable is provided by the `ClientAreaPageProfile` and `ClientAreaPage` hooks. It exists only when the feature is enabled, the location is the account details page, a client is logged in and the logged-in user may modify the account details.
- The form is submitted to the page of the module (`index.php?m=ecpay_invoice`), which then redirects with HTTP 303 to `clientarea.php?action=details#ecpay-choice`; the save handling of the account details page itself is not involved. The save result, and the entered content when nothing was saved, are kept in the session and shown once in the block after the redirect.
- The logged-in user (Users) is checked before saving: the account owner, users with the `profile` (Modify Master Account Profile) permission, and administrators logged in through Login as Owner may save. Nothing is saved in any other case or when the permission cannot be determined. The permission is checked for both locations; when the location is the e-invoice page, a user without the permission sees neither the form nor the saved choice, and the page shows an explanation instead.
- ECPay is not queried when the page is displayed.

### Issuing method on the invoice page

With "Allow clients to choose the issuing method in the client area" checked, the invoice page (`viewinvoice.tpl`) can use the template variable `{$ecpayInvoiceChoice}`, which holds the issuing method that the e-invoice of the invoice will use. The variable is not affected by "Show e-invoices in the client area" and is provided only when all of the following hold: the logged-in client owns the invoice, the logged-in user may view invoices (same condition as in [Client area](#client-area)), the invoice is Unpaid, and no e-invoice has been issued for the invoice.

| Field | Content |
|---|---|
| `label` | "E-invoice". |
| `text` | The current issuing method, for example "ECPay e-invoice carrier", "Mobile barcode carrier /ABC1234", "Citizen Digital Certificate carrier (ending in 1234)", "Tax ID 97025978, title: 測試股份有限公司", "Donated to 心路基金會 (876)" or "Donated, donation code 168001". |
| `url` | The URL for changing the issuing method. It points to the e-invoice page or the account details page according to the location of the form, and carries the invoice ID. |
| `action` | The link text "Change". |

```smarty
{if $ecpayInvoiceChoice}
    <p>{$ecpayInvoiceChoice.label|escape}: {$ecpayInvoiceChoice.text|escape}
    {if $ecpayInvoiceChoice.url}<a href="{$ecpayInvoiceChoice.url|escape}">{$ecpayInvoiceChoice.action|escape}</a>{/if}</p>
{/if}
```

- When the client has not saved a choice, the text is the result of the rules in [Buyer details](#buyer-details), determined in the same way as when the e-invoice is issued. When the details do not meet the issuing conditions, the text is "An e-invoice cannot be issued with the current details. Update the preference".
- The title shown with a tax ID is the name actually used on the e-invoice: the title entered by the client, the Company Name or the client name. A donation code listed in "Donation recipients" is shown with the name of the organisation. Only the last 4 characters of a citizen digital certificate barcode are shown.
- ECPay is not queried when the variable is produced. When "Verify mobile barcodes and donation codes before issuing" is enabled and the number is not found at issue time, the actual issuing method follows that setting and may differ from the text shown here.
- When the logged-in user may not modify the account details, `url` and `action` are empty strings; this applies to both locations.
- When the form is opened through this link, a "Back to invoice #ID" link is shown above the form and is kept after a successful or unsuccessful save. The invoice ID in the URL must be a positive integer and the invoice must belong to the logged-in client; otherwise the link is not shown.
- The text is shown in Traditional Chinese, Simplified Chinese, Japanese or English according to the language of the client.

## Security

### Notifications

- The CheckMacValue of every notification is verified first, with a constant-time comparison. Notifications that fail verification are not read, and nothing is written to the database.
- Notification content is parsed directly from the raw request and does not use input values processed by WHMCS; notifications with duplicate fields, an invalid format or oversized content are rejected.
- A notification must match the configured Merchant ID, and the order must have been created by the same payment method.
- The invoice ID is taken from a field that is written when the order is created and protected by the CheckMacValue; it is not derived from the trade number.
- The order form and the notifications use the same keys, and the form content is visible to the client; content that carries order-creation fields is not treated as a notification even when its CheckMacValue is correct. Field names are compared without regard to case; content with duplicate fields whose names differ only in case, or with a field value containing text of the form `&name=`, is not processed either.
- Simulated payment notifications (`SimulatePaid=1`) are not credited and mark only transactions of the same Merchant ID. Test-mode notifications are logged only and are credited only when "Allow crediting in test mode" is checked.
- The test-mode keys are public, so anyone can produce a notification with a correct CheckMacValue. With "Allow crediting in test mode" checked, a payment or payment-details notification is processed only when all of the following hold; otherwise the reply is `0|Unknown Trade` and nothing is credited, stored or mailed: the module recorded the trade number when it generated the payment form, and the invoice ID, Merchant ID and amount all match the record; the invoice is currently assigned to the payment method that received the notification; and, while the transaction has not been credited, the invoice is Unpaid. Scheduled and admin queries likewise confirm the payment method assigned to the invoice before crediting in test mode. The 10 most recent payment-form records are kept per invoice and payment method and are cleared after 30 days. An invoice that meets these conditions can still be marked Paid for the form amount by anyone holding the test keys, so on a production site a test-mode payment method must not be offered to clients and client invoices must not be assigned to it.
- When ECPay's public test merchant or test keys are entered without test mode enabled, the module treats the payment method as not configured: no payment button is shown, no notification is accepted, no query is sent and no refund is made.
- The credited amount is the amount actually received as reported by ECPay and must be an integer greater than 0.
- Each transaction is credited only once. This covers resent notifications, notifications that arrive at the same time, a payment found by a notification and a scheduled query at the same time, and notifications resent after the payment record is deleted in the admin area. While another notification is still being credited, the notification endpoint replies `0|Processing` and ECPay resends the notification; the resent notification receives `1|OK`.
- Payment details and extra payment information are format-checked before they are stored and fully escaped when displayed. Extra payment information keeps only fields such as the last four card digits and the authorization code; the first six card digits are not stored.
- For notifications that fail verification, only a few fields are logged, and only letters and digits are kept; requests whose CheckMacValue has an invalid format are not logged. At most 60 entries per hour are logged for each payment method; once the limit is reached nothing more is logged within that hour, and the response is unchanged. In test mode, notifications that pass CheckMacValue verification are logged in the same way and counted separately, with the same limit.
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
- The download URL of the credit card funding reconciliation file is likewise fixed in the code, with the same connection conditions as the reconciliation file; its content is used only for totals, comparison, records and alerts, and is processed in the same way before it is written.

### Admin overview page and e-invoices

- The pages of both addon modules are restricted to the permitted administrator roles by the WHMCS "Access Control" setting, and the content is fully escaped before output.
- Actions on the e-invoice admin page are always sent by POST and carry a verification token that is calculated with the e-invoice keys and bound to the administrator session; nothing runs when verification fails. The forms also carry the WHMCS form token.
- Actions on the overview page (marking events and discrepancies, sending a test message, testing the notification URLs, resending payment details on the transactions tab) are likewise sent by POST and carry a verification token bound to the administrator session together with the WHMCS form token; the token is calculated with a random key stored in `mod_ecpay_state`, and the key is never output to the page. When the session cannot be obtained, no buttons are shown and nothing runs. The event name is validated before use; the test message has fixed content and contains no text from the submitted form.
- The hosts of the e-invoice API are fixed in code; only HTTPS is used, with certificate verification, and responses must be decryptable with the e-invoice HashKey and HashIV.
- When an invoice is paid, only a Queued record is added; no connection to ECPay is made during the payment flow.
- The e-invoice record table does not store the name, address or e-mail address of the buyer; only the buyer type and the tax ID or donation code are recorded.
- The CheckMacValue of an online allowance consent notification is verified first (MD5 according to the ECPay specification), with a constant-time comparison; notifications that fail verification are not read. A notification acts only on an e-invoice that was issued under the currently configured Merchant ID and has a matching e-invoice number: it updates a recorded allowance to Issued, or adds an allowance that the module has no record of; it does not change the amounts of the e-invoice or of existing allowances.
- A print URL is shown only when it is an HTTPS URL under the `ecpay.com.tw` domain, and it opens in a new tab.
- Export is a read-only GET request limited to administrators who can use the addon module; the export file contains no keys or random codes and guards against spreadsheet formula injection.
- The e-invoice list in the client area and the template variable on the invoice page provide only the e-invoices of the logged-in client.
- The issuing method form in the client area is sent by POST and carries a verification token bound to the client ID and the session; nothing is saved when verification fails. The record saved always belongs to the logged-in client, and the form does not accept a client ID. The content is format-checked before saving and fully escaped on output. When the form is located on the account details page, the module also confirms that the logged-in user may modify the account details; the redirect URL is built by the module and is not taken from the request, and the invoice ID it carries must belong to the logged-in client.
- The queries the form sends to ECPay are limited per client, so that ECPay does not suspend service because of too many requests.
- Automatic processing after refunds is run only by the WHMCS cron, and a record is locked while it is processed; when the result is unknown after the request is sent, it is not retried, which prevents a duplicate allowance.
- The Dashboard widget outputs only statistics and times, without keys, buyer details or trade numbers.
- The form for setting the issuing method of a client in the admin area is sent by POST and carries a verification token bound to the administrator session; the Activity Log does not record barcodes, donation codes or tax IDs.
- The daily digest e-mail contains only statistics, event names, trade numbers or invoice IDs, and times, without keys, buyer details or payment details.
- The webhook URL accepts only the Discord and Slack Incoming Webhook formats: `https://` in lower case, fixed host names and path formats, and no credentials, other ports or other query parameters. Redirects are not followed, so the URL cannot be used to connect to other hosts. The content posted is plain text; Markdown characters in Discord messages are escaped and mentions (`allowed_mentions`) and link previews are disabled, and `&`, `<` and `>` in Slack messages are sent as character references.
- The custom webhook URL accepts only domain-name URLs starting with lowercase `https://`, without IP addresses, credentials or other ports; redirects are not followed, and the response body is neither used nor stored. The signature is calculated with HMAC-SHA256, and the signing secret does not appear on pages, in records, in the settings list or in the diagnostic report; request headers are validated before sending and contain no line breaks.
- The notification URL test sends requests only to the notification endpoints of the module itself: the URL is built from the WHMCS System URL or the "Notification URL" of the payment method and a fixed endpoint path, uses HTTPS only, and redirects are not followed. The request contains no keys or transaction data; the response of the endpoint is shown only when it matches a fixed format, and any other content is neither shown nor stored.
- The host of Telegram notifications is fixed to `api.telegram.org`, and the format of the Bot Token and the Chat ID is checked before use; messages are plain text without `parse_mode`, with link previews disabled. The Bot Token does not appear on pages or in records.
- The cron heartbeat URL accepts only a URL that starts with `https://` in lower case and uses a domain name; IP addresses, credentials and other ports are not accepted. The request is a GET without a body, redirects are not followed, and the response body is neither used nor stored.
- The diagnostic report outputs only versions, switch states, times and counts, and contains no Merchant ID, keys, URLs, IP addresses, trade numbers, paths or client data; the page is a read-only GET request and its content is escaped before output.
- Apart from the outbound connection check in step 1 and the notification URL test in step 4, the setup wizard is a read-only GET page and changes no settings; the page does not show Merchant IDs, keys, the Webhook URL, the heartbeat URL or full file paths, and the step parameter accepts only integers from 1 to 7.
- The targets of the outbound connection check are fixed to the ECPay hosts, determined by the environment of the payment methods and the enabled features; no URL from the submitted form is accepted. The request is a HEAD request without data, verifies the certificate and does not follow redirects.
- Payment notifications and expiry notices are produced by the cron from the transaction records and accept no external input. A payment notification contains no client data, Merchant ID or keys; an expiry notice is always addressed to the client of the invoice and does not contain the expired payment details.
- Transaction search is submitted by GET; input is limited to letters and digits, up to 20 characters, and no query is run otherwise; the query uses bound parameters and the results are escaped before output.
- The queries of the transactions and monthly report tabs are read-only GET requests. The filter accepts only fixed options and the payment method must be a module name of this module; any other value is replaced by the default. Queries use bound parameters and the results are escaped before output.
- Resending payment details on the transactions tab accepts only the MerchantTradeNo; the recipient is always the client of the invoice and the content of the e-mail comes from the transaction record, with no text from the submitted form. The conditions are evaluated again on the server at submission, regardless of whether the page showed the button.
- The monthly report e-mail and its webhook message contain only statistics and amounts, without keys, buyer details or trade numbers; when credit card funding covers several Merchant IDs, the Merchant IDs are included.
- Action permissions are checked on the server: for a role not on the list, the buttons are not shown, a submitted request is rejected before it is performed, and the resend form on the transactions tab and the query and resend links on the admin invoice page are not generated. The role is obtained from the administrator's login session through `tbladmins` and `tbladminroles`; nothing in the request is used.
- A custom webhook notification awaiting retry holds only its subject and text, the same content as the alert e-mail, without keys, URLs or signatures; the signature is calculated again on each retry.
- The settings list contains no Merchant ID, keys or merchant check code; password fields, URLs, IP addresses and notification recipients are listed only as filled in or not. A pasted list is treated as untrusted content: its length, the number of modules and settings and the length of each value are limited, lines that do not match the format are discarded, and values are escaped before display; the comparison writes nothing to the database and does not log the pasted content.
- The query URL of the new version notice is fixed in the code. Only the version number is taken from the response and its format (`x.y.z`) is checked; a response in any other format is not used. The link in the notice is built from that version number and always points to the release page of this module.

### Other

- The HashKey and HashIV never appear on pages, in e-mails or in logs.
- The content of the payment details e-mail is composed by the module, and the payment details are fully escaped; the invoice link uses only the WHMCS System URL.
- The barcode image endpoint accepts only GET and HEAD, does not read transaction data and does not use the ECPay keys. It responds with 404 when the signature does not match, the payment deadline has passed or a parameter is malformed. The barcode content is limited to characters that Code 39 can encode, with a maximum of 20 characters.
- Program files other than the notification endpoints and the barcode image endpoint cannot be executed directly by URL.

Requests that fail verification but resemble a notification leave entries in the Gateway Log, which helps in tracing problems such as incorrectly set keys; at most 60 entries per hour are kept for each payment method, and further requests are answered as usual without being logged; notifications in test mode are counted separately, with the same limit. To guard further against large numbers of requests, set a rate limit on the notification paths in the WAF or CDN.

## Limitations

- ECPay collects payments in New Taiwan dollars (TWD) only. Invoices in other currencies require the WHMCS "Convert To For Processing" setting; without it, no payment button is shown. See [Foreign-currency invoices](#foreign-currency-invoices).
- Refunds from the admin area support only credit card and credit card installment transactions, and transactions paid by card through ECPay PAY or All payment methods.
- When ATM, convenience store or cardless installments is chosen in ECPay PAY, the payment details and the application progress are shown only in the app and not on the WHMCS invoice page.
- WebATM requires a computer and a chip card reader and does not support phones.
- The e-invoice module supports only general tax e-invoices of the B2C e-invoice API. Special tax, EasyCard and iPASS carriers, and the B2B e-invoice API (exchange and storage modes) are not supported. "Determined by WHMCS tax" applies only to invoices with a tax rate of 5%; second-level tax rates (Level 2) and compound tax are not supported. Delayed issuing is handled by the Queued records of the module; ECPay's delayed issuing API is not used.
- Automatic voiding or allowances after a refund must be enabled separately and apply only to invoices with refund transactions. Cancelled or deleted invoices, partial refunds of mixed tax e-invoices, and all cases in which automatic processing is not enabled are only listed as Needs attention.
- E-invoices with a tax ID cannot be stored in a mobile barcode carrier or a citizen digital certificate carrier; with an address they are marked for printing, and otherwise they are stored in the ECPay e-invoice carrier.
- ECPay in-page payment 2.0, recurring credit card payments and card binding are not supported. Recurring charges are handled by the billing cycles of WHMCS.
- The built-in browsers of apps such as LINE and Facebook may be unable to complete a payment. This is a limitation of the ECPay payment page; open the page in the browser of the phone instead.
- ECPay blocks parameters that contain system command keywords (see the [integration notes](https://developers.ecpay.com.tw/2858/)). The module removes symbols from the item name; when orders cannot be created in the production environment for this reason, adjust the "Item name" setting.
- Convenience store barcodes are drawn on the invoice page in Code 39 and should be printed and paid at the counter; a phone screen cannot always be read by the scanner. The same applies to barcodes converted from convenience store codes. The barcode images in the e-mail have the same content and are displayed only when the mail client loads external images.
- The All payment methods module does not allow the payment deadline, installment periods or amount range to be set individually, and convenience store codes issued through it cannot be converted to barcodes.
- Webhook notifications support Discord and Slack Incoming Webhooks, Telegram bots and the JSON [custom webhook](#custom-webhook). The content format of the custom webhook is fixed, without custom fields or templates. Failed posts to Discord, Slack and Telegram are not retried; [Retry on failure](#retry-on-failure) of the custom webhook must be enabled separately, may deliver the same notification more than once, and does not guarantee delivery.
- In the [monthly report](#monthly-report), credited payments come from the transaction records of the module, refunds from the WHMCS Transactions and funding from credit card funding reconciliation; the three are calculated on different bases and are not reconciled against each other. The report does not include the funding and fees of ATM, convenience store and other payment methods.
- The [monthly delivery](#monthly-delivery) of the monthly report runs only from the 1st to the 7th of each month; a missed report is not sent later and a failed delivery is not retried. The content of the report cannot be customized.
- `[schema]` in the diagnostic report compares only the names of columns and indexes and cannot detect differences in type or length.
- [Action permissions](#action-permissions) restrict only the actions on the module pages, not viewing or exporting the pages, nor the built-in WHMCS refund.
- The [notification URL test](#notification-url-test) connects from the server to itself and cannot verify whether connections from ECPay are blocked by a firewall, WAF or CDN.
- The [outbound connection check](#outbound-connection-check) only confirms that the server can connect to the ECPay hosts; it does not verify the keys, the API responses or the connection from ECPay back to the notification URLs.
- [Payment notifications](#payment-notification) are posted when the cron runs, not in real time; at most 10 are posted per run, and payments credited during a cron outage of more than 24 hours are not posted. Payments added manually in the WHMCS admin area are not posted.
- [Expiry notices](#expiry-notice) cover only transactions with issued payment details; clients who open the invoice page without obtaining payment details, or who do not complete a credit card or other payment, are not notified.
- The notice of a stalled cron is shown only on admin pages. The module cannot send a notification while the cron is stalled; a heartbeat URL and an external monitoring service are required for that.
- Credit card funding reconciliation applies only to credit card transactions in the production environment and does not cover the funding of other payment methods such as ATM and convenience stores.

## Verification scope

Automated tests cover a range of cases for the CheckMacValue, notification handling, prevention of duplicate crediting, scheduled query, refunds, transaction information in the admin area, the payment details e-mail, convenience store barcodes, the payment deadline reminder, the expiry notice, payment notifications, the outbound connection check, administrator alerts, transaction records on the admin invoice page, daily reconciliation, key verification, resending of payment details, transaction record retention and the text of each language. The order content of the twelve payment methods and of All payment methods, and options such as UnionPay, bonus point redemption, stored card, bank, convenience store and hidden payment methods, were sent to the ECPay test environment and confirmed to be accepted; order queries, credit card transaction detail queries, convenience store barcode queries and reconciliation file downloads were also verified against actual responses from the ECPay test environment.

The admin overview page, and e-invoice encryption, tax ID checks, buyer details, amounts and items, issuing and retries, voiding, allowances, synchronization, admin pages and hooks, are likewise covered by automated tests. E-invoice issuing (ECPay carrier, tax ID with printing, donation, mobile barcode, tax-exempt, conversion of tax-exclusive pricing, discount items), queries, paper allowances, allowance queries, voiding of allowances and voiding of e-invoices were run with the code of the module in the ECPay e-invoice test environment.

Printing, resending of notices, void and reissue, online allowances and consent notifications, number range stock, mobile barcode and donation code verification, delayed issuing, notices after refunds, CSV export and the client area pages are likewise covered by automated tests; the CheckMacValue of consent notifications was checked against the example in the ECPay documentation. Of these, number range queries, mobile barcode and donation code verification, e-invoice printing, sending of notices, online allowances, cancellation of online allowances and void and reissue were run in the ECPay e-invoice test environment.

Converted collection, crediting, scheduled query and refunds for foreign-currency invoices, and tax type determination, mixed tax allowances and e-invoices for foreign-currency invoices, are likewise covered by automated tests. Issuing of zero-rated, tax-exempt and mixed tax (taxable with zero-rated, taxable with tax-exempt) e-invoices, paper allowances by tax type, online allowances, voiding of allowances and voiding of e-invoices, and void and reissue of tax-exempt e-invoices, were run in the ECPay e-invoice test environment.

The citizen digital certificate carrier, the issuing method form in the client area (including the location of the form, submission from and redirect to the account details page, user permissions, the issuing method shown on the invoice page and the link back to the invoice), automatic voiding and allowances after refunds, batch actions on the e-invoice list and the Dashboard widget are likewise covered by automated tests. Of these, issuing and querying of e-invoices with a citizen digital certificate carrier, issuing with the tax ID and buyer name chosen by the client, automatic voiding after a full refund and automatic paper allowances after a partial refund were run in the ECPay e-invoice test environment.

Switching of the admin language, completeness of the English text map (every piece of admin text has an English counterpart with matching format parameters), the content of the English screens, the conversion of stored notes on English screens, and the fact that content written to tables, logs and alert e-mails is not affected by the admin language, are likewise covered by automated tests.

The names of the payment banks, the barcode images in the e-mail (PNG format and bar layout, signature and expiry of the image URL, responses of the image endpoint), the admin language when settings are stored in encrypted form, and the fact that the settings of payment methods that are not activated are not read, are likewise covered by automated tests. The barcode images were additionally read with an independent imaging library and decoded; the content matches the original numbers.

The module was also installed on a WHMCS 9.1.3 site in production use (PHP 8.4, MariaDB 11.8.9, LiteSpeed, behind a CDN and a WAF) with credit card (one-time), ATM, convenience store code and convenience store barcode activated, and exercised there. Except for the first item, everything was done in test mode against the ECPay test environment:

- Credit card (one-time) in the ECPay production environment: one actual payment. The invoice was credited automatically, and only once, after the ECPay payment notification arrived; the recorded fee, merchant trade number and ECPay trade number, the payment confirmation e-mail and "Webhook: payment received" were all correct.
- Credit card: payment and crediting, crediting by the scheduled query when the notification does not arrive, no second credit plus an administrator alert when the invoice was already paid manually, a same-day full refund (abandon), a partial refund after settlement (refund), and how WHMCS records the proportionally reversed fee.
- ATM, convenience store code and convenience store barcode: issuing of payment details and the corresponding notification, the payment details and the bank name on the invoice page, the payment details e-mail and resending it, the barcode display for convenience store codes, and the expiry notice. Crediting of an ATM payment was confirmed with a simulated notification signed with the test keys, not with a notification sent by ECPay.
- The barcode images of the convenience store barcode e-mail: display in Gmail on the web and on a mobile device (the images are retrieved by the image proxy of the mail service through a CDN and a WAF), reading with a scanner after printing, and the invoice link kept in the plain-text version.
- Notification checks: notifications with no matching transaction record, with a different amount, or for an invoice that does not specify the payment method are not credited.
- Payment methods without refunds: for an ATM transaction, selecting "Refund through Gateway" in WHMCS reports a failed refund, the invoice stays Paid and the reason is recorded in the Gateway Log.
- Admin area: the settings page and the environment check, the transaction records on the admin invoice page, the transaction information in the Transactions List, the tabs of the overview page, the Dashboard widget, the setup wizard, the notification URL test, the outbound connection check (hosts of the ECPay test environment), transaction search, the transactions and monthly report tabs, CSV export, the settings list, the diagnostic report, action permissions, marking of events as handled, the "Payment not credited; manual confirmation required" alert, the daily digest, the monthly report e-mail (run directly on the server at a given time), and Discord webhook notifications and test messages.
- Admin language: the screens after a payment method and both addon modules are switched to English on a site that stores settings in encrypted form; payment methods that are not activated do not cause WHMCS to write to the Activity Log when the Payment Gateways page is opened.
- E-invoices (ECPay e-invoice test environment): manual issuing and issuing by the cron after payment, ECPay carrier, mobile barcode, citizen digital certificate, donation, tax ID and buyer name, queries, voiding, paper allowances and voiding of allowances, sending and cancelling of online allowances, void and reissue, batch actions, number range stock, printing, the notice after a refund, recording of the e-invoice number in the invoice Notes, the issuing failure alert, and the data handling when a client is deleted.
- Client area: the e-invoice list, the issuing method form (both locations, the e-invoice page and the account details page; saving each purpose; field checks; the list after the "Donation recipients" setting is changed; saving with scripts disabled; the redirect and scrolling after submission), the issuing method shown on the invoice page and the link back to the invoice, and the admin page for setting the issuing method of a client. The browser was Chrome on Windows and the theme was a custom theme.

Webhook notifications (URL validation, the Discord and Slack message formats, each setting, the hourly limit), the new version notice, credit card funding reconciliation (parsing, totals, comparison and scheduling), the invoice notes after an e-invoice is voided, and the data handling when a client is deleted are likewise covered by the automated tests; webhook posts and the download of the funding reconciliation file are verified with test doubles. The connection used to query GitHub has been run against another public repository.

Telegram notifications (validation of the token and the Chat ID, the message format, interpretation of the response), the recording of cron runs and the stall notice, the heartbeat (URL validation, interval, recording of the result) and the diagnostic report (the content of each section and the absence of secrets) are likewise covered by the automated tests; Telegram and heartbeat requests are verified with test doubles and no request was sent to the actual services.

Actions on the overview page (the verification token, marking events and discrepancies as handled and reopening them, the results and the interval limit of the test message), the settings list (the content of the list and the checks that it contains no secrets, the parsing and limits of pasted content, and the comparison results) and the download registration of funding reconciliation are likewise covered by the automated tests; the test message is verified with test doubles and no request was sent to the actual services. The download registration, the registration of discrepancies and marking as handled were also run concurrently from multiple processes on the MariaDB and MySQL versions listed below.

The setup wizard (the check results of each step, the assessment of the notification URL, the grouping of key verification results and the checks that it contains no secrets) and transaction search (lookups by the three kinds of number, input checks and the result limit) are likewise covered by the automated tests; the key verification of the wizard is verified with stored results and test doubles, and no request was sent to ECPay.

The notification URL test (the classification of each kind of response, the handling of a host that cannot be reached, the time limit, the stored result, the interval limit and the display in the wizard), the custom webhook (the checks of the URL and the signing secret, the request content, the signature, and use together with other destinations) and the tabs of the admin pages (selecting a tab, returning to the same tab after a form is sent) are likewise covered by the automated tests; the requests of both features are verified with test doubles, and none was sent to a real host. The layout of the admin pages was also reviewed locally on preview pages rendered with the style sheet of the WHMCS 9.1.3 admin theme (Blend).

The transactions tab (filtering and ordering of each status, payment method and period, paging, parameter checks, export), the monthly report (month boundaries, credited payments by payment method, refund currencies, accumulated funding, export), retry on failure of the custom webhook (queuing, intervals, the retry limit, the number per cron run, the queue limit, reuse of the content) and action permissions (parsing of role names, the buttons and requests of each page, handling when the role cannot be determined) are likewise covered by the automated tests; retries are verified with test doubles and no request was sent to an actual receiver. In the automated tests the administrator role is read from test versions of `tbladmins` and `tbladminroles` and refunds from a test version of `tblaccounts`.

Resending payment details on the transactions tab (the conditions for showing the button, the verification token, the sending conditions, the interval shared with the admin invoice page, action permissions), the monthly delivery of the monthly report (the delivery period and hour, sending the report for a month only once, the separate switches of the two settings, handling of failed deliveries, the content), `[schema]` in the diagnostic report (the output for missing tables, columns and indexes and for a different collation) and the permission notice of the setup wizard are likewise covered by the automated tests. Webhook delivery of the monthly report is verified with test doubles and no request was sent to an actual receiver; the index and collation checks of `[schema]` run on MariaDB and MySQL test instances.

All PHP files under `modules` and `includes` are also analysed statically with PHPStan 2.4.1 (level 5, PHP 8.1 syntax), with 0 findings; the WHMCS classes and functions are replaced by the definitions in `.github/phpstan/whmcs.php`, which are written from the WHMCS documentation and have not been compared with the actual WHMCS code.

The automated tests run on SQLite and were run once each on PHP 8.1, 8.2, 8.3, 8.4, 8.5 and 8.6. The same test suite was also run on MariaDB 10.11.20, 11.4.14 and 11.8.9 and on MySQL 8.0.46, 8.4.13, 9.7.4 and 26.10.0 (without emulated prepared statements; MariaDB 11.4.14 and 11.8.9 with default, strict and empty `sql_mode`, and 11.8.9 also with the server default collation `utf8mb4_uca1400_ai_ci`; MySQL 8.4.13 with default and strict `sql_mode` and with the server default collation `utf8mb4_0900_ai_ci`, the other MySQL versions with default settings); table creation, the addition of columns to tables of earlier versions, and all queries passed. Simultaneous requests were also run on each of these MariaDB and MySQL versions with multiple processes and multiple servers: for the crediting of a payment, the payment details e-mail, the deadline reminder, the refund lock and the issuing of an e-invoice, only one party obtains the right to process each record; payment notifications that arrive at the same time are credited only once; and no error occurs when multiple processes create the tables for the first time at the same moment. Behavior on PHP versions below 8.1 was checked on PHP 7.2, 7.3, 7.4 and 8.0: the settings page shows only the version requirement, the invoice page outputs no payment form, the notification endpoints reply `0|Unsupported PHP Version`, and the hooks and addon modules load no other code.

The following items are not yet fully verified in an actual environment; confirm them on a test site before production use:

- Actual payments by ATM, convenience store code and convenience store barcode, and the payment notifications sent by ECPay. The three methods were confirmed only up to the issuing of payment details; crediting of an ATM payment was confirmed with a simulated notification, and crediting of convenience store code and barcode payments was not tested.
- Refunds in the ECPay production environment. Refunds were run only in the ECPay test environment, with the credit card transaction details in the "authorized" (abandon) and "pending settlement" (refund) states; refunds in the "settled" state, the representation of refund records and the reconfirmation after an unknown result were not tested. The fee actually returned by ECPay on a refund has not been confirmed either.
- Actual payments and notification content of credit card installments, WebATM, Apple Pay, TWQR, WeChat Pay, e-payment, ECPay PAY, cardless installments and All payment methods, including the notifications when payment details are issued or cardless installments are applied for through All payment methods.
- Refunds of ECPay PAY transactions from the admin area.
- Notification content (amount, payment method) and refunds after flexible installments are selected on the ECPay payment page.
- Actual payments, notification content and refunds of UnionPay, bonus point redemption and stored card. The payment page of the ECPay test environment no longer lists UnionPay when "Hide UnionPay" is selected; how stored cards are presented on the payment page is not yet confirmed.
- The issued payment details and the notification content after a bank, or a convenience store other than FamilyMart, is specified. The ECPay test environment accepted the orders and skipped the payment method selection page.
- The extra payment information fields in the payment notifications of payment methods other than credit card. The module parses them according to the ECPay documentation; this is not yet confirmed with actual notifications.
- The scanning result at the convenience store counter for convenience store barcodes and for barcodes converted from convenience store codes, and the barcode query in the production environment.
- The actual result of selecting "Refund through Gateway" in WHMCS for the payment methods without refunds other than ATM.
- The actual behavior of WHMCS "Convert To For Processing": the amount and currency passed to the gateway module, the currency of the credited amount, the amount and currency passed for refunds from the admin area, and how the rates under Currencies are expressed. The foreign-currency invoice flow of the module is verified only by automated tests.
- Daily reconciliation in an actual WHMCS cron run, and the reconciliation file in the production environment: the download after the server IP is added, the file size and column content, and whether simulated payment transactions are listed in the file. Download and comparison were confirmed in the ECPay test environment.
- The actual responses of credit card funding reconciliation in the ECPay production environment: the column names and format of the file, whether the order number is the merchant trade number or the ECPay trade number, how refund rows are represented, the responses when there is no data or an error occurs, and when each funding date becomes available around holidays and consecutive holidays. The ECPay stage environment does not provide this file.
- The result of the download registration of funding reconciliation when WHMCS cron runs actually overlap.
- The accumulated credit card funding in the monthly report. The data comes from credit card funding reconciliation, which has not been verified in the ECPay production environment.
- The actual delivery result of the payment deadline reminder e-mail in WHMCS.
- The actual delivery result in WHMCS of administrator alerts other than "Payment not credited; manual confirmation required" (crediting failed, refund result unknown, e-mail not sent, reconciliation results).
- The result of the outbound connection check against the hosts of the ECPay production environment, and the display when the server firewall blocks them.
- The actual execution of key verification on the WHMCS settings page, and the replies of the production environment to incorrect keys and an incorrect Merchant ID. The reply content was confirmed in the ECPay test environment.
- The effect of the delayed reply on the ECPay notification time limit when none of the notification destinations responds.
- The actual delivery of webhook posts to Slack and Telegram and how the messages are displayed, including "Send test message". The message formats are written from the documentation of both services and verified only with test doubles.
- The actual delivery of the custom webhook to a real receiver and its retry on failure, and signature verification by a receiver that follows the description.
- Posting of "Webhook: monthly report" to an actual receiver, and the time the monthly delivery runs in an actual cron.
- The actual delivery of the cron heartbeat to a monitoring service, and whether the `AfterCronJob` hook is triggered on every run of the WHMCS cron.
- The actual query result of the new version notice for the repository of this module. Until the repository is public and a Release is created, the query finds no release.
- E-invoices in the ECPay production environment: number ranges, the various error codes, negative items, e-invoices marked for printing, and the e-invoice and allowance notices sent by ECPay. E-invoices were run only in the ECPay e-invoice test environment.
- Mobile barcode and donation code verification results in the ECPay production environment, including the queries sent before the form is saved. The test environment replies that any content exists; the not-found case is verified only by automated tests.
- Validation of citizen digital certificate barcodes in the ECPay production environment. The test environment accepts any barcode with a valid format.
- Zero-rated and mixed tax e-invoices in the ECPay production environment: the outcome of the mixed tax application, handling when the zero tax rate reason is not specified, and the result of the upload to the Ministry of Finance. The test environment still accepts issuing when no zero tax rate reason is specified.
- The results of "Determined by WHMCS tax" under the various tax settings of WHMCS (tax-inclusive pricing, Tax Exempt, Taxed set per product, Level 2 tax rates).
- The actual triggering of automatic processing after refunds in WHMCS: how each refund method (Refund in the admin area, manually added transactions, refund to Credit) is recorded in `tblaccounts`, and execution in the WHMCS cron.
- Whether the voiding period used for automatic voiding matches the period actually allowed by the Ministry of Finance. The module uses the 13th of the following period as the cutoff; when ECPay does not accept the void, an allowance is issued instead.
- Triggering of the e-invoice `InvoicePaid` hook when an invoice is credited by a gateway notification, by applied credit or by Mass Payment. A payment added manually in the admin area was confirmed.
- The buyer consent flow of online allowances and the consent notification actually sent by ECPay. The ECPay test environment sends no consent notices, and the handling of the notification is verified only by automated tests based on the documentation; how the allowance appears in the allowance query of ECPay after the buyer consents is also not confirmed.
- The URL of the ECPay print page in the production environment and the layout of each print format.
- The point in time at which voiding or an online allowance becomes possible after void and reissue. The test environment replies after void and reissue that the upload status must be updated first.
- The various reply codes when the cancellation of an online allowance is rejected. The test environment replies `5070250` when a cancelled allowance is cancelled again; the module does not decide by code and confirms through the allowance query and the remaining allowance amount instead.
- For client accounts with several users (Users), the range of e-invoices each user can see in the client area.
- Actual use of the issuing method form by a user (Users) who is not the owner and is logged in through a browser. The permission check was confirmed by loading WHMCS on the server and calling the module directly.
- The layout of the issuing method form, the e-invoice list page and the Billing menu item in the client area under other themes. The form block uses dark text on a white background and does not follow the colours of the theme.
- The client area pages in browsers other than Chrome, including scrolling after submission on the account details page.
- Display of the barcode images in the e-mail in mail clients other than Gmail (for example Outlook).
- Data caching and refresh of the Dashboard widget.
- The result of "Access Control" of both addon modules with several administrator roles.
- The layout of the admin pages under admin themes other than Blend.
- Matching of action permissions against role names that contain characters other than letters and digits.
- The currency of refunds in the monthly report when the invoice has been deleted, and how refund methods such as refund to Credit are recorded.
- The result of `[schema]` in the diagnostic report for tables upgraded from earlier versions.
- Reading of the language setting when the overview addon module is deactivated. When it cannot be read, the deactivation message is in Traditional Chinese.
- The Simplified Chinese, Japanese and English text, including the English admin text and this document, has not been proofread by native speakers. Confirm on a test site whether the names of the built-in WHMCS language files match the table under Client-facing languages.
- PHP 7.1 and earlier, and PHP 8.7 and later.
- MySQL and MariaDB versions other than those listed above. The automated tests use SQLite, MariaDB (10.11.20, 11.4.14, 11.8.9) and MySQL (8.0.46, 8.4.13, 9.7.4, 26.10.0).

## Database tables

`mod_ecpay_trades` records the orders, issued payment details and payments created by the module. Its columns include the trade number, invoice ID, payment method, amount, payment details and deadline, status, next query time, extra payment information, sending times of the payment details e-mail and the reminder e-mail, payment time, simulated payment flag, invoice-currency amount of foreign-currency invoices, cached convenience store barcode, and refund requests with an unknown result.

`mod_ecpay_state` records events and whether their alert e-mails were sent or they were posted to the webhook, reported discrepancies, the sending date of the daily digest e-mail, the progress of daily reconciliation and cleanup, key verification results, the time payment details were resent, the time of the last notification received for each payment method, and the most recently queried number range stock. The content consists only of event names, trade numbers, statuses and times and is kept for 60 days. It also records the times of webhook posts (kept for 1 day), the progress and latest totals of credit card funding reconciliation, the time and result of the new version query, and the time of the last cron run and the heartbeat result. Events and discrepancies marked as handled (kept for 60 days), the download registrations of funding reconciliation (kept for 1 day), the key of the verification token for the overview page actions and the time of the last test message are also recorded in this table, together with the progress of payment notifications and expiry notices and the trade numbers already notified (kept for 3 and 7 days respectively) and the host count and result of the latest outbound connection check, as are the custom webhook notifications awaiting retry (subject and text, kept for up to 3 days), the monthly totals of credit card funding (kept for 800 days) and the delivery records of the monthly report (kept for 100 days).

E-invoices use two more tables, which are created when the addon module is activated and kept when it is deactivated:

- `mod_ecpay_invoices`: for each e-invoice, the invoice ID, RelateNumber, Merchant ID, status, amount, tax type, taxable amount of mixed tax e-invoices, invoice-currency amount of foreign-currency invoices, buyer type, e-invoice number, issue time, random code, note, retry time, and the time of automatic processing after a refund together with the refunded amount at that time.
- `mod_ecpay_invoice_allowances`: for each allowance, the allowance number, amount, tax type, reason and status (Issued, Voided, Awaiting buyer consent, Cancelled, Expired without consent).

After "Allow clients to choose the issuing method in the client area" is enabled and a client saves a choice or an administrator sets one in the admin area, `mod_ecpay_invoice_choices` is created as well: one row per client, recording the issuing method, the corresponding mobile barcode, citizen digital certificate barcode, donation code or tax ID, the buyer name, the update time, and the number of queries sent to ECPay. Mobile barcodes and citizen digital certificate barcodes are personal data; manage database backups and access permissions in the same way as for client data. When a client is deleted in WHMCS, the record of that client is deleted as well.

When upgrading from an earlier version, the module adds new columns automatically when the admin page is opened or the WHMCS cron runs.

E-invoice records are not affected by "Transaction record retention (months)" and are never deleted automatically by the module.

### Data when a client is deleted

When a client is deleted in WHMCS (the `PreDeleteClient` hook), the module handles the data of that client as follows. Setting a client to Closed does not trigger this.

| Data | Handling |
|---|---|
| `mod_ecpay_trades` | The payment details (virtual account, convenience store code), extra payment information (last four card digits, authorization code and similar fields) and cached convenience store barcode of the transactions of that client's invoices are cleared. Trade numbers, amounts, statuses and times are kept. |
| `mod_ecpay_invoices` | The buyer column (buyer type with tax ID or donation code) is cleared; records not yet issued are marked as Failed and are no longer issued. The numbers, amounts and statuses of issued e-invoices are kept. |
| `mod_ecpay_invoice_choices` | The record of that client is deleted. |

- The number of records handled is written to the Activity Log, without their content.
- Issued e-invoices remain at ECPay; the module does not void e-invoices because a client is deleted.
- `mod_ecpay_trades` is handled by `includes/hooks/ecpay.php` and the rest by `hooks.php` of the e-invoice addon module, which must be uploaded and activated respectively.

### Transaction record retention

The settings of the payment method provide "Transaction record retention (months)". When set, the WHMCS cron each day deletes the records in `mod_ecpay_trades` whose creation time and last update time are both older than this number of months: credited transactions, and uncredited transactions past their payment deadline. Leave blank to keep records indefinitely.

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
