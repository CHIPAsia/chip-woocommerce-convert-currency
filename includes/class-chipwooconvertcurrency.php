<?php
/**
 * Main plugin class file.
 *
 * @package   CHIP_Woo_Convert_Currency
 * @author    Chip In Sdn Bhd
 * @license   GPL-3.0-or-later
 * @link      https://chip-in.asia
 * @since     1.0.0
 */

/**
 * Main plugin class.
 *
 * @package CHIP_Woo_Convert_Currency
 * @since   1.0.0
 */
class ChipWooConvertCurrency {

	/**
	 * Order meta holding the amounts this plugin sent to the gateway, one entry
	 * per purchase attempt.
	 *
	 * CHIP for WooCommerce compares a paid purchase with the order before it
	 * completes it, and a converted purchase carries a different amount and
	 * currency than the order, so the record below is what lets it confirm the
	 * figures instead of leaving a paid order on hold.
	 *
	 * @since 1.3.4
	 * @var   string
	 */
	const CONVERTED_AMOUNTS_META = '_chip_convert_currency_amounts';

	/**
	 * How many purchase attempts to keep per order.
	 *
	 * A customer can retry payment; a delayed callback for an earlier attempt
	 * still has to match, so the entries are appended rather than replaced.
	 *
	 * @since 1.3.4
	 * @var   int
	 */
	const CONVERTED_AMOUNTS_LIMIT = 10;

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 * @var   ChipWooConvertCurrency|null
	 */
	private static $instance = null;

	/**
	 * Exchange rate provider instance.
	 *
	 * @since 1.0.0
	 * @var   object|null
	 */
	private $provider;

	/**
	 * Percentage charge multiplier.
	 *
	 * @since 1.0.0
	 * @var   float
	 */
	private $charge_percent;

	/**
	 * Fixed charge in cents.
	 *
	 * @since 1.0.0
	 * @var   int
	 */
	private $charge_fixed_cent;

	/**
	 * Get the singleton instance.
	 *
	 * @since 1.0.0
	 * @return ChipWooConvertCurrency
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new ChipWooConvertCurrency();
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->includes();
		$this->actions();

		$this->set_currency_provider();
		$this->set_charge_percent();
		$this->set_charge_fixed_cent();

		$this->add_repetitive_hooks();
		$this->add_action_links();
	}

	/**
	 * Register WordPress actions.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function actions() {
		add_action( 'init', array( $this, 'register_scripts' ) );
		add_action( 'woocommerce_settings_save_general', array( $this, 'remove_transient' ) );

		add_action(
			'before_woocommerce_init',
			function () {
				if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
					\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', CHIP_WCC_FILE, true );
				}
			}
		);
	}

	/**
	 * Include admin files when in admin context.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function includes() {
		if ( is_admin() ) {
			$includes_dir = plugin_dir_path( CHIP_WCC_FILE ) . 'includes/admin/';
			include $includes_dir . 'class-currencysettings.php';
		}
	}

	/**
	 * Register admin scripts.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_scripts() {
		wp_register_script(
			'wcc-admin-settings',
			trailingslashit( CHIP_WCC_URL ) . 'assets/js/admin/currency-settings.js',
			array( 'jquery' ),
			CHIP_WCC_MODULE_VERSION,
			false
		);
	}

	/**
	 * Add "Settings" link on the plugins page.
	 *
	 * @since 1.3.0
	 * @return void
	 */
	public function add_action_links() {
		add_filter(
			'plugin_action_links_' . CHIP_WCC_BASENAME,
			function ( $links ) {
				$settings_link = sprintf(
					'<a href="%s">%s</a>',
					esc_url( admin_url( 'admin.php?page=wc-settings&tab=general' ) ),
					esc_html__( 'Settings', 'chip-woo-convert-currency' )
				);
				array_unshift( $links, $settings_link );
				return $links;
			}
		);
	}

	/**
	 * Attach hooks for all CHIP gateway instances.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	private function add_repetitive_hooks() {
		$chip_ids = array( 'wc_gateway_chip', 'wc_gateway_chip_2', 'wc_gateway_chip_3', 'wc_gateway_chip_4', 'wc_gateway_chip_5', 'wc_gateway_chip_6' );

		foreach ( $chip_ids as $chip_id ) {
			// New chip_ prefixed hooks for v2.x compatibility. The legacy
			// wc_ prefixed hooks are intentionally NOT registered: CHIP for
			// WooCommerce 2.0+ fires _deprecated_hook() whenever a wc_ hook
			// has listeners, spamming deprecation notices on every request.
			add_filter( "chip_{$chip_id}_purchase_params", array( $this, 'purchase_parameter' ), 10, 2 );
			add_filter( "chip_{$chip_id}_supported_currencies", array( $this, 'apply_base_currency' ) );
			add_filter( "chip_{$chip_id}_purchase_currency", array( $this, 'apply_myr_currency' ) );
			add_filter( "chip_{$chip_id}_can_refund_order", array( $this, 'can_refund_order' ), 10, 3 );
			add_filter( "chip_{$chip_id}_payment_matches_order_amount", array( $this, 'payment_matches_order_amount' ), 10, 4 );
		}

		// WooCommerce Blocks: inject supported currencies so canMakePayment doesn't hide the gateway.
		add_filter( 'chip_blocks_payment_method_data', array( $this, 'blocks_payment_method_data' ), 10, 3 );
	}

	/**
	 * Disable refunds for converted orders.
	 *
	 * Refunds are disabled because the converted amounts make automatic refund
	 * processing unsafe.
	 *
	 * @since 1.0.0
	 * @param bool               $can_refund_order Whether the order can be refunded.
	 * @param WC_Order           $order            Order object.
	 * @param WC_Payment_Gateway $gateway     Payment gateway instance.
	 * @return bool
	 */
	public function can_refund_order( $can_refund_order, $order, $gateway ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $gateway kept for filter signature compatibility.
		// Only disable refunds for orders that used currency conversion
		// (i.e. the order's currency is not MYR). MYR orders are refunded
		// normally by the CHIP gateway.
		if ( 'MYR' !== $order->get_currency() ) {
			return false;
		}

		return $can_refund_order;
	}

	/**
	 * Inject supported currencies into WooCommerce Blocks payment data.
	 *
	 * @since 1.3.0
	 * @param array  $payment_method_data Payment method data.
	 * @param string $name                Gateway name.
	 * @param object $gateway             Gateway instance.
	 * @return array
	 */
	public function blocks_payment_method_data( $payment_method_data, $name, $gateway ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$chip_ids = array( 'wc_gateway_chip', 'wc_gateway_chip_2', 'wc_gateway_chip_3', 'wc_gateway_chip_4', 'wc_gateway_chip_5', 'wc_gateway_chip_6' );

		if ( in_array( $name, $chip_ids, true ) ) {
			$payment_method_data['supported_currencies'] = $this->apply_base_currency( array( 'MYR' ) );
		}

		return $payment_method_data;
	}

	/**
	 * Set the exchange rate provider.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function set_currency_provider() {
		$provider_option = get_option( 'chip_wcc_options' );

		if ( 'fixedrate' === $provider_option ) {
			$this->provider = null;
		} elseif ( 'oer' === $provider_option && get_option( 'wcc_oer_key' ) ) {
			require_once plugin_dir_path( CHIP_WCC_FILE ) . 'includes/class-chipopenexchangerate.php';
			$this->provider = ChipOpenExchangeRate::get_instance( get_option( 'wcc_oer_key' ) );
		} else {
			require_once plugin_dir_path( CHIP_WCC_FILE ) . 'includes/class-chipbnmapi.php';
			$this->provider = ChipBNMAPI::get_instance();
		}
	}

	/**
	 * Set the percentage charge multiplier.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function set_charge_percent() {
		$percentage = get_option( 'wcc_percentage_rate' );

		if ( $percentage ) {
			// A negative percentage would shrink the charged amount, so it is
			// clamped instead of trusting whatever the settings form stored.
			$this->charge_percent = ( max( 0.0, (float) $percentage ) / 100.0 ) + 1.0;
		} else {
			$this->charge_percent = 1;
		}
	}

	/**
	 * Set the fixed charge in cents.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function set_charge_fixed_cent() {
		$fixed = get_option( 'wcc_fixed_charge' );

		if ( $fixed ) {
			$this->charge_fixed_cent = max( 0, (int) $fixed );
		} else {
			$this->charge_fixed_cent = 0;
		}
	}

	/**
	 * Convert purchase parameters to MYR.
	 *
	 * @since 1.0.0
	 * @param array              $params  Purchase parameters.
	 * @param WC_Payment_Gateway $gateway Payment gateway.
	 * @return array
	 * @throws Exception If conversion rate cannot be retrieved.
	 */
	public function purchase_parameter( $params, $gateway ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		if ( ! isset( $params['purchase']['currency'] ) ) {
			return $params;
		}

		// Normalised once: the currency arrives from the gateway (which reads it
		// off the order) and every comparison below is upper-case.
		$params['purchase']['currency'] = strtoupper( (string) $params['purchase']['currency'] );

		if ( 'MYR' === $params['purchase']['currency'] ) {
			return $params;
		}

		try {
			// Convert with the currency actually being charged. The store currency
			// is not necessarily the currency of the amount (order-pay, currency
			// switchers, manually created orders), and using the wrong base rate
			// silently under- or over-charges the buyer.
			$conversion_rate = $this->get_current_conversion( $params['purchase']['currency'] );

			if ( isset( $params['purchase']['products'] ) && is_array( $params['purchase']['products'] ) ) {
				foreach ( $params['purchase']['products'] as $index => $product ) {
					if ( ! isset( $product['price'] ) || ! is_numeric( $product['price'] ) ) {
						continue;
					}

					$params['purchase']['products'][ $index ]['price'] = $this->convert_amount( $product['price'], $conversion_rate );
				}
			}

			if ( isset( $params['purchase']['total_override'] ) && is_numeric( $params['purchase']['total_override'] ) ) {
				$params['purchase']['total_override'] = $this->convert_amount( $params['purchase']['total_override'], $conversion_rate, true );
			}

			// `total` is the sum of the line items when the gateway sends it, so it
			// gets the rate and the percentage charge but not the order-level fixed
			// charge, which is applied once on `total_override`. It still has to be
			// converted: the purchase currency is forced to MYR below, and an amount
			// left in the source currency would be charged as the same number of
			// ringgit.
			if ( isset( $params['purchase']['total'] ) && is_numeric( $params['purchase']['total'] ) ) {
				$params['purchase']['total'] = $this->convert_amount( $params['purchase']['total'], $conversion_rate );
			}
		} catch ( Exception $exception ) {
			// Checkout shows the message as a notice, but a subscription renewal is
			// charged inside Action Scheduler, where nothing displays it and the
			// order simply stops. Log the reason before the throw so a misconfigured
			// store can see why its payments stopped.
			if ( function_exists( 'wc_get_logger' ) ) {
				wc_get_logger()->error(
					sprintf(
						'Currency conversion failed for order %s: %s',
						isset( $params['reference'] ) && is_scalar( $params['reference'] ) ? (string) $params['reference'] : '(unknown)',
						$exception->getMessage()
					),
					array( 'source' => 'chip-woo-convert-currency' )
				);
			}

			throw $exception;
		}

		$params['purchase']['currency'] = 'MYR';

		// Remember what was sent, so the gateway's amount check can confirm this
		// purchase later instead of holding a paid order.
		$this->record_converted_amount( $params );

		return $params;
	}

	/**
	 * Record the amount and currency this plugin sent to the gateway for an order.
	 *
	 * The gateway compares a paid purchase with the order before completing it, and
	 * a converted purchase never matches: the amount is in MYR and the order is in
	 * the store currency. The purchase is created after this filter runs, so the
	 * figures are recorded here and checked when the callback arrives.
	 *
	 * Every attempt is kept, because a customer who retries leaves an earlier
	 * purchase behind that can still be paid later. Each attempt also records the
	 * order total it was created for, so an attempt stops matching once the order
	 * has been re-priced.
	 *
	 * @since 1.3.4
	 * @param array $params Purchase parameters after conversion.
	 * @return void
	 */
	private function record_converted_amount( $params ) {
		if ( ! isset( $params['reference'] ) || ! is_scalar( $params['reference'] ) ) {
			return;
		}

		$order_id = absint( $params['reference'] );

		if ( $order_id <= 0 || ! function_exists( 'wc_get_order' ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order ) {
			return;
		}

		// A subscription payment-method change uses the subscription id as the
		// reference, and no payment is confirmed against its recorded amounts.
		if ( class_exists( 'WC_Subscription' ) && $order instanceof WC_Subscription ) {
			return;
		}

		$total = null;

		foreach ( array( 'total_override', 'total' ) as $field ) {
			if ( isset( $params['purchase'][ $field ] ) && is_numeric( $params['purchase'][ $field ] ) ) {
				$total = (int) $params['purchase'][ $field ];
				break;
			}
		}

		if ( null === $total || 0 === $total ) {
			// No amount is charged, so there is nothing to confirm later.
			return;
		}

		$attempts = $order->get_meta( self::CONVERTED_AMOUNTS_META );
		$attempts = is_array( $attempts ) ? $attempts : array();

		$attempts[] = array(
			'total'           => $total,
			'currency'        => strtoupper( (string) $params['purchase']['currency'] ),
			// The order total this attempt was created for, in the order's own
			// currency. The match below only accepts an attempt while the order
			// still totals this amount.
			'source_total'    => $this->get_order_total_in_cents( $order ),
			'source_currency' => $this->get_order_currency( $order ),
		);

		$order->update_meta_data( self::CONVERTED_AMOUNTS_META, array_slice( $attempts, -self::CONVERTED_AMOUNTS_LIMIT ) );
		$order->save();
	}

	/**
	 * Confirm a paid purchase against the figures this plugin sent for that order.
	 *
	 * Hooked to `chip_<gateway id>_payment_matches_order_amount`. Without this, the
	 * gateway's own comparison fails for every converted order and the order stays
	 * on hold. The gateway's verdict is kept when this plugin never converted the
	 * order, when the purchase does not match anything recorded, or when the order
	 * total changed after the recorded attempt was created.
	 *
	 * @since 1.3.4
	 * @param true|WP_Error      $check   Result of the gateway's comparison.
	 * @param array              $payment Decoded purchase payload.
	 * @param WC_Order           $order   Order the purchase is completing.
	 * @param WC_Payment_Gateway $gateway Gateway instance.
	 * @return true|WP_Error
	 */
	public function payment_matches_order_amount( $check, $payment, $order, $gateway = null ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $gateway kept for filter signature compatibility.
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_meta' ) ) {
			return $check;
		}

		$attempts = $order->get_meta( self::CONVERTED_AMOUNTS_META );

		if ( ! is_array( $attempts ) || empty( $attempts ) ) {
			// This plugin did not convert this order: the gateway's verdict stands.
			return $check;
		}

		$currency = isset( $payment['purchase']['currency'] ) && is_scalar( $payment['purchase']['currency'] )
			? strtoupper( (string) $payment['purchase']['currency'] )
			: '';

		$totals = array();

		foreach ( array( 'total_override', 'total' ) as $field ) {
			if ( isset( $payment['purchase'][ $field ] ) && is_numeric( $payment['purchase'][ $field ] ) ) {
				$totals[] = (int) $payment['purchase'][ $field ];
			}
		}

		$current_total    = $this->get_order_total_in_cents( $order );
		$current_currency = $this->get_order_currency( $order );

		foreach ( $attempts as $attempt ) {
			if ( ! is_array( $attempt ) || ! isset( $attempt['total'], $attempt['currency'] ) ) {
				continue;
			}

			// An attempt is only accepted while the order still totals what it was
			// created for. An attempt recorded before this binding existed, or taken
			// at a different total or currency, is ignored and the gateway's own
			// verdict applies.
			if (
				! isset( $attempt['source_total'], $attempt['source_currency'] )
				|| null === $current_total
				|| (int) $attempt['source_total'] !== $current_total
				|| strtoupper( (string) $attempt['source_currency'] ) !== $current_currency
			) {
				continue;
			}

			if ( strtoupper( (string) $attempt['currency'] ) === $currency && in_array( (int) $attempt['total'], $totals, true ) ) {
				return true;
			}
		}

		return $check;
	}

	/**
	 * Order total in integer cents, in the order's own currency.
	 *
	 * @since 1.3.5
	 * @param object $order Order object.
	 * @return int|null Null when the order cannot report a total.
	 */
	private function get_order_total_in_cents( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_total' ) ) {
			return null;
		}

		return (int) round( (float) $order->get_total() * 100 );
	}

	/**
	 * Order currency, upper-case.
	 *
	 * @since 1.3.5
	 * @param object $order Order object.
	 * @return string
	 */
	private function get_order_currency( $order ) {
		if ( ! is_object( $order ) || ! method_exists( $order, 'get_currency' ) ) {
			return '';
		}

		return strtoupper( (string) $order->get_currency() );
	}

	/**
	 * Convert a single amount to MYR.
	 *
	 * Amounts are returned as integer cents, which is the unit the CHIP API
	 * expects. The fixed charge is an order level fee: applying it to every
	 * line item (and therefore once per unit) inflated the item breakdown, and
	 * it turned a legitimate zero amount (free trial, tokenization only
	 * purchase) into a chargeable one.
	 *
	 * @since 1.3.4
	 * @param int|float|string $amount                Amount in the source currency (cents).
	 * @param float            $conversion_rate       Conversion rate to MYR.
	 * @param bool             $include_fixed_charge  Whether to add the fixed charge.
	 * @return int
	 */
	private function convert_amount( $amount, $conversion_rate, $include_fixed_charge = false ) {
		$converted = (float) $amount * (float) $conversion_rate * $this->charge_percent;

		if ( $include_fixed_charge && 0 < (float) $amount ) {
			$converted += $this->charge_fixed_cent;
		}

		return (int) round( $converted );
	}

	/**
	 * Force purchase currency to MYR.
	 *
	 * @since 1.0.0
	 * @param string $currency Current currency.
	 * @return string
	 */
	public function apply_myr_currency( $currency ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		return 'MYR';
	}

	/**
	 * Declare supported currencies based on the active provider.
	 *
	 * @since 1.0.0
	 * @param array $currency List of supported currencies.
	 * @return array
	 */
	public function apply_base_currency( $currency ) {
		// OER converts any of the currencies below. With a fixed rate the
		// merchant supplies the rate, so every currency is convertible too -
		// the README tells merchants to ignore the provider currency list in
		// that case. Listing MYR only made the gateway report itself as
		// unavailable (enabled = no) on every store whose currency is not MYR,
		// which disabled the fixed rate feature entirely.
		if ( $this->provider instanceof ChipOpenExchangeRate || null === $this->provider ) {
			$currency[] = 'AED';
			$currency[] = 'AFN';
			$currency[] = 'ALL';
			$currency[] = 'AMD';
			$currency[] = 'ANG';
			$currency[] = 'AOA';
			$currency[] = 'ARS';
			$currency[] = 'AUD';
			$currency[] = 'AWG';
			$currency[] = 'AZN';
			$currency[] = 'BAM';
			$currency[] = 'BBD';
			$currency[] = 'BDT';
			$currency[] = 'BGN';
			$currency[] = 'BHD';
			$currency[] = 'BIF';
			$currency[] = 'BMD';
			$currency[] = 'BND';
			$currency[] = 'BOB';
			$currency[] = 'BRL';
			$currency[] = 'BSD';
			$currency[] = 'BTC';
			$currency[] = 'BTN';
			$currency[] = 'BWP';
			$currency[] = 'BYN';
			$currency[] = 'BZD';
			$currency[] = 'CAD';
			$currency[] = 'CDF';
			$currency[] = 'CHF';
			$currency[] = 'CLF';
			$currency[] = 'CLP';
			$currency[] = 'CNH';
			$currency[] = 'CNY';
			$currency[] = 'COP';
			$currency[] = 'CRC';
			$currency[] = 'CUC';
			$currency[] = 'CUP';
			$currency[] = 'CVE';
			$currency[] = 'CZK';
			$currency[] = 'DJF';
			$currency[] = 'DKK';
			$currency[] = 'DOP';
			$currency[] = 'DZD';
			$currency[] = 'EGP';
			$currency[] = 'ERN';
			$currency[] = 'ETB';
			$currency[] = 'EUR';
			$currency[] = 'FJD';
			$currency[] = 'FKP';
			$currency[] = 'GBP';
			$currency[] = 'GEL';
			$currency[] = 'GGP';
			$currency[] = 'GHS';
			$currency[] = 'GIP';
			$currency[] = 'GMD';
			$currency[] = 'GNF';
			$currency[] = 'GTQ';
			$currency[] = 'GYD';
			$currency[] = 'HKD';
			$currency[] = 'HNL';
			$currency[] = 'HRK';
			$currency[] = 'HTG';
			$currency[] = 'HUF';
			$currency[] = 'IDR';
			$currency[] = 'ILS';
			$currency[] = 'IMP';
			$currency[] = 'INR';
			$currency[] = 'IQD';
			$currency[] = 'IRR';
			$currency[] = 'ISK';
			$currency[] = 'JEP';
			$currency[] = 'JMD';
			$currency[] = 'JOD';
			$currency[] = 'JPY';
			$currency[] = 'KES';
			$currency[] = 'KGS';
			$currency[] = 'KHR';
			$currency[] = 'KMF';
			$currency[] = 'KPW';
			$currency[] = 'KRW';
			$currency[] = 'KWD';
			$currency[] = 'KYD';
			$currency[] = 'KZT';
			$currency[] = 'LAK';
			$currency[] = 'LBP';
			$currency[] = 'LKR';
			$currency[] = 'LRD';
			$currency[] = 'LSL';
			$currency[] = 'LYD';
			$currency[] = 'MAD';
			$currency[] = 'MDL';
			$currency[] = 'MGA';
			$currency[] = 'MKD';
			$currency[] = 'MMK';
			$currency[] = 'MNT';
			$currency[] = 'MOP';
			$currency[] = 'MRU';
			$currency[] = 'MUR';
			$currency[] = 'MVR';
			$currency[] = 'MWK';
			$currency[] = 'MXN';
			$currency[] = 'MYR';
			$currency[] = 'MZN';
			$currency[] = 'NAD';
			$currency[] = 'NGN';
			$currency[] = 'NIO';
			$currency[] = 'NOK';
			$currency[] = 'NPR';
			$currency[] = 'NZD';
			$currency[] = 'OMR';
			$currency[] = 'PAB';
			$currency[] = 'PEN';
			$currency[] = 'PGK';
			$currency[] = 'PHP';
			$currency[] = 'PKR';
			$currency[] = 'PLN';
			$currency[] = 'PYG';
			$currency[] = 'QAR';
			$currency[] = 'RON';
			$currency[] = 'RSD';
			$currency[] = 'RUB';
			$currency[] = 'RWF';
			$currency[] = 'SAR';
			$currency[] = 'SBD';
			$currency[] = 'SCR';
			$currency[] = 'SDG';
			$currency[] = 'SEK';
			$currency[] = 'SGD';
			$currency[] = 'SHP';
			$currency[] = 'SLL';
			$currency[] = 'SOS';
			$currency[] = 'SRD';
			$currency[] = 'SSP';
			$currency[] = 'STD';
			$currency[] = 'STN';
			$currency[] = 'SVC';
			$currency[] = 'SYP';
			$currency[] = 'SZL';
			$currency[] = 'THB';
			$currency[] = 'TJS';
			$currency[] = 'TMT';
			$currency[] = 'TND';
			$currency[] = 'TOP';
			$currency[] = 'TRY';
			$currency[] = 'TTD';
			$currency[] = 'TWD';
			$currency[] = 'TZS';
			$currency[] = 'UAH';
			$currency[] = 'UGX';
			$currency[] = 'USD';
			$currency[] = 'UYU';
			$currency[] = 'UZS';
			$currency[] = 'VES';
			$currency[] = 'VND';
			$currency[] = 'VUV';
			$currency[] = 'WST';
			$currency[] = 'XAF';
			$currency[] = 'XAG';
			$currency[] = 'XAU';
			$currency[] = 'XCD';
			$currency[] = 'XDR';
			$currency[] = 'XOF';
			$currency[] = 'XPD';
			$currency[] = 'XPF';
			$currency[] = 'XPT';
			$currency[] = 'YER';
			$currency[] = 'ZAR';
			$currency[] = 'ZMW';
			$currency[] = 'ZWL';
		} elseif ( $this->provider instanceof ChipBNMAPI ) {
			$currency[] = 'JPY';
			$currency[] = 'AED';
			$currency[] = 'AUD';
			$currency[] = 'BND';
			$currency[] = 'CAD';
			$currency[] = 'CHF';
			$currency[] = 'CNY';
			$currency[] = 'EGP';
			$currency[] = 'EUR';
			$currency[] = 'GBP';
			$currency[] = 'HKD';
			$currency[] = 'IDR';
			$currency[] = 'INR';
			$currency[] = 'KHR';
			$currency[] = 'KRW';
			$currency[] = 'MMK';
			$currency[] = 'NPR';
			$currency[] = 'NZD';
			$currency[] = 'PHP';
			$currency[] = 'PKR';
			$currency[] = 'SAR';
			$currency[] = 'SGD';
			$currency[] = 'THB';
			$currency[] = 'TWD';
			$currency[] = 'USD';
			$currency[] = 'VND';
			$currency[] = 'SDR';
		}

		return $currency;
	}

	/**
	 * Get the current conversion rate to MYR.
	 *
	 * @since 1.0.0
	 * @param string|null $currency Currency the amount is expressed in. Defaults to the store currency.
	 * @return float|int Conversion rate.
	 * @throws Exception If the rate cannot be retrieved or is not usable.
	 */
	public function get_current_conversion( $currency = null ) {
		$currency = ( is_string( $currency ) && '' !== $currency ) ? strtoupper( $currency ) : strtoupper( (string) get_woocommerce_currency() );

		if ( null === $this->provider ) {
			// The fixed rate is a single number typed by the merchant, so it only
			// means something for the store's own currency. Applying it to another
			// currency (a currency switcher on top of a fixed rate) converts the
			// amount with a rate that was never meant for it.
			if ( strtoupper( (string) get_woocommerce_currency() ) !== $currency ) {
				throw new Exception(
					sprintf(
						/* translators: %1$s: currency requested, %2$s: store currency. */
						esc_html__( 'A fixed rate can only be used for the store currency (%2$s), but %1$s was requested', 'chip-woo-convert-currency' ),
						esc_html( $currency ),
						esc_html( strtoupper( (string) get_woocommerce_currency() ) )
					)
				);
			}

			// An empty or malformed fixed rate used to multiply every price by
			// 0, producing a zero value payment instead of an error.
			return $this->validate_conversion_rate( get_option( 'wcc_fixed_rate' ), $currency );
		}

		$rates = $this->provider->get_rates( $currency );
		$rates = json_decode( (string) $rates );

		if ( is_object( $rates ) && ! empty( $rates->base ) && isset( $rates->rates->MYR ) ) {
			// Fail closed when the payload is for another currency: using it
			// would convert the amount with the wrong rate.
			if ( strtoupper( (string) $rates->base ) !== $currency ) {
				throw new Exception(
					sprintf(
						/* translators: %1$s: currency code returned by the provider, %2$s: currency code requested. */
						esc_html__( 'Exchange rate is for %1$s but %2$s was requested', 'chip-woo-convert-currency' ),
						esc_html( (string) $rates->base ),
						esc_html( $currency )
					)
				);
			}

			return $this->validate_conversion_rate( $rates->rates->MYR, $currency );
		}

		throw new Exception( esc_html__( 'Unable to get currency conversion rates', 'chip-woo-convert-currency' ) );
	}

	/**
	 * Ensure a conversion rate is a positive number.
	 *
	 * @since 1.3.4
	 * @param mixed  $rate     Rate as returned by an option or a provider.
	 * @param string $currency Currency code the rate applies to.
	 * @return float
	 * @throws Exception If the rate is missing, not numeric, or not positive.
	 */
	private function validate_conversion_rate( $rate, $currency ) {
		if ( ! is_numeric( $rate ) || 0 >= (float) $rate ) {
			throw new Exception(
				sprintf(
					/* translators: %s: currency code. */
					esc_html__( 'Unable to get a valid currency conversion rate for %s', 'chip-woo-convert-currency' ),
					esc_html( $currency )
				)
			);
		}

		return (float) $rate;
	}

	/**
	 * Clear the provider transient when WooCommerce general settings are saved.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function remove_transient() {
		if ( is_object( $this->provider ) && method_exists( $this->provider, 'delete_transient' ) ) {
			$this->provider->delete_transient();
		}
	}
}
