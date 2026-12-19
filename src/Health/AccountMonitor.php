<?php
/**
 * Watches the health of connected accounts.
 *
 * @package SocialDispatch
 * @since   0.2.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Health;

use SocialDispatch\Accounts\Account;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Adapters\Failure;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Scrubber;
use SocialDispatch\Targets\Target;
use SocialDispatch\Workflow\Clock;

/**
 * The daily health job and the one place an account is marked as needing reconnection
 * (docs/ARCHITECTURE.md, section 11).
 *
 * A check asks the platform one cheap question with the stored credentials.
 * That also renews what an adapter renews on use (Bluesky sessions, Threads
 * tokens), so an account nobody has posted to for weeks does not expire quietly.
 *
 * @since 0.2.0
 */
final class AccountMonitor {

	/**
	 * Days before a known token expiry at which administrators are warned.
	 *
	 * @since 0.2.0
	 * @var list<int>
	 */
	public const WARN_DAYS = array( 14, 7, 1 );

	/**
	 * Builds the monitor.
	 *
	 * @since 0.2.0
	 *
	 * @param AccountRepository $accounts Account storage.
	 * @param Registry          $registry The adapters.
	 * @param AuditLog          $audit    The audit log.
	 * @param Clock             $clock    Time source.
	 */
	public function __construct(
		private readonly AccountRepository $accounts,
		private readonly Registry $registry,
		private readonly AuditLog $audit,
		private readonly Clock $clock,
	) {
	}

	/**
	 * Runs the daily job: checks every connected account and warns about tokens that will expire.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function run(): void {
		foreach ( $this->accounts->all() as $account ) {
			if ( Account::DISCONNECTED === $account->status ) {
				continue;
			}
			$checked = $this->check( $account->id );
			if ( null !== $checked ) {
				$this->warn_of_expiry( $checked );
			}
		}
	}

	/**
	 * Checks one account with its platform and stores what was learned.
	 *
	 * Only a rejected credential changes the account's status. A platform
	 * that cannot be reached, or is rate limiting, says nothing about the
	 * account, so the account stays usable and the error is only recorded.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 A disconnect made while the platform is asked stands, and is not recorded as a recovery.
	 *
	 * @param int $account_id The account.
	 * @return Account|null The account after the check; null when it does not exist.
	 */
	public function check( int $account_id ): ?Account {
		$account = $this->accounts->find( $account_id );
		if ( null === $account || Account::DISCONNECTED === $account->status ) {
			return $account;
		}

		$adapter = $this->registry->get( $account->platform );
		if ( null === $adapter ) {
			$this->store( $account_id, false, __( 'This account\'s platform is not available on this site.', 'social-dispatch' ), null );
			return $this->accounts->find( $account_id );
		}

		$connection = $this->accounts->connection( $account_id );
		if ( null === $connection ) {
			$this->needs_reconnect( $account_id, __( 'The stored credentials of this account cannot be read. Reconnect the account.', 'social-dispatch' ) );
			return $this->accounts->find( $account_id );
		}

		$result  = $adapter->check_health( $connection );
		$failure = $result->failure;
		if ( null === $failure ) {
			$this->store( $account_id, true, null, $result->data['quota'] ?? null );
			if ( Account::NEEDS_RECONNECT === $account->status ) {
				// The platform accepts the credentials again, so whatever made it refuse them has passed.
				$this->accounts->set_status( $account_id, Account::ACTIVE );
				// Unless someone disconnected the account while the platform was asked: that stands (found in the fourth review).
				if ( true === $this->accounts->find( $account_id )?->is_active() ) {
					$this->audit->log( 'account.recovered', 'ok', 0, $account_id, null, null );
				}
			}
			return $this->accounts->find( $account_id );
		}

		$message = Scrubber::shared()->scrub( $failure->message );
		if ( Failure::AUTH === $failure->kind ) {
			$this->needs_reconnect( $account_id, $message );
		} else {
			$this->store( $account_id, false, $message, null );
			$this->audit->log( 'account.health', 'error', 0, $account_id, null, null, array( 'reason' => $message ) );
		}
		return $this->accounts->find( $account_id );
	}

	/**
	 * Marks an account as needing reconnection, because its platform refused its credentials.
	 *
	 * Administrators are told once, when the account stops working, not on
	 * every later failure of the same account.
	 *
	 * @since 0.2.0
	 * @since 2.4.0 Tells nobody when the account was disconnected meanwhile.
	 *
	 * @param int         $account_id The account.
	 * @param string      $reason     User-safe reason; scrubbed again here.
	 * @param Target|null $target     The target whose job met the refusal, if any, for the audit entry.
	 * @return void
	 */
	public function needs_reconnect( int $account_id, string $reason, ?Target $target = null ): void {
		$account = $this->accounts->find( $account_id );
		if ( null === $account || Account::DISCONNECTED === $account->status ) {
			return;
		}
		$reason = Scrubber::shared()->scrub( $reason );
		$this->accounts->set_status( $account_id, Account::NEEDS_RECONNECT );
		$this->store( $account_id, false, $reason, null );
		$this->audit->log( 'account.needs_reconnect', 'error', 0, $account_id, $target?->id, $target?->item_id, array( 'reason' => $reason ) );

		$after = $this->accounts->find( $account_id );
		// Told once per outage, and not at all when the account was disconnected while the platform was asked (found in the fourth review).
		if ( null === $after || ! $account->is_active() || Account::NEEDS_RECONNECT !== $after->status ) {
			return;
		}

		/**
		 * Fires when a platform has refused an account's credentials and the account stops working.
		 *
		 * Fires once per outage: not again while the account still needs reconnecting.
		 *
		 * @since 0.2.0
		 * @since 2.4.0 Not for an account that was disconnected while the check ran.
		 *
		 * @param Account $account The account, now with the status `needs_reconnect`. Holds no credentials.
		 * @param string  $reason  Why, in words safe to show to users.
		 */
		do_action( 'socdis_account_needs_reconnect', $after, $reason );
	}

	/**
	 * Warns administrators when an account's token is 14, 7 or 1 days from a known expiry.
	 *
	 * Each step warns once. A renewed token moves the expiry out again, which
	 * resets the steps.
	 *
	 * @since 0.2.0
	 *
	 * @param Account $account The account, as just checked.
	 * @return void
	 */
	private function warn_of_expiry( Account $account ): void {
		$warned = $account->health['expiry_warned'] ?? 0;
		$warned = is_int( $warned ) ? $warned : 0;
		if ( null === $account->token_expires_at || ! $account->is_active() ) {
			return;
		}

		$days = (int) ceil( ( $account->token_expires_at - $this->clock->now() ) / DAY_IN_SECONDS );
		$step = 0;
		foreach ( self::WARN_DAYS as $threshold ) {
			if ( $days <= $threshold ) {
				$step = $threshold;
			}
		}
		if ( $step === $warned ) {
			return;
		}
		$this->accounts->save_health( $account->id, array( 'expiry_warned' => $step ) );
		if ( 0 === $step ) {
			return;
		}

		/**
		 * Fires when an account's token will expire soon and the platform offers no silent renewal.
		 *
		 * Fires once at each of 14, 7 and 1 days before the expiry.
		 *
		 * @since 0.2.0
		 *
		 * @param Account $account The account. Holds no credentials.
		 * @param int     $days    Whole days left, never below 0.
		 */
		do_action( 'socdis_account_token_expiring', $account, max( 0, $days ) );
	}

	/**
	 * Stores the outcome of a check.
	 *
	 * @since 0.2.0
	 *
	 * @param int         $account_id The account.
	 * @param bool        $ok         Whether the platform accepted the credentials.
	 * @param string|null $error      User-safe error, when not.
	 * @param mixed       $quota      Quota figures the platform reported; anything but an array of them keeps the last ones.
	 * @return void
	 */
	private function store( int $account_id, bool $ok, ?string $error, mixed $quota ): void {
		$health = array(
			'checked_at' => $this->clock->now(),
			'ok'         => $ok,
			'error'      => $error,
		);
		$clean  = array();
		foreach ( array( 'posts_used', 'posts_total', 'deletes_used', 'deletes_total' ) as $name ) {
			if ( is_array( $quota ) && is_int( $quota[ $name ] ?? null ) && $quota[ $name ] >= 0 ) {
				$clean[ $name ] = $quota[ $name ];
			}
		}
		if ( array() !== $clean ) {
			$health['quota']            = $clean;
			$health['quota_checked_at'] = $this->clock->now();
		}
		$this->accounts->save_health( $account_id, $health );
	}
}
