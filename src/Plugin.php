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

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			\WP_CLI::add_command( 'performant-rollback', new Cli() );
		}

		if ( is_admin() ) {
			( new Admin\RollbackScreen() )->hook();
			( new Diagnostics() )->hook();
		}

		// The routes register only on REST requests; the add_action() itself costs no query or read (SPEC §6.9).
		add_action(
			'rest_api_init',
			static function () {
				( new Rest() )->register();
			}
		);

		// Plugins can be deleted over REST, where is_admin() is false. add_action() costs no query or read (SPEC §6.9).
		add_action(
			'deleted_plugin',
			static function ( $plugin_file, $deleted ) {
				( new Pruner() )->plugin_deleted( (string) $plugin_file, (bool) $deleted );
			},
			10,
			2
		);
		add_action(
			'deleted_theme',
			static function ( $stylesheet, $deleted ) {
				( new Pruner() )->theme_deleted( (string) $stylesheet, (bool) $deleted );
			},
			10,
			2
		);

		/**
		 * Fires once the plugin has booted.
		 */
		do_action( 'perfrollback_loaded' );
	}
}
