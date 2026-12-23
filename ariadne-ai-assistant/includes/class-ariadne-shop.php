<?php
/**
 * The WooCommerce side of the plugin: the product feed Ariadne reads, and the order check of
 * the chat.
 *
 * Both answer on the site's own address with a query (`/?ariadne=products`, `/?ariadne=order`)
 * and not on the REST API, which security plugins often close to visitors.
 *
 * @package Ariadne_AI_Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The two addresses. Neither reads a cookie or writes to the shop.
 */
class Ariadne_Shop {

	/** Products in one page of the feed. */
	const PER_PAGE = 50;

	/** Sizes and colours listed for one product. */
	const MAX_VARIATIONS = 200;

	/** The body of an order check is a number and an email: never longer than this. */
	const MAX_BODY = 1024;

	/** Failed order checks allowed for one order number in an hour. */
	const FAILS_PER_NUMBER = 20;

	/**
	 * Failed order checks allowed for one address in ten minutes. High on purpose: behind a
	 * proxy every visitor has the proxy's address.
	 */
	const FAILS_PER_ADDRESS = 60;

	/** Set for half an hour when Connect starts, so Ariadne can read the products of a new site. */
	const CONNECTING = 'ariadne_connecting';

	/**
	 * Hooks. `wp_loaded` runs after WooCommerce has registered its products and orders.
	 */
	public static function init() {
		add_action( 'wp_loaded', array( __CLASS__, 'route' ) );
		add_action( 'before_woocommerce_init', array( __CLASS__, 'declare_compatibility' ) );
	}

	/**
	 * Whether WooCommerce runs on this site.
	 *
	 * @return bool
	 */
	public static function has_shop() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_products' );
	}

	/**
	 * Whether the chat may check orders: a connected shop with the switch on.
	 *
	 * @return bool
	 */
	public static function orders_on() {
		return self::has_shop() && Ariadne_Options::is_connected() && Ariadne_Options::is_enabled() && Ariadne_Options::orders_enabled();
	}

	/**
	 * Tells WooCommerce the plugin works with its order tables (HPOS): orders are read only
	 * through wc_get_order().
	 */
	public static function declare_compatibility() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ARIADNE_PLUGIN_FILE, true );
		}
	}

	/**
	 * Answers our two addresses and leaves every other request alone.
	 */
	public static function route() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- public read-only addresses; a nonce would expire inside cached pages.
		$what = isset( $_GET['ariadne'] ) && is_string( $_GET['ariadne'] ) ? sanitize_key( wp_unslash( $_GET['ariadne'] ) ) : '';
		if ( ( 'products' !== $what && 'order' !== $what ) || is_admin() ) {
			return;
		}
		$page = isset( $_GET['page'] ) ? max( 1, absint( $_GET['page'] ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		self::no_cache();

		if ( 'products' === $what ) {
			$open = self::has_shop() && ( Ariadne_Options::is_connected() || get_transient( self::CONNECTING ) );
			if ( ! $open || 'GET' !== $method ) {
				wp_send_json( array( 'error' => 'closed' ), 404 );
			}
			$list = self::products( $page );
			header( 'X-WP-Total: ' . $list['total'] );
			header( 'X-WP-TotalPages: ' . $list['pages'] );
			wp_send_json( $list['items'] );
		}

		if ( ! self::orders_on() ) {
			wp_send_json( array( 'error' => 'closed' ), 404 );
		}
		if ( 'POST' !== $method || ! self::same_origin() ) {
			wp_send_json( array( 'error' => 'refused' ), 403 );
		}
		$body = file_get_contents( 'php://input', false, null, 0, self::MAX_BODY + 1 );
		$data = is_string( $body ) && strlen( $body ) <= self::MAX_BODY ? json_decode( $body, true ) : null;
		if ( ! is_array( $data ) || ! isset( $data['number'], $data['email'] ) || ! is_string( $data['number'] ) || ! is_string( $data['email'] ) ) {
			wp_send_json( array( 'error' => 'invalid' ), 400 );
		}
		$address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$answer  = self::check_order( $data['number'], $data['email'], $address );
		wp_send_json( $answer, isset( $answer['error'] ) ? 429 : 200 );
	}

	/**
	 * Headers and constants that keep page caches and search engines away from the answers.
	 */
	private static function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the name every cache plugin reads.
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex' );
	}

	/**
	 * Whether the browser says the request comes from this site's own pages.
	 *
	 * @return bool
	 */
	private static function same_origin() {
		$origin = isset( $_SERVER['HTTP_ORIGIN'] ) ? esc_url_raw( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
		$from   = wp_parse_url( $origin, PHP_URL_HOST );
		$own    = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! is_string( $from ) || ! is_string( $own ) ) {
			return false;
		}
		$bare = static function ( $host ) {
			return preg_replace( '/^www\./', '', strtolower( $host ) );
		};
		return $bare( $from ) === $bare( $own );
	}

	// ---------------------------------------------------------------------------------------
	// Products.

	/**
	 * One page of the shop's published products, in the shape of WooCommerce's public product
	 * list plus what that list leaves out: the full category path, the barcode, and the price
	 * and stock of each size or colour.
	 *
	 * @param int $page From 1.
	 * @return array array( 'items' => array, 'total' => int, 'pages' => int )
	 */
	public static function products( $page ) {
		$found = wc_get_products(
			array(
				'status'   => 'publish',
				'limit'    => self::PER_PAGE,
				'page'     => $page,
				'paginate' => true,
				'orderby'  => 'ID',
				'order'    => 'ASC',
			)
		);
		$items = array();
		foreach ( $found->products as $product ) {
			// Hidden and password-protected products are not for every visitor.
			if ( 'hidden' === $product->get_catalog_visibility() || '' !== (string) get_post_field( 'post_password', $product->get_id() ) ) {
				continue;
			}
			$items[] = self::product( $product );
		}
		return array(
			'items' => $items,
			'total' => (int) $found->total,
			'pages' => (int) $found->max_num_pages,
		);
	}

	/**
	 * One product.
	 *
	 * @param WC_Product $product The product.
	 * @return array
	 */
	private static function product( $product ) {
		$image = $product->get_image_id() ? wp_get_attachment_image_url( $product->get_image_id(), 'woocommerce_single' ) : '';
		$item  = array(
			'id'                 => $product->get_id(),
			'name'               => $product->get_name(),
			'permalink'          => $product->get_permalink(),
			'sku'                => (string) $product->get_sku(),
			'gtin'               => self::gtin( $product ),
			'short_description'  => (string) $product->get_short_description(),
			'description'        => (string) $product->get_description(),
			'images'             => $image ? array( array( 'src' => $image ) ) : array(),
			'prices'             => self::prices( self::shown_price( $product ) ),
			'category_path'      => self::category_path( $product->get_id() ),
			'brands'             => self::term_names( $product->get_id(), 'product_brand' ),
			'attributes'         => self::attributes( $product ),
			'is_in_stock'        => $product->is_in_stock(),
			'stock_availability' => array( 'text' => self::availability( $product ) ),
		);
		if ( $product->is_type( 'variable' ) ) {
			$item['variations'] = self::variations( $product );
		}
		return $item;
	}

	/**
	 * The sizes and colours of a variable product, each with its own price and stock.
	 *
	 * @param WC_Product $product A variable product.
	 * @return array
	 */
	private static function variations( $product ) {
		$out = array();
		foreach ( array_slice( $product->get_children(), 0, self::MAX_VARIATIONS ) as $id ) {
			$variation = wc_get_product( $id );
			if ( ! $variation || ! $variation->is_type( 'variation' ) || 'publish' !== $variation->get_status() || '' === (string) $variation->get_price() ) {
				continue;
			}
			$options = array();
			foreach ( $variation->get_attributes() as $name => $value ) {
				// An empty value means "any": the shop did not make one for each.
				if ( '' === (string) $value ) {
					continue;
				}
				$options[] = array(
					'name'  => wc_attribute_label( $name, $product ),
					'value' => (string) $variation->get_attribute( $name ),
				);
			}
			$out[] = array(
				'id'          => $variation->get_id(),
				'sku'         => (string) $variation->get_sku(),
				'attributes'  => $options,
				'prices'      => self::prices( self::shown_price( $variation ) ),
				'is_in_stock' => $variation->is_in_stock(),
			);
		}
		return $out;
	}

	/**
	 * What a visitor pays, with or without tax as the shop shows it; null without a price.
	 *
	 * @param WC_Product $product The product.
	 * @return float|null
	 */
	private static function shown_price( $product ) {
		$price = $product->is_type( 'variable' ) ? $product->get_variation_price( 'min', true ) : $product->get_price();
		if ( '' === (string) $price || ! is_numeric( $price ) ) {
			return null;
		}
		return (float) ( $product->is_type( 'variable' ) ? $price : wc_get_price_to_display( $product ) );
	}

	/**
	 * A price as WooCommerce's public list writes it: whole cents and how the shop prints them.
	 *
	 * @param float|null $price The price.
	 * @return array
	 */
	private static function prices( $price ) {
		$decimals = min( 4, max( 0, wc_get_price_decimals() ) );
		$symbol   = html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' );
		$position = (string) get_option( 'woocommerce_currency_pos' );
		$space    = '_space' === substr( $position, -6 ) ? ' ' : '';
		$left     = 0 === strpos( $position, 'left' );
		return array(
			'price'                       => null === $price ? '' : (string) (int) round( $price * pow( 10, $decimals ) ),
			'currency_minor_unit'         => $decimals,
			'currency_decimal_separator'  => wc_get_price_decimal_separator(),
			'currency_thousand_separator' => wc_get_price_thousand_separator(),
			'currency_prefix'             => $left ? $symbol . $space : '',
			'currency_suffix'             => $left ? '' : $space . $symbol,
		);
	}

	/**
	 * The product's barcode (GTIN, EAN), a field WooCommerce has since 9.2.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	private static function gtin( $product ) {
		return method_exists( $product, 'get_global_unique_id' ) ? (string) $product->get_global_unique_id() : '';
	}

	/**
	 * The stock text the product page shows, as plain text.
	 *
	 * @param WC_Product $product The product.
	 * @return string
	 */
	private static function availability( $product ) {
		$shown = $product->get_availability();
		return isset( $shown['availability'] ) ? wp_strip_all_tags( (string) $shown['availability'] ) : '';
	}

	/**
	 * The path of the product's deepest category, root first.
	 *
	 * @param int $product_id The product.
	 * @return string[]
	 */
	private static function category_path( $product_id ) {
		$terms = get_the_terms( $product_id, 'product_cat' );
		if ( ! is_array( $terms ) ) {
			return array();
		}
		$best = array();
		foreach ( $terms as $term ) {
			$path = array( $term->name );
			foreach ( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$parent = get_term( $ancestor, 'product_cat' );
				if ( $parent instanceof WP_Term ) {
					array_unshift( $path, $parent->name );
				}
			}
			if ( count( $path ) > count( $best ) ) {
				$best = $path;
			}
		}
		return $best;
	}

	/**
	 * The names of a product's terms, as `{ name }` objects.
	 *
	 * @param int    $product_id The product.
	 * @param string $taxonomy   The taxonomy; one the shop does not have gives none.
	 * @return array
	 */
	private static function term_names( $product_id, $taxonomy ) {
		$terms = taxonomy_exists( $taxonomy ) ? get_the_terms( $product_id, $taxonomy ) : false;
		$out   = array();
		foreach ( is_array( $terms ) ? $terms : array() as $term ) {
			$out[] = array( 'name' => $term->name );
		}
		return $out;
	}

	/**
	 * The attributes the product page shows, and those a visitor picks from.
	 *
	 * @param WC_Product $product The product.
	 * @return array
	 */
	private static function attributes( $product ) {
		$out = array();
		foreach ( $product->get_attributes() as $attribute ) {
			if ( ! $attribute instanceof WC_Product_Attribute || ( ! $attribute->get_visible() && ! $attribute->get_variation() ) ) {
				continue;
			}
			$names = $attribute->is_taxonomy()
				? wc_get_product_terms( $product->get_id(), $attribute->get_name(), array( 'fields' => 'names' ) )
				: $attribute->get_options();
			$terms = array();
			foreach ( $names as $name ) {
				$terms[] = array( 'name' => (string) $name );
			}
			$out[] = array(
				'name'  => wc_attribute_label( $attribute->get_name(), $product ),
				'terms' => $terms,
			);
		}
		return $out;
	}

	// ---------------------------------------------------------------------------------------
	// Orders.

	/**
	 * Looks an order up by its number and billing email. Every miss gives the same answer, so
	 * it never says which of the two was wrong. A hit gives the status, the date and the
	 * voucher number: never a name, an address, a product or an amount.
	 *
	 * @param string $number  What the visitor typed.
	 * @param string $email   What the visitor typed.
	 * @param string $address The caller's network address, only for the limit.
	 * @return array
	 */
	public static function check_order( $number, $email, $address ) {
		$number = ltrim( trim( sanitize_text_field( $number ) ), '#' );
		$email  = strtolower( trim( sanitize_email( $email ) ) );
		$miss   = array( 'found' => false );
		if ( '' === $number || strlen( $number ) > 40 || '' === $email ) {
			return $miss;
		}

		$limits = array(
			'ariadne_on_' . md5( strtolower( $number ) ) => array( self::FAILS_PER_NUMBER, HOUR_IN_SECONDS ),
			'ariadne_oa_' . md5( $address )              => array( self::FAILS_PER_ADDRESS, 10 * MINUTE_IN_SECONDS ),
		);
		foreach ( $limits as $key => $limit ) {
			if ( (int) get_transient( $key ) >= $limit[0] ) {
				return array( 'error' => 'busy' );
			}
		}

		// The filter WooCommerce's own tracking page uses: plugins that change order numbers hook it.
		$order_id = apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
		$order    = is_numeric( $order_id ) ? wc_get_order( absint( $order_id ) ) : false;
		$matches  = $order instanceof WC_Order
			&& 'shop_order' === $order->get_type()
			&& ! in_array( $order->get_status(), array( 'checkout-draft', 'auto-draft', 'trash' ), true )
			&& '' !== (string) $order->get_billing_email()
			&& hash_equals( strtolower( trim( $order->get_billing_email() ) ), $email );
		if ( ! $matches ) {
			foreach ( $limits as $key => $limit ) {
				set_transient( $key, (int) get_transient( $key ) + 1, $limit[1] );
			}
			return $miss;
		}

		$created = $order->get_date_created();
		return array(
			'found'    => true,
			'status'   => $order->get_status(),
			'label'    => wp_strip_all_tags( wc_get_order_status_name( $order->get_status() ) ),
			'date'     => $created ? $created->date( 'Y-m-d' ) : '',
			'tracking' => self::tracking( $order ),
		);
	}

	/**
	 * The voucher numbers of an order, at most three. Reads the field that the common shipment
	 * tracking plugins share; the filter `ariadne_order_tracking_numbers` adds any other.
	 *
	 * @param WC_Order $order The order.
	 * @return string[]
	 */
	private static function tracking( $order ) {
		$numbers = array();
		$items   = $order->get_meta( '_wc_shipment_tracking_items' );
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( is_array( $item ) && isset( $item['tracking_number'] ) ) {
				$numbers[] = $item['tracking_number'];
			}
		}
		$out = array();
		foreach ( (array) apply_filters( 'ariadne_order_tracking_numbers', $numbers, $order ) as $number ) {
			$clean = is_scalar( $number ) ? strtoupper( preg_replace( '/[\s-]+/', '', (string) $number ) ) : '';
			if ( 1 === preg_match( '/^[A-Z0-9]{8,30}$/', $clean ) ) {
				$out[] = $clean;
			}
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 3 );
	}
}
