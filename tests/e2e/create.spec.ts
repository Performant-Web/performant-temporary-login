import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { fakeLanguages, wpCli } from './utils/debug-log';

// The screen's main flow: create an Editor link, see it once, find it in the list with no token.
test.describe( 'Create a link', () => {
	test.afterAll( async ( { requestUtils } ) => {
		fakeLanguages( false );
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

	test( 'the chosen language becomes the temporary user\'s locale', async ( { admin, page } ) => {
		fakeLanguages( true );
		await admin.visitAdminPage( 'users.php', 'page=performant-temporary-login' );
		const language = page.getByLabel( 'Language' );
		await expect( language.locator( 'option:checked' ) ).toHaveText( /site default/i );
		await language.selectOption( 'de_DE' );
		await page.getByLabel( 'Who is it for?' ).fill( 'E2E Helper' );
		await page.getByLabel( 'Role', { exact: true } ).selectOption( 'editor' );
		await page.getByRole( 'button', { name: 'Create link' } ).click();
		await expect( page.getByRole( 'heading', { name: 'Temporary link created' } ) ).toBeVisible();

		const ids = wpCli( "user list --role=editor --search='E2E Helper' --field=ID --orderby=ID --order=DESC" ).trim().split( '\n' );
		expect( wpCli( `user meta get ${ ids[ 0 ] } locale` ).trim() ).toBe( 'de_DE' );
	} );
} );
