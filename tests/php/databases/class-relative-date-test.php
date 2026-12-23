<?php
/**
 * Tests for dates that move with the calendar.
 *
 * @package Tinta
 */

namespace Tinta\Tests\Databases;

use DateTimeImmutable;
use Tinta\Databases\Relative_Date;
use WP_UnitTestCase;

/**
 * Names cover the right days across months, years and week starts.
 *
 * @covers \Tinta\Databases\Relative_Date
 */
final class Relative_Date_Test extends WP_UnitTestCase {

	/**
	 * Counted from Thursday, December 31, 2026, in weeks that start on Monday.
	 *
	 * @dataProvider names
	 *
	 * @param string $name  Name.
	 * @param string $first First day.
	 * @param string $last  Last day.
	 */
	public function test_days( string $name, string $first, string $last ): void {
		update_option( 'start_of_week', 1 );

		$this->assertSame( array( $first, $last ), Relative_Date::days( $name, new DateTimeImmutable( '2026-12-31 23:59' ) ) );
	}

	/**
	 * Every name and the days it covers.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public static function names(): array {
		return array(
			'today'      => array( 'today', '2026-12-31', '2026-12-31' ),
			'yesterday'  => array( 'yesterday', '2026-12-30', '2026-12-30' ),
			'tomorrow'   => array( 'tomorrow', '2027-01-01', '2027-01-01' ),
			'this week'  => array( 'this_week', '2026-12-28', '2027-01-03' ),
			'last week'  => array( 'last_week', '2026-12-21', '2026-12-27' ),
			'next week'  => array( 'next_week', '2027-01-04', '2027-01-10' ),
			'this month' => array( 'this_month', '2026-12-01', '2026-12-31' ),
			'last month' => array( 'last_month', '2026-11-01', '2026-11-30' ),
			'next month' => array( 'next_month', '2027-01-01', '2027-01-31' ),
		);
	}

	/**
	 * Weeks start on the day the site says, that day included.
	 */
	public function test_follows_the_sites_week(): void {
		update_option( 'start_of_week', 0 );
		$this->assertSame( array( '2026-12-27', '2027-01-02' ), Relative_Date::days( 'this_week', new DateTimeImmutable( '2026-12-31' ) ) );
		$this->assertSame( array( '2026-12-27', '2027-01-02' ), Relative_Date::days( 'this_week', new DateTimeImmutable( '2026-12-27' ) ) );

		update_option( 'start_of_week', 6 );
		$this->assertSame( array( '2026-12-26', '2027-01-01' ), Relative_Date::days( 'this_week', new DateTimeImmutable( '2026-12-31' ) ) );
	}
}
