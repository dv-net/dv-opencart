<?php
class ModelExtensionPaymentDvGateway extends Model {
    public function getMethod($address, $total) {
        $this->load->language('extension/payment/dv_gateway');

        $query = $this->db->query("SELECT * FROM " . DB_PREFIX . "zone_to_geo_zone WHERE geo_zone_id = '" . (int)$this->config->get('payment_dv_gateway_geo_zone_id') . "' AND country_id = '" . (int)$address['country_id'] . "' AND (zone_id = '" . (int)$address['zone_id'] . "' OR zone_id = '0')");

        if ($this->config->get('payment_dv_gateway_total') > 0 && $this->config->get('payment_dv_gateway_total') > $total) {
            $status = false;
        } elseif (!$this->config->get('payment_dv_gateway_geo_zone_id')) {
            $status = true;
        } elseif ($query->num_rows) {
            $status = true;
        } else {
            $status = false;
        }

        $method_data = array();

        if ($status) {
            $method_data = array(
                'code'       => 'dv_gateway',
                'title'      => $this->language->get('text_title'),
                'terms'      => '',
                'sort_order' => $this->config->get('payment_dv_gateway_sort_order')
            );
        }

        return $method_data;
    }

    public function saveExpectedUsd($order_id, $amount) {
        $this->ensureTables();

        $this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "dv_gateway_order` SET `order_id` = '" . (int)$order_id . "', `expected_usd` = '" . $this->db->escape($amount) . "'");
    }

    public function getExpectedUsd($order_id) {
        $this->ensureTables();

        $query = $this->db->query("SELECT `expected_usd` FROM `" . DB_PREFIX . "dv_gateway_order` WHERE `order_id` = '" . (int)$order_id . "'");

        if ($query->num_rows) {
            return $query->row['expected_usd'];
        }

        return null;
    }

    public function addPayment($order_id, $tx_hash, $bc_uniq_key, $amount_usd) {
        $this->ensureTables();

        $this->db->query("INSERT IGNORE INTO `" . DB_PREFIX . "dv_gateway_tx` SET `order_id` = '" . (int)$order_id . "', `tx_hash` = '" . $this->db->escape($tx_hash) . "', `bc_uniq_key` = '" . $this->db->escape($bc_uniq_key) . "', `amount_usd` = '" . $this->db->escape($amount_usd) . "'");
    }

    public function getPaidUsd($order_id) {
        $this->ensureTables();

        $query = $this->db->query("SELECT COALESCE(SUM(`amount_usd`), 0) AS `paid` FROM `" . DB_PREFIX . "dv_gateway_tx` WHERE `order_id` = '" . (int)$order_id . "'");

        return $query->row['paid'];
    }

    private function ensureTables() {
        static $ready = false;

        if ($ready) {
            return;
        }

        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "dv_gateway_order` (
            `order_id` int(11) NOT NULL,
            `expected_usd` decimal(15,8) NOT NULL,
            PRIMARY KEY (`order_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $this->db->query("CREATE TABLE IF NOT EXISTS `" . DB_PREFIX . "dv_gateway_tx` (
            `order_id` int(11) NOT NULL,
            `tx_hash` varchar(128) NOT NULL,
            `bc_uniq_key` varchar(64) NOT NULL,
            `amount_usd` decimal(15,8) NOT NULL,
            PRIMARY KEY (`tx_hash`, `bc_uniq_key`),
            KEY `order_id` (`order_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $ready = true;
    }
}
