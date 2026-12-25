<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 客戶端顯示文字：繁體中文、簡體中文、日文與英文。其他語系顯示英文。
 */
final class Lang
{
    private const TEXT = [
        'zh' => [
            'not_configured' => '此付款方式尚未完成設定，請聯絡客服。',
            'twd_only' => '此付款方式僅接受新臺幣（TWD）帳單。',
            'decimal_blocked' => '此帳單金額含小數，無法使用此付款方式。',
            'amount_min' => '此付款方式的最低金額為 NT$ {min}。',
            'amount_max' => '此付款方式的最高金額為 NT$ {max}。',
            'unavailable' => '目前無法使用此付款方式，請稍後再試或聯絡客服。',
            'test_mode' => '測試模式：不會實際收款。',
            'charge_note' => '綠界僅接受整數金額，實際付款金額為 NT$ {amount}。',
            'converted_note' => '此帳單以 {currency} 計價，付款時依本站匯率換算，以新臺幣 NT$ {amount} 收款。',
            'webatm_note' => 'WebATM 須使用電腦與晶片讀卡機，不支援手機。',
            'applepay_note' => 'Apple Pay 須使用 iPhone、iPad 或 Mac，較舊的系統版本僅支援 Safari。',
            'app_note' => '付款時將開啟行動支付 App。付款完成後若未自動返回，請重新開啟此帳單確認付款狀態。',
            'gwpay_note' => '須使用綠界PAY App。以電腦付款時，請用 App 掃描付款頁的 QR Code；以手機付款時，請點選付款頁的「開啟 APP 付款」。',
            'flexible_note' => '金額滿 NT$ {min} 可於綠界付款頁選擇分期付款。分期處理費由持卡人負擔，適用銀行、期數與費率以綠界付款頁為準。',
            'bnpl_note' => '無卡分期須線上申請並通過審核，帳單於審核通過後入帳。',
            'bnpl_applied' => '已收到無卡分期申請。審核通常需要 1 至 3 個工作天，通過後帳單將自動更新，請勿重複申請。若申請未通過，可使用下方按鈕重新申請。',
            'info_title_atm' => '請於期限內轉帳至下列帳號',
            'info_title_cvs' => '請於期限內至超商機台輸入代碼繳費',
            'info_title_barcode' => '請於期限內列印條碼至超商櫃檯繳費',
            'bank_code' => '銀行代碼',
            'account' => '轉帳帳號',
            'payment_no' => '繳費代碼',
            'barcode' => '第 {n} 段條碼',
            'amount' => '應繳金額',
            'deadline' => '繳費期限',
            'deadline_tz' => '（臺灣時間）',
            'print' => '列印',
            'all_note' => '可用的付款方式將顯示於綠界付款頁。選擇 ATM 或超商繳費時，繳費資訊於取號後顯示在此帳單頁。',
            'all_switch_note' => '如需改用其他付款方式，請使用下方按鈕重新選擇。已取得的繳費資訊請勿再用於繳費，以免重複付款。',
            'cvs_barcode_button' => '顯示超商條碼',
            'cvs_barcode_title' => '請於超商櫃檯出示下列條碼',
            'cvs_barcode_valid' => '條碼於 {time} 前有效（臺灣時間），逾時請重新取得。',
            'cvs_barcode_unavailable' => '目前無法取得超商條碼，請使用上方的繳費代碼繳費。',
            'mail_subject' => '帳單 #{invoice} 繳費資訊',
            'mail_intro' => '帳單 #{invoice} 已取得繳費資訊，請於期限內完成繳費。',
            'mail_title_barcode_image' => '請於期限內列印下列條碼，至超商櫃檯繳費',
            'mail_title_barcode_link' => '請於期限內至帳單頁列印條碼，並至超商櫃檯繳費',
            'mail_barcode_fallback' => '條碼未顯示時，請開啟帳單頁列印。',
            'mail_barcode_button' => '開啟帳單列印條碼',
            'mail_invoice_link' => '查看帳單',
            'mail_paid_note' => '若已完成繳費，請忽略此信。款項入帳後帳單將自動更新。',
            'remind_subject' => '帳單 #{invoice} 繳費期限提醒',
            'remind_intro' => '帳單 #{invoice} 尚未完成繳費，繳費期限即將屆滿，請於期限內完成繳費。',
            'expired_subject' => '帳單 #{invoice} 繳費期限已過',
            'expired_intro' => '帳單 #{invoice} 的繳費期限已過，先前取得的繳費資訊已失效，目前尚未收到款項。',
            'expired_action' => '如仍需繳費，請至帳單頁面重新取得繳費資訊。',
            'expired_paid_note' => '若已於期限內完成繳費，請忽略此信。款項入帳後帳單將自動更新。',
            'invoice_title' => '電子發票',
            'invoice_bill' => '帳單',
            'invoice_number' => '發票號碼',
            'invoice_date' => '開立時間',
            'invoice_amount' => '金額',
            'invoice_buyer' => '載具／買方',
            'invoice_status' => '狀態',
            'invoice_status_issued' => '已開立',
            'invoice_status_void' => '已作廢',
            'invoice_empty' => '目前沒有已開立的電子發票。',
            'invoice_note' => '時間為臺灣時間。電子發票經由綠界科技開立，開立通知由綠界寄送。',
            'invoice_buyer_company' => '統一編號',
            'invoice_buyer_donation' => '捐贈',
            'invoice_buyer_mobile' => '手機條碼載具',
            'invoice_buyer_member' => '綠界電子發票載具',
            'invoice_buyer_citizen' => '自然人憑證載具',
            'choice_title' => '發票開立方式',
            'choice_intro' => '變更後，從下一張發票開始適用。',
            'choice_use' => '發票用途',
            'choice_use_personal' => '個人',
            'choice_use_company' => '公司',
            'choice_use_donation' => '捐贈',
            'choice_carrier' => '存放方式',
            'choice_member_hint' => '開立通知寄至帳戶的電子信箱。',
            'choice_barcode' => '手機條碼',
            'choice_barcode_hint' => '「/」加 7 碼英數字或符號。',
            'choice_certificate' => '自然人憑證條碼',
            'choice_certificate_hint' => '2 碼英文字母加 14 碼數字。',
            'choice_tax_id' => '統一編號',
            'choice_tax_id_hint' => '8 碼數字',
            'choice_invoice_title' => '發票抬頭（選填）',
            'choice_title_hint' => '沒有填寫時，使用帳戶的公司名稱。',
            'choice_donee' => '捐贈給',
            'choice_donee_empty' => '請選擇機構',
            'choice_donee_other' => '其他機構，自行輸入捐贈碼',
            'choice_love_code' => '捐贈碼',
            'choice_love_code_hint' => '3 至 7 碼數字',
            'choice_donation_hint' => '發票捐贈後無法取回，中獎獎金歸受贈機構。',
            'choice_save' => '儲存',
            'choice_saved' => '已儲存發票開立方式。',
            'choice_error_token' => '頁面已逾時，請重新整理後再試。',
            'choice_error_kind' => '請選擇發票用途。',
            'choice_error_donee' => '請選擇捐贈機構。',
            'choice_error_barcode' => '手機條碼格式不符，須為「/」加 7 碼英數字或符號。',
            'choice_error_certificate' => '自然人憑證條碼格式不符，須為 2 碼英文字母加 14 碼數字。',
            'choice_error_love_code' => '捐贈碼須為 3 至 7 碼數字。',
            'choice_error_tax_id' => '統一編號須為 8 碼數字且檢查碼正確。',
            'choice_error_barcode_missing' => '查無此手機條碼，請確認後再試。',
            'choice_error_love_code_missing' => '查無此捐贈碼，請確認後再試。',
            'choice_error_save' => '無法儲存，請稍後再試。',
        ],
        'en' => [
            'not_configured' => 'This payment method has not been configured. Please contact support.',
            'twd_only' => 'This payment method accepts invoices in New Taiwan Dollars (TWD) only.',
            'decimal_blocked' => 'This payment method is not available for invoice amounts with decimals.',
            'amount_min' => 'The minimum amount for this payment method is NT$ {min}.',
            'amount_max' => 'The maximum amount for this payment method is NT$ {max}.',
            'unavailable' => 'This payment method is currently unavailable. Please try again later or contact support.',
            'test_mode' => 'Test mode: no payment will be collected.',
            'charge_note' => 'ECPay accepts whole amounts only. The amount charged will be NT$ {amount}.',
            'converted_note' => 'This invoice is billed in {currency}. Payment is converted at our exchange rate and charged as NT$ {amount}.',
            'webatm_note' => 'WebATM requires a computer with a chip card reader and is not supported on mobile phones.',
            'applepay_note' => 'Apple Pay requires an iPhone, iPad or Mac. Older system versions support payment in Safari only.',
            'app_note' => 'Payment opens in a mobile payment app. If the page does not return here after payment, reopen this invoice to check the payment status.',
            'gwpay_note' => 'The ECPay Pay app is required. On a computer, scan the QR code on the payment page with the app. On a phone, tap the button on the payment page to open the app.',
            'flexible_note' => 'For amounts of NT$ {min} or more, the cardholder may choose to pay in instalments on the ECPay payment page. The instalment fee is borne by the cardholder. Available banks, terms and rates are shown on that page.',
            'bnpl_note' => 'Buy now, pay later requires an online application. The invoice is marked as paid once the application is approved.',
            'bnpl_applied' => 'Your pay-later application has been received. Review usually takes 1 to 3 working days, and this invoice is updated automatically once the application is approved. Please do not apply again. If the application is not approved, use the button below to submit a new one.',
            'info_title_atm' => 'Please transfer to the account below before the deadline',
            'info_title_cvs' => 'Please pay with this code at a convenience store kiosk before the deadline',
            'info_title_barcode' => 'Please print the barcodes and pay at a convenience store counter before the deadline',
            'bank_code' => 'Bank code',
            'account' => 'Account number',
            'payment_no' => 'Payment code',
            'barcode' => 'Barcode {n}',
            'amount' => 'Amount due',
            'deadline' => 'Pay before',
            'deadline_tz' => ' (Taiwan time)',
            'print' => 'Print',
            'all_note' => 'Available payment methods are shown on the ECPay payment page. For ATM or convenience store payment, the payment details appear on this invoice once they have been issued.',
            'all_switch_note' => 'To use a different payment method, choose again with the button below. Do not pay with the details already issued, to avoid paying twice.',
            'cvs_barcode_button' => 'Show barcodes',
            'cvs_barcode_title' => 'Present these barcodes at the convenience store counter',
            'cvs_barcode_valid' => 'The barcodes are valid until {time} (Taiwan time). Request them again after that.',
            'cvs_barcode_unavailable' => 'The barcodes are currently unavailable. Please pay with the payment code above.',
            'mail_subject' => 'Payment details for invoice #{invoice}',
            'mail_intro' => 'Payment details have been issued for invoice #{invoice}. Please complete the payment before the deadline.',
            'mail_title_barcode_image' => 'Please print the barcodes below and pay at a convenience store counter before the deadline',
            'mail_title_barcode_link' => 'Please print the barcodes from the invoice page and pay at a convenience store counter before the deadline',
            'mail_barcode_fallback' => 'If the barcodes are not displayed, open the invoice page to print them.',
            'mail_barcode_button' => 'Open invoice to print barcodes',
            'mail_invoice_link' => 'View invoice',
            'mail_paid_note' => 'If you have already paid, please disregard this message. The invoice is updated automatically once the payment is received.',
            'remind_subject' => 'Payment reminder for invoice #{invoice}',
            'remind_intro' => 'Invoice #{invoice} has not been paid and the payment deadline is approaching. Please complete the payment before the deadline.',
            'expired_subject' => 'Payment deadline passed for invoice #{invoice}',
            'expired_intro' => 'The payment deadline for invoice #{invoice} has passed. The payment details issued earlier are no longer valid, and no payment has been received.',
            'expired_action' => 'To pay this invoice, please open the invoice page and request new payment details.',
            'expired_paid_note' => 'If the payment was made before the deadline, please disregard this message. The invoice is updated automatically once the payment is received.',
            'invoice_title' => 'E-Invoices',
            'invoice_bill' => 'Invoice',
            'invoice_number' => 'E-invoice number',
            'invoice_date' => 'Issued at',
            'invoice_amount' => 'Amount',
            'invoice_buyer' => 'Carrier / buyer',
            'invoice_status' => 'Status',
            'invoice_status_issued' => 'Issued',
            'invoice_status_void' => 'Voided',
            'invoice_empty' => 'No e-invoices have been issued yet.',
            'invoice_note' => 'Times are shown in Taiwan time (UTC+8). E-invoices are issued through ECPay, which also sends the issuance notice.',
            'invoice_buyer_company' => 'Tax ID',
            'invoice_buyer_donation' => 'Donated',
            'invoice_buyer_mobile' => 'Mobile barcode carrier',
            'invoice_buyer_member' => 'ECPay e-invoice carrier',
            'invoice_buyer_citizen' => 'Citizen Digital Certificate carrier',
            'choice_title' => 'E-invoice preference',
            'choice_intro' => 'Changes apply from the next e-invoice.',
            'choice_use' => 'Purpose',
            'choice_use_personal' => 'Personal',
            'choice_use_company' => 'Company',
            'choice_use_donation' => 'Donation',
            'choice_carrier' => 'Store in',
            'choice_member_hint' => 'The notice is sent to the account email address.',
            'choice_barcode' => 'Mobile barcode',
            'choice_barcode_hint' => '"/" followed by 7 letters, digits or symbols.',
            'choice_certificate' => 'Certificate barcode',
            'choice_certificate_hint' => '2 letters followed by 14 digits.',
            'choice_tax_id' => 'Tax ID',
            'choice_tax_id_hint' => '8 digits',
            'choice_invoice_title' => 'Invoice title (optional)',
            'choice_title_hint' => 'The account company name is used when left blank.',
            'choice_donee' => 'Donate to',
            'choice_donee_empty' => 'Select an organisation',
            'choice_donee_other' => 'Another organisation (enter its donation code)',
            'choice_love_code' => 'Donation code',
            'choice_love_code_hint' => '3 to 7 digits',
            'choice_donation_hint' => 'A donated e-invoice cannot be taken back, and any prize goes to the organisation.',
            'choice_save' => 'Save',
            'choice_saved' => 'The e-invoice preference has been saved.',
            'choice_error_token' => 'The page has expired. Reload the page and try again.',
            'choice_error_kind' => 'Select the purpose of the e-invoice.',
            'choice_error_donee' => 'Select an organisation to donate to.',
            'choice_error_barcode' => 'Invalid mobile barcode. It must be "/" followed by 7 letters, digits or symbols.',
            'choice_error_certificate' => 'Invalid certificate barcode. It must be 2 letters followed by 14 digits.',
            'choice_error_love_code' => 'The donation code must be 3 to 7 digits.',
            'choice_error_tax_id' => 'The tax ID must be 8 digits with a valid check digit.',
            'choice_error_barcode_missing' => 'This mobile barcode was not found. Check the barcode and try again.',
            'choice_error_love_code_missing' => 'This donation code was not found. Check the code and try again.',
            'choice_error_save' => 'The preference could not be saved. Try again later.',
        ],
        'zh-cn' => [
            'not_configured' => '此付款方式尚未完成设置，请联系客服。',
            'twd_only' => '此付款方式仅接受新台币（TWD）账单。',
            'decimal_blocked' => '此账单金额含小数，无法使用此付款方式。',
            'amount_min' => '此付款方式的最低金额为 NT$ {min}。',
            'amount_max' => '此付款方式的最高金额为 NT$ {max}。',
            'unavailable' => '目前无法使用此付款方式，请稍后再试或联系客服。',
            'test_mode' => '测试模式：不会实际收款。',
            'charge_note' => '绿界仅接受整数金额，实际付款金额为 NT$ {amount}。',
            'converted_note' => '此账单以 {currency} 计价，付款时按本站汇率换算，以新台币 NT$ {amount} 收款。',
            'webatm_note' => 'WebATM 须使用电脑与芯片读卡器，不支持手机。',
            'applepay_note' => 'Apple Pay 须使用 iPhone、iPad 或 Mac，较旧的系统版本仅支持 Safari。',
            'app_note' => '付款时将打开移动支付 App。付款完成后若未自动返回，请重新打开此账单确认付款状态。',
            'gwpay_note' => '须使用绿界PAY App。以电脑付款时，请用 App 扫描付款页的二维码；以手机付款时，请点击付款页上打开 App 的按钮。',
            'flexible_note' => '金额满 NT$ {min} 可在绿界付款页选择分期付款。分期手续费由持卡人承担，适用银行、期数与费率以绿界付款页为准。',
            'bnpl_note' => '无卡分期须在线申请并通过审核，账单于审核通过后入账。',
            'bnpl_applied' => '已收到无卡分期申请。审核通常需要 1 至 3 个工作日，通过后账单将自动更新，请勿重复申请。若申请未通过，可使用下方按钮重新申请。',
            'info_title_atm' => '请于期限内转账至下列账号',
            'info_title_cvs' => '请于期限内至便利店机台输入代码缴费',
            'info_title_barcode' => '请于期限内打印条码至便利店柜台缴费',
            'bank_code' => '银行代码',
            'account' => '转账账号',
            'payment_no' => '缴费代码',
            'barcode' => '第 {n} 段条码',
            'amount' => '应缴金额',
            'deadline' => '缴费期限',
            'deadline_tz' => '（台湾时间）',
            'print' => '打印',
            'all_note' => '可用的付款方式将显示于绿界付款页。选择 ATM 或便利店缴费时，缴费信息于取号后显示在此账单页。',
            'all_switch_note' => '如需改用其他付款方式，请使用下方按钮重新选择。已取得的缴费信息请勿再用于缴费，以免重复付款。',
            'cvs_barcode_button' => '显示便利店条码',
            'cvs_barcode_title' => '请于便利店柜台出示下列条码',
            'cvs_barcode_valid' => '条码于 {time} 前有效（台湾时间），逾时请重新获取。',
            'cvs_barcode_unavailable' => '目前无法获取便利店条码，请使用上方的缴费代码缴费。',
            'mail_subject' => '账单 #{invoice} 缴费信息',
            'mail_intro' => '账单 #{invoice} 已取得缴费信息，请于期限内完成缴费。',
            'mail_title_barcode_image' => '请于期限内打印下列条码，至便利店柜台缴费',
            'mail_title_barcode_link' => '请于期限内至账单页打印条码，并至便利店柜台缴费',
            'mail_barcode_fallback' => '条码未显示时，请打开账单页打印。',
            'mail_barcode_button' => '打开账单打印条码',
            'mail_invoice_link' => '查看账单',
            'mail_paid_note' => '若已完成缴费，请忽略此邮件。款项入账后账单将自动更新。',
            'remind_subject' => '账单 #{invoice} 缴费期限提醒',
            'remind_intro' => '账单 #{invoice} 尚未完成缴费，缴费期限即将届满，请于期限内完成缴费。',
            'expired_subject' => '账单 #{invoice} 缴费期限已过',
            'expired_intro' => '账单 #{invoice} 的缴费期限已过，先前取得的缴费信息已失效，目前尚未收到款项。',
            'expired_action' => '如仍需缴费，请至账单页面重新获取缴费信息。',
            'expired_paid_note' => '若已于期限内完成缴费，请忽略此邮件。款项入账后账单将自动更新。',
            'invoice_title' => '电子发票',
            'invoice_bill' => '账单',
            'invoice_number' => '发票号码',
            'invoice_date' => '开立时间',
            'invoice_amount' => '金额',
            'invoice_buyer' => '载具／买方',
            'invoice_status' => '状态',
            'invoice_status_issued' => '已开立',
            'invoice_status_void' => '已作废',
            'invoice_empty' => '目前没有已开立的电子发票。',
            'invoice_note' => '时间为台湾时间。电子发票经由绿界科技开立，开立通知由绿界发送。',
            'invoice_buyer_company' => '统一编号',
            'invoice_buyer_donation' => '捐赠',
            'invoice_buyer_mobile' => '手机条码载具',
            'invoice_buyer_member' => '绿界电子发票载具',
            'invoice_buyer_citizen' => '自然人凭证载具',
            'choice_title' => '发票开立方式',
            'choice_intro' => '变更后，从下一张发票开始适用。',
            'choice_use' => '发票用途',
            'choice_use_personal' => '个人',
            'choice_use_company' => '公司',
            'choice_use_donation' => '捐赠',
            'choice_carrier' => '存放方式',
            'choice_member_hint' => '开立通知发送至账户的电子邮箱。',
            'choice_barcode' => '手机条码',
            'choice_barcode_hint' => '“/”加 7 位英数字或符号。',
            'choice_certificate' => '自然人凭证条码',
            'choice_certificate_hint' => '2 位英文字母加 14 位数字。',
            'choice_tax_id' => '统一编号',
            'choice_tax_id_hint' => '8 位数字',
            'choice_invoice_title' => '发票抬头（选填）',
            'choice_title_hint' => '没有填写时，使用账户的公司名称。',
            'choice_donee' => '捐赠给',
            'choice_donee_empty' => '请选择机构',
            'choice_donee_other' => '其他机构，自行输入捐赠码',
            'choice_love_code' => '捐赠码',
            'choice_love_code_hint' => '3 至 7 位数字',
            'choice_donation_hint' => '发票捐赠后无法取回，中奖奖金归受赠机构。',
            'choice_save' => '保存',
            'choice_saved' => '已保存发票开立方式。',
            'choice_error_token' => '页面已超时，请刷新后再试。',
            'choice_error_kind' => '请选择发票用途。',
            'choice_error_donee' => '请选择捐赠机构。',
            'choice_error_barcode' => '手机条码格式不符，须为“/”加 7 位英数字或符号。',
            'choice_error_certificate' => '自然人凭证条码格式不符，须为 2 位英文字母加 14 位数字。',
            'choice_error_love_code' => '捐赠码须为 3 至 7 位数字。',
            'choice_error_tax_id' => '统一编号须为 8 位数字且校验码正确。',
            'choice_error_barcode_missing' => '查无此手机条码，请确认后再试。',
            'choice_error_love_code_missing' => '查无此捐赠码，请确认后再试。',
            'choice_error_save' => '无法保存，请稍后再试。',
        ],
        'ja' => [
            'not_configured' => 'このお支払い方法は設定が完了していません。サポートまでお問い合わせください。',
            'twd_only' => 'このお支払い方法は台湾ドル（TWD）建ての請求書のみご利用いただけます。',
            'decimal_blocked' => '請求金額に小数が含まれているため、このお支払い方法はご利用いただけません。',
            'amount_min' => 'このお支払い方法の最低金額は NT$ {min} です。',
            'amount_max' => 'このお支払い方法の上限金額は NT$ {max} です。',
            'unavailable' => '現在このお支払い方法はご利用いただけません。しばらくしてからもう一度お試しいただくか、サポートまでお問い合わせください。',
            'test_mode' => 'テストモード：実際の決済は行われません。',
            'charge_note' => 'ECPay は整数の金額のみ対応しています。実際のお支払い金額は NT$ {amount} です。',
            'converted_note' => 'この請求書は {currency} 建てです。お支払いは当サイトの為替レートで換算し、NT$ {amount} でご請求します。',
            'webatm_note' => 'WebATM はパソコンと IC カードリーダーが必要です。スマートフォンではご利用いただけません。',
            'applepay_note' => 'Apple Pay は iPhone、iPad または Mac が必要です。古いバージョンの OS では Safari のみ対応しています。',
            'app_note' => 'お支払い時にモバイル決済アプリが開きます。お支払い後に自動で戻らない場合は、この請求書を開き直してお支払い状況をご確認ください。',
            'gwpay_note' => 'ECPay Pay（綠界PAY）アプリが必要です。パソコンの場合は決済ページの QR コードをアプリで読み取り、スマートフォンの場合は決済ページのボタンからアプリを開いてください。',
            'flexible_note' => 'NT$ {min} 以上の場合、ECPay の決済ページで分割払いを選択できます。分割手数料はカード名義人のご負担となります。対象の銀行、回数、手数料率は ECPay の決済ページでご確認ください。',
            'bnpl_note' => 'カードなし分割払いはオンラインでのお申し込みと審査が必要です。審査の通過後に請求書が支払い済みになります。',
            'bnpl_applied' => 'カードなし分割払いのお申し込みを受け付けました。審査には通常 1～3 営業日かかり、通過後にこの請求書は自動的に更新されます。重複してお申し込みにならないようご注意ください。審査に通らなかった場合は、下のボタンから再度お申し込みいただけます。',
            'info_title_atm' => '期限までに下記の口座へお振り込みください',
            'info_title_cvs' => '期限までにコンビニの端末で下記の番号を入力してお支払いください',
            'info_title_barcode' => '期限までにバーコードを印刷し、コンビニのレジでお支払いください',
            'bank_code' => '銀行コード',
            'account' => '振込先口座番号',
            'payment_no' => '支払い番号',
            'barcode' => 'バーコード {n}',
            'amount' => 'お支払い金額',
            'deadline' => 'お支払い期限',
            'deadline_tz' => '（台湾時間）',
            'print' => '印刷',
            'all_note' => 'ご利用いただけるお支払い方法は ECPay の決済ページに表示されます。ATM またはコンビニ払いを選択した場合、お支払い情報は発行後にこの請求書ページに表示されます。',
            'all_switch_note' => '別のお支払い方法に変更する場合は、下のボタンから選び直してください。二重払いを防ぐため、発行済みのお支払い情報は使用しないでください。',
            'cvs_barcode_button' => 'コンビニ用バーコードを表示',
            'cvs_barcode_title' => 'コンビニのレジで下記のバーコードをご提示ください',
            'cvs_barcode_valid' => 'バーコードは {time}（台湾時間）まで有効です。期限を過ぎた場合は再度取得してください。',
            'cvs_barcode_unavailable' => '現在バーコードを取得できません。上記の支払い番号でお支払いください。',
            'mail_subject' => '請求書 #{invoice} のお支払い情報',
            'mail_intro' => '請求書 #{invoice} のお支払い情報が発行されました。期限までにお支払いください。',
            'mail_title_barcode_image' => '期限までに下記のバーコードを印刷し、コンビニのレジでお支払いください',
            'mail_title_barcode_link' => '期限までに請求書ページからバーコードを印刷し、コンビニのレジでお支払いください',
            'mail_barcode_fallback' => 'バーコードが表示されない場合は、請求書ページを開いて印刷してください。',
            'mail_barcode_button' => '請求書を開いてバーコードを印刷',
            'mail_invoice_link' => '請求書を表示',
            'mail_paid_note' => 'すでにお支払い済みの場合は、このメールは破棄してください。入金の確認後、請求書は自動的に更新されます。',
            'remind_subject' => '請求書 #{invoice} お支払い期限のお知らせ',
            'remind_intro' => '請求書 #{invoice} のお支払いがまだ完了しておらず、お支払い期限が近づいています。期限までにお支払いください。',
            'expired_subject' => '請求書 #{invoice} お支払い期限切れのお知らせ',
            'expired_intro' => '請求書 #{invoice} のお支払い期限が過ぎました。発行済みのお支払い情報は無効となり、ご入金は確認できておりません。',
            'expired_action' => 'お支払いを続ける場合は、請求書ページでお支払い情報を再度取得してください。',
            'expired_paid_note' => '期限内にお支払い済みの場合は、このメールは破棄してください。入金の確認後、請求書は自動的に更新されます。',
            'invoice_title' => '電子レシート（統一発票）',
            'invoice_bill' => 'ご請求書',
            'invoice_number' => 'レシート番号',
            'invoice_date' => '発行日時',
            'invoice_amount' => 'ご請求額',
            'invoice_buyer' => 'キャリア／購入者',
            'invoice_status' => 'ステータス',
            'invoice_status_issued' => '発行済み',
            'invoice_status_void' => '取消済み',
            'invoice_empty' => '発行済みの電子レシートはありません。',
            'invoice_note' => '日時は台湾時間です。電子レシートは ECPay を通じて発行され、発行通知も ECPay から送信されます。',
            'invoice_buyer_company' => '統一番号',
            'invoice_buyer_donation' => '寄付',
            'invoice_buyer_mobile' => '携帯バーコードキャリア',
            'invoice_buyer_member' => 'ECPay 電子レシートキャリア',
            'invoice_buyer_citizen' => '自然人憑証キャリア',
            'choice_title' => '電子レシートの発行方法',
            'choice_intro' => '変更は次回発行する電子レシートから適用されます。',
            'choice_use' => '電子レシートの用途',
            'choice_use_personal' => '個人',
            'choice_use_company' => '会社',
            'choice_use_donation' => '寄付',
            'choice_carrier' => '電子レシートの保存先',
            'choice_member_hint' => '発行通知はアカウントのメールアドレスに送信されます。',
            'choice_barcode' => '携帯バーコード',
            'choice_barcode_hint' => '「/」に続く 7 桁の英数字または記号。',
            'choice_certificate' => '自然人憑証バーコード',
            'choice_certificate_hint' => '英字 2 桁と数字 14 桁。',
            'choice_tax_id' => '統一番号',
            'choice_tax_id_hint' => '数字 8 桁で入力',
            'choice_invoice_title' => '宛名（任意）',
            'choice_title_hint' => '未入力の場合は、アカウントの会社名を使用します。',
            'choice_donee' => '寄付先',
            'choice_donee_empty' => '団体を選択してください',
            'choice_donee_other' => 'その他の団体（寄付コードを入力）',
            'choice_love_code' => '寄付コード',
            'choice_love_code_hint' => '数字 3〜7 桁で入力',
            'choice_donation_hint' => '寄付した電子レシートは取り戻せません。当選金は寄付先の団体が受け取ります。',
            'choice_save' => '保存',
            'choice_saved' => '電子レシートの発行方法を保存しました。',
            'choice_error_token' => 'ページの有効期限が切れました。再読み込みしてからもう一度お試しください。',
            'choice_error_kind' => '電子レシートの用途を選択してください。',
            'choice_error_donee' => '寄付先の団体を選択してください。',
            'choice_error_barcode' => '携帯バーコードの形式が正しくありません。「/」に続く 7 桁の英数字または記号で入力してください。',
            'choice_error_certificate' => '自然人憑証バーコードの形式が正しくありません。英字 2 桁と数字 14 桁で入力してください。',
            'choice_error_love_code' => '寄付コードは数字 3〜7 桁で入力してください。',
            'choice_error_tax_id' => '統一番号は検査番号が正しい 8 桁の数字で入力してください。',
            'choice_error_barcode_missing' => 'この携帯バーコードは見つかりませんでした。確認のうえ、もう一度お試しください。',
            'choice_error_love_code_missing' => 'この寄付コードは見つかりませんでした。確認のうえ、もう一度お試しください。',
            'choice_error_save' => '保存できませんでした。しばらくしてからもう一度お試しください。',
        ],
    ];

    /**
     * WHMCS 語系對應的綠界付款頁語系；未列出者使用繁體中文。
     *
     * @see https://developers.ecpay.com.tw/2862/
     */
    private const ECPAY_LANGUAGE = [
        'english' => 'ENG',
        'japanese' => 'JPN',
        'korean' => 'KOR',
    ];

    /** 顯示文字的語系對應的綠界付款頁語系。 */
    private const ECPAY_LOCALE_LANGUAGE = [
        'zh-cn' => 'CHI',
        'ja' => 'JPN',
    ];

    /**
     * @param array<string, mixed> $params
     */
    public static function whmcsLanguage(array $params): string
    {
        $candidates = [
            $_SESSION['Language'] ?? null,
            $params['clientdetails']['language'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return strtolower(trim($candidate));
            }
        }

        if (class_exists('\\WHMCS\\Config\\Setting')) {
            try {
                $default = \WHMCS\Config\Setting::getValue('Language');
                if (is_string($default) && trim($default) !== '') {
                    return strtolower(trim($default));
                }
            } catch (\Throwable) {
                // 無法取得系統預設語系時使用中文
            }
        }

        return '';
    }

    public static function locale(string $whmcsLanguage): string
    {
        if ($whmcsLanguage === '') {
            return 'zh';
        }
        if (str_starts_with($whmcsLanguage, 'chinese')) {
            // 語系名稱帶有 cn、hans 或 simplified 者為簡體中文，例如 chinese-cn。
            return preg_match('/cn|hans|simplified/', $whmcsLanguage) === 1 ? 'zh-cn' : 'zh';
        }
        if (str_starts_with($whmcsLanguage, 'japanese')) {
            return 'ja';
        }

        return 'en';
    }

    public static function ecpayLanguage(string $whmcsLanguage): ?string
    {
        return self::ECPAY_LANGUAGE[$whmcsLanguage]
            ?? self::ECPAY_LOCALE_LANGUAGE[self::locale($whmcsLanguage)]
            ?? null;
    }

    /**
     * @param array<string, string|int> $vars
     */
    public static function get(string $locale, string $key, array $vars = []): string
    {
        $text = self::TEXT[$locale][$key] ?? self::TEXT['zh'][$key] ?? $key;

        $replace = [];
        foreach ($vars as $name => $value) {
            $replace['{' . $name . '}'] = (string) $value;
        }

        return strtr($text, $replace);
    }
}
