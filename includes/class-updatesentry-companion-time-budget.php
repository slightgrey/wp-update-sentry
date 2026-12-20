<?php
/**
 * Time budget for long-running endpoints.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Tracks how much of the request's time is left.
 *
 * Budget = min(max_execution_time - 5, 25) seconds, measured from the start of the
 * request (so WordPress' own boot time counts). Chunked endpoints stop their work and
 * return a cursor once it runs out; the app resumes with the cursor.
 */
class UpdateSentry_Companion_Time_Budget {

	/**
	 * Longest budget, even when PHP has no time limit.
	 */
	public const CEILING = 25.0;

	/**
	 * Seconds kept free before PHP's own limit.
	 */
	public const MARGIN = 5.0;

	/**
	 * Shortest budget, so a tiny limit still allows some progress.
	 */
	public const FLOOR = 2.0;

	/**
	 * Request start (Unix time with microseconds).
	 *
	 * @var float
	 */
	private float $started;

	/**
	 * Budget in seconds.
	 *
	 * @var float
	 */
	private float $seconds;

	/**
	 * Sets up the budget.
	 *
	 * @param float|null $max_seconds        Optional lower limit requested by the app; never raises the budget.
	 * @param int|null   $max_execution_time PHP limit override (tests); defaults to the `max_execution_time` ini value.
	 * @param float|null $started            Start time override (tests); defaults to the request start.
	 */
	public function __construct( ?float $max_seconds = null, ?int $max_execution_time = null, ?float $started = null ) {
		$limit         = $max_execution_time ?? (int) ini_get( 'max_execution_time' );
		$this->seconds = self::budget_for( $limit );
		$this->started = $started ?? self::request_start();

		if ( null !== $max_seconds && $max_seconds > 0 ) {
			$this->seconds = min( $this->seconds, $max_seconds );
		}
	}

	/**
	 * Computes the budget for a PHP time limit.
	 *
	 * @param int $max_execution_time PHP limit in seconds; 0 or less means unlimited.
	 *
	 * @return float Budget in seconds.
	 */
	public static function budget_for( int $max_execution_time ): float {
		if ( $max_execution_time <= 0 ) {
			return self::CEILING;
		}

		return max( self::FLOOR, min( $max_execution_time - self::MARGIN, self::CEILING ) );
	}

	/**
	 * Returns the total budget.
	 *
	 * @return float Seconds.
	 */
	public function seconds(): float {
		return $this->seconds;
	}

	/**
	 * Returns the time used since the request started.
	 *
	 * @return float Seconds.
	 */
	public function elapsed(): float {
		return microtime( true ) - $this->started;
	}

	/**
	 * Returns the time left.
	 *
	 * @return float Seconds, possibly negative.
	 */
	public function remaining(): float {
		return $this->seconds - $this->elapsed();
	}

	/**
	 * Tells whether the budget is used up.
	 *
	 * @param float $reserve Seconds to keep for finishing the response.
	 *
	 * @return bool True when no more work should start.
	 */
	public function exhausted( float $reserve = 0.0 ): bool {
		return $this->remaining() <= $reserve;
	}

	/**
	 * Returns the request start time.
	 *
	 * @return float Unix time with microseconds.
	 */
	private static function request_start(): float {
		$start = $_SERVER['REQUEST_TIME_FLOAT'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Numeric server value, cast below.

		return is_numeric( $start ) ? (float) $start : microtime( true );
	}
}
