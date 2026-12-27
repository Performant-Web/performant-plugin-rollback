import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { OUR_SCREEN, PLUGIN, setPluginStatus } from './utils/main-flow';
import { testsCli, wpCli } from './utils/debug-log';

// Restoring several items (SPEC §12, flow 8): three fixture plugins update 1.0 → 1.1; the third one's
// copy then loses its main file. Restore selected is disabled until a box is ticked, the confirm page
// shows the database warning once and changes nothing, and after Confirm the first two are back at 1.0
// and the third (its copy's main file removed after ticking) is named as not restored. tests/e2e/fixtures/update-offer.php offers local zips.
const SLUGS = [ 'perfrb-e2e-a', 'perfrb-e2e-b', 'perfrb-e2e-c' ];
const HEADER = ( slug: string, version: string ) => `<?php\\n/*\\nPlugin Name: ${ slug }\\nVersion: ${ version }\\n*/\\n`;

function version( slug: string ): string {
	return wpCli( `plugin get ${ slug } --field=version` ).trim();
}

function cleanUp(): void {
	for ( const slug of SLUGS ) {
		testsCli(
			`wp plugin delete ${ slug } 2>/dev/null; rm -rf wp-content/${ slug }-src wp-content/${ slug }-1.1.zip wp-content/perfrollback-copies-*/plugins/${ slug }* ; true`
		);
	}
	testsCli( 'rm -f wp-content/mu-plugins/perfrollback-update-offer.php; true' );
}

test.describe( 'Restore several', () => {
	test.describe.configure( { timeout: 240_000 } );

	test.beforeEach( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		cleanUp();
		testsCli(
			`for d in upgrade upgrade-temp-backup; do [ ! -d wp-content/$d ] || [ -w wp-content/$d ] || mv wp-content/$d wp-content/$d-unwritable-$$; done; mkdir -p wp-content/mu-plugins`
		);
		for ( const slug of SLUGS ) {
			testsCli(
				`mkdir -p wp-content/plugins/${ slug } wp-content/${ slug }-src/${ slug }` +
					` && printf '${ HEADER( slug, '1.0' ) }' > wp-content/plugins/${ slug }/${ slug }.php` +
					` && printf '${ HEADER( slug, '1.1' ) }' > wp-content/${ slug }-src/${ slug }/${ slug }.php` +
					` && php -r '$z = new ZipArchive(); $z->open("wp-content/${ slug }-1.1.zip", ZipArchive::CREATE); $z->addFile("wp-content/${ slug }-src/${ slug }/${ slug }.php", "${ slug }/${ slug }.php"); $z->close();'`
			);
		}
		testsCli( 'cp wp-content/plugins/performant-plugin-rollback/tests/e2e/fixtures/update-offer.php wp-content/mu-plugins/perfrollback-update-offer.php' );
	} );

	test.afterEach( () => cleanUp() );

	test( 'tick, one warning, Confirm; a refused item is named', async ( { page } ) => {
		for ( const slug of SLUGS ) {
			const updated = testsCli( `wp plugin update ${ slug } 2>&1; true` );
			expect( version( slug ), updated ).toBe( '1.1' );
		}

		await page.goto( OUR_SCREEN ?? `/wp-admin/tools.php?page=${ PLUGIN.split( '/' )[ 0 ] }` );
		const selected = page.getByRole( 'button', { name: 'Restore selected' } );
		await expect( selected ).toBeDisabled();
		await page.getByLabel( `Select ${ SLUGS[ 0 ] }` ).check();
		await page.getByLabel( `Select ${ SLUGS[ 1 ] }` ).check();
		await expect( selected ).toBeEnabled();
		await page.getByLabel( `Select ${ SLUGS[ 2 ] }` ).check();
		// The third item's copy loses its main file after it was ticked, so it is refused with its reason.
		testsCli( `rm -f wp-content/perfrollback-copies-*/plugins/${ SLUGS[ 2 ] }/${ SLUGS[ 2 ] }.php` );
		await selected.click();

		await expect( page.getByRole( 'heading', { name: 'Restore 3 items?' } ) ).toBeVisible();
		await expect( page.getByText( `will not be restored` ) ).toHaveCount( 1 );
		await expect( page.getByText( 'Database changes made by the newer versions are not undone.' ) ).toHaveCount( 1 );
		expect( version( SLUGS[ 0 ] ) ).toBe( '1.1' );
		expect( version( SLUGS[ 1 ] ) ).toBe( '1.1' );

		await page.getByRole( 'button', { name: 'Restore 3 items' } ).click();
		// Some restored, one not: a warning notice listing each item.
		await expect( page.locator( '.notice-warning' ) ).toContainText( `Restored ${ SLUGS[ 0 ] } 1.0.` );
		await expect( page.locator( '.notice-warning' ) ).toContainText( `Restored ${ SLUGS[ 1 ] } 1.0.` );
		expect( version( SLUGS[ 0 ] ) ).toBe( '1.0' );
		expect( version( SLUGS[ 1 ] ) ).toBe( '1.0' );
		await expect( page.locator( '.notice-warning' ) ).toContainText( `Not restored: ${ SLUGS[ 2 ] }: ` );
		expect( version( SLUGS[ 2 ] ) ).toBe( '1.1' );
	} );
} );
