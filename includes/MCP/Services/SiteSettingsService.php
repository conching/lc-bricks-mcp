<?php
/**
 * Allowlisted WordPress site settings and launch operations.
 *
 * @package LCBricksMCP
 * @license GPL-2.0-or-later
 */

declare(strict_types=1);

namespace LCBricksMCP\MCP\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** WordPress operations used by the capability-gated wordpress tool. */
final class SiteSettingsService {

	private const WRITABLE_OPTIONS = [
		'permalink_structure',
		'blogdescription',
		'blog_public',
		'default_comment_status',
		'default_ping_status',
	];

	private const READ_ONLY_OPTIONS = [ 'admin_email', 'blogname', 'home', 'siteurl' ];

	private const DISCUSSION_STATUSES = [ 'open', 'closed' ];

	/** Read a subset of the site options, or the whole allowlist. */
	public function get_options( array $args ): array|\WP_Error {
		$allowed = array_merge( self::WRITABLE_OPTIONS, self::READ_ONLY_OPTIONS );
		$keys    = $args['keys'] ?? $allowed;
		foreach ( $keys as $key ) {
			if ( ! in_array( $key, $allowed, true ) ) {
				return new \WP_Error(
					'option_not_readable',
					sprintf(
						/* translators: 1: option name, 2: list of readable options */
						__( 'Option "%1$s" is not readable. Allowed keys: %2$s.', 'lc-bricks-mcp' ),
						$key,
						implode( ', ', $allowed )
					)
				);
			}
		}

		$options = [];
		foreach ( $keys as $key ) {
			$options[ $key ] = get_option( $key );
		}

		return [ 'options' => $options ];
	}

	/** Validate the whole request before applying individual option writes. */
	public function update_options( array $args ): array|\WP_Error {
		$options = $args['options'] ?? [];
		if ( empty( $options ) ) {
			return new \WP_Error( 'missing_options', __( 'Provide at least one option to update.', 'lc-bricks-mcp' ) );
		}

		foreach ( $options as $key => $value ) {
			if ( ! in_array( $key, self::WRITABLE_OPTIONS, true ) ) {
				return new \WP_Error(
					'option_not_writable',
					sprintf(
						/* translators: 1: option name, 2: list of writable options */
						__( 'Option "%1$s" is not writable. Allowed keys: %2$s.', 'lc-bricks-mcp' ),
						$key,
						implode( ', ', self::WRITABLE_OPTIONS )
					)
				);
			}
			$valid = match ( $key ) {
				'permalink_structure' => is_string( $value ) && $this->is_valid_permalink_structure( $value ),
				'blogdescription' => is_string( $value ),
				'blog_public' => in_array( $value, [ 0, 1, '0', '1' ], true ),
				default => in_array( $value, self::DISCUSSION_STATUSES, true ),
			};
			if ( ! $valid ) {
				if ( 'permalink_structure' === $key ) {
					return new \WP_Error( 'invalid_option_value', __( 'Invalid permalink_structure. Use an empty string for plain permalinks or provide a path starting with / without a query or fragment. Use registered rewrite tags and include %postname% or %post_id%.', 'lc-bricks-mcp' ) );
				}
				return new \WP_Error(
					'invalid_option_value',
					sprintf(
						/* translators: %s: option name */
						__( 'Invalid value for option "%s". See the update_options schema for accepted values.', 'lc-bricks-mcp' ),
						$key
					)
				);
			}
			if ( 'blog_public' === $key && true !== ( $args['confirm'] ?? false ) ) {
				return new \WP_Error( 'confirmation_required', __( 'Updating blog_public requires confirm: true.', 'lc-bricks-mcp' ) );
			}
		}

		global $wp_rewrite;
		$updated = [];
		foreach ( $options as $key => $value ) {
			$previous = get_option( $key );
			if ( 'permalink_structure' === $key ) {
				$wp_rewrite->set_permalink_structure( $value );
				$current = get_option( $key );
				// WordPress can normalize the structure before storing it.
				$saved   = $current !== $previous || $current === $value || $current === sanitize_option( $key, $value );
				if ( $saved ) {
					flush_rewrite_rules( true );
				}
			} else {
				if ( 'blogdescription' === $key ) {
					$value = sanitize_text_field( $value );
				}
				$saved   = update_option( $key, $value );
				$current = get_option( $key );
				// WordPress returns false for unchanged options and may return strings for stored numbers.
				$saved = $saved || (string) $current === (string) $value || (string) $current === (string) sanitize_option( $key, $value );
			}

			if ( ! $saved ) {
				return new \WP_Error(
					'option_update_failed',
					sprintf(
						/* translators: %s: option name */
						__( 'WordPress could not save option "%s". Check current values before retrying.', 'lc-bricks-mcp' ),
						$key
					),
					[ 'completed_writes' => count( $updated ) ]
				);
			}

			$result = [ 'key' => $key, 'previous' => $previous, 'current' => $current ];
			if ( 'permalink_structure' === $key ) {
				$result['note'] = __( 'Old URLs need their own redirect rules.', 'lc-bricks-mcp' );
			}
			$updated[] = $result;
		}

		return [ 'updated' => $updated ];
	}

	private function is_valid_permalink_structure( string $value ): bool {
		if ( '' === $value ) {
			return true;
		}
		if ( ! str_starts_with( $value, '/' ) || preg_match( '/[?#[:cntrl:]]/', $value ) ) {
			return false;
		}

		global $wp_rewrite;
		preg_match_all( '/%[^%]+%/', $value, $matches );
		$tags = $matches[0];
		return ( in_array( '%postname%', $tags, true ) || in_array( '%post_id%', $tags, true ) )
			&& [] === array_diff( $tags, $wp_rewrite->rewritecode );
	}

	/** Preview or apply discussion status changes for a bounded set of posts. */
	public function set_comment_status( array $args ): array|\WP_Error {
		$requested = array_filter(
			[ 'comment_status' => $args['comment_status'] ?? null, 'ping_status' => $args['ping_status'] ?? null ],
			static fn( $value ) => null !== $value
		);
		if ( empty( $requested ) ) {
			return new \WP_Error( 'missing_comment_status', __( 'Provide comment_status, ping_status, or both.', 'lc-bricks-mcp' ) );
		}
		foreach ( $requested as $value ) {
			if ( ! in_array( $value, self::DISCUSSION_STATUSES, true ) ) {
				return new \WP_Error( 'invalid_comment_status', __( 'comment_status and ping_status must be open or closed.', 'lc-bricks-mcp' ) );
			}
		}

		$post_type = $args['post_type'] ?? 'post';
		if ( ! post_type_exists( $post_type ) ) {
			return new \WP_Error( 'invalid_post_type', __( 'Provide a registered post_type.', 'lc-bricks-mcp' ) );
		}

		$dry_run = false !== ( $args['dry_run'] ?? true );
		$limit   = max( 1, min( 500, (int) ( $args['limit'] ?? 200 ) ) );
		$ids            = $args['ids'] ?? null;
		$published_only = null === $ids;
		if ( $published_only ) {
			$ids = get_posts( [
				'post_type'      => $post_type,
				'post_status'    => 'publish',
				'posts_per_page' => $limit,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			] );
		}
		$ids    = array_slice( array_unique( array_map( 'intval', $ids ) ), 0, $limit );
		$result = [ 'changed' => 0, 'unchanged' => 0, 'skipped' => 0, 'ids' => array_slice( $ids, 0, 20 ), 'dry_run' => $dry_run ];
		global $wpdb;
		foreach ( $ids as $id ) {
			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post || $post_type !== $post->post_type || ( $published_only && 'publish' !== $post->post_status ) || ! current_user_can( 'edit_post', $id ) ) {
				++$result['skipped'];
				continue;
			}
			if ( [] === array_diff_assoc( $requested, (array) $post ) ) {
				++$result['unchanged'];
				continue;
			}
			if ( ! $dry_run ) {
				// Write only the discussion columns so the post body bypasses save filters.
				$saved = $wpdb->update( $wpdb->posts, $requested, [ 'ID' => $id ] );
				if ( false === $saved ) {
					++$result['skipped'];
					continue;
				}
				if ( 0 === $saved ) {
					// Refresh the post lookup to distinguish a deletion from a no-op.
					wp_cache_delete( $id, 'posts' );
					++$result[ get_post( $id ) ? 'unchanged' : 'skipped' ];
					continue;
				}
				clean_post_cache( $id );
				do_action( 'lc_bricks_mcp_discussion_updated', $id );
			}
			++$result['changed'];
		}

		if ( ! $dry_run && $result['changed'] > 0 ) {
			$result['note'] = __( 'Purge the page cache for the updated posts.', 'lc-bricks-mcp' );
		}

		return $result;
	}

	/** List installed themes with the current stylesheet marked active. */
	public function get_themes(): array {
		$active = get_stylesheet();
		$themes = [];
		foreach ( wp_get_themes() as $stylesheet => $theme ) {
			$template = $theme->get_template();
			$is_child = $stylesheet !== $template;
			$themes[] = [
				'stylesheet' => $stylesheet,
				'name'       => $theme->get( 'Name' ),
				'version'    => $theme->get( 'Version' ),
				'parent'     => $is_child ? $template : null,
				'is_active'  => $stylesheet === $active,
				'is_child'   => $is_child,
			];
		}

		return $themes;
	}
}
