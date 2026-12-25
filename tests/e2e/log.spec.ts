import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The Log tab's main flow: a created link shows as a "Link created" row with its id.
test.describe( 'Log tab', () => {
	test.afterAll( async ( { requestUtils } ) => {
		const users = await requestUtils.rest( { path: '/wp/v2/users', params: { search: 'E2E Log', context: 'edit', roles: 'editor' } } );
		for ( const user of users as { id: number }[] ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'shows Link created after a link is made', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Log' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		await expect( page.getByLabel( 'Sign-in link' ) ).toBeVisible();

		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login&tab=log' );
		const row = page.locator( '.wp-list-table tbody tr' ).first();
		await expect( row ).toContainText( 'Link created' );
		await expect( row ).toContainText( /#\d+/ );
	} );
} );
