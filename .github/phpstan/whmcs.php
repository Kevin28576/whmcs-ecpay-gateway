<?php

/**
 * 靜態分析用的 WHMCS 定義，僅列出本模組使用的類別與函式。
 *
 * 不隨模組安裝，WHMCS 不會載入此檔。
 *
 * @see https://developers.whmcs.com/
 */

namespace Illuminate\Database {
    class Connection
    {
        public function getPdo(): \PDO
        {
            throw new \LogicException();
        }
    }
}

namespace WHMCS\Database {
    class Capsule
    {
        public static function connection(?string $name = null): \Illuminate\Database\Connection
        {
            throw new \LogicException();
        }
    }
}

namespace WHMCS\Config {
    class Setting
    {
        /**
         * @return mixed
         */
        public static function getValue(string $setting)
        {
            return null;
        }
    }
}

namespace WHMCS\User {
    class Client
    {
        /** @var mixed */
        public $id = 0;
    }

    class User
    {
        /** @var mixed */
        public $id = 0;
    }
}

namespace WHMCS\Authentication {
    class CurrentUser
    {
        public function client(): ?\WHMCS\User\Client
        {
            return null;
        }

        public function user(): ?\WHMCS\User\User
        {
            return null;
        }

        public function isMasqueradingAdmin(): bool
        {
            return false;
        }
    }
}

namespace WHMCS {
    class Carbon extends \DateTime
    {
        /**
         * @param mixed $time
         * @param mixed $tz
         *
         * @return static
         */
        public static function parse($time = null, $tz = null)
        {
            throw new \LogicException();
        }
    }
}

namespace WHMCS\Billing {
    class Currency
    {
        /**
         * @param mixed $value
         *
         * @return static
         */
        public static function where(string $column, $value)
        {
            throw new \LogicException();
        }

        /**
         * @return static|null
         */
        public function first()
        {
            return null;
        }
    }
}

namespace WHMCS\Billing\Payment\Transaction {
    class Information
    {
        /** @return static */
        public function setTransactionId(string $transactionId)
        {
            return $this;
        }

        /** @return static */
        public function setType(string $type)
        {
            return $this;
        }

        /** @return static */
        public function setAmount(float $amount, ?\WHMCS\Billing\Currency $currency = null)
        {
            return $this;
        }

        /** @return static */
        public function setCurrency(\WHMCS\Billing\Currency $currency)
        {
            return $this;
        }

        /** @return static */
        public function setFee(float $fee)
        {
            return $this;
        }

        /** @return static */
        public function setStatus(string $status)
        {
            return $this;
        }

        /** @return static */
        public function setDescription(string $description)
        {
            return $this;
        }

        /** @return static */
        public function setCreated(\WHMCS\Carbon $created)
        {
            return $this;
        }
    }
}

namespace WHMCS\Module {
    abstract class AbstractWidget
    {
        /** @var string */
        protected $title = '';

        /** @var string */
        protected $description = '';

        /** @var int */
        protected $weight = 100;

        /** @var int */
        protected $columns = 1;

        /** @var bool */
        protected $cache = false;

        /** @var int */
        protected $cacheExpiry = 3600;

        /** @var string */
        protected $requiredPermission = '';

        /**
         * @return mixed
         */
        abstract public function getData();

        /**
         * @param mixed $data
         *
         * @return string
         */
        abstract public function generateOutput($data);
    }
}

namespace {
    /**
     * @param callable|string $function
     */
    function add_hook(string $hookPoint, int $priority, $function): void
    {
    }

    /**
     * @param int|string|null $invoiceId
     *
     * @return mixed
     */
    function getGatewayVariables(string $gateway, $invoiceId = null)
    {
        return [];
    }

    /**
     * @param mixed                $data
     * @param array<string, mixed> $passedParams
     */
    function logTransaction(string $gateway, $data, string $result, array $passedParams = []): void
    {
    }

    /**
     * @param int|string   $invoiceId
     * @param float|string $amount
     * @param float|string $fees
     * @param mixed        $date
     */
    function addInvoicePayment($invoiceId, string $transactionId, $amount, $fees, string $gateway, bool $noEmail = false, $date = null): bool
    {
        return true;
    }

    function logActivity(string $description, int $userId = 0): void
    {
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return mixed
     */
    function localAPI(string $command, array $values = [], string $adminUser = '')
    {
        return [];
    }

    /**
     * @return mixed
     */
    function generate_token(string $type = 'form')
    {
        return '';
    }
}
