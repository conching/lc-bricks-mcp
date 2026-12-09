<?php
/**
 * Unit test: WordPress option allowlist, discussion updates and theme inventory.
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

class WP_Error {
	public function __construct( public string $code, public string $message, public mixed $data = null ) {}
}

class SiteTestTheme {
	public function __construct( private string $name, private string $template ) {}
	public function get( $key ) { return 'Name' === $key ? $this->name : '1.0'; }
	public function get_template() { return $this->template; }
}

function __( $value, $domain = null ) { return $value; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function did_action( $tag ) { return 1; }
function add_action( ...$args ) {}
function apply_filters( $tag, $value ) { return $value; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_option( $key, $value ) {
	return 'blogdescription' === $key ? htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ) : $value;
}
function current_user_can( $cap, ...$args ) {
	if ( 'edit_post' === $cap ) {
		$GLOBALS['site_test_edit_checks'][] = $args[0];
		return 2 !== $args[0];
	}
	return ! in_array( $cap, $GLOBALS['forbidden_caps'], true );
}
function get_option( $key, $default = false ) {
	return $GLOBALS['site_test_options'][ $key ] ?? $default;
}
function update_option( $key, $value ) {
	$GLOBALS['site_test_option_writes'][] = $key;
	$value = sanitize_option( $key, $value );
	if ( get_option( $key ) === $value ) {
		return false;
	}
	$GLOBALS['site_test_options'][ $key ] = $value;
	return true;
}
function flush_rewrite_rules( $hard ) { $GLOBALS['site_test_rewrite'][] = $hard; }
function post_type_exists( $type ) { return in_array( $type, [ 'post', 'page' ], true ); }
function get_post( $id ) { return $GLOBALS['site_test_posts'][ $id ] ?? null; }
function get_posts( $args ) {
	$GLOBALS['site_test_query'] = $args;
	$ids = [];
	foreach ( $GLOBALS['site_test_posts'] as $id => $post ) {
		if ( $args['post_type'] === $post->post_type && $args['post_status'] === $post->post_status ) {
			$ids[] = $id;
		}
	}
	return array_slice( $ids, 0, $args['posts_per_page'] );
}
function wp_update_post( $data, $wp_error = false ) {
	$GLOBALS['site_test_post_writes'][] = $data;
	$id = $data['ID'];
	$post = $data + (array) get_post( $id );
	// Simulate content filtering during a save by a user without unfiltered_html.
	$post['post_content'] = strip_tags( $post['post_content'], '<p>' );
	$GLOBALS['site_test_posts'][ $id ] = (object) $post;
	return $id;
}
function clean_post_cache( $id ) { $GLOBALS['site_test_discussion_events'][] = [ 'clean_post_cache', $id ]; }
function wp_cache_delete( $id, $group ) { return true; }
function do_action( $tag, ...$args ) { $GLOBALS['site_test_discussion_events'][] = [ $tag, ...$args ]; }
function wp_get_themes() {
	return [ 'base' => new SiteTestTheme( 'Base theme', 'base' ), 'child' => new SiteTestTheme( 'Child theme', 'base' ) ];
}
function get_stylesheet() { return 'child'; }

$wp_rewrite = new class() {
	public array $rewritecode = [ '%postname%', '%post_id%', '%year%', '%fixture_tag%' ];

	public function set_permalink_structure( $value ) {
		$GLOBALS['site_test_rewrite'][] = $value;
		update_option( 'permalink_structure', $value );
	}
};

$wpdb = new class() {
	public string $posts = 'fixture_posts';
	public ?int $failing_id = null;
	public ?int $concurrently_updated_id = null;
	public ?int $concurrently_deleted_id = null;

	public function update( $table, $data, $where ) {
		$GLOBALS['site_test_discussion_events'][] = [ 'update', $table, $data, $where ];
		$id = $where['ID'];
		if ( $this->failing_id === $id ) {
			return false;
		}
		if ( $this->concurrently_deleted_id === $id ) {
			unset( $GLOBALS['site_test_posts'][ $id ] );
			return 0;
		}
		$GLOBALS['site_test_posts'][ $id ] = (object) ( $data + (array) get_post( $id ) );
		return $this->concurrently_updated_id === $id ? 0 : 1;
	}
};

$GLOBALS['site_test_options'] = [
	'permalink_structure'   => '',
	'blogdescription'       => 'Old tagline',
	'blog_public'           => '0',
	'default_comment_status' => 'open',
	'default_ping_status'   => 'closed',
	'admin_email'           => 'admin@example.invalid',
	'blogname'              => 'Example',
	'lc_bricks_mcp_settings' => [ 'dangerous_actions' => true ],
];
$GLOBALS['site_test_option_writes'] = [];
$GLOBALS['site_test_rewrite'] = [];
$GLOBALS['site_test_post_writes'] = [];
$GLOBALS['site_test_discussion_events'] = [];
$GLOBALS['site_test_edit_checks'] = [];
$GLOBALS['forbidden_caps'] = [];

$router = new Router();
$call = static fn( string $action, array $args = [] ) => $router->tool_wordpress( [ 'action' => $action ] + $args );
$before = $GLOBALS['site_test_options'];

foreach ( [ 'blog_public' => 2, 'permalink_structure' => 'postname', 'default_comment_status' => 'maybe' ] as $key => $value ) {
	$result = $call( 'update_options', [ 'options' => [ 'blogdescription' => 'Valid first item', $key => $value ], 'confirm' => true ] );
	lc_assert( is_wp_error( $result ) && str_contains( $result->message, $key ) && $before === $GLOBALS['site_test_options'] && [] === $GLOBALS['site_test_option_writes'], "Invalid {$key} rejects the entire update before writes" );
}
foreach ( [ 'default_role', 'users_can_register', 'siteurl', 'admin_email', 'home', 'active_plugins', 'auth_fixture', '_transient_fixture' ] as $key ) {
	$result = $call( 'update_options', [ 'options' => [ $key => 'value' ] ] );
	lc_assert(
		is_wp_error( $result ) && str_contains( $result->message, $key ) && str_contains( $result->message, 'not writable' )
		&& str_contains( $result->message, 'default_ping_status' ) && $before === $GLOBALS['site_test_options'] && [] === $GLOBALS['site_test_option_writes'],
		"Protected {$key} is rejected with the write allowlist"
	);
}

foreach ( [
	'Typo rewrite tag' => [ 'permalink_structure' => '/%postnam%/' ],
	'Registered year tag without a post identifier' => [ 'permalink_structure' => '/%year%/' ],
	'Mixed request with a valid tagline and an unknown tag alongside a valid post identifier' => [
		'blogdescription' => 'Valid first item',
		'permalink_structure' => '/%post_id%/%unknown%/',
	],
] as $case => $options ) {
	$result = $call( 'update_options', [ 'options' => $options ] );
	lc_assert(
		is_wp_error( $result ) && 'invalid_option_value' === $result->code && str_contains( $result->message, 'permalink_structure' )
		&& $before === $GLOBALS['site_test_options'] && [] === $GLOBALS['site_test_option_writes'] && [] === $GLOBALS['site_test_rewrite'],
		"{$case} is rejected without option writes or rewrite flushes"
	);
	$GLOBALS['site_test_options'] = $before;
	$GLOBALS['site_test_option_writes'] = [];
	$GLOBALS['site_test_rewrite'] = [];
}

$all = $call( 'get_options' );
$some = $call( 'get_options', [ 'keys' => [ 'admin_email' ] ] );
$unknown = $call( 'get_options', [ 'keys' => [ '_transient_fixture' ] ] );
lc_assert(
	is_array( $all ) && is_array( $some )
	&& [ 'permalink_structure', 'blogdescription', 'blog_public', 'default_comment_status', 'default_ping_status', 'admin_email', 'blogname', 'home', 'siteurl' ] === array_keys( $all['options'] ?? [] )
	&& [ 'admin_email' => $before['admin_email'] ] === ( $some['options'] ?? null )
	&& is_wp_error( $unknown ) && str_contains( $unknown->message, '_transient_fixture' ) && str_contains( $unknown->message, 'blogname' ),
	'Option reads expose exactly the read allowlist and reject out-of-scope keys'
);

$unconfirmed = $call( 'update_options', [ 'options' => [ 'blog_public' => 1 ] ] );
$confirmed = $call( 'update_options', [ 'options' => [ 'blog_public' => 1, 'blogdescription' => '<b>New tagline</b>', 'default_comment_status' => 'closed' ], 'confirm' => true ] );
lc_assert(
	is_wp_error( $unconfirmed ) && str_contains( $unconfirmed->message, 'confirm' )
	&& is_array( $confirmed ) && [ 'key' => 'blog_public', 'previous' => '0', 'current' => 1 ] === ( $confirmed['updated'][0] ?? null )
	&& [ 'key' => 'blogdescription', 'previous' => 'Old tagline', 'current' => 'New tagline' ] === ( $confirmed['updated'][1] ?? null )
	&& 'closed' === ( $call( 'get_options', [ 'keys' => [ 'default_comment_status' ] ] )['options']['default_comment_status'] ?? null ),
	'Confirmed visibility, sanitized tagline and discussion default writes return option read-back'
);

$url = '/%postname%/';
$permalink_result = $call( 'update_options', [ 'options' => [ 'permalink_structure' => $url ] ] );
$permalink = is_array( $permalink_result ) ? ( $permalink_result['updated'][0] ?? [] ) : [];
lc_assert(
	[ $url, true ] === $GLOBALS['site_test_rewrite']
	&& 'permalink_structure' === ( $permalink['key'] ?? null ) && '' === ( $permalink['previous'] ?? null )
	&& $url === ( $permalink['current'] ?? null ) && str_contains( $permalink['note'] ?? '', 'redirect' ),
	'Permalink write sets the structure, hard-flushes once and returns old/new values with redirect guidance'
);
foreach ( [
	'Accept a registered custom tag with %post_id%' => '/%fixture_tag%/%post_id%/',
	'Allow switching to plain permalinks' => '',
] as $case => $structure ) {
	$result = $call( 'update_options', [ 'options' => [ 'permalink_structure' => $structure ] ] );
	lc_assert_same( $structure, is_array( $result ) ? ( $result['updated'][0]['current'] ?? null ) : null, $case );
}

$tagline_args = [ 'options' => [ 'blogdescription' => 'One & two' ] ];
$call( 'update_options', $tagline_args );
$tagline_result = $call( 'update_options', $tagline_args );
lc_assert_same(
	[ 'key' => 'blogdescription', 'previous' => 'One &amp; two', 'current' => 'One &amp; two' ],
	is_array( $tagline_result ) ? ( $tagline_result['updated'][0] ?? null ) : null,
	'Retrying an option normalized by WordPress returns the unchanged stored value'
);

$GLOBALS['site_test_posts'] = [];
$content = "<!-- fixture -->\r\n<p>Text &amp; café</p>\n<iframe src=\"https://example.invalid/embed\"></iframe>";
foreach ( [ 1 => [ 'post', 'publish', 'open' ], 2 => [ 'post', 'publish', 'open' ], 3 => [ 'post', 'publish', 'closed' ], 4 => [ 'post', 'draft', 'open' ], 5 => [ 'page', 'publish', 'open' ] ] as $id => [ $type, $status, $comment ] ) {
	$GLOBALS['site_test_posts'][ $id ] = (object) [ 'post_type' => $type, 'post_status' => $status, 'comment_status' => $comment, 'ping_status' => 'open', 'post_content' => $content ];
}
$bulk_args = [ 'comment_status' => 'closed' ];
$preview = $call( 'set_comment_status', $bulk_args + [ 'dry_run' => true ] );
lc_assert(
	[ 'changed' => 1, 'unchanged' => 1, 'skipped' => 1, 'ids' => [ 1, 2, 3 ], 'dry_run' => true ] === $preview
	&& [ 'post', 'publish', 200 ] === [ $GLOBALS['site_test_query']['post_type'], $GLOBALS['site_test_query']['post_status'], $GLOBALS['site_test_query']['posts_per_page'] ]
	&& [] === $GLOBALS['site_test_post_writes'] && [] === $GLOBALS['site_test_discussion_events'],
	'Bulk dry run reports candidate counts for published posts and writes nothing'
);
$GLOBALS['site_test_edit_checks'] = [];
$actual = $call( 'set_comment_status', $bulk_args + [ 'dry_run' => false ] );
lc_assert(
	[ 'changed' => 1, 'unchanged' => 1, 'skipped' => 1, 'ids' => [ 1, 2, 3 ], 'dry_run' => false ] === array_diff_key( (array) $actual, [ 'note' => true ] )
	&& 'closed' === get_post( 1 )->comment_status && 'open' === get_post( 2 )->comment_status && 'open' === get_post( 1 )->ping_status,
	'Bulk write reports the same counts and updates only the requested status for editable posts'
);
lc_assert_same( [ 1, 2, 3 ], $GLOBALS['site_test_edit_checks'], 'Bulk write checks edit_post separately for each candidate' );
lc_assert(
	$content === get_post( 1 )->post_content && [] === $GLOBALS['site_test_post_writes'],
	'Bulk discussion preserves post_content byte-for-byte and avoids wp_update_post'
);
lc_assert_same(
	[
		[ 'update', $wpdb->posts, [ 'comment_status' => 'closed' ], [ 'ID' => 1 ] ],
		[ 'clean_post_cache', 1 ],
		[ 'lc_bricks_mcp_discussion_updated', 1 ],
	],
	$GLOBALS['site_test_discussion_events'],
	'Bulk discussion writes only the requested column and invalidates the post cache before firing the discussion hook'
);
lc_assert( is_array( $actual ) && str_contains( $actual['note'] ?? '', 'Purge the page cache' ), 'Bulk write response includes page cache purge guidance' );

$explicit = $call( 'set_comment_status', [ 'ids' => [ 4, 4, 1, 5, 6 ], 'limit' => 3, 'ping_status' => 'closed', 'dry_run' => false ] );
lc_assert(
	is_array( $explicit ) && 2 === ( $explicit['changed'] ?? null ) && 1 === ( $explicit['skipped'] ?? null ) && [ 4, 1, 5 ] === ( $explicit['ids'] ?? null )
	&& 'closed' === get_post( 4 )->ping_status && 'open' === get_post( 5 )->ping_status,
	'Explicit IDs are deduplicated and limited, and a different post type is skipped'
);
$invalid = $call( 'set_comment_status', [ 'comment_status' => 'maybe' ] );
$absent = $call( 'set_comment_status' );
lc_assert( 'invalid_comment_status' === ( $invalid->code ?? null ) && 'missing_comment_status' === ( $absent->code ?? null ), 'Bulk rejects invalid or absent comment and ping statuses' );

$wpdb->failing_id = 1;
$events_before = $GLOBALS['site_test_discussion_events'];
$failed_write = $call( 'set_comment_status', [ 'ids' => [ 1 ], 'comment_status' => 'open', 'dry_run' => false ] );
lc_assert(
	[ 'changed' => 0, 'unchanged' => 0, 'skipped' => 1, 'ids' => [ 1 ], 'dry_run' => false ] === $failed_write
	&& 'closed' === get_post( 1 )->comment_status
	&& [ ...$events_before, [ 'update', $wpdb->posts, [ 'comment_status' => 'open' ], [ 'ID' => 1 ] ] ] === $GLOBALS['site_test_discussion_events'],
	'A failed database update counts as skipped and fires no cache invalidation or discussion hook'
);
$wpdb->failing_id = null;

$option_state = $GLOBALS['site_test_options'];
$option_writes = $GLOBALS['site_test_option_writes'];
$rewrite_state = $GLOBALS['site_test_rewrite'];
$rejects_suffixes = true;
foreach ( [ '/news/?story=%postname%', '/news/%postname%/#fragment' ] as $structure ) {
	$result = $call( 'update_options', [ 'options' => [ 'blogdescription' => 'Should stay unchanged', 'permalink_structure' => $structure ] ] );
	$rejects_suffixes = $rejects_suffixes && 'invalid_option_value' === ( $result->code ?? null )
		&& $option_state === $GLOBALS['site_test_options'] && $option_writes === $GLOBALS['site_test_option_writes']
		&& $rewrite_state === $GLOBALS['site_test_rewrite'];
	$GLOBALS['site_test_options'] = $option_state;
	$GLOBALS['site_test_option_writes'] = $option_writes;
	$GLOBALS['site_test_rewrite'] = $rewrite_state;
}
lc_assert( $rejects_suffixes, 'Review 2 #6 rejects permalink query and fragment syntax before any option write' );

$wpdb->concurrently_updated_id = 5;
$wpdb->concurrently_deleted_id = 6;
foreach ( [ 5, 6 ] as $id ) {
	$GLOBALS['site_test_posts'][ $id ] = (object) [
		'post_type' => 'post', 'post_status' => 'publish', 'comment_status' => 'open', 'ping_status' => 'open',
	];
}
$event_count = count( $GLOBALS['site_test_discussion_events'] );
$result = $call( 'set_comment_status', [ 'ids' => [ 5, 6 ], 'comment_status' => 'closed', 'dry_run' => false ] );
$events = array_slice( $GLOBALS['site_test_discussion_events'], $event_count );
lc_assert(
	[ 'changed' => 0, 'unchanged' => 1, 'skipped' => 1, 'ids' => [ 5, 6 ], 'dry_run' => false ] === $result
	&& [ 'update', 'update' ] === array_column( $events, 0 ),
	'Review 2 #10 zero-row writes count as unchanged or skipped and fire no discussion hook'
);
unset( $GLOBALS['site_test_posts'][5] );
$wpdb->concurrently_updated_id = null;
$wpdb->concurrently_deleted_id = null;

$events_before = $GLOBALS['site_test_discussion_events'];
$post_writes_before = $GLOBALS['site_test_post_writes'];
$GLOBALS['site_test_options']['lc_bricks_mcp_settings'] = [];
$blocked_options = $call( 'update_options', [ 'options' => [ 'blogdescription' => 'Blocked' ] ] );
$blocked_bulk = $call( 'set_comment_status', $bulk_args + [ 'dry_run' => false ] );
$allowed_preview = $call( 'set_comment_status', $bulk_args );
lc_assert(
	'dangerous_actions_disabled' === ( $blocked_options->code ?? null ) && 'dangerous_actions_disabled' === ( $blocked_bulk->code ?? null )
	&& is_array( $allowed_preview ) && true === ( $allowed_preview['dry_run'] ?? null ) && 'One &amp; two' === get_option( 'blogdescription' )
	&& $events_before === $GLOBALS['site_test_discussion_events'] && $post_writes_before === $GLOBALS['site_test_post_writes'],
	'Dangerous Actions gates both write paths and leaves the default dry run available'
);

for ( $id = 10; $id < 530; ++$id ) {
	$GLOBALS['site_test_posts'][ $id ] = (object) [
		'post_type' => 'post', 'post_status' => 'publish', 'comment_status' => 'open', 'ping_status' => 'open',
	];
}
$bounded = $call( 'set_comment_status', [ 'ids' => range( 10, 529 ), 'limit' => 500, 'comment_status' => 'closed' ] );
lc_assert(
	[ 'changed' => 500, 'unchanged' => 0, 'skipped' => 0, 'ids' => range( 10, 29 ), 'dry_run' => true ] === $bounded
	&& $events_before === $GLOBALS['site_test_discussion_events'] && $post_writes_before === $GLOBALS['site_test_post_writes'],
	'Bulk preview processes at most 500 candidates and includes only the first 20 IDs'
);

$themes = $call( 'get_themes' );
lc_assert_same(
	[
		[ 'stylesheet' => 'base', 'name' => 'Base theme', 'version' => '1.0', 'parent' => null, 'is_active' => false, 'is_child' => false ],
		[ 'stylesheet' => 'child', 'name' => 'Child theme', 'version' => '1.0', 'parent' => 'base', 'is_active' => true, 'is_child' => true ],
	],
	$themes,
	'Installed themes identify the active child and its parent'
);

$GLOBALS['forbidden_caps'] = [ 'manage_options', 'switch_themes' ];
foreach ( [ 'get_options', 'update_options', 'get_themes' ] as $action ) {
	$result = $call( $action );
	lc_assert( 'lc_bricks_mcp_forbidden' === ( $result->code ?? null ), "{$action} checks its capability before dispatch" );
}

lc_test_done( 'SiteSettingsServiceTest' );
