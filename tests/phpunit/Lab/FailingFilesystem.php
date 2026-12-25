<?php
/**
 * Lab: a filesystem that fails on demand.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests\Lab;

use WP_Filesystem_Direct;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

/**
 * Returns false from move(), copy(), mkdir() or put_contents() on the call number a test names.
 */
final class FailingFilesystem extends WP_Filesystem_Direct {

	/**
	 * Method => call number that fails.
	 *
	 * @var array<string,int>
	 */
	private array $fail_on = array();

	/**
	 * Calls so far, per method.
	 *
	 * @var array<string,int>
	 */
	private array $calls = array();

	/**
	 * Filesystem to restore.
	 *
	 * @var mixed
	 */
	private $previous = null;

	public function __construct() {
		// WP_Filesystem() defines these only for the method it picks; as root that is not "direct".
		defined( 'FS_CHMOD_DIR' ) || define( 'FS_CHMOD_DIR', 0755 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		defined( 'FS_CHMOD_FILE' ) || define( 'FS_CHMOD_FILE', 0644 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
		parent::__construct( null );
	}

	/**
	 * Make the nth call (1-based) to a method fail.
	 *
	 * @param string $method move, copy, mkdir or put_contents.
	 * @param int    $call   Call number.
	 */
	public function fail_on( string $method, int $call ): self {
		$this->fail_on[ $method ] = $call;
		return $this;
	}

	/**
	 * Become the global filesystem.
	 */
	public function install(): self {
		$this->previous           = $GLOBALS['wp_filesystem'] ?? null;
		$GLOBALS['wp_filesystem'] = $this; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The lab.
		return $this;
	}

	/**
	 * Put the previous filesystem back.
	 */
	public function restore(): void {
		$GLOBALS['wp_filesystem'] = $this->previous; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The lab.
	}

	/**
	 * Count a call; true when it is the one to fail.
	 *
	 * @param string $method Method name.
	 */
	private function should_fail( string $method ): bool {
		$this->calls[ $method ] = ( $this->calls[ $method ] ?? 0 ) + 1;
		return ( $this->fail_on[ $method ] ?? 0 ) === $this->calls[ $method ];
	}

	public function move( $source, $destination, $overwrite = false ) {
		return $this->should_fail( 'move' ) ? false : parent::move( $source, $destination, $overwrite );
	}

	public function copy( $source, $destination, $overwrite = false, $mode = false ) {
		return $this->should_fail( 'copy' ) ? false : parent::copy( $source, $destination, $overwrite, $mode );
	}

	public function mkdir( $path, $chmod = false, $chown = false, $chgrp = false ) {
		return $this->should_fail( 'mkdir' ) ? false : parent::mkdir( $path, $chmod, $chown, $chgrp );
	}

	public function put_contents( $file, $contents, $mode = false ) {
		return $this->should_fail( 'put_contents' ) ? false : parent::put_contents( $file, $contents, $mode );
	}
}
