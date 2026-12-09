<?php
/**
 * Unit test: Bricks SEO setting shapes and logged-out render checks.
 *
 * @package LCBricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

use LCBricksMCP\MCP\Services\BricksService;

const SEO_PAGE_ID         = 42;
const SEO_REVISION_ID     = 43;
const SEO_IMAGE_ID        = 17;
const SEO_IMAGE           = 'https://example.com/wp-content/uploads/cover.jpg';
const SEO_AUDIO_ID        = 18;
const SEO_AUDIO           = 'https://example.com/wp-content/uploads/audio.mp3';
const SEO_NO_RENDITION_ID = 19;
const SEO_META_KEY        = '_bricks_page_settings';
const SEO_PERMALINK       = 'https://example.com/page/?view=full';
const SEO_PROBE           = SEO_PERMALINK . '&lcmcp_smoke=xxxxxxxx';

// Minimal WordPress stubs. Meta writes model WordPress unslashing input values.
class WP_Error {
	public function __construct( public $code = '', public $message = '', public $data = null ) {}
	public function get_error_message() { return $this->message; }
}

class WP_Http {
	public static function make_absolute_url( $location, $base ) {
		if ( str_starts_with( $location, '/' ) && ! str_starts_with( $location, '//' ) ) {
			$parts = parse_url( $base );
			return $parts['scheme'] . '://' . $parts['host'] . $location;
		}
		return $location;
	}
}

// Model the rollback's database comparison independently of the meta cache.
class SeoPostMetaDatabase {
	public string $postmeta = 'wp_postmeta';

	public function prepare( $sql, ...$args ) {
		return [ $sql, $args ];
	}

	public function query( $query ) {
		[ $sql, $args ]       = $query;
		[ $id, $key, $value ] = array_slice( $args, -3 );
		if ( isset( $GLOBALS['seo_edit_before_rollback'] ) ) {
			$GLOBALS['seo_meta'][ $id ][ $key ] = $GLOBALS['seo_edit_before_rollback'];
		}
		if ( $this->postmeta !== $args[0] || ! str_contains( $sql, 'BINARY meta_value = %s' ) ) {
			throw new LogicException( 'The rollback must compare the exact stored bytes.' );
		}
		if ( ! isset( $GLOBALS['seo_meta'][ $id ][ $key ] ) || maybe_serialize( $GLOBALS['seo_meta'][ $id ][ $key ] ) !== $value ) {
			return 0;
		}
		if ( str_starts_with( $sql, 'DELETE ' ) ) {
			unset( $GLOBALS['seo_meta'][ $id ][ $key ] );
		} else {
			$original = $args[1];
			$GLOBALS['seo_meta'][ $id ][ $key ] = str_starts_with( $original, 'a:' ) ? unserialize( $original ) : $original;
		}
		return 1;
	}
}

$wpdb = new SeoPostMetaDatabase();

function __( $s, $d = null ) { return $s; }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function sanitize_textarea_field( $value ) { return trim( strip_tags( $value ) ); }
function esc_url_raw( $value ) { return $value; }
function get_post( $id ) {
	return match ( $id ) {
		SEO_PAGE_ID     => (object) [ 'post_status' => $GLOBALS['seo_post_status'] ],
		SEO_REVISION_ID => (object) [ 'post_status' => 'inherit', 'post_type' => 'revision', 'post_parent' => SEO_PAGE_ID ],
		default         => null,
	};
}
function wp_is_post_revision( $id ) { return get_post( $id )->post_parent ?? false; }
function get_post_meta( $id, $key, $single = false ) {
	++$GLOBALS['seo_meta_reads'];
	$GLOBALS['seo_meta_cache'][ $id ] ??= $GLOBALS['seo_meta'][ $id ] ?? [];
	if ( ! $single ) {
		if ( ! array_key_exists( $key, $GLOBALS['seo_meta_cache'][ $id ] ) ) {
			return [];
		}
		return array_merge( [ $GLOBALS['seo_meta_cache'][ $id ][ $key ] ], $GLOBALS['seo_extra_meta_rows'] );
	}
	return $GLOBALS['seo_meta_cache'][ $id ][ $key ] ?? '';
}
function metadata_exists( $type, $id, $key ) {
	get_post_meta( $id, $key, true );
	return array_key_exists( $key, $GLOBALS['seo_meta_cache'][ $id ] );
}
function wp_cache_delete( $id, $group ) {
	if ( 'post_meta' === $group ) {
		unset( $GLOBALS['seo_meta_cache'][ $id ] );
	}
}
function get_permalink( $id ) { return SEO_PERMALINK; }
function wp_slash( $value ) { return map_deep( $value, 'addslashes' ); }
function maybe_serialize( $value ) { return is_array( $value ) ? serialize( $value ) : $value; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function attachment_url_to_postid( $url ) { return [ SEO_IMAGE => SEO_IMAGE_ID, SEO_AUDIO => SEO_AUDIO_ID ][ $url ] ?? 0; }
function wp_get_attachment_url( $id ) {
	return [ SEO_IMAGE_ID => SEO_IMAGE, SEO_AUDIO_ID => SEO_AUDIO, SEO_NO_RENDITION_ID => 'https://example.com/wp-content/uploads/no-rendition.jpg' ][ $id ] ?? false;
}
function wp_attachment_is_image( $id ) { return in_array( $id, [ SEO_IMAGE_ID, SEO_NO_RENDITION_ID ], true ); }
function wp_get_attachment_image_url( $id, $size ) { return 'full' === $size && SEO_IMAGE_ID === $id ? SEO_IMAGE : false; }
function wp_generate_password( $length, $special_chars = true ) { return str_repeat( $special_chars ? '%' : 'x', $length ); }
function add_query_arg( $key, $value, $url ) {
	[ $base, $query ] = array_pad( explode( '?', $url, 2 ), 2, '' );
	parse_str( $query, $args );
	$args[ $key ] = $value;
	return $base . '?' . http_build_query( $args );
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? ''; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
function wp_remote_retrieve_header( $response, $header ) { return $response['headers'][ $header ] ?? ''; }

function map_deep( $value, $callback ) {
	if ( is_array( $value ) ) {
		return array_map( static fn( $item ) => map_deep( $item, $callback ), $value );
	}

	return is_string( $value ) ? $callback( $value ) : $value;
}

function update_post_meta( $id, $key, $value, $prev_value = '' ) {
	++$GLOBALS['seo_meta_writes'];
	$id = wp_is_post_revision( $id ) ?: $id;
	if ( isset( $GLOBALS['seo_edit_before_write'] ) ) {
		$GLOBALS['seo_meta'][ $id ][ $key ] = $GLOBALS['seo_edit_before_write'];
		wp_cache_delete( $id, 'post_meta' );
	}
	if ( ! empty( $prev_value ) && get_post_meta( $id, $key, true ) !== $prev_value ) {
		return false;
	}
	if ( ! empty( $GLOBALS['seo_reject_write'] ) ) {
		return false;
	}
	$value = map_deep( $value, 'stripslashes' );
	if ( is_array( $value ) ) {
		$value = $GLOBALS['seo_persisted_overrides'] + $value + $GLOBALS['seo_persisted_extras'];
	}
	if ( get_post_meta( $id, $key, true ) === $value ) {
		return false;
	}
	$GLOBALS['seo_meta'][ $id ][ $key ] = $value;
	$GLOBALS['seo_extra_meta_rows'] = array_fill( 0, count( $GLOBALS['seo_extra_meta_rows'] ), $value );
	wp_cache_delete( $id, 'post_meta' );
	return true;
}

function wp_remote_get( $url, $args ) {
	$GLOBALS['seo_requests'][] = [ $url, $args, get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) ];
	if ( isset( $GLOBALS['seo_edit_during_request'] ) ) {
		$GLOBALS['seo_meta'][ SEO_PAGE_ID ][ SEO_META_KEY ] = $GLOBALS['seo_edit_during_request'];
		if ( empty( $GLOBALS['seo_keep_stale_cache'] ) ) {
			wp_cache_delete( SEO_PAGE_ID, 'post_meta' );
		}
	}
	$response = $GLOBALS['seo_http_routes'][ $url ] ?? $GLOBALS['seo_http_response'];
	// Reproduce WordPress auto-following a redirect when enabled.
	for ( $remaining = $args['redirection']; $remaining > 0; --$remaining ) {
		$location = is_array( $response ) ? wp_remote_retrieve_header( $response, 'location' ) : '';
		if ( ! isset( $GLOBALS['seo_http_routes'][ $location ] ) ) {
			break;
		}
		$GLOBALS['seo_requests'][] = [ $location, $args, get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) ];
		$response = $GLOBALS['seo_http_routes'][ $location ];
	}
	return $response;
}

require_once __DIR__ . '/../bootstrap-simple.php';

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

function reset_seo_page( array|string|null $settings = [], int|WP_Error $status = 200, string $body = '<html><body>Example</body></html>', string $post_status = 'publish' ): void {
	$GLOBALS['seo_meta']                = null === $settings ? [] : [ SEO_PAGE_ID => [ SEO_META_KEY => $settings ] ];
	$GLOBALS['seo_meta_cache']          = [];
	$GLOBALS['seo_extra_meta_rows']     = [];
	$GLOBALS['seo_meta_reads']          = 0;
	$GLOBALS['seo_meta_writes']         = 0;
	$GLOBALS['seo_persisted_extras']    = [];
	$GLOBALS['seo_persisted_overrides'] = [];
	$GLOBALS['seo_post_status']         = $post_status;
	$GLOBALS['seo_requests']            = [];
	$GLOBALS['seo_http_routes']         = [];
	$GLOBALS['seo_http_response']       = is_wp_error( $status ) ? $status : [ 'response' => [ 'code' => $status ], 'body' => $body ];
	unset( $GLOBALS['seo_edit_during_request'], $GLOBALS['seo_edit_before_write'], $GLOBALS['seo_edit_before_rollback'], $GLOBALS['seo_keep_stale_cache'], $GLOBALS['seo_reject_write'] );
}

$service   = new BricksService();
$image     = [ 'id' => SEO_IMAGE_ID, 'filename' => 'cover.jpg', 'size' => 'full', 'full' => SEO_IMAGE, 'url' => SEO_IMAGE ];
$render_ok = [ 'status' => 200, 'ok' => true ];
$before    = [ 'documentTitle' => 'Previous title', 'customCss' => 'p::before { content: "\2192"; }' ];

foreach ( [
	'library URL' => SEO_IMAGE,
	'sized library URL' => str_replace( '.jpg', '-300x200.jpg', SEO_IMAGE ),
	'scaled library URL' => str_replace( '.jpg', '-scaled.jpg', SEO_IMAGE ),
	'attachment ID' => SEO_IMAGE_ID,
	'numeric string ID' => (string) SEO_IMAGE_ID,
	'image object' => [ 'id' => SEO_IMAGE_ID, 'url' => 'https://cdn.example.com/other.jpg', 'full' => '/other.jpg' ],
] as $label => $input ) {
	reset_seo_page();
	$result = $service->update_seo_data( SEO_PAGE_ID, [ 'og_image' => $input ] );
	lc_assert( is_array( $result ) && ( $result['stored']['sharingImage'] ?? null ) === $image && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === [ 'sharingImage' => $image ], "SEO writer stores the full library image object for {$label}" );
}

foreach ( [
	'external URL' => 'https://cdn.example.com/cover.jpg',
	'root-relative path' => '/wp-content/uploads/cover.jpg',
	'unknown library URL' => 'https://example.com/wp-content/uploads/missing.jpg',
	'missing attachment ID' => 999,
	'audio attachment ID' => SEO_AUDIO_ID,
	'audio library URL' => SEO_AUDIO,
	'image attachment without an image rendition' => SEO_NO_RENDITION_ID,
	'non-image string' => 'not an image',
	'object missing its ID' => [ 'url' => SEO_IMAGE ],
] as $label => $input ) {
	reset_seo_page( $before );
	$result = $service->update_seo_data( SEO_PAGE_ID, [ 'og_image' => $input, 'title' => 'New title' ] );
	lc_assert( is_wp_error( $result ) && 'og_image_unresolvable' === $result->code && str_contains( $result->message, 'media sideload' ) && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === $before && [] === $GLOBALS['seo_requests'], "SEO writer rejects {$label} before writing or fetching" );
}

foreach ( [
	'sharing image URL' => [ 'sharingImage' => SEO_IMAGE ],
	'sharing image numeric string' => [ 'sharingImage' => (string) SEO_IMAGE_ID ],
	'sharing image missing attachment' => [ 'sharingImage' => [ 'id' => 999 ] ],
	'sharing image audio attachment' => [ 'sharingImage' => [ 'id' => SEO_AUDIO_ID ] ],
	'sharing image without an image rendition' => [ 'sharingImage' => SEO_NO_RENDITION_ID ],
	'robots string' => [ 'metaRobots' => 'noindex' ],
	'robots associative array' => [ 'metaRobots' => [ 'directive' => 'noindex' ] ],
	'robots list with a non-string entry' => [ 'metaRobots' => [ 'noindex', 1 ] ],
] as $label => $updates ) {
	reset_seo_page( $before );
	$result = $service->update_page_settings( SEO_PAGE_ID, $updates );
	lc_assert( is_array( $result ) && array_keys( $updates ) === array_column( $result['rejected'], 'key' ) && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === $before && [] === $GLOBALS['seo_requests'], "Settings writer rejects {$label} without changing the page" );
}

foreach ( [ SEO_IMAGE_ID, [ 'id' => SEO_IMAGE_ID, 'url' => '/ignored.jpg' ] ] as $input ) {
	reset_seo_page();
	$result = $service->update_page_settings( SEO_PAGE_ID, [ 'sharingImage' => $input ] );
	lc_assert( is_array( $result ) && ( $result['render_check'] ?? null ) === $render_ok && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === [ 'sharingImage' => $image ], 'Settings writer rebuilds and smoke-checks the image from ' . get_debug_type( $input ) );
}

reset_seo_page( $before, 500 );
$result = $service->update_page_settings( SEO_PAGE_ID, [ 'documentTitle' => $before['documentTitle'], 'sharingImage' => SEO_IMAGE, 'bodyClasses' => 'updated' ] );
lc_assert( is_array( $result ) && [ 'sharingImage' ] === array_column( $result['rejected'], 'key' ) && [] === $GLOBALS['seo_requests'] && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === $before + [ 'bodyClasses' => 'updated' ], 'Rejected and unchanged SEO fields do not trigger a smoke check for an unrelated change' );

reset_seo_page( [ 'sharingImage' => $image ] );
$result = $service->update_page_settings( SEO_PAGE_ID, [ 'sharingImage' => null ] );
lc_assert( is_array( $result ) && ( $result['render_check'] ?? null ) === $render_ok && [] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), 'Settings writer deletes and smoke-checks a null sharingImage' );

foreach ( [
	'noindex' => [ [], [ 'robots_noindex' => true ], [ 'noindex' ] ],
	'nofollow' => [ [], [ 'robots_nofollow' => true ], [ 'nofollow' ] ],
	'both flags' => [ [], [ 'robots_noindex' => true, 'robots_nofollow' => true ], [ 'noindex', 'nofollow' ] ],
	'merge with noarchive' => [ [ 'noarchive' ], [ 'robots_noindex' => true ], [ 'noarchive', 'noindex' ] ],
	'remove only noindex' => [ [ 'noarchive', 'noindex', 'nofollow' ], [ 'robots_noindex' => false ], [ 'noarchive', 'nofollow' ] ],
	'both false remove the key' => [ [ 'noindex' ], [ 'robots_noindex' => false, 'robots_nofollow' => false ], null ],
	'preserve unrelated legacy string directives' => [ 'noarchive, noindex', [ 'robots_nofollow' => true ], [ 'noarchive', 'noindex', 'nofollow' ] ],
] as $label => [ $directives, $updates, $expected ] ) {
	reset_seo_page( [ 'metaRobots' => $directives ] );
	$result = $service->update_seo_data( SEO_PAGE_ID, $updates );
	$stored = null === $expected ? [] : [ 'metaRobots' => $expected ];
	lc_assert( is_array( $result ) && $stored === ( $result['stored'] ?? null ) && $stored === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "SEO writer stores a robots list or removes the key for {$label}" );
}

reset_seo_page();
$result = $service->update_page_settings( SEO_PAGE_ID, [ 'metaRobots' => [ 'noindex' ] ] );
lc_assert( is_array( $result ) && [] === $result['rejected'] && ( $result['render_check'] ?? null ) === $render_ok && [ 'metaRobots' => [ 'noindex' ] ] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), 'Settings writer accepts and smoke-checks a robots list' );

foreach ( [ 'sharingTitle', 'sharingDescription', 'metaDescription' ] as $key ) {
	reset_seo_page();
	$result = $service->update_page_settings( SEO_PAGE_ID, [ $key => 'Updated text' ] );
	lc_assert( is_array( $result ) && ( $result['render_check'] ?? null ) === $render_ok && [ $key => 'Updated text' ] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "Settings writer checks a change to {$key}" );
}

reset_seo_page();
$GLOBALS['seo_persisted_extras'] = [ 'metaKeywords' => 'added during persistence' ];
$result = $service->update_seo_data( SEO_PAGE_ID, [ 'title' => 'Updated title' ] );
lc_assert( is_array( $result ) && ( $result['stored'] ?? null ) === [ 'documentTitle' => 'Updated title', 'metaKeywords' => 'added during persistence' ], 'SEO response returns the persisted meta readback' );

reset_seo_page( [ 'metaRobots' => 'noindex, nofollow', 'sharingImage' => SEO_IMAGE ] );
$result = $service->get_seo_data( SEO_PAGE_ID );
$warnings = implode( ' ', $result['audit']['warnings'] ?? [] );
lc_assert( ( $result['fields']['robots_raw'] ?? null ) === 'noindex, nofollow' && $result['fields']['robots'] === 'noindex, nofollow' && str_contains( $warnings, 'metaRobots' ), 'SEO reader exposes legacy robots raw and warns about its shape' );
lc_assert( $result['fields']['og_image'] === SEO_IMAGE && str_contains( $warnings, 'sharingImage' ), 'SEO reader warns about a legacy sharingImage string' );

reset_seo_page( [ 'metaRobots' => [ 'noindex', 'nofollow' ], 'sharingImage' => $image ] );
$result = $service->get_seo_data( SEO_PAGE_ID );
lc_assert( ( $result['fields']['robots_raw'] ?? null ) === [ 'noindex', 'nofollow' ] && $result['fields']['robots'] === 'noindex, nofollow' && $result['fields']['og_image'] === SEO_IMAGE && empty( $result['audit']['warnings'] ), 'SEO reader returns display strings and raw robots without shape warnings for valid settings' );

$dynamic_tag = '{featured_image}';
reset_seo_page( [ 'sharingImage' => [ 'useDynamicData' => $dynamic_tag ] ] );
$result = $service->get_seo_data( SEO_PAGE_ID );
lc_assert( '' === $result['fields']['og_image'] && $dynamic_tag === ( $result['fields']['og_image_dynamic'] ?? null ) && true === $result['audit']['has_og_image'], 'SEO reader reports a dynamic sharing image as configured and keeps og_image a string' );

$writers = [
	'SEO writer'      => static fn( int $id = SEO_PAGE_ID ) => $service->update_seo_data( $id, [ 'title' => 'Updated title' ] ),
	'Settings writer' => static fn( int $id = SEO_PAGE_ID ) => $service->update_page_settings( $id, [ 'documentTitle' => 'Updated title', 'bodyClasses' => 'updated' ] ),
];

foreach ( $writers as $label => $write ) {
	reset_seo_page( $before );
	$result = $write();
	$requests = $GLOBALS['seo_requests'];
	lc_assert( is_array( $result ) && ( $result['render_check'] ?? null ) === $render_ok && count( $requests ) === 1 && $requests[0][0] === SEO_PROBE && $requests[0][1] === [ 'timeout' => 15, 'redirection' => 0, 'cookies' => [] ] && $requests[0][2]['documentTitle'] === 'Updated title', "{$label} checks the written settings with a cache-busted logged-out request and disables automatic redirects" );

	foreach ( [ 500 => '<html><body>Server error</body></html>', 200 => '<html><head></head><body>Partial response' ] as $status => $body ) {
		reset_seo_page( $before, $status, $body );
		$result = $write();
		lc_assert( is_wp_error( $result ) && str_contains( $result->message, (string) $status ) && str_contains( $result->message, 'reverted' ) && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === $before, "{$label} restores the exact settings after failed render HTTP {$status}" );
	}

	foreach ( [ 301, 401, new WP_Error( 'http_request_failed', 'Loopback unavailable' ) ] as $response ) {
		reset_seo_page( $before, $response, '<html><body>Incomplete response' );
		$result = $write();
		$check = is_array( $result ) ? ( $result['render_check'] ?? [] ) : [];
		$status = is_int( $response ) ? $response : null;
		lc_assert( 'skipped' === ( $check['status'] ?? null ) && ! empty( $check['reason'] ) && array_key_exists( 'http_status', $check ) && $status === $check['http_status'] && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true )['documentTitle'] === 'Updated title', "{$label} keeps the write when the render check is skipped for " . ( $status ?? 'WP_Error' ) );
	}

	reset_seo_page( $before, 500, '', 'draft' );
	$result = $write();
	$check = is_array( $result ) ? ( $result['render_check'] ?? [] ) : [];
	lc_assert( 'skipped' === ( $check['status'] ?? null ) && ! empty( $check['reason'] ) && array_key_exists( 'http_status', $check ) && null === $check['http_status'] && [] === $GLOBALS['seo_requests'] && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true )['documentTitle'] === 'Updated title', "{$label} skips the request and keeps the write on a draft" );

	foreach ( [
		'https://example.com/login/' => 200,
		'https://elsewhere.example.com/page/?view=full' => 500,
		'https://example.com/page/?view=other' => 500,
		'http://[::1' => 500,
		'' => 500,
	] as $location => $destination_status ) {
		reset_seo_page( $before );
		$GLOBALS['seo_http_routes'] = [
			SEO_PROBE => [ 'response' => [ 'code' => 302 ], 'headers' => [ 'location' => $location ] ],
			$location => [ 'response' => [ 'code' => $destination_status ], 'body' => '<html></html>' ],
		];
		$result = $write();
		$expected_check = [ 'status' => 'skipped', 'reason' => 'redirected', 'http_status' => 302, 'location' => $location ];
		lc_assert( is_array( $result ) && $expected_check === ( $result['render_check'] ?? null ) && [ SEO_PROBE ] === array_column( $GLOBALS['seo_requests'], 0 ) && 'Updated title' === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true )['documentTitle'], "{$label} skips without following or rolling back for redirect Location " . var_export( $location, true ) );
	}

	$location = '/page?view=full';
	$destination = 'https://example.com' . $location . '&lcmcp_smoke=xxxxxxxx';
	reset_seo_page( $before );
	$GLOBALS['seo_http_routes'] = [
		SEO_PROBE    => [ 'response' => [ 'code' => 301 ], 'headers' => [ 'location' => $location ] ],
		$destination => [ 'response' => [ 'code' => 500 ], 'body' => 'Server error' ],
	];
	$result = $write();
	lc_assert( is_wp_error( $result ) && 'render_check_failed' === $result->code && [ SEO_PROBE, $destination ] === array_column( $GLOBALS['seo_requests'], 0 ) && $before === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "{$label} follows a relative same-page redirect and rolls back for its HTTP 500" );

	reset_seo_page( $before );
	$login_url = 'https://example.com/login/';
	$GLOBALS['seo_http_routes'] = [
		SEO_PROBE    => [ 'response' => [ 'code' => 301 ], 'headers' => [ 'location' => $location ] ],
		$destination => [ 'response' => [ 'code' => 307 ], 'headers' => [ 'location' => $login_url ] ],
	];
	$result = $write();
	$expected_check = [ 'status' => 'skipped', 'reason' => 'redirected', 'http_status' => 307, 'location' => $login_url ];
	lc_assert( is_array( $result ) && $expected_check === ( $result['render_check'] ?? null ) && [ SEO_PROBE, $destination ] === array_column( $GLOBALS['seo_requests'], 0 ), "{$label} rechecks the destination at each redirect hop" );

	reset_seo_page( $before );
	$GLOBALS['seo_http_routes'] = [ SEO_PROBE => [ 'response' => [ 'code' => 302 ], 'headers' => [ 'location' => SEO_PROBE ] ] ];
	$result = $write();
	$expected_check = [ 'status' => 'skipped', 'reason' => 'redirected', 'http_status' => 302, 'location' => SEO_PROBE ];
	lc_assert( is_array( $result ) && $expected_check === ( $result['render_check'] ?? null ) && array_fill( 0, 4, SEO_PROBE ) === array_column( $GLOBALS['seo_requests'], 0 ), "{$label} skips a same-page loop after three redirect hops" );

	foreach ( [ null, '', 'legacy settings with a literal \\backslash' ] as $original ) {
		reset_seo_page( $original, 500 );
		$result = $write();
		lc_assert( is_wp_error( $result ) && 'render_check_failed' === $result->code && ( null !== $original ) === metadata_exists( 'post', SEO_PAGE_ID, SEO_META_KEY ) && ( $original ?? '' ) === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "{$label} restores the original meta row state for " . var_export( $original, true ) );
	}

	reset_seo_page( $before );
	$GLOBALS['seo_reject_write'] = true;
	$result = $write();
	lc_assert( is_wp_error( $result ) && [] === $GLOBALS['seo_requests'] && $before === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "{$label} returns an error without probing when WordPress rejects the write" );

	reset_seo_page( $before );
	$GLOBALS['seo_persisted_overrides'] = [ 'documentTitle' => 'Filtered title' ];
	$result = $write();
	lc_assert( is_wp_error( $result ) && 'page_settings_write_failed' === $result->code && [ 'documentTitle' ] === ( $result->data['failed_keys'] ?? null ) && [] === $GLOBALS['seo_requests'] && 'Filtered title' === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true )['documentTitle'], "{$label} returns an error naming the failed field without probing when WordPress filters a requested value" );
}

reset_seo_page( $before, 500 );
$concurrent_settings = [ 'documentTitle' => 'Concurrent title', 'footerDisabled' => true ];
$GLOBALS['seo_edit_during_request'] = $concurrent_settings;
$result = $service->update_seo_data( SEO_PAGE_ID, [ 'title' => 'Updated title' ] );
lc_assert( is_wp_error( $result ) && 'render_check_rollback_failed' === $result->code && get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ) === $concurrent_settings, 'Failed render reports a rollback conflict when a later edit replaced the settings' );

$deleting_writers = [
	'SEO writer'      => static fn() => $service->update_seo_data( SEO_PAGE_ID, [ 'robots_noindex' => false ] ),
	'Settings writer' => static fn() => $service->update_page_settings( SEO_PAGE_ID, [ 'metaRobots' => null ] ),
];
foreach ( $deleting_writers as $label => $write ) {
	reset_seo_page( [ 'metaRobots' => [ 'noindex' ] ], 500 );
	$GLOBALS['seo_keep_stale_cache']    = true;
	$GLOBALS['seo_edit_during_request'] = $concurrent_settings;
	$result = $write();
	lc_assert( is_wp_error( $result ) && str_contains( $result->message, 'changed concurrently' ) && $concurrent_settings === $GLOBALS['seo_meta'][ SEO_PAGE_ID ][ SEO_META_KEY ], "{$label} refreshes stale meta and preserves a concurrent edit after storing an empty array" );

	reset_seo_page( [ 'metaRobots' => [ 'noindex' ] ], 500 );
	$GLOBALS['seo_edit_before_rollback'] = $concurrent_settings;
	$result = $write();
	lc_assert( is_wp_error( $result ) && str_contains( $result->message, 'changed concurrently' ) && $concurrent_settings === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "{$label} preserves an edit arriving between the fresh meta read and the rollback mutation" );

	reset_seo_page( [ 'metaRobots' => [ 'noindex' ] ], 500 );
	$result = $write();
	lc_assert( is_wp_error( $result ) && 'render_check_failed' === $result->code && [ 'metaRobots' => [ 'noindex' ] ] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true ), "{$label} rolls back an empty array when it is still current" );

	reset_seo_page( [ 'metaRobots' => [ 'noindex' ] ] );
	$GLOBALS['seo_persisted_overrides'] = [ 'metaRobots' => null ];
	$result = $write();
	lc_assert( is_wp_error( $result ) && [] === $GLOBALS['seo_requests'], "{$label} verifies a deleted key is absent, including when a filter writes null" );
}

$preserves_later_write = true;
$rejects_duplicates = true;
$redirect_rechecks_fresh_render = true;
foreach ( $writers as $write ) {
	reset_seo_page( $before, 500 );
	$concurrent_edit = [ 'footerDisabled' => true ];
	$GLOBALS['seo_persisted_extras'] = $concurrent_edit;
	$result = $write();
	$current = get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true );
	$preserves_later_write = $preserves_later_write && is_wp_error( $result ) && 'render_check_rollback_failed' === $result->code
		&& 'Updated title' === $current['documentTitle'] && $concurrent_edit['footerDisabled'] === ( $current['footerDisabled'] ?? null );

	reset_seo_page( $before );
	$second_row = [ 'documentTitle' => 'Another title' ];
	$GLOBALS['seo_extra_meta_rows'] = [ $second_row ];
	$result = $write();
	$rejects_duplicates = $rejects_duplicates && is_wp_error( $result ) && 'duplicate_page_settings' === $result->code
		&& 0 === $GLOBALS['seo_meta_writes'] && [] === $GLOBALS['seo_requests']
		&& [ $before, $second_row ] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, false );

	reset_seo_page( $before );
	$canonical = 'https://example.com/page?view=full';
	$canonical_probe = $canonical . '&lcmcp_smoke=xxxxxxxx';
	$GLOBALS['seo_http_routes'] = [
		SEO_PROBE => [ 'response' => [ 'code' => 301 ], 'headers' => [ 'location' => '/page?view=full' ] ],
		$canonical => [ 'response' => [ 'code' => 200 ], 'body' => '<html>Cached page</html>' ],
		$canonical_probe => [ 'response' => [ 'code' => 500 ], 'body' => 'Server error' ],
	];
	$result = $write();
	$redirect_rechecks_fresh_render = $redirect_rechecks_fresh_render && is_wp_error( $result ) && 'render_check_failed' === $result->code
		&& [ SEO_PROBE, $canonical_probe ] === array_column( $GLOBALS['seo_requests'], 0 )
		&& $before === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true );
}
lc_assert( $preserves_later_write, 'Review 2 #3 failing probes preserve an unrelated edit made before the initial readback' );
lc_assert( $rejects_duplicates, 'Review 2 #4 both writers reject duplicate settings rows before updating any meta' );
lc_assert( $redirect_rechecks_fresh_render, 'Review 2 #5 redirect hops retain the original cache buster and see the new render failure' );

$rejects_revisions = true;
$preserves_matching_write = true;
foreach ( $writers as $label => $write ) {
	reset_seo_page( $before );
	$second_row = [ 'documentTitle' => 'Another title' ];
	$GLOBALS['seo_extra_meta_rows'] = [ $second_row ];
	$result = $write( SEO_REVISION_ID );
	$rejects_revisions = $rejects_revisions && is_wp_error( $result ) && 'invalid_post' === $result->code
		&& str_contains( $result->message, 'revision' ) && 0 === $GLOBALS['seo_meta_reads'] && 0 === $GLOBALS['seo_meta_writes']
		&& [ $before, $second_row ] === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, false );

	$matching_settings = array_replace( $before, [ 'documentTitle' => 'Updated title' ] );
	if ( 'Settings writer' === $label ) {
		$matching_settings['bodyClasses'] = 'updated';
	}
	foreach ( [ 200, 500 ] as $status ) {
		reset_seo_page( $before, $status, '<html><body>Incomplete response' );
		$GLOBALS['seo_edit_before_write'] = $matching_settings;
		$result = $write();
		$preserves_matching_write = $preserves_matching_write && is_array( $result )
			&& [ 'status' => $status, 'ok' => false ] === ( $result['render_check'] ?? null )
			&& [ SEO_PROBE ] === array_column( $GLOBALS['seo_requests'], 0 ) && 1 === $GLOBALS['seo_meta_writes']
			&& $matching_settings === get_post_meta( SEO_PAGE_ID, SEO_META_KEY, true );
	}
}
lc_assert( $rejects_revisions, 'Review 3 #3 both writers reject revisions before reading or writing post meta' );
lc_assert( $preserves_matching_write, 'Review 3 #4 both writers report failed renders and preserve identical settings saved by another request' );

lc_test_done( 'SeoImageShapeTest' );
