<?php
/**
 * The Statistics tab's charts: inline SVG, each with a table of the same figures (F17).
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Admin;

use DateTimeZone;

/**
 * Pure: figures in, escaped HTML out. No script, no library. Every series has a pattern as well as a
 * colour, and every chart is followed by a table with its numbers, so colour never carries the
 * meaning alone. Colours are set in admin-log.css from WordPress's admin palette.
 */
final class StatsChart {

	/** Types stacked before the rest go into "Other". */
	public const MAX_SERIES = 8;

	/** The pattern of each series, in order; the last is "Other". */
	private const PATTERNS = array( 'solid', 'diagonal stripes', 'dots', 'horizontal stripes', 'vertical stripes', 'crosshatch', 'checks', 'reverse stripes', 'light dots' );

	private const WIDTH  = 720;
	private const HEIGHT = 240;
	private const MARGIN = 40;

	/**
	 * Events per day, stacked by type, a legend and the table.
	 *
	 * @param array<int, string>                $days     Dates, Y-m-d, oldest first.
	 * @param array<string, array<string, int>> $per_day  Date => type => count.
	 * @param array<string, int>                $per_type Type => count, most first.
	 */
	public static function per_day( array $days, array $per_day, array $per_type ): string {
		$series = self::series( $per_type );
		$rows   = array();
		foreach ( $days as $date ) {
			$cells = array_fill_keys( array_keys( $series ), 0 );
			foreach ( $per_day[ $date ] ?? array() as $type => $n ) {
				$cells[ isset( $cells[ $type ] ) ? $type : 'other' ] += $n;
			}
			$rows[ $date ] = $cells;
		}
		$title = __( 'Events per day, by type', 'performant-activity-log' );
		$max   = max( array_merge( array( 1 ), array_map( 'array_sum', $rows ) ) );
		$slot  = ( self::WIDTH - self::MARGIN ) / max( 1, count( $days ) );
		$plot  = self::HEIGHT - self::MARGIN;
		$bars  = '';
		$i     = 0;
		foreach ( $rows as $cells ) {
			$y = (float) self::HEIGHT - 20;
			foreach ( $cells as $key => $n ) {
				if ( 0 === $n ) {
					continue;
				}
				$h     = round( $n / $max * $plot, 2 );
				$y    -= $h;
				$bars .= self::rect( self::MARGIN + $i * $slot, $y, max( 1.0, $slot - 1 ), $h, 'perflog-per_day-' . $series[ $key ]['index'], (string) $n );
			}
			++$i;
		}
		$svg = self::svg( 'per_day', $title, $series, $bars . self::axes( $max, $days ) );

		$head  = '<th scope="col">' . esc_html__( 'Date', 'performant-activity-log' ) . '</th>';
		$body  = '';
		$total = array();
		foreach ( $series as $key => $s ) {
			$head .= '<th scope="col">' . esc_html( $s['label'] ) . '</th>';
		}
		$head .= '<th scope="col">' . esc_html__( 'Total', 'performant-activity-log' ) . '</th>';
		foreach ( $rows as $date => $cells ) {
			$body .= '<tr><th scope="row">' . esc_html( self::date( $date ) ) . '</th>';
			foreach ( $cells as $n ) {
				$body .= '<td>' . esc_html( number_format_i18n( $n ) ) . '</td>';
			}
			$body .= '<td>' . esc_html( number_format_i18n( array_sum( $cells ) ) ) . '</td></tr>';
		}
		return $svg . self::legend( $series ) . self::table( $title, $head, $body );
	}

	/**
	 * Events by type: horizontal bars and the table.
	 *
	 * @param array<string, int> $per_type Type => count, most first.
	 */
	public static function by_type( array $per_type ): string {
		$series = self::series( $per_type );
		$counts = array_fill_keys( array_keys( $series ), 0 );
		foreach ( $per_type as $type => $n ) {
			$counts[ isset( $counts[ $type ] ) ? $type : 'other' ] += $n;
		}
		$counts = array_filter( $counts );
		$title  = __( 'Events by type', 'performant-activity-log' );
		$max    = max( array_merge( array( 1 ), $counts ) );
		$row_h  = 24;
		$label  = 120;
		$bars   = '';
		$body   = '';
		$y      = 0;
		foreach ( $counts as $key => $n ) {
			$w     = round( $n / $max * ( self::WIDTH - $label - 60 ), 2 );
			$bars .= sprintf( '<text x="0" y="%s" class="perflog-axis">%s</text>', $y + 16, esc_html( $series[ $key ]['label'] ) );
			$bars .= sprintf( '<rect x="%d" y="%d" width="%s" height="%d" fill="url(#perflog-by_type-%d)" data-count="%d"/>', $label, $y + 2, $w, $row_h - 6, $series[ $key ]['index'], $n );
			$bars .= sprintf( '<text x="%s" y="%s" class="perflog-axis">%s</text>', $label + $w + 4, $y + 16, esc_html( number_format_i18n( $n ) ) );
			$body .= '<tr><th scope="row">' . esc_html( $series[ $key ]['label'] ) . '</th><td>' . esc_html( number_format_i18n( $n ) ) . '</td></tr>';
			$y    += $row_h;
		}
		$svg  = self::svg( 'by_type', $title, array_intersect_key( $series, $counts ), $bars, max( $row_h, $y ) );
		$head = '<th scope="col">' . esc_html__( 'Type', 'performant-activity-log' ) . '</th><th scope="col">' . esc_html__( 'Events', 'performant-activity-log' ) . '</th>';
		return $svg . self::table( $title, $head, $body );
	}

	/**
	 * Failed logins per day: bars and the table.
	 *
	 * @param array<string, int> $failed Date => attempts.
	 */
	public static function failed_logins( array $failed ): string {
		$title = __( 'Failed logins per day', 'performant-activity-log' );
		$max   = max( array_merge( array( 1 ), array_values( $failed ) ) );
		$slot  = ( self::WIDTH - self::MARGIN ) / max( 1, count( $failed ) );
		$plot  = self::HEIGHT - self::MARGIN;
		$bars  = '';
		$body  = '';
		$i     = 0;
		foreach ( $failed as $date => $n ) {
			if ( $n > 0 ) {
				$h     = round( $n / $max * $plot, 2 );
				$bars .= self::rect( self::MARGIN + $i * $slot, self::HEIGHT - 20 - $h, max( 1.0, $slot - 1 ), $h, 'perflog-failed-0', (string) $n );
			}
			$body .= '<tr><th scope="row">' . esc_html( self::date( $date ) ) . '</th><td>' . esc_html( number_format_i18n( $n ) ) . '</td></tr>';
			++$i;
		}
		$svg  = self::svg( 'failed', $title, array( 'failed' => array( 'index' => 0 ) ), $bars . self::axes( $max, array_keys( $failed ) ) );
		$head = '<th scope="col">' . esc_html__( 'Date', 'performant-activity-log' ) . '</th><th scope="col">' . esc_html__( 'Failed logins', 'performant-activity-log' ) . '</th>';
		return $svg . self::table( $title, $head, $body );
	}

	/**
	 * The most active users: a table only.
	 *
	 * @param list<array{user_id: int, user_label: string, count: int}> $users The users.
	 */
	public static function users( array $users ): string {
		$body = '';
		foreach ( $users as $user ) {
			$body .= '<tr><th scope="row">' . esc_html( $user['user_label'] ) . '</th><td>' . esc_html( number_format_i18n( $user['count'] ) ) . '</td></tr>';
		}
		$head = '<th scope="col">' . esc_html__( 'User', 'performant-activity-log' ) . '</th><th scope="col">' . esc_html__( 'Events', 'performant-activity-log' ) . '</th>';
		return self::table( __( 'The 10 most active users', 'performant-activity-log' ), $head, $body );
	}

	/**
	 * The series to draw: the first eight types, then "Other" for the rest.
	 *
	 * @param array<string, int> $per_type Type => count, most first.
	 * @return array<string, array{label: string, index: int, pattern: string}> Key => its label, colour index and pattern.
	 */
	public static function series( array $per_type ): array {
		$types  = array_keys( $per_type );
		$series = array();
		foreach ( array_slice( $types, 0, self::MAX_SERIES ) as $i => $type ) {
			$series[ $type ] = array(
				'label'   => (string) $type,
				'index'   => $i,
				'pattern' => self::PATTERNS[ $i ],
			);
		}
		if ( count( $types ) > self::MAX_SERIES ) {
			$series['other'] = array(
				'label'   => __( 'Other', 'performant-activity-log' ),
				'index'   => self::MAX_SERIES,
				'pattern' => self::PATTERNS[ self::MAX_SERIES ],
			);
		}
		return $series;
	}

	/**
	 * One bar.
	 *
	 * @param float  $x     Left edge.
	 * @param float  $y     Top edge.
	 * @param float  $w     Width.
	 * @param float  $h     Height.
	 * @param string $fill  The pattern's id.
	 * @param string $count The figure, for tools.
	 */
	private static function rect( float $x, float $y, float $w, float $h, string $fill, string $count ): string {
		return sprintf( '<rect x="%s" y="%s" width="%s" height="%s" fill="url(#%s)" data-count="%s"/>', round( $x, 2 ), round( $y, 2 ), round( $w, 2 ), $h, esc_attr( $fill ), esc_attr( $count ) );
	}

	/**
	 * The y-axis maximum and the first and last date.
	 *
	 * @param int                $max  Largest bar.
	 * @param array<int, string> $days Dates.
	 */
	private static function axes( int $max, array $days ): string {
		return sprintf( '<text x="0" y="14" class="perflog-axis">%s</text>', esc_html( number_format_i18n( $max ) ) )
			. sprintf( '<text x="%d" y="%d" class="perflog-axis">%s</text>', self::MARGIN, self::HEIGHT - 4, esc_html( self::date( (string) reset( $days ), 'M j' ) ) )
			. sprintf( '<text x="%d" y="%d" class="perflog-axis" text-anchor="end">%s</text>', self::WIDTH, self::HEIGHT - 4, esc_html( self::date( (string) end( $days ), 'M j' ) ) );
	}

	/**
	 * The svg element with its title and one pattern per series.
	 *
	 * @param string                           $id     Chart id, to keep pattern ids unique.
	 * @param string                           $title  Accessible name.
	 * @param array<string, array{index: int}> $series The series drawn.
	 * @param string                           $inner  Bars and labels.
	 * @param int                              $height View box height.
	 */
	private static function svg( string $id, string $title, array $series, string $inner, int $height = self::HEIGHT ): string {
		$defs = '';
		foreach ( $series as $s ) {
			$defs .= self::pattern( $id, $s['index'] );
		}
		return sprintf(
			'<svg class="perflog-chart" role="img" aria-labelledby="perflog-%1$s-title" viewBox="0 0 %2$d %3$d" width="100%%" preserveAspectRatio="xMinYMin meet"><title id="perflog-%1$s-title">%4$s</title><defs>%5$s</defs>%6$s</svg>',
			esc_attr( $id ),
			self::WIDTH,
			$height,
			esc_html( $title ),
			$defs,
			$inner
		);
	}

	/**
	 * The fill of series $i: its colour (from the class) with its pattern on top.
	 *
	 * @param string $chart Chart id.
	 * @param int    $i     Series index.
	 */
	private static function pattern( string $chart, int $i ): string {
		$shapes = array(
			0 => '<rect width="8" height="8" fill="currentColor"/>',
			1 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><path d="M0 8L8 0" stroke="currentColor" stroke-width="2"/>',
			2 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><circle cx="4" cy="4" r="2" fill="currentColor"/>',
			3 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><path d="M0 4H8" stroke="currentColor" stroke-width="2"/>',
			4 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><path d="M4 0V8" stroke="currentColor" stroke-width="2"/>',
			5 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><path d="M0 0L8 8M0 8L8 0" stroke="currentColor" stroke-width="1.5"/>',
			6 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><rect width="4" height="4" fill="currentColor"/><rect x="4" y="4" width="4" height="4" fill="currentColor"/>',
			7 => '<rect width="8" height="8" fill="currentColor" opacity=".25"/><path d="M0 0L8 8" stroke="currentColor" stroke-width="2"/>',
			8 => '<rect width="8" height="8" fill="currentColor" opacity=".15"/><circle cx="4" cy="4" r="1" fill="currentColor"/>',
		);
		return sprintf( '<pattern id="perflog-%1$s-%2$d" class="perflog-s%2$d" width="8" height="8" patternUnits="userSpaceOnUse">%3$s</pattern>', esc_attr( $chart ), $i, $shapes[ $i ] ?? $shapes[0] );
	}

	/**
	 * The legend: each series' swatch, name and pattern name.
	 *
	 * @param array<string, array{label: string, index: int, pattern: string}> $series The series.
	 */
	private static function legend( array $series ): string {
		$items = '';
		foreach ( $series as $s ) {
			$items .= sprintf(
				'<li><svg class="perflog-swatch" width="16" height="16" viewBox="0 0 16 16" aria-hidden="true"><rect width="16" height="16" fill="url(#perflog-per_day-%d)"/></svg> %s (%s)</li>',
				$s['index'],
				esc_html( $s['label'] ),
				esc_html( $s['pattern'] )
			);
		}
		return '<ul class="perflog-legend">' . $items . '</ul>';
	}

	/**
	 * A figures table with its caption.
	 *
	 * @param string $caption Names the chart.
	 * @param string $head    Header cells, escaped.
	 * @param string $body    Rows, escaped.
	 */
	private static function table( string $caption, string $head, string $body ): string {
		return '<table class="widefat striped perflog-stats-table"><caption>' . esc_html( $caption ) . '</caption><thead><tr>' . $head . '</tr></thead><tbody>' . $body . '</tbody></table>';
	}

	/**
	 * A date in the site's format.
	 *
	 * @param string $date   Y-m-d.
	 * @param string $format A date format; the site's by default.
	 */
	private static function date( string $date, string $format = '' ): string {
		return (string) wp_date( '' !== $format ? $format : (string) get_option( 'date_format' ), (int) strtotime( $date . ' 12:00:00 UTC' ), new DateTimeZone( 'UTC' ) );
	}
}
