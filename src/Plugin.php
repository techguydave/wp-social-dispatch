<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * Sits at the top of the architecture (docs/ARCHITECTURE.md, section 1): the
 * main plugin file calls Plugin::instance()->boot(), and this class registers
 * every WordPress hook the plugin needs, and builds the core services (storage,
 * permissions, workflow, audit) on first use, the REST controllers, and the
 * admin and block editor screens, the job handlers and the adapters.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch;

use SocialDispatch\Access\AdapterFeatures;
use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Access\TargetAuthorizer;
use SocialDispatch\Access\WpUserDirectory;
use SocialDispatch\Accounts\AccountRepository;
use SocialDispatch\Accounts\ConnectService;
use SocialDispatch\Adapters\Adapter;
use SocialDispatch\Adapters\AppCredentials;
use SocialDispatch\Adapters\Bluesky\BlueskyAdapter;
use SocialDispatch\Adapters\Capabilities;
use SocialDispatch\Adapters\ContentBuilder;
use SocialDispatch\Adapters\ContentValidator;
use SocialDispatch\Adapters\Discord\DiscordAdapter;
use SocialDispatch\Adapters\Meta\FacebookAdapter;
use SocialDispatch\Adapters\Meta\Graph;
use SocialDispatch\Adapters\Meta\InstagramAdapter;
use SocialDispatch\Adapters\Meta\MetaLogin;
use SocialDispatch\Adapters\Meta\ThreadsAdapter;
use SocialDispatch\Adapters\Meta\UnifiedLogin;
use SocialDispatch\Adapters\Mock\MockAdapter;
use SocialDispatch\Adapters\Registry;
use SocialDispatch\Adapters\RideWithGps\RideWithGpsAdapter;
use SocialDispatch\Admin\HelpTabs;
use SocialDispatch\Admin\ItemLifecycle;
use SocialDispatch\Admin\Notices;
use SocialDispatch\Admin\RightsPrompt;
use SocialDispatch\Admin\OAuthCallback;
use SocialDispatch\Admin\DashboardWidget;
use SocialDispatch\Admin\ShareBox;
use SocialDispatch\Admin\SharedTo;
use SocialDispatch\Admin\SocialPostsScreen;
use SocialDispatch\Audit\AuditLog;
use SocialDispatch\Crypto\Cipher;
use SocialDispatch\Crypto\KeyHealth;
use SocialDispatch\Crypto\KeyRing;
use SocialDispatch\Crypto\Rotator;
use SocialDispatch\Database\Migrator;
use SocialDispatch\Database\Schema;
use SocialDispatch\Events\EventContent;
use SocialDispatch\Events\EventSync;
use SocialDispatch\Events\EventWatcher;
use SocialDispatch\Events\OccurrenceRepository;
use SocialDispatch\Events\Sources;
use SocialDispatch\Grants\GrantRepository;
use SocialDispatch\Grants\GrantService;
use SocialDispatch\Health\AccountMonitor;
use SocialDispatch\Media\Collection;
use SocialDispatch\Http\Client;
use SocialDispatch\Notifications\NoticeStore;
use SocialDispatch\Notifications\Notifier;
use SocialDispatch\Notifications\Recipients;
use SocialDispatch\Permissions\Action;
use SocialDispatch\Permissions\Resolver;
use SocialDispatch\PostTypes\Records;
use SocialDispatch\PostTypes\SocialPost;
use SocialDispatch\Queue\ActionSchedulerQueue;
use SocialDispatch\Queue\SendJob;
use SocialDispatch\Queue\SyncJob;
use SocialDispatch\Rest\AccountsController;
use SocialDispatch\Rest\AuditController;
use SocialDispatch\Rest\ConnectController;
use SocialDispatch\Rest\Controller;
use SocialDispatch\Rest\Gate;
use SocialDispatch\Rest\GrantsController;
use SocialDispatch\Rest\ItemsController;
use SocialDispatch\Rest\MediaController;
use SocialDispatch\Rest\SettingsController;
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
	 * Page slug of the Social Posts list.
	 *
	 * @since 1.2.0
	 * @var string
	 */
	public const POSTS_SLUG = 'social-dispatch-posts';

	/**
	 * Page slug of the Social Queue, which 1.2.0 folded into the Social Posts list.
	 *
	 * The address still works: it redirects to the list.
	 *
	 * @since 0.2.0
	 * @deprecated 1.2.0 Use POSTS_SLUG.
	 * @var string
	 */
	public const QUEUE_SLUG = 'social-dispatch-queue';

	/**
	 * Slug of the "Settings" screen: accounts and permissions.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const ACCOUNTS_SLUG = 'social-dispatch-accounts';

	/**
	 * Slug of the schedule calendar screen.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const CALENDAR_SLUG = 'social-dispatch-calendar';

	/**
	 * Slug of the audit log screen.
	 *
	 * @since 0.2.0
	 * @var string
	 */
	public const AUDIT_SLUG = 'social-dispatch-audit';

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
		add_action( 'admin_menu', array( $this, 'register_more_pages' ), 11 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
		add_action( 'enqueue_block_editor_assets', array( $this, 'enqueue_editor_assets' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		// Threat 1: logged-out requests are refused for the whole namespace before a route is even matched.
		( new Gate() )->register();

		// Schema updates run before anything reads the tables, including cron and jobs.
		add_action( 'plugins_loaded', array( Migrator::class, 'maybe_migrate' ), 5 );
		SocialPost::register();
		Records::register();
		( new SocialPostsScreen( $this->shared_to() ) )->register();
		add_action( 'admin_init', array( $this->shared_to(), 'register' ) );
		( new ShareBox( $this->shared_to() ) )->register();
		( new DashboardWidget() )->register();
		( new Collection() )->register();
		$this->meta_capabilities()->register();
		add_action( 'deleted_user', array( $this, 'forget_deleted_user' ) );
		// Since 2.0.1, on a network: a user taken off a site keeps their account, so their grants on the site are removed with them.
		add_action( 'remove_user_from_blog', array( $this, 'forget_removed_user' ) );
		add_filter( 'site_status_tests', array( $this, 'add_site_health_tests' ) );
		add_action( 'action_scheduler_init', array( ActionSchedulerQueue::class, 'ensure_recurring' ) );
		add_action( ActionSchedulerQueue::PRUNE_AUDIT, array( $this, 'prune_audit_log' ) );
		// The same daily run tidies the grants of users who left the site while the plugin was not there to see it.
		add_action( ActionSchedulerQueue::PRUNE_AUDIT, array( $this, 'forget_departed_users' ) );
		add_action( ActionSchedulerQueue::SEND, array( $this, 'run_send_job' ), 10, 1 );
		add_action( ActionSchedulerQueue::POLL, array( $this, 'run_poll_job' ), 10, 2 );
		add_action( ActionSchedulerQueue::EDIT, array( $this, 'run_edit_job' ), 10, 2 );
		add_action( ActionSchedulerQueue::DELETE, array( $this, 'run_delete_job' ), 10, 3 );
		add_action( ActionSchedulerQueue::HEALTH, array( $this, 'run_health_job' ) );
		$this->event_watcher()->register();
		$this->notifier()->register();
		( new Notices( $this->notice_store() ) )->register();
		( new RightsPrompt( $this->accounts(), $this->grants() ) )->register();
		( new ItemLifecycle( $this->targets(), $this->notice_store(), $this->audit() ) )->register();
		foreach ( ConnectService::callback_actions() as $action ) {
			add_action( 'admin_post_' . $action, array( $this, 'handle_oauth_callback' ) );
		}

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
	 * Adds the top-level admin page and the plugin's own screens below it.
	 *
	 * Settings managers and anyone holding at least one per-account grant see
	 * the dashboard, the Social Posts list and the calendar; users with no
	 * grants see no plugin menus at all (section 4.4). Settings is for
	 * settings managers and the audit log for administrators
	 * (`socdis_view_audit`).
	 *
	 * @since 0.1.0
	 * @since 0.2.0 The calendar, accounts and audit log screens, and the count of posts waiting for approval.
	 * @since 1.2.0 "Social Queue" became "Social Posts", followed by "Add Social Post"; the old address redirects.
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		// The top-level title stays plain: WordPress derives the screens' hook names from it, so a count in it would change them.
		add_menu_page(
			__( 'Social Dispatch', 'social-dispatch' ),
			__( 'Social Dispatch', 'social-dispatch' ),
			MetaCapabilities::USE_PLUGIN,
			self::MENU_SLUG,
			array( $this, 'render_dashboard_page' ),
			'dashicons-share',
			26
		);
		$pending = current_user_can( MetaCapabilities::USE_PLUGIN ) ? $this->pending_approvals( get_current_user_id() ) : 0;
		$queue   = __( 'Social Posts', 'social-dispatch' );
		if ( $pending > 0 ) {
			$queue = sprintf(
				'%1$s <span class="awaiting-mod count-%2$d"><span class="pending-count" aria-hidden="true">%3$s</span><span class="screen-reader-text">%4$s</span></span>',
				$queue,
				$pending,
				number_format_i18n( $pending ),
				/* translators: %s: number of posts. */
				sprintf( _n( '%s post waiting for your approval', '%s posts waiting for your approval', $pending, 'social-dispatch' ), number_format_i18n( $pending ) )
			);
		}

		// Named for what the page opens on; without it WordPress would repeat "Social Dispatch" as the first sub-item.
		self::add_help( add_submenu_page( self::MENU_SLUG, __( 'Dashboard', 'social-dispatch' ), __( 'Dashboard', 'social-dispatch' ), MetaCapabilities::USE_PLUGIN, self::MENU_SLUG ), 'dashboard' );
		self::add_help( add_submenu_page( self::MENU_SLUG, __( 'Social Posts', 'social-dispatch' ), $queue, MetaCapabilities::USE_PLUGIN, self::POSTS_SLUG, array( $this, 'render_admin_page' ) ), 'queue' );
		add_submenu_page( self::MENU_SLUG, __( 'Add Social Post', 'social-dispatch' ), __( 'Add Social Post', 'social-dispatch' ), MetaCapabilities::COMPOSE, 'post-new.php?post_type=' . SocialPost::TYPE );
		// The old Social Queue address, kept so that bookmarks and links in old emails still arrive (Phase 10).
		$old = add_submenu_page( '', __( 'Social Posts', 'social-dispatch' ), '', MetaCapabilities::USE_PLUGIN, self::QUEUE_SLUG, '__return_null' );
		if ( false !== $old ) {
			add_action( 'load-' . $old, array( SocialPostsScreen::class, 'redirect_old_queue' ) );
		}
	}

	/**
	 * Adds the calendar, Settings and audit log screens below "Add Social Post".
	 *
	 * Runs after WordPress has added the post type's own list (priority 10),
	 * which `SocialPostsScreen` takes out again, so the menu reads in the
	 * order the work happens: the dashboard, the posts, adding one, the
	 * calendar, then Settings and the audit log.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function register_more_pages(): void {
		self::add_help( add_submenu_page( self::MENU_SLUG, __( 'Schedule calendar', 'social-dispatch' ), __( 'Calendar', 'social-dispatch' ), MetaCapabilities::USE_PLUGIN, self::CALENDAR_SLUG, array( $this, 'render_calendar_page' ) ), 'calendar' );
		self::add_help( add_submenu_page( self::MENU_SLUG, __( 'Settings', 'social-dispatch' ), __( 'Settings', 'social-dispatch' ), self::CAP_MANAGE_SETTINGS, self::ACCOUNTS_SLUG, array( $this, 'render_accounts_page' ) ), 'accounts' );
		self::add_help( add_submenu_page( self::MENU_SLUG, __( 'Audit log', 'social-dispatch' ), __( 'Audit log', 'social-dispatch' ), MetaCapabilities::VIEW_AUDIT, self::AUDIT_SLUG, array( $this, 'render_audit_page' ) ), 'audit' );
	}

	/**
	 * Gives a screen its Help tabs when it loads.
	 *
	 * @since 0.2.0
	 *
	 * @param string|false $hook   The screen's hook suffix, as add_submenu_page() returned it.
	 * @param string       $screen Which screen it is.
	 * @return void
	 */
	private static function add_help( string|false $hook, string $screen ): void {
		if ( is_string( $hook ) && '' !== $hook ) {
			add_action( 'load-' . $hook, static fn () => HelpTabs::add( $screen ) );
		}
	}

	/**
	 * Counts the posts waiting for approval on the accounts where the user holds Approve.
	 *
	 * Shown beside "Social Posts" in the menu. It counts by account, not by
	 * post, so it can include a post the different-approver rule keeps this
	 * user from approving; the list itself shows what they may do.
	 *
	 * @since 0.2.0
	 *
	 * @param int $user_id The user.
	 * @return int The number of targets.
	 */
	public function pending_approvals( int $user_id ): int {
		$ids = array();
		foreach ( $this->accounts()->all() as $account ) {
			if ( $this->authorizer()->holds( $user_id, $account->id, Action::Approve ) ) {
				$ids[] = $account->id;
			}
		}
		return $this->targets()->count_pending( $ids );
	}

	/**
	 * The address of one of the plugin's screens.
	 *
	 * @since 0.2.0
	 *
	 * @param string $slug One of the slug constants.
	 * @return string The admin URL.
	 */
	public static function screen_url( string $slug = self::MENU_SLUG ): string {
		return admin_url( 'admin.php?page=' . $slug );
	}

	/**
	 * Whether an admin page's hook suffix is one of the plugin's own screens.
	 *
	 * @since 0.2.0
	 *
	 * @param string $hook_suffix The hook suffix, which is also the screen's base.
	 * @return bool True for the queue, calendar, accounts and audit log screens.
	 */
	public static function is_plugin_screen( string $hook_suffix ): bool {
		return str_contains( $hook_suffix, '_page_' . self::MENU_SLUG );
	}

	/**
	 * Renders the dashboard's shell: the page the Social Dispatch menu opens on.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function render_dashboard_page(): void {
		$this->render_shell( 'dashboard', __( 'Social Dispatch', 'social-dispatch' ), MetaCapabilities::USE_PLUGIN );
	}

	/**
	 * Renders the shell of the Social Posts list.
	 *
	 * @since 0.1.0
	 * @since 1.2.0 The list is Social Posts; before, it was the Social Queue.
	 *
	 * @return void
	 */
	public function render_admin_page(): void {
		$this->render_shell( 'queue', __( 'Social Posts', 'social-dispatch' ), MetaCapabilities::USE_PLUGIN );
	}

	/**
	 * Renders the schedule calendar's shell.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function render_calendar_page(): void {
		$this->render_shell( 'calendar', __( 'Schedule calendar', 'social-dispatch' ), MetaCapabilities::USE_PLUGIN );
	}

	/**
	 * Renders the shell of the Settings screen: accounts and permissions.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function render_accounts_page(): void {
		$this->render_shell( 'accounts', __( 'Settings', 'social-dispatch' ), self::CAP_MANAGE_SETTINGS );
	}

	/**
	 * Renders the audit log's shell.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function render_audit_page(): void {
		$this->render_shell( 'audit', __( 'Audit log', 'social-dispatch' ), MetaCapabilities::VIEW_AUDIT );
	}

	/**
	 * Renders the shell of a screen, which the React app mounts into.
	 *
	 * @since 0.2.0
	 *
	 * @param string $screen     Which screen the app shows: "queue", "calendar", "accounts" or "audit".
	 * @param string $title      The heading.
	 * @param string $capability The capability the screen needs.
	 * @return void
	 */
	private function render_shell( string $screen, string $title, string $capability ): void {
		// The menu already requires the capability, but screens re-check on the
		// server so that a direct request never relies on the menu being hidden.
		if ( ! current_user_can( $capability ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'social-dispatch' ), 403 );
		}
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( $title ) . '</h1>';
		if ( 'queue' === $screen && current_user_can( MetaCapabilities::COMPOSE ) ) {
			printf(
				' <a href="%s" class="page-title-action">%s</a>',
				esc_url( admin_url( 'post-new.php?post_type=' . SocialPost::TYPE ) ),
				esc_html__( 'Add Social Post', 'social-dispatch' )
			);
		}
		echo '<hr class="wp-header-end" />';
		$this->render_key_notice();
		if ( 'accounts' === $screen ) {
			$this->render_connect_notice();
		}
		printf( '<div id="social-dispatch-root" data-screen="%s"></div></div>', esc_attr( $screen ) );
	}

	/**
	 * Enqueues the admin bundle on the plugin's own pages, the social post edit screen and the Dashboard.
	 *
	 * @since 0.1.0
	 * @since 0.2.0 Also on the "Add" and "Edit Social Post" screens.
	 * @since 1.1.0 Also on WordPress's Dashboard, for the widget.
	 * @since 2.0.0 Also on the classic edit screen of a shareable post, for the Social Dispatch box. A hook suffix that is no text loads nothing.
	 *
	 * @param mixed $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( mixed $hook_suffix ): void {
		// Like every callback WordPress calls, this takes what it is handed: other code can fire the hook with anything, and a type error here would stop the admin page.
		if ( ! is_string( $hook_suffix ) ) {
			return;
		}
		// The widget only reads the queue, so it needs the bundle but not the Media Library.
		if ( DashboardWidget::wanted( $hook_suffix ) ) {
			$this->enqueue_bundle( self::SCRIPT_HANDLE, 'index' );
			return;
		}
		$editing = in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) && SocialPostsScreen::is_screen();
		if ( ! self::is_plugin_screen( $hook_suffix ) && ! $editing && ! ShareBox::wanted( $hook_suffix ) ) {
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
		$presenter = new TargetPresenter( $this->authorizer(), $this->accounts(), $this->effective(), $this->registry(), $this->event_sync() );

		$controllers = array(
			new AccountsController( $this->accounts(), $this->resolver(), $this->audit(), $this->monitor(), $limiter, $this->registry() ),
			new AuditController( $this->audit() ),
			new ConnectController( $this->registry(), $this->connect_service(), $this->app_credentials(), $this->accounts(), $this->resolver(), $this->audit(), $limiter ),
			new GrantsController( $this->grant_service(), $this->grants(), $this->accounts(), $this->resolver(), $this->audit(), $limiter, $this->registry() ),
			new SettingsController( $this->rotator(), $this->audit(), $limiter ),
			new ItemsController( $this->workflow(), $this->targets(), $this->accounts(), $this->authorizer(), $presenter, $this->event_content() ),
			new TargetsController( $this->workflow(), $this->targets(), $this->accounts(), $this->resolver(), $presenter, $this->audit(), $limiter, $this->notifier(), $this->authorizer() ),
			new MediaController( new Collection() ),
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
				'viewAudit'      => current_user_can( MetaCapabilities::VIEW_AUDIT ),
				'canCompose'     => current_user_can( MetaCapabilities::COMPOSE ),
				'mockEnabled'    => MockPlatform::enabled(),
				'adminUrl'       => self::screen_url( self::POSTS_SLUG ),
				'urls'           => array(
					'dashboard' => self::screen_url(),
					'queue'     => self::screen_url( self::POSTS_SLUG ),
					// Where the audit log links a user name to; only for those WordPress lets list users.
					'users'     => current_user_can( 'list_users' ) ? admin_url( 'users.php' ) : '',
					'calendar'  => self::screen_url( self::CALENDAR_SLUG ),
					'accounts'  => self::screen_url( self::ACCOUNTS_SLUG ),
					'audit'     => self::screen_url( self::AUDIT_SLUG ),
					'newPost'   => admin_url( 'post-new.php?post_type=' . SocialPost::TYPE ),
					'trash'     => admin_url( 'edit.php?post_status=trash&post_type=' . SocialPost::TYPE ),
				),
				'platforms'      => $this->platform_facts(),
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
	 * What the screens need to know about each platform: its name and its limits on a post.
	 *
	 * These are public facts about the platforms (docs/PLATFORM-CAPABILITIES.md),
	 * so every user of the plugin may have them. They drive the character
	 * counters and hints; the server still validates every post.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, array<string, mixed>> Platform slug to facts.
	 */
	private function platform_facts(): array {
		$facts = array();
		foreach ( $this->registry()->all() as $slug => $adapter ) {
			$caps           = $adapter->capabilities();
			$facts[ $slug ] = array( 'name' => $adapter->name() ) + self::facts( $caps );
			// Since 2.0.0, where one account posts messages and makes events: an event's own limits, which replace the message's while a target makes an event.
			$facts[ $slug ]['event'] = null === $caps->event_rules ? null : self::facts( $caps->event_rules );
		}
		return $facts;
	}

	/**
	 * The limits of one kind of post, as the screens read them.
	 *
	 * @since 2.0.0
	 *
	 * @param Capabilities $caps The platform's rules for a message, or for an event.
	 * @return array<string, mixed> The facts.
	 */
	private static function facts( Capabilities $caps ): array {
		return array(
			'text_limit'     => $caps->text_limit,
			'text_unit'      => $caps->text_unit,
			'text_bytes'     => $caps->text_bytes,
			'max_media'      => $caps->max_media,
			'requires_media' => $caps->requires_media,
			'can_edit'       => $caps->can_edit,
			// Since 1.4.0, for the edit screen's Convert and Crop controls.
			'image_types'    => $caps->image_types,
			'image_bytes'    => $caps->image_bytes,
			'ratio_min'      => $caps->image_ratio_min,
			'ratio_max'      => $caps->image_ratio_max,
			// Since 1.5.0, for the "Send as an embed" switch.
			'embeds'         => $caps->embeds,
			// Since 2.0.0, for an account that makes events: the text is the event's name.
			'events'         => $caps->events,
			'event_limit'    => $caps->event_description,
			'event_routes'   => $caps->event_routes,
		);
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
	 * Shows the outcome of an OAuth connection the user has just come back from.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	private function render_connect_notice(): void {
		$notice = current_user_can( self::CAP_MANAGE_SETTINGS ) ? OAuthCallback::take_notice( get_current_user_id() ) : null;
		if ( null === $notice ) {
			return;
		}
		// The message can hold a platform's own words, which are untrusted (threat 11).
		printf(
			'<div class="notice notice-%s inline"><p>%s</p></div>',
			esc_attr( $notice['type'] ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * Runs a send job (section 5).
	 *
	 * The handler and its services are built only when a job actually runs.
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID.
	 * @return void
	 */
	public function run_send_job( $target_id ): void {
		$this->send_job()->send( $target_id );
	}

	/**
	 * Runs a poll job (section 5).
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID.
	 * @param mixed $attempt   Which check this is.
	 * @return void
	 */
	public function run_poll_job( $target_id, $attempt = 1 ): void {
		$this->send_job()->poll( $target_id, $attempt );
	}

	/**
	 * Runs an edit job (section 5).
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID.
	 * @param mixed $actor_id  The user who saved the edit.
	 * @return void
	 */
	public function run_edit_job( $target_id, $actor_id = 0 ): void {
		$this->sync_job()->edit( $target_id, $actor_id );
	}

	/**
	 * Runs a delete job (section 5).
	 *
	 * @since 0.2.0
	 *
	 * @param mixed $target_id The target ID.
	 * @param mixed $actor_id  The user who asked for the delete.
	 * @param mixed $repost    Whether to publish the target again afterwards.
	 * @return void
	 */
	public function run_delete_job( $target_id, $actor_id = 0, $repost = false ): void {
		$this->sync_job()->delete( $target_id, $actor_id, $repost );
	}

	/**
	 * Runs the daily health job: checks every account, then releases edits and deletes that never finished.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function run_health_job(): void {
		$this->monitor()->run();
		$this->sync_job()->release_stuck();
		// Since 2.0.0: repeating events get the dates that have entered their window.
		$this->event_sync()->top_up_all();
	}

	/**
	 * Receives the user back from a platform's OAuth screen.
	 *
	 * @since 0.2.0
	 *
	 * @return void
	 */
	public function handle_oauth_callback(): void {
		( new OAuthCallback( $this->connect_service(), $this->resolver() ) )->handle();
	}

	/**
	 * The platform adapters.
	 *
	 * @since 0.2.0
	 *
	 * @return Registry The service.
	 */
	public function registry(): Registry {
		return $this->service( Registry::class, fn (): Registry => new Registry( $this->core_adapters() ) );
	}

	/**
	 * Works out what a target posts, with the event behind it where there is one.
	 *
	 * @since 2.0.0
	 *
	 * @return EffectiveContent The service.
	 */
	public function effective(): EffectiveContent {
		return $this->service( EffectiveContent::class, fn (): EffectiveContent => new EffectiveContent( $this->event_content() ) );
	}

	/**
	 * Reads the event behind a target.
	 *
	 * @since 2.0.0
	 *
	 * @return EventContent The service.
	 */
	public function event_content(): EventContent {
		return $this->service( EventContent::class, fn (): EventContent => new EventContent( Sources::shared(), $this->accounts(), $this->registry() ) );
	}

	/**
	 * Keeps a target's events on its platform in step with WordPress.
	 *
	 * @since 2.0.0
	 *
	 * @return EventSync The service.
	 */
	public function event_sync(): EventSync {
		return $this->service(
			EventSync::class,
			fn (): EventSync => new EventSync(
				new OccurrenceRepository(),
				$this->event_content(),
				$this->effective(),
				$this->content_builder(),
				$this->targets(),
				$this->accounts(),
				$this->registry(),
				$this->authorizer(),
				$this->audit(),
				new SystemClock()
			)
		);
	}

	/**
	 * Carries a change of a WordPress event to the platforms it is live on.
	 *
	 * @since 2.0.0
	 *
	 * @return EventWatcher The service.
	 */
	public function event_watcher(): EventWatcher {
		return $this->service(
			EventWatcher::class,
			fn (): EventWatcher => new EventWatcher( $this->event_content(), $this->event_sync(), $this->targets(), $this->authorizer(), $this->workflow(), new ActionSchedulerQueue(), $this->notifier(), $this->audit() )
		);
	}

	/**
	 * Resolves a target's content for an adapter.
	 *
	 * @since 0.2.0
	 *
	 * @return ContentBuilder The service.
	 */
	public function content_builder(): ContentBuilder {
		return $this->service( ContentBuilder::class, fn (): ContentBuilder => new ContentBuilder( $this->effective(), null, $this->event_content() ) );
	}

	/**
	 * App credentials of the OAuth platforms.
	 *
	 * @since 0.2.0
	 *
	 * @return AppCredentials The service.
	 */
	public function app_credentials(): AppCredentials {
		return $this->service( AppCredentials::class, fn (): AppCredentials => new AppCredentials( $this->cipher() ) );
	}

	/**
	 * Connect and reconnect flows.
	 *
	 * @since 0.2.0
	 *
	 * @return ConnectService The service.
	 */
	public function connect_service(): ConnectService {
		return $this->service( ConnectService::class, fn (): ConnectService => new ConnectService( $this->registry(), $this->accounts(), $this->audit() ) );
	}

	/**
	 * The send and poll job handler.
	 *
	 * @since 0.2.0
	 *
	 * @return SendJob The service.
	 */
	public function send_job(): SendJob {
		return $this->service(
			SendJob::class,
			fn (): SendJob => new SendJob(
				$this->workflow(),
				$this->targets(),
				$this->accounts(),
				$this->registry(),
				$this->content_builder(),
				new ActionSchedulerQueue(),
				$this->monitor(),
				new SystemClock(),
				$this->event_sync()
			)
		);
	}

	/**
	 * The edit and delete job handler.
	 *
	 * @since 0.2.0
	 *
	 * @return SyncJob The service.
	 */
	public function sync_job(): SyncJob {
		return $this->service(
			SyncJob::class,
			fn (): SyncJob => new SyncJob(
				$this->workflow(),
				$this->targets(),
				$this->accounts(),
				$this->registry(),
				$this->content_builder(),
				new ActionSchedulerQueue(),
				$this->authorizer(),
				$this->monitor(),
				$this->audit(),
				new SystemClock(),
				$this->event_sync()
			)
		);
	}

	/**
	 * Account health checks, and the one place an account is marked as needing reconnection.
	 *
	 * @since 0.2.0
	 *
	 * @return AccountMonitor The service.
	 */
	public function monitor(): AccountMonitor {
		return $this->service( AccountMonitor::class, fn (): AccountMonitor => new AccountMonitor( $this->accounts(), $this->registry(), $this->audit(), new SystemClock() ) );
	}

	/**
	 * Per-user admin notices.
	 *
	 * @since 0.2.0
	 *
	 * @return NoticeStore The service.
	 */
	public function notice_store(): NoticeStore {
		return $this->service( NoticeStore::class, static fn (): NoticeStore => new NoticeStore() );
	}

	/**
	 * Email and admin-notice notifications.
	 *
	 * @since 0.2.0
	 *
	 * @return Notifier The service.
	 */
	public function notifier(): Notifier {
		return $this->service( Notifier::class, fn (): Notifier => new Notifier( $this->notice_store(), new Recipients( $this->grants(), $this->resolver() ), $this->accounts() ) );
	}

	/**
	 * The plugin's own adapters, before the `socdis_register_adapters` filter.
	 *
	 * Each adapter gets a client bound to its own hosts (section 8). The mock
	 * platform is listed only where Support\MockPlatform turns it on.
	 *
	 * @since 0.2.0
	 *
	 * @return array<string, callable(): Adapter> Slug to factory.
	 */
	private function core_adapters(): array {
		$adapters = array(
			DiscordAdapter::SLUG     => static fn (): Adapter => new DiscordAdapter( Client::for_hosts( DiscordAdapter::HOSTS ) ),
			RideWithGpsAdapter::SLUG => static fn (): Adapter => new RideWithGpsAdapter( Client::for_hosts( RideWithGpsAdapter::HOSTS ) ),
			BlueskyAdapter::SLUG     => static fn (): Adapter => new BlueskyAdapter( Client::for_hosts( BlueskyAdapter::HOSTS ), Client::public_fetch() ),
			FacebookAdapter::SLUG    => fn (): Adapter => new FacebookAdapter( $this->meta_graph(), new MetaLogin( $this->meta_graph(), $this->app_credentials() ) ),
			InstagramAdapter::SLUG   => fn (): Adapter => new InstagramAdapter( $this->meta_graph(), new UnifiedLogin( $this->meta_graph(), $this->app_credentials() ) ),
			ThreadsAdapter::SLUG     => fn (): Adapter => new ThreadsAdapter( new Graph( Client::for_hosts( ThreadsAdapter::HOSTS ), ThreadsAdapter::BASE, false ), new Graph( Client::for_hosts( ThreadsAdapter::HOSTS ), ThreadsAdapter::TOKEN_BASE, false ), $this->app_credentials() ),
		);
		if ( MockPlatform::enabled() ) {
			$adapters[ MockAdapter::SLUG ] = static fn (): Adapter => new MockAdapter();
		}
		return $adapters;
	}

	/**
	 * The Graph API caller shared by the Facebook Pages and Instagram adapters.
	 *
	 * @since 0.2.0
	 *
	 * @return Graph The caller, limited to graph.facebook.com.
	 */
	private function meta_graph(): Graph {
		return new Graph( Client::for_hosts( MetaLogin::HOSTS ), MetaLogin::BASE );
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
	 * Removes the grants of a user who is taken off a site of a network.
	 *
	 * WordPress fires `remove_user_from_blog` inside the site the user leaves,
	 * before it takes their roles away. Their account and user ID stay, and
	 * with them every row that names the ID, so the rows go here; were they
	 * left, they would come back to life the day the user is added again.
	 * Their targets keep their author: the person still exists, and holds
	 * nothing on the site (`Resolver::effective()`).
	 *
	 * @since 2.0.1
	 *
	 * @param mixed $user_id The user who leaves the current site.
	 * @return void
	 */
	public function forget_removed_user( mixed $user_id ): void {
		$user_id = Schema::int( $user_id );
		// The site the user leaves may be another one than the request began on, and need not have the plugin's tables.
		if ( $user_id <= 0 || Migrator::installed() <= 0 ) {
			return;
		}
		$this->grants()->remove_user( $user_id );
		$this->resolver()->flush();
		$this->audit()->log( 'user.removed', 'ok', get_current_user_id(), null, null, null, array( 'removed_user_id' => $user_id ) );
	}

	/**
	 * Removes, on a network, the grants of users who are no longer members of this site.
	 *
	 * `forget_removed_user()` only sees a removal made while the plugin is
	 * loaded. A network administrator can also take a user off this site from
	 * a screen of another site, where it may not be. Until this daily run the
	 * rows left behind count for nothing (`Resolver::effective()`); after it
	 * they cannot come back when the user is added again. Rows are deleted
	 * only for a user who is known to have left (`WpUserDirectory::has_left()`),
	 * never because a lookup failed.
	 *
	 * @since 2.0.1
	 *
	 * @return void
	 */
	public function forget_departed_users(): void {
		if ( ! is_multisite() ) {
			return;
		}
		foreach ( $this->grants()->granted_users() as $user_id ) {
			if ( WpUserDirectory::has_left( $user_id ) ) {
				$this->grants()->remove_user( $user_id );
				$this->audit()->log( 'user.removed', 'ok', 0, null, null, null, array( 'removed_user_id' => $user_id ) );
			}
		}
		$this->resolver()->flush();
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
				new ContentValidator( $this->effective(), $this->content_builder(), $this->accounts(), $this->registry() ),
				new SystemClock(),
				new TransitionHooks(),
				new OccurrenceRepository()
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
		return $this->service( TargetAuthorizer::class, fn (): TargetAuthorizer => new TargetAuthorizer( $this->resolver(), $this->accounts(), new AdapterFeatures( $this->registry() ) ) );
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
	 * Re-encryption of stored credentials after a key change (section 7).
	 *
	 * @since 0.2.0
	 *
	 * @return Rotator The service.
	 */
	public function rotator(): Rotator {
		return $this->service(
			Rotator::class,
			function (): Rotator {
				$apps = array();
				foreach ( $this->registry()->all() as $adapter ) {
					$app = $adapter->auth()->app();
					if ( '' !== $app && ! in_array( $app, $apps, true ) ) {
						$apps[] = $app;
					}
				}
				return new Rotator( $this->cipher(), $this->key_ring(), $this->accounts(), $apps );
			}
		);
	}

	/**
	 * The "Shared to" column of the lists of posts.
	 *
	 * @since 0.2.0
	 *
	 * @return SharedTo The service.
	 */
	public function shared_to(): SharedTo {
		return $this->service( SharedTo::class, fn (): SharedTo => new SharedTo( $this->targets(), $this->accounts(), $this->registry(), $this->authorizer() ) );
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
