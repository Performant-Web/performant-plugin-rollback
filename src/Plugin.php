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

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfrollback_loaded' );
	}
}
