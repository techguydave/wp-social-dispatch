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

## Scheduled actions

Queued with Action Scheduler in the `social-dispatch` group
(`src/Queue/ActionSchedulerQueue.php`). They are hooks too, so their names and
arguments follow the same versioning rules. Handlers for the send, edit and
delete jobs arrive with the adapters.

| Hook | Arguments | Since |
|---|---|---|
| `socdis_job_send` | target ID, authorising user ID | 0.2.0 |
| `socdis_job_edit` | target ID, editing user ID | 0.2.0 |
| `socdis_job_delete` | target ID, deleting user ID, repost flag | 0.2.0 |
| `socdis_job_prune_audit` | none (daily) | 0.2.0 |

## Filters

None yet.
