import { test, expect } from '@wordpress/e2e-test-utils-playwright';
import { testsCli, wpCli } from '../utils/debug-log';

// Org pain suite, no-churn (SPEC §3 P3, §5 Must never 5, §7 Recorder's default ignore rule, #105):
// an administrator who only looks around the admin, and a WP-Cron run, add no rows to the log. The
// options, transients and meta WordPress and WooCommerce write on their own during those visits are
// churn nobody asked for. Already logged in through the suite's storage state, so no `auth` event.
// The WooCommerce half runs on the `woocommerce` leg of dev-check (WOOCOMMERCE=on); a churn row it finds
// is fixed by cause in Recorder::IGNORED_SETTINGS / IGNORED_SETTING_PREFIXES (#171), never by loosening this.
const PLUGIN = 'performant-activity-log/performant-activity-log';
const SCREENS = [ 'index.php', 'edit.php', 'plugins.php', 'update-core.php', 'site-health.php', 'options-general.php', 'index.php' ];
const WOOCOMMERCE_SCREENS = [ 'admin.php?page=wc-admin', 'admin.php?page=wc-orders', 'edit.php?post_type=shop_order' ];

type Row = { id: string; type: string; action: string; object_type: string; object_id: string; summary: string };

/** The highest event ID so far (0 for an empty table), creating the table if needed. */
function highestId(): number {
	const out = testsCli(
		`wp eval '\\Performant\\ActivityLog\\Store::install(); global $wpdb; echo (int) $wpdb->get_var( "SELECT MAX(id) FROM " . \\Performant\\ActivityLog\\Store::table() );'`
	);
	return Number.parseInt( out.trim(), 10 ) || 0;
}

/** Every row above `id`, oldest first. */
function rowsAbove( id: number ): Row[] {
	const out = testsCli(
		`wp eval 'global $wpdb; echo wp_json_encode( $wpdb->get_results( $wpdb->prepare( "SELECT id, type, action, object_type, object_id, summary FROM " . \\Performant\\ActivityLog\\Store::table() . " WHERE id > %d ORDER BY id", ${ Math.floor( id ) } ), ARRAY_A ) );'`
	);
	return JSON.parse( out.trim() || '[]' ) as Row[];
}

function describeRows( rows: Row[] ): string {
	return rows.map( ( row ) => `#${ row.id } ${ row.type }/${ row.action } ${ row.object_type }:${ row.object_id }: ${ row.summary }` ).join( '\n' );
}

test.describe( 'Org pain suite: no churn', () => {
	test.describe.configure( { timeout: 300_000 } );

	test( 'looking around the admin and a WP-Cron run add no rows to the log', async ( { page, requestUtils } ) => {
		await requestUtils.rest( { method: 'PUT', path: `/wp/v2/plugins/${ PLUGIN }`, data: { status: 'active' } } );
		const woocommerce = wpCli( 'plugin is-active woocommerce && echo yes' ).trim() === 'yes';
		// The HPOS orders screen exists only with HPOS on; the legacy one only with it off.
		const hpos = woocommerce && wpCli( 'option get woocommerce_custom_orders_table_enabled' ).trim() === 'yes';
		const screens = woocommerce ? [ ...SCREENS, WOOCOMMERCE_SCREENS[ 0 ], WOOCOMMERCE_SCREENS[ hpos ? 1 : 2 ] ] : SCREENS;

		// The weekly Site Health check writes F14's one baseline row on a fresh log; run it first (SPEC F14).
		wpCli( 'cron event run wp_site_health_scheduled_check' );
		const before = highestId();
		for ( const screen of screens ) {
			const response = await page.goto( `/wp-admin/${ screen }` );
			expect( response?.status(), `/wp-admin/${ screen }` ).toBeLessThan( 400 );
			// The page's own requests (Site Health's async tests, the dashboard's widgets) finish first.
			await page.waitForLoadState( 'networkidle' );
		}
		wpCli( 'cron event run --due-now' );

		const added = rowsAbove( before );
		expect( added, `churn in the log (SPEC §5 Must never 5):\n${ describeRows( added ) }` ).toEqual( [] );
	} );
} );
