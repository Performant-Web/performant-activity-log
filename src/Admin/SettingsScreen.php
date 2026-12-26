<?php
/**
 * Tools → Activity Log → Settings: the retention fields (F3), the Dashboard widget switch (F2), the
 * IP addresses choice (F4), the ignored settings (Must never 5), the weekly summary (F8) and the
 * keep-on-uninstall switch (§10).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Settings;
use Performant\ActivityLog\WeeklySummary;

/**
 * The Settings tab of the log screen, which LogScreen prints, and its save handler: a nonced POST to
 * admin-post.php that stores the valid values through Settings::update() and comes back with
 * WordPress's settings notices, shown on this tab only. On multisite the settings are network-wide:
 * saving also needs `manage_network_options`, and other admins see the fields read-only.
 */
final class SettingsScreen {

	public const TAB         = 'settings';
	public const SAVE_ACTION = 'perflog_save_settings';

	/**
	 * Register the WordPress hooks.
	 */
	public function hook(): void {
		add_action( 'admin_post_' . self::SAVE_ACTION, array( $this, 'save' ) );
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
	 * Whether the current user may change the settings, not only see them.
	 */
	public static function can_save(): bool {
		return current_user_can( LogScreen::capability() ) && ( ! is_multisite() || current_user_can( 'manage_network_options' ) );
	}

	/**
	 * Admin-post handler: check, save, then back to the tab with the notices.
	 */
	public function save(): void {
		if ( ! self::can_save() ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'performant-activity-log' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::SAVE_ACTION );

		$input = array();
		foreach ( array_keys( Settings::DEFAULTS ) as $key ) {
			if ( isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ) {
				// Settings::update() accepts digits, or names of a-z 0-9 _ - * . one per line, only.
				$input[ $key ] = sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		$errors = Settings::update( $input );
		// The weekly summary's event follows its switch (F8), on the main site.
		WeeklySummary::sync();
		foreach ( $errors as $key => $message ) {
			add_settings_error( Settings::OPTION, $key, $message, 'error' );
		}
		if ( array() === $errors ) {
			add_settings_error( Settings::OPTION, 'saved', __( 'Settings saved.', 'performant-activity-log' ), 'success' );
		}
		// As options.php does: settings_errors() on the tab reads them back once.
		set_transient( 'settings_errors', get_settings_errors(), 30 );
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', self::url() ) );
		exit;
	}

	/**
	 * Print the tab: the notices of the last save, then the form.
	 */
	public function render(): void {
		settings_errors( Settings::OPTION );
		$values   = Settings::all();
		$editable = self::can_save();
		if ( ! $editable ) {
			printf( '<p>%s</p>', esc_html__( 'These settings apply to the whole network. Only a network administrator can change them.', 'performant-activity-log' ) );
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE_ACTION ); ?>" />
			<?php wp_nonce_field( self::SAVE_ACTION ); ?>
			<table class="form-table" role="presentation">
				<?php
				$this->field( 'retention_days', __( 'Keep events for', 'performant-activity-log' ), __( 'days', 'performant-activity-log' ), $values['retention_days'], $editable );
				$this->field( 'max_rows', __( 'Keep at most', 'performant-activity-log' ), __( 'events', 'performant-activity-log' ), $values['max_rows'], $editable );
				?>
			</table>
			<p class="description"><?php esc_html_e( 'A daily clean-up removes events older than this, and the oldest events beyond the limit.', 'performant-activity-log' ); ?></p>
			<table class="form-table" role="presentation">
				<?php
				$this->switch_field( 'dashboard_widget', __( 'Dashboard', 'performant-activity-log' ), __( 'Show recent activity on the Dashboard', 'performant-activity-log' ), $values['dashboard_widget'], $editable );
				$this->ip_field( $values['ip_addresses'], $editable );
				$this->ignored_field( $values['ignored_options'], $editable );
				$this->recorded_field( $values['recorded_options'], $editable );
				$this->summary_field( $values['weekly_summary'], $values['summary_email'], $editable );
				$this->switch_field(
					'keep_log',
					__( 'When the plugin is deleted', 'performant-activity-log' ),
					__( 'Keep the activity log when the plugin is deleted', 'performant-activity-log' ),
					$values['keep_log'],
					$editable,
					__( "Off: deleting the plugin deletes the log and its settings. This can't be undone.", 'performant-activity-log' )
				);
				?>
			</table>
			<?php
			if ( $editable ) {
				submit_button();
			}
			?>
		</form>
		<?php
	}

	/**
	 * Print one number field as a form-table row.
	 *
	 * @param string $key      The field's name, a Settings key.
	 * @param string $label    The label.
	 * @param string $unit     The unit after the field.
	 * @param int    $value    The current value.
	 * @param bool   $editable False to print it read-only.
	 */
	private function field( string $key, string $label, string $unit, int $value, bool $editable ): void {
		[ $min, $max ] = Settings::BOUNDS[ $key ];
		$id            = 'perflog-' . str_replace( '_', '-', $key );
		$range         = sprintf(
			/* translators: 1: smallest accepted number, 2: largest, 3: the default. */
			__( 'From %1$s to %2$s. Default: %3$s.', 'performant-activity-log' ),
			number_format_i18n( $min ),
			number_format_i18n( $max ),
			number_format_i18n( (int) Settings::DEFAULTS[ $key ] )
		);
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="number" class="small-text" id="%1$s" name="%3$s" value="%4$d" min="%5$d" max="%6$d" step="1" aria-describedby="%1$s-range"%7$s /> %8$s<p class="description" id="%1$s-range">%9$s</p></td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $key ),
			(int) $value,
			(int) $min,
			(int) $max,
			$editable ? '' : ' readonly',
			esc_html( $unit ),
			esc_html( $range )
		);
	}

	/**
	 * Print the "IP addresses" choice (F4) as a form-table row of radio buttons in a fieldset.
	 *
	 * @param int  $value    The current value, a Settings::IP_* constant.
	 * @param bool $editable False to print it read-only.
	 */
	private function ip_field( int $value, bool $editable ): void {
		$choices = array(
			Settings::IP_FULL       => __( 'Store in full (default)', 'performant-activity-log' ),
			Settings::IP_ANONYMISED => __( 'Anonymise: keep the network only (203.0.113.0, or the first half of an IPv6 address)', 'performant-activity-log' ),
			Settings::IP_NONE       => __( "Don't store", 'performant-activity-log' ),
		);
		$heading = __( 'IP addresses', 'performant-activity-log' );
		printf( '<tr><th scope="row">%1$s</th><td><fieldset aria-describedby="perflog-ip-addresses-note"><legend class="screen-reader-text">%1$s</legend>', esc_html( $heading ) );
		foreach ( $choices as $choice => $label ) {
			printf(
				'<label><input type="radio" name="ip_addresses" value="%1$d"%2$s%3$s /> %4$s</label><br />',
				(int) $choice,
				checked( $choice, $value, false ),
				$editable ? '' : ' disabled',
				esc_html( $label )
			);
		}
		printf(
			'</fieldset><p class="description" id="perflog-ip-addresses-note">%s</p></td></tr>',
			esc_html__( 'Applies to new events. Events already in the log keep their addresses until they are pruned or erased.', 'performant-activity-log' )
		);
	}

	/**
	 * Print one on/off switch as a form-table row. The hidden 0 comes first, so an unticked box
	 * still sends the field and is saved as off.
	 *
	 * @param string $key      The field's name, a Settings key.
	 * @param string $heading  The row's heading.
	 * @param string $label    The checkbox's label.
	 * @param int    $value    The current value, 0 or 1.
	 * @param bool   $editable False to print it read-only.
	 * @param string $help     Help text under the checkbox, or ''.
	 */
	private function switch_field( string $key, string $heading, string $label, int $value, bool $editable, string $help = '' ): void {
		$id = 'perflog-' . str_replace( '_', '-', $key );
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s" value="0" /><label for="%3$s"><input type="checkbox" id="%3$s" name="%2$s" value="1"%4$s%5$s%6$s /> %7$s</label>%8$s</td></tr>',
			esc_html( $heading ),
			esc_attr( $key ),
			esc_attr( $id ),
			checked( 1, $value, false ),
			$editable ? '' : ' disabled',
			'' === $help ? '' : ' aria-describedby="' . esc_attr( $id . '-help' ) . '"',
			esc_html( $label ),
			'' === $help ? '' : '<p class="description" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $help ) . '</p>'
		);
	}

	/**
	 * Print the weekly summary (F8) as one form-table row: the switch, then the address, which
	 * shows the effective admin email as its placeholder when empty.
	 *
	 * @param int    $on       The switch, 0 or 1.
	 * @param string $email    The saved address, or ''.
	 * @param bool   $editable False to print it read-only.
	 */
	private function summary_field( int $on, string $email, bool $editable ): void {
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="weekly_summary" value="0" /><label for="perflog-weekly-summary"><input type="checkbox" id="perflog-weekly-summary" name="weekly_summary" value="1"%2$s%3$s /> %4$s</label><p><label for="perflog-summary-email">%5$s</label><br /><input type="email" class="regular-text" id="perflog-summary-email" name="summary_email" value="%6$s" placeholder="%7$s" maxlength="%8$d" aria-describedby="perflog-summary-email-help"%9$s /></p><p class="description" id="perflog-summary-email-help">%10$s</p></td></tr>',
			esc_html__( 'Weekly summary', 'performant-activity-log' ),
			checked( 1, $on, false ),
			$editable ? '' : ' disabled',
			esc_html__( 'Email a weekly summary of the log', 'performant-activity-log' ),
			esc_html__( 'Send to', 'performant-activity-log' ),
			esc_attr( $email ),
			esc_attr( '' === $email ? Settings::summary_address() : '' ),
			(int) Settings::MAX_EMAIL,
			$editable ? '' : ' readonly',
			esc_html__( "Once a week, in plain text: events by type, failed logins, the most active users, and plugins and themes changed. A week with no events sends nothing. Empty: the site's admin email.", 'performant-activity-log' )
		);
	}

	/**
	 * Print the ignored settings as a form-table row: one name per line, then the built-in rule,
	 * read-only and built from the Recorder's own lists so the text never drifts from the rule.
	 *
	 * @param string[] $names    The saved names.
	 * @param bool     $editable False to print it read-only.
	 */
	private function ignored_field( array $names, bool $editable ): void {
		$code = static fn( string $name ): string => '<code>' . esc_html( $name ) . '</code>';
		$rule = array_merge(
			Recorder::IGNORED_SETTINGS,
			array_map( static fn( $prefix ) => $prefix . '*', Recorder::IGNORED_SETTING_PREFIXES ),
			array_map( static fn( $suffix ) => '*' . $suffix, Recorder::IGNORED_SETTING_SUFFIXES )
		);
		$help = sprintf(
			/* translators: %s: the most names accepted. */
			__( 'Changes to these settings are not logged. One option name per line; * matches any characters, as in my_plugin_cache_*. Up to %s names.', 'performant-activity-log' ),
			number_format_i18n( Settings::MAX_IGNORED )
		);
		$label = __( 'Always ignored, as churn or this plugin\'s own writes:', 'performant-activity-log' );
		printf(
			'<tr><th scope="row"><label for="perflog-ignored-options">%1$s</label></th><td><textarea id="perflog-ignored-options" name="ignored_options" class="large-text code" rows="5" spellcheck="false" aria-describedby="perflog-ignored-options-help perflog-ignored-options-rule"%2$s>%3$s</textarea><p class="description" id="perflog-ignored-options-help">%4$s</p><p class="description" id="perflog-ignored-options-rule">%5$s %6$s</p></td></tr>',
			esc_html__( 'Ignored settings', 'performant-activity-log' ),
			$editable ? '' : ' readonly',
			esc_textarea( implode( "\n", $names ) ),
			esc_html( $help ),
			esc_html( $label ),
			wp_kses( implode( ', ', array_map( $code, $rule ) ), array( 'code' => array() ) )
		);
	}

	/**
	 * Print "Only record these settings" as a form-table row: one name per line, under the ignored list.
	 *
	 * @param string[] $names    The saved names.
	 * @param bool     $editable False to print it read-only.
	 */
	private function recorded_field( array $names, bool $editable ): void {
		printf(
			'<tr><th scope="row"><label for="perflog-recorded-options">%1$s</label></th><td><textarea id="perflog-recorded-options" name="recorded_options" class="large-text code" rows="3" spellcheck="false" aria-describedby="perflog-recorded-options-help"%2$s>%3$s</textarea><p class="description" id="perflog-recorded-options-help">%4$s</p></td></tr>',
			esc_html__( 'Only record these settings', 'performant-activity-log' ),
			$editable ? '' : ' readonly',
			esc_textarea( implode( "\n", $names ) ),
			esc_html__( 'Leave empty to record every setting that is not ignored.', 'performant-activity-log' )
		);
	}
}
