import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The confirm page is a screen's main flow: open, see it spend nothing, sign in, then be refused.
test.describe( 'Sign in with a link', () => {
	test.afterAll( async ( { requestUtils } ) => {
		const users = await requestUtils.rest( { path: '/wp/v2/users', params: { search: 'E2E Signin', context: 'edit', roles: 'editor' } } );
		for ( const user of users as { id: number }[] ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'confirm page, then sign in, then refused as used', async ( { admin, page, browser } ) => {
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Signin' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		const url = await page.getByLabel( 'Sign-in link' ).inputValue();

		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		const response = await visitor.goto( url );
		expect( response?.headers()[ 'cache-control' ] ).toContain( 'no-store' );
		expect( response?.headers()[ 'referrer-policy' ] ).toBe( 'no-referrer' );
		await expect( visitor.getByText( 'Sign in as E2E Signin' ) ).toBeVisible();

		await Promise.all( [
			visitor.waitForURL( /wp-admin/, { waitUntil: 'domcontentloaded' } ),
			visitor.getByRole( 'button', { name: 'Sign in' } ).click( { noWaitAfter: true } ),
		] );
		await expect( visitor.locator( '#wp-admin-bar-my-account' ) ).toContainText( 'E2E Signin' );

		const second = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const again = await second.newPage();
		await again.goto( url );
		await expect( again.getByText( 'This link was already used.' ) ).toBeVisible();
		await context.close();
		await second.close();
	} );
} );
