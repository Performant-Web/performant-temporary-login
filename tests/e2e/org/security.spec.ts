import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { securityProbe } from '../utils/debug-log';
import { setPluginStatus } from '../utils/main-flow';

// Org pain suite, security (QUALITY §3, SPEC §13): every entry point of ours refuses anonymous users,
// subscribers and requests without a valid nonce, and nothing changes. An empty plugin has none. The
// PR that adds one (a REST route, an admin-ajax or admin-post action) lists it here and adds its
// refusals: anonymous, a subscriber with their own valid nonce, and the administrator with a missing
// or wrong one. tests/e2e/fixtures/security-probe.php lists our hooks and routes, and gives a user's
// own nonce for an action (`nonce_for`).
const REST: string[] = [];
const AJAX: string[] = [];
const ADMIN_POST: string[] = [ 'admin_post_perftl_create', 'admin_post_perftl_keep_data', 'admin_post_perftl_revoke', 'admin_post_perftl_revoke_all' ];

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

	test( 'perftl_create refuses anonymous requests and a missing nonce', async ( { page, playwright, baseURL, requestUtils } ) => {
		const form = { action: 'perftl_create', name: 'Refused', role: 'editor', expiry: '86400', uses: '1' };
		// Temporary users are created with a `perftl-` login; the admin's REST view shows each user's username.
		const countTemporaryUsers = async (): Promise< number > => {
			const users = ( await requestUtils.rest( { method: 'GET', path: '/wp/v2/users?context=edit&per_page=100&search=perftl-' } ) ) as { username: string }[];
			return users.filter( ( user ) => user.username.startsWith( 'perftl-' ) ).length;
		};
		const before = await countTemporaryUsers();

		const anonymous = await playwright.request.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
		const denied = await anonymous.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
		// Core's admin-post.php answers 400 to an anonymous request: no nopriv handler of ours exists.
		expect( denied.status(), 'anonymous' ).toBe( 400 );
		await anonymous.dispose();

		const noNonce = await page.request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } );
		expect( noNonce.status(), 'administrator without a nonce' ).toBe( 403 );

		expect( await countTemporaryUsers(), 'no temporary user was created' ).toBe( before );
	} );

	for ( const action of [ 'perftl_revoke', 'perftl_revoke_all' ] ) {
		test( `${ action } refuses anonymous, a subscriber and a missing nonce`, async ( { page, playwright, baseURL, requestUtils } ) => {
			// A live link to prove nothing changes.
			await page.goto( '/wp-admin/users.php?page=performant-temporary-login' );
			await page.getByLabel( 'Who is it for?' ).fill( 'Revoke Probe' );
			await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
			await page.getByRole( 'button', { name: 'Create link' } ).click();
			await page.getByRole( 'link', { name: 'Back to Temporary Login' } ).click();
			const row = page.locator( 'tbody tr', { hasText: 'Revoke Probe' } ).first();
			await expect( row ).toContainText( 'Active' );
			const linkId = await row.locator( 'input[name="link_id"]' ).inputValue();
			const form = { action, link_id: linkId };

			const nonceAction = 'perftl_revoke_all' === action ? action : `${ action }_${ linkId }`;
			const probe = await page.request.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceAction }` );
			const adminNonce = ( ( await probe.json() ) as Probe ).nonce;

			const anonymous = await playwright.request.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
			expect( ( await anonymous.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } ) ).status(), 'anonymous' ).toBe( 400 );
			await anonymous.dispose();

			expect( ( await page.request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } ) ).status(), 'no nonce' ).toBe( 403 );
			expect( ( await page.request.post( '/wp-admin/admin-post.php', { form: { ...form, _wpnonce: 'bad' }, maxRedirects: 0 } ) ).status(), 'wrong nonce' ).toBe( 403 );

			const password = 'Sub-' + Date.now() + '-pw!';
			const sub = ( await requestUtils.rest( { method: 'POST', path: '/wp/v2/users', data: { username: `perftl-sub-${ action }`, email: `sub-${ action }@example.com`, password, roles: [ 'subscriber' ] } } ) ) as { id: number };
			const ctx = await playwright.request.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
			await ctx.post( '/wp-login.php', { form: { log: `perftl-sub-${ action }`, pwd: password } } );
			const own = await ctx.get( `/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=${ nonceAction }` );
			const subNonce = ( ( await own.json() ) as Probe ).nonce;
			expect( ( await ctx.post( '/wp-admin/admin-post.php', { form: { ...form, _wpnonce: subNonce }, maxRedirects: 0 } ) ).status(), 'subscriber' ).toBe( 403 );
			await ctx.dispose();
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ sub.id }`, params: { force: true, reassign: 1 } } );

			await page.reload();
			await expect( page.locator( 'tbody tr', { hasText: 'Revoke Probe' } ).first(), 'no link changed state' ).toContainText( 'Active' );
			expect( adminNonce ).not.toBe( '' );

			// Clean up through the real button.
			await page.locator( 'tbody tr', { hasText: 'Revoke Probe' } ).first().getByRole( 'button', { name: 'Revoke' } ).click();
		} );
	}
	test( 'perftl_keep_data refuses anonymous, a subscriber and a missing or wrong nonce', async ( { page, playwright, baseURL, requestUtils } ) => {
		const screen = '/wp-admin/users.php?page=performant-temporary-login';
		const tickBox = page.getByLabel( /Keep the log when the plugin is deleted/ );
		await page.goto( screen );
		await expect( tickBox, 'the tick box starts off' ).not.toBeChecked();

		const form = { action: 'perftl_keep_data', keep_data: '1' };
		const probe = await page.request.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perftl_keep_data' );
		expect( ( ( await probe.json() ) as Probe ).nonce, 'the administrator has a nonce' ).not.toBe( '' );

		const anonymous = await playwright.request.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
		expect( ( await anonymous.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } ) ).status(), 'anonymous' ).toBe( 400 );
		await anonymous.dispose();

		expect( ( await page.request.post( '/wp-admin/admin-post.php', { form, maxRedirects: 0 } ) ).status(), 'no nonce' ).toBe( 403 );
		expect( ( await page.request.post( '/wp-admin/admin-post.php', { form: { ...form, _wpnonce: 'bad' }, maxRedirects: 0 } ) ).status(), 'wrong nonce' ).toBe( 403 );

		const password = 'Sub-' + Date.now() + '-pw!';
		const sub = ( await requestUtils.rest( { method: 'POST', path: '/wp/v2/users', data: { username: 'perftl-sub-keep-data', email: 'sub-keep-data@example.com', password, roles: [ 'subscriber' ] } } ) ) as { id: number };
		const ctx = await playwright.request.newContext( { baseURL: baseURL ?? undefined, storageState: { cookies: [], origins: [] } } );
		await ctx.post( '/wp-login.php', { form: { log: 'perftl-sub-keep-data', pwd: password } } );
		const own = await ctx.get( '/wp-admin/admin-ajax.php?action=e2e_security_probe&nonce_for=perftl_keep_data' );
		const subNonce = ( ( await own.json() ) as Probe ).nonce;
		expect( ( await ctx.post( '/wp-admin/admin-post.php', { form: { ...form, _wpnonce: subNonce }, maxRedirects: 0 } ) ).status(), 'subscriber' ).toBe( 403 );
		await ctx.dispose();
		await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ sub.id }`, params: { force: true, reassign: 1 } } );

		await page.goto( screen );
		await expect( tickBox, 'the setting did not change' ).not.toBeChecked();
	} );
} );
