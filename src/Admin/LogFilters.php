<?php
/**
 * The log screen's filters: read from the URL, turned into Store::query() arguments, printed as a form.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use Performant\ActivityLog\Recorder;

/**
 * The GET form above the log (F2): search, user, type, a local date range, and the object filter
 * that an event's details link to. Every value is validated here; anything else is ignored.
 */
final class LogFilters {

	/**
	 * The filter values as strings, '' when not set: s, user_id, type, object_type, object_id, from, to.
	 *
	 * @var array<string, string>
	 */
	private array $values;

	/**
	 * The requested page, from 1.
	 *
	 * @var int
	 */
	private int $page;

	/**
	 * The option whose history is shown (SettingsHistory), '' for none.
	 *
	 * @var string
	 */
	private string $history;

	/**
	 * Read the filters from a request.
	 *
	 * @param array<string, mixed> $request Unslashed GET parameters.
	 */
	public function __construct( array $request ) {
		$text          = static fn( string $key, int $length ): string => mb_substr( sanitize_text_field( is_string( $request[ $key ] ?? null ) ? $request[ $key ] : '' ), 0, $length );
		$this->values  = array(
			's'           => $text( 's', 255 ),
			'user_id'     => self::matching( '/^\d{1,20}$/', $text( 'user_id', 20 ) ),
			'type'        => self::matching( '/^[a-z0-9_-]{1,40}$/', $text( 'type', 40 ) ),
			'object_type' => $text( 'object_type', 40 ),
			'object_id'   => $text( 'object_id', 191 ),
			'from'        => self::date( $text( 'from', 10 ) ),
			'to'          => self::date( $text( 'to', 10 ) ),
		);
		$this->history = SettingsHistory::option_from( $request );
		if ( '' !== $this->history ) {
			$this->values['object_type'] = 'option';
			$this->values['object_id']   = $this->history;
		}
		$this->page = max( 1, (int) ( is_scalar( $request['paged'] ?? null ) ? $request['paged'] : 1 ) );
	}

	/**
	 * The filters of the current request.
	 */
	public static function from_request(): self {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A read-only view; the constructor validates each value.
		return new self( wp_unslash( $_GET ) );
	}

	/**
	 * Store::query() arguments: the filters, local dates as a UTC range, and the page.
	 *
	 * @return array<string, int|string>
	 */
	public function query_args(): array {
		$args = array(
			'search'      => $this->values['s'],
			'type'        => $this->values['type'],
			'object_type' => $this->values['object_type'],
			'object_id'   => $this->values['object_id'],
			'page'        => $this->page,
			'per_page'    => LogScreen::PER_PAGE,
		);
		if ( '' !== $this->values['user_id'] ) {
			$args['user_id'] = (int) $this->values['user_id'];
		}
		if ( '' !== $this->values['from'] ) {
			$args['since'] = get_gmt_from_date( $this->values['from'] . ' 00:00:00' );
		}
		if ( '' !== $this->values['to'] ) {
			$args['until'] = get_gmt_from_date( $this->values['to'] . ' 23:59:59' );
		}
		return array_filter( $args, static fn( $value ): bool => '' !== $value );
	}

	/**
	 * Whether any filter is set.
	 */
	public function is_filtered(): bool {
		return array() !== array_filter( $this->values, static fn( string $value ): bool => '' !== $value );
	}

	/**
	 * The validated filter values, '' when not set: s, user_id, type, object_type, object_id, from, to.
	 *
	 * @return array<string, string>
	 */
	public function values(): array {
		return $this->values;
	}

	/**
	 * The option whose history is shown, '' when this is not a history view.
	 */
	public function history(): string {
		return $this->history;
	}

	/**
	 * The page asked for.
	 */
	public function page(): int {
		return $this->page;
	}

	/**
	 * The screen's URL with these filters, without the page number.
	 */
	public function current_url(): string {
		if ( '' === $this->history ) {
			return self::url( $this->values );
		}
		$values = $this->values;
		unset( $values['object_type'], $values['object_id'] );
		return self::url( $values + array( SettingsHistory::ARG => $this->history ) );
	}

	/**
	 * The screen's URL with the given filters. Not escaped.
	 *
	 * @param array<string, int|string> $values Filter => value; empty values are left out.
	 */
	public static function url( array $values = array() ): string {
		$values = array_filter( $values, static fn( $value ): bool => '' !== (string) $value );
		return add_query_arg( rawurlencode_deep( $values ), admin_url( 'tools.php?page=' . LogScreen::SLUG ) );
	}

	/**
	 * Print the form.
	 *
	 * @param array<int, string[]> $users User ID => labels, from Store::users().
	 */
	public function render( array $users ): void {
		$user_options = array();
		foreach ( $users as $user_id => $labels ) {
			$user_options[ (string) $user_id ] = implode( ', ', array_unique( $labels ) );
		}
		$types = array_unique( array_filter( array_merge( Recorder::TYPES, array( $this->values['type'] ) ) ) );
		?>
		<form method="get" action="<?php echo esc_url( admin_url( 'tools.php' ) ); ?>" class="perflog-filters" role="search">
			<input type="hidden" name="page" value="<?php echo esc_attr( LogScreen::SLUG ); ?>" />
			<?php $this->hidden_filters(); ?>
			<span class="perflog-filter">
				<label for="perflog-s"><?php esc_html_e( 'Search the log', 'performant-activity-log' ); ?></label>
				<input type="search" id="perflog-s" name="s" value="<?php echo esc_attr( $this->values['s'] ); ?>" />
			</span>
			<?php $this->select( 'user_id', __( 'User', 'performant-activity-log' ), $user_options ); ?>
			<?php $this->select( 'type', __( 'Type', 'performant-activity-log' ), array_combine( $types, $types ) ); ?>
			<?php $this->date_input( 'from', __( 'From', 'performant-activity-log' ) ); ?>
			<?php $this->date_input( 'to', __( 'To', 'performant-activity-log' ) ); ?>
			<button type="submit" class="button"><?php esc_html_e( 'Filter', 'performant-activity-log' ); ?></button>
			<?php if ( $this->is_filtered() ) : ?>
				<a class="perflog-clear" href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Clear filters', 'performant-activity-log' ); ?></a>
			<?php endif; ?>
		</form>
		<?php if ( '' !== $this->history ) : ?>
			<p class="perflog-object-filter">
				<?php
				/* translators: %s: the name of a setting (an option). */
				echo esc_html( sprintf( __( 'History of the setting %s.', 'performant-activity-log' ), $this->history ) );
				?>
			</p>
		<?php elseif ( '' !== $this->values['object_type'] ) : ?>
			<p class="perflog-object-filter">
				<?php
				/* translators: 1: object type, such as post. 2: object ID. */
				echo esc_html( sprintf( __( 'Showing everything for %1$s %2$s.', 'performant-activity-log' ), $this->values['object_type'], $this->values['object_id'] ) );
				?>
			</p>
		<?php endif; ?>
		<?php
	}

	/**
	 * Print a labelled select with an "All" option.
	 *
	 * @param string                    $name    Filter name.
	 * @param string                    $label   Visible label.
	 * @param array<int|string, string> $options Value => text.
	 */
	private function select( string $name, string $label, array $options ): void {
		printf( '<span class="perflog-filter"><label for="perflog-%1$s">%2$s</label><select id="perflog-%1$s" name="%1$s">', esc_attr( $name ), esc_html( $label ) );
		printf( '<option value="">%s</option>', esc_html__( 'All', 'performant-activity-log' ) );
		foreach ( $options as $value => $text ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( (string) $value ), selected( (string) $value, $this->values[ $name ], false ), esc_html( $text ) );
		}
		echo '</select></span>';
	}

	/**
	 * Print a labelled date input.
	 *
	 * @param string $name  Filter name.
	 * @param string $label Visible label.
	 */
	private function date_input( string $name, string $label ): void {
		printf(
			'<span class="perflog-filter"><label for="perflog-%1$s">%2$s</label><input type="date" id="perflog-%1$s" name="%1$s" value="%3$s" /></span>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $this->values[ $name ] )
		);
	}

	/**
	 * Print the hidden inputs that keep the object filter, or the history view, when searching.
	 */
	private function hidden_filters(): void {
		if ( '' !== $this->history ) {
			printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( SettingsHistory::ARG ), esc_attr( $this->history ) );
			return;
		}
		$this->hidden( 'object_type' );
		$this->hidden( 'object_id' );
	}

	/**
	 * Print a hidden input for a set filter, so searching keeps it.
	 *
	 * @param string $name Filter name.
	 */
	private function hidden( string $name ): void {
		if ( '' !== $this->values[ $name ] ) {
			printf( '<input type="hidden" name="%s" value="%s" />', esc_attr( $name ), esc_attr( $this->values[ $name ] ) );
		}
	}

	/**
	 * The value when it matches the pattern, else ''.
	 *
	 * @param string $pattern Regular expression.
	 * @param string $value   Value.
	 */
	private static function matching( string $pattern, string $value ): string {
		return 1 === preg_match( $pattern, $value ) ? $value : '';
	}

	/**
	 * A real `Y-m-d` date, else ''.
	 *
	 * @param string $value Value.
	 */
	private static function date( string $value ): string {
		$parts = explode( '-', $value );
		$valid = 1 === preg_match( '/^\d{4}-\d{2}-\d{2}$/', $value ) && checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] );
		return $valid ? $value : '';
	}
}
