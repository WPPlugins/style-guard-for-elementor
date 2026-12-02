<?php
/**
 * Plugin Name: Style Guard for Elementor
 * Description: Repairs missing Elementor CSS and coordinates recovery with page caches.
 * Version: 1.2.2
 * Author: Ilya BORSHIDZE
 * Author URI: https://t.me/borshidzee
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: elementor
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: style-guard-for-elementor
 */

namespace Borshidze\ElementorStyleGuard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'BORSHIDZE_STYLE_GUARD_FILE', __FILE__ );
define( 'BORSHIDZE_STYLE_GUARD_VERSION', '1.2.2' );

require_once __DIR__ . '/includes/class-admin.php';

// Both builds share the same recovery hooks and saved state.
if ( Admin::legacy_is_active() || class_exists( Plugin::class, false ) ) {
	new Admin( null, true );
	return;
}

require_once __DIR__ . '/includes/class-css.php';
require_once __DIR__ . '/includes/class-cache.php';
require_once __DIR__ . '/includes/class-diagnostics.php';
require_once __DIR__ . '/includes/class-plugin.php';

$borshidze_style_guard = new Plugin();
new Admin( [ $borshidze_style_guard, 'admin_page' ], false );
register_activation_hook( __FILE__, [ $borshidze_style_guard, 'activate' ] );
register_deactivation_hook( __FILE__, [ $borshidze_style_guard, 'deactivate' ] );
