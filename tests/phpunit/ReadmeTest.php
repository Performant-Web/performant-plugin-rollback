<?php
/**
 * The readme: the search phrases, the "does not do" list, the FAQ questions and the exact messages quoted in it
 * (SPEC §5, §7, §13; design-guidance 15). The messages must match the code word for word.
 *
 * @package Performant\PluginRollback
 */

namespace Performant\PluginRollback\Tests;

use WP_UnitTestCase;

/**
 * Checks readme.txt as the wordpress.org listing shows it.
 */
class ReadmeTest extends WP_UnitTestCase {

	/**
	 * The readme text.
	 *
	 * @var string
	 */
	private string $readme;

	public function set_up() {
		parent::set_up();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in this repo, not a URL.
		$this->readme = (string) file_get_contents( dirname( __DIR__, 2 ) . '/readme.txt' );
	}

	public function test_readme_uses_the_section_5_search_phrases() {
		foreach ( array( 'undo plugin update', 'update history', 'revert plugin', 'plugin broke my site' ) as $phrase ) {
			$this->assertStringContainsStringIgnoringCase( $phrase, $this->readme, $phrase );
		}
	}

	public function test_readme_has_the_what_it_does_not_do_list() {
		$this->assertStringContainsString( 'What it does not do:', $this->readme );
		foreach ( array( 'WordPress core', 'translation', 'database rollback', 'multisite', 'FTP', 'email alerts' ) as $item ) {
			$this->assertStringContainsStringIgnoringCase( $item, $this->readme, $item );
		}
	}

	public function test_readme_has_the_six_new_faq_questions() {
		foreach ( $this->faq_questions() as $question ) {
			$this->assertStringContainsString( "= {$question} =", $this->readme );
		}
	}

	public function test_readme_quotes_each_message_word_for_word() {
		$messages = array(
			'Database changes made by the newer version are not undone.',
			"WordPress can't write files directly on this server (it uses ftpext), so copies are not being kept.",
			// The code puts the copy folder's name between "The copy folder" and this part (FilesystemCheck).
			"can't be written, so copies are not being kept.",
			'File changes are turned off on this site (DISALLOW_FILE_MODS in wp-config.php), so restores are off.',
			'No copy kept: not enough disk space',
			'The restore did not happen:',
			'The copy is incomplete: its main file is missing.',
			'Nothing to restore: this version is already installed.',
			'Performant Plugin Rollback does not support multisite yet.',
		);
		foreach ( $messages as $message ) {
			$this->assertStringContainsString( $message, $this->readme, $message );
		}
	}

	public function test_stable_tag_header_version_and_constant_agree() {
		$main = (string) file_get_contents( dirname( __DIR__, 2 ) . '/performant-plugin-rollback.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file in this repo.
		preg_match( '/^Stable tag:\s*(\S+)/m', $this->readme, $stable );
		preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $main, $header );
		preg_match( "/define\(\s*'PERFROLLBACK_VERSION',\s*'([^']+)'/", $main, $constant );
		$this->assertNotEmpty( $stable, 'Stable tag is missing from readme.txt.' );
		$this->assertNotEmpty( $header, 'Version is missing from the plugin header.' );
		$this->assertNotEmpty( $constant, 'PERFROLLBACK_VERSION is missing.' );
		$this->assertSame( $header[1], $stable[1], 'Stable tag and the plugin header Version differ.' );
		$this->assertSame( $header[1], $constant[1], 'PERFROLLBACK_VERSION and the plugin header Version differ.' );
	}

	public function test_readme_has_the_external_services_section_with_both_hosts() {
		// F10 (v0.3) is the one outside request; the readme must name both hosts and when they are used (SPEC §13).
		preg_match( '/^== External services ==\n(.*?)(?=^== |\z)/ms', $this->readme, $section );
		$this->assertNotEmpty( $section, 'The External services section is missing.' );
		foreach ( array( 'api.wordpress.org', 'downloads.wordpress.org', 'Confirm', 'slug' ) as $item ) {
			$this->assertStringContainsString( $item, $section[1], $item );
		}
	}

	public function test_readme_no_longer_says_nothing_is_downloaded() {
		foreach ( array( 'downloads nothing', 'nothing is downloaded', 'no outside site is contacted', 'does not install an older version from the plugin directory' ) as $claim ) {
			$this->assertStringNotContainsStringIgnoringCase( $claim, $this->readme, $claim );
		}
	}

	public function test_changelog_has_no_unreleased_section() {
		// Behaviour on main that is not in the release is what the Stable tag would ship without saying so.
		$this->assertStringNotContainsString( '= Unreleased =', $this->readme );
	}

	public function test_first_release_changelog_lists_the_v02_features() {
		$this->assertMatchesRegularExpression( '/^= 0\.1\.0 =\n(.*?)(?=^= |\z)/ms', $this->readme, 'The 0.1.0 changelog section is missing.' );
		preg_match( '/^= 0\.1\.0 =\n(.*?)(?=^= |\z)/ms', $this->readme, $section );
		foreach ( array( 'Restore selected', 'restore-many', 'outside an update', 'restore a b --yes' ) as $item ) {
			$this->assertStringContainsStringIgnoringCase( $item, $section[1], $item );
		}
	}

	/**
	 * The six questions this issue adds to the FAQ.
	 *
	 * @return string[]
	 */
	private function faq_questions(): array {
		return array(
			'Does a restore undo database changes?',
			'Why does it say copies are not being kept?',
			'Why did a restore not happen?',
			'Why does a row say Nothing to restore?',
			'Does it work on multisite?',
			'Does it contact any other site?',
		);
	}
}
