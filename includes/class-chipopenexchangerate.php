<?php
/**
 * Open Exchange Rate API provider.
 *
 * @package   CHIP_Woo_Convert_Currency
 * @author    Chip In Sdn Bhd
 * @license   GPL-3.0-or-later
 * @link      https://chip-in.asia
 * @since     1.0.0
 */

/**
 * OER exchange rate provider.
 *
 * @package CHIP_Woo_Convert_Currency
 * @since   1.0.0
 */
class ChipOpenExchangeRate {

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 * @var   ChipOpenExchangeRate|null
	 */
	private static $instance = null;

	/**
	 * Application ID (API key).
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	private $app_id;

	/**
	 * OER API endpoint.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const URL = 'https://openexchangerates.org/api/latest.json';

	/**
	 * Get the singleton instance.
	 *
	 * @since 1.0.0
	 * @param string $oer_key Open Exchange Rate API key.
	 * @return ChipOpenExchangeRate
	 */
	public static function get_instance( $oer_key ) {
		if ( null === self::$instance ) {
			self::$instance = new ChipOpenExchangeRate( $oer_key );
		}

		return self::$instance;
	}

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 * @param string $app_id Application ID (API key).
	 */
	public function __construct( $app_id ) {
		$this->app_id = $app_id;
	}

	/**
	 * Fetch exchange rates for the given currency.
	 *
	 * @since 1.0.0
	 * @param string $woocommerce_currency WooCommerce base currency.
	 * @return string|false JSON-encoded rates or false on failure.
	 */
	public function get_rates( $woocommerce_currency ) {
		$transient_key = $this->get_transient_key( $woocommerce_currency );
		$rates         = get_transient( $transient_key );

		if ( false === $rates ) {
			$query    = http_build_query( $this->get_query_params( $woocommerce_currency ) );
			$response = wp_safe_remote_get( self::URL . "?{$query}" );

			if ( is_wp_error( $response ) ) {
				return false;
			}

			$rates       = wp_remote_retrieve_body( $response );
			$check_rates = json_decode( $rates );

			// Cache only a payload that actually carries the MYR rate. The old
			// check tested the response body for WP_Error (always false) and
			// read $check_rates->error without checking the decoded value, so
			// an error payload or an HTML error page could be cached for the
			// whole TTL and break every checkout until it expired.
			if ( ! is_object( $check_rates ) || empty( $check_rates->rates->MYR ) || ! is_numeric( $check_rates->rates->MYR ) ) {
				return false;
			}

			$transient_timeout = apply_filters( 'wc_chip_currency_provider_refresh_minutes', 30 );
			set_transient( $transient_key, $rates, MINUTE_IN_SECONDS * $transient_timeout );
		}

		return $rates;
	}

	/**
	 * Build the transient key for a base currency.
	 *
	 * The cached payload only holds the MYR rate for one base currency, so it
	 * must be keyed by that currency. A single shared key served the first
	 * requested currency's rate to every later currency (store currency
	 * change, currency switcher), converting amounts with the wrong rate.
	 *
	 * @since 1.3.4
	 * @param string $currency Base currency.
	 * @return string
	 */
	private function get_transient_key( $currency ) {
		return 'wc_chip_amount_converter_oer_' . strtoupper( (string) $currency );
	}

	/**
	 * Build query parameters for the OER API.
	 *
	 * @since 1.0.0
	 * @param string $base Base currency.
	 * @return array
	 */
	private function get_query_params( $base = 'USD' ) {
		return array(
			'base'    => $base,
			'symbols' => 'MYR',
			'app_id'  => $this->app_id,
		);
	}

	/**
	 * Delete the cached transient.
	 *
	 * Clears the key for the active store currency plus the legacy shared key
	 * kept around from versions before the cache was keyed by currency.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function delete_transient() {
		delete_transient( 'wc_chip_amount_converter_oer' );
		delete_transient( $this->get_transient_key( get_woocommerce_currency() ) );
	}
}
