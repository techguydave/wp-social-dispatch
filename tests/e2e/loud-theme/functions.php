<?php
/**
 * The loud theme, for the browser test site only.
 *
 * It styles the editor in every way a theme can: theme.json, an editor style
 * sheet and a style sheet for blocks. The browser tests check that none of it
 * reaches the plugin's editor, and that a post's editor still gets it.
 * Never shipped: .distignore drops tests/.
 *
 * @package SocialDispatch\Tests
 * @since   2.1.1
 */

declare( strict_types = 1 );

add_action(
	'after_setup_theme',
	/**
	 * Adds the theme's style sheet to the editor's settings.
	 *
	 * @since 2.1.1
	 */
	static function (): void {
		add_theme_support( 'editor-styles' );
		add_theme_support( 'wp-block-styles' );
		add_editor_style( 'loud.css' );
	}
);

add_action(
	'enqueue_block_assets',
	/**
	 * Loads the theme's style sheet wherever blocks are shown, the editor's canvas included.
	 *
	 * @since 2.1.1
	 */
	static function (): void {
		wp_enqueue_style( 'socdis-loud', get_theme_file_uri( 'loud.css' ), array(), '2.1.1' );
	}
);
