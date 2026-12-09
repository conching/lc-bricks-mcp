<?php
/**
 * Unit test: native template conditions and popup import/export metadata.
 *
 * @package LCBricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

use LCBricksMCP\MCP\Router;
use LCBricksMCP\MCP\Services\BricksService;

const TEMPLATE_SETTINGS = '_bricks_template_settings';

$GLOBALS['template_posts'] = [];
$GLOBALS['template_meta'] = [];

class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = null ) {}
}

class WP_Post {
	public function __construct(
		public int $ID,
		public string $post_title,
		public string $post_type,
		public string $post_status,
		public string $post_content = '',
		public string $post_excerpt = '',
		public int $post_author = 1,
		public string $post_modified = '2026-01-01 00:00:00',
	) {}
}

class WP_Query {
	public array $posts;

	public function __construct( array $args ) {
		$this->posts = array_reverse( array_values( array_filter(
			$GLOBALS['template_posts'],
			static fn( WP_Post $post ) => $args['post_type'] === $post->post_type && $args['post_status'] === $post->post_status
		) ) );
	}
}

function __( $value, $domain = null ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_key( $value ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function wp_strip_all_tags( $value ) { return strip_tags( $value ); }
function get_post( $id ) { return $GLOBALS['template_posts'][ $id ] ?? null; }
function get_the_title( $id ) { return get_post( $id )->post_title; }
function get_option( $key, $default = false ) { return $GLOBALS['template_options'][ $key ] ?? $default; }
function update_option( $key, $value ) { $GLOBALS['template_options'][ $key ] = $value; return true; }
function get_current_user_id() { return 1; }
function get_post_ancestors( $id ) { return $GLOBALS['template_ancestors'][ $id ] ?? []; }
function get_object_taxonomies( $type ) { return $GLOBALS['template_taxonomies'] ?? []; }
function wp_get_object_terms( $id, $taxonomy, $args ) { return $GLOBALS['template_terms'][ $id ][ $taxonomy ] ?? []; }
function wp_cache_delete( $id, $group ) { return true; }
function maybe_unserialize( $value ) { return $value; }
function did_action( $tag ) { return 1; }
function add_action( ...$args ) {}
function do_action( ...$args ) {}
function apply_filters( $tag, $value ) { return $value; }

function wp_insert_post( array $data, bool $wp_error = false ): int {
	$id = count( $GLOBALS['template_posts'] ) + 1;
	$GLOBALS['template_posts'][ $id ] = new WP_Post( $id, $data['post_title'], $data['post_type'], $data['post_status'] );
	if ( isset( $GLOBALS['template_settings_on_insert'] ) ) {
		$GLOBALS['template_meta'][ $id ][ TEMPLATE_SETTINGS ] = $GLOBALS['template_settings_on_insert'];
	}
	return $id;
}

function get_post_meta( $id, $key = '', $single = false ) {
	$meta = $GLOBALS['template_meta'][ $id ] ?? [];
	return '' === $key ? array_map( static fn( $value ) => [ $value ], $meta ) : ( $meta[ $key ] ?? '' );
}

function map_template_meta_strings( $value, callable $callback ) {
	if ( is_array( $value ) ) {
		return array_map( static fn( $item ) => map_template_meta_strings( $item, $callback ), $value );
	}
	return is_string( $value ) ? $callback( $value ) : $value;
}

function wp_slash( $value ) { return map_template_meta_strings( $value, 'addslashes' ); }
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['template_meta'][ $id ][ $key ] = map_template_meta_strings( $value, 'stripslashes' );
	return true;
}

require_once __DIR__ . '/../bootstrap-simple.php';
define( 'DAY_IN_SECONDS', 86400 );

spl_autoload_register(
	static function ( string $class ): void {
		if ( str_starts_with( $class, 'LCBricksMCP\\' ) ) {
			$file = __DIR__ . '/../../includes/' . str_replace( '\\', '/', substr( $class, 12 ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

$service = new BricksService();
$page_id = wp_insert_post( [ 'post_title' => 'Page', 'post_type' => 'page', 'post_status' => 'publish' ] );
$popup_id = $service->create_template( [ 'title' => 'Popup', 'type' => 'popup' ] );
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'conditions' => [ [ 'main' => 'frontpage' ] ], 'popupLimitLocalStorage' => '1' ] );
$conditions = [ [ 'main' => 'any' ], [ 'id' => 'custom', 'main' => 'ids', 'ids' => [ $page_id ], 'includeChildren' => true ] ];
$result = $service->set_template_conditions( $popup_id, $conditions );
$settings = get_post_meta( $popup_id, TEMPLATE_SETTINGS, true );
$id = $settings['templateConditions'][0]['id'] ?? '';
$native_id_condition = array_diff_key( $conditions[1], [ 'includeChildren' => true ] ) + [ 'idsIncludeChildren' => true ];
lc_assert(
	true === $result && 1 === preg_match( '/^[a-z0-9]{6}$/', $id ) && 'custom' !== $id && ! array_key_exists( 'conditions', $settings )
	&& [ $conditions[0] + [ 'id' => $id ], $native_id_condition ] === ( $settings['templateConditions'] ?? null )
	&& '1' === ( $settings['popupLimitLocalStorage'] ?? null ),
	'C1 set writes native condition objects, adds a unique ID, removes the legacy key, and preserves popup settings'
);

$content_id = $service->create_template( [
	'title'      => 'Content template',
	'type'       => 'content',
	'conditions' => [ [ 'main' => 'postType', 'postType' => 'page' ] ],
] );
$settings = get_post_meta( $content_id, TEMPLATE_SETTINGS, true );
$condition = $settings['templateConditions'][0] ?? [];
lc_assert( ! empty( $condition['id'] ) && 'postType' === $condition['main'] && [ 'page' ] === $condition['postType'] && ! isset( $settings['conditions'] ), '#1 create converts a scalar post type to a native list' );

$archive = [ 'id' => 'arch01', 'main' => 'archiveType', 'archiveType' => [ 'postType' ], 'archivePostTypes' => [ 'post' ] ];
$legacy_archive = array_replace( $archive, [ 'archiveType' => 'postType', 'archivePostTypes' => 'post' ] );
$service->set_template_conditions( $content_id, [ $legacy_archive ] );
lc_assert_same( [ $archive ], get_post_meta( $content_id, TEMPLATE_SETTINGS, true )['templateConditions'], '#1 set normalizes scalar archive type and archive post type values' );
$archive_summary = [ 'summary' => 'Archive: postType' ];
lc_assert(
	[ $archive_summary + [ 'raw' => $archive ] ] === $service->format_conditions( [ 'templateConditions' => [ $archive ] ] )
	&& [ $archive_summary + [ 'raw' => $legacy_archive ] ] === $service->format_conditions( [ 'templateConditions' => [ $legacy_archive ] ] ),
	'#1 formatter reads both native and scalar archive settings'
);

// Seed native data independently of the new writers to catch reader-only regressions.
$settings = [
	'templateConditions'     => [ [ 'id' => 'native', 'main' => 'postType', 'postType' => [ 'post', 'page' ] ] ],
	'conditions'             => [ [ 'main' => 'frontpage' ] ],
	'popupLimitLocalStorage' => '1',
];
update_post_meta( $popup_id, TEMPLATE_SETTINGS, $settings );
$formatted = $service->format_conditions( $settings );
lc_assert_same( [ [ 'summary' => 'Post type: post, page', 'raw' => $settings['templateConditions'][0] ] ], $formatted, '#1 formatter reads a native post-type list even when the legacy key exists' );
$resolved = $service->resolve_templates_for_post( $page_id );
lc_assert( $popup_id === ( $resolved['resolved']['popup']['active']['id'] ?? null ) && 7 === $resolved['resolved']['popup']['active']['score'] && empty( $resolved['warnings'] ), '#1 resolver matches the second post type in a native list' );

$duplicate_id = $service->duplicate_template( $popup_id );
$copy_settings = get_post_meta( $duplicate_id, TEMPLATE_SETTINGS, true );
lc_assert_same( [ 'popupLimitLocalStorage' => '1' ], $copy_settings, 'C1 duplicate strips both condition keys and preserves popup settings' );

$legacy_type = [ 'id' => 'scalar', 'main' => 'postType', 'postType' => 'page' ];
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'templateConditions' => [ $legacy_type ] ] );
lc_assert_same( [ [ 'summary' => 'Post type: page', 'raw' => $legacy_type ] ], $service->format_conditions( get_post_meta( $popup_id, TEMPLATE_SETTINGS, true ) ), '#1 formatter still reads a stored scalar post type' );
$resolved = $service->resolve_templates_for_post( $page_id );
lc_assert_same( $popup_id, $resolved['resolved']['popup']['active']['id'] ?? null, '#1 resolver still matches a stored scalar post type' );

$other_page_id = wp_insert_post( [ 'post_title' => 'Other page', 'post_type' => 'page', 'post_status' => 'publish' ] );
$fallback_popup_id = $service->create_template( [ 'title' => 'Fallback popup', 'type' => 'popup', 'conditions' => [ [ 'main' => 'any' ] ] ] );
$include = [ 'id' => 'both01', 'main' => 'postType', 'postType' => [ 'page' ] ];
$include_any = [ 'id' => 'all001', 'main' => 'any' ];
$exclude = [ 'id' => 'omit01', 'main' => 'ids', 'ids' => [ (string) $page_id ], 'exclude' => true ];
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'templateConditions' => [ $include, $exclude, $include_any ] ] );
$resolved = $service->resolve_templates_for_post( $page_id );
$popup = $resolved['resolved']['popup'];
lc_assert(
	$fallback_popup_id === $popup['active']['id'] && [ $fallback_popup_id ] === array_column( array_column( $popup['candidates'], 'template' ), 'id' ),
	'#9 a matching exclusion removes the template from ranking, including with an any condition'
);
$resolved = $service->resolve_templates_for_post( $other_page_id );
lc_assert_same( [ 'id' => $popup_id, 'title' => 'Popup', 'score' => 7 ], $resolved['resolved']['popup']['active'] ?? null, '#9 a nonmatching exclusion leaves the positive score in place' );
$GLOBALS['template_ancestors'][ $other_page_id ] = [ $page_id ];
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'templateConditions' => [ $exclude + [ 'idsIncludeChildren' => true ], $include_any ] ] );
$resolved = $service->resolve_templates_for_post( $other_page_id );
lc_assert_same( $fallback_popup_id, $resolved['resolved']['popup']['active']['id'] ?? null, '#9 an exclusion can match a descendant before a later inclusion' );
unset( $GLOBALS['template_ancestors'] );
update_post_meta( $fallback_popup_id, TEMPLATE_SETTINGS, [] );

$legacy_settings = [ 'conditions' => [ [ 'main' => 'any' ] ] ];
update_post_meta( $popup_id, TEMPLATE_SETTINGS, $legacy_settings );
$listed = array_column( $service->get_templates(), null, 'id' )[ $popup_id ];
$detail = $service->get_template_content_data( $popup_id );
$resolved = $service->resolve_templates_for_post( $page_id );
lc_assert( empty( $detail['conditions'] ) && str_contains( $detail['warnings'][0] ?? '', 'template_condition set' ), 'C1 get warns about legacy-only conditions and reports no native conditions' );
lc_assert( empty( $listed['conditions'] ) && str_contains( $listed['warnings'][0] ?? '', 'template_condition set' ), 'C1 list warns about legacy-only conditions and reports no native conditions' );
lc_assert( ! isset( $resolved['resolved']['popup'] ) && str_contains( $resolved['warnings'][0] ?? '', (string) $popup_id ) && $legacy_settings === get_post_meta( $popup_id, TEMPLATE_SETTINGS, true ), 'C1 resolve warns and skips legacy-only conditions without rewriting meta' );
$error = $service->set_popup_settings( $popup_id, [ 'templateConditions' => $conditions ] );
lc_assert( is_wp_error( $error ) && 'unknown_keys' === $error->code && str_contains( $error->message, 'use template_condition set' ), 'C1 popup settings rejection points to template_condition set' );
$service->set_template_conditions( $popup_id, [] );
lc_assert_same( [ 'templateConditions' => [] ], get_post_meta( $popup_id, TEMPLATE_SETTINGS, true ), 'C1 explicit clear writes an empty native list and removes legacy conditions' );

$popup_settings = [
	'popupContentMaxWidth'    => '42rem',
	'popupLimitLocalStorage' => '3',
	'popupBackground'        => [ 'color' => [ 'hex' => '#172435' ] ],
];
$root = [ 'id' => 'root01', 'name' => 'div', 'parent' => 0, 'children' => [], 'settings' => [] ];
$payload = [
	'title'            => 'Imported popup',
	'templateType'     => 'popup',
	'content'          => [ $root ],
	'templateSettings' => $popup_settings + [
		'templateConditions' => [ [ 'id' => 'cond01', 'main' => 'any' ] ],
		'popupNotAKey'       => true,
	],
	'pageSettings'     => [ 'customScriptsHeader' => 'omitted fixture' ],
];
$import = $service->import_template( $payload );
$import_id = $import['template_id'] ?? 0;
$read = $service->get_popup_settings( $import_id );
$stored = get_post_meta( $import_id, TEMPLATE_SETTINGS, true );
lc_assert( $popup_settings === ( $read['popup_settings'] ?? null ) && $payload['templateSettings']['templateConditions'] === ( $stored['templateConditions'] ?? null ), 'C2 popup import preserves all three popup settings and its native condition' );
lc_assert( [ 'popupNotAKey' ] === ( $import['dropped_template_settings'] ?? null ) && str_contains( implode( ' ', $import['warnings'] ?? [] ), 'popupNotAKey' ) && ! isset( $stored['popupNotAKey'] ) && str_contains( implode( ' ', $import['warnings'] ?? [] ), 'customScriptsHeader' ), 'C2 dropped keys are reported alongside the existing page-script warning' );

$GLOBALS['template_settings_on_insert'] = [ 'templateOrder' => 9, 'popupContentMaxWidth' => '12rem' ];
$merged = $service->import_template( $payload );
unset( $GLOBALS['template_settings_on_insert'] );
$stored = get_post_meta( $merged['template_id'] ?? 0, TEMPLATE_SETTINGS, true );
lc_assert( 9 === ( $stored['templateOrder'] ?? null ) && '42rem' === ( $stored['popupContentMaxWidth'] ?? null ), 'C2 import overlays provided settings on existing meta' );

$section = $service->import_template( array_replace( $payload, [ 'templateType' => 'section' ] ) );
$stored = get_post_meta( $section['template_id'] ?? 0, TEMPLATE_SETTINGS, true );
lc_assert( array_keys( $popup_settings + [ 'popupNotAKey' => true ] ) === ( $section['dropped_template_settings'] ?? null ) && array_keys( $stored ) === [ 'templateConditions' ], 'C2 non-popup imports report and discard popup-specific keys' );

$id_condition   = [ 'id' => 'ids001', 'main' => 'ids', 'ids' => [ $page_id ] ];
$term_condition = [ 'id' => 'term01', 'main' => 'terms', 'terms' => [ 'category::1' ] ];
$term_archive   = [ 'id' => 'arch02', 'main' => 'archiveType', 'archiveType' => [ 'term' ], 'archiveTerms' => [ 'category::1' ] ];
$legacy_import  = $payload;
$legacy_import['templateSettings']['templateConditions'] = [
	array_replace( $id_condition, [ 'ids' => $page_id ] ),
	array_replace( $term_condition, [ 'terms' => 'category::1' ] ),
	array_replace( $term_archive, [ 'archiveTerms' => 'category::1' ] ),
	$legacy_archive,
	$legacy_type,
];
$import = $service->import_template( $legacy_import );
$stored = get_post_meta( $import['template_id'] ?? 0, TEMPLATE_SETTINGS, true );
lc_assert_same(
	[ $id_condition, $term_condition, $term_archive, $archive, array_replace( $legacy_type, [ 'postType' => [ 'page' ] ] ) ],
	$stored['templateConditions'] ?? null,
	'#1 import normalizes scalar list fields and preserves native lists and condition IDs'
);

$interaction = [ 'id' => 'hide01', 'trigger' => 'click', 'action' => 'hide', 'target' => 'popup', 'templateId' => '@self' ];
$external = array_replace( $interaction, [ 'id' => 'show01', 'action' => 'show', 'templateId' => '123456' ] );
$root['children'] = [ '123456' ];
$root['settings']['_interactions'] = [ $interaction, $external ];
$child = [ 'id' => '123456', 'name' => 'div', 'parent' => 'root01', 'children' => [], 'settings' => [ '_interactions' => [ $interaction ] ] ];
$payload['content'] = [ $root, $child ];
$payload['templateSettings']['template_interactions'] = [ array_replace( $interaction, [ 'trigger' => 'showPopup' ] ), $external ];
$import = $service->import_template( $payload );
$import_id = $import['template_id'] ?? 0;
$content = $service->get_elements( $import_id );
$read = $service->get_popup_settings( $import_id );
lc_assert( $import_id > 0 && $import_id === ( $content[0]['settings']['_interactions'][0]['templateId'] ?? null ) && $import_id === ( $content[1]['settings']['_interactions'][0]['templateId'] ?? null ) && $external === ( $content[0]['settings']['_interactions'][1] ?? null ), 'C3 import resolves all element self-references and preserves other popup IDs, even those matching an old element ID' );
lc_assert( $import_id > 0 && $import_id === ( $read['template_interactions'][0]['templateId'] ?? null ) && $external === ( $read['template_interactions'][1] ?? null ), 'C3 import resolves popup-level self-references and preserves other popup IDs' );

$safe_interaction = [ 'id' => 'show02', 'trigger' => 'showPopup', 'action' => 'show', 'target' => 'self' ];
$javascript       = [ 'id' => 'js0001', 'trigger' => 'showPopup', 'action' => 'javascript', 'jsFunction' => 'fixtureCallback' ];
$script_setting   = array_replace( $safe_interaction, [ 'id' => 'js0002', 'script' => 'fixture' ] );
$event_attribute  = array_replace( $safe_interaction, [ 'id' => 'js0003', 'action' => 'setAttribute', 'actionAttributeKey' => 'onclick', 'actionAttributeValue' => 'fixture' ] );
$gated_payload = $payload;
$gated_payload['templateSettings']['template_interactions'] = [ $javascript, $safe_interaction, $script_setting, $event_attribute, $external ];
$import = $service->import_template( $gated_payload );
$stored = get_post_meta( $import['template_id'] ?? 0, TEMPLATE_SETTINGS, true );
$clean_script_setting = array_diff_key( $script_setting, [ 'script' => true ] );
lc_assert_same( [ $safe_interaction, $clean_script_setting, $external ], $stored['template_interactions'] ?? null, '#2 popup import drops executable rows and keeps safe rows in order with unused fields stripped' );
lc_assert(
	[
		'popupNotAKey',
		[ 'path' => 'template_interactions.0', 'reason' => 'unsupported_action' ],
		[ 'path' => 'template_interactions.2.script', 'reason' => 'unused_field' ],
		[ 'path' => 'template_interactions.3', 'reason' => 'unsafe_attribute' ],
	] === ( $import['dropped_template_settings'] ?? null )
	&& str_contains( implode( ' ', $import['warnings'] ?? [] ), 'Dangerous Actions' ),
	'#2 import reports dropped interaction paths with a Dangerous Actions warning'
);

$gated_payload['content'][0]['settings']['_interactions'][] = array_replace( $javascript, [ 'trigger' => 'click' ] );
$import = $service->import_template( $gated_payload );
$import_id = $import['template_id'] ?? 0;
$content = $service->get_elements( $import_id );
lc_assert(
	$import_id > 0 && [ array_replace( $interaction, [ 'templateId' => $import_id ] ), $external ] === ( $content[0]['settings']['_interactions'] ?? null )
	&& in_array( [ 'path' => 'content.0.settings._interactions.2', 'reason' => 'unsupported_action' ], $import['dropped_template_settings'] ?? [], true ),
	'#2 import also drops the native JavaScript action from element interactions'
);

$GLOBALS['template_options']['lc_bricks_mcp_settings'] = [ 'dangerous_actions' => true ];
$import = $service->import_template( $gated_payload );
unset( $GLOBALS['template_options'] );
$import_id = $import['template_id'] ?? 0;
$stored = get_post_meta( $import_id, TEMPLATE_SETTINGS, true );
$content = $service->get_elements( $import_id );
lc_assert(
	$gated_payload['templateSettings']['template_interactions'] === ( $stored['template_interactions'] ?? null )
	&& $gated_payload['content'][0]['settings']['_interactions'][2] === ( $content[0]['settings']['_interactions'][2] ?? null )
	&& [ 'popupNotAKey' ] === ( $import['dropped_template_settings'] ?? null ),
	'#2 enabled Dangerous Actions retains the interactions'
);

// Seed native numeric and string IDs independently to test export without relying on import.
$root['settings']['_interactions'][0]['templateId'] = $popup_id;
$child['settings']['_interactions'][0]['templateId'] = (string) $popup_id;
$native_content = [ $root, $child ];
$native_interactions = [ array_replace( $interaction, [ 'templateId' => (string) $popup_id ] ), $external ];
update_post_meta( $popup_id, BricksService::META_KEY, $native_content );
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'template_interactions' => $native_interactions ] );
$export = $service->export_template( $popup_id );
lc_assert(
	$native_content === ( $export['content'] ?? null ) && $native_interactions === ( $export['templateSettings']['template_interactions'] ?? null ),
	'#12 default export preserves numeric IDs in element and popup interactions'
);
$import = $service->import_template( $export );
$import_id = $import['template_id'] ?? 0;
$content = $service->get_elements( $import_id );
$stored = get_post_meta( $import_id, TEMPLATE_SETTINGS, true );
lc_assert(
	$import_id > 0 && $popup_id === ( $content[0]['settings']['_interactions'][0]['templateId'] ?? null )
	&& (string) $popup_id === ( $stored['template_interactions'][0]['templateId'] ?? null ),
	'#12 MCP import preserves numeric references from default export'
);

$portable = $service->export_template( $popup_id, false, true );
lc_assert( $interaction === ( $portable['content'][0]['settings']['_interactions'][0] ?? null ) && $interaction === ( $portable['content'][1]['settings']['_interactions'][0] ?? null ) && $external === ( $portable['content'][0]['settings']['_interactions'][1] ?? null ) && $native_content === $service->get_elements( $popup_id ), '#12 portable export emits @self for numeric and string self-references in elements without mutating stored data' );
lc_assert( [ $interaction, $external ] === ( $portable['templateSettings']['template_interactions'] ?? null ) && $native_interactions === get_post_meta( $popup_id, TEMPLATE_SETTINGS, true )['template_interactions'], '#12 portable export emits @self for popup-level self-references without mutating stored data' );
$import = $service->import_template( $portable );
$import_id = $import['template_id'] ?? 0;
$content = $service->get_elements( $import_id );
$stored = get_post_meta( $import_id, TEMPLATE_SETTINGS, true );
lc_assert(
	$import_id > 0 && $import_id === ( $content[0]['settings']['_interactions'][0]['templateId'] ?? null )
	&& $import_id === ( $stored['template_interactions'][0]['templateId'] ?? null ),
	'#12 MCP import accepts portable export without an import flag'
);

class_alias( WP_Post::class, 'Bricks\\Elements' );
$router = new Router();
$parameters = array_column( $router->get_available_tools(), null, 'name' )['template']['inputSchema']['properties'];
$export_args = [ 'action' => 'export', 'template_id' => $popup_id ];
lc_assert(
	'boolean' === ( $parameters['portable']['type'] ?? null )
	&& $export === $router->tool_template( $export_args )
	&& $portable === $router->tool_template( $export_args + [ 'portable' => true ] ),
	'#12 Router advertises and forwards the portable export option'
);

$stored_content = $native_content;
$stored_content[0]['settings']['_interactions'][0] = $interaction;
update_post_meta( $popup_id, BricksService::META_KEY, $stored_content );
update_post_meta( $popup_id, TEMPLATE_SETTINGS, [ 'template_interactions' => [ $interaction, $external ] ] );
$export = $service->export_template( $popup_id );
lc_assert(
	$popup_id === ( $export['content'][0]['settings']['_interactions'][0]['templateId'] ?? null )
	&& $popup_id === ( $export['templateSettings']['template_interactions'][0]['templateId'] ?? null ),
	'#12 default export also resolves any stored @self sentinel to a numeric ID'
);

$safe_attribute = [ 'id' => 'attrs1', 'trigger' => 'click', 'action' => 'toggleAttribute', 'actionAttributeKey' => 'aria-expanded', 'actionAttributeValue' => 'true' ];
$attribute_key_cases = [ 'OnClick', 'href', 'src', 'action', 'formaction', 'xlink:href', 'srcdoc', 'style', 'data-interactions' ];
$attribute_rows = [ $safe_attribute ];
foreach ( $attribute_key_cases as $attribute_key ) {
	$attribute_rows[] = array_replace( $safe_attribute, [ 'actionAttributeKey' => $attribute_key ] );
}
$attribute_rows[] = array_replace( $safe_attribute, [ 'action' => 'click' ] );
$attribute_payload = $payload;
$attribute_payload['content'][0]['settings']['_interactions'] = $attribute_rows;
$attribute_payload['templateSettings']['template_interactions'] = $attribute_rows;
$import = $service->import_template( $attribute_payload );
$import_id = $import['template_id'] ?? 0;
$expected_drops = [];
foreach ( [ 'content.0.settings._interactions', 'template_interactions' ] as $path ) {
	foreach ( array_keys( $attribute_key_cases ) as $index ) {
		$expected_drops[] = [ 'path' => $path . '.' . ( $index + 1 ), 'reason' => 'unsafe_attribute' ];
	}
	$expected_drops[] = [ 'path' => $path . '.' . ( count( $attribute_rows ) - 1 ), 'reason' => 'unsupported_action' ];
}
lc_assert(
	[ $safe_attribute ] === ( $service->get_popup_settings( $import_id )['template_interactions'] ?? null )
	&& [ $safe_attribute ] === ( $service->get_elements( $import_id )[0]['settings']['_interactions'] ?? null )
	&& array_merge( [ 'popupNotAKey' ], $expected_drops ) === ( $import['dropped_template_settings'] ?? null ),
	'Review 2 #1 imports only allowed actions with safe static attribute names and reports every dropped row'
);

$term_errors = true;
$valid_term = [ 'id' => 'term01', 'main' => 'terms', 'terms' => 'category::1' ];
$valid_archive_term = [ 'id' => 'arch01', 'main' => 'archiveType', 'archiveType' => 'term', 'archiveTerms' => 'category::all' ];
$service->set_template_conditions( $content_id, [ $valid_term, $valid_archive_term ] );
$saved_conditions = get_post_meta( $content_id, TEMPLATE_SETTINGS, true )['templateConditions'];
foreach ( [ 'terms' => $valid_term, 'archiveTerms' => $valid_archive_term ] as $field => $valid ) {
	foreach ( [ [ 'term_id' => 2 ], 42, 'category:42', 'category::0', 'category::word', '::4', 'category::1::2', null ] as $bad ) {
		$invalid = array_replace( $valid, [ $field => [ 'category::1', $bad ] ] );
		$before_posts = $GLOBALS['template_posts'];
		$before_meta = $GLOBALS['template_meta'];
		$bad_import = array_replace( $payload, [ 'templateSettings' => [ 'templateConditions' => [ $invalid ] ] ] );
		$results = [
			$service->set_template_conditions( $content_id, [ [ 'main' => 'any' ], $invalid ] ),
			$service->create_template( [ 'title' => 'Invalid condition', 'type' => 'content', 'conditions' => [ $invalid ] ] ),
			$service->import_template( $bad_import ),
		];
		foreach ( $results as $index => $error ) {
			$path = '[' . ( 0 === $index ? 1 : 0 ) . '].' . $field . '[1]';
			$term_errors = $term_errors && is_wp_error( $error ) && str_contains( $error->message, $path );
		}
		$term_errors = $term_errors && $before_posts === $GLOBALS['template_posts'] && $before_meta === $GLOBALS['template_meta'];
		$GLOBALS['template_posts'] = $before_posts;
		$GLOBALS['template_meta'] = $before_meta;
	}
}
$error = $service->set_template_conditions( $content_id, [ array_replace( $valid_term, [ 'terms' => 'category::all' ] ) ] );
lc_assert(
	$term_errors && is_wp_error( $error ) && str_contains( $error->message, '[0].terms[0]' )
	&& [ 'category::1' ] === $saved_conditions[0]['terms'] && [ 'category::all' ] === $saved_conditions[1]['archiveTerms'],
	'Review 2 #2 malformed term members reject the whole set before set, create or import writes'
);

$descendant = wp_insert_post( [ 'post_title' => 'Child', 'post_type' => 'page', 'post_status' => 'publish' ] );
$GLOBALS['template_ancestors'][ $descendant ] = [ $page_id ];
$ids = [ 'id' => 'idtest', 'main' => 'ids', 'ids' => [ $page_id ] ];
$ids_header = $service->create_template( [ 'title' => 'Parent and descendants', 'type' => 'header' ] );
$service->set_template_conditions( $ids_header, [ $ids + [ 'includeChildren' => true ] ] );
$active = $service->resolve_templates_for_post( $descendant )['resolved']['header']['active'] ?? [];
$stored_ids = get_post_meta( $ids_header, TEMPLATE_SETTINGS, true )['templateConditions'];
$service->set_template_conditions( $ids_header, [ $ids + [ 'includeChildren' => false ] ] );
$active_after_false = $service->resolve_templates_for_post( $descendant )['resolved']['header']['active'] ?? [];
$native_import = array_replace( $payload, [ 'templateSettings' => [ 'templateConditions' => [ $ids + [ 'idsIncludeChildren' => true ] ] ] ] );
$import = $service->import_template( $native_import );
lc_assert(
	[ $ids + [ 'idsIncludeChildren' => true ] ] === $stored_ids
	&& $ids_header === ( $active['id'] ?? null ) && 8 === ( $active['score'] ?? null ) && [] === $active_after_false
	&& $native_import['templateSettings']['templateConditions'] === ( get_post_meta( $import['template_id'] ?? 0, TEMPLATE_SETTINGS, true )['templateConditions'] ?? null ),
	'Review 2 #7 includeChildren writes the native flag for descendants and native imports retain it'
);

$GLOBALS['template_taxonomies'] = [ 'category' ];
$GLOBALS['template_terms'][ $page_id ]['category'] = [ 1 => 'example' ];
$service->set_template_conditions( $ids_header, [] );
$term_header = $service->create_template( [ 'title' => 'Term header', 'type' => 'header', 'conditions' => [ $valid_term ] ] );
$type_header = $service->create_template( [ 'title' => 'Newer post type header', 'type' => 'header', 'conditions' => [ [ 'main' => 'postType', 'postType' => [ 'page' ] ] ] ] );
$header = $service->resolve_templates_for_post( $page_id )['resolved']['header'];
lc_assert(
	$term_header === $header['active']['id']
	&& [ $term_header, $type_header ] === array_column( array_column( $header['candidates'], 'template' ), 'id' )
	&& [ 8, 7 ] === array_column( $header['candidates'], 'score' )
	&& 7 === $service->get_condition_types()['postType']['score'],
	'Review 2 #8 terms scores 8 and outranks the newer postType header scoring 7'
);

$stale_fields = [ 'jsFunction' => 'fixtureCallback', 'jsFunctionArgs' => [ [ 'jsFunctionArg' => 'fixture' ] ], 'script' => 'fixture', 'scrollToOffset' => 10 ];
$with_stale_fields = $payload;
$with_stale_fields['content'][0]['settings']['_interactions'] = [ $safe_interaction + $stale_fields ];
$with_stale_fields['templateSettings']['template_interactions'] = [ $safe_interaction + $stale_fields ];
$import = $service->import_template( $with_stale_fields );
$import_id = $import['template_id'] ?? 0;
lc_assert(
	[ $safe_interaction ] === ( $service->get_popup_settings( $import_id )['template_interactions'] ?? null )
	&& [ $safe_interaction ] === ( $service->get_elements( $import_id )[0]['settings']['_interactions'] ?? null ),
	'Review 2 #9 preserves safe show actions and strips fields unrelated to them'
);

$tagged_rows = [
	array_replace( $safe_interaction, [ 'targetSelector' => '.prefix-{post_id}' ] ),
	array_replace( $safe_attribute, [ 'actionAttributeValue' => 'Title: {post_title}' ] ),
	array_replace( $safe_attribute, [ 'actionAttributeKey' => '{post_title}' ] ),
	$safe_interaction + [ 'interactionConditions' => [ [ 'value' => '{post_excerpt:20}' ] ] ],
];
$unused_tag = $safe_interaction + [ 'scrollToOffset' => '{post_id}' ];
$tag_payload = $payload;
$tag_payload['content'][0]['settings']['_interactions'] = [ ...$tagged_rows, $unused_tag ];
$tag_payload['templateSettings'] = [ 'template_interactions' => [ ...$tagged_rows, $unused_tag ] ];
$tag_payload['globalClasses'] = [ [ 'id' => 'tagged', 'name' => 'tagged-class', 'settings' => [ '_interactions' => [ ...$tagged_rows, $unused_tag ] ] ] ];
$import = $service->import_template( $tag_payload );
$import_id = $import['template_id'] ?? 0;
$class = get_option( 'bricks_global_classes', [] )[0] ?? [];
$expected_drops = [];
foreach ( [ 'content.0.settings._interactions', 'template_interactions', 'global_classes.tagged.settings._interactions' ] as $path ) {
	foreach ( array_keys( $tagged_rows ) as $index ) {
		$expected_drops[] = [ 'path' => $path . '.' . $index, 'reason' => 'dynamic_tag' ];
	}
	$expected_drops[] = [ 'path' => $path . '.4.scrollToOffset', 'reason' => 'unused_field' ];
}
lc_assert(
	[ $safe_interaction ] === ( $service->get_popup_settings( $import_id )['template_interactions'] ?? null )
	&& [ $safe_interaction ] === ( $service->get_elements( $import_id )[0]['settings']['_interactions'] ?? null )
	&& [ $safe_interaction ] === ( $class['settings']['_interactions'] ?? null )
	&& $expected_drops === ( $import['dropped_template_settings'] ?? null ),
	'Review 3 #1 drops whole rows with dynamic tags in retained fields across all import repeaters'
);

$existing_class = [ 'id' => 'kept01', 'name' => 'existing-class', 'settings' => [ '_interactions' => [ $event_attribute ] ] ];
$GLOBALS['template_options']['bricks_global_classes'] = [ $existing_class ];
$class_payload = $payload;
$class_payload['templateSettings'] = [];
$class_settings = [ 'color' => [ 'hex' => '#123456' ], '_interactions' => [ $event_attribute, $safe_attribute ] ];
$class_payload['globalClasses'] = [ [ 'name' => 'imported-class', 'settings' => $class_settings ] ];
$import = $service->import_template( $class_payload );
$classes = get_option( 'bricks_global_classes', [] );
$GLOBALS['template_options']['lc_bricks_mcp_settings'] = [ 'dangerous_actions' => true ];
$class_payload['globalClasses'][0]['name'] = 'trusted-class';
$trusted_import = $service->import_template( $class_payload );
$trusted_class = get_option( 'bricks_global_classes', [] )[2] ?? [];
unset( $GLOBALS['template_options']['lc_bricks_mcp_settings'], $GLOBALS['template_options']['bricks_global_classes'] );
lc_assert(
	$existing_class === ( $classes[0] ?? null )
	&& array_replace( $class_settings, [ '_interactions' => [ $safe_attribute ] ] ) === ( $classes[1]['settings'] ?? null )
	&& [ [ 'path' => 'global_classes.imported-class.settings._interactions.0', 'reason' => 'unsafe_attribute' ] ] === ( $import['dropped_template_settings'] ?? null )
	&& $class_settings === ( $trusted_class['settings'] ?? null ) && ! isset( $trusted_import['dropped_template_settings'] ),
	'Review 3 #2 filters bundled global classes and reports their paths only with Dangerous Actions off'
);

$GLOBALS['template_terms'][ $descendant ]['category'] = [ 1 => 'example' ];
$newer_header = $service->create_template( [
	'title'      => 'Newer descendant header',
	'type'       => 'header',
	'conditions' => [ $ids + [ 'idsIncludeChildren' => true ] ],
] );
$header = $service->resolve_templates_for_post( $descendant )['resolved']['header'];
lc_assert(
	$term_header === $header['active']['id']
	&& [ $term_header, $newer_header, $type_header ] === array_column( array_column( $header['candidates'], 'template' ), 'id' )
	&& [ 8, 8, 7 ] === array_column( $header['candidates'], 'score' ),
	'Review 3 #6 picks the older term header over a newer descendant header with the same score'
);

lc_test_done( 'TemplateConditionsTest' );
