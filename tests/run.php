<?php
/**
 * Checks that need a running WordPress. Not part of the plugin or its zip.
 *
 *   docker compose run --rm cli wp eval-file tests/run.php
 *
 * (docker-compose.yml mounts the repository's plugin folder; this file is read from the
 * repository through the same mount, see the README.) Exits 1 when a check fails. Nothing is
 * written to the database: every value the checks need comes from `pre_option_*` filters.
 *
 * @package Ariadne_AI_Assistant
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

global $ariadne_failures; // wp eval-file runs this file inside a function.
$ariadne_failures = 0;

/*
 * WP-CLI adds its own home_url and site_url filters at priority 0 that keep the stored scheme
 * whatever is_ssl() says, which hides the case the Connect checks are about. A web request has
 * no such filters.
 */
remove_all_filters( 'home_url', 0 );
remove_all_filters( 'site_url', 0 );

/**
 * Prints one result and counts a failure.
 *
 * @param string $name What was checked.
 * @param bool   $ok   Whether it passed.
 * @param string $info Shown on a failure.
 */
function ariadne_test_check( $name, $ok, $info = '' ) {
	global $ariadne_failures;
	if ( $ok ) {
		echo 'ok    ' . $name . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
		return;
	}
	++$ariadne_failures;
	echo 'FAIL  ' . $name . ( '' !== $info ? "\n      " . $info : '' ) . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
}

/**
 * The rules the API's approve route checks on the return address (`returnUrlProblem` in the
 * private repository, apps/api/src/connect/returnUrl.ts; docs/connect.md), with "the same
 * site" narrowed to the same host or its www twin. Null when the address passes.
 *
 * @param string $site_url  The `site_url` the plugin sends.
 * @param string $return_to The `return` the plugin sends.
 * @return string|null
 */
function ariadne_test_return_problem( $site_url, $return_to ) {
	$site = wp_parse_url( $site_url );
	$back = wp_parse_url( $return_to );
	if ( ! is_array( $site ) || ! is_array( $back ) || empty( $site['host'] ) || empty( $back['host'] ) ) {
		return 'return_url_other_site';
	}
	if ( isset( $back['user'] ) || isset( $back['pass'] ) || false !== strpos( $return_to, '?' ) || false !== strpos( $return_to, '#' ) ) {
		return 'return_url_extra';
	}
	$bare = function ( $host ) {
		return preg_replace( '/^www\./', '', strtolower( $host ) );
	};
	if ( $bare( $back['host'] ) !== $bare( $site['host'] ) ) {
		return 'return_url_other_site';
	}
	$path = isset( $back['path'] ) ? $back['path'] : '';
	if ( '/wp-admin/admin-post.php' !== substr( $path, -24 ) ) {
		return 'return_url_path';
	}
	if ( 'https' !== $back['scheme'] && 'https' === $site['scheme'] ) {
		return 'return_url_not_https';
	}
	if ( isset( $back['port'] ) ) {
		return 'return_url_port';
	}
	return null;
}

/**
 * Runs Ariadne_Connect::start() for an administrator and returns the query of the address it
 * sends the browser to.
 *
 * @return array
 */
function ariadne_test_connect_link() {
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) $admins[0] );
	$_REQUEST[ Ariadne_Connect::START_ACTION . '_nonce' ] = wp_create_nonce( Ariadne_Connect::START_ACTION );

	$stop = function ( $location ) {
		throw new RuntimeException( $location );
	};
	add_filter( 'wp_redirect', $stop, 1 );
	$location = '';
	try {
		Ariadne_Connect::start();
	} catch ( RuntimeException $e ) {
		$location = $e->getMessage();
	}
	remove_filter( 'wp_redirect', $stop, 1 );
	delete_transient( Ariadne_Connect::pending_key( get_current_user_id() ) );

	$query = array();
	wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
	return $query;
}

/*
 * 1. Connect on a site whose home is https while this request is not (is_ssl() false): a TLS
 *    proxy in front of WordPress (Cloudflare "Flexible", many shared hosts). admin_url()
 *    follows is_ssl() and says http, and the API refused that return address
 *    (return_url_not_https), so Connect failed on real sites (1.0.2).
 */
unset( $_SERVER['HTTPS'] );
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['SERVER_NAME'] = 'shop.example';
$ariadne_cases          = array(
	'https site, request seen as http'   => array( 'https://shop.example', 'https://shop.example' ),
	'https site in a subfolder'          => array( 'https://shop.example', 'https://shop.example/wp' ),
	'home on www, WordPress on the bare' => array( 'https://www.shop.example', 'https://shop.example' ),
	'http site stays http'               => array( 'http://shop.example', 'http://shop.example' ),
);
foreach ( $ariadne_cases as $ariadne_name => $ariadne_urls ) {
	$ariadne_home    = function () use ( $ariadne_urls ) {
		return $ariadne_urls[0];
	};
	$ariadne_siteurl = function () use ( $ariadne_urls ) {
		return $ariadne_urls[1];
	};
	add_filter( 'pre_option_home', $ariadne_home );
	add_filter( 'pre_option_siteurl', $ariadne_siteurl );

	$ariadne_query   = ariadne_test_connect_link();
	$ariadne_site    = isset( $ariadne_query['site_url'] ) ? $ariadne_query['site_url'] : '';
	$ariadne_return  = isset( $ariadne_query['return'] ) ? $ariadne_query['return'] : '';
	$ariadne_problem = ariadne_test_return_problem( $ariadne_site, $ariadne_return );
	ariadne_test_check(
		'Connect return address passes the API: ' . $ariadne_name,
		null === $ariadne_problem,
		sprintf( '%s for site_url=%s return=%s', (string) $ariadne_problem, $ariadne_site, $ariadne_return )
	);

	remove_filter( 'pre_option_home', $ariadne_home );
	remove_filter( 'pre_option_siteurl', $ariadne_siteurl );
}

/*
 * 2. The loader prints once, in <head>, async (1.0.2; it was in the footer before).
 */
$ariadne_connected = array(
	'pre_option_' . Ariadne_Options::SITE_KEY   => 'pk_abcdefghijklmnopqrstuvwx',
	'pre_option_' . Ariadne_Options::API_URL    => 'https://api.ariadnebot.com',
	'pre_option_' . Ariadne_Options::WIDGET_URL => 'https://ariadnebot.com/widget',
	'pre_option_' . Ariadne_Options::ENABLED    => '1',
);
foreach ( $ariadne_connected as $ariadne_hook => $ariadne_value ) {
	add_filter(
		$ariadne_hook,
		function () use ( $ariadne_value ) {
			return $ariadne_value;
		}
	);
}
// The production hosts, whatever dev/mu-plugins/ariadne-local.php allows.
add_filter(
	'ariadne_allowed_hosts',
	function () {
		return ARIADNE_ALLOWED_HOSTS;
	},
	99
);
wp_set_current_user( 0 );
ob_start();
wp_head();
$ariadne_head = ob_get_clean();
ob_start();
wp_footer();
$ariadne_footer = ob_get_clean();

$ariadne_pattern = '#<script[^>]*src="https://ariadnebot\.com/widget/loader\.js"[^>]*>#';
$ariadne_in_head = preg_match_all( $ariadne_pattern, $ariadne_head, $ariadne_tags );
ariadne_test_check( 'Loader is printed in <head>', 1 === $ariadne_in_head, 'found ' . $ariadne_in_head . ' in wp_head()' );
ariadne_test_check( 'Loader is not printed again in the footer', 0 === preg_match_all( $ariadne_pattern, $ariadne_footer ) );
$ariadne_tag = 1 === $ariadne_in_head ? $ariadne_tags[0][0] : '';
ariadne_test_check( 'Loader tag is async', 1 === preg_match( '/\sasync[\s>]/', $ariadne_tag ), $ariadne_tag );
ariadne_test_check( 'Loader tag carries the site key', false !== strpos( $ariadne_tag, 'data-site-key="pk_abcdefghijklmnopqrstuvwx"' ), $ariadne_tag );

/*
 * 3. A failed exchange says why (1.0.3). On IPhost shared hosting the server could not resolve
 *    api.ariadnebot.com, and the owner only saw "Connecting didn't finish".
 */

/**
 * Runs Ariadne_Connect::finish() for an administrator with a pending Connect and a valid-looking
 * code, with the exchange's HTTP answer replaced by $answer, and returns the notice it leaves.
 *
 * @param array|WP_Error $answer What wp_remote_post() returns.
 * @return array The notice, as Ariadne_Options::take_notice() gives it.
 */
function ariadne_test_finish_with( $answer ) {
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	wp_set_current_user( (int) $admins[0] );
	set_transient(
		Ariadne_Connect::pending_key( get_current_user_id() ),
		array(
			'state'    => 'statestatestatestate',
			'verifier' => str_repeat( 'v', 64 ),
		),
		MINUTE_IN_SECONDS
	);
	$_GET['code']  = str_repeat( 'A', 43 );
	$_GET['state'] = 'statestatestatestate';

	$fake = function () use ( $answer ) {
		return $answer;
	};
	$stop = function ( $location ) {
		throw new RuntimeException( $location );
	};
	add_filter( 'pre_http_request', $fake );
	add_filter( 'wp_redirect', $stop, 1 );
	try {
		Ariadne_Connect::finish();
	} catch ( RuntimeException $e ) {
		unset( $e );
	}
	remove_filter( 'pre_http_request', $fake );
	remove_filter( 'wp_redirect', $stop, 1 );
	unset( $_GET['code'], $_GET['state'] );
	return Ariadne_Options::take_notice();
}

$ariadne_notice = ariadne_test_finish_with( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host: api.ariadnebot.com' ) );
ariadne_test_check( 'No connection to the API: "unreachable" notice', 'unreachable' === $ariadne_notice['code'], wp_json_encode( $ariadne_notice ) );
ariadne_test_check( 'No connection to the API: the error is kept as detail', false !== strpos( $ariadne_notice['detail'], 'Could not resolve host' ), wp_json_encode( $ariadne_notice ) );

$ariadne_notice = ariadne_test_finish_with(
	array(
		'headers'  => array(),
		'body'     => '<html>Attention Required! | Cloudflare</html>',
		'response' => array(
			'code'    => 403,
			'message' => 'Forbidden',
		),
		'cookies'  => array(),
	)
);
ariadne_test_check( 'API answers 403: "failed" notice with "HTTP 403"', 'failed' === $ariadne_notice['code'] && 'HTTP 403' === $ariadne_notice['detail'], wp_json_encode( $ariadne_notice ) );

add_filter(
	'ariadne_api_url',
	function () {
		return ARIADNE_API_URL;
	},
	99
);
Ariadne_Options::set_notice( 'unreachable', 'cURL error 6: <b>x</b>' );
ob_start();
Ariadne_Settings::render();
$ariadne_page = ob_get_clean();
ariadne_test_check( 'Settings page names the API host', false !== strpos( $ariadne_page, 'reach Ariadne at api.ariadnebot.com' ), substr( wp_strip_all_tags( $ariadne_page ), 0, 300 ) );
ariadne_test_check( 'Settings page shows the detail, escaped', false !== strpos( $ariadne_page, 'Details: cURL error 6: &lt;b&gt;x&lt;/b&gt;' ) );

/*
 * The WooCommerce side. Needs WooCommerce and tests/seed-shop.php; skipped without them.
 */
$ariadne_lamp_id = Ariadne_Shop::has_shop() ? wc_get_product_id_by_sku( 'LAMP-1' ) : 0;
if ( ! $ariadne_lamp_id ) {
	echo "skip  WooCommerce checks (no WooCommerce, or tests/seed-shop.php has not run)\n";
} else {
	$ariadne_list = Ariadne_Shop::products( 1 );
	$ariadne_rows = array_column( $ariadne_list['items'], null, 'sku' );
	ariadne_test_check( 'Feed: the price in cents and the category path', '124990' === $ariadne_rows['LAMP-1']['prices']['price'] && array( 'Φωτισμός', 'Επιτραπέζια' ) === $ariadne_rows['LAMP-1']['category_path'], wp_json_encode( $ariadne_rows['LAMP-1'] ) );
	ariadne_test_check( 'Feed: no hidden product', ! isset( $ariadne_rows['HIDDEN-1'] ) );
	ariadne_test_check( 'Feed: the stock of each size', array( true, false, true ) === array_column( $ariadne_rows['SHIRT']['variations'], 'is_in_stock' ), wp_json_encode( $ariadne_rows['SHIRT'] ) );

	$ariadne_orders = wc_get_orders(
		array(
			'billing_email' => 'maria@example.com',
			'limit'         => 1,
		)
	);
	$ariadne_number = $ariadne_orders ? (string) $ariadne_orders[0]->get_id() : '0';
	$ariadne_from   = 'test-' . wp_generate_password( 12, false );
	$ariadne_keys   = array( 'ariadne_on_' . md5( $ariadne_number ), 'ariadne_oa_' . md5( $ariadne_from ) );
	array_map( 'delete_transient', $ariadne_keys );
	$ariadne_answer = Ariadne_Shop::check_order( '#' . $ariadne_number, ' Maria@Example.com ', $ariadne_from );
	ariadne_test_check( 'Order: found with its status and voucher', ! empty( $ariadne_answer['found'] ) && 'processing' === $ariadne_answer['status'] && array( '7012345678' ) === $ariadne_answer['tracking'], wp_json_encode( $ariadne_answer ) );
	ariadne_test_check( 'Order: the answer holds nothing else', array( 'found', 'status', 'label', 'date', 'tracking' ) === array_keys( $ariadne_answer ) );
	$ariadne_miss = array( 'found' => false );
	ariadne_test_check( 'Order: a wrong email and a wrong number look the same', Ariadne_Shop::check_order( $ariadne_number, 'other@example.com', $ariadne_from ) === $ariadne_miss && Ariadne_Shop::check_order( '99999999', 'maria@example.com', $ariadne_from ) === $ariadne_miss );
	for ( $ariadne_try = 0; $ariadne_try < Ariadne_Shop::FAILS_PER_NUMBER; $ariadne_try++ ) {
		$ariadne_answer = Ariadne_Shop::check_order( $ariadne_number, 'guess' . $ariadne_try . '@example.com', $ariadne_from );
	}
	$ariadne_answer = Ariadne_Shop::check_order( $ariadne_number, 'maria@example.com', $ariadne_from );
	ariadne_test_check( 'Order: guessing emails for one number is stopped', array( 'error' => 'busy' ) === $ariadne_answer, wp_json_encode( $ariadne_answer ) );
	array_map( 'delete_transient', $ariadne_keys );
	delete_transient( 'ariadne_on_' . md5( '99999999' ) );
}

echo "\n" . ( $ariadne_failures ? $ariadne_failures . " failed\n" : "all passed\n" ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output.
if ( $ariadne_failures ) {
	exit( 1 );
}
