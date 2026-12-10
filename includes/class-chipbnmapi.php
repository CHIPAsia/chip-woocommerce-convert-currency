<?php
/**
 * Bank Negara Malaysia API provider.
 *
 * @package   CHIP_Woo_Convert_Currency
 * @author    Chip In Sdn Bhd
 * @license   GPL-3.0-or-later
 * @link      https://chip-in.asia
 * @since     1.0.0
 */

/**
 * BNM exchange rate provider.
 *
 * @package CHIP_Woo_Convert_Currency
 * @since   1.0.0
 */
class ChipBNMAPI {

	/**
	 * Singleton instance.
	 *
	 * @since 1.0.0
	 * @var   ChipBNMAPI|null
	 */
	private static $instance = null;

	/**
	 * BNM API endpoint.
	 *
	 * @since 1.0.0
	 * @var   string
	 */
	const URL = 'https://api.bnm.gov.my/public/exchange-rate';

	/**
	 * How long a failed lookup is remembered, in seconds.
	 *
	 * Keeps a provider outage from turning every checkout into another outbound
	 * request. The next attempt after this window goes to the provider again.
	 *
	 * @since 1.3.5
	 * @var   int
	 */
	const FAILURE_CACHE_TTL = 60;

	/**
	 * Get the singleton instance.
	 *
	 * @since 1.0.0
	 * @return ChipBNMAPI
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new ChipBNMAPI();
		}

		return self::$instance;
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
		$json_rates    = get_transient( $transient_key );

		if ( false !== $json_rates ) {
			return $json_rates;
		}

		// A lookup that just failed is not repeated on every request: during a
		// provider outage every checkout would otherwise make its own outbound
		// call and wait for the timeout.
		$failure_key = $this->get_failure_key( $woocommerce_currency );

		if ( false !== get_transient( $failure_key ) ) {
			return false;
		}

		// BNM doesn't accept a User-Agent. Thus, it must be set to null.
		$header = array(
			'Accept'     => 'application/vnd.BNM.API.v1+json',
			'User-Agent' => null,
		);

		$base  = strtoupper( (string) $woocommerce_currency );
		$query = http_build_query( $this->get_query_params() );
		$rates = wp_remote_retrieve_body(
			wp_safe_remote_get(
				self::URL . "?{$query}",
				array(
					'headers' => $header,
				)
			)
		);

		$array_return = json_decode( $rates, true );

		$display = null;
		if ( isset( $array_return['data'] ) && is_array( $array_return['data'] ) ) {
			foreach ( $array_return['data'] as $value ) {
				if ( in_array( $base, $value, true ) ) {
					$display = $value;
					break;
				}
			}
		}

		// Validate display data before using it.
		if (
			null === $display
			|| ! isset( $display['currency_code'] )
			|| ! isset( $display['rate']['selling_rate'] )
			|| ! isset( $display['unit'] )
			|| ! is_numeric( $display['unit'] )
			|| 0 >= (float) $display['unit']
			|| ! is_numeric( $display['rate']['selling_rate'] )
		) {
			set_transient( $failure_key, 1, self::FAILURE_CACHE_TTL );

			return false;
		}

		$check_rates = array(
			'base'  => $display['currency_code'],
			'rates' => array(
				'MYR' => $display['rate']['selling_rate'] / $display['unit'],
			),
		);

		$json_rates = wp_json_encode( $check_rates );

		// Cache only on success.
		$transient_timeout = apply_filters( 'wc_chip_currency_provider_refresh_minutes', 30 );
		set_transient( $transient_key, $json_rates, MINUTE_IN_SECONDS * $transient_timeout );
		delete_transient( $failure_key );

		return $json_rates;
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
		return 'wc_chip_amount_converter_bnm_' . strtoupper( (string) $currency );
	}

	/**
	 * Build the key that remembers a failed lookup for a base currency.
	 *
	 * @since 1.3.5
	 * @param string $currency Base currency.
	 * @return string
	 */
	private function get_failure_key( $currency ) {
		return 'wc_chip_amount_converter_bnm_failure_' . strtoupper( (string) $currency );
	}

	/**
	 * Currency codes whose cached rates may need clearing.
	 *
	 * The cache is keyed by base currency and a currency switcher can request a
	 * currency other than the store's, so clearing only the store currency would
	 * leave the others until their TTL. The WooCommerce currency list covers
	 * every code this plugin can be asked to convert.
	 *
	 * @since 1.3.5
	 * @return string[]
	 */
	private function get_cached_currencies() {
		if ( function_exists( 'get_woocommerce_currencies' ) ) {
			return array_keys( get_woocommerce_currencies() );
		}

		return array( get_woocommerce_currency() );
	}

	/**
	 * Build query parameters for the BNM API.
	 *
	 * @since 1.0.0
	 * @return array
	 */
	private function get_query_params() {
		return array(
			'quote' => 'RM',
		);
	}

	/**
	 * Delete the cached rates and failure marks for every currency.
	 *
	 * Also clears the legacy shared key kept around from versions before the
	 * cache was keyed by currency.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function delete_transient() {
		delete_transient( 'wc_chip_amount_converter_bnm' );

		foreach ( $this->get_cached_currencies() as $currency ) {
			delete_transient( $this->get_transient_key( $currency ) );
			delete_transient( $this->get_failure_key( $currency ) );
		}
	}
}
