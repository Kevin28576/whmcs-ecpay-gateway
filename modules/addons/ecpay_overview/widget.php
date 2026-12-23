<?php

/**
 * 綠界 ECPay 總覽的後台首頁 widget。
 *
 * 顯示當日入帳、未繳與待確認的交易、最後收到通知的時間，以及電子發票的待辦筆數。
 *
 * @see https://developers.whmcs.com/addon-modules/admin-dashboard-widgets/
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

if (!class_exists('EcpayOverviewWidget', false)) {
    class EcpayOverviewWidget extends \WHMCS\Module\AbstractWidget
    {
        protected $title = '綠界 ECPay';
        protected $description = '綠界金流的當日入帳、未繳交易、最後收到通知的時間與電子發票的待辦筆數。';
        protected $weight = 150;
        protected $columns = 1;
        protected $cache = true;
        protected $cacheExpiry = 300;
        protected $requiredPermission = 'View Income Totals';

        /**
         * @return array<string, mixed>
         */
        public function getData()
        {
            $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
            if (!is_file($bootstrap)) {
                return ['missing' => true];
            }

            require_once $bootstrap;

            return \WhmcsEcpay\Entry::widgetData();
        }

        /**
         * @param mixed $data
         *
         * @return string
         */
        public function generateOutput($data)
        {
            $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
            if (!is_array($data) || !empty($data['missing']) || !is_file($bootstrap)) {
                return '<div class="widget-content-padded">找不到綠界金流模組的檔案（modules/gateways/ecpay/）。</div>';
            }

            require_once $bootstrap;

            return \WhmcsEcpay\Entry::widgetOutput($data);
        }
    }
}
