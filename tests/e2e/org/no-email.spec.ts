import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { mailCalls, mailLogger, resetSettings, runDueCron } from '../utils/debug-log';
import { submitLoginForm } from '../utils/login';
import { mainFlow, OUR_SCREEN, setPluginStatus } from '../utils/main-flow';

// Org pain suite, no-email (SPEC §5 Must never 3 "Flood the inbox: free sends no email", §3 P3, #121):
// activating the plugin, the main flow (log in, edit a page, open our screen), a burst of failed
// logins, a save on the Settings tab and the due cron events make no wp_mail() call. The test-only
// mu-plugin tests/e2e/fixtures/mail-logger.php short-circuits every wp_mail() on pre_wp_mail, so
// nothing is sent, and notes each call with its call stack. None of these flows makes core send
// mail either, so the whole log must stay empty: a mail core sends because of us is caught too.
const OURS = 'plugins/performant-activity-log/';

test.describe( 'Org pain suite: no email', () => {
	test.describe.configure( { timeout: 300_000 } );

	test.beforeAll( () => {
		resetSettings();
		mailLogger( 'on' );
	} );

	test.afterAll( async ( { requestUtils } ) => {
		mailLogger( 'off' );
		resetSettings();
		await setPluginStatus( requestUtils, 'active' );
		await requestUtils.deleteAllPages();
	} );

	test( 'activation, the main flow, failed logins, a settings save and cron send no email', async ( { browser, page, admin, editor, requestUtils } ) => {
		await setPluginStatus( requestUtils, 'inactive' );
		mailCalls();

		await setPluginStatus( requestUtils, 'active' );
		await mainFlow( { browser, page, admin, editor, requestUtils } );

		// A failed-login burst, as login-events.spec.ts: five wrong passwords for the administrator.
		const visitor = await browser.newContext( { storageState: { cookies: [], origins: [] } } );
		const loginPage = await visitor.newPage();
		for ( let i = 1; i <= 5; i++ ) {
			await submitLoginForm( loginPage, process.env.WP_USERNAME ?? 'admin', `wrong-${ i }` );
			await expect( loginPage.locator( '#login_error' ) ).toBeVisible();
		}
		await visitor.close();

		await page.goto( `${ OUR_SCREEN }&tab=settings` );
		await page.getByLabel( 'Keep events for', { exact: true } ).fill( '30' );
		await page.getByRole( 'button', { name: 'Save Changes' } ).click();
		await expect( page.locator( '.notice-success' ) ).toContainText( 'Settings saved.' );

		runDueCron();

		const calls = mailCalls();
		console.table( calls.map( ( call ) => ( { subject: call.subject, recipients: call.recipients } ) ) );
		const ours = calls.filter( ( call ) => call.callers.some( ( file ) => file.startsWith( OURS ) ) );
		expect( ours, 'wp_mail() calls made from our files (SPEC §5 Must never 3)' ).toEqual( [] );
		expect( calls, 'wp_mail() calls during flows where core sends none either' ).toEqual( [] );
	} );
} );
