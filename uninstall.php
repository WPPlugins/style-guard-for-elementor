<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

function borshidze_elementor_style_guard_uninstall_site(): void {
	$prefix = 'borshidze_elementor_style_guard_';
	foreach ( [ 'health_check', 'work', 'wake', 'request', 'full_rebuild', 'process_queue' ] as $hook ) {
		wp_unschedule_hook( $prefix . $hook );
	}
	foreach ( [ 'state', 'responsive_assets', 'queue', 'last_check', 'welcome_shown' ] as $name ) {
		delete_option( $prefix . $name );
	}
}

function borshidze_elementor_style_guard_uninstall(): void {
	if ( ! is_multisite() ) {
		borshidze_elementor_style_guard_uninstall_site();
	} else {
		$offset = 0;
		do {
			$sites = get_sites( [ 'number' => 100, 'offset' => $offset, 'fields' => 'ids', 'network_id' => get_current_network_id() ] );
			foreach ( $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				borshidze_elementor_style_guard_uninstall_site();
				restore_current_blog();
			}
			$offset += count( $sites );
		} while ( count( $sites ) === 100 );
	}
}

borshidze_elementor_style_guard_uninstall();
