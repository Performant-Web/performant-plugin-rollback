<?php
/**
 * Whether copies can be kept and restores can run, why not, and whether there is space (SPEC §6.4, §6.8).
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback;

/**
 * Never throws: it is called inside upgrader hooks, where a failure would block the update.
 */
final class FilesystemCheck {

	/**
	 * Room kept free after a copy, so a copy never fills the disk the update itself needs (SPEC §6.4).
	 */
	const MARGIN = 10485760;

	/**
	 * Where copies live.
	 *
	 * @var CopyStore
	 */
	private CopyStore $store;

	/**
	 * Free bytes on a folder's disk; false when unknown.
	 *
	 * @var callable(string):(float|int|false)
	 */
	private $free_space;

	/**
	 * Constructor.
	 *
	 * @param CopyStore|null                          $store      Copy store; the default one when null.
	 * @param callable(string):(float|int|false)|null $free_space Free-space reader; disk_free_space when null.
	 */
	public function __construct( ?CopyStore $store = null, ?callable $free_space = null ) {
		$this->store      = $store ?? new CopyStore();
		$this->free_space = $free_space ?? static fn( string $dir ) => function_exists( 'disk_free_space' ) ? disk_free_space( $dir ) : false;
	}

	/**
	 * Whether copies and restores can run. The first failing check wins.
	 *
	 * @return array{copies: bool, restores: bool, reason: string, code: string}
	 */
	public function status(): array {
		if ( ! wp_is_file_mod_allowed( 'perfrollback_restore' ) ) {
			return $this->off(
				'file-mods-disallowed',
				__( 'File changes are turned off on this site (DISALLOW_FILE_MODS in wp-config.php), so restores are off.', 'performant-plugin-rollback' )
			);
		}
		$method = $this->method();
		if ( 'direct' !== $method ) {
			return $this->off(
				'not-direct',
				/* translators: %s: the filesystem method WordPress uses, such as ftpext. */
				sprintf( __( "WordPress can't write files directly on this server (it uses %s), so copies are not being kept.", 'performant-plugin-rollback' ), $method ? $method : __( 'none', 'performant-plugin-rollback' ) )
			);
		}
		if ( ! $this->store->ensure() ) {
			return $this->off(
				'not-writable',
				/* translators: %s: the copy folder's name inside wp-content. */
				sprintf( __( "The copy folder %s can't be written, so copies are not being kept.", 'performant-plugin-rollback' ), basename( $this->store->root() ) )
			);
		}
		return array(
			'copies'   => true,
			'restores' => true,
			'reason'   => '',
			'code'     => 'ok',
		);
	}

	/**
	 * Whether the copy folder's disk has room for $bytes plus the margin. True when the free space is unknown:
	 * the copy is then tried, and Copier reports a failure if there is one.
	 *
	 * @param int $bytes Size of the copy.
	 */
	public function has_space( int $bytes ): bool {
		$free = $this->free_bytes();
		return false === $free || $free >= $bytes + self::MARGIN;
	}

	/**
	 * Free bytes on the copy folder's disk; false when unknown.
	 *
	 * @return int|float|false
	 */
	public function free_bytes() {
		return ( $this->free_space )( $this->disk_folder() );
	}

	/**
	 * Bytes in a folder, recursively; the size of a single file.
	 *
	 * @param string $path Folder or file.
	 */
	public function folder_size( string $path ): int {
		if ( is_file( $path ) ) {
			return (int) filesize( $path );
		}
		if ( ! is_dir( $path ) ) {
			return 0;
		}
		$total = 0;
		$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $files as $file ) {
			$total += (int) $file->getSize();
		}
		return $total;
	}

	/**
	 * The filesystem method WordPress would use; '' when it cannot say.
	 */
	private function method(): string {
		if ( ! function_exists( 'get_filesystem_method' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return (string) get_filesystem_method();
	}

	/**
	 * The folder whose disk holds the copies: the copy folder if it exists, else wp-content.
	 */
	private function disk_folder(): string {
		$root = $this->store->root();
		return is_dir( $root ) ? $root : WP_CONTENT_DIR;
	}

	/**
	 * The result when copies and restores are both off.
	 *
	 * @param string $code   Short code for the screen and tests.
	 * @param string $reason Why, in words.
	 * @return array{copies: bool, restores: bool, reason: string, code: string}
	 */
	private function off( string $code, string $reason ): array {
		return array(
			'copies'   => false,
			'restores' => false,
			'reason'   => $reason,
			'code'     => $code,
		);
	}
}
