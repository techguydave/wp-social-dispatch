<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * Sits at the top of the architecture (docs/ARCHITECTURE.md, section 1): the
 * main plugin file calls Plugin::instance()->boot(), and this class registers
 * every WordPress hook the plugin needs, and builds the core services (storage,
 * permissions, workflow, audit) on first use, the REST controllers, and the
 * admin and block editor screens. Later phases add the job handlers and
 * adapters here.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Access\NoPlatformFeatures;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Access\WpUserDirectory;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Admin\SocialPostsScreen;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\KeyHealth;
use SocialDispatch\Crypto\KeyRing;
use SocialDispatch\Database\Migrator;
use SocialDispatch\Grants\GrantRepository;
use SocialDispatch\Grants\GrantService;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Rest\AccountsController;
use SocialDispatch\Rest\Controller;
use SocialDispatch\Rest\GrantsController;
use SocialDispatch\Rest\ItemsController;
use SocialDispatch\Rest\TargetPresenter;
use SocialDispatch\Rest\TargetsController;
use SocialDispatch\Support\MockPlatform;
use SocialDispatch\Support\RateLimiter;
use SocialDispatch\Support\SystemClock;
use SocialDispatch\Targets\EffectiveContent;
use SocialDispatch\Targets\TargetRepository;
use SocialDispatch\Targets\TransitionHooks;
use SocialDispatch\Workflow\Workflow;

/**
 * Boots the plugin and owns its top-level WordPress hooks.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Global capability that allows managing accounts, grants and settings.
	 *
	 * Granted to administrators on activation. It is never granted or revoked
	 * through any plugin screen or route, so nobody can escalate to it from
	 * inside the plugin (threat model, threat 4).
	 *
	 * @since 0.1.0
	 * @var string
	 */
	public const CAP_MANAGE_SETTINGS = 'socdis_manage_settings';

	/**
	 * Slug of the top-level admin page.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	public const MENU_SLUG = 'social-dispatch';

	/**
	 * Script handle for the admin bundle.
	 *
	 * @since 0.1.0
	 * @var string
	 */
	public const SCRIPT_HANDLE = 'social-dispatch-admin';

	/**
	 * Script handle for the block editor sidebar bundle.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const EDITOR_HANDLE = 'social-dispatch-editor';

	/**
	 * The single instance.
	 *
	 * @since 0.1.0
	 * @var Plugin|null
	 */
	private static ?Plugin $instance = null;

	/**
	 * Whether boot() has already run, so hooks are never registered twice.
	 *
	 * @since 0.1.0
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Services built so far, by name.
	 *
	 * @since 0.2.0
	 * @var array<class-string, object>
	 */
	private array $services = array();

	/**
	 * Returns the shared instance.
	 *
	 * @since 0.1.0
	 *
	 * @return Plugin The plugin instance.
	 */
	public static function instance(): Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Registers the plugin's WordPress hooks. Safe to call more than once.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}
		$this->booted = true;

		add_action( 'init', array( $this, 'load_textdomain' ) );
		// Before WordPress adds the Social Posts sub-item (priority 10), so the plugin's own page comes first in its menu.
		add_action( 'admin_menu', array( $this, 'register_admin_page' ), 9 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );

		// Schema updates run before anything reads the tables, including cron and jobs.
		add_action( 'plugins_loaded', array( Migrator::class, 'maybe_migrate' ), 5 );
		SocialPost::register();
		( new SocialPostsScreen( $this->targets(), $this->accounts() ) )->register();
		$this->meta_capabilities()->register();
		add_action( 'deleted_user', array( $this, 'forget_deleted_user' ) );
		add_filter( 'site_status_tests', array( $this, 'add_site_health_tests' ) );
		add_action( 'action_scheduler_init', array( ActionSchedulerQueue::class, 'ensure_recurring' ) );
		add_action( ActionSchedulerQueue::PRUNE_AUDIT, array( $this, 'prune_audit_log' ) );

		/**
		 * Fires once Social Dispatch has registered its own hooks.
		 *
		 * Lets extensions, such as additional platform adapters, wire
		 * themselves in after the core plugin is ready.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The plugin instance.
		 */
		do_action( 'socdis_booted', $this );
	}

	/**
	 * Activation: grants the settings capability to administrators.
	 *
	 * Uses the role API rather than a custom table so that WordPress's own
	 * capability checks, including multisite super admins, keep working.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function activate(): void {
		$role = get_role( 'administrator' );
		if ( null !== $role ) {
			$role->add_cap( self::CAP_MANAGE_SETTINGS );
		}
		Migrator::migrate();
	}

	/**
	 * Deactivation: deliberately keeps all data and capabilities.
	 *
	 * Deactivating is often temporary (debugging, updates). Data is removed
	 * only by uninstall.php, and only when the "remove data" setting is on.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		// Intentionally empty: see the docblock.
	}

	/**
	 * Loads translations for the plugin's text domain.
	 *
	 * The plugin is not distributed through WordPress.org, so WordPress will
	 * not load its translations automatically; they ship in /languages.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function load_textdomain(): void {
		load_plugin_textdomain( 'social-dispatch', false, dirname( plugin_basename( SOCDIS_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Adds the top-level admin page and its own entry in the sub-menu.
	 *
	 * Settings managers and anyone holding at least one per-account grant see
	 * it; users with no grants see no plugin menus at all (section 4.4).
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		add_menu_page(
			__( 'Social Dispatch', 'social-dispatch' ),
			__( 'Social Dispatch', 'social-dispatch' ),
			MetaCapabilities::USE_PLUGIN,
			self::MENU_SLUG,
			array( $this, 'render_admin_page' ),
			'dashicons-share',
			26
		);
		// Named for what the page opens on; without it WordPress would repeat "Social Dispatch" above "Social Posts".
		add_submenu_page(
			self::MENU_SLUG,
			__( 'Social Dispatch', 'social-dispatch' ),
			__( 'Social Queue', 'social-dispatch' ),
			MetaCapabilities::USE_PLUGIN,
			self::MENU_SLUG
		);
	}

	/**
	 * Renders the admin page shell that the React app mounts into.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function render_admin_page(): void {
		// The menu already requires the capability, but screens re-check on the
		// server so that a direct request never relies on the menu being hidden.
		if ( ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'social-dispatch' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Social Dispatch', 'social-dispatch' ) . '</h1>';
		$this->render_key_notice();
		echo '<div id="social-dispatch-root"></div></div>';
	}

	/**
	 * Enqueues the admin bundle on the plugin's own page and on the social post edit screen.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Also on the "Add" and "Edit Social Post" screens.
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		$editing = in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && SocialPostsScreen::is_screen();
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook_suffix && ! $editing ) {
			return;
		}
		// Each account's media comes from the Media Library (threat 16), which the block editor already loads for itself.
		wp_enqueue_media();
		$this->enqueue_bundle( self::SCRIPT_HANDLE, 'index' );
	}

	/**
	 * Enqueues the block editor sidebar for shareable post types.
	 *
	 * Users with no grants get no sidebar, like every other plugin screen
	 * (section 4.4). The sidebar's data comes from REST routes that check
	 * again, so this only keeps the script away from pages it cannot serve.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function enqueue_editor_assets(): void {
		$screen = get_current_screen();
		if ( null === $screen || ! in_array( $screen->post_type, Settings::post_types(), true ) || ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			return;
		}
		$this->enqueue_bundle( self::EDITOR_HANDLE, 'editor' );
	}

	/**
	 * Registers the REST routes (docs/ARCHITECTURE.md, section 9).
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$limiter   = new RateLimiter( new SystemClock() );
		$presenter = new TargetPresenter( $this->authorizer(), $this->accounts(), new EffectiveContent() );

		$controllers = array(
			new AccountsController( $this->accounts(), $this->resolver(), $this->audit() ),
			new GrantsController( $this->grant_service(), $this->grants(), $this->accounts(), $this->resolver(), $this->audit(), $limiter ),
			new ItemsController( $this->workflow(), $this->targets(), $this->accounts(), $this->authorizer(), $presenter ),
			new TargetsController( $this->workflow(), $this->targets(), $this->accounts(), $this->resolver(), $presenter, $this->audit(), $limiter ),
		);
		foreach ( $controllers as $controller ) {
			$controller->register_routes();
		}
	}

	/**
	 * Enqueues one built bundle with its styles, translations and boot data.
	 *
	 * @since 0.2.0
	 *
	 * @param string $handle Script and style handle.
	 * @param string $name   Bundle name in /build, without extension.
	 * @return void
	 *
	 * @phpstan-param non-empty-string $handle
	 */
	private function enqueue_bundle( string $handle, string $name ): void {
		$asset_file = SOCDIS_PLUGIN_DIR . 'build/' . $name . '.asset.php';
		if ( ! is_readable( $asset_file ) ) {
			return;
		}

		// The asset file is generated by @wordpress/scripts at build time; read it
		// defensively so a stale or hand-edited build cannot cause a fatal error.
		$asset   = require $asset_file;
		$deps    = array();
		$version = SOCDIS_VERSION;
		if ( is_array( $asset ) ) {
			$listed = $asset['dependencies'] ?? array();
			foreach ( is_array( $listed ) ? $listed : array() as $dep ) {
				if ( is_string( $dep ) && '' !== $dep ) {
					$deps[] = $dep;
				}
			}
			if ( isset( $asset['version'] ) && is_string( $asset['version'] ) ) {
				$version = $asset['version'];
			}
		}

		wp_enqueue_script(
			$handle,
			plugins_url( 'build/' . $name . '.js', SOCDIS_PLUGIN_FILE ),
			$deps,
			$version,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( $handle, 'social-dispatch', SOCDIS_PLUGIN_DIR . 'languages' );

		// Boot data holds no secrets: who the user is to the plugin, and where its screens live (threat 15).
		$boot = wp_json_encode(
			array(
				'restNamespace'  => Controller::REST_NAMESPACE,
				'manageSettings' => current_user_can( self::CAP_MANAGE_SETTINGS ),
				'mockEnabled'    => MockPlatform::enabled(),
				'adminUrl'       => admin_url( 'admin.php?page=' . self::MENU_SLUG ),
				'version'        => SOCDIS_VERSION,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);
		if ( false !== $boot ) {
			wp_add_inline_script( $handle, 'window.socdisBoot = ' . $boot . ';', 'before' );
		}

		// Both bundles import the same stylesheet, which the build emits once.
		if ( is_readable( SOCDIS_PLUGIN_DIR . 'build/style-index.css' ) ) {
			wp_enqueue_style(
				$handle,
				plugins_url( 'build/style-index.css', SOCDIS_PLUGIN_FILE ),
				array( 'wp-components' ),
				$version
			);
			wp_style_add_data( $handle, 'rtl', 'replace' );
		}
	}

	/**
	 * Adds the encryption key test to Site Health.
	 *
	 * The key ring is only built when Site Health asks, not on every request.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $tests Site Health's tests.
	 * @return mixed The tests with ours added.
	 */
	public function add_site_health_tests( mixed $tests ): mixed {
		return ( new KeyHealth( $this->key_ring() ) )->add_test( $tests );
	}

	/**
	 * Tells settings managers how to add an encryption key when there is none.
	 *
	 * Section 7: the key normally comes from SOCDIS_ENCRYPTION_KEY or, without
	 * it, from WordPress's own security keys, so most sites never see this.
	 * When neither gives a usable key, connecting accounts is refused, and
	 * this shows the exact line to add with a freshly generated key.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	private function render_key_notice(): void {
		if ( ! current_user_can( self::CAP_MANAGE_SETTINGS ) || $this->cipher()->ready() ) {
			return;
		}
		printf(
			'<div class="notice notice-warning inline"><p>%s</p><p><code>%s</code></p></div>',
			esc_html__( 'Social Dispatch needs an encryption key before accounts can be connected. The SOCDIS_ENCRYPTION_KEY in wp-config.php is not valid, or it is not set and the WordPress security keys (LOGGED_IN_KEY and LOGGED_IN_SALT) are missing, too short or not unique. Add or replace this line in wp-config.php, above "That\'s all, stop editing!":', 'social-dispatch' ),
			esc_html( "define( 'SOCDIS_ENCRYPTION_KEY', '" . KeyRing::generate() . "' );" )
		);
	}

	/**
	 * Orphans a deleted user's targets and removes their user grants (Example 17).
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The deleted user.
	 * @return void
	 */
	public function forget_deleted_user( $user_id ): void {
		$user_id = absint( $user_id );
		$this->targets()->orphan_author( $user_id );
		$this->grants()->remove_user( $user_id );
		$this->resolver()->flush();
		$this->audit()->log( 'user.deleted', 'ok', get_current_user_id(), null, null, null, array( 'deleted_user_id' => $user_id ) );
	}

	/**
	 * Runs the daily audit retention job.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function prune_audit_log(): void {
		$this->audit()->prune( Settings::audit_retention_days() );
	}

	/**
	 * The state machine.
	 *
	 * @since 0.2.0
	 *
	 * @return Workflow The service.
	 */
	public function workflow(): Workflow {
		return $this->service(
			Workflow::class,
			fn (): Workflow => new Workflow(
				$this->targets(),
				$this->authorizer(),
				$this->audit(),
				new ActionSchedulerQueue(),
				new EffectiveContent(),
				new SystemClock(),
				new TransitionHooks()
			)
		);
	}

	/**
	 * Effective grants.
	 *
	 * @since 0.2.0
	 *
	 * @return Resolver The service.
	 */
	public function resolver(): Resolver {
		return $this->service( Resolver::class, fn (): Resolver => new Resolver( $this->grants(), new WpUserDirectory(), Settings::admins_get_all() ) );
	}

	/**
	 * Target permission checks.
	 *
	 * @since 0.2.0
	 *
	 * @return TargetAuthorizer The service.
	 */
	public function authorizer(): TargetAuthorizer {
		return $this->service( TargetAuthorizer::class, fn (): TargetAuthorizer => new TargetAuthorizer( $this->resolver(), $this->accounts(), new NoPlatformFeatures() ) );
	}

	/**
	 * Grant changes.
	 *
	 * @since 0.2.0
	 *
	 * @return GrantService The service.
	 */
	public function grant_service(): GrantService {
		return $this->service( GrantService::class, fn (): GrantService => new GrantService( $this->grants(), $this->accounts(), $this->resolver(), $this->audit() ) );
	}

	/**
	 * Account storage.
	 *
	 * @since 0.2.0
	 *
	 * @return AccountRepository The service.
	 */
	public function accounts(): AccountRepository {
		return $this->service( AccountRepository::class, fn (): AccountRepository => new AccountRepository( $this->cipher() ) );
	}

	/**
	 * Target storage.
	 *
	 * @since 0.2.0
	 *
	 * @return TargetRepository The service.
	 */
	public function targets(): TargetRepository {
		return $this->service( TargetRepository::class, fn (): TargetRepository => new TargetRepository() );
	}

	/**
	 * Grant storage.
	 *
	 * @since 0.2.0
	 *
	 * @return GrantRepository The service.
	 */
	public function grants(): GrantRepository {
		return $this->service( GrantRepository::class, fn (): GrantRepository => new GrantRepository() );
	}

	/**
	 * The audit log.
	 *
	 * @since 0.2.0
	 *
	 * @return AuditLog The service.
	 */
	public function audit(): AuditLog {
		return $this->service( AuditLog::class, fn (): AuditLog => new AuditLog() );
	}

	/**
	 * The encryption keys: the wp-config.php constant, or a key derived from the salts.
	 *
	 * @since 0.2.0
	 *
	 * @return KeyRing The service.
	 */
	public function key_ring(): KeyRing {
		return $this->service( KeyRing::class, static fn (): KeyRing => KeyRing::from_constants() );
	}

	/**
	 * Credential encryption.
	 *
	 * @since 0.2.0
	 *
	 * @return Cipher The service.
	 */
	public function cipher(): Cipher {
		return $this->service( Cipher::class, fn (): Cipher => new Cipher( $this->key_ring() ) );
	}

	/**
	 * The map_meta_cap handler.
	 *
	 * @since 0.2.0
	 *
	 * @return MetaCapabilities The service.
	 */
	public function meta_capabilities(): MetaCapabilities {
		return $this->service( MetaCapabilities::class, fn (): MetaCapabilities => new MetaCapabilities( $this->resolver(), $this->authorizer(), $this->targets() ) );
	}

	/**
	 * Returns a service, building it once.
	 *
	 * @since 0.2.0
	 *
	 * @template T of object
	 * @param string        $name    The service class.
	 * @param callable(): T $factory Builds it.
	 * @return T The service.
	 *
	 * @phpstan-param class-string<T> $name
	 */
	private function service( string $name, callable $factory ): object {
		$service = $this->services[ $name ] ?? null;
		if ( ! $service instanceof $name ) {
			$service                 = $factory();
			$this->services[ $name ] = $service;
		}
		return $service;
	}
}
