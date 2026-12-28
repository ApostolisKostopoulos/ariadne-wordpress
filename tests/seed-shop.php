<?php
/**
 * Fills the local WooCommerce with a few products and an order, to try the feed, the cart
 * button and the order check on. Local testing only. Running it again reuses the products and
 * adds one more order.
 *
 *   docker compose run --rm cli wp eval-file /tests/seed-shop.php
 *
 * @package Ariadne_AI_Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ariadne_options = array(
	'woocommerce_currency'           => 'EUR',
	'woocommerce_currency_pos'       => 'right_space',
	'woocommerce_price_decimal_sep'  => ',',
	'woocommerce_price_thousand_sep' => '.',
	'woocommerce_coming_soon'        => 'no',
	'permalink_structure'            => '/%postname%/',
);
foreach ( $ariadne_options as $ariadne_name => $ariadne_value ) {
	update_option( $ariadne_name, $ariadne_value );
}
WC_Install::create_pages();
$GLOBALS['wp_rewrite']->init();
flush_rewrite_rules();

/**
 * A category by name, new or the one made before.
 *
 * @param string $name      The name.
 * @param int    $parent_id The parent category.
 * @return int
 */
function ariadne_seed_category( $name, $parent_id = 0 ) {
	$term = term_exists( $name, 'product_cat', $parent_id );
	$term = $term ? $term : wp_insert_term( $name, 'product_cat', array( 'parent' => $parent_id ) );
	return (int) $term['term_id'];
}

/**
 * A product by SKU, new or the one made before, with these properties.
 *
 * @param string $sku   The SKU.
 * @param string $type  The product class.
 * @param array  $props Properties for set_props().
 * @return WC_Product
 */
function ariadne_seed_product( $sku, $type, $props ) {
	$id      = wc_get_product_id_by_sku( $sku );
	$product = $id ? wc_get_product( $id ) : new $type();
	$product->set_props(
		$props + array(
			'sku'    => $sku,
			'status' => 'publish',
		)
	);
	return $product;
}

$ariadne_category = ariadne_seed_category( 'Επιτραπέζια', ariadne_seed_category( 'Φωτισμός' ) );

$ariadne_lamp = ariadne_seed_product(
	'LAMP-1',
	'WC_Product_Simple',
	array(
		'name'              => 'Λάμπα γραφείου Νεφέλη',
		'regular_price'     => '1249.90',
		'short_description' => '<p>Μεταλλική λάμπα με <b>θερμό</b> φως.</p>',
		'category_ids'      => array( $ariadne_category ),
	)
);
$ariadne_lamp->save();

ariadne_seed_product(
	'HIDDEN-1',
	'WC_Product_Simple',
	array(
		'name'               => 'Κρυφό προϊόν',
		'regular_price'      => '5',
		'catalog_visibility' => 'hidden',
	)
)->save();

$ariadne_size = new WC_Product_Attribute();
$ariadne_size->set_name( 'Μέγεθος' );
$ariadne_size->set_options( array( 'S', 'M', 'L' ) );
$ariadne_size->set_visible( true );
$ariadne_size->set_variation( true );
$ariadne_shirt = ariadne_seed_product( 'SHIRT', 'WC_Product_Variable', array( 'name' => 'Μπλούζα Αίολος' ) );
$ariadne_shirt->set_attributes( array( $ariadne_size ) );
$ariadne_shirt->save();

$ariadne_sizes = array(
	'S' => array( '19.90', 'instock' ),
	'M' => array( '19.90', 'outofstock' ),
	'L' => array( '24.90', 'instock' ),
);
foreach ( $ariadne_sizes as $ariadne_name => $ariadne_row ) {
	$ariadne_variation = ariadne_seed_product(
		'SHIRT-' . $ariadne_name,
		'WC_Product_Variation',
		array(
			'parent_id'     => $ariadne_shirt->get_id(),
			'regular_price' => $ariadne_row[0],
			'stock_status'  => $ariadne_row[1],
		)
	);
	$ariadne_variation->set_attributes( array( sanitize_title( 'Μέγεθος' ) => $ariadne_name ) );
	$ariadne_variation->save();
}
WC_Product_Variable::sync( $ariadne_shirt->get_id() );

$ariadne_order = wc_create_order();
$ariadne_order->add_product( $ariadne_lamp, 1 );
$ariadne_order->set_billing_email( 'maria@example.com' );
$ariadne_order->set_billing_first_name( 'Maria' );
$ariadne_order->update_meta_data( '_wc_shipment_tracking_items', array( array( 'tracking_number' => '70 1234-5678' ) ) );
$ariadne_order->calculate_totals();
$ariadne_order->set_status( 'processing' );
$ariadne_order->save();
echo 'order ' . absint( $ariadne_order->get_id() ) . "\n";
