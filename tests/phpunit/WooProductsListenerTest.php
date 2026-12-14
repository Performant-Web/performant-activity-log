<?php
/**
 * Listeners\WooProducts: WooCommerce products, with a before/after diff (F1; issue #25). Runs when
 * the site has WooCommerce (bin/dev up with WOOCOMMERCE=on); skips without it.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

require_once __DIR__ . '/RecorderTestCase.php';

/**
 * Covers Listeners\WooProducts.
 */
class WooProductsListenerTest extends RecorderTestCase {

	/**
	 * The administrator who makes the changes.
	 *
	 * @var int
	 */
	private int $admin;

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not loaded: start the dev stack with WOOCOMMERCE=on to run these tests.' );
		}
		$this->without_setting_events();
		$this->admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->admin );
		$this->forget_buffer();
	}

	public function test_create_price_and_sku_publish_trash_restore_delete_are_the_events_in_order() {
		$product = $this->product( 'Mug' );
		$id      = $product->get_id();
		$product->set_regular_price( '12.50' );
		$product->set_sku( 'MUG-2' );
		$product->save();
		wp_publish_post( $id );
		wp_trash_post( $id );
		wp_untrash_post( $id );
		wp_delete_post( $id, true );
		$rows = array_reverse( $this->flushed_rows() );

		$this->assertSame(
			array(
				array( 'woocommerce', 'created', 'Created product “Mug”', 'product', (string) $id, 'simple' ),
				array( 'woocommerce', 'edited', 'Edited product “Mug”', 'product', (string) $id, 'simple' ),
				array( 'woocommerce', 'published', 'Published product “Mug”', 'product', (string) $id, 'simple' ),
				array( 'woocommerce', 'trashed', 'Moved product “Mug” to the trash', 'product', (string) $id, 'simple' ),
				array( 'woocommerce', 'restored', 'Restored product “Mug” from the trash', 'product', (string) $id, 'simple' ),
				array( 'woocommerce', 'deleted', 'Deleted product “Mug” permanently', 'product', (string) $id, 'simple' ),
			),
			array_map(
				static fn( array $row ): array => array( $row['type'], $row['action'], $row['summary'], $row['object_type'], $row['object_id'], $row['data']['product_type'] ),
				$rows
			)
		);
		$this->assertEqualsCanonicalizing( array( 'regular_price', 'sku' ), $rows[1]['data']['changed'] );
		$this->assertEquals(
			array(
				'regular_price' => array(
					'old' => '10',
					'new' => '12.50',
				),
				'sku'           => array(
					'old' => 'MUG-1',
					'new' => 'MUG-2',
				),
			),
			$rows[1]['data']['diff']
		);
		$this->assertSame( self::pair( 'draft', 'publish' ), $rows[2]['data']['diff']['status'] );
	}

	public function test_a_name_change_over_crud_is_one_edited_event() {
		$product = $this->product( 'Old name' );
		$product->set_name( 'New name' );
		$product->set_description( 'Words' );
		$product->save();
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'Edited product “New name”', $rows[0]['summary'] );
		$this->assertEquals( self::pair( 'Old name', 'New name' ), $rows[0]['data']['diff']['name'] );
		$this->assertEquals( self::pair( '', 'Words' ), $rows[0]['data']['diff']['description'] );
	}

	public function test_a_post_edit_with_a_product_save_inside_it_is_one_event() {
		$product = $this->product( 'Lamp' );
		// The product editor: the post is updated, and the product data box saves inside save_post.
		$box = static function ( $post_id ) {
			$inner = wc_get_product( $post_id );
			$inner->set_regular_price( '20' );
			$inner->save();
		};
		add_action( 'save_post_product', $box );
		wp_update_post(
			array(
				'ID'         => $product->get_id(),
				'post_title' => 'Desk lamp',
			)
		);
		remove_action( 'save_post_product', $box );
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( 'edited', $rows[0]['action'] );
		$this->assertEqualsCanonicalizing( array( 'name', 'regular_price' ), $rows[0]['data']['changed'] );
		$this->assertEquals( self::pair( '10', '20' ), $rows[0]['data']['diff']['regular_price'] );
	}

	public function test_a_save_that_changes_nothing_records_nothing() {
		$product = $this->product( 'Plate' );
		$product->set_regular_price( '10' );
		$product->set_sku( 'MUG-1' );
		$product->save();
		wp_update_post( array( 'ID' => $product->get_id() ) );

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_the_editor_s_no_shipping_class_is_not_a_change() {
		$product = $this->product( 'Spoon' );
		// The product editor posts "No shipping class" as -1, which WooCommerce's absint() makes 1:
		// a term that is no shipping class, so nothing is assigned.
		$product->set_shipping_class_id( -1 );
		$product->save();

		$this->assertSame( array(), $this->flushed_rows() );
	}

	public function test_a_100_kb_description_is_cut_to_64_kb_with_both_hashes() {
		$product = $this->product( 'Book' );
		$long    = str_repeat( 'a', 100 * 1024 );
		$product->set_description( $long );
		$product->save();
		$diff = $this->flushed_rows()[0]['data']['diff']['description'];

		$this->assertSame( 65536, strlen( $diff['new'] ) );
		$this->assertSame( hash( 'sha256', $long ), $diff['new_sha256'] );
		$this->assertSame( hash( 'sha256', '' ), $diff['old_sha256'] );
		$this->assertTrue( $diff['truncated'] );
	}

	public function test_a_variation_price_change_is_one_edited_event_on_the_parent() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Shirt' );
		$parent->set_status( 'publish' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->set_regular_price( '15' );
		$variation->save();
		$this->forget_buffer();

		$variation = wc_get_product( $variation->get_id() );
		$variation->set_regular_price( '18' );
		$variation->save();
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'woocommerce', 'edited', 'Edited a variation of product “Shirt”', (string) $parent->get_id() ), array( $rows[0]['type'], $rows[0]['action'], $rows[0]['summary'], $rows[0]['object_id'] ) );
		$this->assertSame( $variation->get_id(), $rows[0]['data']['variation_id'] );
		$this->assertSame( 'variable', $rows[0]['data']['product_type'] );
		$this->assertEquals( self::pair( '15', '18' ), $rows[0]['data']['diff']['regular_price'] );
	}

	public function test_stock_an_order_changes_is_not_recorded() {
		$product = $this->product( 'Cup' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$this->forget_buffer();

		wc_update_product_stock( $product, 5, 'decrease' );

		$this->assertSame( array(), $this->flushed_rows() );
		$this->assertSame( 'outofstock', wc_get_product( $product->get_id() )->get_stock_status() );
	}

	public function test_a_stock_edit_in_the_product_is_recorded() {
		$product = $this->product( 'Bowl' );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 5 );
		$product->save();
		$this->forget_buffer();

		$product = wc_get_product( $product->get_id() );
		$product->set_stock_quantity( 7 );
		$product->save();
		$rows = $this->flushed_rows();

		$this->assertCount( 1, $rows );
		$this->assertEquals( self::pair( '5', '7' ), $rows[0]['data']['diff']['stock_quantity'] );
	}

	public function test_content_records_nothing_for_a_product_or_a_variation() {
		$parent = new \WC_Product_Variable();
		$parent->set_name( 'Hat' );
		$parent->save();
		$variation = new \WC_Product_Variation();
		$variation->set_parent_id( $parent->get_id() );
		$variation->save();
		wp_update_post(
			array(
				'ID'         => $parent->get_id(),
				'post_title' => 'Cap',
			)
		);

		$types = array_unique( array_column( $this->flushed_rows(), 'type' ) );
		$this->assertSame( array( 'woocommerce' ), array_values( $types ) );
	}

	/**
	 * A diff entry.
	 *
	 * @param string $before Value before.
	 * @param string $after  Value after.
	 * @return array<string, string>
	 */
	private static function pair( string $before, string $after ): array {
		return array(
			'old' => $before,
			'new' => $after,
		);
	}

	/**
	 * A draft simple product priced 10 with SKU MUG-1, and an empty buffer.
	 *
	 * @param string $name The product's name.
	 * @return \WC_Product_Simple
	 */
	private function product( string $name ): \WC_Product_Simple {
		$product = new \WC_Product_Simple();
		$product->set_name( $name );
		$product->set_status( 'draft' );
		$product->set_regular_price( '10' );
		$product->set_sku( 'MUG-1' );
		$product->save();
		// Only the create test counts its event: the others start after it.
		if ( 'Mug' !== $name ) {
			$this->forget_buffer();
		}
		return wc_get_product( $product->get_id() );
	}
}
