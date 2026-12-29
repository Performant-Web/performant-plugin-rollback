import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { OUR_SCREEN, PLUGIN, setPluginStatus } from './utils/main-flow';
import { testsCli, wpCli } from './utils/debug-log';

// Flow 10 (SPEC §12): the picker lists the directory's versions; after the warning and Confirm the chosen older
// version runs. tests/e2e/fixtures/directory-mock.php answers plugins_api and serves a local zip: no real network.
const FIXTURE = 'perfrb-directory';
const HEADER = ( version: string ) => `<?php\\n/*\\nPlugin Name: PerfRB Directory\\nVersion: ${ version }\\n*/\\n`;

function version(): string {
	return wpCli( `plugin get ${ FIXTURE } --field=version` ).trim();
}

function cleanUp(): void {
	testsCli(
		`wp plugin delete ${ FIXTURE } 2>/dev/null; rm -rf wp-content/${ FIXTURE }-src wp-content/${ FIXTURE }-1.0.zip wp-content/mu-plugins/perfrollback-directory-mock.php wp-content/perfrollback-copies-*/plugins/${ FIXTURE }* ; true`
	);
}

test.describe( 'Older version', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeEach( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		cleanUp();
		testsCli(
			`for d in upgrade upgrade-temp-backup; do [ ! -d wp-content/$d ] || [ -w wp-content/$d ] || mv wp-content/$d wp-content/$d-unwritable-$$; done; mkdir -p wp-content/plugins/${ FIXTURE } wp-content/${ FIXTURE }-src/${ FIXTURE } wp-content/mu-plugins` +
				` && printf '${ HEADER( '1.2' ) }' > wp-content/plugins/${ FIXTURE }/${ FIXTURE }.php` +
				` && printf '${ HEADER( '1.0' ) }' > wp-content/${ FIXTURE }-src/${ FIXTURE }/${ FIXTURE }.php` +
				` && php -r '$z = new ZipArchive(); $z->open("wp-content/${ FIXTURE }-1.0.zip", ZipArchive::CREATE); $z->addFile("wp-content/${ FIXTURE }-src/${ FIXTURE }/${ FIXTURE }.php", "${ FIXTURE }/${ FIXTURE }.php"); $z->close();'` +
				` && cp wp-content/plugins/performant-plugin-rollback/tests/e2e/fixtures/directory-mock.php wp-content/mu-plugins/perfrollback-directory-mock.php` +
				` && wp plugin activate ${ FIXTURE }`
		);
	} );

	test.afterEach( () => cleanUp() );

	test( 'the picker, the warning, then Confirm runs the older version', async ( { page } ) => {
		expect( version() ).toBe( '1.2' );

		await page.goto( OUR_SCREEN ?? `/wp-admin/tools.php?page=${ PLUGIN.split( '/' )[ 0 ] }` );
		await page.getByLabel( 'Plugin', { exact: true } ).selectOption( { label: 'PerfRB Directory' } );
		await page.getByRole( 'button', { name: 'Show earlier versions' } ).click();

		const options = await page.getByLabel( 'Earlier version' ).locator( 'option' ).allTextContents();
		expect( options ).toEqual( [ '1.1', '1.0' ] );
		await page.getByLabel( 'Earlier version' ).selectOption( '1.0' );
		await page.getByRole( 'button', { name: 'Continue' } ).click();

		await expect( page.getByText( 'Database changes made by the newer version are not undone.' ) ).toBeVisible();
		expect( version() ).toBe( '1.2' );
		await page.getByRole( 'button', { name: 'Confirm' } ).click();

		await expect( page.locator( '.notice-success' ) ).toContainText( 'PerfRB Directory is now version 1.0.' );
		expect( version() ).toBe( '1.0' );
		expect( wpCli( `plugin get ${ FIXTURE } --field=status` ).trim() ).toBe( 'active' );
		await expect( page.locator( 'tbody tr' ).first() ).toContainText( 'Restored from WordPress.org' );
	} );
} );
