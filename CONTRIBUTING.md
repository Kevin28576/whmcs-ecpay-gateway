# 貢獻說明

## 回報問題

- 問題與功能建議請使用 Issue 的表單。問題回報須附上診斷報告：於 WHMCS 後台 Addons > 綠界 ECPay 總覽，按下「診斷報告」後複製全文。報告不含金鑰、網址與客戶資料。
- 安全性漏洞請勿於公開的 Issue 揭露，回報方式見 [SECURITY.md](SECURITY.md)。
- 回報內容請勿包含正式環境的特店編號、HashKey、HashIV、Webhook 網址、Bot Token、客戶資料與完整的通知內容。重現步驟請使用綠界的測試環境與公開測試特店。
- 綠界帳號、付款方式的開通與撥款等問題不在本模組的範圍，請洽綠界科技。

## 提交變更

### 程式

- `modules/gateways/ecpay/src/` 內的程式需 PHP 8.1 以上，命名空間為 `WhmcsEcpay`，一個類別一個檔案，由 `bootstrap.php` 自動載入。
- WHMCS 直接載入的檔案（`modules/gateways/ecpay_*.php`、`modules/gateways/callback/`、`modules/addons/`、`includes/hooks/`）與 `src/Entry.php` 須維持 PHP 7.2 可解析的語法，且僅透過 `\WhmcsEcpay\Entry` 呼叫模組。PHP 版本不足時，這些檔案只顯示版本需求，不載入其他類別。
- `modules/gateways/ecpay/bootstrap.php` 與 `src/` 內每個 PHP 檔的開頭須有直接存取防護（`defined('WHMCS')`）。
- SQL 一律使用參數繫結，並須同時適用於 MySQL 與 MariaDB。
- 輸出至畫面的值一律經過跳脫；金鑰、Webhook 網址與 Bot Token 不寫入紀錄，也不顯示於畫面。
- 寄信與對外通知的功能須有各自的開關，預設關閉。
- 綠界 API 的參數、端點與回應格式以[綠界技術文件](https://developers.ecpay.com.tw/)為準，並於註解以 `@see` 標示來源網址。
- 註解使用繁體中文，僅說明用途與限制。

### 文字

- 後台畫面的文字以繁體中文撰寫，經 `AdminText::t()` 輸出，英文對照置於 `modules/gateways/ecpay/src/Text/`。新增或修改文字時須同步更新對照表。
- 客戶端的文字置於 `modules/gateways/ecpay/src/Lang.php`，新增時須補齊各語系。
- WHMCS 後台的選單、頁面與欄位名稱使用英文原名，例如 Addon Modules、Gateway Log。

### 檢查

提交前請執行語法檢查與靜態分析，兩者皆由 GitHub Actions 於每次推送時執行。

```sh
find modules includes -name '*.php' -exec php -l {} \;
phpstan analyse
```

靜態分析使用 [PHPStan](https://phpstan.org/)，設定檔為 `phpstan.neon.dist`。`.github/phpstan/whmcs.php` 為分析用的 WHMCS 類別與函式定義，不隨模組安裝；模組使用新的 WHMCS 類別或函式時須一併補上。回報的項目請修正原因，不以忽略註解或基準檔排除。

### 說明文件

- 行為有變更時，請同步更新 `README.md`、`README.en.md` 與 `CHANGELOG.md`。兩份 README 的章節與段落須一一對應。
- Pull Request 請說明實際驗證過的環境（WHMCS、PHP 與資料庫的版本，以及綠界測試環境的付款方式），未驗證的部分請註明。

## 授權

提交的內容依本儲存庫的 [MIT 授權](LICENSE)釋出。
