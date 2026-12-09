<?php
/**
 * Unit test: deployed connector version and filtered tool registry.
 *
 * @package LCBricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

use LCBricksMCP\Autoloader;
use LCBricksMCP\MCP\Router;

require_once __DIR__ . '/../bootstrap-simple.php';

define( 'LC_BRICKS_MCP_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'LC_BRICKS_MCP_VERSION', '2.9.1' );
require_once LC_BRICKS_MCP_PLUGIN_DIR . 'includes/Autoloader.php';
Autoloader::register();

function __( $value, $domain = null ) { return $value; }
function did_action( $tag ) { return 1; }
function add_action( ...$args ) {}
function get_bloginfo( $key ) { return 'version' === $key ? '6.8' : ''; }
function wp_timezone_string() { return 'UTC'; }
function wp_json_encode( $value, $flags = 0 ) { return json_encode( $value, $flags ); }
function apply_filters( $tag, $value ) {
	if ( 'lc_bricks_mcp_diagnostic_checks' === $tag ) {
		return [];
	}
	if ( 'lc_bricks_mcp_tools' === $tag && isset( $GLOBALS['connector_test_filter'] ) ) {
		return ( $GLOBALS['connector_test_filter'] )( $value );
	}
	return $value;
}

$router = new Router();
$info   = $router->tool_get_site_info( [] );
$first  = $info['connector'] ?? [];
$hash   = $first['tool_schema_hash'] ?? '';
lc_assert( LC_BRICKS_MCP_VERSION === ( $first['version'] ?? null ) && get_bloginfo( 'version' ) === $info['version'], 'Connector and WordPress versions come from their respective sources' );
lc_assert( 'lc-bricks-mcp' === ( $first['name'] ?? null ) && 1 === preg_match( '/^[0-9a-f]{12}$/D', $hash ) && $first === ( $router->tool_get_site_info( [] )['connector'] ?? [] ), 'Connector metadata and its 12-character hash are stable across calls' );

$GLOBALS['connector_test_filter'] = static function ( array $tools ): array {
	$tools['fixture_tool'] = [
		'name'        => 'fixture_tool',
		'description' => '',
		'inputSchema' => [ 'type' => 'object' ],
		'handler'     => static fn() => [],
	];
	return $tools;
};
$filtered = ( new Router() )->tool_get_site_info( [] )['connector'] ?? [];
lc_assert( [] === ( $filtered['actions']['fixture_tool'] ?? null ) && isset( $filtered['tool_schema_hash'] ) && $hash !== $filtered['tool_schema_hash'], 'A tool added by the filter appears with an empty action list and changes the hash' );

$GLOBALS['connector_test_filter'] = static function ( array $tools ): array {
	$tools['wordpress']['inputSchema']['properties']['action']['enum'][] = 'fixture_action';
	return array_reverse( $tools, true );
};
$filtered_router = new Router();
$tools = array_column( $filtered_router->get_available_tools(), null, 'name' );
$enum = $tools['wordpress']['inputSchema']['properties']['action']['enum'];
$filtered = $filtered_router->tool_get_site_info( [] )['connector'] ?? [];
lc_assert( in_array( 'get_options', $enum, true ) && $enum === ( $filtered['actions']['wordpress'] ?? null ) && $hash !== ( $filtered['tool_schema_hash'] ?? '' ), 'Connector reports the full WordPress enum including the new options action and filtered action' );

$GLOBALS['connector_test_filter'] = static fn( array $tools ): array => array_reverse( $tools, true );
$reordered = ( new Router() )->tool_get_site_info( [] )['connector'] ?? [];
lc_assert( '' !== $hash && $hash === ( $reordered['tool_schema_hash'] ?? '' ), 'Registry insertion order does not change the canonical hash' );

$diagnosis = $router->tool_get_site_info( [ 'action' => 'diagnose' ] );
lc_assert_same( LC_BRICKS_MCP_VERSION, $diagnosis['connector']['version'] ?? null, 'Diagnostics header reports the deployed connector version' );

lc_test_done( 'ConnectorInfoTest' );
