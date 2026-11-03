<?php
namespace CSLFW\Includes\CargoAPI;

use CSLFW\Includes\CSLFW_Helpers;
if ( ! defined( 'ABSPATH' ) ) exit;

class Webhook
{
    use Helpers;

    const SECRET_OPTION = 'cslfw_webhook_secret';

    private $apiBaseUrl = 'https://api-v2.cargo.co.il';
    private $apiKey;
    private $headers;
    /**
     * @var CSLFW_Helpers
     */
    private $helpers;

    public function __construct()
    {
        $this->helpers = new CSLFW_Helpers();
        $this->apiKey = get_option('cslfw_cargo_api_key');

        $this->headers = [
            "Authorization" => "Bearer {$this->apiKey}",
        ];

        add_action('rest_api_init', [$this, 'cargo_status_update_webhook']);

        add_action('admin_menu', [$this, 'add_menu_link'], 100);
        add_action('wp_ajax_cslfw_save_cargo_api', [$this, 'save_cargo_api']);
        add_action('wp_ajax_cslfw_add_webhooks', [$this, 'send_webhooks_to_cargo']);
        add_action('wp_ajax_cslfw_delete_webhooks', [$this, 'delete_webhooks_from_cargo']);
        add_action('admin_enqueue_scripts', [$this, 'import_assets'] );
        add_action('admin_notices', [$this, 'webhook_secret_notice']);
        add_action('rest_api_init', [$this, 'check_rest_api'] );
    }

    public function check_rest_api()
    {
//        $routes = rest_get_server()->get_routes();
//        $message = "REST ROUTES:" . wp_json_encode($routes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
//
//        $logs = new \CSLFW_Logs();
//        $logs->add_debug_message($message . PHP_EOL);
    }

    public function cargo_status_update_webhook()
    {
        register_rest_route( 'cargo-shipping-location-for-woocommerce/v1', '/update-status/',
            [
                'methods'  => 'POST',
                'callback' => [$this, 'cargo_update_shipment_status'],
                'permission_callback' => [$this, 'cargo_update_shipment_status_permission']
            ]
        );
    }

    /**
     * Authenticates the status-update webhook.
     *
     * Request headers (e.g. a "Cargo domain" header) are attacker-controlled and
     * cannot prove the caller is Cargo. Instead every site has a random secret
     * that is only shared with Cargo, embedded in the webhook URL we register
     * with them, and verified here with a constant-time comparison.
     */
    public function cargo_update_shipment_status_permission($request)
    {
        $secret = get_option(self::SECRET_OPTION);
        $token  = (string) $request->get_param('token');

        if (empty($secret) || $token === '' || !hash_equals((string) $secret, $token)) {
            return new \WP_Error(
                'rest_forbidden',
                __('Invalid webhook token.', 'cargo-shipping-location-for-woocommerce'),
                ['status' => 401]
            );
        }

        return true;
    }

    /**
     * Returns the webhook secret, generating it on first use.
     */
    protected function get_webhook_secret()
    {
        $secret = get_option(self::SECRET_OPTION);

        if (empty($secret)) {
            $secret = wp_generate_password(64, false, false);
            update_option(self::SECRET_OPTION, $secret, false);
        }

        return $secret;
    }

    /**
     * Sites that registered webhooks before the secret existed must re-sync,
     * otherwise Cargo keeps calling the old URL without a token and gets 401.
     */
    public function webhook_secret_notice()
    {
        if (!current_user_can('manage_options') || get_option(self::SECRET_OPTION) || !get_option('cslfw_webhooks_installed')) {
            return;
        }

        $url = admin_url('admin.php?page=cargo_shipping_webhook');
        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__('Cargo shipping: webhook security was updated. Please click "Update webhooks" to keep receiving shipment status updates.', 'cargo-shipping-location-for-woocommerce'),
            esc_url($url),
            esc_html__('Open webhook settings', 'cargo-shipping-location-for-woocommerce')
        );
    }

    /**
     * Admin AJAX guard: capability + nonce.
     */
    protected function verify_admin_request($nonce, $action)
    {
        if (!current_user_can('manage_options') || empty($nonce) || !wp_verify_nonce(sanitize_text_field($nonce), $action)) {
            echo wp_json_encode([
                'error' => true,
                'message' => 'Bad request, try again later.',
            ]);
            wp_die();
        }
    }

    /**
     * Webhook callback to update cargo shipment status.
     *
     * @param $request
     * @return mixed
     */
    public function cargo_update_shipment_status($request)
    {
        $logs = new \CSLFW_Logs();
        $message = "webhook.status-update:: Start to update shipment\n";
        $logs->add_debug_message($message . PHP_EOL);

        global $wpdb;

        $data = $request->get_params();

        $deliveries = null;
        $updated = false;

        if (empty($data['shipment_id']) || !is_scalar($data['shipment_id']) || !isset($data['new_status_code']) || !is_numeric($data['new_status_code'])) {
            return array(
                'success' => false,
                'data' => null,
                'message' => 'Failed to update database',
            );
        }

        if ($this->helpers->HPOS_enabled()) {
            $tableName = 'wc_orders_meta';
            $orderIdField = 'order_id';
        } else {
            $tableName = 'postmeta';
            $orderIdField = 'post_id';
        }
        $table = $wpdb->prefix . $tableName;
        $like  = '%' . $wpdb->esc_like($data['shipment_id']) . '%';

        $orders = $wpdb->get_results(
            $wpdb->prepare(
                "
                    SELECT *
                    FROM {$table}
                    WHERE meta_key = %s
                    AND meta_value LIKE %s
                ",
                'cslfw_shipping',
                $like
            )
        );

        if ( $orders ) {
            foreach ( $orders as $orderData ) {
                $orderId = $orderData->$orderIdField;

                $message = "webhook.status-update:: Updating order $orderId \n";
                $logs->add_debug_message($message . PHP_EOL);

                $order = wc_get_order($orderId);
                if (!$order) {
                    continue;
                }
                $deliveries = $order->get_meta('cslfw_shipping');

                // LIKE is only a pre-filter ("12" also matches "123"); require an exact key match.
                if (!is_array($deliveries) || !isset($deliveries[$data['shipment_id']])) {
                    continue;
                }

                $deliveries[$data['shipment_id']]['status']['number'] = (int) $data['new_status_code'];
                $deliveries[$data['shipment_id']]['status']['text'] = sanitize_text_field($data['new_status'] ?? '');
                $updated = true;

                $order->update_meta_data('cslfw_shipping', $deliveries);

                $cslfw_complete_orders = get_option('cslfw_complete_orders');

                if ((int) $data['new_status_code'] === 3 && $cslfw_complete_orders) {
                    $order->update_status('completed');
                }

                $order->save();
            }
        }

        $response = array(
            'success' => $updated,
            'message' => $updated ? 'Database updated successfully' : 'Failed to update database',
        );

        // Return the response
        return rest_ensure_response($response);
    }

    public function save_cargo_api()
    {
        parse_str(sanitize_text_field(wp_unslash($_POST['form_data'] ?? '')), $data);

        $this->verify_admin_request($data['_wpnonce'] ?? '', 'cslfw-save-api-key');

        $headers = [
            "Authorization" => "Bearer {$data['cslfw_api_key']}",
        ];
        $response = $this->get("{$this->apiBaseUrl}/api/token/auth", [], $headers);

        if ($response && !$response->errors && !empty($data['cslfw_api_key'])) {
            if (empty($this->apiKey)) {
                add_option('cslfw_cargo_api_key', $data['cslfw_api_key']);
            } else {
                update_option('cslfw_cargo_api_key', $data['cslfw_api_key']);
            }
        } else {
            delete_option('cslfw_cargo_api_key');
            delete_option('cslfw_webhooks_installed');

            $customerCodes = [
                'express' => get_option('shipping_cargo_express'),
                'express_24' => get_option('shipping_cargo_express_24'),
                'box' => get_option('shipping_cargo_box'),
                'pickup' => get_option('shipping_pickup_code')
            ];
            foreach ($customerCodes as $key => $customerCode) {
                if (!empty($customerCode)) {
                    $optionKey = "cslfw_cargo_{$key}_webhook_id";
                    delete_option($optionKey);
                }
            }
        }

        echo wp_json_encode([
            'api_key' => $data['cslfw_api_key'],
            'error' => is_null($response) || $response->errors,
            'response' => $response,
            'message' => is_null($response) || $response->errors
                ? esc_html__('API key is not valid.', 'cargo-shipping-location-for-woocommerce')
                : esc_html__('Api key successfully saved. Reloading page.', 'cargo-shipping-location-for-woocommerce')
        ]);
        wp_die();
    }

    public function delete_webhooks_from_cargo()
    {
        $this->verify_admin_request($_POST['_wpnonce'] ?? '', 'cslfw_cargo_update_or_remove_webhook');

        $customerCodes = [
            'express' => get_option('shipping_cargo_express'),
            'express_24' => get_option('shipping_cargo_express_24'),
            'box' => get_option('shipping_cargo_box'),
            'pickup' => get_option('shipping_pickup_code')
        ];
        $error = true;

        foreach ($customerCodes as $key => $customerCode) {
            if (!empty($customerCode)) {
                $optionKey = "cslfw_cargo_{$key}_webhook_id";

                if ($webhookId = get_option($optionKey)) {
                    $response = $this->deleteWebhook($customerCode, $webhookId);

                    if (!$response->errors) {
                        $error = false;
                        delete_option($optionKey);
                    }
                }
            }
        }

        delete_option('cslfw_webhooks_installed');

        echo wp_json_encode([
            'error' => $error,
            'message' => $error ? 'Something went wrong. Contact support.' : 'Webhooks successfully deleted.',
        ]);
        wp_die();
    }

    public function send_webhooks_to_cargo()
    {
        $this->verify_admin_request($_POST['_wpnonce'] ?? '', 'cslfw_cargo_update_or_remove_webhook');

        $customerCodes = [
            'express' => get_option('shipping_cargo_express'),
            'express_24' => get_option('shipping_cargo_express_24'),
            'box' => get_option('shipping_cargo_box'),
            'pickup' => get_option('shipping_pickup_code')
        ];
        $error = true;

        foreach ($customerCodes as $key => $customerCode) {
            if (!empty($customerCode)) {
                $optionKey = "cslfw_cargo_{$key}_webhook_id";

                if ($webhook = get_option($optionKey)) {
                    $response = $this->updateCargoWebhook($customerCode, $webhook);
                    if (!$response->errors) {
                        $error = false;
                    }
                } else {
                    $response = $this->addWebhookToCargo($customerCode);

                    if (!$response->errors) {
                        $error = false;
                        $webhookId = $response->data->id;
                        update_option($optionKey, $webhookId);
                    }
                }
            }
        }

        if ($error) {
            delete_option('cslfw_webhooks_installed');
        } else {
            add_option('cslfw_webhooks_installed', 'yes');
        }

        echo wp_json_encode([
            'error' => $error,
            'message' => $error ? 'Something went wrong. Contact support.' : 'Webhooks successfully updated.',
        ]);
        wp_die();
    }

    /**
     * @param $customerCode
     * @return array
     */
    protected function getWebhookArgs($customerCode)
    {
        // rest_url() uses the configured site URL (not the spoofable Host header)
        // and works with plain permalinks too.
        $url = add_query_arg(
            'token',
            rawurlencode($this->get_webhook_secret()),
            rest_url('cargo-shipping-location-for-woocommerce/v1/update-status/')
        );

        return [
            'type' => 'status-update',
            'customer_code' => (int) $customerCode,
            'webhook_url' => $url,
        ];
    }

    /**
     * @param $customerCode
     * @return mixed
     */
    public function updateCargoWebhook($customerCode, $webhookId)
    {
        $args = $this->getWebhookArgs($customerCode);
        $args['webhook_id'] = $webhookId;
        $args['id'] = $webhookId;

        $response =  $this->post("{$this->apiBaseUrl}/api/webhooks/update", $args, $this->headers);

        if (get_option('cslfw_debug_mode')) {
            $logs = new \CSLFW_Logs();
            $message = "update WEBHOOK customer_code: {$customerCode}, webhook_id: {$webhookId}" . PHP_EOL;
            $message .= "update WEBHOOK RESPONSE: ".wp_json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;
            $logs->add_debug_message($message . PHP_EOL , $args);
        }

        return $response;
    }

    /**
     * @param $customerCode
     * @return mixed
     */
    public function addWebhookToCargo($customerCode)
    {
        $args = $this->getWebhookArgs($customerCode);

        $response =  $this->post("{$this->apiBaseUrl}/api/webhooks/create", $args, $this->headers);

        if (get_option('cslfw_debug_mode')) {

            $logs = new \CSLFW_Logs();
            $message = "ADD WEBHOOK customer_code: {$customerCode}" . PHP_EOL;
            $message .= "ADD WEBHOOK RESPONSE: ".wp_json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;

            $logs->add_debug_message($message . PHP_EOL, $args);
        }

        return $response;
    }

    /**
     * @param $customerCode
     * @param $webhookId
     * @return mixed
     */
    public function deleteWebhook($customerCode, $webhookId)
    {
        $args = [
            'id' => $webhookId,
            'webhook_id' => $webhookId,
            'customer_code' => $customerCode,
        ];

        $response =  $this->delete("{$this->apiBaseUrl}/api/webhooks/delete", $args, $this->headers);

        if (get_option('cslfw_debug_mode')) {
            $logs = new \CSLFW_Logs();
            $message = "delete WEBHOOK customer_code: {$customerCode}, webhook_id: {$webhookId}" . PHP_EOL;
            $message .= "delete WEBHOOK RESPONSE: ".wp_json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;
            $logs->add_debug_message($message . PHP_EOL , $args);
        }

        return $response;
    }

    public function add_menu_link()
    {
        add_submenu_page('loaction_api_settings', 'Api and Webhook', 'Api and Webhook', 'manage_options', 'cargo_shipping_webhook', [$this, 'render'] );
    }

    public function render()
    {
        $customerCodes = [
            'express' => get_option('shipping_cargo_express'),
            'express_24' => get_option('shipping_cargo_express_24'),
            'box' => get_option('shipping_cargo_box'),
            'pickup' => get_option('shipping_pickup_code'),
        ];
        $webhooksInstalled = false;

        foreach ($customerCodes as $key => $customerCode) {
            if (!empty($customerCode)) {
                $optionKey = "cslfw_cargo_{$key}_webhook_id";

                if (get_option($optionKey)) {
                    $webhooksInstalled = true;
                }
            }
        }

        $data = [
            'apiKey' => $this->apiKey,
            'webhooksInstalled' => $webhooksInstalled,
        ];

        $this->helpers->load_template('webhook', $data);
    }

    public function import_assets() {
        wp_enqueue_script( 'cargo-webhook', CSLFW_URL . 'assets/js/admin/cslfw-webhook.js', ['jquery'], CSLFW_VERSION, true);
    }
}
