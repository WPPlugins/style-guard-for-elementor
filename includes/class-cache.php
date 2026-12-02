<?php
namespace Borshidze\ElementorStyleGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Cache {
	public static function integrations(): array {
		return [
			'LiteSpeed Cache' => false !== has_action( 'litespeed_purge_post' ) || defined( 'LSCWP_V' ),
			'WP-Optimize' => (bool) self::wp_optimize_page_cache(),
			'WP Fastest Cache' => function_exists( 'wpfc_clear_post_cache_by_id' ),
			'WP Rocket' => function_exists( 'rocket_clean_domain' ),
			'W3 Total Cache' => function_exists( 'w3tc_flush_posts' ),
			'Autoptimize' => is_callable( [ '\autoptimizeCache', 'clearall' ] ),
			'SiteGround Speed Optimizer' => false !== has_action( 'sg_cachepress_purge_cache' ),
		];
	}

	private static function wp_optimize_page_cache() {
		if ( ! function_exists( 'WP_Optimize' ) || ! defined( 'WPO_PLUGIN_MAIN_PATH' ) ) {
			return null;
		}
		$plugin = WP_Optimize();
		$cache = is_callable( [ $plugin, 'get_page_cache' ] ) ? $plugin->get_page_cache() : null;
		return $cache && is_callable( [ $cache, 'is_enabled' ] ) && $cache->is_enabled() ? $cache : null;
	}

	public static function litespeed_settings(): array {
		if ( ! defined( 'LSCWP_V' ) ) {
			return [];
		}
		$settings = [];
		foreach ( [
			'cache' => __( 'Page cache', 'style-guard-for-elementor' ),
			'optm-css_min' => __( 'CSS minification', 'style-guard-for-elementor' ),
			'optm-css_comb' => __( 'CSS combination', 'style-guard-for-elementor' ),
			'optm-css_async' => __( 'Async CSS', 'style-guard-for-elementor' ),
			'optm-ucss' => __( 'Generate UCSS', 'style-guard-for-elementor' ),
		] as $key => $label ) {
			$settings[ $label ] = (bool) get_option( 'litespeed.conf.' . $key, false );
		}
		return $settings;
	}

	public static function defer_elementor_clear_purge(): void {
		// LiteSpeed itself purges on this Elementor event. Keep its editor compatibility hooks.
		$hook = 'elementor/core/files/clear_cache';
		$callback = 'LiteSpeed\Thirdparty\Elementor::regenerate_litespeed_cache';
		$priority = has_action( $hook, $callback );
		if ( false !== $priority ) {
			remove_action( $hook, $callback, $priority );
		}
	}

	public static function purge( int $id ): array {
		$global = 0 === $id || 'elementor_library' === get_post_type( $id ) || $id === (int) get_option( 'elementor_active_kit' );
		$callbacks = [];
		$ls_hook = $global ? 'litespeed_purge_all' : 'litespeed_purge_post';
		if ( false !== has_action( $ls_hook ) ) {
			$callbacks['LiteSpeed Cache'] = static function () use ( $id, $global ) {
				return self::purge_litespeed( $global ? 0 : $id );
			};
		}
		$rocket = $global ? 'rocket_clean_domain' : 'rocket_clean_post';
		if ( function_exists( $rocket ) ) {
			$callbacks['WP Rocket'] = $rocket;
		}
		if ( $global && function_exists( 'w3tc_flush_posts' ) ) {
			$callbacks['W3 Total Cache'] = static function () {
				// W3TC flush-all calls Elementor's file manager and deletes the new CSS.
				if ( function_exists( 'w3tc_minify_flush' ) ) {
					w3tc_minify_flush();
				}
				w3tc_flush_posts();
			};
		} elseif ( ! $global && function_exists( 'w3tc_flush_post' ) ) {
			$callbacks['W3 Total Cache'] = static function ( int $post_id ) {
				w3tc_flush_post( $post_id, true );
			};
		}
		$wpo = self::wp_optimize_page_cache();
		if ( $wpo && $global && is_callable( [ $wpo, 'purge' ] ) ) {
			$callbacks['WP-Optimize'] = [ $wpo, 'purge' ];
		} elseif ( $wpo && ! $global && is_callable( [ $wpo, 'delete_single_post_cache' ] ) ) {
			$callbacks['WP-Optimize'] = [ $wpo, 'delete_single_post_cache' ];
		}
		if ( $global && function_exists( 'wpfc_clear_all_cache' ) ) {
			$callbacks['WP Fastest Cache'] = static function () {
				$result = wpfc_clear_all_cache( true );
				return ! is_array( $result ) || ! empty( $result['success'] );
			};
		} elseif ( ! $global && function_exists( 'wpfc_clear_post_cache_by_id' ) ) {
			$callbacks['WP Fastest Cache'] = 'wpfc_clear_post_cache_by_id';
		}
		if ( $global && is_callable( [ '\autoptimizeCache', 'clearall' ] ) ) {
			$callbacks['Autoptimize'] = [ '\autoptimizeCache', 'clearall' ];
		}
		if ( $global && false !== has_action( 'sg_cachepress_purge_cache' ) ) {
			$callbacks['SiteGround Speed Optimizer'] = static function () {
				// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- SiteGround's cache API.
				do_action( 'sg_cachepress_purge_cache' );
			};
		}

		$errors = [];
		foreach ( $callbacks as $name => $callback ) {
			try {
				$result = $global ? $callback() : $callback( $id );
				if ( false === $result || is_wp_error( $result ) ) {
					$errors[] = $name . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' );
				}
			} catch ( \Throwable $error ) {
				$errors[] = $name . ': ' . $error->getMessage();
			}
		}
		return [
			'ok' => ! $errors,
			'event' => $errors ? 'purge_failed' : ( $callbacks ? 'purge_requested' : 'no_cache_handler' ),
			'details' => implode( ', ', $errors ?: array_keys( $callbacks ) ),
		];
	}

	private static function purge_litespeed( int $id ) {
		if ( defined( 'LSCWP_V' ) && ( wp_doing_cron() || headers_sent() || defined( 'LITESPEED_DID_send_headers' ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) ) {
			// A cached page cannot drain LiteSpeed's deferred queue. Submit the purge in a fresh HTTP response.
			$token = wp_generate_password( 48, false, false );
			$key = 'esg_ls_' . hash( 'sha256', $token );
			if ( ! set_transient( $key, $id + 1, 45 ) ) {
				return new \WP_Error( 'esg_litespeed_token', __( 'Could not create a LiteSpeed purge token.', 'style-guard-for-elementor' ) );
			}
			try {
				$response = wp_safe_remote_post(
					admin_url( 'admin-post.php' ),
					[ 'timeout' => 4, 'redirection' => 0, 'body' => [ 'action' => 'esg_litespeed_purge', 'token' => $token ] ]
				);
				if ( is_wp_error( $response ) ) {
					return $response;
				}
				if ( 204 !== wp_remote_retrieve_response_code( $response ) ) {
					return new \WP_Error( 'esg_litespeed_loopback', __( 'LiteSpeed purge loopback did not complete.', 'style-guard-for-elementor' ) );
				}
				return true;
			} finally {
				delete_transient( $key );
			}
		}
		return self::dispatch_litespeed( $id );
	}

	private static function dispatch_litespeed( int $id ): bool {
		$hook = $id ? 'litespeed_purge_post' : 'litespeed_purge_all';
		if ( false === has_action( $hook ) ) {
			return false;
		}
		if ( $id ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Dispatch the LiteSpeed page purge hook selected above.
			do_action( $hook, $id );
		} else {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.DynamicHooknameFound -- Dispatch the LiteSpeed global purge hook selected above.
			do_action( $hook );
		}
		return true;
	}

	public static function serve_litespeed_purge(): void {
		// The WordPress-to-WordPress request uses a short-lived bearer token, consumed below.
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Public loopback cannot use an authenticated session nonce.
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] )
			? sanitize_text_field( wp_unslash( $_POST['token'] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		if ( ! preg_match( '/^[a-zA-Z0-9]{48}$/D', $token ) ) {
			status_header( 403 );
			exit;
		}
		$key = 'esg_ls_' . hash( 'sha256', $token );
		$target = (int) get_transient( $key );
		if ( ! $target || ! delete_transient( $key ) ) {
			status_header( 403 );
			exit;
		}
		status_header( self::dispatch_litespeed( $target - 1 ) ? 204 : 503 );
		exit;
	}

	public static function do_not_cache(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Cache plugins recognize this shared constant.
			define( 'DONOTCACHEPAGE', true );
		}
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed's no-cache API.
		do_action( 'litespeed_control_set_nocache', 'Elementor CSS could not be restored' );
	}
}
