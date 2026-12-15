<?php
/**
 * Tools → Activity Log → Support: Copy diagnostics (CORE C8), part 2.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Diagnostics;

/**
 * The Support tab of the log screen, which LogScreen prints: the block from Diagnostics::text() in a
 * read-only textarea, printed server-side so it works without JavaScript, and a "Copy diagnostics"
 * button that admin-support.js reveals. The block is built only when this tab is open (SPEC §8).
 */
final class SupportScreen {

	public const TAB    = 'support';
	public const HANDLE = 'perflog-admin-support';

	/**
	 * Register the WordPress hooks.
	 */
	public function hook(): void {
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * The tab's URL.
	 */
	public static function url(): string {
		return add_query_arg( 'tab', self::TAB, LogFilters::url() );
	}

	/**
	 * Whether the current request asks for this tab.
	 */
	public static function is_current(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only picks the tab.
		return isset( $_GET['tab'] ) && self::TAB === $_GET['tab'];
	}

	/**
	 * Load the copy script on this tab only.
	 *
	 * @param string $hook_suffix Current admin page.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( get_plugin_page_hookname( LogScreen::SLUG, 'tools.php' ) !== $hook_suffix || ! self::is_current() ) {
			return;
		}
		wp_enqueue_script(
			self::HANDLE,
			plugins_url( 'assets/js/admin-support.js', PERFLOG_FILE ),
			array( 'wp-a11y' ),
			PERFLOG_VERSION,
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Print the tab. WordPress's menu already refuses users without the capability; this says so
	 * too, in case anything else calls it.
	 */
	public function render(): void {
		if ( ! current_user_can( LogScreen::capability() ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		echo self::markup( Diagnostics::text() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- markup() escapes every part.
	}

	/**
	 * The tab's HTML for a block of text.
	 *
	 * @param string $text The diagnostics block.
	 */
	public static function markup( string $text ): string {
		return sprintf(
			'<h2>%1$s</h2><p>%2$s</p><p><label for="perflog-diagnostics">%3$s</label></p><textarea id="perflog-diagnostics" readonly rows="20" class="large-text code">%4$s</textarea><p><button type="button" class="button button-primary perflog-copy" data-copied="%5$s" data-fallback="%6$s" hidden>%1$s</button></p><p class="perflog-copy-status" aria-live="polite"></p>',
			esc_html__( 'Copy diagnostics', 'performant-activity-log' ),
			esc_html__( 'Paste this into a support request. It has no email addresses, no passwords and no addresses beyond your site\'s domain.', 'performant-activity-log' ),
			esc_html__( 'Diagnostics', 'performant-activity-log' ),
			esc_textarea( $text ),
			esc_attr__( 'Diagnostics copied.', 'performant-activity-log' ),
			esc_attr__( 'Press Ctrl+C (Cmd+C on a Mac) to copy.', 'performant-activity-log' )
		);
	}
}
