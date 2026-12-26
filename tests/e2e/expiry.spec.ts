import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { wpCli } from './utils/debug-log';

// F3 (SPEC §6.2): once a link's expiry passes, a signed-in temporary user is signed out on the next
// request of any kind. Cron does not run here, so this proves the check does not depend on the cleanup.
test.describe( 'Expiry ends a session on the next request', () => {
	test.afterAll( async ( { requestUtils } ) => {
		const users = await requestUtils.rest( { path: '/wp/v2/users', params: { search: 'E2E Expiry', context: 'edit', roles: 'editor' } } );
		for ( const user of users as { id: number }[] ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'the signed-in session ends on AJAX, REST, front end and wp-admin requests', async ( { admin, page, browser } ) => {
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Expiry' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		const url = await page.getByLabel( 'Sign-in link' ).inputValue();
		const linkId = new URL( url ).searchParams.get( 't' )?.split( '.' )[ 0 ] ?? '';
		expect( linkId ).toMatch( /^\d+$/ );

		// A fresh browser, so the admin's session is not the one under test (#56 ends it on a link visit).
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		await visitor.goto( url );
		await Promise.all( [
			visitor.waitForURL( /wp-admin/, { waitUntil: 'domcontentloaded' } ),
			visitor.getByRole( 'button', { name: 'Sign in' } ).click( { noWaitAfter: true } ),
		] );
		await expect( visitor.locator( '#wp-admin-bar-my-account' ) ).toContainText( 'E2E Expiry' );

		// The temporary user's nonces, read from the admin page while the link is still live.
		const adminPage = await visitor.evaluate( () => ( {
			heartbeat: ( window as Window & { heartbeatSettings?: { nonce: string } } ).heartbeatSettings?.nonce ?? '',
			html: document.documentElement.outerHTML,
		} ) );
		const heartbeatNonce = adminPage.heartbeat;
		// REST: core prints it for wp-api-fetch's nonce middleware; the live baseline below proves it works.
		const restNonce = /createNonceMiddleware\(\s*"([a-f0-9]+)"/.exec( adminPage.html )?.[ 1 ] ?? '';
		expect( heartbeatNonce ).toMatch( /^[a-f0-9]+$/ );
		expect( restNonce ).toMatch( /^[a-f0-9]+$/ );

		// Baseline while the link is live: both requests work for the signed-in user, so the later refusals are the expiry.
		const liveAjax = await context.request.post( '/wp-admin/admin-ajax.php', { form: { action: 'heartbeat', _nonce: heartbeatNonce } } );
		expect( await liveAjax.json() ).not.toHaveProperty( 'success', false );
		const liveRest = await context.request.get( '/wp-json/wp/v2/users/me', { headers: { 'X-WP-Nonce': restNonce } } );
		expect( liveRest.ok() ).toBe( true );
		expect( await liveRest.text() ).toContain( 'E2E Expiry' );

		// Expire the link in the database; cron does not run.
		const prefix = wpCli( 'db prefix' ).trim();
		wpCli( `db query "UPDATE ${ prefix }perftl_links SET expires_at = UNIX_TIMESTAMP() - 60 WHERE id = ${ linkId }"` );

		// One order, because the first signed-out request destroys the sessions: AJAX, REST, front end, admin.
		const ajax = await context.request.post( '/wp-admin/admin-ajax.php', { form: { action: 'heartbeat', _nonce: heartbeatNonce } } );
		expect( await ajax.json() ).toMatchObject( { 'wp-auth-check': false } );

		const rest = await context.request.get( '/wp-json/wp/v2/users/me', { headers: { 'X-WP-Nonce': restNonce } } );
		expect( rest.ok() ).toBe( false );
		expect( await rest.text() ).not.toContain( 'E2E Expiry' );

		const front = await context.request.get( '/' );
		expect( await front.text() ).not.toContain( 'id="wpadminbar"' );

		await visitor.goto( '/wp-admin/' );
		await expect( visitor ).toHaveURL( /wp-login\.php/ );
		await context.close();
	} );
} );
