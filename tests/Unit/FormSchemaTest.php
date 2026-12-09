<?php
/**
 * Unit test: Bricks form submission schema, switch and save warning.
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
require_once LC_BRICKS_MCP_PLUGIN_DIR . 'includes/Autoloader.php';
Autoloader::register();

class FormTestElements {}
class_alias( FormTestElements::class, 'Bricks\Elements' );

function __( $value, $domain = null ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function did_action( $tag ) { return 1; }
function add_action( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $tag, $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function get_post( $id ) { return (object) [ 'ID' => $id, 'post_type' => 'page' ]; }
function wp_cache_delete( $id, $group ) {}
function get_post_meta( $id, $key, $single ) { return $GLOBALS['form_test_meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['form_test_meta'][ $id ][ $key ] = $value;
	return true;
}
function get_option( $key, $default = false ) {
	return $GLOBALS['form_test_options'][ $key ] ?? $default;
}

$GLOBALS['form_test_options'] = [
	'lc_bricks_mcp_schema_cache_expires' => PHP_INT_MAX,
	'lc_bricks_mcp_schema_cache_unknown'      => [ 'form' => [ 'settings_schema' => null ] ],
	'bricks_global_settings'           => [],
];

$router = new Router();
$schema = $router->tool_bricks( [ 'action' => 'get_form_schema' ] );
$save_action = $schema['actions']['save-submission'] ?? [];
$keys = implode( ' ', $save_action['optional_keys'] ?? [] );
lc_assert(
	'' !== ( $save_action['description'] ?? '' )
	&& str_contains( $save_action['requires'] ?? '', 'saveFormSubmissions' )
	&& str_contains( $keys, 'submissionFormName' )
	&& str_contains( $keys, 'submissionSaveIp' )
	&& str_contains( $keys, 'submissionMaxEntries' )
	&& str_contains( $keys . ' ' . $save_action['description'], 'submissionDupEntries' ),
	'Form schema describes the save-submission action, its four keys and global requirement'
);

$example_found = false;
foreach ( $schema['examples'] as $example ) {
	if ( [ 'save-submission', 'email' ] === ( $example['actions'] ?? [] ) && in_array( true, array_column( $example['fields'], 'isHoneypot' ), true ) ) {
		$example_found = true;
	}
}
lc_assert( $example_found, 'Form example pairs save-submission and email with a honeypot field' );

$args = [ 'action' => 'add', 'post_id' => 10, 'name' => 'form', 'settings' => [ 'actions' => [ 'save-submission' ] ] ];
$off  = $router->tool_element( $args );
$GLOBALS['form_test_options']['bricks_global_settings'] = [ 'saveFormSubmissions' => 1 ];
$on = $router->tool_element( array_replace( $args, [ 'post_id' => 11 ] ) );
lc_assert(
	( $off['persisted'] ?? false ) && ( $on['persisted'] ?? false )
	&& [ 'Bricks → Settings → General → Save form submissions in database is OFF; this action stores nothing until it is on.' ] === ( $off['warnings'] ?? [] )
	&& empty( $on['warnings'] ),
	'Element add persists the form and warns only when the submission switch is off'
);

$settings = $router->tool_bricks( [ 'action' => 'get_settings', 'category' => 'general' ] );
lc_assert_same( 1, $settings['settings']['saveFormSubmissions'] ?? null, 'General settings expose the stored saveFormSubmissions switch' );

lc_test_done( 'FormSchemaTest' );
