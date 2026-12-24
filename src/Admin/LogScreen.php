<?php
/**
 * Tools → Activity Log: browse, search and filter the events (F2).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Pruner;
use Performant\ActivityLog\Store;
use Performant\ActivityLog\StoreSchema;

/**
 * The log screen, server-rendered, with Log, Settings and Support tabs (SettingsScreen and
 * SupportScreen print the other two).
 * The Log tab: LogFilters above, LogTable, then WordPress's paging links. Five queries a view (the
 * failed-write option, the table check, the rows, the count, the user list; SPEC §8). When the
 * table is missing, this screen alone shows a notice with Repair (Must never 6); a failed write
 * shows here alone too (WriteErrorNotice), until dismissed. Hooked in the admin only; its assets
 * load on this screen only.
 */
final class LogScreen {

	public const SLUG     = 'perflog';
	public const HANDLE   = 'perflog-admin-log';
	public const PER_PAGE = 50;

	private const REPAIR_ACTION = 'perflog_repair';
	private const REPAIRED_ARG  = 'perflog_repaired';

	/**
	 * The screen's hook suffix, set when the menu is added.
	 *
	 * @var string
	 */
	private string $hook_suffix = '';

	/**
	 * Register the WordPress hooks.
	 */
	public function hook(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_' . self::REPAIR_ACTION, array( $this, 'repair' ) );
		add_action( 'admin_post_' . WriteErrorNotice::DISMISS_ACTION, array( WriteErrorNotice::class, 'dismiss' ) );
		add_action( 'admin_post_' . ExportHandler::ACTION, array( ExportHandler::class, 'download' ) );
	}

	/**
	 * The capability that may see the log (SPEC §10), `manage_options` unless filtered.
	 */
	public static function capability(): string {
		/**
		 * Filters the capability needed to view the activity log.
		 *
		 * @param mixed $capability A capability name; default `manage_options`.
		 */
		$capability = apply_filters( 'perflog_view_capability', 'manage_options' );
		return is_string( $capability ) && '' !== $capability ? $capability : 'manage_options';
	}

	/**
	 * Add the Tools submenu.
	 */
	public function add_menu(): void {
		$suffix            = add_management_page(
			__( 'Activity Log', 'performant-activity-log' ),
			__( 'Activity Log', 'performant-activity-log' ),
			self::capability(),
			self::SLUG,
			array( $this, 'render' )
		);
		$this->hook_suffix = is_string( $suffix ) ? $suffix : '';
	}

	/**
	 * Load the style and script on this screen only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( '' === $this->hook_suffix || $hook_suffix !== $this->hook_suffix ) {
			return;
		}
		wp_enqueue_style( self::HANDLE, plugins_url( 'assets/css/admin-log.css', PERFLOG_FILE ), array(), PERFLOG_VERSION );
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/admin-log.js', PERFLOG_FILE ),
			array(),
			PERFLOG_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Print the screen.
	 */
	public function render(): void {
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="wrap perflog">';
		printf( '<h1>%s</h1>', esc_html__( 'Activity Log', 'performant-activity-log' ) );
		WriteErrorNotice::render();
		$tab = SettingsScreen::is_current() ? SettingsScreen::TAB : ( SupportScreen::is_current() ? SupportScreen::TAB : '' );
		$this->render_tabs( $tab );
		if ( SettingsScreen::TAB === $tab ) {
			( new SettingsScreen() )->render();
		} elseif ( SupportScreen::TAB === $tab ) {
			( new SupportScreen() )->render();
		} elseif ( Store::exists() ) {
			$this->render_log();
		} else {
			$this->render_missing();
		}
		echo '</div>';
	}

	/**
	 * Print the Log, Settings and Support tabs, WordPress's nav-tab-wrapper.
	 *
	 * @param string $tab The current tab's `tab` value, '' for the Log.
	 */
	private function render_tabs( string $tab ): void {
		$tabs = array(
			array( LogFilters::url(), __( 'Log', 'performant-activity-log' ), '' === $tab ),
			array( SettingsScreen::url(), __( 'Settings', 'performant-activity-log' ), SettingsScreen::TAB === $tab ),
			array( SupportScreen::url(), __( 'Support', 'performant-activity-log' ), SupportScreen::TAB === $tab ),
		);
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $tabs as [ $url, $label, $current ] ) {
			printf(
				'<a class="nav-tab%s" href="%s"%s>%s</a>',
				$current ? ' nav-tab-active' : '',
				esc_url( $url ),
				$current ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Admin-post handler for Repair: create the table again, then back to the screen. When the
	 * database refuses, say why and what to do (design-guidance #14).
	 */
	public function repair(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::REPAIR_ACTION );
		if ( ! StoreSchema::install() ) {
			$reason = StoreSchema::install_error();
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: the database's error message. */
						__( 'The log table could not be created. The database said: %s. Ask your host to check that the site\'s database user can create tables, then go back and press Repair.', 'performant-activity-log' ),
						'' === $reason ? __( 'no reason given', 'performant-activity-log' ) : $reason
					)
				) . ' ' . wp_kses_post( self::help_link() ),
				esc_html__( 'Activity Log', 'performant-activity-log' ),
				array(
					'response'  => 500,
					'back_link' => true,
				)
			);
		}
		wp_safe_redirect( add_query_arg( self::REPAIRED_ARG, '1', LogFilters::url() ) );
		exit;
	}

	/**
	 * "Need help? Copy diagnostics and paste them into a support request.", with "Copy diagnostics"
	 * linking to the Support tab: the fix our error messages end with (STANDARDS §8.1). Escaped HTML.
	 */
	public static function help_link(): string {
		return sprintf(
			/* translators: %s: a link, "Copy diagnostics", to the Support tab. */
			esc_html__( 'Need help? %s and paste them into a support request.', 'performant-activity-log' ),
			sprintf( '<a href="%s">%s</a>', esc_url( SupportScreen::url() ), esc_html__( 'Copy diagnostics', 'performant-activity-log' ) )
		);
	}

	/**
	 * Print the filters, the events and the paging links.
	 */
	private function render_log(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only shows a message.
		if ( isset( $_GET[ self::REPAIRED_ARG ] ) ) {
			printf( '<div class="notice notice-success inline"><p>%s</p></div>', esc_html__( 'The log table is back.', 'performant-activity-log' ) );
		}
		$filters = LogFilters::from_request();
		$result  = Store::query( $filters->query_args() );
		$this->render_status( $result, $filters->is_filtered() );
		$filters->render( Store::users() );
		ExportHandler::render_buttons( $filters, $result['total'] );
		LogTable::render( $result['rows'], $filters->is_filtered() );
		$this->render_pages( $result['total'], $filters );
	}

	/**
	 * Print the status line: the events in the log and the oldest, then the last prune. The count and
	 * the oldest come from the table's own query (no extra one, SPEC §8): the oldest only when the
	 * whole log is on this page, since the rows run newest first. A filtered view says nothing of the
	 * log's size. On a network, the main site only, where the prune runs for every site.
	 *
	 * @param array{rows: array<int, array<string, mixed>>, total: int} $result   The table's query.
	 * @param bool                                                      $filtered Whether a filter is set.
	 */
	private function render_status( array $result, bool $filtered ): void {
		if ( ! is_main_site() ) {
			return;
		}
		$parts = array();
		if ( ! $filtered ) {
			/* translators: %s: number of events, already formatted. */
			$parts[] = sprintf( _n( '%s event', '%s events', $result['total'], 'performant-activity-log' ), number_format_i18n( $result['total'] ) );
			$last    = end( $result['rows'] );
			if ( is_array( $last ) && $result['total'] <= self::PER_PAGE && is_string( $last['ts'] ?? null ) ) {
				/* translators: %s: date of the oldest event. */
				$parts[] = sprintf( __( 'oldest %s', 'performant-activity-log' ), wp_date( 'j F Y', (int) strtotime( $last['ts'] . ' UTC' ) ) );
			}
		}
		$status = Pruner::status();
		if ( null === $status ) {
			$parts[] = __( 'not pruned yet', 'performant-activity-log' );
		} else {
			$parts[] = sprintf(
				/* translators: 1: how long ago, such as "2 hours", 2: number of events deleted. */
				__( 'last pruned %1$s ago (deleted %2$s)', 'performant-activity-log' ),
				human_time_diff( $status['last_run'] ),
				number_format_i18n( $status['deleted'] )
			);
		}
		$text = implode( ', ', $parts );
		printf( '<p class="perflog-prune-status">%s</p>', esc_html( ucfirst( $text ) ) );
	}

	/**
	 * Print the number of events and WordPress's paging links.
	 *
	 * @param int        $total   Matching events.
	 * @param LogFilters $filters The filters, for the links.
	 */
	private function render_pages( int $total, LogFilters $filters ): void {
		if ( 0 === $total ) {
			return;
		}
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', $filters->current_url() ),
				'format'    => '',
				'current'   => $filters->page(),
				'total'     => (int) ceil( $total / self::PER_PAGE ),
				'prev_text' => __( '&laquo; Previous', 'performant-activity-log' ),
				'next_text' => __( 'Next &raquo;', 'performant-activity-log' ),
			)
		);
		/* translators: %s: number of events, already formatted. */
		$count = sprintf( _n( '%s event', '%s events', $total, 'performant-activity-log' ), number_format_i18n( $total ) );
		printf(
			'<nav class="tablenav perflog-pages" aria-label="%s"><div class="tablenav-pages"><span class="displaying-num">%s</span> %s</div></nav>',
			esc_attr__( 'Log pages', 'performant-activity-log' ),
			esc_html( $count ),
			wp_kses_post( is_string( $links ) ? $links : '' )
		);
	}

	/**
	 * Print the missing-table notice with its Repair button.
	 */
	private function render_missing(): void {
		?>
		<div class="notice notice-error inline perflog-missing">
			<p>
				<?php esc_html_e( 'The log table is missing. Repair creates it again; your settings are kept.', 'performant-activity-log' ); ?>
				<?php
				printf(
					/* translators: %s: a link, "Copy diagnostics", to the Support tab. */
					esc_html__( 'If it stays missing, %s for support.', 'performant-activity-log' ),
					sprintf( '<a href="%s">%s</a>', esc_url( SupportScreen::url() ), esc_html__( 'Copy diagnostics', 'performant-activity-log' ) )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::REPAIR_ACTION ); ?>" />
				<?php wp_nonce_field( self::REPAIR_ACTION ); ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Repair', 'performant-activity-log' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
