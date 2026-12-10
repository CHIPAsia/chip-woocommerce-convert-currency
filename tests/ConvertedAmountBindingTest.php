<?php
/**
 * Converted amount binding tests.
 *
 * CHIP for WooCommerce compares a paid purchase with the order before completing
 * it. A converted purchase carries a MYR amount while the order carries the store
 * currency, so these tests pin down the record this plugin keeps and the check it
 * answers with.
 *
 * @package CHIP_Woo_Convert_Currency
 */

/**
 * Minimal order stub for the converted amount record.
 */
class WCC_Test_Order {

	/** @var int Order id. */
	private $id;

	/** @var array Order meta. */
	public $meta = array();

	/** @var float Order total in the order currency. */
	private $total;

	/** @var string Order currency. */
	private $currency;

	/**
	 * Constructor.
	 *
	 * @param int    $id       Order id.
	 * @param float  $total    Order total in the order currency.
	 * @param string $currency Order currency.
	 */
	public function __construct( $id, $total = 100.0, $currency = 'USD' ) {
		$this->id       = $id;
		$this->total    = $total;
		$this->currency = $currency;
	}

	/**
	 * Get order id.
	 *
	 * @return int
	 */
	public function get_id() {
		return $this->id;
	}

	/**
	 * Get the order total in the order currency.
	 *
	 * @return string
	 */
	public function get_total() {
		return (string) $this->total;
	}

	/**
	 * Get the order currency.
	 *
	 * @return string
	 */
	public function get_currency() {
		return $this->currency;
	}

	/**
	 * Get order meta.
	 *
	 * @param string $key Meta key.
	 * @return mixed
	 */
	public function get_meta( $key ) {
		return array_key_exists( $key, $this->meta ) ? $this->meta[ $key ] : '';
	}

	/**
	 * Set order meta.
	 *
	 * @param string $key   Meta key.
	 * @param mixed  $value Value.
	 * @return void
	 */
	public function update_meta_data( $key, $value ) {
		$this->meta[ $key ] = $value;
	}

	/**
	 * Persist (no-op; the stub is already in memory).
	 *
	 * @return void
	 */
	public function save() {}
}

/**
 * Converted amount binding test case.
 */
class ConvertedAmountBindingTest extends PHPUnit\Framework\TestCase {

	/**
	 * Reset options and globals before each test.
	 */
	protected function setUp(): void {
		global $_test_options;

		$_test_options                        = array();
		$_test_options['__woocommerce_currency__'] = 'USD';
		unset( $GLOBALS['__wcc_test_order'] );
	}

	/**
	 * Reset globals after each test.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['__wcc_test_order'] );
	}

	/**
	 * The converter singleton.
	 *
	 * @return ChipWooConvertCurrency
	 */
	private function converter() {
		return ChipWooConvertCurrency::get_instance();
	}

	/**
	 * Force the charge properties through reflection.
	 *
	 * @param float $percent   Multiplier.
	 * @param int   $fixed_cent Fixed charge in cents.
	 * @return void
	 */
	private function set_charges( $percent, $fixed_cent ) {
		$reflection = new ReflectionClass( 'ChipWooConvertCurrency' );

		foreach ( array(
			'charge_percent'    => $percent,
			'charge_fixed_cent' => $fixed_cent,
		) as $property => $value ) {
			$prop = $reflection->getProperty( $property );
			$prop->setAccessible( true );
			$prop->setValue( $this->converter(), $value );
		}

		$provider = $reflection->getProperty( 'provider' );
		$provider->setAccessible( true );
		$provider->setValue( $this->converter(), null );
	}

	/**
	 * A converted purchase is recorded on the order, so the gateway's amount check
	 * can confirm it later instead of holding a paid order.
	 */
	public function test_converted_amount_is_recorded_on_the_order() {
		global $_test_options;

		$_test_options['wcc_fixed_rate'] = '4.5';
		$this->set_charges( 1.0, 0 );

		$order                        = new WCC_Test_Order( 55 );
		$GLOBALS['__wcc_test_order']  = $order;

		$params = array(
			'reference' => '55',
			'purchase'  => array(
				'currency'       => 'USD',
				'products'       => array( array( 'price' => 10000 ) ),
				'total_override' => 10000,
			),
		);

		$converted = $this->converter()->purchase_parameter( $params, null );

		$this->assertSame( 'MYR', $converted['purchase']['currency'] );
		$this->assertSame( 45000, $converted['purchase']['total_override'] );
		$this->assertSame( 45000, $converted['purchase']['products'][0]['price'] );
		$this->assertSame(
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			),
			$order->get_meta( ChipWooConvertCurrency::CONVERTED_AMOUNTS_META )
		);
	}

	/**
	 * `purchase.total` is converted as well, so a gateway flow that sends it
	 * cannot bill the source-currency number as ringgit. It mirrors the line
	 * items, so it carries the rate and the percentage charge but not the
	 * order-level fixed charge.
	 */
	public function test_purchase_total_is_converted() {
		global $_test_options;

		$_test_options['wcc_fixed_rate'] = '4.5';
		$this->set_charges( 1.0, 100 );

		$order                       = new WCC_Test_Order( 57 );
		$GLOBALS['__wcc_test_order'] = $order;

		$params = array(
			'reference' => '57',
			'purchase'  => array(
				'currency'       => 'USD',
				'products'       => array( array( 'price' => 10000 ) ),
				'total'          => 10000,
				'total_override' => 10000,
			),
		);

		$converted = $this->converter()->purchase_parameter( $params, null );

		$this->assertSame( 45000, $converted['purchase']['total'] );
		$this->assertSame( 45100, $converted['purchase']['total_override'] );
		$this->assertSame(
			array(
				array(
					'total'           => 45100,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			),
			$order->get_meta( ChipWooConvertCurrency::CONVERTED_AMOUNTS_META )
		);
	}

	/**
	 * The recorded figures confirm the purchase, so the gateway completes the order.
	 */
	public function test_recorded_amount_confirms_the_purchase() {
		$order                        = new WCC_Test_Order( 55 );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			)
		);

		$verdict = 'gateway-would-hold';

		$result = $this->converter()->payment_matches_order_amount(
			$verdict,
			array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'MYR' ) ),
			$order
		);

		$this->assertTrue( $result );
	}

	/**
	 * An attempt recorded for a different order total is not accepted; the
	 * gateway's verdict applies.
	 */
	public function test_attempt_at_an_older_order_total_keeps_the_gateway_verdict() {
		$order                        = new WCC_Test_Order( 55, 120.0, 'USD' );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			)
		);

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'MYR' ) ),
				$order
			)
		);
	}

	/**
	 * An attempt recorded before the order-total binding existed is not trusted.
	 */
	public function test_attempt_without_order_total_binding_keeps_the_gateway_verdict() {
		$order                        = new WCC_Test_Order( 55 );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array( array( 'total' => 45000, 'currency' => 'MYR' ) )
		);

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'MYR' ) ),
				$order
			)
		);
	}

	/**
	 * A purchase that does not match anything recorded keeps the gateway's verdict.
	 */
	public function test_unrecorded_amount_keeps_the_gateway_verdict() {
		$order                        = new WCC_Test_Order( 55 );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			)
		);

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 99000, 'currency' => 'MYR' ) ),
				$order
			)
		);

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'USD' ) ),
				$order
			)
		);
	}

	/**
	 * A retry after the order total changed only matches the attempt recorded for
	 * the current total.
	 */
	public function test_retry_matches_only_the_attempt_at_the_current_total() {
		$order                        = new WCC_Test_Order( 55, 120.0, 'USD' );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
				array(
					'total'           => 54000,
					'currency'        => 'MYR',
					'source_total'    => 12000,
					'source_currency' => 'USD',
				),
			)
		);

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'MYR' ) ),
				$order
			)
		);

		$this->assertTrue(
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 54000, 'currency' => 'MYR' ) ),
				$order
			)
		);
	}

	/**
	 * An attempt recorded under another order currency is not accepted.
	 */
	public function test_attempt_with_another_order_currency_keeps_the_gateway_verdict() {
		$order                        = new WCC_Test_Order( 55, 100.0, 'SGD' );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			)
		);

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 45000, 'currency' => 'MYR' ) ),
				$order
			)
		);
	}

	/**
	 * A purchase that carries both amount fields matches on either of them.
	 */
	public function test_purchase_with_both_amount_fields_matches() {
		$order                        = new WCC_Test_Order( 55 );
		$order->update_meta_data(
			ChipWooConvertCurrency::CONVERTED_AMOUNTS_META,
			array(
				array(
					'total'           => 45000,
					'currency'        => 'MYR',
					'source_total'    => 10000,
					'source_currency' => 'USD',
				),
			)
		);

		$this->assertTrue(
			$this->converter()->payment_matches_order_amount(
				'gateway-would-hold',
				array(
					'purchase' => array(
						'total_override' => 45000,
						'total'          => 40000,
						'currency'       => 'MYR',
					),
				),
				$order
			)
		);
	}

	/**
	 * A purchase with no chargeable amount is not recorded.
	 */
	public function test_zero_amount_is_not_recorded() {
		global $_test_options;

		$_test_options['wcc_fixed_rate'] = '4.5';
		$this->set_charges( 1.0, 500 );

		$order                       = new WCC_Test_Order( 58, 0.0, 'USD' );
		$GLOBALS['__wcc_test_order'] = $order;

		$params = array(
			'reference' => '58',
			'purchase'  => array(
				'currency'       => 'USD',
				'products'       => array( array( 'price' => 0 ) ),
				'total_override' => 0,
			),
		);

		$this->converter()->purchase_parameter( $params, null );

		$this->assertSame( '', $order->get_meta( ChipWooConvertCurrency::CONVERTED_AMOUNTS_META ) );
	}

	/**
	 * An order this plugin never converted keeps the gateway's verdict, so the
	 * built-in comparison still protects it.
	 */
	public function test_order_without_conversion_keeps_the_gateway_verdict() {
		$order                       = new WCC_Test_Order( 56 );
		$GLOBALS['__wcc_test_order'] = $order;

		$verdict = 'gateway-would-hold';

		$this->assertSame(
			$verdict,
			$this->converter()->payment_matches_order_amount(
				$verdict,
				array( 'purchase' => array( 'total_override' => 10000, 'currency' => 'MYR' ) ),
				$order
			)
		);
	}

	/**
	 * Negative charges reduce the amount, so they are clamped to zero.
	 */
	public function test_negative_charges_are_clamped() {
		global $_test_options;

		$_test_options['wcc_percentage_rate'] = '-10';
		$_test_options['wcc_fixed_charge']    = '-500';

		$this->converter()->set_charge_percent();
		$this->converter()->set_charge_fixed_cent();

		$reflection = new ReflectionClass( 'ChipWooConvertCurrency' );

		$percent = $reflection->getProperty( 'charge_percent' );
		$percent->setAccessible( true );
		$fixed = $reflection->getProperty( 'charge_fixed_cent' );
		$fixed->setAccessible( true );

		$this->assertSame( 1.0, (float) $percent->getValue( $this->converter() ) );
		$this->assertSame( 0, (int) $fixed->getValue( $this->converter() ) );
	}

	/**
	 * A fixed rate is a single number, so it is refused for a currency the store
	 * does not use.
	 */
	public function test_fixed_rate_refuses_another_currency() {
		global $_test_options;

		$_test_options['wcc_fixed_rate'] = '4.5';
		$this->set_charges( 1.0, 0 );

		$this->expectException( Exception::class );

		$this->converter()->get_current_conversion( 'EUR' );
	}
}
