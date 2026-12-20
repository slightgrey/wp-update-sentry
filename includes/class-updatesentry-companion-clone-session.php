<?php
/**
 * Clone sessions: the window in which the app may export the site's database and files.
 *
 * @package UpdateSentry_Companion
 */

declare( strict_types=1 );

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Clone session store. One session at a time; export requests must carry its id
 * in `X-US-Session`. Every session change and export is written to the audit log.
 *
 * @phpstan-type Session array{id: string, opened_at: int, expires_at: int, exports: int, bytes: int}
 */
class UpdateSentry_Companion_Clone_Session {

	/**
	 * Option holding the open session.
	 */
	public const OPTION = 'updatesentry_companion_clone_session';

	/**
	 * Session lifetime in seconds (2 hours); renewing restarts it.
	 */
	public const TTL = 7200;

	/**
	 * Audit log.
	 *
	 * @var UpdateSentry_Companion_Audit_Log
	 */
	private UpdateSentry_Companion_Audit_Log $audit;

	/**
	 * Sets up the store.
	 *
	 * @param UpdateSentry_Companion_Audit_Log $audit Audit log.
	 */
	public function __construct( UpdateSentry_Companion_Audit_Log $audit ) {
		$this->audit = $audit;
	}

	/**
	 * Returns the open session, closing it first when it has expired.
	 *
	 * @return Session|null Session, or null when none is open.
	 */
	public function active(): ?array {
		$session = $this->stored();

		if ( null === $session ) {
			return null;
		}

		if ( $session['expires_at'] <= time() ) {
			$this->end( $session, 'session_expired', 'expired' );
			return null;
		}

		return $session;
	}

	/**
	 * Opens a session, or renews the open one when its id is given.
	 *
	 * Opening while another session is open closes that one (reason `replaced`).
	 *
	 * @param string $renew_id Id of the session to renew, or empty to open a new one.
	 *
	 * @return array{session: Session, renewed: bool} The session and whether it was renewed.
	 */
	public function open( string $renew_id ): array {
		$current = $this->active();

		if ( null !== $current && '' !== $renew_id && hash_equals( $current['id'], $renew_id ) ) {
			$current['expires_at'] = time() + self::TTL;
			$this->save( $current );
			$this->audit->log( 'session_renewed', array( 'expires_in' => self::TTL ), $current['id'] );

			return array(
				'session' => $current,
				'renewed' => true,
			);
		}

		if ( null !== $current ) {
			$this->end( $current, 'session_closed', 'replaced' );
		}

		return array(
			'session' => $this->start(),
			'renewed' => false,
		);
	}

	/**
	 * Closes the open session if its id matches.
	 *
	 * @param string $id     Session id.
	 * @param string $reason Why it closes, e.g. `finished`.
	 *
	 * @return bool True when a session was closed.
	 */
	public function close( string $id, string $reason ): bool {
		$current = $this->active();

		if ( null === $current || '' === $id || ! hash_equals( $current['id'], $id ) ) {
			return false;
		}

		$this->end( $current, 'session_closed', $reason );

		return true;
	}

	/**
	 * Closes any open session (unpaired, plugin deactivated, closed from wp-admin).
	 *
	 * @param string $reason Why it closes.
	 *
	 * @return void
	 */
	public function close_any( string $reason = 'closed' ): void {
		$current = $this->stored();

		if ( null !== $current ) {
			$this->end( $current, 'session_closed', $reason );
		}
	}

	/**
	 * Hook callback: closes the session when the app is unpaired.
	 *
	 * @return void
	 */
	public function close_on_unpair(): void {
		$this->close_any( 'unpaired' );
	}

	/**
	 * Hook callback: closes the session when the plugin is deactivated.
	 *
	 * @return void
	 */
	public function close_on_deactivate(): void {
		$this->close_any( 'plugin_deactivated' );
	}

	/**
	 * Returns the session a request belongs to, from its `X-US-Session` header.
	 *
	 * @param WP_REST_Request $request Request.
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 *
	 * @return array|WP_Error The open session, or an error when none matches.
	 * @phpstan-return Session|WP_Error
	 */
	public function from_request( WP_REST_Request $request ) {
		$id      = (string) $request->get_header( 'x_us_session' );
		$current = $this->active();

		if ( null !== $current && '' !== $id && hash_equals( $current['id'], $id ) ) {
			return $current;
		}

		return new WP_Error(
			'updatesentry_no_session',
			__( 'Exports need an open clone session. Open one with POST /session/clone and send its id in X-US-Session.', 'updatesentry-companion' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * Writes an export to the audit log and adds it to the session's totals.
	 *
	 * @param array                $session Session the export belongs to.
	 * @param string               $event   Audit event, e.g. `export_db`.
	 * @param array<string, mixed> $detail  What was exported; `bytes` is added to the session total.
	 * @phpstan-param Session $session
	 *
	 * @return void
	 */
	public function record_export( array $session, string $event, array $detail ): void {
		$this->audit->log( $event, $detail, $session['id'] );

		$current = $this->stored();
		if ( null === $current || $current['id'] !== $session['id'] ) {
			return;
		}

		++$current['exports'];
		$current['bytes'] += (int) ( $detail['bytes'] ?? 0 );
		$this->save( $current );
	}

	/**
	 * Creates and stores a new session.
	 *
	 * @return Session The session.
	 *
	 * @throws \Exception If no secure random source is available.
	 */
	private function start(): array {
		$session = array(
			'id'         => bin2hex( random_bytes( 16 ) ),
			'opened_at'  => time(),
			'expires_at' => time() + self::TTL,
			'exports'    => 0,
			'bytes'      => 0,
		);

		$this->save( $session );
		$this->audit->log( 'session_opened', array( 'expires_in' => self::TTL ), $session['id'] );

		return $session;
	}

	/**
	 * Deletes the session and logs why, with its export totals.
	 *
	 * @param array  $session Session.
	 * @param string $event   Audit event: `session_closed` or `session_expired`.
	 * @param string $reason  Reason.
	 * @phpstan-param Session $session
	 *
	 * @return void
	 */
	private function end( array $session, string $event, string $reason ): void {
		delete_option( self::OPTION );
		UpdateSentry_Companion_Package_Export::clean_up( $session['id'] );

		$this->audit->log(
			$event,
			array(
				'reason'  => $reason,
				'exports' => $session['exports'],
				'bytes'   => $session['bytes'],
			),
			$session['id']
		);
	}

	/**
	 * Reads the stored session without checking expiry.
	 *
	 * @return Session|null Session, or null.
	 */
	private function stored(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) || ! isset( $stored['id'], $stored['expires_at'] ) ) {
			return null;
		}

		return array(
			'id'         => (string) $stored['id'],
			'opened_at'  => (int) ( $stored['opened_at'] ?? 0 ),
			'expires_at' => (int) $stored['expires_at'],
			'exports'    => (int) ( $stored['exports'] ?? 0 ),
			'bytes'      => (int) ( $stored['bytes'] ?? 0 ),
		);
	}

	/**
	 * Stores the session.
	 *
	 * @param array $session Session.
	 * @phpstan-param Session $session
	 *
	 * @return void
	 */
	private function save( array $session ): void {
		update_option( self::OPTION, $session, false );
	}
}
