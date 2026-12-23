<?php
/**
 * Dates that move with the calendar.
 *
 * @package Tinta
 */

namespace Tinta\Databases;

use DateTimeImmutable;

defined( 'ABSPATH' ) || exit;

/**
 * Days, weeks and months named from today, like `this_week`, so a saved
 * filter keeps up with the calendar. They follow the site's timezone and the
 * day its weeks start on.
 */
final class Relative_Date {

	public const NAMES = array( 'today', 'yesterday', 'tomorrow', 'this_week', 'last_week', 'next_week', 'this_month', 'last_month', 'next_month' );

	private const WEEKS = array(
		'last_week' => -7,
		'this_week' => 0,
		'next_week' => 7,
	);

	/**
	 * The first and last days a name covers.
	 *
	 * @param string                 $name  One of `NAMES`.
	 * @param DateTimeImmutable|null $today Day to count from; the site's today by default.
	 * @return array{0: string, 1: string} Days, `YYYY-MM-DD`.
	 */
	public static function days( string $name, ?DateTimeImmutable $today = null ): array {
		$today = $today ?? current_datetime();

		if ( isset( self::WEEKS[ $name ] ) ) {
			$first = self::week_start( $today )->modify( self::WEEKS[ $name ] . ' days' );

			return self::formatted( $first, $first->modify( '6 days' ) );
		}

		if ( str_ends_with( $name, '_month' ) ) {
			$month = str_replace( '_', ' ', $name );

			return self::formatted( $today->modify( "first day of {$month}" ), $today->modify( "last day of {$month}" ) );
		}

		return self::formatted( $today->modify( $name ), $today->modify( $name ) );
	}

	/**
	 * The first day of the week a day is in.
	 *
	 * @param DateTimeImmutable $day Day.
	 */
	private static function week_start( DateTimeImmutable $day ): DateTimeImmutable {
		$days_in = ( (int) $day->format( 'w' ) - (int) get_option( 'start_of_week' ) + 7 ) % 7;

		return $day->modify( "-{$days_in} days" );
	}

	/**
	 * Two days as the values keep them.
	 *
	 * @param DateTimeImmutable $first First day.
	 * @param DateTimeImmutable $last  Last day.
	 * @return array{0: string, 1: string}
	 */
	private static function formatted( DateTimeImmutable $first, DateTimeImmutable $last ): array {
		return array( $first->format( 'Y-m-d' ), $last->format( 'Y-m-d' ) );
	}
}
