<?php
namespace Borshidze\ElementorStyleGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Diagnostics {
	private const MAX_ASSETS = 12;

	public static function probe( int $id ): array {
		$result = [ 'time' => time(), 'status' => 'not_public', 'page' => '', 'cache' => [], 'assets' => [] ];
		if ( ! get_post( $id ) || ! is_post_publicly_viewable( $id ) || get_post_field( 'post_password', $id ) ) {
			return $result;
		}
		$url = get_permalink( $id );
		$result['page'] = $url ?: '';
		if ( ! $url || ! self::same_origin( $url, home_url() ) ) {
			$result['status'] = 'unsupported_page_origin';
			return $result;
		}
		$deadline = microtime( true ) + 8;
		$response = wp_safe_remote_get( $url, [ 'timeout' => 3, 'redirection' => 0, 'limit_response_size' => 512 * 1024 ] );
		if ( is_wp_error( $response ) ) {
			$result['status'] = 'page_request_failed';
			return $result;
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		foreach ( [ 'x-litespeed-cache', 'x-cache', 'x-rocket-cache', 'cf-cache-status', 'age' ] as $header ) {
			$value = wp_remote_retrieve_header( $response, $header );
			if ( is_string( $value ) && '' !== $value ) {
				$result['cache'][ $header ] = substr( $value, 0, 100 );
			}
		}
		if ( 200 !== $status || false === stripos( (string) wp_remote_retrieve_header( $response, 'content-type' ), 'text/html' ) ) {
			$result['status'] = 'page_http_' . $status;
			return $result;
		}

		$html = wp_remote_retrieve_body( $response );
		$tags = new \WP_HTML_Tag_Processor( $html );
		$links = [];
		$uploads = wp_get_upload_dir();
		$unsupported = false;
		$primary = false;
		while ( $tags->next_tag( 'LINK' ) ) {
			$rel = preg_split( '/\s+/', strtolower( (string) $tags->get_attribute( 'rel' ) ) );
			$is_style = in_array( 'stylesheet', $rel, true ) || ( in_array( 'preload', $rel, true ) && 'style' === strtolower( (string) $tags->get_attribute( 'as' ) ) );
			$href = $tags->get_attribute( 'href' );
			if ( ! $is_style || ! is_string( $href ) || '' === $href ) {
				continue;
			}
			$asset = \WP_Http::make_absolute_url( $href, $url );
			$path = (string) wp_parse_url( $asset, PHP_URL_PATH );
			if ( ! preg_match( '~/(?:elementor/(?:css|google-fonts/css)|litespeed/css|cache/(?:autoptimize|used-css|critical-css|min|wpfc-minified|wpo-minify))/~i', $path ) ) {
				continue;
			}
			$primary = $primary || (bool) preg_match( '~/elementor/css/post-' . $id . '\.css$~', $path );
			if ( ! self::same_origin( $asset, $url ) && ! self::same_origin( $asset, (string) ( $uploads['baseurl'] ?? '' ) ) ) {
				$unsupported = true;
				continue;
			}
			$links[ $asset ] = $path;
			if ( count( $links ) > self::MAX_ASSETS ) {
				break;
			}
		}
		if ( ! $links ) {
			$result['status'] = $unsupported ? 'unsupported_asset_origin' : 'no_recognized_css_links';
			return $result;
		}

		$failed = false;
		foreach ( array_slice( $links, 0, self::MAX_ASSETS, true ) as $asset => $path ) {
			$remaining = $deadline - microtime( true );
			if ( $remaining < 0.25 ) {
				break;
			}
			$css = wp_safe_remote_get( $asset, [ 'timeout' => min( 1.5, $remaining ), 'redirection' => 0, 'limit_response_size' => 2048 ] );
			$code = is_wp_error( $css ) ? 0 : (int) wp_remote_retrieve_response_code( $css );
			$type = is_wp_error( $css ) ? '' : strtolower( trim( explode( ';', (string) wp_remote_retrieve_header( $css, 'content-type' ) )[0] ) );
			$ok = 200 === $code && 'text/css' === $type && '' !== trim( wp_remote_retrieve_body( $css ) );
			$result['assets'][] = [ $path, $code, $type, $ok ];
			$failed = $failed || ! $ok;
		}
		if ( $failed ) {
			$result['status'] = 'css_http_error';
		} elseif ( $unsupported || count( $result['assets'] ) < count( $links ) || strlen( $html ) >= 512 * 1024 ) {
			$result['status'] = 'partial';
		} elseif ( ! $primary ) {
			$result['status'] = 'css_accessible_document_link_not_seen';
		} else {
			$result['status'] = 'css_accessible';
		}
		return $result;
	}

	private static function same_origin( string $one, string $two ): bool {
		$first = wp_parse_url( $one );
		$second = wp_parse_url( $two );
		if ( ! isset( $first['host'], $first['scheme'], $second['host'], $second['scheme'] ) || ( isset( $first['user'] ) || isset( $first['pass'] ) ) ) {
			return false;
		}
		$scheme = strtolower( $first['scheme'] );
		$port = 'https' === $scheme ? 443 : 80;
		return in_array( $scheme, [ 'http', 'https' ], true )
			&& $scheme === strtolower( $second['scheme'] )
			&& 0 === strcasecmp( $first['host'], $second['host'] )
			&& ( $first['port'] ?? $port ) === ( $second['port'] ?? $port );
	}

	private static function label( string $code ): string {
		$labels = [
			'activation' => __( 'Activation', 'style-guard-for-elementor' ),
			'save' => __( 'Document saved', 'style-guard-for-elementor' ),
			'visitor' => __( 'Visitor request', 'style-guard-for-elementor' ),
			'scheduled' => __( 'Scheduled check', 'style-guard-for-elementor' ),
			'manual' => __( 'Requested in dashboard', 'style-guard-for-elementor' ),
			'elementor_clear' => __( 'Elementor cleared its files', 'style-guard-for-elementor' ),
			'theme_change' => __( 'Theme switched', 'style-guard-for-elementor' ),
			'css_method' => __( 'CSS output method changed', 'style-guard-for-elementor' ),
			'kit_change' => __( 'Active kit changed', 'style-guard-for-elementor' ),
			'upgrade' => __( 'Plugin or theme updated', 'style-guard-for-elementor' ),
			'file_verified' => __( 'CSS file restored and verified locally', 'style-guard-for-elementor' ),
			'inline_verified' => __( 'Inline CSS regenerated', 'style-guard-for-elementor' ),
			'no_css_needed' => __( 'Elementor generated no CSS for this document', 'style-guard-for-elementor' ),
			'generation_failed' => __( 'CSS generation failed', 'style-guard-for-elementor' ),
			'file_missing_after_update' => __( 'Expected CSS file missing or empty after generation', 'style-guard-for-elementor' ),
			'inline_missing_after_update' => __( 'Expected inline CSS missing after generation', 'style-guard-for-elementor' ),
			'unknown_css_status' => __( 'Unrecognized Elementor CSS status', 'style-guard-for-elementor' ),
			'purge_requested' => __( 'Requested cache purge', 'style-guard-for-elementor' ),
			'no_cache_handler' => __( 'No matching cache integration active', 'style-guard-for-elementor' ),
			'purge_failed' => __( 'Cache purge failed', 'style-guard-for-elementor' ),
			'retry_limit' => __( 'Retry limit reached', 'style-guard-for-elementor' ),
			'scan_read_failed' => __( 'Could not read document list', 'style-guard-for-elementor' ),
			'scan_completed' => __( 'Document scan complete', 'style-guard-for-elementor' ),
			'scan_errors' => __( 'Document scan complete with errors', 'style-guard-for-elementor' ),
			'http' => __( 'HTTP check', 'style-guard-for-elementor' ),
			'not_public' => __( 'The selected document is no longer public.', 'style-guard-for-elementor' ),
			'unsupported_page_origin' => __( 'The selected URL uses a different site origin.', 'style-guard-for-elementor' ),
			'probe_completed' => __( 'Public URL checked', 'style-guard-for-elementor' ),
			'css_accessible' => __( 'Checked CSS URLs returned CSS', 'style-guard-for-elementor' ),
			'css_accessible_document_link_not_seen' => __( 'CSS reachable, but the document stylesheet was not in the HTML. It may be inline or optimized.', 'style-guard-for-elementor' ),
			'css_http_error' => __( 'One or more CSS URLs did not return usable CSS', 'style-guard-for-elementor' ),
			'partial' => __( 'Partial check. Some assets were not checked.', 'style-guard-for-elementor' ),
			'no_recognized_css_links' => __( 'No recognized external Elementor or optimizer CSS links in the HTML.', 'style-guard-for-elementor' ),
			'page_request_failed' => __( 'The server could not fetch the public page.', 'style-guard-for-elementor' ),
			'unsupported_asset_origin' => __( 'CSS is hosted on an unverified origin.', 'style-guard-for-elementor' ),
		];
		if ( preg_match( '/^page_http_([0-9]+)$/D', $code, $match ) ) {
			/* translators: %s: HTTP status code. */
			return sprintf( __( 'The public page returned HTTP %s.', 'style-guard-for-elementor' ), $match[1] );
		}
		return $labels[ $code ] ?? $code;
	}

	public static function render( array $state, int $next ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- This query parameter only selects an informational notice.
		$notice = sanitize_key( wp_unslash( $_GET['esg'] ?? '' ) );
		$pending = count( $state['jobs'] ) + count( $state['scan']['jobs'] ?? [] );
		$integrations = array_keys( array_filter( Cache::integrations() ) );
		?>
		<div class="wrap sg-dashboard">
			<hr class="wp-header-end">
			<header class="sg-header">
				<img src="<?php echo esc_url( plugins_url( 'assets/mark.svg', BORSHIDZE_STYLE_GUARD_FILE ) ); ?>" width="56" height="56" alt="">
				<div>
					<h1>Style Guard for Elementor</h1>
					<p><?php esc_html_e( 'CSS recovery and cache diagnostics', 'style-guard-for-elementor' ); ?></p>
				</div>
			</header>
			<?php if ( 'queued' === $notice ) : ?>
				<div class="notice notice-info"><p><?php esc_html_e( 'Request received. Refresh to see background progress.', 'style-guard-for-elementor' ); ?></p></div>
			<?php elseif ( 'invalid' === $notice ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Choose a public page ID without password protection.', 'style-guard-for-elementor' ); ?></p></div>
			<?php endif; ?>
			<p><strong><?php esc_html_e( 'Elementor CSS API', 'style-guard-for-elementor' ); ?></strong> — <?php echo Css::available() ? esc_html__( 'Available', 'style-guard-for-elementor' ) : esc_html__( 'Unavailable', 'style-guard-for-elementor' ); ?></p>
			<p><strong><?php esc_html_e( 'Cache integrations', 'style-guard-for-elementor' ); ?></strong> — <?php echo $integrations ? esc_html( implode( ', ', $integrations ) ) : esc_html__( 'None detected', 'style-guard-for-elementor' ); ?></p>
			<p><strong><?php esc_html_e( 'Pending documents in current batches', 'style-guard-for-elementor' ); ?></strong> — <?php echo esc_html( (string) $pending ); ?></p>
			<p><strong><?php esc_html_e( 'Site scan', 'style-guard-for-elementor' ); ?></strong> — <?php echo ( $state['scan'] || $state['requested'] ) ? esc_html__( 'Pending or in progress', 'style-guard-for-elementor' ) : esc_html__( 'Idle', 'style-guard-for-elementor' ); ?></p>
			<p><strong><?php esc_html_e( 'Last worker run', 'style-guard-for-elementor' ); ?></strong> — <?php echo esc_html( self::date( (int) $state['last_tick'] ) ); ?>
			&nbsp; <strong><?php esc_html_e( 'Next scheduled worker', 'style-guard-for-elementor' ); ?></strong> — <?php echo esc_html( self::date( $next ) ); ?></p>
			<?php if ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) : ?>
				<p><?php esc_html_e( 'Automatic WP-Cron is disabled. Background monitoring requires an external cron runner.', 'style-guard-for-elementor' ); ?></p>
			<?php elseif ( $next && $next < time() - 600 ) : ?>
				<p><?php esc_html_e( 'The background worker is overdue. Check your WP-Cron configuration.', 'style-guard-for-elementor' ); ?></p>
			<?php endif; ?>
			<?php if ( $state['last_scan'] ) : ?>
				<p><?php echo esc_html( sprintf(
					/* translators: 1: date and time, 2: documents checked, 3: documents regenerated, 4: errors. */
					__( 'Last scan: %1$s. Checked: %2$d. Regenerated: %3$d. Errors: %4$d.', 'style-guard-for-elementor' ), self::date( $state['last_scan'][0] ), $state['last_scan'][1], $state['last_scan'][2], $state['last_scan'][3] ) ); ?></p>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="esg_control">
				<?php wp_nonce_field( 'esg_control' ); ?>
				<button class="button button-primary" type="submit" name="task" value="check"><?php esc_html_e( 'Check and repair missing CSS', 'style-guard-for-elementor' ); ?></button>
				<button class="button" type="submit" name="task" value="rebuild"><?php esc_html_e( 'Rebuild all document CSS', 'style-guard-for-elementor' ); ?></button>
				<h2><?php esc_html_e( 'Public page check', 'style-guard-for-elementor' ); ?></h2>
				<label for="esg-post"><?php esc_html_e( 'Public page ID', 'style-guard-for-elementor' ); ?></label>
				<input id="esg-post" type="number" min="1" name="post_id" value="<?php echo esc_attr( $state['probe_id'] ?: '' ); ?>">
				<button class="button" type="submit" name="task" value="probe"><?php esc_html_e( 'Check CSS URLs', 'style-guard-for-elementor' ); ?></button>
				<p class="description"><?php esc_html_e( 'The selected page is also checked after completed site scans. The request uses no login cookies and does not measure the visual layout.', 'style-guard-for-elementor' ); ?></p>
			</form>
			<?php if ( $state['probe'] ) : ?>
				<?php $probe = $state['probe']; ?>
				<p><strong><?php echo esc_html( self::label( $probe['status'] ) ); ?></strong> — <?php echo esc_html( self::date( $probe['time'] ) ); ?></p>
				<?php if ( $probe['page'] ) : ?>
					<p><a href="<?php echo esc_url( $probe['page'] ); ?>"><?php echo esc_html( $probe['page'] ); ?></a></p>
				<?php endif; ?>
				<?php foreach ( $probe['cache'] as $name => $value ) : ?>
					<p><code><?php echo esc_html( $name . ': ' . $value ); ?></code></p>
				<?php endforeach; ?>
				<ul>
				<?php foreach ( $probe['assets'] as [ $path, $code, $mime, $ok ] ) : ?>
					<li><strong><?php echo $ok ? esc_html__( 'OK', 'style-guard-for-elementor' ) : esc_html__( 'Error', 'style-guard-for-elementor' ); ?></strong> <code><?php echo esc_html( $path ); ?></code> <?php echo esc_html( $code ? $code . ' ' . $mime : __( 'Request failed', 'style-guard-for-elementor' ) ); ?></li>
				<?php endforeach; ?>
				</ul>
			<?php endif; ?>
			<?php $settings = Cache::litespeed_settings(); ?>
			<?php if ( $settings ) : ?>
				<h2><?php esc_html_e( 'LiteSpeed CSS and cache settings', 'style-guard-for-elementor' ); ?></h2>
				<ul>
				<?php foreach ( $settings as $name => $enabled ) : ?>
					<li><?php echo esc_html( $name ); ?> — <?php echo $enabled ? esc_html__( 'Enabled', 'style-guard-for-elementor' ) : esc_html__( 'Disabled', 'style-guard-for-elementor' ); ?></li>
				<?php endforeach; ?>
				</ul>
				<p><?php esc_html_e( 'If the URLs return CSS but the page is visually broken, compare with CSS optimization disabled in LiteSpeed on a test site. Review minify, combine, asynchronous CSS and UCSS individually.', 'style-guard-for-elementor' ); ?></p>
			<?php endif; ?>
			<?php if ( in_array( 'WP Fastest Cache', $integrations, true ) ) : ?>
				<?php $element_cache = get_option( 'elementor_element_cache_ttl', get_option( 'elementor_experiment-e_element_cache' ) ); ?>
				<?php if ( 'internal' !== get_option( 'elementor_css_print_method' ) || ! in_array( $element_cache, [ 'disable', 'inactive' ], true ) ) : ?>
					<p><strong>WP Fastest Cache</strong> — <?php esc_html_e( 'WP Fastest Cache requires Internal Embedding and inactive Element Caching in Elementor. Check those settings before enabling its page cache.', 'style-guard-for-elementor' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
			<section class="sg-author" aria-labelledby="sg-author-heading">
				<h2 id="sg-author-heading"><?php esc_html_e( 'Author and support', 'style-guard-for-elementor' ); ?></h2>
				<p><strong>Ilya BORSHIDZE</strong></p>
				<ul class="sg-contact">
					<li><a href="https://t.me/borshidzee">Telegram</a></li>
					<li><a href="mailto:prototip1029@gmail.com"><?php esc_html_e( 'Email', 'style-guard-for-elementor' ); ?></a></li>
					<li><a href="https://www.instagram.com/borshidze/">Instagram</a></li>
					<li><a href="https://wa.link/1b4xfa">WhatsApp</a></li>
					<li><a href="https://profiles.wordpress.org/borshidze/"><?php esc_html_e( 'WordPress.org profile', 'style-guard-for-elementor' ); ?></a></li>
					<li><a href="https://paypal.me/BORSHIDZE"><?php esc_html_e( 'Support development via PayPal', 'style-guard-for-elementor' ); ?></a></li>
				</ul>
			</section>
			<h2><?php esc_html_e( 'Recent activity', 'style-guard-for-elementor' ); ?></h2>
			<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'Time', 'style-guard-for-elementor' ); ?></th><th><?php esc_html_e( 'Document', 'style-guard-for-elementor' ); ?></th><th><?php esc_html_e( 'Trigger', 'style-guard-for-elementor' ); ?></th><th><?php esc_html_e( 'Result', 'style-guard-for-elementor' ); ?></th><th><?php esc_html_e( 'Details', 'style-guard-for-elementor' ); ?></th></tr></thead><tbody>
			<?php foreach ( $state['log'] as [ $time, $event, $id, $reason, $details ] ) : ?>
				<tr><td><?php echo esc_html( self::date( $time ) ); ?></td><td><?php echo esc_html( $id ?: '—' ); ?></td><td><?php echo esc_html( self::label( $reason ) ); ?></td><td><?php echo esc_html( self::label( $event ) ); ?></td><td><?php echo esc_html( self::label( $details ) ); ?></td></tr>
			<?php endforeach; ?>
			</tbody></table>
		</div>
		<?php
	}

	private static function date( int $timestamp ): string {
		return $timestamp ? wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) : '—';
	}
}
