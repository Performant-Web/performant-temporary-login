import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The screen's main flow: revoke ends a signed-in session at once and the row shows Revoked.
test.describe( 'Revoke a link', () => {
	test.afterAll( async ( { requestUtils } ) => {
		const users = await requestUtils.rest( { path: '/wp/v2/users', params: { search: 'E2E Revoke', context: 'edit', roles: 'editor' } } );
		for ( const user of users as { id: number }[] ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'signs the second browser out', async ( { admin, page, browser } ) => {
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Revoke' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		const url = await page.getByLabel( 'Sign-in link' ).inputValue();

		// A fresh browser: the project's storage state is the admin, and opening a link while signed in ends that session (#56).
		const context = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const visitor = await context.newPage();
		await visitor.goto( url );
		await Promise.all( [
			visitor.waitForURL( /wp-admin/, { waitUntil: 'domcontentloaded' } ),
			visitor.getByRole( 'button', { name: 'Sign in' } ).click( { noWaitAfter: true } ),
		] );
		await expect( visitor.locator( '#wp-admin-bar-my-account' ) ).toContainText( 'E2E Revoke' );

		await page.getByRole( 'link', { name: 'Back to Temporary Login' } ).click();
		const row = page.locator( 'tbody tr', { hasText: 'E2E Revoke' } ).first();
		await row.getByRole( 'button', { name: 'Revoke' } ).click();
		await expect( page.getByText( 'Link revoked.' ) ).toBeVisible();
		await expect( page.locator( '.wp-list-table tbody tr' ).first() ).toContainText( 'Revoked' );

		await visitor.goto( '/wp-admin/' );
		await expect( visitor ).toHaveURL( /wp-login\.php/ );
		await context.close();
	} );
} );
