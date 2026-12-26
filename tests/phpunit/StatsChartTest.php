<?php
/**
 * The Statistics tab's charts (SPEC F17): each SVG has a title, bars that follow the counts, and a
 * table with the same numbers.
 *
 * @package Performant\ActivityLog
 */

namespace Performant\ActivityLog\Tests;

use Performant\ActivityLog\Admin\StatsChart;
use WP_UnitTestCase;

/**
 * Covers Admin\StatsChart.
 */
class StatsChartTest extends WP_UnitTestCase {

	/**
	 * Heights of the rects with a data-count, by count.
	 *
	 * @param string $html Chart HTML.
	 * @return array<int, float>
	 */
	private static function heights( string $html ): array {
		preg_match_all( '/<rect [^>]*height="([\d.]+)"[^>]*data-count="(\d+)"/', $html, $m, PREG_SET_ORDER );
		$out = array();
		foreach ( $m as $row ) {
			$out[ (int) $row[2] ] = (float) $row[1];
		}
		return $out;
	}

	public function test_per_day_chart_has_a_title_bars_by_count_and_the_same_numbers_in_a_table(): void {
		$days = array( '2026-12-01', '2026-12-02' );
		$html = StatsChart::per_day(
			$days,
			array(
				'2026-12-01' => array( 'post' => 10 ),
				'2026-12-02' => array( 'post' => 5 ),
			),
			array( 'post' => 15 )
		);

		$this->assertMatchesRegularExpression( '/<svg [^>]*role="img"[^>]*>\s*<title[^>]*>Events per day, by type<\/title>/', $html );
		$h = self::heights( $html );
		$this->assertEqualsWithDelta( $h[10] / 2, $h[5], 0.02 );
		$this->assertStringContainsString( '<caption>Events per day, by type</caption>', $html );
		$this->assertMatchesRegularExpression( '/<td>10<\/td><td>10<\/td>/', $html );
		$this->assertMatchesRegularExpression( '/<td>5<\/td><td>5<\/td>/', $html );
	}

	public function test_a_ninth_type_folds_into_other_with_its_own_pattern(): void {
		$per_type = array();
		foreach ( range( 1, 9 ) as $i ) {
			$per_type[ 'type' . $i ] = 20 - $i;
		}
		$html = StatsChart::per_day( array( '2026-12-01' ), array( '2026-12-01' => $per_type ), $per_type );

		$this->assertStringContainsString( '<th scope="col">Other</th>', $html );
		$this->assertStringNotContainsString( 'type9', $html );
		$this->assertStringContainsString( '<td>11</td><td>' . array_sum( $per_type ) . '</td>', $html );
		$this->assertSame( 9, substr_count( $html, '<pattern ' ) );
		$this->assertStringContainsString( 'Other (light dots)', $html );
	}

	public function test_every_series_has_a_pattern_and_the_legend_names_it(): void {
		$series = StatsChart::series(
			array(
				'a' => 3,
				'b' => 2,
				'c' => 1,
			)
		);

		$this->assertCount( 3, array_unique( array_column( $series, 'pattern' ) ) );
		$per_type = array(
			'a' => 3,
			'b' => 2,
		);
		$html     = StatsChart::per_day( array( '2026-12-01' ), array( '2026-12-01' => array( 'a' => 3 ) ), $per_type );
		$this->assertStringContainsString( 'a (solid)', $html );
		$this->assertStringContainsString( 'b (diagonal stripes)', $html );
		$this->assertSame( 2, substr_count( $html, '<pattern ' ) );
	}

	public function test_by_type_and_failed_logins_have_titles_bars_and_tables(): void {
		$by_type = StatsChart::by_type(
			array(
				'post' => 8,
				'auth' => 4,
			)
		);
		$this->assertStringContainsString( '<title id="perflog-by_type-title">Events by type</title>', $by_type );
		$h = self::heights( $by_type );
		$this->assertCount( 2, $h );
		$this->assertStringContainsString( '<th scope="row">auth</th><td>4</td>', $by_type );

		$failed = StatsChart::failed_logins(
			array(
				'2026-12-01' => 0,
				'2026-12-02' => 6,
				'2026-12-03' => 3,
			)
		);
		$this->assertStringContainsString( 'Failed logins per day</title>', $failed );
		$h = self::heights( $failed );
		$this->assertEqualsWithDelta( $h[6] / 2, $h[3], 0.02 );
		$this->assertStringContainsString( '<td>6</td>', $failed );
		$this->assertStringContainsString( '<td>0</td>', $failed );
	}

	public function test_users_are_a_table_only_and_escaped(): void {
		$html = StatsChart::users(
			array(
				array(
					'user_id'    => 2,
					'user_label' => '<b>Ann</b>',
					'count'      => 1200,
				),
			)
		);

		$this->assertStringNotContainsString( '<svg', $html );
		$this->assertStringContainsString( '&lt;b&gt;Ann&lt;/b&gt;', $html );
		$this->assertStringContainsString( '<td>1,200</td>', $html );
	}
}
