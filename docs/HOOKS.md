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

## Filters

None yet.
