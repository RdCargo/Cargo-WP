<?php
namespace CSLFW\Includes\CargoAPI;

use CSLFW\Includes\CSLFW_Helpers;
if ( ! defined( 'ABSPATH' ) ) exit;

class Webhook
{
    use Helpers;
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

    public function  cargo_update_shipment_status_permission($request)
    {
        $allowed_domains = [
            'api-v2.cargo.co.il',
            'dashboard.cargo.co.il',
        ];

        // Get the custom header value
        // WordPress REST API converts headers to lowercase and replaces - with _
        // Http-Cargo-Domain becomes http_cargo_domain
        $cargo_domain = sanitize_text_field( $request->get_header( 'Http-Cargo-Domain' ) );

        if ( empty( $cargo_domain ) ) {
            return new \WP_Error(
                'rest_forbidden',
                __( 'Missing Cargo domain header.', 'cargo-shipping-location-for-woocommerce' ),
                [ 'status' => 401 ]
            );
        }

        // Strip www. prefix and sanitize
        // Strip protocol (http:// or https://)
        $cargo_domain = preg_replace( '/^https?:\/\//', '', $cargo_domain );

        // Strip slashes
        $cargo_domain = trim( $cargo_domain, '/' );

        // Strip www. prefix
        $cargo_domain = preg_replace( '/^www\./', '', $cargo_domain );

        // Strip anything after the domain (path, query string, port)
        $cargo_domain = strtolower( parse_url( 'https://' . $cargo_domain, PHP_URL_HOST ) );


        if ( ! in_array( $cargo_domain, $allowed_domains, true ) ) {
            return new \WP_Error(
                'rest_forbidden',
                __( 'Domain not allowed.', 'cargo-shipping-location-for-woocommerce' ),
                [ 'status' => 403 ]
            );
        }

        return true;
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

        if (empty($data['shipment_id'])) {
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
                $deliveries = $order->get_meta('cslfw_shipping');

                $deliveries[$data['shipment_id']]['status']['number'] = $data['new_status_code'];
                $deliveries[$data['shipment_id']]['status']['text'] = $data['new_status'];

                $order->update_meta_data('cslfw_shipping', $deliveries);

                $cslfw_complete_orders = get_option('cslfw_complete_orders');

                if ((int) $data['new_status_code'] === 3 && $cslfw_complete_orders) {
                    $order->update_status('completed');
                }

                $order->save();
            }
        }

        $response = array(
            'success' => $orders ? true : false,
            'data' => $deliveries,
            'message' => $orders ? 'Database updated successfully' : 'Failed to update database',
        );

        // Return the response
        return rest_ensure_response($response);
    }

    public function save_cargo_api()
    {
        parse_str(sanitize_text_field($_POST['form_data']), $data);

        if (!isset($data['_wpnonce']) || !wp_verify_nonce(sanitize_text_field($data['_wpnonce']), 'cslfw-save-api-key')) {
            echo wp_json_encode([
                'error' => true,
                'message' => 'Bad request, try again later.',
            ]);
            wp_die();
        }

        $headers = [
            "Authorization" => "Bearer {$data['cslfw_api_key']}",
        ];
        $response = $this->get("https://api-v2.cargo.co.il/api/token/auth", [], $headers);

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
        if (!isset($_POST['_wpnonce']) && !wp_verify_nonce( sanitize_text_field($_POST['_wpnonce']), 'cslfw_cargo_update_or_remove_webhook')) {
            echo wp_json_encode([
                'error' => true,
                'message' => 'Bad request, try again later.',
            ]);
            wp_die();
        }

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
        $host = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? "https://" : "http://";
        $host.= sanitize_text_field($_SERVER['HTTP_HOST']);

        return [
            'type' => 'status-update',
            'customer_code' => (int) $customerCode,
            'webhook_url' => "{$host}/wp-json/cargo-shipping-location-for-woocommerce/v1/update-status/"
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
        if (get_option('cslfw_debug_mode')) {
            $logs = new \CSLFW_Logs();
            $message = "update WEBHOOK : ".wp_json_encode($args,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;
            $message .= "update WEBHOOK HEADERS: ".wp_json_encode($this->headers,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;
        }

        $response =  $this->post("https://dashboard.cargo.co.il/api/webhooks/update", $args, $this->headers);

        $message .= "update WEBHOOK HEADERS: ".wp_json_encode($response,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES). PHP_EOL;
        $logs->add_debug_message($message . PHP_EOL );

        return $response;
    }

    /**
     * @param $customerCode
     * @return mixed
     */
    public function addWebhookToCargo($customerCode)
    {
        $args = $this->getWebhookArgs($customerCode);
        if (get_option('cslfw_debug_mode')) {

            $logs = new \CSLFW_Logs();
            $message = "ADD WEBHOOK : " . wp_json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
            $message .= "ADD WEBHOOK HEADERS: " . wp_json_encode($this->headers, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;

            $logs->add_debug_message($message . PHP_EOL);
        }
        return $this->post("https://dashboard.cargo.co.il/api/webhooks/create", $args, $this->headers);
    }

    /**
     * @param $customerCode
     * @param $webhookId
     * @return mixed
     */
    public function deleteWebhook($customerCode, $webhookId)
    {
        $args = [
            'webhook_id' => $webhookId,
            'customer_code' => $customerCode,
        ];

        return $this->delete("https://dashboard.cargo.co.il/api/webhooks/delete", $args, $this->headers);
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
