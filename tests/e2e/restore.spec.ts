import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { OUR_SCREEN, PLUGIN, setPluginStatus } from './utils/main-flow';
import { testsCli, wpCli } from './utils/debug-log';

// The screen's main flow (SPEC §12, flow 3): a plugin updates from 1.0 to 1.1, then Tools → Plugin Rollback
// shows the warning, nothing changes before Confirm, and after Confirm the plugin is back at 1.0.
// tests/e2e/fixtures/update-offer.php offers a local zip, which core uses as is (no download).
const FIXTURE = 'perfrb-e2e';
const HEADER = ( version: string ) => `<?php\\n/*\\nPlugin Name: PerfRB E2E\\nVersion: ${ version }\\n*/\\n`;

function version(): string {
	return wpCli( `plugin get ${ FIXTURE } --field=version` ).trim();
}

function cleanUp(): void {
	testsCli(
		`wp plugin delete ${ FIXTURE } 2>/dev/null; rm -rf wp-content/${ FIXTURE }-src wp-content/${ FIXTURE }-1.1.zip wp-content/mu-plugins/perfrollback-update-offer.php wp-content/perfrollback-copies-*/plugins/${ FIXTURE }* ; true`
	);
}

test.describe( 'Restore', () => {
	test.describe.configure( { timeout: 180_000 } );

	test.beforeEach( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		cleanUp();
		testsCli(
			// Upgrade folders made by a run as root can't be written by the web server's user: move them aside.
			`for d in upgrade upgrade-temp-backup; do [ ! -d wp-content/$d ] || [ -w wp-content/$d ] || mv wp-content/$d wp-content/$d-unwritable-$$; done; mkdir -p wp-content/plugins/${ FIXTURE } wp-content/${ FIXTURE }-src/${ FIXTURE } wp-content/mu-plugins` +
				` && printf '${ HEADER( '1.0' ) }' > wp-content/plugins/${ FIXTURE }/${ FIXTURE }.php` +
				` && printf '${ HEADER( '1.1' ) }' > wp-content/${ FIXTURE }-src/${ FIXTURE }/${ FIXTURE }.php` +
				` && php -r '$z = new ZipArchive(); $z->open("wp-content/${ FIXTURE }-1.1.zip", ZipArchive::CREATE); $z->addFile("wp-content/${ FIXTURE }-src/${ FIXTURE }/${ FIXTURE }.php", "${ FIXTURE }/${ FIXTURE }.php"); $z->close();'` +
				` && cp wp-content/plugins/performant-plugin-rollback/tests/e2e/fixtures/update-offer.php wp-content/mu-plugins/perfrollback-update-offer.php`
		);
	} );

	test.afterEach( () => cleanUp() );

	test( 'the warning, then Confirm puts the old version back', async ( { page } ) => {
		expect( version() ).toBe( '1.0' );
		const updated = testsCli( `wp plugin update ${ FIXTURE } 2>&1; true` );
		expect( version(), updated ).toBe( '1.1' );

		await page.goto( OUR_SCREEN ?? `/wp-admin/tools.php?page=${ PLUGIN.split( '/' )[ 0 ] }` );
		await page.getByRole( 'link', { name: 'Restore', exact: true } ).first().click();
		await expect( page.getByText( 'Database changes made by the newer version are not undone.' ) ).toBeVisible();
		expect( version() ).toBe( '1.1' );

		await page.getByRole( 'button', { name: 'Restore 1.0' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Restored PerfRB E2E 1.0.' );
		expect( version() ).toBe( '1.0' );
	} );
} );
