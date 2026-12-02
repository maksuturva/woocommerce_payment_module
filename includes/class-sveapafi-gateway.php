<?php
/**
 * Svea Payments Finland for WooCommerce Plugin
 *
 * @package Svea Payments Finland for WooCommerce Plugin
 */

/**
 * Svea Payments Finland for WooCommerce Plugin 4.x, 5.x
 * Plugin developed for Svea Payments Oy
 * Last update: 10/05/2026
 *
 * This library is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 * [GNU LGPL v. 2.1 @gnu.org] (https://www.gnu.org/licenses/lgpl-2.1.html)
 *
 * This library is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
 * Lesser General Public License for more details.
 */

use Automattic\WooCommerce\Utilities\OrderUtil;

if (!defined('ABSPATH')) {
	exit; // Exit if accessed directly.
}

require_once 'class-sveapafi-gateway-admin-form-fields.php';
require_once 'class-sveapafi-gateway-implementation.php';
require_once 'class-sveapafi-meta-box.php';
require_once 'class-sveapafi-payment.php';
require_once 'class-sveapafi-payment-method-select.php';
require_once 'class-sveapafi-payment-validator.php';
require_once 'class-sveapafi-svea-delivery-handler.php';
require_once 'class-sveapafi-svea-refund-handler.php';
require_once 'class-sveapafi-utils.php';

/**
 * Class Sveapafi_Gateway.
 *
 * Handles the administration of the Svea payments gateway. Handles checking of Svea responses.
 *
 * @since 2.0.0
 */
#[\AllowDynamicProperties]
class Sveapafi_Gateway extends \WC_Payment_Gateway
{

	/**
	 * Major WooCommerce version no longer supporting notices on cancellation, thank you etc
	 */
	const NO_NOTICE_VERSION = 3;

	/**
	 * The notification URL for the payment gateway.
	 *
	 * @since 2.0.0
	 *
	 * @var string
	 */
	protected $notify_url;

	/**
	 * The Svea queue table name.
	 *
	 * @since 2.0.0
	 *
	 * @var string $table_name The queue table name.
	 */
	protected $table_name;

	/**
	 * The payment method select handler
	 *
	 * @since 2.1.3
	 *
	 * @var Sveapafi_Payment_Method_Select $payment_method_select The payment method select handler.
	 */
	protected $payment_method_select;

	/**
	 * The payment method type
	 *
	 * @since 2.1.3
	 *
	 * @var string $payment_method_type The payment method type.
	 */
	protected $payment_method_type;

	/**
	 * The outbound payment indicator
	 *
	 * @since 2.2.0
	 *
	 * @var boolean
	 */
	protected $outbound_payment;

	/**
	 * Sveapafi_Gateway constructor.
	 *
	 * Initializes the gateway, and adds necessary actions for parsing the
	 * payment gateway response.
	 *
	 * @since 2.0.0
	 */
	public function __construct($id = null)
	{
		global $wpdb;

		$this->id = isset($id) ? $id : self::class;

		$this->title = $this->get_option('title');
		$this->description = $this->get_option('description');
		$this->enabled = $this->get_option('enabled');
		$this->method_title = __('Svea', 'svea-payments-finland-for-woocommerce');
		$this->method_description = __('Accept online payments with Svea Payments. Offer your B2C and B2B customers a smooth checkout experience.', 'svea-payments-finland-for-woocommerce');

		$this->outbound_payment = $this->get_option('outbound_payment');

		$this->notify_url = WC()->api_request_url(self::class);

		$this->icon = Sveapafi_Maksuturva::get_instance()->get_plugin_url() . 'Svea_logo.png';

		$this->table_name = $wpdb->prefix . 'maksuturva_queue';

		$this->payment_method_select = new Sveapafi_Payment_Method_Select($this);

		$this->has_fields = true;

		$this->supports[] = 'refunds';

		$this->init_form_fields();
		$this->init_settings();

		// Save the settings.
		add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));

		add_action('woocommerce_api_wc_gateway_maksuturva', array($this, 'check_response'));
		add_action('woocommerce_api_sveapafi_gateway', array($this, 'check_response'));
		add_action('woocommerce_receipt_' . $this->id, array($this, 'receipt_page'));

		add_action('woocommerce_order_status_changed', array($this, 'order_status_changed_event'), 10, 3);

		if (!is_admin()) {
			add_filter('woocommerce_available_payment_gateways', array($this, 'payment_gateway_disable_empty'));
		}

		add_filter('woocommerce_gateway_title', array($this, 'override_payment_gateway_title'), 25, 2);
	}

	public function override_payment_gateway_title($title, $gateway_id)
	{
		global $woocommerce, $post;
		if (!is_admin()) {
			return $title;
		}
		if (OrderUtil::custom_orders_table_usage_is_enabled()) {
			if (
				empty($_GET['page']) || 'wc-orders' != wc_clean($_GET['page'])
				// (!('shop_order' === OrderUtil::get_order_type( $order_id )) )
				|| (!str_contains($gateway_id, 'Maksuturva') && !str_contains($gateway_id, 'Svea'))
			) {
				return $title;
			}

			if (empty($_GET['id'])) {
				return $title;
			}
			$order_id = wc_clean($_GET['id']);
			$order = new \WC_Order($order_id);
		} else {
			// old WC way
			if (
				('shop_order' != get_post_type())
				|| (!str_contains($gateway_id, 'Maksuturva') && !str_contains($gateway_id, 'Svea'))
			) {
				return $title;
			}

			$order = new \WC_Order($post->ID);
		}

		if (!empty($order) && $order->get_payment_method() !== null) {
			$payment = new Sveapafi_Payment($order->get_id());
			$paymentMethod = $payment->get_payment_method();
			if (!empty($paymentMethod)) {
				$paymentMethodName = $this->payment_method_select->get_payment_method_name($paymentMethod);
				if (!empty($paymentMethodName) && !str_contains($title, $paymentMethodName)) {
					return $title . ': ' . $paymentMethodName;
				}
			}
		}

		return $title;
	}

	/**
	 * Hide gateways without payment methods from shop
	 *
	 * @param array $available_gateways The available gateways.
	 *
	 * @since 2.1.3
	 *
	 * @return array
	 */
	public function payment_gateway_disable_empty($available_gateways)
	{
		if (empty(WC()->cart)) {
			return;
		}

		if ($this->id === self::class) {
			$is_outbound = $this->is_outbound_payment_enabled();
			$is_rest = defined('REST_REQUEST') && REST_REQUEST;
			$is_checkout = is_checkout();
			$block_mode_enabled = 'yes' === $this->get_option('block_mode_enabled', 'yes');



			// Allow if outbound payment is enabled OR if it's a REST request (Block Checkout)
			// OR if it's the checkout page AND block mode is enabled.
			$allow = $is_outbound || $is_rest || ($is_checkout && $block_mode_enabled);

			if (!$allow) {

				unset($available_gateways[$this->id]);
			}
			return $available_gateways;
		}

		$payment_method_type = explode('Sveapafi_Gateway_Svea_', $this->id)[1];
		$payment_method_type = strtolower($payment_method_type);
		$payment_method_type = str_replace('_', '-', $payment_method_type);
		try {
			$payment_methods = $this->payment_method_select->get_payment_type_payment_methods(
				$payment_method_type,
				\WC_Payment_Gateway::get_order_total()
			);
		} catch (\Exception $e) {
			sveapafi_log("Couldn't get available payment gateways, reason: " . $e->getMessage());
		}

		if (!isset($payment_methods) || count($payment_methods) === 0) {
			unset($available_gateways[$this->id]);
		}

		return $available_gateways;
	}

	/**
	 * @inheritdoc
	 */
	public function admin_options()
	{


		if (!Sveapafi_Maksuturva::get_instance()->is_currency_supported()) {
			$this->render('not-supported-banner', 'admin');
		}

		parent::admin_options();

		/***
		 * <p>You may use diagnostics functionality to send additional webstore platform information to Svea Payments
		 * when contacting Svea Payments technical support. A copy of this information can be found on your log files.</p>
		 * <button id="diagnostics">Send diagnostics</button>
		 */
	}

	/**
	 * @inheritdoc
	 */
	public function init_form_fields()
	{
		$gateway_admin_form_fields = new Sveapafi_Gateway_Admin_Form_Fields($this);
		$this->form_fields = $gateway_admin_form_fields->as_array();
		$gateway_admin_form_fields->toggle_gateway_admin_settings($this->is_outbound_payment_enabled());
	}

	/**
	 * @inheritdoc
	 */
	public function init_settings()
	{
		parent::init_settings();

		if (empty($this->settings)) {
			// Try to load old settings and populate $this->settings before the form renders
			$old_settings = get_option('woocommerce_WC_Gateway_Maksuturva_settings');
			if (!empty($old_settings)) {
				$this->settings = $old_settings;

				// Re-initialize class attributes that rely on settings array (like $this->title, etc)
				// otherwise they'll be empty in the admin panel inputs
				foreach ($this->settings as $key => $value) {
					$this->$key = $value;
				}
			}
		}
	}

	/**
	 * Generates payment method handling cost table html
	 *
	 * @since 2.1.3
	 */
	public function generate_payment_method_handling_cost_table_html()
	{
		$gateway_admin_form_fields = new Sveapafi_Gateway_Admin_Form_Fields($this);
		return $gateway_admin_form_fields->generate_payment_method_handling_cost_table_html();
	}

	/**
	 * Handles processing adming options
	 *
	 * @since 2.1.3
	 */
	public function process_admin_options()
	{

		$gateway_admin_form_fields = new Sveapafi_Gateway_Admin_Form_Fields($this);
		$errors = $gateway_admin_form_fields->save_payment_method_handling_costs();

		$settings = new \WC_Admin_Settings();

		if (isset($errors)) {
			foreach ($errors as $error) {
				$settings->add_error($error);
			}
		}

		// Block mode validation
		if ($this->id !== Sveapafi_Gateway::class) {
			$main_settings = get_option('woocommerce_' . Sveapafi_Gateway::class . '_settings');
			$block_mode_enabled = isset($main_settings['block_mode_enabled']) ? $main_settings['block_mode_enabled'] : 'yes';

			$post_data = $this->get_post_data();
			$enabled_key = $this->plugin_id . $this->id . '_enabled';

			if ('yes' === $block_mode_enabled && isset($post_data[$enabled_key]) && '1' === $post_data[$enabled_key]) {
				$_POST[$enabled_key] = '0';
				$settings->add_error(__('Blocks mode is enabled. Collated or separate payment methods are not needed as the payment module creates the checkout view using blocks mode scripts.', 'svea-payments-finland-for-woocommerce'));
			}
		}
		parent::process_admin_options();
	}

	/**
	 * Payment fields method definition for selecting payment method in webstore.
	 *
	 * @since 2.1.3
	 */
	public function payment_fields()
	{
		if ($this->is_outbound_payment_enabled()) {
			$payment_method_type = 'outbound';
		} elseif ($this->id === 'Sveapafi_Gateway') {
			$payment_method_type = 'collated';
		} else {
			$payment_method_type = str_replace('_', '-', strtolower(explode('Sveapafi_Gateway_Svea_', $this->id)[1]));
		}

		return $this->payment_method_select->initialize_payment_method_select(
			$payment_method_type,
			\WC_Payment_Gateway::get_order_total(),
			$this->is_outbound_payment_enabled()
		);
	}

	/**
	 * Validating payment method that is selected in webstore.
	 *
	 * @since 2.1.3
	 */
	public function validate_fields()
	{
		if (!$this->is_outbound_payment_enabled()) {
			$valid = $this->payment_method_select->validate_payment_method_select();

			if (!$valid) {
				return false;
			}
		}

		return parent::validate_fields();
	}

	/**
	 * Process refund
	 *
	 * More documentation: https://docs.woocommerce.com/wc-apidocs/class-WC_Payment_Gateway.html#_process_refund
	 *
	 * @param int    $order_id The order id.
	 * @param int    $amount The amount.
	 * @param string $reason The reason.
	 *
	 * @since 2.1.2
	 */
	public function process_refund($order_id, $amount = null, $reason = '')
	{
		$payment = new Sveapafi_Payment($order_id);
		$svea_refund_handler = new Sveapafi_Svea_Refund_Handler($order_id, $payment, $this);
		return $svea_refund_handler->process_refund($amount, $reason);
	}

	/**
	 * Generate radio button HTML.
	 *
	 * Returns the HTML for a radio button.
	 *
	 * @param  string $key
	 * @param  array  $data
	 *
	 * @since  2.0.0
	 *
	 * @return string
	 */
	public function generate_radio_html($key, $data)
	{

		$field = $this->get_field_key($key);
		$defaults = array(
			'title' => '',
			'label' => '',
			'disabled' => false,
			'class' => '',
			'css' => '',
			'type' => 'text',
			'desc_tip' => false,
			'description' => '',
			'custom_attributes' => array(),
		);

		$data = wp_parse_args($data, $defaults);

		if (!$data['label']) {
			$data['label'] = $data['title'];
		}

		ob_start();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc">
				<label for="<?php echo esc_attr($field); ?>"><?php echo wp_kses_post($data['title']); ?></label>
				<?php echo wp_kses_post($this->get_tooltip_html($data)); ?>
			</th>
			<td class="forminp">
				<fieldset>
					<legend class="screen-reader-text"><span><?php echo wp_kses_post($data['title']); ?></span>
					</legend>
					<?php foreach ($data['options'] as $value => $label): ?>
						<label for="<?php echo esc_attr($field . '_' . $value); ?>">
							<input <?php disabled($data['disabled'], true); ?> class="<?php echo esc_attr($data['class']); ?>"
								type="radio" name="<?php echo esc_attr($field); ?>"
								id="<?php echo esc_attr($field . '_' . $value); ?>" style="<?php echo esc_attr($data['css']); ?>"
								value="<?php echo esc_attr($value); ?>" <?php checked($this->get_option($key, $data['default']), $value); ?> 			<?php echo $this->get_custom_attribute_html($data); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?> />
							<?php echo wp_kses_post($label); ?>
						</label><br />
					<?php endforeach; ?>
					<?php echo wp_kses_post($this->get_description_html($data)); ?>
				</fieldset>
			</td>
		</tr>
		<?php

		return ob_get_clean();
	}

	/**
	 * Get the queue table name.
	 *
	 * Returns the name of the Svea queue table.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_table_name()
	{
		return $this->table_name;
	}

	/**
	 * Get the payment URL.
	 *
	 * Returns the OK, ERROR, CANCEL, DELAY URL for the payment gateway.
	 *
	 * @param string $payment_id The Svea payment ID.
	 * @param string $type       The type, one of: ok, cancel, error, delay
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_payment_url($payment_id, $type)
	{
        $base_url = $this->get_payment_base_url($payment_id);

        // Generate timestamp, convert datetime and microseconds from int to base36, concatenate
        $now = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
        // Convert datetime and microseconds separately to avoid exceeding PHP_INT_MAX and losing precision
        $datetime = base_convert( $now->format( 'YmdHis' ), 10, 36 );
        $microseconds = base_convert( $now->format( 'u' ), 10, 36 );
        $timestamp = $datetime . $microseconds;

        // Generate validation hash to prevent parameter tampering, truncate to 128 MSBs
        $data = $this->get_seller_id() . $payment_id . $type . $timestamp . $this->get_secret_key();
        $check = substr( hash( 'sha256', $data ), 0, 32 );

        return add_query_arg( array(
            'pmt_act' => $type,
            'svea_ts' => $timestamp,
            'svea_check' => $check,
        ), $base_url );
    }

	/**
	 * Get the payment base URL.
	 *
	 * Constructs the URL from notify_url, and adds session id and order id to the URL.
	 *
	 * @param string $payment_id The Svea payment ID.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	protected function get_payment_base_url($payment_id)
	{
		global $woocommerce;

		$return_url = $this->notify_url;
		if ($woocommerce->session && $woocommerce->session->id) {
			$session_id = $woocommerce->session->id;
			$return_url = add_query_arg('sessionid', $session_id, $this->notify_url);
			$return_url = add_query_arg('orderid', $payment_id, $return_url);
		}

		return $return_url;
	}

	/**
	 * Get the notify URL.
	 *
	 * Returns the URL to where payment gateway should return to.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_notify_url()
	{
		return $this->notify_url;
	}

	/**
	 * Get option
	 *
	 * Returns the main gateway's option when it is used, otherwise current gateway's option.
	 *
	 * @since 2.1.3
	 *
	 * @return string|int|array|null
	 */
	public function get_option($key, $empty_value = null)
	{

		if ($key === 'enabled') {
			return parent::get_option($key, $empty_value);
		}

		$option_name = 'woocommerce_' . self::class . '_settings';
		$main_settings = get_option($option_name);

		if (isset($main_settings[$key])) {
			return $main_settings[$key];
		}

		// Fetch the previous namespace settings if the current namespace settings are not found
		$fallback_settings = get_option('woocommerce_WC_Gateway_Maksuturva_settings');

		if (isset($fallback_settings[$key])) {
			return $fallback_settings[$key];
		}

		return parent::get_option($key, $empty_value);
	}

	/**
	 * Get the seller id.
	 *
	 * Returns the defined seller id.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_seller_id()
	{
		return $this->get_option('maksuturva_sellerid');
	}

	/**
	 * Get the seller secret key.
	 *
	 * Returns the defined seller secret key.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_secret_key()
	{
		return $this->get_option('maksuturva_secretkey');
	}

	/**
	 * Get the secret key version.
	 *
	 * Returns the version of the secret key.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_secret_key_version()
	{
		return $this->get_option('maksuturva_keyversion');
	}

	/**
	 * Get the encoding for the site.
	 *
	 * Returns the charset for the blog.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_encoding()
	{
		return $this->get_option('maksuturva_encoding', 'UTF-8');
	}

	/**
	 * Get the payment id prefix.
	 *
	 * Returns the defined payment id prefix.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_payment_id_prefix()
	{
		return $this->get_option('maksuturva_orderid_prefix');
	}

	/**
	 * Get the gateway URL.
	 *
	 * Returns the URL to the gateway.
	 *
	 * @since 2.0.0
	 *
	 * @return string
	 */
	public function get_gateway_url()
	{
		return $this->get_option('maksuturva_url');
	}

	/**
	 * Checks if outbound payments are enabled.
	 *
	 * @since 2.2.0
	 *
	 * @return string
	 */
	public function is_outbound_payment_enabled()
	{
		return $this->outbound_payment == 'yes';
	}

	/**
	 * Is sandbox.
	 *
	 * Checks if the sandbox mode is on.
	 *
	 * @since 2.0.0
	 *
	 * @return bool
	 */
	public function is_sandbox()
	{
		return false;
		// return ( $this->get_option( 'sandbox' ) === 'yes' );
	}

	/**
	 * Load order by payment id.
	 *
	 * Returns the order found by the given payment id.
	 *
	 * @param string $pmt_id The Svea payment id.
	 *
	 * @since 2.0.0
	 *
	 * @return \WC_Order
	 */
	protected function load_order_by_pmt_id($pmt_id)
	{
		$pmt_id_prefix = $this->get_option('maksuturva_orderid_prefix');
		if (strlen($pmt_id_prefix) && substr($pmt_id, 0, strlen($pmt_id_prefix)) === $pmt_id_prefix) {
			$pmt_id = substr($pmt_id, strlen($pmt_id_prefix));
		}
		$order_id = (int) $pmt_id - 100;

		return wc_get_order($order_id);
	}

	/**
	 * @inheritdoc
	 */
	public function process_payment($order_id)
	{

		$order = wc_get_order($order_id);

		// Fix: Use standard WooCommerce payment URL
		$url = $order->get_checkout_payment_url(true);

		if (!$this->is_outbound_payment_enabled()) {
			if (isset($_POST[Sveapafi_Payment_Method_Select::PAYMENT_METHOD_SELECT_ID])) {
				$payment_method_id = wc_clean($_POST[Sveapafi_Payment_Method_Select::PAYMENT_METHOD_SELECT_ID]);
				$payment_method = Sveapafi_Utils::filter_alphanumeric($payment_method_id);
				$url = add_query_arg(Sveapafi_Payment_Method_Select::PAYMENT_METHOD_SELECT_ID, $payment_method, $url);

			} else {

			}
		}



		return array(
			'result' => 'success',
			'redirect' => $url,
		);
	}

	/**
	 * Print receipt page.
	 *
	 * Shows the receipt page and redirects the user to the payment gateway.
	 *
	 * @param int $order_id The order id.
	 * @throws Sveapafi_Gateway_Exception
	 * @since 2.0.0
	 */
	public function receipt_page($order_id)
	{


		$order = wc_get_order($order_id);

		$payment_handling_costs = new Sveapafi_Payment_Handling_Costs($this);
		$payment_handling_costs->update_payment_handling_cost_fee($order);

		$gateway = new Sveapafi_Gateway_Implementation($this, $order);
		$payment_gateway_url = $gateway->get_payment_url();
		$data = $gateway->get_field_array();
		$payment_method = isset($data['pmt_paymentmethod']) ? $data['pmt_paymentmethod'] : '';

		// Create the payment for Svea.
		Sveapafi_Payment::create(
			array(
				'order_id' => $order->get_id(),
				'payment_id' => $data['pmt_id'],
				'payment_method' => $payment_method,
				'data_sent' => $data,
				'data_received' => array(),
				'status' => Sveapafi_Payment::STATUS_PENDING,
			)
		);

		$this->render(
			'maksuturva-form',
			'frontend',
			array(
				'order' => $order,
				'payment_gateway_url' => $payment_gateway_url,
				'data' => $data,
			)
		);
	}

	/**
	 * Check response.
	 *
	 * Checks the response from Svea, validates the response, and redirects to correct URL.
	 *
	 * @since 2.0.0
	 */
	public function check_response()
	{

		global $woocommerce;

		// Clear any existing notices in case of "double-submissions".
		wc_clear_notices();

		if (!Sveapafi_Maksuturva::get_instance()->is_currency_supported()) {
			$this->add_notice(__('Payment gateway not available.', 'svea-payments-finland-for-woocommerce'), 'error');
			wp_redirect($woocommerce->cart->get_cart_url());

			return;
		}

		$params = array_map('wc_clean', $_GET);

        if ( ! isset( $params['svea_ts'], $params['svea_check'] ) ) {
            $this->add_notice( __( 'Missing validation parameters.', 'wc-maksuturva' ), 'error' );
            wp_redirect( $woocommerce->cart->get_cart_url() );
            return;
        }

        $data = $this->get_seller_id() . $params['pmt_id'] . $params['pmt_act'] . $params['svea_ts'] . $this->get_secret_key();
        $check = substr( hash( 'sha256', $data ), 0, 32 );
        if ( $check !== $params['svea_check'] ) {
            $this->add_notice( __( 'Parameter validation failed.', 'wc-maksuturva' ), 'error' );
            wp_redirect( $woocommerce->cart->get_cart_url() );
            return;
        }

		// Make sure the payment id is found in the return parameters, and that it actually exists.
		if (!isset($params['pmt_id']) || false === ($order = $this->load_order_by_pmt_id($params['pmt_id']))) {
			$this->add_notice(__('Missing reference number in response.', 'svea-payments-finland-for-woocommerce'), 'error');
			wp_redirect($woocommerce->cart->get_cart_url());
			return;
		}

		try {
			$payment = new Sveapafi_Payment($order->get_id());
		} catch (Sveapafi_Gateway_Exception $e) {
			sveapafi_log((string) $e);
			$this->add_notice(__('Could not process order.', 'svea-payments-finland-for-woocommerce'), 'error');
			wp_redirect($woocommerce->cart->get_cart_url());

			return;
		}

		$gateway = new Sveapafi_Gateway_Implementation($this, $order);
		$validator = $gateway->validate_payment($params);

		// If the payment is already completed.
		if ($payment->is_completed()) {
			// Redirect the user ALWAYS to the order complete page.
			wp_redirect($this->get_return_url($order));

			return;
		}

		$payment->set_data_received($params);

		switch ($validator->get_status()) {
			case Sveapafi_Payment::STATUS_ERROR:
				if (isset($params['pmt_errortexttouser'])) {
					$error_text = wc_clean($params['pmt_errortexttouser']);
					$this->add_notice(
						sprintf(
							/* translators: %s: error message */
							__('Payment failed: %s', 'svea-payments-finland-for-woocommerce'),
							$error_text
						),
						'error'
					);
					wc_add_notice('Correct the checkout information and try again.');
				} else {
					$this->add_notice(__('Error from Svea received.', 'svea-payments-finland-for-woocommerce'), 'error');
				}

				$this->order_fail($order, $payment);
				// wp_redirect( add_query_arg( 'key', $order->get_order_key(), $this->get_return_url( $order ) ) );

				/**
				 * Redirect URL for payment error.
				 *
				 * If the payment is returned with an error status, the default behavior is to
				 * redirect the customer to the checkout page.
				 *
				 * @param string $error_url The URL to redirect the customer to.
				 *
				 * @since 2.6.11
				 */
				$error_url = apply_filters('svea_payment_gateway_payment_error_return_url', wc_get_checkout_url());
				wp_redirect($error_url);
				break;

			case Sveapafi_Payment::STATUS_DELAYED:
				$this->order_delay($order, $payment);
				$this->add_notice(__('Payment delayed by Svea.', 'svea-payments-finland-for-woocommerce'), 'notice');
				wp_redirect(add_query_arg('key', $order->get_order_key(), $this->get_return_url($order)));
				break;

			case Sveapafi_Payment::STATUS_CANCELLED:
				$this->order_cancel($order, $payment);
				$this->add_notice(__('Cancellation from Svea received.', 'svea-payments-finland-for-woocommerce'), 'notice');
				wp_redirect(add_query_arg('key', $order->get_order_key(), $order->get_cancel_order_url()));
				break;

			case Sveapafi_Payment::STATUS_COMPLETED:
			default:
				$this->order_complete($order, $payment);
				$woocommerce->cart->empty_cart();
				$this->add_notice(__('Payment confirmed by Svea.', 'svea-payments-finland-for-woocommerce'), 'success');
				wp_redirect($this->get_return_url($order));
				break;
		}
	}

	/**
	 * Check if the order is already paid.
	 *
	 * Returns if the order has already been paid.
	 *
	 * @param \WC_Order $order the order
	 *
	 * @since 2.0.2
	 *
	 * @return bool
	 */
	public function is_order_paid(\WC_Order $order)
	{
		if (method_exists($order, 'is_paid')) {
			return $order->is_paid();
		} else {
			return $order->has_status(
				array(Sveapafi_Payment::STATUS_PROCESSING, Sveapafi_Payment::STATUS_COMPLETED)
			);
		}
	}

	/**
	 * Add surcharge.
	 *
	 * Adds a surcharge fee to the order.
	 *
	 * @param Sveapafi_Payment $payment The payment.
	 * @param \WC_Order             $order The order.
	 *
	 * @since 2.0.0
	 */
	protected function add_surcharge($payment, $order)
	{
		if (!$payment->is_cancelled() && $payment->includes_surcharge()) {
			$item = new \WC_Order_Item_Fee();
			$item->set_name(__('Surcharge from Payment Gateway', 'svea-payments-finland-for-woocommerce'));
			$item->set_amount($payment->get_surcharge());
			$item->set_total($payment->get_surcharge());
			$item->set_tax_status('none');
			$order->add_item($item);
			$order->calculate_totals();
		}
	}

	/**
	 * Adds a WC notice.
	 *
	 * Adds the notice, but only of it is not already added.
	 *
	 * @param string $msg The notice message.
	 * @param string $type The notice type.
	 *
	 * @since 2.0.2
	 */
	protected function add_notice($msg, $type)
	{
		if (!wc_has_notice($msg, $type)) {
			wc_add_notice($msg, $type);
		}
	}

	/**
	 * Fails order.
	 *
	 * Fails the order and payment if not already failed.
	 *
	 * @param \WC_Order             $order The order.
	 * @param Sveapafi_Payment $payment The payment.
	 *
	 * @throws Sveapafi_Gateway_Exception
	 * @since 2.0.2
	 */
	protected function order_fail($order, $payment)
	{
		if (!$order->has_status(Sveapafi_Payment::STATUS_FAILED)) {
			$order->update_status(
				Sveapafi_Payment::STATUS_FAILED,
				__('Error from Svea received.', 'svea-payments-finland-for-woocommerce')
			);
		}

		if (!$payment->is_error()) {
			$payment->error();
		}
	}

	/**
	 * Cancel order.
	 *
	 * Cancels the order and payment if not already cancelled.
	 *
	 * @param \WC_Order             $order The order.
	 * @param Sveapafi_Payment $payment The payment.
	 *
	 * @throws Sveapafi_Gateway_Exception
	 * @since 2.0.2
	 */
	protected function order_cancel($order, $payment)
	{
		if (!$order->has_status(Sveapafi_Payment::STATUS_CANCELLED)) {
			$order->update_status(
				Sveapafi_Payment::STATUS_CANCELLED,
				__('Cancellation from Svea received.', 'svea-payments-finland-for-woocommerce')
			);
		}

		if (!$payment->is_cancelled()) {
			$payment->cancel();
		}
	}

	/**
	 * Delay order.
	 *
	 * Delay the order and payment if not already delayed.
	 *
	 * @param \WC_Order             $order The order.
	 * @param Sveapafi_Payment $payment The payment.
	 *
	 * @throws Sveapafi_Gateway_Exception
	 * @since 2.0.2
	 */
	protected function order_delay($order, $payment)
	{
		if (!$payment->is_delayed()) {
			$payment->delayed();
		}
	}

	/**
	 * Complete order.
	 *
	 * Completes the order and payment if not already completed.
	 *
	 * @param \WC_Order             $order The order.
	 * @param Sveapafi_Payment $payment The payment.
	 *
	 * @throws Sveapafi_Gateway_Exception
	 * @since 2.0.2
	 */
	protected function order_complete($order, $payment)
	{
		if (!$this->is_order_paid($order)) {
			$order->payment_complete($payment->get_payment_id());
		}

		if (!$payment->is_completed()) {
			$this->add_surcharge($payment, $order);
			$payment->complete();
		}
	}


	/**
	 * Handles the order status change event
	 *
	 * @param int    $order_id The order id.
	 * @param string $old_status The old status.
	 * @param array  $new_status The new status.
	 *
	 * @since 2.1.2
	 */
	public function order_status_changed_event($order_id, $old_status, $new_status)
	{

		if ($old_status === $new_status) {
			return;
		}

		$order = wc_get_order($order_id);
		$payment = new Sveapafi_Payment($order->get_id());

		if (empty($payment->get_payment_id())) {
			return;
		}

		$option = $this->get_option(
			'maksuturva_send_delivery_information_status'
		);

		if (!is_string($option)) {
			return;
		}

		// addDelivery info already triggered, skip backend call
		if ($order->get_meta('_svea_add_deliveryinfo_triggered')) {
			return;
		}

		$sendDeliveryInformationToSveaStatus = preg_replace('/^wc-/', '', $option);

		if ($new_status === $sendDeliveryInformationToSveaStatus) {
			$selectedPayments = $this->get_option(
				'maksuturva_send_delivery_for_specific_payments'
			);

			if (!empty($selectedPayments)) {
				$selectedPaymentsArray = explode(',', str_ireplace(' ', '', $selectedPayments));

				if (!empty($order) && !empty($order->get_payment_method())) {
					$paymentMethod = $payment->get_payment_method();

					if (!empty($paymentMethod) && !in_array($paymentMethod, $selectedPaymentsArray)) {
						return;
					}
				}
			}

			// use meta info to trigger this function only once per status change
			$order->update_meta_data('_svea_add_deliveryinfo_triggered', 'yes');
			$order->save();

			$deliveryHandler = new Sveapafi_Svea_Delivery_Handler($this, $order_id);
			$deliveryHandler->send_delivery_info();
		}
	}

	/**
	 * Renders a template file.
	 *
	 * The file is expected to be located in the plugin "templates" directory. If the domain is given,
	 * the template file is expected to be located in the "templates/<domain>" directory.
	 *
	 * @since  2.0.0
	 * @access protected
	 *
	 * @param string $template The name of the template.
	 * @param string $domain   The "domain" the template belongs to. Subdirectory under /templates/.
	 * @param array  $data     The data to pass to the template file.
	 */
	public function render($template, $domain, array $data = array())
	{
		Sveapafi_Maksuturva::get_instance()->render($template, $domain, $data);
	}
}
