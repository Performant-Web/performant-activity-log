<?php
/**
 * REST API: read-only access to the log (F18).
 *
 * @package Performant\ActivityLog\Rest
 */

namespace Performant\ActivityLog\Rest;

use Performant\ActivityLog\Admin\LogScreen;
use Performant\ActivityLog\Admin\RoleFilter;
use Performant\ActivityLog\Export;
use Performant\ActivityLog\Recorder;
use Performant\ActivityLog\Store;

/**
 * `GET /performant-log/v1/events` and `/events/<id>`, newest first, through Store::query() only.
 * Nothing is writable and a read records nothing. Each item is Export::item(), so the REST API
 * and the export never drift.
 */
final class EventsController extends \WP_REST_Controller {

	private const API_NAMESPACE = 'performant-log/v1';

	/**
	 * Set the namespace and the route base.
	 */
	public function __construct() {
		$this->namespace = self::API_NAMESPACE;
		$this->rest_base = 'events';
	}

	/**
	 * Hook the routes. Costs no query.
	 */
	public static function hook(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				( new self() )->register_routes();
			}
		);
	}

	/**
	 * Register the two read routes; other methods get core's 404 `rest_no_route`.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->collection_args(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
		register_rest_route(
			self::API_NAMESPACE,
			'/' . $this->rest_base . '/(?P<id>\d+)',
			array(
				array(
					'methods'             => \WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array(
						'id' => array(
							'type'     => 'integer',
							'required' => true,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Only who may see the log.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return true|\WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( current_user_can( LogScreen::capability() ) ) {
			return true;
		}
		return new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to view the activity log.', 'performant-activity-log' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * One page of events.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_items( $request ) {
		$args             = $this->query_args( $request );
		$per_page         = (int) $request['per_page'];
		$args['per_page'] = $per_page;
		$args['page']     = (int) $request['page'];
		$result           = $this->read( $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return $this->response( array_map( array( Export::class, 'item' ), $result['rows'] ), $result['total'], $per_page );
	}

	/**
	 * One event.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function get_item( $request ) {
		$result = $this->read(
			array(
				'id'       => (int) $request['id'],
				'per_page' => 1,
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( empty( $result['rows'] ) ) {
			return new \WP_Error( 'perflog_event_not_found', __( 'No event with this ID.', 'performant-activity-log' ), array( 'status' => 404 ) );
		}
		return rest_ensure_response( Export::item( $result['rows'][0] ) );
	}

	/**
	 * Store::query(), or a 503 when it failed because the table is gone.
	 *
	 * @param array<string, mixed> $args Filters.
	 * @return array{rows: array<int, array<string, mixed>>, total: int}|\WP_Error
	 */
	private function read( array $args ) {
		global $wpdb;
		$suppressed = $wpdb->suppress_errors( true );
		$result     = Store::query( $args );
		$failed     = '' !== (string) $wpdb->last_error;
		$wpdb->suppress_errors( $suppressed );
		if ( $failed && ! Store::exists() ) {
			return new \WP_Error( 'perflog_table_missing', __( 'The activity log table is missing.', 'performant-activity-log' ), array( 'status' => 503 ) );
		}
		return $result;
	}

	/**
	 * The response with the paging headers.
	 *
	 * @param array<int, array<string, mixed>> $items    Items.
	 * @param int                              $total    Matching events.
	 * @param int                              $per_page Page size.
	 */
	private function response( array $items, int $total, int $per_page ): \WP_REST_Response {
		$response = rest_ensure_response( $items );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $total / max( 1, $per_page ) ) );
		return $response;
	}

	/**
	 * Store::query() filters from the request; an unknown role matches nobody.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 */
	private function query_args( $request ): array {
		$args = array();
		foreach ( array( 'search', 'user_id', 'type', 'action', 'object_type', 'object_id', 'ip' ) as $name ) {
			if ( null !== $request[ $name ] && '' !== $request[ $name ] ) {
				$args[ $name ] = $request[ $name ];
			}
		}
		foreach ( array(
			'after'  => 'since',
			'before' => 'until',
		) as $name => $key ) {
			if ( null !== $request[ $name ] && '' !== $request[ $name ] ) {
				$args[ $key ] = $request[ $name ];
			}
		}
		if ( null !== $request['role'] && '' !== $request['role'] ) {
			$args['user_ids'] = RoleFilter::user_ids( (string) $request['role'] ) ?? array();
		}
		return $args;
	}

	/**
	 * The `/events` parameters.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function collection_args(): array {
		$text = static fn( string $description, int $max ): array => array(
			'description'       => $description,
			'type'              => 'string',
			'maxLength'         => $max,
			'validate_callback' => static fn( $value ) => self::check( is_string( $value ) && strlen( $value ) <= $max, 'a string of at most ' . $max . ' characters' ),
			'sanitize_callback' => 'sanitize_text_field',
		);
		$slug = static fn( string $description ): array => array(
			'description'       => $description,
			'type'              => 'string',
			'pattern'           => '^[a-z0-9_-]{1,40}$',
			'validate_callback' => static fn( $value ) => self::check( is_string( $value ) && 1 === preg_match( Recorder::SLUG, $value ), '1 to 40 characters of a-z, 0-9, _ and -' ),
			'sanitize_callback' => 'sanitize_key',
		);
		$date = static fn( string $description ): array => array(
			'description'       => $description,
			'type'              => 'string',
			'format'            => 'date-time',
			'validate_callback' => static fn( $value ) => self::check( is_string( $value ) && false !== rest_parse_date( $value ), 'an RFC 3339 date and time' ),
			'sanitize_callback' => static fn( $value ) => gmdate( 'Y-m-d H:i:s', (int) rest_parse_date( (string) $value ) ),
		);
		return array(
			'search'      => $text( __( 'Text to find in the summary or the user.', 'performant-activity-log' ), 255 ),
			'user_id'     => array(
				'description'       => __( 'Only this user\'s events.', 'performant-activity-log' ),
				'type'              => 'integer',
				'minimum'           => 1,
				'validate_callback' => static fn( $value ) => self::check( is_numeric( $value ) && (int) $value >= 1 && (string) (int) $value === (string) $value, 'a whole number of 1 or more' ),
				'sanitize_callback' => 'absint',
			),
			'role'        => array(
				'description'       => __( 'Only events by users who hold this role.', 'performant-activity-log' ),
				'type'              => 'string',
				'validate_callback' => static fn( $value ) => self::check( is_string( $value ) && isset( wp_roles()->roles[ $value ] ), 'an existing role' ),
				'sanitize_callback' => 'sanitize_key',
			),
			'type'        => $slug( __( 'Event type.', 'performant-activity-log' ) ),
			'action'      => $slug( __( 'Event action.', 'performant-activity-log' ) ),
			'object_type' => $text( __( 'Object type.', 'performant-activity-log' ), 40 ),
			'object_id'   => $text( __( 'Object ID.', 'performant-activity-log' ), 191 ),
			'ip'          => array(
				'description'       => __( 'IP address, exactly as stored.', 'performant-activity-log' ),
				'type'              => 'string',
				'validate_callback' => static fn( $value ) => self::check( is_string( $value ) && false !== filter_var( $value, FILTER_VALIDATE_IP ), 'an IPv4 or IPv6 address' ),
			),
			'after'       => $date( __( 'Only events at or after this time (RFC 3339).', 'performant-activity-log' ) ),
			'before'      => $date( __( 'Only events at or before this time (RFC 3339).', 'performant-activity-log' ) ),
			'page'        => array(
				'description'       => __( 'Page of the results.', 'performant-activity-log' ),
				'type'              => 'integer',
				'default'           => 1,
				'minimum'           => 1,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
			'per_page'    => array(
				'description'       => __( 'Events per page.', 'performant-activity-log' ),
				'type'              => 'integer',
				'default'           => 10,
				'minimum'           => 1,
				'maximum'           => 100,
				'validate_callback' => 'rest_validate_request_arg',
				'sanitize_callback' => 'absint',
			),
		);
	}

	/**
	 * True, or the error a validate callback returns; core names the parameter.
	 *
	 * @param bool   $ok       Whether the value is valid.
	 * @param string $expected What is expected.
	 * @return true|\WP_Error
	 */
	private static function check( bool $ok, string $expected ) {
		/* translators: %s: what the parameter must be, such as "an existing role". */
		return $ok ? true : new \WP_Error( 'rest_invalid_param', sprintf( __( 'Use %s.', 'performant-activity-log' ), $expected ) );
	}

	/**
	 * The item's schema: Export::COLUMNS.
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$string = array(
			'type'     => 'string',
			'readonly' => true,
		);
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'performant-log-event',
			'type'       => 'object',
			'properties' => array(
				'id'          => array(
					'description' => __( 'Event ID.', 'performant-activity-log' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'ts'          => array_merge( $string, array( 'description' => __( 'When, in UTC (Y-m-d H:i:s).', 'performant-activity-log' ) ) ),
				'user_id'     => array(
					'description' => __( 'User ID; 0 for WP-CLI, Cron and System.', 'performant-activity-log' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'user'        => array_merge( $string, array( 'description' => __( 'The user\'s label when the event happened.', 'performant-activity-log' ) ) ),
				'type'        => array_merge( $string, array( 'description' => __( 'Event type.', 'performant-activity-log' ) ) ),
				'action'      => array_merge( $string, array( 'description' => __( 'Event action.', 'performant-activity-log' ) ) ),
				'object_type' => array_merge( $string, array( 'description' => __( 'Object type.', 'performant-activity-log' ) ) ),
				'object_id'   => array_merge( $string, array( 'description' => __( 'Object ID.', 'performant-activity-log' ) ) ),
				'summary'     => array_merge( $string, array( 'description' => __( 'One-line summary.', 'performant-activity-log' ) ) ),
				'ip'          => array_merge( $string, array( 'description' => __( 'IP address as stored.', 'performant-activity-log' ) ) ),
				'browser'     => array_merge( $string, array( 'description' => __( 'Browser and system, such as "Firefox on Windows".', 'performant-activity-log' ) ) ),
				'data'        => array(
					'description' => __( 'The event\'s details, secrets masked.', 'performant-activity-log' ),
					'type'        => 'object',
					'readonly'    => true,
				),
			),
		);
	}
}
