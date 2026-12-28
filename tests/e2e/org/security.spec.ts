import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import type { APIRequestContext } from '@playwright/test';
import { securityProbe, wpCli } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const NS = '/performant-plugin-rollback/v1';
const REST: string[] = [ NS, `${ NS }/log`, `${ NS }/restore`, `${ NS }/restore-many` ];
const SUBSCRIBER = 'perfrb-e2e-subscriber';
const SUBSCRIBER_PASSWORD = 'perfrb-e2e-password';

// One call to each route, as the given client and with the given nonce (none when null).
const CALLS = [
	{ method: 'GET', path: `${ NS }/log`, data: undefined },
	{ method: 'POST', path: `${ NS }/restore`, data: { type: 'plugin', slug: 'hello.php', confirm: true } },
	{ method: 'POST', path: `${ NS }/restore-many`, data: { items: [ { type: 'plugin', slug: 'hello.php' } ], confirm: true } },
] as const;
const AJAX: string[] = [];
const ADMIN_POST: string[] = [];

type Probe = { ajax: string[]; admin_post: string[]; rest: string[]; nonce: string };

test.describe( 'Org pain suite: our entry points', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
	} );

	test.afterAll( () => securityProbe( 'off' ) );

	test( 'are the ones this spec checks', async ( { page } ) => {
		const response = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe' );
		expect( response.status(), 'the security probe answers' ).toBe( 200 );
		const found = ( await response.json() ) as Probe;
		expect( found.rest, 'REST routes of ours (add them to this spec)' ).toEqual( REST );
		expect( found.ajax, 'admin-ajax actions of ours (add them to this spec)' ).toEqual( AJAX );
		expect( found.admin_post, 'admin-post actions of ours (add them to this spec)' ).toEqual( ADMIN_POST );
	} );
} );

test.describe( 'Org pain suite: REST refusals', () => {
	test.beforeAll( async ( { requestUtils } ) => {
		await setPluginStatus( requestUtils, 'active' );
		securityProbe( 'on' );
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		wpCli( `user create ${ SUBSCRIBER } ${ SUBSCRIBER }@example.com --role=subscriber --user_pass=${ SUBSCRIBER_PASSWORD }` );
	} );

	test.afterAll( () => {
		wpCli( `user delete ${ SUBSCRIBER } --yes` );
		securityProbe( 'off' );
	} );

	async function nonceFor( request: APIRequestContext ): Promise< string > {
		const probe = ( await ( await request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=wp_rest' ) ).json() ) as Probe;
		return probe.nonce;
	}

	async function call( request: APIRequestContext, nonce: string | null ): Promise< number[] > {
		const statuses: number[] = [];
		for ( const { method, path, data } of CALLS ) {
			const headers: Record< string, string > = nonce === null ? {} : { 'X-WP-Nonce': nonce };
			const response = await request.fetch( `/?rest_route=${ path }`, { method, headers, data } );
			statuses.push( response.status() );
		}
		return statuses;
	}

	// What an administrator with a valid nonce reads; a refused call must leave it as it was.
	async function state( request: APIRequestContext ): Promise< string > {
		const response = await request.get( `/?rest_route=${ NS }/log`, { headers: { 'X-WP-Nonce': await nonceFor( request ) } } );
		expect( response.status() ).toBe( 200 );
		return JSON.stringify( await response.json() ) + wpCli( 'plugin list --format=csv --fields=name,version,status' );
	}

	test( 'refuse a visitor, a subscriber, and an administrator without a valid nonce', async ( { page, browser } ) => {
		const admin = page.request;
		const before = await state( admin );

		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		expect( await call( visitor.request, null ), 'anonymous' ).toEqual( [ 401, 401, 401 ] );
		await visitor.close();

		const subscriberContext = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const subscriberPage = await subscriberContext.newPage();
		await submitLoginForm( subscriberPage, SUBSCRIBER, SUBSCRIBER_PASSWORD );
		const subscriberNonce = await nonceFor( subscriberContext.request );
		expect( subscriberNonce, 'the subscriber has their own nonce' ).not.toBe( '' );
		expect( await call( subscriberContext.request, subscriberNonce ), 'a subscriber with their own nonce' ).toEqual( [ 403, 403, 403 ] );
		await subscriberContext.close();

		// Without a nonce, core treats the cookie as logged out; with a wrong one it refuses the cookie.
		expect( await call( admin, null ), 'administrator, no nonce' ).toEqual( [ 401, 401, 401 ] );
		expect( await call( admin, 'wrong' ), 'administrator, wrong nonce' ).toEqual( [ 403, 403, 403 ] );

		expect( await state( admin ), 'nothing changed' ).toBe( before );
	} );
} );
