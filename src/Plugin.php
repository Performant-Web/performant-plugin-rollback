<?php
/**
 * Plugin entry point.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Wires the components together on plugins_loaded. Components are added as they're built (SPEC §9, ROADMAP).
 */
final class Plugin {

	/**
	 * Whether boot() has run.
	 *
	 * @var bool
	 */
	private static bool $booted = false;

	/**
	 * Hook everything up, once.
	 */
	public static function boot(): void {
		if ( self::$booted ) {
			return;
		}
		// Multisite is refused at activation (Lifecycle); if loaded anyway, hook nothing.
		if ( is_multisite() ) {
			return;
		}
		self::$booted = true;

		// Nothing is hooked on a front-end page load (SPEC §6.9); updates run in admin, cron or WP-CLI.
		if ( is_admin() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			( new UpdateWatcher() )->hook();
		}

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfrollback_loaded' );
	}
}
