<?php

namespace ThriveDesk;

use ThriveDesk\Api\ApiResponse;
use WC_Product_Query;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Api {
	/**
	 * Request parameters that make up the signed inbound contract, across every
	 * integration (EDD, WooCommerce, FluentCRM, Autonami, WPPostSync). The SaaS
	 * signs an HMAC over exactly the params it sends; verify_token() hashes only
	 * these, so a store plugin that injects its own query var into the request
	 * (WOOF's woof_parse_query, a cache-buster, utm_*, a multilingual lang) can't
	 * alter the signature. Keep in step with the signers in
	 * app/apps/<Integration>/Services/*Service.php.
	 *
	 * @var string[]
	 */
	private const SIGNED_PARAMS = [
		'listener',
		'plugin',
		'action',
		'email',
		'shipping_param',
		'order_id',
		'order_status',
		'item',
		'item_id',
		'quantity',
		'coupon',
		'amount',
		'reason',
		'subscription_status',
		'order_types',
		'sync_type',
		'extra',
		'query',
	];

	/**
	 * Upper bound on a line item's quantity for the inbound add-item and
	 * quantity-update actions. An agent is correcting an order from the panel,
	 * not placing a wholesale one, so a four-figure quantity is a mistake or an
	 * abuse of a leaked signature rather than a real request.
	 */
	private const MAX_ITEM_QUANTITY = 999;

	/**
	 * How many products the inbox's "Add item" list is given. The app asks for
	 * it each time a conversation is opened, so it cannot be the whole of a
	 * large store.
	 */
	private const MAX_LISTED_PRODUCTS = 100;

	/**
	 * The single instance of this class
	 */
	private static $instance = null;

	private $apiResponse;
	private $plugin = null;
	private $order_id = null;
	private $order_status = null;
	private $quantity = null;
	private $item = null;
	private $coupon = null;
	private $amount = null;
	private $reason = null;
	private $item_id = null;
	private $subscription_status = null;
	private $order_types = null;

	/**
	 * Construct Api class.
	 *
	 * @since  0.0.1
	 * @access private
	 */
	private function __construct() {
		// wp_loaded, not init: the listener drives other plugins (order
		// status changes fire WooCommerce Subscriptions' scheduler, which
		// only finishes its own setup at init 10). Running inside init can
		// execute before that setup and fatal mid-request.
		add_action( 'wp_loaded', [ $this, 'api_listener' ] );

		$this->apiResponse = new ApiResponse();
	}


	/**
	 * Main Api Instance.
	 *
	 * Ensures that only one instance of Api exists in memory at any one
	 * time. Also prevents needing to define globals all over the place.
	 *
	 * @return object|Api
	 * @access public
	 * @since  0.0.1
	 */
	public static function instance(): object {
		if ( ! isset( self::$instance ) && ! ( self::$instance instanceof Admin ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Available plugins
	 *
	 * @return array
	 * @since 0.0.1
	 */
	private function _available_plugins(): array {
		return [
			'edd'         => 'EDD',
			'woocommerce' => 'WooCommerce',
			'fluentcrm'   => 'FluentCRM',
			'wppostsync'  => 'WPPostSync',
			'autonami'    => 'Autonami',
		];
	}

	/**
	 * Api listener
	 *
	 * @return void
	 * @since 0.0.1
	 */
	public function api_listener(): void {
		// The listener flag only decides whether the request is ours at all; it
		// is part of the signed contract too, so a forged one still has to get
		// past verify_token() below.
		$listener = sanitize_key( $_GET['listener'] ?? '' );
		if ( 'thrivedesk' !== $listener ) {
			return;
		}

		// Response state is per-request and this is the request entry point.
		$this->apiResponse = new ApiResponse();

		try {
			// One array for the whole request: verify_token() hashes exactly
			// this and every handler reads exactly this, so the payload that
			// was signed is always the payload that runs.
			$contract = $this->contract();

			$action = strtolower( sanitize_key( $this->contract_string( 'action' ) ) );
			$plugin = strtolower( sanitize_key( $this->contract_string( 'plugin' ) ) ) ?: 'edd';

			$this->order_id     = sanitize_key( $this->contract_string( 'order_id' ) );
			$this->order_status = sanitize_key( $this->contract_string( 'order_status' ) );
			$this->quantity     = sanitize_key( $this->contract_string( 'quantity' ) );
			$this->item         = sanitize_key( $this->contract_string( 'item' ) );
			$this->item_id      = sanitize_key( $this->contract_string( 'item_id' ) );
			$this->coupon       = sanitize_key( $this->contract_string( 'coupon' ) );
			$this->amount       = sanitize_key( $this->contract_string( 'amount' ) );
			$this->reason       = sanitize_key( $this->contract_string( 'reason' ) );
			// subscription_status is a status key with a dash (e.g. 'cancelled',
			// 'pending-cancel') and order_types a comma list ('parent,renewal'),
			// so sanitize_text_field instead of sanitize_key for both. contract()
			// already unslashed the values, so no wp_unslash() here.
			$this->subscription_status = sanitize_text_field( $this->contract_string( 'subscription_status' ) );
			$this->order_types         = sanitize_text_field( $this->contract_string( 'order_types' ) );

			// Everything before verify_token() answers the same way. The
			// activation check used to run first, so four unauthenticated
			// requests (?plugin=woocommerce, edd, fluentcrm, autonami) told an
			// anonymous caller exactly which commerce and CRM stack the store
			// runs. An unknown plugin key is folded into the same answer.
			$plugin_name       = $this->_available_plugins()[ $plugin ] ?? null;
			$plugin_class_name = null !== $plugin_name ? 'ThriveDesk\\Plugins\\' . $plugin_name : null;

			if ( null === $plugin_class_name || ! class_exists( $plugin_class_name ) ) {
				$this->apiResponse->error( 401, 'Request unauthorized' );
			}

			// Constructing the singleton has to happen first — verify_token()
			// needs get_plugin_data('api_token') — but every integration's
			// constructor is a no-op, so this introspects nothing.
			$this->plugin = $plugin_class_name::instance();

			if ( ! $this->verify_token( $contract ) ) {
				$this->apiResponse->error( 401, 'Request unauthorized' );
			}

			// Past this point the caller holds the integration's shared secret,
			// so a specific diagnosis is no longer a disclosure.
			if ( ! method_exists( $this->plugin, 'is_plugin_active' ) ) {
				$this->apiResponse->error( 500, "Method 'is_plugin_active' not exist in class '{$plugin_class_name}'" );
			}

			if ( ! $this->plugin->is_plugin_active() ) {
				$this->apiResponse->error( 500, "The plugin '{$plugin_name}' isn't installed or active." );
			}

			// Only connect/disconnect may run before the integration is
			// connected. Every data or mutation action requires a completed
			// connection, so a valid signature alone (e.g. during the connect
			// handshake, before the SaaS callback flips 'connected') can't drive
			// store changes.
			if ( 'connect' !== $action && 'disconnect' !== $action && ! $this->plugin->get_plugin_data( 'connected' ) ) {
				$this->apiResponse->error( 401, 'Request unauthorized' );
			}

			if ( isset( $action ) && 'connect' === $action ) {
				$this->connect_action_handler();
			} elseif ( isset( $action ) && 'disconnect' === $action ) {
				$this->disconnect_action_handler();
			} elseif ( isset( $action ) && 'get_fluentcrm_data' === $action ) {
				$this->fluentcrm_handler();
			} elseif ( isset( $action ) && 'handle_autonami' === $action ) {
				$this->autonami_handler();
			} elseif ( isset( $action ) && 'get_wppostsync_data' === $action ) {
				// The one contract param that used to reach a handler unsanitized.
				$remote_query_string = strtolower( sanitize_text_field( $this->contract_string( 'query' ) ) );
				$this->wp_postsync_data_handler( $remote_query_string );
			} elseif ( isset( $action ) && 'get_woocommerce_product_list' === $action ) {
				$this->get_woocommerce_product_list();
			} elseif ( isset( $action ) && 'get_woocommerce_order_status' === $action ) {
				$this->get_woocommerce_order_status();
			} elseif ( isset( $action ) && 'get_woocommerce_order_status_list' === $action ) {
				$this->get_woocommerce_status_list();
			} elseif ( isset( $action ) && 'woocommerce_order_status_update' === $action ) {
				$this->woocommerce_order_status_update( $this->order_id, $this->order_status );
			} elseif ( isset( $action ) && 'woocommerce_subscription_cancel' === $action ) {
				$this->woocommerce_subscription_cancel( $this->order_id, $this->subscription_status, $this->order_types );
			} elseif ( isset( $action ) && 'woocommerce_order_quantity_update' === $action ) {
				$this->woocommerce_order_quantity_update( $this->order_id, $this->item_id, $this->quantity );
			} elseif ( isset( $action ) && 'woocommerce_order_apply_coupon' === $action ) {
				$this->woocommerce_order_apply_coupon( $this->order_id, $this->coupon );
			} elseif ( isset( $action ) && 'add_item_on_woocommerce_order' === $action ) {
				$this->wc_order_add_new_item( $this->order_id, $this->item );
			} elseif ( isset( $action ) && 'remove_item_from_woocommerce_order' === $action ) {
				$this->wc_order_remove_item( $this->order_id, $this->item );
			} else {
				$this->plugin_data_action_handler();
			}
		} catch ( \Throwable $e ) {
			// \Throwable, not \Exception: dereferencing a missing order or
			// handing a scalar to a method that declares `array` raises an
			// \Error, which `catch (\Exception)` let escape as a white screen
			// with no JSON body at all.
			//
			// wp_send_json() ends the request via wp_die(), which the WordPress
			// test suite turns into a throwable. That is a finished response,
			// not a failure — let it through rather than answering twice.
			if ( $this->apiResponse->has_responded() ) {
				throw $e;
			}

			$this->apiResponse->error( 500, 'Can\'t not prepare data' );
		}

		wp_die();
	}

	/**
	 * handler autonami action
	 */
	public function autonami_handler() {
		$syncType                     = strtolower( sanitize_key( $this->contract_string( 'sync_type' ) ) );
		$this->plugin->customer_email = sanitize_email( $this->contract_string( 'email' ) );

		if ( $syncType ) {
			$this->plugin->sync_conversation_with_autonami( $syncType, $this->contract_extra() );

			$this->apiResponse->success( 200, [], 'Success' );
		} else {
			if ( ! method_exists( $this->plugin, 'prepare_data' ) ) {
				$this->apiResponse->error( 500, "Method 'prepare_data' not exist in plugin" );
			}

			if ( ! $this->plugin->is_customer_exist() ) {
				$this->apiResponse->error( 404, "Customer not found." );
			}

			$data = $this->plugin->prepare_data();

			$this->apiResponse->success( 200, $data, 'Success' );
		}
	}

	/**
	 * get woocommerce order status
	 *
	 * @since 0.9.0
	 */
	public function get_woocommerce_order_status() {
		$email    = sanitize_email( $this->contract_string( 'email' ) );
		// Use sanitize_text_field instead of sanitize_key because custom order numbers
		// can contain characters like slashes, dashes, or spaces (e.g., "2025/001").
		$order_id = sanitize_text_field( $this->contract_string( 'order_id' ) );

		if ( ! $order_id ) {
			$this->apiResponse->error( 400, 'order_id is required.' );
		}

		if ( ! method_exists( $this->plugin, 'order_status' ) ) {
			$this->apiResponse->error( 500, "Method 'order_status' not exist in plugin" );
		}

		$this->plugin->customer_email = $email;

		$data = $this->plugin->order_status( $order_id );

		if ( empty( $data ) ) {
			$this->apiResponse->error( 404, "Order not found." );
		}

		$this->apiResponse->success( 200, $data, 'Success' );
	}

	/**
	 * @return void
	 */
	public function get_woocommerce_product_list() {

		$query = new WC_Product_Query( array(
			'status' => 'publish',
			'limit'  => self::MAX_LISTED_PRODUCTS,
			'return' => 'ids',
		) );

		$products    = $query->get_products();
		$productList = [];

		foreach ( $products as $product_id ) {
			$product = wc_get_product( $product_id );
			$thumbnail_id = get_post_thumbnail_id( $product_id );
			$image_src_array = [];

			if( $thumbnail_id){
				$image_src_array = wp_get_attachment_image_src( $thumbnail_id );
			}

			$productInfo = array(
				"product_id"        => $product_id,
				"title"             => $product->get_name(),
				"product_permalink" => get_permalink( $product_id ),
				"image"             =>  is_array( $image_src_array ) && ! empty( $image_src_array ) ? $image_src_array[0] : '',
				"sale_price"        => get_woocommerce_currency_symbol() . $product->get_regular_price(),
				"stock"             => ( 'instock' === $product->get_stock_status() ) ? 'In Stock' : 'Out of Stock',
			);

			array_push( $productList, $productInfo );
		}

		$data = $productList;

		$this->apiResponse->success( 200, $data, 'Success' );
	}

	/**
	 * @return void
	 */
	public function get_woocommerce_status_list() {

		$statuses = wc_get_order_statuses();

		$this->apiResponse->success( 200, $statuses, 'Success' );
	}

	/**
	 * Add a product to an existing order as a new line item.
	 *
	 * @param string $order_id
	 * @param string $item     Product (or variation) id to add.
	 *
	 * @return void
	 */
	public function wc_order_add_new_item( string $order_id, $item ) {
		// The quantity is a property of the request, so it is checked before the
		// store is touched. sanitize_key() keeps '-', so quantity=-10 used to
		// arrive intact and produce a negative line total that drove the order
		// total *down* — a discount anyone holding a signature could mint.
		$quantity = (int) $this->quantity;

		if ( $quantity <= 0 ) {
			$this->apiResponse->error( 400, 'Quantity must be greater than zero.' );
		}

		if ( $quantity > self::MAX_ITEM_QUANTITY ) {
			$this->apiResponse->error( 400, 'Quantity must not exceed ' . self::MAX_ITEM_QUANTITY . '.' );
		}

		$order = $this->guard_order_ownership( $order_id );

		// wc_get_product_object( 'line_item', … ) has no 'line_item' product
		// type, so it silently handed back a blank WC_Product_Simple for any id
		// — including ids that are not products at all. wc_get_product() returns
		// false instead, which is checkable.
		$product = wc_get_product( absint( $item ) );

		if ( ! $product || ! $product->is_purchasable() ) {
			$this->apiResponse->error( 400, 'Product is not available for purchase.' );
		}

		// WC_Order::add_product() is the API for this. The hand-built
		// WC_Order_Item_Product passed the *unit* price to set_subtotal() while
		// set_total() got the line price, so every added line looked
		// pre-discounted by (quantity - 1) units; it also skipped the tax class
		// and the variation's attributes.
		$order->add_product( $product, $quantity );
		$order->calculate_totals();

		$this->apiResponse->success( 200, [], 'Success' );
	}

	/**
	 * The product id an order line goes by in the inbox, which is the
	 * variation's own when the customer bought one.
	 *
	 * @param \WC_Order_Item_Product $item
	 *
	 * @return string
	 */
	private function line_product_id( $item ): string {
		return (string) ( $item->get_variation_id() ?: $item->get_product_id() );
	}

	/**
	 * @param $order_id
	 * @param $product_id
	 *
	 * @return void
	 */
	public function wc_order_remove_item( string $order_id, string $product_id ) {
		$order = $this->guard_order_ownership( $order_id );

		foreach ( $order->get_items() as $item_id => $item ) {
			if ( $this->line_product_id( $item ) === $product_id ) {
				// Not wc_delete_order_item(): the order would keep the line in
				// memory, and calculate_totals() would go on charging for it.
				$order->remove_item( $item_id );
			}
		}

		$order->calculate_totals();

		$this->apiResponse->success( 200, [], 'Success' );
	}


	/**
	 * @param $order_id
	 * @param $orderStatus
	 *
	 * @return void
	 */
	public function woocommerce_order_status_update( string $order_id, string $orderStatus ) {
		$this->guard_order_ownership( $order_id );

		if ( ! method_exists( $this->plugin, 'update_order_status' ) ) {
			$this->apiResponse->error( 500, "Method 'update_order_status' not exist in plugin" );
		}

		// The panel sends the customer-facing order number, which on stores
		// running sequential order numbering differs from the post ID. The
		// plugin resolves it and reports a miss instead of a blind success.
		// It also refuses a status the store does not offer: WooCommerce
		// silently coerces an unknown status to 'pending' and allows 'trash',
		// so forwarding an arbitrary string was a way to reset or bin an order.
		try {
			$updated = $this->plugin->update_order_status( $order_id, $orderStatus );
		} catch ( \InvalidArgumentException $e ) {
			$this->apiResponse->error( 400, $e->getMessage() );
		}

		if ( ! $updated ) {
			$this->apiResponse->error( 404, 'Order not found.' );
		}

		$this->apiResponse->success( 200, [], 'Success' );
	}

	/**
	 * Cancel (or mark pending-cancel) any WooCommerce Subscriptions related
	 * to the given order. Delegates to the plugin class.
	 *
	 * Runs as an automatic follow-up to every panel cancel/refund, so an
	 * order with no related subscriptions (or a store without the
	 * Subscriptions extension) responds 200 with an empty id list rather
	 * than an error. Only bad input or a missing order is a failure.
	 *
	 * @param string $order_id
	 * @param string $subscription_status  'cancelled' or 'pending-cancel'.
	 * @param string $order_types          Comma list of order relationships
	 *                                     ('parent', 'renewal'). Empty means parent.
	 *
	 * @since 2.5.0
	 */
	public function woocommerce_subscription_cancel( string $order_id, string $subscription_status, string $order_types = '' ) {
		if ( ! $order_id ) {
			$this->apiResponse->error( 400, 'order_id is required.' );
		}

		$this->guard_order_ownership( $order_id );

		if ( ! method_exists( $this->plugin, 'cancel_subscriptions_for_order' ) ) {
			$this->apiResponse->error( 500, "Method 'cancel_subscriptions_for_order' not exist in plugin" );
		}

		$order_types = $order_types ? array_map( 'trim', explode( ',', $order_types ) ) : [ 'parent' ];

		try {
			$result = $this->plugin->cancel_subscriptions_for_order( $order_id, $subscription_status, $order_types );
		} catch ( \InvalidArgumentException $e ) {
			$this->apiResponse->error( 400, $e->getMessage() );
		} catch ( \RuntimeException $e ) {
			$this->apiResponse->error( 404, $e->getMessage() );
		}

		$this->apiResponse->success( 200, [ 'subscription_ids' => array_map( 'strval', $result['updated_ids'] ) ], 'Success' );
	}

	/**
	 * Change the quantity of one line item on an order, keeping the line's
	 * money in step with it.
	 *
	 * @param string $order_id
	 * @param string $product_id
	 * @param string $quantity
	 *
	 * @return void
	 */
	public function woocommerce_order_quantity_update( string $order_id, string $product_id, string $quantity ) {
		// Validate the request's own scalars before resolving the order: the
		// guard answers 404 for a missing order, and a bad quantity has to stay
		// reported as a bad quantity. Nothing here observes the store.
		$quantity = (int) $quantity;

		if ( $quantity <= 0 ) {
			$this->apiResponse->error( 400, 'Quantity must be greater than zero.' );
		}

		if ( $quantity > self::MAX_ITEM_QUANTITY ) {
			$this->apiResponse->error( 400, 'Quantity must not exceed ' . self::MAX_ITEM_QUANTITY . '.' );
		}

		$order = $this->guard_order_ownership( $order_id );

		foreach ( $order->get_items() as $item ) {
			if ( $this->line_product_id( $item ) !== $product_id ) {
				continue;
			}

			// Write through the item API, not wc_update_order_item_meta( '_qty' ).
			// That wrote the quantity straight to meta and left _line_subtotal /
			// _line_total untouched, so calculate_totals() re-summed the stale
			// line money: an order bumped to 1000 units still charged for one.
			//
			// Scale from the line's own unit price so the customer keeps the
			// price they originally paid rather than today's catalogue price.
			$old_quantity = max( 1, (int) $item->get_quantity() );
			$unit_subtotal = (float) $item->get_subtotal() / $old_quantity;
			$unit_total    = (float) $item->get_total() / $old_quantity;

			$item->set_quantity( $quantity );
			$item->set_subtotal( $unit_subtotal * $quantity );
			$item->set_total( $unit_total * $quantity );
			$item->save();
		}

		$order->calculate_totals();

		$this->apiResponse->success( 200, [], 'Success' );
	}

	/**
	 * @param $order_id
	 * @param $coupon
	 *
	 * @return void
	 */
	public function woocommerce_order_apply_coupon( string $order_id, string $coupon ) {
		// An empty coupon used to fall off the end of the method: no branch was
		// taken, no response was sent, and the request ended at wp_die() with an
		// empty 200 body the panel could not tell from a success.
		if ( '' === trim( $coupon ) ) {
			$this->apiResponse->error( 400, 'coupon is required.' );
		}

		$order = $this->guard_order_ownership( $order_id );

		$res = $order->apply_coupon( $coupon );

		if ( isset( $res->errors ) ) {
			$this->apiResponse->error( 404, "Coupon does not exist!." );
		}

		$this->apiResponse->success( 200, [], 'Success' );
	}

	/**
	 * data handler for FluentCRM
	 *
	 * @return void
	 * @since 0.7.0
	 */
	public function fluentcrm_handler(): void {
		$syncType                     = strtolower( sanitize_key( $this->contract_string( 'sync_type' ) ) );
		$this->plugin->customer_email = sanitize_email( $this->contract_string( 'email' ) );

		if ( $syncType ) {
			$this->plugin->sync_conversation_with_fluentcrm( $syncType, $this->contract_extra() );

			$this->apiResponse->success( 200, [], 'Success' );
		} else {
			if ( ! method_exists( $this->plugin, 'prepare_fluentcrm_data' ) ) {
				$this->apiResponse->error( 500, "Method 'prepare_fluentcrm_data' not exist in plugin" );
			}

			if ( ! $this->plugin->is_customer_exist() ) {
				$this->apiResponse->error( 404, "Customer not found." );
			}
			$data = $this->plugin->prepare_fluentcrm_data();

			$this->apiResponse->success( 200, $data, 'Success' );
		}
	}

	/**
	 * data handler for wp-post-sync
	 *
	 * @param $remote_query_string
	 *
	 * @since 0.8.0
	 */
	public function wp_postsync_data_handler( $remote_query_string ): void {
		$search_data = $this->plugin->get_post_search_result( $remote_query_string );

		$this->apiResponse->success( 200, $search_data, 'Success' );
	}

	/**
	 * Handle plugin connect request
	 *
	 * @return void
	 * @since 0.0.4
	 */
	public function connect_action_handler(): void {
		$this->plugin->connect();

		$this->apiResponse->success( 200, [], 'Site connected successfully' );
	}

	/**
	 * Handle plugin disconnect request
	 *
	 * @return void
	 * @since 0.0.4
	 */
	public function disconnect_action_handler(): void {
		$this->plugin->disconnect();

		$this->apiResponse->success( 200, [], 'Site has been disconnected' );
	}

	/**
	 * Handle plugin data request
	 *
	 * @return void
	 * @since 0.0.4
	 */
	public function plugin_data_action_handler() {

		$email = sanitize_email( $this->contract_string( 'email' ) );

		// isset() == 1 is true for *any* value the key holds, so a signed
		// shipping_param=false still switched shipping lookups on. Read the
		// value. wp_validate_boolean() takes 'false' and '0' as false, which is
		// what the SaaS sends. The contract is hashed and read as the raw strings
		// it arrived as, so this is the one place the value is coerced.
		$enableShipping = wp_validate_boolean( $this->contract()['shipping_param'] ?? false );

		if ( ! method_exists( $this->plugin, 'prepare_data' ) ) {
			$this->apiResponse->error( 500, "Method 'prepare_data' not exist in plugin" );
		}

		$this->plugin->customer_email = $email;
		$this->plugin->shipping_param = $enableShipping;

		$phone = $this->contract_phone();

		if ( '' === $this->contract_string( 'email' ) && '' !== $phone && method_exists( $this->plugin, 'orders_by_phone' ) ) {
			$orders = $this->plugin->orders_by_phone( $phone );

			if ( ! $orders ) {
				$this->apiResponse->error( 404, 'Customer not found.' );
			}

			$this->apiResponse->success( 200, [ 'orders' => $orders ], 'Success' );
		}

		if ( ! $this->plugin->is_customer_exist() ) {
			$this->apiResponse->error( 404, "Customer not found." );
		}

		$data = $this->plugin->prepare_data();

		$this->apiResponse->success( 200, $data, 'Success' );
	}

	/**
	 * Reject an inbound WooCommerce mutation whose signed customer email, or
	 * signed phone when no email is sent, does not match the target order's
	 * billing details. This is a second factor on top of the HMAC.
	 *
	 * Returns the resolved order so the caller never has to look it up again.
	 * The guard used to let "order not found" fall through for the mutator to
	 * report, but four of the six then called wc_get_order() and dereferenced
	 * `false` — an \Error, which the dispatcher's `catch (\Exception)` could not
	 * catch. Resolving here answers the 404 once, in one place.
	 *
	 * @param string $order_id Customer-facing order number or post ID.
	 *
	 * @return \WC_Order
	 */
	private function guard_order_ownership( string $order_id ) {
		if ( ! method_exists( $this->plugin, 'order_belongs_to_customer' )
			|| ! method_exists( $this->plugin, 'get_order_by_number_or_id' ) ) {
			// Can't verify ownership without the WooCommerce resolver: fail closed.
			$this->apiResponse->error( 403, 'Order does not belong to this customer.' );
		}

		$email = sanitize_email( $this->contract_string( 'email' ) );
		$phone = $this->contract_phone();

		if ( '' === $this->contract_string( 'email' ) ) {
			$order = $this->plugin->get_order_by_number_or_id( $order_id );
			$owns  = $order ? $this->plugin->order_has_phone( $order, $phone ) : null;
		} else {
			$owns = $this->plugin->order_belongs_to_customer( $order_id, $email );
		}

		// null = order not found, which is a 404 below rather than a misleading
		// ownership error. A definite false is a real mismatch.
		if ( false === $owns ) {
			$this->apiResponse->error( 403, 'Order does not belong to this customer.' );
		}

		$order = $this->plugin->get_order_by_number_or_id( $order_id );

		if ( ! $order ) {
			$this->apiResponse->error( 404, 'Order not found.' );
		}

		return $order;
	}

	/**
	 * The signed inbound contract: exactly the params the SaaS signs, read from
	 * $_REQUEST (WordPress builds it as $_GET + $_POST in wp_magic_quotes(), so
	 * this works whether the panel sends the payload on the query string or in
	 * the body) and unslashed back to the raw values the SaaS hashed.
	 *
	 * Hash only these, never the whole $_REQUEST: a third-party plugin on the
	 * store can add its own query var to every request (this hit a customer whose
	 * WOOF plugin injected woof_parse_query), and folding that into the HMAC
	 * breaks the signature the SaaS computed over the contract alone.
	 *
	 * Every handler reads through here and verify_token() hashes this same array,
	 * so what was signed is always what runs. The dispatcher used to read $_GET
	 * while the HMAC covered $_REQUEST, which let a POSTed `action=connect` sign a
	 * query-string `action=disconnect`. This is a pure function of $_REQUEST, so
	 * the array the signature was checked against and the array the handlers read
	 * are the same array however often it is derived.
	 *
	 * @return array
	 */
	private function contract(): array {
		return wp_unslash( array_intersect_key( $_REQUEST, array_flip( self::SIGNED_PARAMS ) ) );
	}

	/**
	 * One contract param as a raw string. Anything the SaaS never sends as a
	 * scalar (an array smuggled in as `order_id[]=…`) collapses to '' instead of
	 * fataling the sanitizers, which all expect a string.
	 *
	 * @param string $key Contract param name.
	 *
	 * @return string
	 */
	private function contract_string( string $key ): string {
		$value = $this->contract()[ $key ] ?? '';

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * The `extra` conversation-sync payload, guaranteed to be an array.
	 *
	 * Both sync_conversation_with_*() methods declare `array $extra`, so a
	 * signed scalar (`extra=1`) raised a TypeError — an \Error, which the
	 * dispatcher could not catch. Answer 400 instead. The values inside are
	 * still untrusted; ConversationSyncData::fromExtra() allowlists them.
	 *
	 * @return array
	 */
	private function contract_extra(): array {
		$extra = $this->contract()['extra'] ?? [];

		if ( ! is_array( $extra ) ) {
			$this->apiResponse->error( 400, 'extra must be an object.' );
		}

		return $extra;
	}

	private function contract_phone(): string {
		$phone = $this->contract()['extra']['phone'] ?? '';

		return is_string( $phone ) && preg_match( Plugins\WooCommerce::E164_PATTERN, $phone ) ? $phone : '';
	}

	/**
	 * Verify api request token
	 *
	 * @param array $contract The signed contract params, as built by contract().
	 *
	 * @return boolean
	 * @since 0.0.4
	 */
	private function verify_token( array $contract ): bool {
		$api_token = $this->plugin->get_plugin_data( 'api_token' );

		// An empty key is forgeable: hash_hmac() with '' yields a value anyone
		// can reproduce. A disconnected or never-connected integration has no
		// token, so reject rather than authorize against an empty secret.
		if (empty($api_token)) {
			return false;
		}

		$signature = (string) ( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TD_SIGNATURE'] ?? '' ) ) );
		if (empty($signature)) {
			return false;
		}

		// Hash the values exactly as they arrived. The SaaS signs what it
		// sends, so anything that rewrites them first hashes a value the sender
		// never signed and 401s a legitimate request - sanitize_text_field()
		// collapsing whitespace did it, and so did swapping the strings
		// "true"/"false" for real booleans, which turned a signed
		// shipping_param=true into `true` in the JSON. Worse for sanitizing:
		// the handlers below use sanitize_key()/sanitize_email() instead, so
		// the value that was hashed and the value that ran could differ
		// ('%20123' hashes as '123' but executes as '20123'). Sanitizing
		// happens at the point of use, after the signature has been checked.
		$expected = hash_hmac( 'SHA1', wp_json_encode( $contract ), $api_token );

		// Computed digest first: hash_equals()'s timing guarantee is on the
		// length of the first argument, which must be the known-good value.
		return hash_equals( $expected, $signature );
	}
}