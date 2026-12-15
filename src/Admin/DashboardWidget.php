<?php
/**
 * The Social Dispatch box on WordPress's own Dashboard.
 *
 * A short summary for people who use the plugin: posts by state, what goes
 * out next, what failed, and links to the plugin's screens. It reads the same
 * queue route as the plugin's own screens, so it shows nobody more than they
 * would (docs/ARCHITECTURE.md, section 4.4).
 *
 * @package SocialDispatch
 * @since   1.1.0
 */

declare( strict_types = 1 );

namespace SocialDispatch\Admin;

use SocialDispatch\Access\MetaCapabilities;
use SocialDispatch\Plugin;

/**
 * Registers and prints the widget's shell, which the admin app fills.
 *
 * @since 1.1.0
 */
final class DashboardWidget {

	/**
	 * The widget's ID on the Dashboard.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	public const ID = 'socdis_dashboard_widget';

	/**
	 * The ID of the element the admin app mounts into.
	 *
	 * @since 1.1.0
	 * @var string
	 */
	public const ROOT = 'social-dispatch-widget';

	/**
	 * Hooks the widget into the Dashboard.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_dashboard_setup', array( $this, 'add' ) );
	}

	/**
	 * Adds the widget for users of the plugin.
	 *
	 * Section 4.4: users with no grants see nothing of the plugin, so they get
	 * no widget.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function add(): void {
		if ( ! current_user_can( MetaCapabilities::USE_PLUGIN ) ) {
			return;
		}
		wp_add_dashboard_widget( self::ID, __( 'Social Dispatch', 'social-dispatch' ), array( $this, 'render' ) );
	}

	/**
	 * Whether the widget's script belongs on this admin page.
	 *
	 * @since 1.1.0
	 *
	 * @param string $hook_suffix The current admin page's hook suffix.
	 * @return bool True on the Dashboard for users of the plugin.
	 */
	public static function wanted( string $hook_suffix ): bool {
		return 'index.php' === $hook_suffix && current_user_can( MetaCapabilities::USE_PLUGIN );
	}

	/**
	 * Prints the widget's shell, with a link that works before the script runs.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	public function render(): void {
		printf(
			'<div id="%1$s" class="socdis-widget-root"><p><a href="%2$s">%3$s</a></p></div>',
			esc_attr( self::ROOT ),
			esc_url( Plugin::screen_url() ),
			esc_html__( 'Open Social Dispatch', 'social-dispatch' )
		);
	}
}
