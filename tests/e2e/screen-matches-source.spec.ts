import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { OUR_SCREEN, PLUGIN, setPluginStatus } from './utils/main-flow';
import { testsCli, wpCli } from './utils/debug-log';

// Accuracy (#95, QUALITY §9): every figure on Tools → Plugin Rollback equals its source of truth.
// Known state: A updated once (copy kept), B updated once then its copy removed (no copy), C updated
// once then its main file's version changed by hand (the F9 "Changed outside an update" row).
// Sources: `wp plugin list`, the perfrollback_log option, `wp performant-rollback list`, `wp core version`
// and FilesystemCheck::status(). tests/e2e/fixtures/update-offer.php offers local zips.
const [ A, B, C ] = [ 'perfrb-e2e-a', 'perfrb-e2e-b', 'perfrb-e2e-c' ];
const SLUGS = [ A, B, C ];
const HEADER = ( slug: string, version: string ) => `<?php\\n/*\\nPlugin Name: ${ slug }\\nVersion: ${ version }\\n*/\\n`;

type LogRow = { id: number; event: string; slug: string; name: string; from: string; to: string; auto?: boolean; copy?: string };
type CliItem = { slug: string; status: string };

function json< T >( output: string ): T {
	return JSON.parse( output.trim() || 'null' ) as T;
}

function cleanUp(): void {
	for ( const slug of SLUGS ) {
		testsCli(
			`wp plugin delete ${ slug } 2>/dev/null; rm -rf wp-content/${ slug }-src wp-content/${ slug }-1.1.zip wp-content/perfrollback-copies-*/plugins/${ slug }* ; true`
		);
	}
	testsCli( 'rm -f wp-content/mu-plugins/perfrollback-update-offer.php; true' );
}

function how( row: LogRow ): string {
	if ( row.event === 'restore' ) {
		return 'Restore';
	}
	if ( row.event === 'outside' ) {
		return 'Changed outside an update';
	}
	return row.auto ? 'Automatic' : 'Manual';
}

test.describe( 'The screen matches its sources', () => {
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
		// Start from an empty log so every row on the screen belongs to this state.
		wpCli( 'option delete perfrollback_log' );
	} );

	test.afterEach( () => cleanUp() );

	test( 'rows, restore buttons, top line and diagnostics equal WP-CLI and core', async ( { page } ) => {
		for ( const slug of SLUGS ) {
			const updated = testsCli( `wp plugin update ${ slug } 2>&1; true` );
			expect( wpCli( `plugin get ${ slug } --field=version` ).trim(), updated ).toBe( '1.1' );
		}
		testsCli( `rm -rf wp-content/perfrollback-copies-*/plugins/${ B }` );
		testsCli( `printf '${ HEADER( C, '1.2' ) }' > wp-content/plugins/${ C }/${ C }.php` );

		await page.goto( OUR_SCREEN ?? `/wp-admin/tools.php?page=${ PLUGIN.split( '/' )[ 0 ] }` );

		// Sources of truth, read after the screen loaded so the F9 row exists.
		const installed = Object.fromEntries(
			json< { name: string; version: string }[] >( wpCli( 'plugin list --format=json --fields=name,version' ) ).map( ( p ) => [ p.name, p.version ] )
		);
		const log = json< LogRow[] >( wpCli( 'option get perfrollback_log --format=json' ) ).filter( ( r ) => SLUGS.includes( r.slug.split( '/' )[ 0 ] ) );
		const cli = json< CliItem[] >( wpCli( 'performant-rollback list --format=json' ) ) ?? [];
		const status = json< { code: string } >( wpCli( `eval 'echo wp_json_encode( ( new Performant\\PluginRollback\\FilesystemCheck() )->status() );'` ) );
		const folder = ( r: LogRow ) => r.slug.split( '/' )[ 0 ];

		// Top line: copies kept, or why not.
		expect( status.code ).toBe( 'ok' );
		await expect( page.getByText( 'Copies are being kept: each plugin and theme is copied just before it updates.' ) ).toBeVisible();

		// Log rows: item, From → To, how and copy, all from the log; five rows: three updates and C's outside row.
		expect( log.map( ( r ) => r.event ).sort() ).toEqual( [ 'outside', 'update', 'update', 'update' ] );
		const screen = await page.locator( '#perfrollback-log-form tbody tr' ).evaluateAll( ( trs ) =>
			trs.map( ( tr ) => {
				const cells = Array.from( tr.querySelectorAll( 'td' ) ).map( ( td ) => ( td.textContent ?? '' ).trim() );
				return {
					item: cells[ 1 ],
					version: cells[ 3 ],
					how: cells[ 5 ],
					copy: cells[ 6 ],
					restore: !! tr.querySelector( 'td:last-child a[href*="action=confirm"]' ),
					tick: !! tr.querySelector( 'input[name="items[]"]' ),
				};
			} )
		);
		const rowText = ( r: { item: string; version: string; how: string } ) => `${ r.item }|${ r.version }|${ r.how }`;
		expect( screen.map( rowText ).sort() ).toEqual( log.map( ( r ) => `${ r.name }|${ r.from } → ${ r.to }|${ how( r ) }` ).sort() );

		// To equals the installed version, for the newest row of each item (C's is the F9 row).
		for ( const slug of SLUGS ) {
			const newest = log.filter( ( r ) => folder( r ) === slug ).sort( ( a, b ) => b.id - a.id )[ 0 ];
			expect( newest.to, `${ slug } To` ).toBe( installed[ slug ] );
		}
		expect( installed[ C ] ).toBe( '1.2' );
		expect( log.find( ( r ) => r.event === 'outside' ) ).toMatchObject( { slug: `${ C }/${ C }.php`, from: '1.1', to: '1.2' } );

		// Restore button and tick box: only the newest update row of an item that wp performant-rollback list says is ok.
		const restorable = new Set( cli.filter( ( i ) => i.status === 'ok' ).map( ( i ) => i.slug.split( '/' )[ 0 ] ) );
		expect( [ ...restorable ].sort(), 'A and C have a usable copy, B has none' ).toEqual( [ A, C ] );
		const newestUpdate = Object.fromEntries(
			SLUGS.map( ( slug ) => [ slug, log.filter( ( r ) => r.event === 'update' && folder( r ) === slug ).sort( ( a, b ) => b.id - a.id )[ 0 ] ] )
		);
		for ( const row of log ) {
			const expected = row.event === 'update' && newestUpdate[ folder( row ) ].id === row.id && restorable.has( folder( row ) );
			const shown = screen.find( ( s ) => s.item === row.name && s.version === `${ row.from } → ${ row.to }` && s.how === how( row ) );
			expect( shown?.restore, `${ row.name } ${ row.event } has Restore: ${ expected }` ).toBe( expected );
			expect( shown?.tick, `${ row.name } ${ row.event } has a tick box: ${ expected }` ).toBe( expected );
		}

		// Diagnostics block.
		const text = await page.locator( '#perfrollback-diagnostics' ).inputValue();
		const field = ( label: string ) => text.split( '\n' ).find( ( line ) => line.startsWith( `${ label }: ` ) )?.slice( label.length + 2 );
		expect( field( 'WordPress' ) ).toBe( wpCli( 'core version' ).trim() );
		expect( field( 'Filesystem method' ) ).toBe( wpCli( `eval 'require_once ABSPATH . "wp-admin/includes/file.php"; echo get_filesystem_method();'` ).trim() );
		expect( field( 'Copies' ) ).toBe( status.code === 'ok' ? 'on' : 'off' );
		expect( field( 'Items with a copy' ) ).toBe( String( cli.length ) );
		expect( field( 'Log rows' ) ).toBe( String( log.length ) );
	} );
} );
