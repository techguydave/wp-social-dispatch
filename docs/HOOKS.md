# Hooks

Every action and filter Social Dispatch fires. Hook names start with `socdis_`
(enforced by `.semgrep/rules/socdis-prefix.yml`). Each hook also has a docblock at
the line that fires it; this page is the index. Changing a hook's name,
arguments or meaning is a breaking change and needs a MAJOR version (see
`CLAUDE.md`).

## Actions

### `socdis_booted`

Fires once, when WordPress loads the plugin file, after Social Dispatch has
registered its own hooks. This is before `plugins_loaded`, so a plugin that
loads later should check `did_action( 'socdis_booted' )`. Use it to wire in extensions, such
as additional platform adapters, after the core plugin is ready.

| Parameter | Type | Description |
|---|---|---|
| `$plugin` | `SocialDispatch\Plugin` | The plugin instance. |

Fired in: `src/Plugin.php` (`Plugin::boot()`). Since: 0.1.0.

```php
add_action( 'socdis_booted', static function ( SocialDispatch\Plugin $plugin ): void {
	// Register an extension here.
} );
```

### `socdis_target_transitioned`

Fires after a target's state change has been committed to the database.
Notifications hang off this hook. Listeners see the new state and cannot veto
the change.

| Parameter | Type | Description |
|---|---|---|
| `$after` | `SocialDispatch\Targets\Target` | The target after the change. |
| `$before` | `SocialDispatch\Targets\Target` | The target before the change. |
| `$transition` | `string` | The transition, such as `approve`, `revoke` or `publish` (see `SocialDispatch\Workflow\Transition`). |
| `$actor_id` | `int` | The acting user; `0` for the system. |

Fired in: `src/Targets/TransitionHooks.php`. Since: 0.2.0.

```php
add_action( 'socdis_target_transitioned', static function ( $after, $before, string $transition, int $actor_id ): void {
	if ( 'revoke' === $transition ) {
		// Tell the account's approvers the target needs approval again.
	}
}, 10, 4 );
```

### `socdis_target_content_edited`

Fires after the content of a draft or pending target was changed. The author
is told about a review edit through this hook. It does not fire for an edit of
a sent post, which is a transition (`socdis_target_transitioned` with `edit`).

| Parameter | Type | Description |
|---|---|---|
| `$after` | `SocialDispatch\Targets\Target` | The target after the edit. |
| `$before` | `SocialDispatch\Targets\Target` | The target before the edit. |
| `$actor_id` | `int` | The editing user. |
| `$review` | `bool` | True when an Approve holder edited a pending target. |

Fired in: `src/Rest/TargetsController.php`. Since: 0.2.0.

```php
add_action( 'socdis_target_content_edited', static function ( $after, $before, int $actor_id, bool $review ): void {
	if ( $review ) {
		// An approver changed someone else's text before approving it.
	}
}, 10, 4 );
```

### `socdis_target_removed`

Fires after a draft was taken off its post again: the account's box was
cleared before anything was sent or submitted, and the target's row is gone
with what was written for the account. Only a draft can be removed, and only
while nothing it made is on its platform, so nothing on a platform changes.
Fires after the database transaction; listeners cannot veto it. A target that
is further along is never removed: it is withdrawn or deleted from its
platform, which are transitions (`socdis_target_transitioned`).

| Parameter | Type | Description |
|---|---|---|
| `$target` | `SocialDispatch\Targets\Target` | The target as it was just before it was removed. Its ID no longer names a row. |
| `$actor_id` | `int` | The user who removed it. |

Fired in: `src/Targets/TransitionHooks.php`. Since: 2.2.0.

```php
add_action( 'socdis_target_removed', static function ( $target, int $actor_id ): void {
	// Drop what an extension kept for this target.
}, 10, 2 );
```

### `socdis_account_needs_reconnect`

Fires when a platform has refused an account's credentials and the account
stops working. Fires once per outage: not again while the account still needs
reconnecting. Since 2.4.0 it does not fire for an account that was
disconnected while the check ran, because that account stays disconnected.

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialDispatch\Accounts\Account` | The account, now with the status `needs_reconnect`. Holds no credentials. |
| `$reason` | `string` | Why, in words safe to show to users. |

Fired in: `src/Health/AccountMonitor.php`. Since: 0.2.0.

```php
add_action( 'socdis_account_needs_reconnect', static function ( $account, string $reason ): void {
	// Post to the team's chat that the account needs attention.
}, 10, 2 );
```

### `socdis_account_token_expiring`

Fires when an account's token will expire soon and the platform offers no
silent renewal. Fires once at each of 14, 7 and 1 days before the expiry.

| Parameter | Type | Description |
|---|---|---|
| `$account` | `SocialDispatch\Accounts\Account` | The account. Holds no credentials. |
| `$days` | `int` | Whole days left, never below 0. |

Fired in: `src/Health/AccountMonitor.php`. Since: 0.2.0.

```php
add_action( 'socdis_account_token_expiring', static function ( $account, int $days ): void {
	// Add a reminder to reconnect the account.
}, 10, 2 );
```

## Scheduled actions

Queued with Action Scheduler in the `social-dispatch` group
(`src/Queue/ActionSchedulerQueue.php`). They are hooks too, so their names and
arguments follow the same versioning rules. All of them have handlers: send and poll since Phase 5; edit,
delete and health since Phase 6; the event check since 2.0.0.

| Hook | Arguments | Since |
|---|---|---|
| `socdis_job_send` | target ID, authorising user ID | 0.2.0 |
| `socdis_job_poll` | target ID, attempt (0 for the watchdog that follows every send, 1 and up for a post waiting on its media) | 0.2.0 |
| `socdis_job_edit` | target ID, editing user ID | 0.2.0 |
| `socdis_job_delete` | target ID, deleting user ID, repost flag | 0.2.0 |
| `socdis_job_health` | none (daily) | 0.2.0 |
| `socdis_job_prune_audit` | none (daily) | 0.2.0 |
| `socdis_job_events` | event post ID, ID of the user who saved it (queued 20 seconds after a shared event is saved; brings its live events up to date or makes new dates) | 2.0.0 |

## Filters

### `socdis_register_adapters`

Filters the platform adapters (`src/Adapters/Registry.php`). Add an entry to
support another platform, or remove one to hide a platform on this site.

| Parameter | Type | Description |
|---|---|---|
| `$factories` | `array<string, callable\|string>` | Platform slug to a callable returning an object that implements `SocialDispatch\Adapters\Adapter`, or the name of such a class whose constructor needs no arguments. The key must equal the adapter's `slug()` and match `^[a-z][a-z0-9_]{0,31}$`; other entries are ignored. |

Since 0.2.0. The core entries are `discord`, `ridewithgps` (since 2.0.0),
`bluesky`, `facebook`, `instagram` and `threads`, plus `mock` when the mock
platform is on.

```php
add_filter( 'socdis_register_adapters', function ( array $factories ): array {
	unset( $factories['threads'] ); // This site does not use Threads.
	return $factories;
} );
```

An adapter added this way must make its requests through a
`SocialDispatch\Http\Client` limited to the platform's own hosts
(`Client::for_hosts()`).

### `socdis_event_sources`

Filters the events plugins whose events can be shared as events
(`src/Events/Sources.php`). Add a source to share the events of another
events plugin with accounts that make events (Discord server events, Ride
with GPS).

| Parameter | Type | Description |
|---|---|---|
| `$sources` | `array<int, SocialDispatch\Events\EventSource>` | The sources: Events Manager, The Events Calendar and Divi Events Extended. An entry that does not implement the interface, or whose `slug()` does not match `^[a-z][a-z0-9_]{0,31}$`, is ignored. |

Since 2.0.0. A source names its post types and reads one post into a
`SocialDispatch\Events\EventDetails`: description, time zone, place, whether
it repeats, the rule of the series (everything about it except its dates) and
its dates to come. It must only read: Social Dispatch never writes to an
events plugin's data. The post type still has to be ticked under Settings,
"Content that can be shared".

```php
add_filter( 'socdis_event_sources', static function ( array $sources ): array {
	$sources[] = new My_Calendar_Source(); // implements SocialDispatch\Events\EventSource.
	return $sources;
} );
```

### `socdis_notification_email`

Filters whether a notification is also sent by email
(`src/Notifications/Notifier.php`). The admin notice is left either way.

| Parameter | Type | Description |
|---|---|---|
| `$send` | `bool` | Whether to send. Starts as the "email notifications" setting (on by default), and false for events that only leave a notice. |
| `$event` | `string` | The event: `pending`, `approved`, `rejected`, `sent`, `failed`, `delete_failed`, `edit_failed`, `review_edit`, `needs_reconnect`, `token_expiring`, since 2.0.0 `update_requested` (an event's update waits for approval) or `update_approved`, or since 2.1.0 `update_rejected` (that update was rejected, with a reason). |
| `$user_id` | `int` | The recipient. |

Since 0.2.0.

```php
// Email failures and account problems only.
add_filter( 'socdis_notification_email', static function ( bool $send, string $event ): bool {
	return $send && in_array( $event, array( 'failed', 'needs_reconnect', 'token_expiring' ), true );
}, 10, 2 );
```
