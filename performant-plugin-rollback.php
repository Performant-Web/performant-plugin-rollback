<?php
/**
 * Plugin Name:       Performant Plugin Rollback
 * Description:       Keeps a copy of each plugin and theme just before it updates, logs every update, and puts the old copy back in one click.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-plugin-rollback
 *
 * @package Performant\PluginRollback
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFROLLBACK_VERSION', '0.1.0' );
define( 'PERFROLLBACK_FILE', __FILE__ );
define( 'PERFROLLBACK_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\PluginRollback\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\PluginRollback\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\PluginRollback\Autoloader::register( __DIR__ . '/src' );

register_activation_hook( __FILE__, array( Performant\PluginRollback\Lifecycle::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( Performant\PluginRollback\Lifecycle::class, 'deactivate' ) );

add_action( 'plugins_loaded', array( Performant\PluginRollback\Plugin::class, 'boot' ) );
