<?php
namespace Borshidze\ElementorStyleGuard;

use Elementor\Core\Files\CSS\Post as Post_CSS;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Css {
	public const RESPONSIVE_META = 'elementor-custom-breakpoints-files';
	public const RESPONSIVE_HISTORY = 'borshidze_elementor_style_guard_responsive_assets';

	public static function preserve_responsive_files( string $option ): void {
		if ( self::RESPONSIVE_META === $option ) {
			update_option( self::RESPONSIVE_HISTORY, self::responsive_files(), false );
		}
	}

	public static function responsive_files(): array {
		$templates = '\Elementor\Core\Breakpoints\Manager';
		if ( ! is_callable( [ $templates, 'get_stylesheet_templates_path' ] ) ) {
			return [];
		}
		$names = array_merge( array_keys( (array) get_option( self::RESPONSIVE_META, [] ) ), (array) get_option( self::RESPONSIVE_HISTORY, [] ) );
		$dir = $templates::get_stylesheet_templates_path();
		$files = [];
		foreach ( array_unique( $names ) as $name ) {
			if ( is_string( $name ) && preg_match( '/^custom-([a-z0-9-]+(?:\.min)?)$/D', $name, $match ) && is_file( $dir . $match[1] . '.css' ) ) {
				$files[] = $name;
			}
		}
		return $files;
	}

	public static function repair_responsive( string $name, bool $force ): array {
		try {
			$frontend = \Elementor\Plugin::$instance->frontend;
			if ( ! is_callable( [ $frontend, 'get_frontend_file' ] ) ) {
				return self::result( 'skipped' );
			}
			$file = $frontend->get_frontend_file( substr( $name, 7 ) . '.css' );
			if ( ! $force && self::valid_file( $file ) ) {
				return self::result( 'unchanged' );
			}
			$file->update();
			return self::valid_file( $file ) ? self::result( 'file_verified', true, true, $name . '.css' ) : self::result( 'file_missing_after_update', false, false, $name . '.css' );
		} catch ( \Throwable $error ) {
			return self::result( 'generation_failed', false, false, $name . '.css: ' . $error->getMessage() );
		}
	}
	public static function available(): bool {
		return did_action( 'elementor/loaded' ) && class_exists( Post_CSS::class );
	}

	public static function document( int $id ): bool {
		$post = $id > 0 ? get_post( $id ) : null;
		return $post && in_array( $post->post_status, [ 'publish', 'private' ], true )
			&& ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) || $id === (int) get_option( 'elementor_active_kit' ) );
	}

	public static function next_ids( int $after, int $limit ) {
		global $wpdb;
		// Advance by ID so edits or deletions cannot shift results between batches.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- The fresh ID cursor must include all Elementor post types, including hidden templates.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				WHERE p.ID > %d AND p.post_status IN ('publish','private')
				AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID
				AND m.meta_key = '_elementor_edit_mode' AND m.meta_value = 'builder')
				ORDER BY p.ID ASC LIMIT %d",
				$after,
				$limit
			)
		);
		return $wpdb->last_error ? new \WP_Error( 'esg_scan_sql' ) : array_map( 'intval', $ids );
	}

	public static function missing_output( $file ): bool {
		$status = $file->get_meta( 'status' );
		return ( 'file' === $status && ! self::valid_file( $file ) )
			|| ( 'inline' === $status && ! $file->get_meta( 'css' ) );
	}

	public static function valid_file( $file ): bool {
		$path = $file->get_path();
		clearstatcache( true, $path );
		return is_file( $path ) && is_readable( $path ) && filesize( $path ) > 0;
	}

	public static function repair( int $id, bool $force ): array {
		if ( ! self::document( $id ) ) {
			return self::result( 'skipped' );
		}
		try {
			$file = is_callable( [ Post_CSS::class, 'create' ] ) ? Post_CSS::create( $id ) : new Post_CSS( $id );
			$status = $file->get_meta( 'status' );
			$modified = (int) get_post_modified_time( 'U', true, $id );
			$generated = (int) $file->get_meta( 'time' );
			$inline = 'internal' === get_option( 'elementor_css_print_method' );
			$current = $generated > 0 && $generated >= $modified;
			if ( ! $force && $current ) {
				if ( 'empty' === $status || ( $inline && 'inline' === $status && $file->get_meta( 'css' ) ) ) {
					return self::result( 'unchanged' );
				}
				if ( ! $inline && 'file' === $status && self::valid_file( $file ) && (int) filemtime( $file->get_path() ) >= $modified ) {
					return self::result( 'unchanged' );
				}
			}
			return self::repair_file( $file );
		} catch ( \Throwable $error ) {
			return self::result( 'generation_failed', false, false, $error->getMessage() );
		}
	}

	public static function repair_file( $file ): array {
		try {
			$file->update();
			switch ( $file->get_meta( 'status' ) ) {
				case 'file':
					return self::valid_file( $file )
						? self::result( 'file_verified', true, true )
						: self::result( 'file_missing_after_update', false );
				case 'inline':
					return $file->get_meta( 'css' )
						? self::result( 'inline_verified', true, true )
						: self::result( 'inline_missing_after_update', false );
				case 'empty':
					return self::result( 'no_css_needed', true, true );
			}
			return self::result( 'unknown_css_status', false );
		} catch ( \Throwable $error ) {
			return self::result( 'generation_failed', false, false, $error->getMessage() );
		}
	}

	private static function result( string $event, bool $ok = true, bool $repaired = false, string $details = '' ): array {
		return compact( 'event', 'ok', 'repaired', 'details' );
	}
}
