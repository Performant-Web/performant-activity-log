<?php
/**
 * WooCommerce products created, edited, published, trashed, restored and deleted, as `woocommerce`
 * events with a before/after diff.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Listeners;

/**
 * Turns product saves into events (F1). A product is saved in two ways that nest: as a post
 * (`wp_insert_post`, from the editor's form, trashing, restoring) and as a WooCommerce object
 * (`$product->save()`, from the editor's product data box, REST and code). Either may run inside the
 * other, so each product has one open save with a depth; when the outermost save ends, its changes
 * from both are one event. Everything happens in memory: no query of ours until the recorder's
 * INSERT at shutdown. Hooked only when WooCommerce is active.
 */
final class WooProducts {

	/** Fields whose values are kept in `diff`. */
	private const DIFFED = array( 'name', 'description', 'short_description', 'status', 'slug', 'sku', 'regular_price', 'sale_price', 'stock_status', 'stock_quantity', 'catalog_visibility' );

	/** Post fields, by the product property WooCommerce names them. */
	private const POST_FIELDS = array(
		'post_title'     => 'name',
		'post_content'   => 'description',
		'post_excerpt'   => 'short_description',
		'post_status'    => 'status',
		'post_name'      => 'slug',
		'post_password'  => 'post_password',
		'menu_order'     => 'menu_order',
		'comment_status' => 'reviews_allowed',
	);

	/** Properties WooCommerce sets on every save. */
	private const IGNORED = array( 'date_modified', 'date_created' );

	/** Properties an order changes: not product edits (and not an INSERT on every checkout). */
	private const STOCK = array( 'stock_quantity', 'stock_status' );

	/**
	 * Open saves, by product (or variation) ID: depth, kind, name, parent, type, changed, diff.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private array $saves = array();

	/**
	 * The ID each `$product->save()` in progress opened, innermost last; 0 for one we don't follow.
	 *
	 * @var int[]
	 */
	private array $objects = array();

	/**
	 * The type of each new product being created, innermost last.
	 *
	 * @var string[]
	 */
	private array $creating = array();

	/**
	 * Products whose stock an order just changed, by ID.
	 *
	 * @var array<int, true>
	 */
	private array $stock_set = array();

	/**
	 * Hook up. Adding the hooks costs no query.
	 */
	public function hook(): void {
		add_action( 'transition_post_status', array( $this, 'transition' ), 10, 3 );
		add_action( 'post_updated', array( $this, 'updated' ), 10, 3 );
		add_action( 'wp_insert_post', array( $this, 'saved' ), 999, 2 );
		add_action( 'before_delete_post', array( $this, 'deleted' ), 10, 2 );
		// Late, so props other plugins adjust before the save are seen.
		add_action( 'woocommerce_before_product_object_save', array( $this, 'object_saving' ), 999 );
		add_action( 'woocommerce_after_product_object_save', array( $this, 'object_saved' ), 1 );
		add_action( 'woocommerce_product_before_set_stock', array( $this, 'stock_setting' ) );
		add_action( 'woocommerce_variation_before_set_stock', array( $this, 'stock_setting' ) );
	}

	/**
	 * A post save starts: note which event its status change makes.
	 *
	 * @param mixed $new_status The status being saved.
	 * @param mixed $old_status The status before, or 'new'.
	 * @param mixed $post       The post as saved.
	 */
	public function transition( $new_status, $old_status, $post ): void {
		if ( ! self::is_product( $post ) ) {
			return;
		}
		$new  = (string) $new_status;
		$old  = (string) $old_status;
		$kind = '';
		if ( 'trash' === $new && 'trash' !== $old ) {
			$kind = 'trashed';
		} elseif ( 'trash' === $old && 'trash' !== $new ) {
			$kind = 'restored';
		} elseif ( 'publish' === $new && 'publish' !== $old ) {
			$kind = 'published';
		} elseif ( 'new' === $old || 'auto-draft' === $old ) {
			$kind = 'created';
		}
		$this->open( $post->ID, $kind, $post->post_title );
		if ( 'new' === $old && array() !== $this->creating ) {
			$this->saves[ $post->ID ]['type'] = (string) end( $this->creating );
		} elseif ( ! in_array( $old, array( 'new', 'auto-draft' ), true ) ) {
			$this->change( $post->ID, 'status', $old, $new );
		}
	}

	/**
	 * A post update: compare the product's post fields before and after.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $after   The post after the save.
	 * @param mixed $before  The post before the save.
	 */
	public function updated( $post_id, $after, $before ): void {
		$id = (int) $post_id;
		if ( ! isset( $this->saves[ $id ] ) || ! $after instanceof \WP_Post || ! $before instanceof \WP_Post ) {
			return;
		}
		foreach ( self::POST_FIELDS as $field => $prop ) {
			$this->change( $id, $prop, $before->$field, $after->$field );
		}
	}

	/**
	 * A post save ends.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post as saved.
	 */
	public function saved( $post_id, $post ): void {
		if ( self::is_product( $post ) ) {
			$this->close( (int) $post_id, $post->post_title );
		}
	}

	/**
	 * A product is about to be deleted for good; it can still be read.
	 *
	 * @param mixed $post_id The post.
	 * @param mixed $post    The post.
	 */
	public function deleted( $post_id, $post = null ): void {
		if ( self::is_product( $post ) ) {
			$this->record( 'deleted', $post->ID, array( 'name' => $post->post_title ) );
		}
	}

	/**
	 * A product object is about to be saved: its changes are still apart from its stored data.
	 *
	 * @param mixed $product The product.
	 */
	public function object_saving( $product ): void {
		if ( ! $product instanceof \WC_Product || 0 === $product->get_id() ) {
			// A new product: its post's creation is the event; only its type is needed.
			$this->creating[] = $product instanceof \WC_Product ? $product->get_type() : '';
			$this->objects[]  = 0;
			return;
		}
		$id      = $product->get_id();
		$parent  = $product->is_type( 'variation' ) ? $product->get_parent_id() : 0;
		$old     = $product->get_data();
		$skipped = isset( $this->stock_set[ $id ] ) ? array_merge( self::IGNORED, self::STOCK ) : self::IGNORED;

		$this->objects[] = $id;
		$this->open( $id, '', $product->get_name( 'edit' ) );
		$this->saves[ $id ]['parent'] = $parent;
		$this->saves[ $id ]['type']   = 0 === $parent ? $product->get_type() : '';
		foreach ( $product->get_changes() as $prop => $value ) {
			if ( ! in_array( $prop, $skipped, true ) ) {
				$this->change( $id, (string) $prop, $old[ $prop ] ?? null, self::assigned( (string) $prop, $value ) );
			}
		}
	}

	/**
	 * A product object was saved.
	 *
	 * @param mixed $product The product.
	 */
	public function object_saved( $product ): void {
		$id = (int) array_pop( $this->objects );
		if ( 0 === $id ) {
			array_pop( $this->creating );
			return;
		}
		unset( $this->stock_set[ $id ] );
		$this->close( $id, $product instanceof \WC_Product ? $product->get_name( 'edit' ) : '' );
	}

	/**
	 * Stock is about to be set outside a product save: an order (checkout, refund, order edit) is
	 * changing it, and the save that follows is not a product edit.
	 *
	 * @param mixed $product The product or variation.
	 */
	public function stock_setting( $product ): void {
		if ( $product instanceof \WC_Product && ! isset( $this->saves[ $product->get_id() ] ) ) {
			$this->stock_set[ $product->get_id() ] = true;
		}
	}

	/**
	 * Open a save of a product, or go one deeper into the open one.
	 *
	 * @param int    $id   Product or variation ID.
	 * @param string $kind The event its status change makes, or ''.
	 * @param string $name The product's name.
	 */
	private function open( int $id, string $kind, string $name ): void {
		$this->saves[ $id ] = ( $this->saves[ $id ] ?? array(
			'depth'   => 0,
			'kind'    => '',
			'parent'  => 0,
			'type'    => '',
			'changed' => array(),
			'diff'    => array(),
		) );
		++$this->saves[ $id ]['depth'];
		$this->saves[ $id ]['name'] = $name;
		if ( '' === $this->saves[ $id ]['kind'] ) {
			$this->saves[ $id ]['kind'] = $kind;
		}
	}

	/**
	 * Close a save; the outermost records its one event, or nothing.
	 *
	 * @param int    $id   Product or variation ID.
	 * @param string $name The product's name now.
	 */
	private function close( int $id, string $name ): void {
		if ( ! isset( $this->saves[ $id ] ) ) {
			return;
		}
		$save = $this->saves[ $id ];
		if ( '' !== $name ) {
			$save['name'] = $name;
		}
		if ( --$save['depth'] > 0 ) {
			$this->saves[ $id ] = $save;
			return;
		}
		unset( $this->saves[ $id ] );
		$kind = '' !== $save['kind'] ? $save['kind'] : ( array() !== $save['changed'] ? 'edited' : '' );
		if ( '' !== $kind ) {
			$this->record( $kind, $id, $save );
		}
	}

	/**
	 * Note a field's change in an open save, when its value really changed.
	 *
	 * @param int    $id     Product or variation ID.
	 * @param string $field  Property name.
	 * @param mixed  $before Value before.
	 * @param mixed  $after  Value after.
	 */
	private function change( int $id, string $field, $before, $after ): void {
		if ( maybe_serialize( self::text( $before ) ) === maybe_serialize( self::text( $after ) ) ) {
			return;
		}
		if ( ! in_array( $field, $this->saves[ $id ]['changed'], true ) ) {
			$this->saves[ $id ]['changed'][] = $field;
		}
		if ( in_array( $field, self::DIFFED, true ) ) {
			$this->saves[ $id ]['diff'][ $field ] = Content::pair( (string) self::text( $before ), (string) self::text( $after ) );
		}
	}

	/**
	 * A property's value as it will be stored. The product editor posts "No shipping class" as -1,
	 * which WooCommerce's absint() makes 1: an ID that is no shipping class assigns none.
	 *
	 * @param string $prop  Property name.
	 * @param mixed  $value The value set.
	 * @return mixed
	 */
	private static function assigned( string $prop, $value ) {
		if ( 'shipping_class_id' === $prop && ! empty( $value ) && null === term_exists( (int) $value, 'product_shipping_class' ) ) {
			return 0;
		}
		return $value;
	}

	/**
	 * A value as it is compared and kept: scalars and dates as text, anything else as it is.
	 *
	 * @param mixed $value The value.
	 * @return mixed
	 */
	private static function text( $value ) {
		if ( $value instanceof \DateTimeInterface ) {
			return (string) $value->getTimestamp();
		}
		if ( is_bool( $value ) ) {
			return $value ? 'yes' : 'no';
		}
		return null === $value || is_scalar( $value ) ? (string) $value : $value;
	}

	/**
	 * Whether a post is a product that is more than an auto-draft.
	 *
	 * @param mixed $post The post.
	 * @return bool
	 * @phpstan-assert-if-true \WP_Post $post
	 */
	private static function is_product( $post ): bool {
		return $post instanceof \WP_Post && 'product' === $post->post_type && 'auto-draft' !== $post->post_status;
	}

	/**
	 * Record a product event; a variation's is recorded on its parent.
	 *
	 * @param string               $action created, edited, published, trashed, restored or deleted.
	 * @param int                  $id     Product or variation ID.
	 * @param array<string, mixed> $save   The save: name, and parent, type, changed and diff if known.
	 */
	private function record( string $action, int $id, array $save ): void {
		$parent  = (int) ( $save['parent'] ?? 0 );
		$product = 0 !== $parent ? $parent : $id;
		$name    = 0 !== $parent ? (string) get_post_field( 'post_title', $parent ) : (string) $save['name'];
		$name    = '' !== trim( $name ) ? $name : __( '(no title)', 'performant-activity-log' );
		$type    = (string) ( $save['type'] ?? '' );
		$data    = array( 'product_type' => '' !== $type ? $type : (string) \WC_Product_Factory::get_product_type( $product ) );
		if ( 0 !== $parent ) {
			$data['variation_id'] = $id;
		}
		if ( in_array( $action, array( 'edited', 'published' ), true ) && array() !== ( $save['changed'] ?? array() ) ) {
			$data['changed'] = $save['changed'];
			$data['diff']    = $save['diff'];
		}
		perflog_record(
			array(
				'type'        => 'woocommerce',
				'action'      => $action,
				'summary'     => self::summary( $action, 0 !== $parent, $name ),
				'object_type' => 'product',
				'object_id'   => $product,
				'data'        => $data,
			)
		);
	}

	/**
	 * One line for the log.
	 *
	 * @param string $action    The event.
	 * @param bool   $variation Whether a variation of the product changed.
	 * @param string $name      The product's name.
	 * @return string
	 */
	private static function summary( string $action, bool $variation, string $name ): string {
		$formats = array(
			/* translators: %s: product name. */
			'created'   => __( 'Created product “%s”', 'performant-activity-log' ),
			/* translators: %s: product name. */
			'edited'    => $variation ? __( 'Edited a variation of product “%s”', 'performant-activity-log' ) : __( 'Edited product “%s”', 'performant-activity-log' ),
			/* translators: %s: product name. */
			'published' => __( 'Published product “%s”', 'performant-activity-log' ),
			/* translators: %s: product name. */
			'trashed'   => __( 'Moved product “%s” to the trash', 'performant-activity-log' ),
			/* translators: %s: product name. */
			'restored'  => __( 'Restored product “%s” from the trash', 'performant-activity-log' ),
			/* translators: %s: product name. */
			'deleted'   => __( 'Deleted product “%s” permanently', 'performant-activity-log' ),
		);
		return sprintf( $formats[ $action ], $name );
	}
}
