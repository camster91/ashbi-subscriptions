<?php
/**
 * Tiny assertion helper for wp eval-file integration scripts.
 *
 * @package AshbiSubscriptions
 */

if ( ! function_exists( 'ashbsb_check' ) ) {
	/**
	 * Throw when a check fails so wp eval-file exits non-zero.
	 *
	 * @param bool   $ok      Result.
	 * @param string $message What was checked.
	 * @throws RuntimeException When $ok is false.
	 */
	function ashbsb_check( bool $ok, string $message ): void {
		if ( ! $ok ) {
			throw new RuntimeException( 'FAILED: ' . $message );
		}
	}
}
