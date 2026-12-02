<?php
namespace Borshidze\ElementorStyleGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Admin {
	public const OVERVIEW = 'style-guard-for-elementor';
	public const DIAGNOSTICS = 'style-guard-for-elementor-diagnostics';

	private const CAPABILITY = 'manage_options';
	private const WELCOME_SHOWN = 'borshidze_elementor_style_guard_welcome_shown';
	private const LEGACY_FILE = 'elementor-style-guard/elementor-style-guard.php';
	private const TELEGRAM = 'https://t.me/borshidzee';
	private const EMAIL = 'mailto:prototip1029@gmail.com';
	private const PAYPAL = 'https://paypal.me/BORSHIDZE';

	private $diagnostics;
	private bool $legacy;
	private string $overview_hook = '';
	private array $style_hooks = [];

	public function __construct( ?callable $diagnostics, bool $legacy ) {
		$this->diagnostics = $diagnostics;
		$this->legacy = $legacy;
		add_action( 'admin_menu', [ $this, 'menu' ] );
		add_action( 'admin_enqueue_scripts', [ $this, 'assets' ] );
		add_action( 'load-plugins.php', [ $this, 'redirect_on_activation' ] );
		add_action( 'admin_init', [ $this, 'redirect_legacy_tools_link' ] );
		add_filter( 'plugin_row_meta', [ $this, 'row_meta' ], 10, 2 );
		add_filter( 'plugin_action_links_' . plugin_basename( BORSHIDZE_STYLE_GUARD_FILE ), [ $this, 'row_actions' ] );
		register_activation_hook( BORSHIDZE_STYLE_GUARD_FILE, [ $this, 'queue_welcome' ] );
	}

	public static function legacy_is_active(): bool {
		return in_array( self::LEGACY_FILE, (array) get_option( 'active_plugins', [] ), true )
			|| ( is_multisite() && isset( get_site_option( 'active_sitewide_plugins', [] )[ self::LEGACY_FILE ] ) );
	}

	public static function url( string $page = self::OVERVIEW ): string {
		return add_query_arg( 'page', $page, admin_url( 'admin.php' ) );
	}

	public function menu(): void {
		$this->overview_hook = (string) add_menu_page( 'Style Guard for Elementor', 'Style Guard', self::CAPABILITY, self::OVERVIEW, [ $this, 'render' ], 'dashicons-shield-alt' );
		$this->style_hooks[] = $this->overview_hook;

		if ( $this->diagnostics ) {
			add_submenu_page( self::OVERVIEW, 'Style Guard for Elementor', __( 'Overview', 'style-guard-for-elementor' ), self::CAPABILITY, self::OVERVIEW, [ $this, 'render' ] );
			$this->style_hooks[] = (string) add_submenu_page( self::OVERVIEW, __( 'Diagnostics', 'style-guard-for-elementor' ), __( 'Diagnostics', 'style-guard-for-elementor' ), self::CAPABILITY, self::DIAGNOSTICS, $this->diagnostics );
		}
	}

	public function assets( string $hook ): void {
		if ( in_array( $hook, $this->style_hooks, true ) ) {
			wp_enqueue_style( 'style-guard-for-elementor-admin', plugins_url( 'assets/admin.css', BORSHIDZE_STYLE_GUARD_FILE ), [], BORSHIDZE_STYLE_GUARD_VERSION );
		}
		if ( $this->overview_hook && $hook === $this->overview_hook ) {
			wp_enqueue_script( 'style-guard-for-elementor-demo', plugins_url( 'assets/demo.js', BORSHIDZE_STYLE_GUARD_FILE ), [], BORSHIDZE_STYLE_GUARD_VERSION, true );
		}
	}

	public function row_actions( array $links ): array {
		if ( current_user_can( self::CAPABILITY ) ) {
			array_unshift( $links, self::link( self::url(), __( 'Overview', 'style-guard-for-elementor' ) ) );
		}
		return $links;
	}

	public function row_meta( array $links, string $file ): array {
		if ( plugin_basename( BORSHIDZE_STYLE_GUARD_FILE ) !== $file ) {
			return $links;
		}
		$has_directory_details = false;
		foreach ( $links as $link ) {
			if ( false !== strpos( $link, 'open-plugin-details-modal' ) ) {
				$has_directory_details = true;
				break;
			}
		}
		if ( ! $has_directory_details && current_user_can( self::CAPABILITY ) ) {
			$links[] = self::link( self::url() . '#sg-about', __( 'Details', 'style-guard-for-elementor' ) );
		}
		return array_merge( $links, self::contact_links() );
	}

	private static function link( string $url, string $label ): string {
		return '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}

	private static function contact_links(): array {
		return [
			self::link( self::TELEGRAM, 'Telegram' ),
			self::link( self::EMAIL, __( 'Email', 'style-guard-for-elementor' ) ),
			self::link( self::PAYPAL, __( 'Support via PayPal', 'style-guard-for-elementor' ) ),
		];
	}

	public function queue_welcome( bool $network_wide ): void {
		if ( $network_wide || ! is_admin() || is_network_admin() || wp_doing_ajax() || wp_doing_cron() || ! current_user_can( self::CAPABILITY ) || get_option( self::WELCOME_SHOWN ) ) {
			return;
		}
		// This value only identifies the activation flow that WordPress has already authorized.
		if ( 'activate' === filter_input( INPUT_GET, 'action' ) ) {
			set_transient( $this->welcome_key(), 1, 2 * MINUTE_IN_SECONDS );
		}
	}

	public function redirect_on_activation(): void {
		if ( is_network_admin() || ! current_user_can( self::CAPABILITY ) || 'true' !== filter_input( INPUT_GET, 'activate' ) ) {
			return;
		}
		$key = $this->welcome_key();
		if ( get_option( self::WELCOME_SHOWN ) || ! get_transient( $key ) || ! delete_transient( $key ) ) {
			return;
		}
		update_option( self::WELCOME_SHOWN, true, false );
		wp_safe_redirect( self::url() );
		exit;
	}

	public function redirect_legacy_tools_link(): void {
		global $pagenow;
		if ( 'tools.php' === $pagenow && current_user_can( self::CAPABILITY ) && self::OVERVIEW === filter_input( INPUT_GET, 'page' ) ) {
			wp_safe_redirect( self::url( $this->diagnostics ? self::DIAGNOSTICS : self::OVERVIEW ) );
			exit;
		}
	}

	private function welcome_key(): string {
		return 'borshidze_style_guard_welcome_' . get_current_user_id();
	}

	public function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return;
		}
		?>
		<div class="wrap sg-overview">
			<hr class="wp-header-end">
			<header class="sg-welcome">
				<img src="<?php echo esc_url( plugins_url( 'assets/mark.svg', BORSHIDZE_STYLE_GUARD_FILE ) ); ?>" width="64" height="64" alt="">
				<div>
					<h1>Style Guard for Elementor</h1>
					<p><?php esc_html_e( 'CSS recovery and cache diagnostics', 'style-guard-for-elementor' ); ?></p>
					<div class="sg-overview-links">
						<?php foreach ( self::contact_links() as $link ) : ?>
							<?php echo wp_kses_post( $link ); ?>
						<?php endforeach; ?>
					</div>
				</div>
			</header>

			<?php if ( $this->legacy ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'Deactivate the older Elementor Style Guard build to start Style Guard for Elementor.', 'style-guard-for-elementor' ); ?> <a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Open Plugins', 'style-guard-for-elementor' ); ?></a></p></div>
			<?php endif; ?>

			<section id="sg-about" class="sg-panel" aria-labelledby="sg-about-title">
				<h2 id="sg-about-title"><?php esc_html_e( 'About the plugin', 'style-guard-for-elementor' ); ?></h2>
				<p><?php esc_html_e( 'If an Elementor stylesheet goes missing, a cached page can still point to it. Style Guard checks Elementor CSS, verifies the recovery, and then asks supported cache plugins to refresh the page.', 'style-guard-for-elementor' ); ?></p>
				<p><?php esc_html_e( 'Open Diagnostics to check the site, see recent repairs, or test CSS URLs for a public page.', 'style-guard-for-elementor' ); ?></p>
				<?php if ( $this->diagnostics ) : ?>
					<a class="button button-primary" href="<?php echo esc_url( self::url( self::DIAGNOSTICS ) ); ?>"><?php esc_html_e( 'Open Diagnostics', 'style-guard-for-elementor' ); ?></a>
				<?php endif; ?>
			</section>

			<section class="sg-panel" aria-labelledby="sg-demo-title" data-sg-demo>
				<h2 id="sg-demo-title"><?php esc_html_e( 'Interactive demo', 'style-guard-for-elementor' ); ?></h2>
				<p><?php esc_html_e( 'Try a simulated recovery. The demo uses sample data and makes no changes to your site.', 'style-guard-for-elementor' ); ?></p>
				<div class="sg-demo-preview" data-sg-preview>
					<span class="sg-demo-caption"><?php esc_html_e( 'Sample page', 'style-guard-for-elementor' ); ?></span>
					<strong class="sg-demo-heading"><?php esc_html_e( 'Portfolio', 'style-guard-for-elementor' ); ?></strong>
					<span><?php esc_html_e( 'Selected projects and recent work', 'style-guard-for-elementor' ); ?></span>
				</div>
				<div class="sg-demo-result" role="status">
					<span data-sg-fault><?php esc_html_e( '404 — stylesheet missing', 'style-guard-for-elementor' ); ?></span>
					<span data-sg-fixed hidden><?php esc_html_e( '200 — CSS restored and page cache refreshed', 'style-guard-for-elementor' ); ?></span>
				</div>
				<div class="sg-demo-controls">
					<button type="button" class="button button-primary" data-sg-repair disabled><?php esc_html_e( 'Restore CSS in demo', 'style-guard-for-elementor' ); ?></button>
					<button type="button" class="button" data-sg-reset disabled><?php esc_html_e( 'Reset demo', 'style-guard-for-elementor' ); ?></button>
				</div>
			</section>
		</div>
		<?php
	}
}
