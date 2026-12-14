<?php
/**
 * Tools → Activity Log: browse, search and filter the events (F2).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

/**
 * The log screen, server-rendered: LogFilters above, LogTable, then WordPress's paging links. Five
 * queries a view (the write-error option, the table check, the rows, the count, the user list;
 * SPEC §8). When the table is missing, this screen alone shows a notice with Repair (Must never 6);
 * a failed write shows here alone too, until dismissed. Hooked in the admin only; its assets load
 * on this screen only.
 */
final class LogScreen {

	public const SLUG     = 'perflog';
	public const HANDLE   = 'perflog-admin-log';
	public const PER_PAGE = 50;

	private const REPAIR_ACTION  = 'perflog_repair';
	private const REPAIRED_ARG   = 'perflog_repaired';
	private const DISMISS_ACTION = 'perflog_dismiss_write_error';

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
		add_action( 'admin_post_' . self::DISMISS_ACTION, array( $this, 'dismiss_write_error' ) );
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
		// One query for the failed write and, on multisite, the super-admin list the capability check reads (SPEC §8).
		wp_prime_network_option_caches( null, array( Recorder::WRITE_ERROR_OPTION, 'site_admins' ) );
		if ( ! current_user_can( self::capability() ) ) {
			return;
		}
		echo '<div class="wrap perflog">';
		printf( '<h1>%s</h1>', esc_html__( 'Activity Log', 'performant-activity-log' ) );
		$this->render_write_error();
		if ( Store::exists() ) {
			$this->render_log();
		} else {
			$this->render_missing();
		}
		echo '</div>';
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
		if ( ! Store::install() ) {
			$reason = Store::install_error();
			wp_die(
				esc_html(
					sprintf(
						/* translators: %s: the database's error message. */
						__( 'The log table could not be created. The database said: %s. Ask your host to check that the site\'s database user can create tables, then go back and press Repair.', 'performant-activity-log' ),
						'' === $reason ? __( 'no reason given', 'performant-activity-log' ) : $reason
					)
				),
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
	 * Admin-post handler for Dismiss on the failed-write notice: forget it, then back to the screen.
	 */
	public function dismiss_write_error(): void {
		if ( ! current_user_can( self::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::DISMISS_ACTION );
		delete_site_option( Recorder::WRITE_ERROR_OPTION );
		wp_safe_redirect( LogFilters::url() );
		exit;
	}

	/**
	 * Print the failed-write notice with its Dismiss button, when a write failed (SPEC §3 P4).
	 */
	private function render_write_error(): void {
		$error = get_site_option( Recorder::WRITE_ERROR_OPTION );
		if ( ! is_array( $error ) ) {
			return;
		}
		$dropped = max( 1, (int) ( $error['dropped'] ?? 1 ) );
		$when    = strtotime( (string) ( $error['ts'] ?? '' ) . ' UTC' );
		$reason  = (string) ( $error['message'] ?? '' );
		$text    = sprintf(
			/* translators: 1: number of events, already formatted; 2: local date and time; 3: the database's error message. */
			_n( '%1$s event could not be saved, most recently on %2$s. The database said: %3$s.', '%1$s events could not be saved, most recently on %2$s. The database said: %3$s.', $dropped, 'performant-activity-log' ),
			number_format_i18n( $dropped ),
			(string) wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), false === $when ? time() : $when ),
			'' === $reason ? __( 'no reason given', 'performant-activity-log' ) : $reason
		);
		?>
		<div class="notice notice-error inline perflog-write-error">
			<p><?php echo esc_html( $text ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::DISMISS_ACTION ); ?>" />
				<?php wp_nonce_field( self::DISMISS_ACTION ); ?>
				<p><button type="submit" class="button"><?php esc_html_e( 'Dismiss', 'performant-activity-log' ); ?></button></p>
			</form>
		</div>
		<?php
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
		$filters->render( Store::users() );
		LogTable::render( $result['rows'], $filters->is_filtered() );
		$this->render_pages( $result['total'], $filters );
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
			<p><?php esc_html_e( 'The log table is missing. Repair creates it again; your settings are kept.', 'performant-activity-log' ); ?></p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::REPAIR_ACTION ); ?>" />
				<?php wp_nonce_field( self::REPAIR_ACTION ); ?>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Repair', 'performant-activity-log' ); ?></button></p>
			</form>
		</div>
		<?php
	}
}
