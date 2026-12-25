import { test, expect } from '@wordpress/e2e-test-utils-playwright';

// The screen's main flow: create an Editor link, see it once, find it in the list with no token.
test.describe( 'Create a link', () => {
	test.afterAll( async ( { requestUtils } ) => {
		const users = await requestUtils.rest( { path: '/wp/v2/users', params: { search: 'E2E Helper', context: 'edit', roles: 'editor' } } );
		for ( const user of users as { id: number }[] ) {
			await requestUtils.rest( { method: 'DELETE', path: `/wp/v2/users/${ user.id }`, params: { force: true, reassign: 1 } } );
		}
	} );

	test( 'creates an Editor link and lists it', async ( { admin, page } ) => {
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Helper' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();

		await expect( page.getByRole( 'heading', { name: 'Temporary link created' } ) ).toBeVisible();
		await expect( page.getByLabel( 'Sign-in link' ) ).toHaveValue( /action=perftl&t=/ );
		await expect( page.getByRole( 'button', { name: 'Copy link' } ) ).toBeVisible();

		await page.getByRole( 'link', { name: 'Back to Temporary Login' } ).click();
		await expect( page.locator( 'tbody tr', { hasText: 'E2E Helper' } ).first() ).toContainText( 'Active' );
		expect( await page.content() ).not.toContain( 'action=perftl' );
	} );
} );
