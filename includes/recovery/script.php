<?php
/**
 * Second half of the recovery script: answers signed requests. The plugin writes the script to the
 * site's root for the time of a deploy, as `updatesentry-recovery-<random>.php`:
 * the key and folder of the deploy, the UpdateSentry_Recovery class, then this file.
 *
 * Requests: `POST`, JSON body `{"action": "...", ...}`, signed as those of the REST API (PRD 6.1)
 * with the key of the deploy and the route `/recovery`. The key is worth nothing once the deploy
 * marker is gone.
 *
 * @package UpdateSentry_Companion
 */

// phpcs:disable WordPress, Universal, Generic, Squiz -- Runs without WordPress; its variables are only seen by itself.

if ( ! defined( 'UPDATESENTRY_RECOVERY_KEY' ) || ! defined( 'UPDATESENTRY_RECOVERY_DIR' ) ) {
	exit;
}

ini_set( 'display_errors', '0' );
@set_time_limit( 60 );
ignore_user_abort( true );
ob_start();

/**
 * Sends the answer and ends.
 *
 * @param int                  $status HTTP status.
 * @param array<string, mixed> $data   Answer.
 */
function updatesentry_recovery_answer( int $status, array $data ): void {
	while ( ob_get_level() > 0 ) {
		ob_end_clean();
	}
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	header( 'Cache-Control: no-store' );
	header( 'X-Robots-Tag: noindex' );
	echo json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
	exit;
}

/**
 * Checks the signature of the request.
 *
 * @param string $body Raw body.
 */
function updatesentry_recovery_allowed( string $body ): bool {
	$time      = (string) ( $_SERVER['HTTP_X_US_TIMESTAMP'] ?? '' );
	$nonce     = (string) ( $_SERVER['HTTP_X_US_NONCE'] ?? '' );
	$signature = (string) ( $_SERVER['HTTP_X_US_SIGNATURE'] ?? '' );
	if ( ! ctype_digit( $time ) || abs( time() - (int) $time ) > 300 || 1 !== preg_match( '/^[A-Za-z0-9_-]{16,64}$/D', $nonce ) ) {
		return false;
	}

	$signed = "POST\n/recovery?\n" . $time . "\n" . $nonce . "\n" . hash( 'sha256', $body );
	if ( ! hash_equals( hash_hmac( 'sha256', $signed, UPDATESENTRY_RECOVERY_KEY ), $signature ) ) {
		return false;
	}

	// Each request once.
	$file   = UPDATESENTRY_RECOVERY_DIR . '/nonces.php';
	$handle = @fopen( $file, 'c+' );
	if ( false === $handle ) {
		return false;
	}
	flock( $handle, LOCK_EX );
	$known = (string) stream_get_contents( $handle );
	$fresh = false === strpos( $known, $nonce );
	if ( $fresh ) {
		fwrite( $handle, ( '' === $known ? UpdateSentry_Recovery::GUARD : '' ) . $nonce . "\n" );
	}
	fclose( $handle );

	return $fresh;
}

$us_backups = dirname( UPDATESENTRY_RECOVERY_DIR );
$us_marker  = UpdateSentry_Recovery::read( $us_backups . '/deploy.php' );
$us_body    = (string) file_get_contents( 'php://input' );

if ( null === $us_marker || basename( UPDATESENTRY_RECOVERY_DIR ) !== ( $us_marker['run'] ?? '' ) || 'POST' !== $_SERVER['REQUEST_METHOD'] || ! updatesentry_recovery_allowed( $us_body ) ) {
	updatesentry_recovery_answer( 404, array( 'code' => 'updatesentry_not_found' ) );
}

$us_request = json_decode( $us_body, true );
$us_action  = is_array( $us_request ) ? (string) ( $us_request['action'] ?? '' ) : '';

if ( 'self-delete' === $us_action ) {
	foreach ( array( $us_marker['watchdog'] ?? '', $us_backups . '/deploy.php', __FILE__ ) as $us_file ) {
		if ( '' !== $us_file && is_file( $us_file ) ) {
			@unlink( $us_file );
		}
	}
	updatesentry_recovery_answer( 200, array( 'ok' => ! is_file( __FILE__ ), 'done' => true, 'steps' => array() ) );
}

$us_recovery = UpdateSentry_Recovery::open( UPDATESENTRY_RECOVERY_DIR );
if ( null === $us_recovery ) {
	updatesentry_recovery_answer( 500, array( 'code' => 'updatesentry_no_state', 'message' => 'The backup folder has no usable state file.' ) );
}

if ( 'status' === $us_action ) {
	updatesentry_recovery_answer( 200, array( 'ok' => true, 'done' => true, 'steps' => array(), 'php' => PHP_VERSION, 'state' => $us_recovery->state() ) );
}

$us_lock = UpdateSentry_Recovery::lock( $us_backups, 10.0 );
if ( null === $us_lock ) {
	updatesentry_recovery_answer( 409, array( 'code' => 'updatesentry_busy', 'message' => 'An update is still being installed.' ) );
}

// What was read before the lock may be old.
$us_recovery = UpdateSentry_Recovery::open( UPDATESENTRY_RECOVERY_DIR );
$us_limit    = (int) ini_get( 'max_execution_time' );
$us_until    = microtime( true ) + ( $us_limit > 0 ? max( 2, min( 15, $us_limit - 12 ) ) : 15 );
$us_done     = true;
$us_steps    = array();

switch ( $us_action ) {
	case 'rollback-files':
		$us_steps = array_merge( $us_recovery->rollback_files( 'script' ), $us_recovery->rollback_core( 'script' ), $us_recovery->remove_maintenance() );
		break;
	case 'restore-tables':
		$us_result = $us_recovery->restore_tables( array_map( 'strval', (array) ( $us_request['tables'] ?? array() ) ), $us_until );
		$us_steps  = $us_result['steps'];
		$us_done   = $us_result['done'];
		break;
	case 'disable-plugin':
		$us_steps = array_merge( $us_recovery->disable_plugin( (string) ( $us_request['target'] ?? '' ) ), $us_recovery->remove_maintenance() );
		break;
	case 'enable-plugin':
		$us_steps = $us_recovery->enable_plugin( (string) ( $us_request['target'] ?? '' ) );
		break;
	case 'restore-htaccess':
		$us_steps = array_merge( $us_recovery->restore_files(), $us_recovery->remove_maintenance() );
		break;
	case 'remove-maintenance':
		$us_steps = $us_recovery->remove_maintenance();
		break;
	default:
		updatesentry_recovery_answer( 400, array( 'code' => 'updatesentry_bad_request', 'message' => 'Unknown action.' ) );
}

$us_ok = array() === array_filter(
	$us_steps,
	static function ( array $step ): bool {
		return 'failed' === $step['result'];
	}
);
updatesentry_recovery_answer( 200, array( 'ok' => $us_ok, 'done' => $us_done, 'steps' => $us_steps ) );
