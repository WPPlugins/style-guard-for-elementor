<?php
namespace Borshidze\ElementorStyleGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Plugin {
	private const PREFIX = 'borshidze_elementor_style_guard_';
	private const STATE = self::PREFIX . 'state';
	private const HEALTH = self::PREFIX . 'health_check';
	private const WORK = self::PREFIX . 'work';
	private const WAKE = self::PREFIX . 'wake';
	private const REQUEST = self::PREFIX . 'request';
	private const BATCH = 20;
	private const MAX_ATTEMPTS = 3;
	private const CAPABILITY = 'manage_options';

	private array $saved_posts = [];
	private array $front_checked = [];
	private bool $purging = false;
	private bool $locked = false;

	public function __construct() {
		add_filter( 'cron_schedules', [ $this, 'cron_schedules' ] );
		add_action( 'init', [ $this, 'ensure_schedule' ] );
		add_action( 'elementor/editor/after_save', [ $this, 'remember_save' ], 999 );
		add_action( 'save_post_elementor_library', [ $this, 'remember_save' ], 999 );
		add_action( 'delete_option', [ Css::class, 'preserve_responsive_files' ] );
		add_action( 'shutdown', [ $this, 'repair_saved' ], 50 );
		add_action( 'elementor/css-file/before_enqueue', [ $this, 'repair_before_enqueue' ] );
		add_action( 'elementor/core/files/clear_cache', [ $this, 'after_clear' ], 1 );
		add_action( 'upgrader_process_complete', [ $this, 'after_upgrade' ], 10, 2 );
		add_action( 'switch_theme', [ $this, 'after_theme_change' ] );
		add_action( 'update_option_elementor_css_print_method', [ $this, 'after_method_change' ], 10, 0 );
		add_action( 'update_option_elementor_active_kit', [ $this, 'after_kit_change' ], 10, 0 );
		add_action( self::HEALTH, [ $this, 'health_check' ] );
		add_action( self::WORK, [ $this, 'work' ] );
		add_action( self::WAKE, [ $this, 'work' ] );
		add_action( self::REQUEST, [ $this, 'request' ], 10, 4 );
		add_action( 'admin_post_esg_control', [ $this, 'admin_action' ] );
		add_action( 'admin_post_nopriv_esg_litespeed_purge', [ Cache::class, 'serve_litespeed_purge' ] );
		add_action( 'admin_notices', [ $this, 'dependency_notice' ] );
	}

	public function activate(): void {
		$this->ensure_schedule();
		$this->request( 'check', 0, 'activation' );
	}

	public function deactivate(): void {
		foreach ( [ self::HEALTH, self::WORK, self::WAKE, self::REQUEST, self::PREFIX . 'full_rebuild', self::PREFIX . 'process_queue' ] as $hook ) {
			wp_unschedule_hook( $hook );
		}
		// Keep the diagnostic history and selected page when temporarily deactivated.
		delete_option( self::PREFIX . 'queue' );
	}

	public function cron_schedules( array $schedules ): array {
		$schedules[ self::WORK ] = [ 'interval' => 300, 'display' => __( 'Every five minutes (Style Guard)', 'style-guard-for-elementor' ) ];
		return $schedules;
	}


	public function ensure_schedule(): void {
		if ( ! wp_next_scheduled( self::HEALTH ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'twicedaily', self::HEALTH );
		}
		if ( ! wp_next_scheduled( self::WORK ) && wp_schedule_event( time() + 300, self::WORK, self::WORK ) ) {
			wp_unschedule_hook( self::PREFIX . 'full_rebuild' );
			wp_unschedule_hook( self::PREFIX . 'process_queue' );
			delete_option( self::PREFIX . 'queue' );
			$this->request( 'check', 0, 'activation' );
		}
	}

	private function wake( int $delay = 1 ): void {
		if ( ! wp_next_scheduled( self::WAKE ) ) {
			wp_schedule_single_event( time() + $delay, self::WAKE );
		}
	}

	private function lock_name(): string {
		global $wpdb;
		return 'esg_' . substr( hash( 'sha256', DB_NAME . ':' . $wpdb->options ), 0, 48 );
	}

	private function lock(): bool {
		global $wpdb;
		if ( $this->locked ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Database advisory locks operate on this connection and cannot be cached.
		$this->locked = '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $this->lock_name() ) );
		return $this->locked;
	}

	private function unlock(): void {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the advisory lock on this database connection.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $this->lock_name() ) );
		$this->locked = false;
	}

	private function state(): array {
		return array_merge(
			[ 'jobs' => [], 'requested' => [], 'scan' => [], 'log' => [], 'last_tick' => 0, 'last_scan' => [], 'probe_id' => 0, 'probe_pending' => false, 'probe' => [] ],
			(array) get_option( self::STATE, [] )
		);
	}

	private function locked_state(): array {
		wp_cache_delete( self::STATE, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return $this->state();
	}

	private function persist( array $state ): void {
		update_option( self::STATE, $state, false );
	}

	private function log( array &$state, string $event, int $id, string $reason, string $details = '' ): void {
		array_unshift( $state['log'], [ time(), $event, $id, $reason, substr( $details, 0, 300 ) ] );
		$state['log'] = array_slice( $state['log'], 0, 40 );
	}

	public function remember_save( int $id ): void {
		if ( ! wp_is_post_revision( $id ) && ! wp_is_post_autosave( $id ) ) {
			$this->saved_posts[ $id ] = true;
		}
	}

	public function repair_saved(): void {
		$ids = array_keys( $this->saved_posts );
		$this->saved_posts = [];
		foreach ( $ids as $id ) {
			if ( Css::document( $id ) ) {
				$this->request( 'post', $id, 'save' );
			}
		}
		if ( $ids && Css::available() ) {
			$this->work( true );
		}
	}

	public function health_check(): void {
		$this->request( 'check', 0, 'scheduled' );
	}

	public function after_clear(): void {
		if ( ! $this->purging && $this->request( 'rebuild', 0, 'elementor_clear' ) ) {
			Cache::defer_elementor_clear_purge();
		}
	}

	public function after_theme_change(): void {
		$this->request( 'rebuild', 0, 'theme_change' );
	}

	public function after_method_change(): void {
		$this->request( 'rebuild', 0, 'css_method' );
	}

	public function after_kit_change(): void {
		$this->request( 'rebuild', 0, 'kit_change' );
	}

	public function after_upgrade( $upgrader, array $options ): void {
		if ( 'update' !== ( $options['action'] ?? '' ) ) {
			return;
		}
		$plugins = $options['plugins'] ?? [ $options['plugin'] ?? '' ];
		if ( 'theme' === ( $options['type'] ?? '' ) || array_intersect( (array) $plugins, [ 'elementor/elementor.php', 'elementor-pro/elementor-pro.php' ] ) ) {
			$this->request( 'rebuild', 0, 'upgrade' );
		}
	}

	public function request( string $kind, int $id, string $reason, string $token = '' ): bool {
		if ( ! $this->lock() ) {
			// Unique arguments preserve distinct saves when an earlier job is running.
			return (bool) wp_schedule_single_event( time() + 5, self::REQUEST, [ $kind, $id, $reason, $token ?: wp_generate_uuid4() ] );
		}
		try {
			$state = $this->locked_state();
			if ( 'post' === $kind ) {
				$state['jobs'][ $id ] = $this->job( $reason );
			} elseif ( 'probe' === $kind ) {
				$state['probe_id'] = $id;
				$state['probe_pending'] = true;
			} elseif ( 'rebuild' === $kind || ! $state['requested'] ) {
				$state['requested'] = [ 'mode' => $kind, 'reason' => $reason ];
			}
			$this->persist( $state );
			$this->wake();
			return true;
		} finally {
			$this->unlock();
		}
	}

	private function job( string $reason, bool $force = true ): array {
		return [ 'reason' => $reason, 'force' => $force, 'attempts' => 0, 'due' => 0 ];
	}

	public function work( bool $saved_only = false ): void {
		if ( ! Css::available() || ! $this->lock() ) {
			return;
		}
		try {
			$state = $this->locked_state();
			$deadline = microtime( true ) + ( $saved_only ? 2 : 8 );
			$budget = $saved_only ? 3 : self::BATCH;

			if ( ! $saved_only ) {
				$state['last_tick'] = time();
				$this->persist( $state );
			}

			foreach ( array_keys( $state['jobs'] ) as $id ) {
				if ( $budget <= 0 || microtime( true ) >= $deadline ) {
					break;
				}
				if ( $state['jobs'][ $id ]['due'] <= time() ) {
					--$budget;
					$this->run_job( $state, (int) $id, false );
				}
			}
			if ( ! $saved_only && $budget > 0 && microtime( true ) < $deadline ) {
				$this->scan( $state, $budget, $deadline );
			}
			if ( ! $saved_only && $state['probe_pending'] && microtime( true ) < $deadline ) {
				$state['probe'] = Diagnostics::probe( (int) $state['probe_id'] );
				$state['probe_pending'] = false;
				$this->log( $state, 'probe_completed', (int) $state['probe_id'], 'http', $state['probe']['status'] );
			}
			$this->persist( $state );
			if ( $state['jobs'] || $state['requested'] || $state['scan'] || $state['probe_pending'] ) {
				$this->wake( 10 );
			}
		} finally {
			$this->unlock();
		}
	}

	private function scan( array &$state, int $budget, float $deadline ): void {
		if ( ! $state['scan'] && $state['requested'] ) {
			$state['scan'] = $state['requested'] + [ 'cursor' => 0, 'jobs' => [], 'done' => false, 'repaired' => 0, 'failed' => 0, 'checked' => 0, 'purge_attempts' => 0 ];
			$state['requested'] = [];
			$state['scan']['responsive'] = [];
			$state['scan']['responsive_repaired'] = false;
			foreach ( Css::responsive_files() as $name ) {
				$state['scan']['responsive'][ $name ] = $this->job( $state['scan']['reason'], 'rebuild' === $state['scan']['mode'] );
			}
			// Global styles and the chosen page go first after a clear.
			$kit = (int) get_option( 'elementor_active_kit' );
			$state['scan']['priority'] = array_unique( array_filter( [ $kit, (int) $state['probe_id'] ] ) );
			foreach ( $state['scan']['priority'] as $id ) {
				$state['scan']['jobs'][ $id ] = $this->job( $state['scan']['reason'], 'rebuild' === $state['scan']['mode'] );
			}
			$this->persist( $state );
		}
		if ( ! $state['scan'] ) {
			return;
		}
		$scan = &$state['scan'];
		foreach ( array_keys( $scan['responsive'] ?? [] ) as $name ) {
			if ( $budget <= 0 || microtime( true ) >= $deadline ) {
				return;
			}
			$job = &$scan['responsive'][ $name ];
			if ( $job['due'] > time() ) {
				unset( $job );
				continue;
			}
			--$budget;
			++$job['attempts'];
			$job['due'] = time() + 30 * $job['attempts'];
			$this->persist( $state );
			$result = $job['attempts'] <= self::MAX_ATTEMPTS
				? Css::repair_responsive( $name, $job['force'] )
				: [ 'ok' => false, 'repaired' => false, 'event' => 'retry_limit', 'details' => $name . '.css' ];
			$scan['responsive_repaired'] = $scan['responsive_repaired'] || $result['repaired'];
			if ( 'unchanged' !== $result['event'] ) {
				$this->log( $state, $result['event'], 0, $scan['reason'], $result['details'] );
			}
			if ( $result['ok'] || $job['attempts'] >= self::MAX_ATTEMPTS ) {
				$scan['failed'] += (int) ! $result['ok'];
				unset( $scan['responsive'][ $name ] );
			}
			unset( $job );
			$this->persist( $state );
		}
		if ( ! $scan['jobs'] && ! $scan['done'] ) {
			$ids = Css::next_ids( $scan['cursor'], self::BATCH );
			if ( is_wp_error( $ids ) ) {
				$this->log( $state, 'scan_read_failed', 0, $scan['reason'] );
				return;
			}
			$scan['done'] = count( $ids ) < self::BATCH;
			foreach ( $ids as $id ) {
				$scan['cursor'] = $id;
				if ( ! in_array( $id, $scan['priority'] ?? [], true ) ) {
					$scan['jobs'][ $id ] = $this->job( $scan['reason'], 'rebuild' === $scan['mode'] );
				}
			}
			$this->persist( $state );
		}
		foreach ( array_keys( $scan['jobs'] ) as $id ) {
			if ( $budget <= 0 || microtime( true ) >= $deadline ) {
				break;
			}
			if ( $scan['jobs'][ $id ]['due'] <= time() ) {
				--$budget;
				$this->run_job( $state, (int) $id, true );
			}
		}
		if ( ! $scan['done'] || $scan['jobs'] || ! empty( $scan['responsive'] ) ) {
			return;
		}
		if ( ! $scan['failed'] && ( ! empty( $scan['responsive_repaired'] ) || ( 'rebuild' === $scan['mode'] && $scan['repaired'] ) ) ) {
			++$scan['purge_attempts'];
			$this->persist( $state );
			$result = $scan['purge_attempts'] <= self::MAX_ATTEMPTS
				? $this->purge( 0 )
				: [ 'ok' => false, 'event' => 'retry_limit', 'details' => '' ];
			$this->log( $state, $result['event'], 0, $scan['reason'], $result['details'] );
			if ( ! $result['ok'] && $scan['purge_attempts'] < self::MAX_ATTEMPTS ) {
				return;
			}
			$scan['failed'] += (int) ! $result['ok'];
		}
		$state['last_scan'] = [ time(), $scan['checked'], $scan['repaired'], $scan['failed'] ];
		$this->log( $state, $scan['failed'] ? 'scan_errors' : 'scan_completed', 0, $scan['reason'] );
		$state['scan'] = [];
		if ( $state['probe_id'] ) {
			$state['probe_pending'] = true;
		}
	}

	private function run_job( array &$state, int $id, bool $scan ): void {
		$jobs = &$state['jobs'];
		if ( $scan ) {
			$jobs = &$state['scan']['jobs'];
		}
		$job = &$jobs[ $id ];
		$result = [ 'ok' => false, 'event' => 'retry_limit', 'details' => '' ];
		if ( $job['attempts'] < self::MAX_ATTEMPTS ) {
			++$job['attempts'];
			$job['due'] = time() + 30 * $job['attempts'];
			$this->persist( $state );
			if ( ! empty( $job['purge_pending'] ) ) {
				$result = $this->purge( $id );
			} else {
				$result = Css::repair( $id, $job['force'] );
				if ( $result['repaired'] ) {
					if ( $scan ) {
						++$state['scan']['repaired'];
					}
					if ( ! $scan || 'check' === $state['scan']['mode'] ) {
						$this->log( $state, $result['event'], $id, $job['reason'] );
						$job['purge_pending'] = true;
						$this->persist( $state );
						$result = $this->purge( $id );
					}
				}
			}
		}
		if ( 'unchanged' !== $result['event'] && 'skipped' !== $result['event'] ) {
			$this->log( $state, $result['event'], $id, $job['reason'], $result['details'] );
		}
		if ( $result['ok'] || $job['attempts'] >= self::MAX_ATTEMPTS ) {
			if ( $scan ) {
				++$state['scan']['checked'];
				$state['scan']['failed'] += (int) ! $result['ok'];
			}
			unset( $jobs[ $id ] );
		}
		$this->persist( $state );
	}

	private function purge( int $id ): array {
		$this->purging = true;
		try {
			return Cache::purge( $id );
		} finally {
			$this->purging = false;
		}
	}

	public function repair_before_enqueue( $file ): void {
		if ( $this->purging || is_admin() || is_user_logged_in() || ! $file instanceof \Elementor\Core\Files\CSS\Post || count( $this->front_checked ) >= 10 ) {
			return;
		}
		$id = (int) $file->get_post_id();
		if ( isset( $this->front_checked[ $id ] ) || ! Css::missing_output( $file ) ) {
			return;
		}
		$this->front_checked[ $id ] = true;
		if ( $this->lock() ) {
			try {
				$state = $this->locked_state();
				$result = Css::repair_file( $file );
				$this->log( $state, $result['event'], $id, 'visitor', $result['details'] );
				$state['jobs'][ $id ] = $this->job( 'visitor', false );
				if ( $result['repaired'] ) {
					$state['jobs'][ $id ]['purge_pending'] = true;
				}
				$this->persist( $state );
				$this->wake();
			} finally {
				$this->unlock();
			}
		}
		if ( Css::missing_output( $file ) ) {
			Cache::do_not_cache();
		}
	}


	public function dependency_notice(): void {
		if ( current_user_can( self::CAPABILITY ) && ! Css::available() ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'Style Guard for Elementor requires an active version of Elementor with a supported CSS API.', 'style-guard-for-elementor' ) . '</p></div>';
		}
	}

	public function admin_action(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Access denied.', 'style-guard-for-elementor' ), '', [ 'response' => 403 ] );
		}
		check_admin_referer( 'esg_control' );
		$task = sanitize_key( wp_unslash( $_POST['task'] ?? '' ) );
		$id = absint( $_POST['post_id'] ?? 0 );
		if ( 'check' === $task || 'rebuild' === $task ) {
			$this->request( $task, 0, 'manual' );
		} elseif ( 'probe' === $task && $id && get_post( $id ) && is_post_publicly_viewable( $id ) && ! post_password_required( $id ) && ! get_post_field( 'post_password', $id ) ) {
			$this->request( 'probe', $id, 'manual' );
		} else {
			wp_safe_redirect( add_query_arg( 'esg', 'invalid', Admin::url( Admin::DIAGNOSTICS ) ) );
			exit;
		}
		// Execute one bounded batch even when automatic WP-Cron is disabled.
		$this->work();
		wp_safe_redirect( add_query_arg( 'esg', 'queued', Admin::url( Admin::DIAGNOSTICS ) ) );
		exit;
	}

	public function admin_page(): void {
		if ( current_user_can( self::CAPABILITY ) ) {
			Diagnostics::render( $this->state(), (int) wp_next_scheduled( self::WORK ) );
		}
	}
}
