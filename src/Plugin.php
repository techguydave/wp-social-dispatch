<?php
/**
 * Plugin bootstrap and service wiring.
 *
 * Sits at the top of the architecture (docs/ARCHITECTURE.md, section 1): the
 * main plugin file calls Plugin::instance()->boot(), and this class registers
 * every WordPress hook the plugin needs. In Phase 2 it only provides the admin
 * shell page, the global settings capability and translation loading; later
 * phases add the REST controllers, queue, adapters and screens here.
 *
 * @package SocialDispatch
 * @since   0.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch;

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
		add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );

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
	 * Adds the top-level admin page.
	 *
	 * Only users with the settings capability see it for now. Phase 3 widens
	 * this to anyone holding at least one per-account grant; users with no
	 * grants must keep seeing no plugin menus at all.
	 *
	 * @since 0.1.0
	 *
	 * @return void
	 */
	public function register_admin_page(): void {
		add_menu_page(
			__( 'Social Dispatch', 'social-dispatch' ),
			__( 'Social Dispatch', 'social-dispatch' ),
			self::CAP_MANAGE_SETTINGS,
			self::MENU_SLUG,
			array( $this, 'render_admin_page' ),
			'dashicons-share',
			26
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
		if ( ! current_user_can( self::CAP_MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to access this page.', 'social-dispatch' ), 403 );
		}
		echo '<div class="wrap"><h1>' . esc_html__( 'Social Dispatch', 'social-dispatch' ) . '</h1><div id="social-dispatch-root"></div></div>';
	}

	/**
	 * Enqueues the admin bundle on the plugin's own page only.
	 *
	 * @since 0.1.0
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return void
	 */
	public function enqueue_admin_assets( string $hook_suffix ): void {
		if ( 'toplevel_page_' . self::MENU_SLUG !== $hook_suffix ) {
			return;
		}

		$asset_file = SOCDIS_PLUGIN_DIR . 'build/index.asset.php';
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
			self::SCRIPT_HANDLE,
			plugins_url( 'build/index.js', SOCDIS_PLUGIN_FILE ),
			$deps,
			$version,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT_HANDLE, 'social-dispatch', SOCDIS_PLUGIN_DIR . 'languages' );

		if ( is_readable( SOCDIS_PLUGIN_DIR . 'build/style-index.css' ) ) {
			wp_enqueue_style(
				self::SCRIPT_HANDLE,
				plugins_url( 'build/style-index.css', SOCDIS_PLUGIN_FILE ),
				array( 'wp-components' ),
				$version
			);
			wp_style_add_data( self::SCRIPT_HANDLE, 'rtl', 'replace' );
		}
	}
}
