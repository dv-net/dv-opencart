<?php
// Autoload DV.net client library
require_once(DIR_SYSTEM . 'library/dvnet/startup.php');
require_once(DIR_SYSTEM . 'library/dvnet/vendor/autoload.php');

class ControllerExtensionPaymentDvGateway extends Controller
{
    /**
     * Renders the payment method on the checkout page.
     */
    public function index()
    {
        $this->load->language('extension/payment/dv_gateway');
        $data['button_confirm'] = $this->language->get('button_confirm');
        return $this->load->view('extension/payment/dv_gateway', $data);
    }

    /**
     * Called when the user confirms the order.
     * Creates the payment request and returns a redirect URL.
     */
    public function confirm()
    {
        $json = array();

        if ($this->session->data['payment_method']['code'] == 'dv_gateway') {
            $this->load->model('checkout/order');
            $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

            $merchantUrl = $this->config->get('payment_dv_gateway_merchant_url');
            $apiKey = $this->config->get('payment_dv_gateway_api_key');

            if (empty($merchantUrl) || empty($apiKey)) {
                $json['error'] = 'Payment gateway is not configured. Please contact support.';
            } else {
                try {
                    $client = new \DvNet\DvNetClient\MerchantClient(
                        new \DvNet\DvNetClient\SimpleHttpClient(),
                        new \DvNet\DvNetClient\MerchantMapper(),
                        $merchantUrl,
                        $apiKey
                    );

                    $this->load->model('extension/payment/dv_gateway');
                    $amount_usd = $this->expectedUsd($order_info);

                    $result = $client->getExternalWallet(
                        storeExternalId: (string)$order_info['order_id'],
                        email: $order_info['email'],
                        amount: (string)$amount_usd,
                        currency: 'USD'
                    );

                    if (isset($result->payUrl)) {
                        $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

                        if ($order_info && (int)$order_info['order_status_id'] === 0) {
                            $this->model_checkout_order->addOrderHistory($this->session->data['order_id'], $this->config->get('config_order_status_id'), 'Redirected to DV.net for payment.');
                        }

                        $this->completeIfCovered($this->session->data['order_id']);

                        $json['redirect'] = $result->payUrl;
                    } else {
                        $json['error'] = 'Could not retrieve payment URL from DV.net.';
                    }
                } catch (\Exception $e) {
                    $json['error'] = 'Payment error: ' . $e->getMessage();
                }
            }
        }

        $this->response->addHeader('Content-Type: application/json');
        $this->response->setOutput(json_encode($json));
    }

    /**
     * Handles incoming webhooks from DV.net.
     */
    public function callback() {
        $payload = file_get_contents('php://input');
        $signature = isset($_SERVER['HTTP_X_SIGN']) ? $_SERVER['HTTP_X_SIGN'] : '';
        $apiSecret = $this->config->get('payment_dv_gateway_api_secret');

        if (!$payload || !$signature || !$apiSecret) {
            $this->response->addHeader('HTTP/1.1 400 Bad Request');
            $this->response->setOutput('Missing payload, signature, or API secret.');
            return;
        }

        try {
            $hashChecker = new \DvNet\DvNetClient\MerchantUtilsManager();
            $isValid = $hashChecker->checkSign(
                clientSignature: $signature,
                clientKey: $apiSecret,
                requestBody: $payload
            );

            if (!$isValid) {
                $this->response->addHeader('HTTP/1.1 403 Forbidden');
                $this->response->setOutput('Invalid signature.');
                return;
            }

            $webhookMapper = new \DvNet\DvNetClient\WebhookMapper();
            $webhookData = $webhookMapper->mapWebhook(json_decode($payload, true));

            if (
                $webhookData instanceof \DvNet\DvNetClient\Dto\WebhookMapper\ConfirmedWebhookResponse
                && $webhookData->type === 'PaymentReceived'
                && $webhookData->status === 'completed'
            ) {
                $order_id = $webhookData->wallet->storeExternalId;

                $this->load->model('checkout/order');
                $order_info = $this->model_checkout_order->getOrder($order_id);

                if ($order_info && $order_info['payment_code'] === 'dv_gateway') {
                    $this->load->model('extension/payment/dv_gateway');

                    $expected = $this->model_extension_payment_dv_gateway->getExpectedUsd($order_id);
                    if ($expected === null) {
                        $expected = $this->expectedUsd($order_info);
                    }

                    $amount_usd = $webhookData->transactions->amountUsd;
                    $tx_hash = $webhookData->transactions->txHash;
                    $bc_uniq_key = $webhookData->transactions->bcUniqKey;

                    if ($this->covers($amount_usd, '0.00000001') && $tx_hash !== '' && $bc_uniq_key !== '') {
                        $this->model_extension_payment_dv_gateway->addPayment($order_id, $tx_hash, $bc_uniq_key, $amount_usd);
                    }

                    $this->completeIfCovered($order_id);
                }
            }

            $this->response->addHeader('HTTP/1.1 200 OK');
            $this->response->addHeader('Content-Type: application/json');
            $this->response->setOutput(json_encode(array('success' => true)));

        } catch (\Exception $e) {
            // Log error
            $this->log->write('DV.net Webhook Error: ' . $e->getMessage());
            $this->response->addHeader('HTTP/1.1 500 Internal Server Error');
            $this->response->setOutput('Webhook processing error: ' . $e->getMessage());
        }
    }

    private function expectedUsd($order_info) {
        $stored = $this->model_extension_payment_dv_gateway->getExpectedUsd($order_info['order_id']);
        if ($stored !== null) {
            return $stored;
        }

        $amount_usd = $this->orderAmountUsd($order_info);
        if (!$this->covers($amount_usd, '0.00000001')) {
            throw new \Exception('Order total must be greater than zero.');
        }

        $this->model_extension_payment_dv_gateway->saveExpectedUsd($order_info['order_id'], $amount_usd);

        return $this->model_extension_payment_dv_gateway->getExpectedUsd($order_info['order_id']);
    }

    private function orderAmountUsd($order_info) {
        $amount = $this->currency->format($order_info['total'], $order_info['currency_code'], $order_info['currency_value'], false);

        if (strtoupper($order_info['currency_code']) === 'USD') {
            return round((float)$amount, 2);
        }

        if (!$this->currency->has('USD')) {
            throw new \Exception('Add USD currency to the store to accept DV.net payments.');
        }

        return round($this->currency->convert((float)$amount, $order_info['currency_code'], 'USD'), 2);
    }

    private function completeIfCovered($order_id) {
        $order_info = $this->model_checkout_order->getOrder($order_id);
        if (!$order_info || $order_info['payment_code'] !== 'dv_gateway') {
            return;
        }

        $expected = $this->model_extension_payment_dv_gateway->getExpectedUsd($order_id);
        $paid = $this->model_extension_payment_dv_gateway->getPaidUsd($order_id);
        $order_status_id = (int)$this->config->get('payment_dv_gateway_order_status_id');
        $current_status_id = (int)$order_info['order_status_id'];
        $pending_status_id = (int)$this->config->get('config_order_status_id');

        if (
            $expected === null
            || !$this->covers($paid, $expected)
            || ($current_status_id !== 0 && $current_status_id !== $pending_status_id)
        ) {
            return;
        }

        if ($current_status_id === $order_status_id && $this->orderAlreadyConfirmed($order_id)) {
            return;
        }

        $this->model_checkout_order->addOrderHistory($order_id, $order_status_id, 'Payment confirmed by DV.net webhook.', true);
    }

    private function orderAlreadyConfirmed($order_id) {
        $query = $this->db->query("SELECT `order_history_id` FROM `" . DB_PREFIX . "order_history` WHERE `order_id` = '" . (int)$order_id . "' AND `comment` = 'Payment confirmed by DV.net webhook.' LIMIT 1");

        return (bool)$query->num_rows;
    }

    private function covers($paid, $expected) {
        $paid = $this->splitUsd($paid);
        $expected = $this->splitUsd($expected);

        if ($paid === null || $expected === null) {
            return false;
        }

        if (strlen($paid[0]) !== strlen($expected[0])) {
            return strlen($paid[0]) > strlen($expected[0]);
        }

        $integer = strcmp($paid[0], $expected[0]);
        if ($integer !== 0) {
            return $integer > 0;
        }

        $scale = max(strlen($paid[1]), strlen($expected[1]));

        return strcmp(
            str_pad($paid[1], $scale, '0'),
            str_pad($expected[1], $scale, '0')
        ) >= 0;
    }

    private function splitUsd($value) {
        $value = trim((string)$value);
        if (!preg_match('/^\d+(?:\.\d+)?$/', $value)) {
            return null;
        }

        $parts = explode('.', $value, 2);
        $integer = ltrim($parts[0], '0');

        return array($integer === '' ? '0' : $integer, isset($parts[1]) ? $parts[1] : '');
    }
}
