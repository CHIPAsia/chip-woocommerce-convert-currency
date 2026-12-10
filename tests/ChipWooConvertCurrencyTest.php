<?php
/**
 * Class ChipWooConvertCurrencyTest
 *
 * Unit tests for the CHIP Woo Convert Currency plugin.
 *
 * @package CHIP_Woo_Convert_Currency
 */

/**
 * Test case for ChipWooConvertCurrency class.
 */
class ChipWooConvertCurrencyTest extends PHPUnit\Framework\TestCase {

	/**
	 * Reset test options before each test.
	 */
	protected function setUp(): void {
		global $_test_options;
		$_test_options = array();
		unset( $GLOBALS['__wcc_test_response_body'] );
	}

	/**
	 * Helper to get the singleton instance.
	 *
	 * @return ChipWooConvertCurrency
	 */
	private function get_instance(): ChipWooConvertCurrency {
		return ChipWooConvertCurrency::get_instance();
	}

	/**
	 * Helper to set the provider on the singleton via reflection.
	 *
	 * @param mixed $provider Provider instance or null.
	 */
	private function set_provider( $provider ): void {
		$reflection = new ReflectionClass( 'ChipWooConvertCurrency' );
		$property   = $reflection->getProperty( 'provider' );
		$property->setAccessible( true );
		$property->setValue( $this->get_instance(), $provider );
	}

	/**
	 * Test that the main plugin constant is defined and matches the plugin header.
	 *
	 * The version must not be hard-coded here: `scripts/bump-version.sh` updates
	 * the header and the constant but knows nothing about this file, so a frozen
	 * literal turns every version bump into a red build. The assertion below is
	 * bump-proof - it checks the two places stay in sync, which is the property
	 * that actually matters (a mismatch means the plugin tells WordPress one
	 * version and its own code another).
	 */
	public function test_plugin_constant_defined() {
		$this->assertTrue( defined( 'CHIP_WCC_MODULE_VERSION' ), 'CHIP_WCC_MODULE_VERSION should be defined.' );

		$constant = constant( 'CHIP_WCC_MODULE_VERSION' );
		$this->assertMatchesRegularExpression(
			'/^v\d+\.\d+\.\d+$/',
			$constant,
			'CHIP_WCC_MODULE_VERSION should look like vX.Y.Z.'
		);

		$header = $this->read_plugin_header_version();
		$this->assertSame(
			$header,
			ltrim( $constant, 'v' ),
			'CHIP_WCC_MODULE_VERSION should match the plugin header Version (the constant carries a leading "v", the header does not).'
		);
	}

	/**
	 * Read the Version from the plugin file header.
	 *
	 * @return string Version as written in the header (e.g. "1.3.2").
	 */
	private function read_plugin_header_version(): string {
		$source = (string) file_get_contents( dirname( __DIR__ ) . '/chip-woo-convert-currency.php' );
		$this->assertSame(
			1,
			preg_match( '/^[ 	]*\*[ 	]+Version:[ 	]*([0-9]+\.[0-9]+\.[0-9]+)/m', $source, $matches ),
			'The plugin header should declare a "Version: X.Y.Z" line.'
		);

		return $matches[1];
	}

	/**
	 * Test that the main class exists.
	 */
	public function test_main_class_exists() {
		$this->assertTrue( class_exists( 'ChipWooConvertCurrency' ), 'ChipWooConvertCurrency class should be available.' );
	}

	/**
	 * Test that the BNM provider class exists.
	 */
	public function test_bnm_provider_class_exists() {
		$this->assertTrue( class_exists( 'ChipBNMAPI' ), 'ChipBNMAPI class should be available.' );
	}

	/**
	 * Test that the OER provider class exists.
	 */
	public function test_oer_provider_class_exists() {
		$this->assertTrue( class_exists( 'ChipOpenExchangeRate' ), 'ChipOpenExchangeRate class should be available.' );
	}

	/**
	 * Test that the admin settings class exists.
	 */
	public function test_admin_settings_class_exists() {
		$this->assertTrue( class_exists( 'CurrencySettings' ), 'CurrencySettings class should be available.' );
	}

	/**
	 * Test that can_refund_order returns false for non-MYR (converted) orders.
	 */
	public function test_can_refund_order_returns_false_for_converted_order() {
		$instance = $this->get_instance();
		$order    = $this->mock_order( 'USD' );
		$result   = $instance->can_refund_order( true, $order, null );
		$this->assertFalse( $result, 'can_refund_order should return false for converted (non-MYR) orders.' );
	}

	/**
	 * Test that can_refund_order preserves the incoming value for MYR orders.
	 */
	public function test_can_refund_order_preserves_value_for_myr_order() {
		$instance = $this->get_instance();
		$order    = $this->mock_order( 'MYR' );
		$result   = $instance->can_refund_order( true, $order, null );
		$this->assertTrue( $result, 'can_refund_order should preserve true for MYR orders.' );
	}

	/**
	 * Build a minimal order stub exposing get_currency().
	 *
	 * @param string $currency Order currency.
	 * @return object
	 */
	private function mock_order( $currency ) {
		return new class( $currency ) {
			/** @var string */
			private $currency;

			/**
			 * Constructor.
			 *
			 * @param string $currency Order currency.
			 */
			public function __construct( $currency ) {
				$this->currency = $currency;
			}

			/**
			 * Return the order currency.
			 *
			 * @return string
			 */
			public function get_currency() {
				return $this->currency;
			}
		};
	}

	/**
	 * Test that apply_myr_currency returns MYR.
	 */
	public function test_apply_myr_currency_returns_myr() {
		$instance = $this->get_instance();
		$result   = $instance->apply_myr_currency( 'USD' );
		$this->assertEquals( 'MYR', $result, 'apply_myr_currency should always return MYR.' );
	}

	/**
	 * Test that purchase_parameter skips conversion when currency is already MYR.
	 */
	public function test_purchase_parameter_skips_myr() {
		$instance = $this->get_instance();
		$params   = array(
			'purchase' => array(
				'currency' => 'MYR',
				'products' => array(
					array( 'price' => 1000 ),
				),
				'total_override' => 1000,
			),
		);

		$result = $instance->purchase_parameter( $params, null );
		$this->assertEquals( $params, $result, 'purchase_parameter should return unchanged when currency is MYR.' );
	}

	/**
	 * Test that apply_base_currency adds MYR when provider is null (fixed rate).
	 */
	public function test_apply_base_currency_with_fixed_rate() {
		$this->set_provider( null );
		$instance = $this->get_instance();
		$result   = $instance->apply_base_currency( array( 'MYR' ) );

		$this->assertContains( 'MYR', $result, 'Fixed rate provider should support MYR.' );
	}

	/**
	 * Test that blocks_payment_method_data adds supported currencies for CHIP gateways.
	 */
	public function test_blocks_payment_method_data_adds_currencies() {
		$this->set_provider( null );
		$instance = $this->get_instance();
		$data     = array( 'supported_currencies' => array() );
		$result   = $instance->blocks_payment_method_data( $data, 'wc_gateway_chip', null );

		$this->assertArrayHasKey( 'supported_currencies', $result );
		$this->assertContains( 'MYR', $result['supported_currencies'] );
	}

	/**
	 * Test that blocks_payment_method_data ignores non-CHIP gateways.
	 */
	public function test_blocks_payment_method_data_ignores_other_gateways() {
		$instance = $this->get_instance();
		$data     = array( 'supported_currencies' => array() );
		$result   = $instance->blocks_payment_method_data( $data, 'other_gateway', null );

		$this->assertEmpty( $result['supported_currencies'] );
	}

	/**
	 * Test BNM provider can be instantiated.
	 */
	public function test_bnm_provider_instantiation() {
		$provider = ChipBNMAPI::get_instance();
		$this->assertInstanceOf( 'ChipBNMAPI', $provider );
	}

	/**
	 * Test OER provider can be instantiated.
	 */
	public function test_oer_provider_instantiation() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );
		$this->assertInstanceOf( 'ChipOpenExchangeRate', $provider );
	}

	/**
	 * Set the private charge properties via reflection.
	 *
	 * @param float $percent   Percentage multiplier (e.g. 1.05 for 5%).
	 * @param int   $fixed_cent Fixed charge in cents.
	 */
	private function set_charges( $percent, $fixed_cent ): void {
		$reflection = new ReflectionClass( 'ChipWooConvertCurrency' );

		foreach ( array(
			'charge_percent'    => $percent,
			'charge_fixed_cent' => $fixed_cent,
		) as $name => $value ) {
			$property = $reflection->getProperty( $name );
			$property->setAccessible( true );
			$property->setValue( $this->get_instance(), $value );
		}
	}

	/**
	 * Build a purchase params array like the gateway hands to the filter.
	 *
	 * @param string $currency  Purchase currency.
	 * @param array  $products  Product line items (price/quantity).
	 * @param int    $total     Order total in cents.
	 * @return array
	 */
	private function purchase_params( $currency, $products, $total ) {
		return array(
			'purchase' => array(
				'currency'       => $currency,
				'products'       => $products,
				'total_override' => $total,
			),
		);
	}

	/**
	 * Build a provider stub that returns a rate per base currency.
	 *
	 * @param array $rates Map of currency code to MYR rate.
	 * @param bool  $mirror_base Whether the payload base echoes the request.
	 * @return object
	 */
	private function rate_provider( $rates, $mirror_base = true ) {
		return new class( $rates, $mirror_base ) {
			/** @var array */
			public $seen = array();

			/** @var array */
			private $rates;

			/** @var bool */
			private $mirror_base;

			/**
			 * Constructor.
			 *
			 * @param array $rates       Map of currency code to MYR rate.
			 * @param bool  $mirror_base Whether the payload base echoes the request.
			 */
			public function __construct( $rates, $mirror_base ) {
				$this->rates       = $rates;
				$this->mirror_base = $mirror_base;
			}

			/**
			 * Return a provider payload for the requested currency.
			 *
			 * @param string $currency Base currency.
			 * @return string
			 */
			public function get_rates( $currency ) {
				$this->seen[] = $currency;

				return json_encode(
					array(
						'base'  => $this->mirror_base ? $currency : 'USD',
						'rates' => array( 'MYR' => isset( $this->rates[ $currency ] ) ? $this->rates[ $currency ] : 0 ),
					)
				);
			}
		};
	}

	/**
	 * Test that conversion emits integer cents (the CHIP API unit).
	 */
	public function test_purchase_parameter_converts_to_integer_cents() {
		$this->set_provider( null );
		$this->set_charges( 1, 0 );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4.5';

		$result = $this->get_instance()->purchase_parameter(
			$this->purchase_params( 'USD', array( array( 'price' => 1000, 'quantity' => 1 ) ), 1000 ),
			null
		);

		$this->assertSame( 4500, $result['purchase']['products'][0]['price'], 'Line price should be integer cents in MYR.' );
		$this->assertSame( 4500, $result['purchase']['total_override'], 'Total should be integer cents in MYR.' );
		$this->assertSame( 'MYR', $result['purchase']['currency'] );
	}

	/**
	 * Test that the percentage charge is applied to the converted amount.
	 */
	public function test_purchase_parameter_applies_percentage_charge() {
		$this->set_provider( null );
		$this->set_charges( 1.05, 0 );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4';

		$result = $this->get_instance()->purchase_parameter(
			$this->purchase_params( 'USD', array( array( 'price' => 1000, 'quantity' => 1 ) ), 1000 ),
			null
		);

		$this->assertSame( 4200, $result['purchase']['total_override'] );
	}

	/**
	 * Test that the rate is fetched for the purchase currency, not the store currency.
	 */
	public function test_purchase_parameter_uses_purchase_currency_for_rate() {
		$provider = $this->rate_provider( array( 'EUR' => 4.8, 'USD' => 4.5 ) );
		$this->set_provider( $provider );
		$this->set_charges( 1, 0 );
		global $_test_options;
		$_test_options['__woocommerce_currency__'] = 'USD';

		$result = $this->get_instance()->purchase_parameter(
			$this->purchase_params( 'EUR', array( array( 'price' => 1000, 'quantity' => 1 ) ), 1000 ),
			null
		);

		$this->assertSame( array( 'EUR' ), $provider->seen, 'The provider should be asked for the purchase currency.' );
		$this->assertSame( 4800, $result['purchase']['total_override'] );
	}

	/**
	 * Test that a payload for another currency fails closed instead of converting.
	 */
	public function test_purchase_parameter_rejects_rate_for_another_currency() {
		$this->set_provider( $this->rate_provider( array( 'EUR' => 4.8 ), false ) );
		$this->set_charges( 1, 0 );

		$this->expectException( Exception::class );

		$this->get_instance()->purchase_parameter(
			$this->purchase_params( 'EUR', array( array( 'price' => 1000, 'quantity' => 1 ) ), 1000 ),
			null
		);
	}

	/**
	 * Test that a missing fixed rate errors instead of charging zero.
	 */
	public function test_get_current_conversion_throws_when_fixed_rate_is_empty() {
		$this->set_provider( null );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '';

		$this->expectException( Exception::class );

		$this->get_instance()->get_current_conversion( 'USD' );
	}

	/**
	 * Test that a non-positive fixed rate errors instead of charging zero.
	 */
	public function test_get_current_conversion_throws_when_fixed_rate_is_not_positive() {
		$this->set_provider( null );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '-4.5';

		$this->expectException( Exception::class );

		$this->get_instance()->get_current_conversion( 'USD' );
	}

	/**
	 * Test that a provider reporting a zero rate errors instead of charging zero.
	 */
	public function test_get_current_conversion_throws_when_provider_rate_is_zero() {
		$this->set_provider( $this->rate_provider( array( 'USD' => 0 ) ) );

		$this->expectException( Exception::class );

		$this->get_instance()->get_current_conversion( 'USD' );
	}

	/**
	 * Test that the fixed charge is charged once, on the order total, not per item.
	 */
	public function test_purchase_parameter_applies_fixed_charge_once() {
		$this->set_provider( null );
		$this->set_charges( 1, 100 );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4';

		$result = $this->get_instance()->purchase_parameter(
			$this->purchase_params(
				'USD',
				array(
					array( 'price' => 1000, 'quantity' => 1 ),
					array( 'price' => 1000, 'quantity' => 1 ),
				),
				2000
			),
			null
		);

		$this->assertSame( 4000, $result['purchase']['products'][0]['price'], 'Line items should not carry the fixed charge.' );
		$this->assertSame( 4000, $result['purchase']['products'][1]['price'], 'Line items should not carry the fixed charge.' );
		$this->assertSame( 8100, $result['purchase']['total_override'], 'The fixed charge should be added exactly once.' );
	}

	/**
	 * Test that a zero amount stays zero so free trials are not charged a fee.
	 */
	public function test_purchase_parameter_keeps_zero_amount_at_zero() {
		$this->set_provider( null );
		$this->set_charges( 1, 100 );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4';

		$result = $this->get_instance()->purchase_parameter(
			$this->purchase_params( 'USD', array( array( 'price' => 0, 'quantity' => 1 ) ), 0 ),
			null
		);

		$this->assertSame( 0, $result['purchase']['products'][0]['price'] );
		$this->assertSame( 0, $result['purchase']['total_override'], 'A zero amount must not become the fixed charge.' );
	}

	/**
	 * Test that params without the expected keys are returned untouched.
	 */
	public function test_purchase_parameter_tolerates_missing_keys() {
		$instance = $this->get_instance();

		$this->assertSame( array(), $instance->purchase_parameter( array(), null ) );

		$this->set_provider( null );
		$this->set_charges( 1, 0 );
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4';

		$result = $instance->purchase_parameter(
			array(
				'purchase' => array(
					'currency'       => 'USD',
					'total_override' => 1000,
				),
			),
			null
		);

		$this->assertSame( 4000, $result['purchase']['total_override'] );
	}

	/**
	 * Test that a fixed rate supports currencies other than MYR.
	 */
	public function test_apply_base_currency_with_fixed_rate_supports_non_myr() {
		$this->set_provider( null );
		$result = $this->get_instance()->apply_base_currency( array( 'MYR' ) );

		$this->assertContains( 'USD', $result, 'Fixed rate should support any currency the merchant can convert.' );
		$this->assertContains( 'EUR', $result );
	}

	/**
	 * Test that BNM rates are cached per base currency.
	 */
	public function test_bnm_rates_are_cached_per_currency() {
		$provider = ChipBNMAPI::get_instance();

		// Only the EUR entry exists in the cache.
		set_transient(
			'wc_chip_amount_converter_bnm_EUR',
			wp_json_encode(
				array(
					'base'  => 'EUR',
					'rates' => array( 'MYR' => 4.8 ),
				)
			),
			60
		);

		$this->assertFalse( $provider->get_rates( 'USD' ), 'A cached EUR rate must not be served for USD.' );

		$usd_payload = wp_json_encode(
			array(
				'base'  => 'USD',
				'rates' => array( 'MYR' => 4.5 ),
			)
		);
		set_transient( 'wc_chip_amount_converter_bnm_USD', $usd_payload, 60 );

		$this->assertSame( $usd_payload, $provider->get_rates( 'USD' ), 'The cached USD payload should be returned.' );
	}

	/**
	 * Test that OER does not cache an unusable response.
	 */
	public function test_oer_does_not_cache_invalid_response() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );

		// The HTTP stubs return an empty body, which is not a usable rate payload.
		$this->assertFalse( $provider->get_rates( 'GBP' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_GBP' ), 'An invalid payload must not be cached.' );
	}

	/**
	 * Test that OER caches are keyed per base currency.
	 */
	public function test_oer_rates_are_cached_per_currency() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );
		$payload  = wp_json_encode(
			array(
				'base'  => 'AUD',
				'rates' => array( 'MYR' => 3.1 ),
			)
		);

		set_transient( 'wc_chip_amount_converter_oer_AUD', $payload, 60 );

		$this->assertSame( $payload, $provider->get_rates( 'AUD' ), 'The cached AUD payload should be returned.' );
		$this->assertFalse( $provider->get_rates( 'EUR' ), 'A cached AUD payload must not be served for EUR.' );
	}

	/**
	 * Test that a failed BNM lookup is remembered briefly instead of hitting the
	 * provider again on every checkout.
	 */
	public function test_failed_bnm_lookup_is_remembered() {
		$provider = ChipBNMAPI::get_instance();

		// The HTTP stub returns an empty body, which is not a usable payload.
		$this->assertFalse( $provider->get_rates( 'GBP' ) );
		$this->assertSame( 1, get_transient( 'wc_chip_amount_converter_bnm_failure_GBP' ), 'A failed lookup should be remembered.' );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_bnm_GBP' ), 'A failed lookup must not be cached as a rate.' );

		// While the mark is present the provider is not asked again.
		$this->assertFalse( $provider->get_rates( 'GBP' ) );

		// After the mark is gone, a good response is cached and clears it.
		delete_transient( 'wc_chip_amount_converter_bnm_failure_GBP' );
		$GLOBALS['__wcc_test_response_body'] = wp_json_encode(
			array(
				'data' => array(
					array(
						'currency_code' => 'GBP',
						'unit'          => 1,
						'rate'          => array( 'selling_rate' => 5.6 ),
					),
				),
			)
		);

		$this->assertNotFalse( $provider->get_rates( 'GBP' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_bnm_failure_GBP' ), 'A success should clear the failure mark.' );
	}

	/**
	 * Test that an OER error payload is neither cached as a rate nor retried on
	 * every request.
	 */
	public function test_oer_does_not_cache_an_error_payload() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );

		$GLOBALS['__wcc_test_response_body'] = '{"error":true,"status":403,"message":"invalid base"}';

		$this->assertFalse( $provider->get_rates( 'EUR' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_EUR' ), 'An error payload must not be cached as a rate.' );
		$this->assertSame( 1, get_transient( 'wc_chip_amount_converter_oer_failure_EUR' ) );
	}

	/**
	 * Test that an HTML error page is not cached as an OER rate.
	 */
	public function test_oer_does_not_cache_an_html_error_page() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );

		$GLOBALS['__wcc_test_response_body'] = '<html><body>502 Bad Gateway</body></html>';

		$this->assertFalse( $provider->get_rates( 'AUD' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_AUD' ) );
	}

	/**
	 * Test that a valid OER payload is cached.
	 */
	public function test_oer_caches_a_valid_payload() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );
		$payload  = '{"base":"SGD","rates":{"MYR":3.4}}';

		$GLOBALS['__wcc_test_response_body'] = $payload;

		$this->assertSame( $payload, $provider->get_rates( 'SGD' ) );
		$this->assertSame( $payload, get_transient( 'wc_chip_amount_converter_oer_SGD' ) );
	}

	/**
	 * Test that a settings save clears the cached rates of every currency, not
	 * only the store currency, plus the failure marks.
	 */
	public function test_bnm_delete_transient_clears_every_currency() {
		$provider = ChipBNMAPI::get_instance();

		set_transient( 'wc_chip_amount_converter_bnm_USD', 'usd', 60 );
		set_transient( 'wc_chip_amount_converter_bnm_EUR', 'eur', 60 );
		set_transient( 'wc_chip_amount_converter_bnm_failure_EUR', 1, 60 );

		$provider->delete_transient();

		$this->assertFalse( get_transient( 'wc_chip_amount_converter_bnm_USD' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_bnm_EUR' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_bnm_failure_EUR' ) );
	}

	/**
	 * Test that a settings save clears the OER caches of every currency.
	 */
	public function test_oer_delete_transient_clears_every_currency() {
		$provider = ChipOpenExchangeRate::get_instance( 'test-key' );

		set_transient( 'wc_chip_amount_converter_oer_USD', 'usd', 60 );
		set_transient( 'wc_chip_amount_converter_oer_EUR', 'eur', 60 );
		set_transient( 'wc_chip_amount_converter_oer_failure_EUR', 1, 60 );

		$provider->delete_transient();

		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_USD' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_EUR' ) );
		$this->assertFalse( get_transient( 'wc_chip_amount_converter_oer_failure_EUR' ) );
	}

	/**
	 * Test that an invalid fixed rate is not stored, and the previous rate is
	 * kept instead.
	 */
	public function test_fixed_rate_rejects_invalid_values() {
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4.5';

		$settings = CurrencySettings::get_instance();

		foreach ( array( 'abc', '-4', '4,5', '0' ) as $invalid ) {
			$this->assertSame(
				'4.5',
				$settings->sanitize_fixed_rate( $invalid, array( 'id' => 'wcc_fixed_rate' ), $invalid ),
				'An invalid rate should keep the previous value.'
			);
		}
	}

	/**
	 * Test that a valid fixed rate is stored trimmed.
	 */
	public function test_fixed_rate_accepts_a_positive_number() {
		global $_test_options;
		$_test_options['wcc_fixed_rate'] = '4.5';

		$this->assertSame(
			'5.25',
			CurrencySettings::get_instance()->sanitize_fixed_rate( ' 5.25 ', array( 'id' => 'wcc_fixed_rate' ), ' 5.25 ' )
		);
	}

	/**
	 * Test that an empty fixed rate is allowed (the field can be cleared).
	 */
	public function test_fixed_rate_allows_an_empty_value() {
		$this->assertSame(
			'',
			CurrencySettings::get_instance()->sanitize_fixed_rate( '', array( 'id' => 'wcc_fixed_rate' ), '' )
		);
	}

	/**
	 * Test that the OER API key is rendered as a masked field.
	 */
	public function test_oer_key_field_is_masked() {
		$fields = array();

		foreach ( CurrencySettings::get_instance()->currency_settings_page( array() ) as $field ) {
			if ( isset( $field['id'] ) ) {
				$fields[ $field['id'] ] = $field;
			}
		}

		$this->assertArrayHasKey( 'wcc_oer_key', $fields );
		$this->assertSame( 'password', $fields['wcc_oer_key']['type'] );
	}
}
