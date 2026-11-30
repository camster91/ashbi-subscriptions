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

if ( ! function_exists( 'ashbsb_other_process' ) ) {
	/**
	 * Run PHP in a separate WordPress process (a second request) and return its output.
	 * CI uses `wp eval` inside wp-env; set ASHBSB_EVAL to use another runner locally.
	 *
	 * @param string $code PHP code.
	 */
	function ashbsb_other_process( string $code ): string {
		$runner = getenv( 'ASHBSB_EVAL' );
		$cmd    = ( $runner ? $runner : 'wp eval' ) . ' ' . escapeshellarg( $code ) . ( $runner ? '' : ' --allow-root' ) . ' 2>/dev/null';
		return (string) shell_exec( $cmd ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- test helper only.
	}
}

