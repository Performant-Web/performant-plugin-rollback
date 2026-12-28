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
