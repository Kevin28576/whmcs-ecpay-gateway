<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 可執行操作的 Administrator Role。
 *
 * 設定值為以逗號分隔的 Administrator Role 名稱，不分大小寫；未填寫時不限制。
 * 已填寫而無法判定目前管理員的角色時，視為不可執行。
 * 僅限制模組頁面上變更資料或對外送出請求的操作；頁面能否開啟由 WHMCS 的 Access Control 決定，
 * 退款由 WHMCS 的權限決定。
 */
final class Operators
{
    public const SETTING = 'OperatorRoles';

    private const MAX_ROLES = 20;
    private const MAX_LENGTH = 100;

    private bool $resolved = false;
    private ?string $role = null;

    /**
     * @param array<string, string>           $roles   可執行操作的角色：小寫名稱 => 設定中的寫法；空陣列時不限制
     * @param (\Closure(): ?string)|null      $current 取得目前管理員的角色名稱；無法取得時回傳 null
     * @param (\Closure(): list<string>)|null $known   取得現有的角色名稱
     * @param bool                            $invalid 設定有內容但沒有可辨識的角色，或無法讀取設定；所有角色皆不可執行操作
     */
    public function __construct(
        private readonly array $roles,
        private readonly ?\Closure $current = null,
        private readonly ?\Closure $known = null,
        private readonly bool $invalid = false,
    ) {
    }

    /**
     * 設定值的狀態：any（未填寫，不限制）、restricted（已限制）、invalid（有內容但沒有可辨識的角色）。
     */
    public static function state(mixed $setting): string
    {
        if (self::parse($setting) !== []) {
            return 'restricted';
        }

        return $setting === null || (is_string($setting) && trim($setting) === '') ? 'any' : 'invalid';
    }

    /**
     * 設定中的角色名稱。
     *
     * @return array<string, string> 小寫名稱 => 設定中的寫法
     */
    public static function parse(mixed $setting): array
    {
        if (!is_string($setting)) {
            return [];
        }

        $roles = [];
        foreach (preg_split('/[,，、;；\r\n]+/u', $setting) ?: [] as $name) {
            $name = trim($name);
            if ($name === '' || mb_strlen($name, 'UTF-8') > self::MAX_LENGTH || count($roles) >= self::MAX_ROLES) {
                continue;
            }
            $roles[mb_strtolower($name, 'UTF-8')] ??= $name;
        }

        return $roles;
    }

    /** 由設定值建立，角色取自 WHMCS 的管理員資料。 */
    public static function fromWhmcs(mixed $setting): self
    {
        $current = static function (): ?string {
            $adminId = is_scalar($_SESSION['adminid'] ?? null) ? (int) $_SESSION['adminid'] : 0;
            if ($adminId < 1) {
                return null;
            }

            $statement = \WHMCS\Database\Capsule::connection()->getPdo()->prepare(
                'SELECT r.name AS name FROM tbladmins a JOIN tbladminroles r ON r.id = a.roleid WHERE a.id = ? LIMIT 1'
            );
            $statement->execute([$adminId]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);

            return is_array($row) ? (string) $row['name'] : null;
        };
        $known = static function (): array {
            $names = [];
            foreach (\WHMCS\Database\Capsule::connection()->getPdo()->query('SELECT name FROM tbladminroles')->fetchAll(\PDO::FETCH_ASSOC) as $row) {
                $names[] = (string) $row['name'];
            }

            return $names;
        };

        return new self(self::parse($setting), $current, $known, self::state($setting) === 'invalid');
    }

    /** 總覽 addon 模組的設定。模組未啟用時不限制；無法讀取設定時所有角色皆不可執行操作。 */
    public static function forOverview(): self
    {
        try {
            return self::fromWhmcs(Digest::values()[self::SETTING] ?? '');
        } catch (\Throwable) {
            return new self([], null, null, true);
        }
    }

    public function restricted(): bool
    {
        return $this->invalid || $this->roles !== [];
    }

    /** 目前的管理員是否可執行操作。 */
    public function allowed(): bool
    {
        if ($this->invalid) {
            return false;
        }
        if ($this->roles === []) {
            return true;
        }

        if (!$this->resolved) {
            $this->resolved = true;
            try {
                $this->role = $this->current === null ? null : ($this->current)();
            } catch (\Throwable) {
                $this->role = null;
            }
        }

        return $this->role !== null && isset($this->roles[mb_strtolower(trim($this->role), 'UTF-8')]);
    }

    /**
     * 設定中不是現有 Administrator Role 的名稱。無法取得現有的角色時為空陣列。
     *
     * @return list<string>
     */
    public function unknown(): array
    {
        if ($this->roles === [] || $this->known === null) {
            return [];
        }

        try {
            $known = [];
            foreach (($this->known)() as $name) {
                $known[mb_strtolower(trim($name), 'UTF-8')] = true;
            }
        } catch (\Throwable) {
            return [];
        }

        return array_values(array_diff_key($this->roles, $known));
    }

    /**
     * addon 模組的設定欄位。
     *
     * @param string $scope 受限制的操作（目前後台語言的文字）
     *
     * @return array<string, mixed>
     */
    public static function field(string $scope): array
    {
        return [
            'FriendlyName' => AdminText::t('可執行操作的 Administrator Role'),
            'Type' => 'text',
            'Size' => '60',
            'Description' => AdminText::t('選填。Administrator Role 的名稱，多個以逗號分隔，不分大小寫。填寫後僅這些角色可執行%s，其餘角色僅可檢視。未填寫時不限制；內容無法辨識時，所有角色皆不可執行操作。', $scope),
        ];
    }

    /** 目前的管理員不可執行操作時顯示的說明。 */
    public static function denied(): string
    {
        return AdminText::t('目前的 Administrator Role 不在「可執行操作的 Administrator Role」之內，僅可檢視。');
    }

    /**
     * 設定無法辨識，或設定中有不是現有角色的名稱時顯示的說明；沒有時為空字串。
     */
    public function warning(): string
    {
        if ($this->invalid) {
            return AdminText::t('「可執行操作的 Administrator Role」的內容無法辨識或無法讀取，目前所有角色皆不可執行操作。請至 Addon Modules 的設定修正。');
        }

        $unknown = $this->unknown();

        return $unknown === []
            ? ''
            : AdminText::t('「可執行操作的 Administrator Role」中的下列名稱不是現有的 Administrator Role：%s。請至 Addon Modules 的設定修正。', implode(AdminText::t('、'), $unknown));
    }
}
