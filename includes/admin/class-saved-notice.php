<?php
/**
 * The "saved" confirmation of the plugin's own settings forms.
 *
 * @package GoldtWebMCP
 * @since   1.8.0
 */

namespace GoldtWebMCP\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the standard WordPress success notice after one of our settings forms was saved, and
 * makes sure the administrator sees it: WordPress moves every notice of the page under the
 * page title, in page order, so on a site where other plugins print many notices ours ends up
 * far below the fold and the form seems to save without any answer. When the notice is outside
 * the visible part of the window it is scrolled into view (once, after the page loaded); screen
 * readers get it through wp.a11y.speak.
 */
class Saved_Notice {

	/** CSS class of the notice (the script looks for it). */
	const CSS_CLASS = 'goldtwmcp-saved-notice';

	/**
	 * The notice's HTML.
	 *
	 * @param string $message Text (already translated).
	 * @return string
	 */
	public static function markup( $message ) {
		return '<div class="notice notice-success is-dismissible settings-error ' . self::CSS_CLASS . '" role="status"><p><strong>' . esc_html( (string) $message ) . '</strong></p></div>';
	}

	/**
	 * Print the notice (inside the page's .wrap, after a successful save).
	 *
	 * @param string $message Text (already translated).
	 * @return void
	 */
	public static function render( $message ) {
		echo wp_kses_post( self::markup( $message ) );
		self::enqueue();
	}

	/**
	 * The small script: runs after WordPress moved the notices (wp-admin/js/common.js).
	 *
	 * @return void
	 */
	private static function enqueue() {
		if ( wp_script_is( 'goldtwmcp-saved-notice', 'enqueued' ) ) {
			return;
		}
		wp_register_script( 'goldtwmcp-saved-notice', false, array( 'jquery', 'common', 'wp-a11y' ), GOLDTWMCP_VERSION, true );
		wp_enqueue_script( 'goldtwmcp-saved-notice' );
		wp_add_inline_script(
			'goldtwmcp-saved-notice',
			'jQuery(function($){var n=$(".' . self::CSS_CLASS . '").first();if(!n.length){return;}'
			. 'var r=n[0].getBoundingClientRect(),h=window.innerHeight||document.documentElement.clientHeight;'
			. 'if(r.top<40||r.bottom>h){n[0].scrollIntoView({block:"center"});}'
			. 'if(window.wp&&wp.a11y&&wp.a11y.speak){wp.a11y.speak(n.text());}});'
		);
	}
}
