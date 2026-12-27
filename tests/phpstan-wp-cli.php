<?php
/**
 * The few WP-CLI symbols src/Cli.php calls, so PHPStan can see them (WP-CLI is present only under WP-CLI).
 *
 * @package Performant\PluginRollback
 */

namespace {
	// phpcs:disable
	class WP_CLI {
		public static function add_command( string $name, $callable ): bool {
			return true;
		}
		public static function log( string $message ): void {}
		public static function success( string $message ): void {}
		public static function error( string $message, $exit = true ): void {}
	}
}

namespace WP_CLI\Utils {
	function format_items( string $format, $items, $fields ): void {}
}
