<?php
/**
 * Plugin Name: ACW Maintenance Mode by Page
 * Description: Put your site in maintenance mode showing visitors a single page of your choice, picked from your existing pages. Choose which user roles keep browsing the whole site.
 * Author: A Cup of Web
 * Author URI: https://www.acupofweb.it/
 * Version: 1.3.2
 * Requires at least: 5.0
 * Requires PHP: 7.2
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: acw-maintenance-mode-by-page
 * Domain Path: /languages
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ACWMMBP_Maintenance_Mode {

	const VERSION        = '1.3.2';
	const OPTION_ENABLED = 'acwmmbp_enabled';
	const OPTION_PAGE_ID = 'acwmmbp_page_id';
	const OPTION_WIDTH   = 'acwmmbp_width';
	const OPTION_ROLES   = 'acwmmbp_roles';
	const OPTION_ALLOWED = 'acwmmbp_allowed_pages';
	const OPTION_SCRIPTS = 'acwmmbp_hide_scripts';
	const OPTION_REST    = 'acwmmbp_block_rest';
	const OPTION_ADDONS  = 'acwmmbp_hide_addons';
	const OPTION_BUILDER = 'acwmmbp_hide_builder_popups';
	const SETTINGS_SLUG  = 'acw-maintenance-mode-by-page';

	/**
	 * Cached data about the maintenance page, used when tracking codes or the
	 * elements added by plugins are not loaded.
	 */
	private $page_content          = null;
	private $page_block_names      = null;
	private $page_block_namespaces = null;
	private $page_script_paths     = null;
	private $page_plugins          = null;
	private $plugin_folders        = null;

	/**
	 * True when the page uses the "Full Width" template of Elementor.
	 */
	private $is_full_width_template = false;

	/**
	 * Loads the bundled translations. Translations from translate.wordpress.org, when they exist,
	 * are installed in wp-content/languages and take precedence over these.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'acw-maintenance-mode-by-page', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' ); // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Needed for the translations bundled with the plugin.
	}

	public function __construct() {
		// Before maybe_block_sitemap(), which may print a translated message.
		add_action( 'init', array( $this, 'load_textdomain' ), 0 );
		add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_init', array( $this, 'maybe_block_admin' ) );
		add_action( 'admin_notices', array( $this, 'invalid_page_notice' ) );
		add_action( 'init', array( $this, 'maybe_block_sitemap' ), 0 );
		// Before the SEO plugins that serve their sitemaps on this hook or later.
		add_action( 'parse_request', array( $this, 'maybe_block_parsed_sitemap' ), PHP_INT_MIN );
		add_filter( 'pll_redirect_home', array( $this, 'maybe_stop_language_redirect' ) );
		add_filter( 'pll_check_canonical_url', array( $this, 'maybe_stop_canonical_redirect' ), PHP_INT_MAX );
		// Before redirect_canonical() and wp_old_slug_redirect() (priority 10),
		// which would send visitors to the address of a page of the closed site.
		add_action( 'template_redirect', array( $this, 'maybe_redirect' ), 9 );
		add_action( 'template_redirect', array( $this, 'maybe_hide_scripts' ), 20 );
		add_action( 'template_redirect', array( $this, 'maybe_hide_addons' ), 20 );
		add_filter( 'rest_pre_dispatch', array( $this, 'maybe_block_rest' ), 10, 3 );
		// After the plugins that choose the template of the page, such as Elementor.
		add_filter( 'template_include', array( $this, 'maybe_use_blank_template' ), PHP_INT_MAX );
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_styles' ) );
		add_action( 'admin_bar_menu', array( $this, 'admin_bar_notice' ), 100 );

		// Purge page caches whenever the settings are saved. pre_update_option_*
		// runs even when a value does not change, unlike update_option_*.
		foreach ( array( self::OPTION_ENABLED, self::OPTION_PAGE_ID, self::OPTION_WIDTH, self::OPTION_ROLES, self::OPTION_ALLOWED, self::OPTION_SCRIPTS, self::OPTION_REST, self::OPTION_ADDONS, self::OPTION_BUILDER ) as $option ) {
			add_filter( 'pre_update_option_' . $option, array( $this, 'schedule_cache_purge' ) );
		}
		register_activation_hook( __FILE__, array( $this, 'purge_cache_on_activation' ) );
	}

	/**
	 * True when the maintenance checkbox is on.
	 */
	private function is_enabled() {
		return (bool) get_option( self::OPTION_ENABLED );
	}

	/**
	 * ID of the maintenance page, or 0 when no valid page is selected.
	 */
	private function get_page_id() {
		$page_id = (int) get_option( self::OPTION_PAGE_ID );
		return $this->is_valid_page( $page_id ) ? $page_id : 0;
	}

	/**
	 * A valid maintenance page is a published page without password, other than
	 * the posts page (on the posts page is_page() is false, which would cause a
	 * redirect loop; a password would show the password form to visitors).
	 */
	private function is_valid_page( $page_id ) {
		if ( $page_id <= 0 || (int) get_option( 'page_for_posts' ) === $page_id ) {
			return false;
		}
		$page = get_post( $page_id );
		return $page && 'page' === $page->post_type && 'publish' === $page->post_status && '' === $page->post_password;
	}

	/**
	 * Translation of a page in the current language (WPML, Polylang), or the page
	 * itself when it is not translated.
	 */
	private function get_translation_id( $page_id ) {
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML hook, supported by Polylang too.
		return (int) apply_filters( 'wpml_object_id', (int) $page_id, 'page', true );
	}

	/**
	 * Translation of the maintenance page in the current language, or the page
	 * itself when there is no translation that can be used.
	 */
	private function get_translated_page_id( $page_id ) {
		$translated_id = $this->get_translation_id( $page_id );
		return $this->is_valid_page( $translated_id ) ? $translated_id : $page_id;
	}

	/**
	 * ID of the maintenance page shown by the current request (the selected page
	 * or its translation), or 0 when the request is for something else.
	 */
	private function get_shown_page_id() {
		$page_id = $this->get_page_id();
		if ( ! $page_id ) {
			return 0;
		}
		foreach ( array( $page_id, $this->get_translated_page_id( $page_id ) ) as $id ) {
			if ( $this->is_showing_page( $id ) ) {
				return $id;
			}
		}
		return 0;
	}

	/**
	 * Polylang can send the visitors of the home page to the home page in the
	 * language of their browser. When the maintenance page is not translated in
	 * that language they would be sent back here, in an endless loop.
	 *
	 * @param string|false $redirect Address of the home page in the visitor language.
	 * @return string|false
	 */
	public function maybe_stop_language_redirect( $redirect ) {
		if ( ! $this->is_enabled() ) {
			return $redirect;
		}
		$page_id = $this->get_page_id();
		if ( ! $page_id || $this->get_translated_page_id( $page_id ) !== $page_id || $this->user_can_bypass() ) {
			return $redirect;
		}
		return false;
	}

	/**
	 * Polylang corrects the language in the address before maybe_redirect() runs:
	 * for an address with an ID (e.g. /?page_id=5) it would show visitors the
	 * full address of a page of the closed site. Its redirects are kept only for
	 * the pages that visitors can open.
	 *
	 * @param string|false $redirect Address Polylang redirects to.
	 * @return string|false
	 */
	public function maybe_stop_canonical_redirect( $redirect ) {
		if ( ! $this->is_enabled() || $this->user_can_bypass() ) {
			return $redirect;
		}
		$requested_id = (int) get_query_var( 'page_id' );
		if ( ! $requested_id ) {
			$requested_id = (int) get_queried_object_id();
		}
		// The current language may differ from the one of the page.
		$requested = array_filter( array( $requested_id, $this->get_translation_id( $requested_id ) ) );
		$page_id   = $this->get_page_id();
		$reachable = array_merge( $this->get_allowed_page_ids(), array_filter( array( $page_id, $this->get_translation_id( $page_id ) ) ) );
		return array_intersect( $requested, $reachable ) ? $redirect : false;
	}

	/**
	 * Roles that keep browsing the site while maintenance is active.
	 * Until the setting is saved, default to the roles that can write content,
	 * so subscribers and customers see the maintenance page.
	 */
	private function get_bypass_roles() {
		$roles = get_option( self::OPTION_ROLES, false );
		if ( false === $roles ) {
			$roles = array();
			foreach ( wp_roles()->role_objects as $role => $role_object ) {
				if ( $role_object->has_cap( 'edit_posts' ) ) {
					$roles[] = $role;
				}
			}
		}
		return (array) $roles;
	}

	/**
	 * True when the current user can browse the site and the dashboard.
	 * Administrators always can, so nobody can lock themselves out.
	 */
	private function user_can_bypass() {
		if ( ! is_user_logged_in() ) {
			return false;
		}
		$user       = wp_get_current_user();
		$can_bypass = current_user_can( 'manage_options' ) || (bool) array_intersect( (array) $user->roles, $this->get_bypass_roles() );

		/**
		 * Filters whether the current user can browse the site during maintenance.
		 *
		 * @param bool    $can_bypass Whether the user can bypass maintenance.
		 * @param WP_User $user       The current user.
		 */
		return (bool) apply_filters( 'acwmmbp_user_can_bypass', $can_bypass, $user );
	}

	/**
	 * Pages that stay reachable during maintenance: the ones selected in the
	 * settings plus the login, registration and lost password pages when a
	 * plugin moves them to the front end (e.g. Paid Memberships Pro).
	 */
	private function get_allowed_page_ids() {
		$ids = array_merge( (array) get_option( self::OPTION_ALLOWED, array() ), $this->get_login_page_ids() );
		// On multilingual sites, their translations in the current language too.
		$ids = array_merge( $ids, array_map( array( $this, 'get_translation_id' ), $ids ) );

		/**
		 * Filters the IDs of the pages that stay reachable during maintenance.
		 *
		 * @param int[] $ids Page IDs.
		 */
		$ids = apply_filters( 'acwmmbp_allowed_page_ids', $ids );

		return array_values( array_unique( array_filter( array_map( 'absint', (array) $ids ) ) ) );
	}

	/**
	 * Front-end pages used as login, registration or lost password page.
	 */
	private function get_login_page_ids() {
		$ids = array();
		foreach ( array( wp_login_url(), wp_registration_url(), wp_lostpassword_url() ) as $url ) {
			if ( false !== strpos( $url, 'wp-login.php' ) ) {
				continue;
			}
			$id = url_to_postid( $url );
			if ( $id ) {
				$ids[] = $id;
			}
		}
		return array_unique( $ids );
	}

	/**
	 * True when the request shows the given page and not the content of another
	 * one. With an address such as /maintenance/?page_id=5 is_page() looks at the
	 * page in the path, while WordPress loads the content of page 5.
	 */
	private function is_showing_page( $page_id ) {
		if ( ! $page_id || ! is_page( $page_id ) ) {
			return false;
		}
		$requested_id = (int) get_query_var( 'page_id' );
		return ! $requested_id || (int) $page_id === $requested_id;
	}

	/**
	 * True when the current request is the maintenance page shown to a user
	 * who cannot bypass maintenance.
	 */
	private function is_maintenance_request() {
		if ( ! $this->is_enabled() || $this->user_can_bypass() ) {
			return false;
		}
		return (bool) $this->get_shown_page_id();
	}

	/**
	 * Redirect visitors (and users whose role cannot bypass maintenance) to the
	 * maintenance page.
	 */
	public function maybe_redirect() {
		if ( ! $this->is_enabled() || $this->user_can_bypass() ) {
			return;
		}

		// Serve robots.txt normally: search engines then reach the 503 of the
		// maintenance page, while a 5xx robots.txt would stop the crawl of the
		// whole site.
		if ( is_robots() || ( function_exists( 'is_favicon' ) && is_favicon() ) ) {
			return;
		}

		$page_id = $this->get_page_id();

		// If we are already on the maintenance page, serve it with a 503 status
		// (temporarily unavailable) so search engines do not index it as
		// permanent content.
		if ( $this->get_shown_page_id() ) {
			$this->send_503_headers();
			return;
		}

		$current_id = get_queried_object_id();
		if ( $this->is_showing_page( $current_id ) && in_array( $current_id, $this->get_allowed_page_ids(), true ) ) {
			return;
		}

		// The selected page is missing or no longer published: keep the site
		// closed with a generic message instead of redirecting to a dead URL.
		if ( ! $page_id ) {
			$this->send_503_headers();
			wp_die(
				esc_html__( 'The site is undergoing maintenance. Please come back soon.', 'acw-maintenance-mode-by-page' ),
				esc_html__( 'Maintenance', 'acw-maintenance-mode-by-page' ),
				array( 'response' => 503 )
			);
		}

		nocache_headers();
		wp_safe_redirect( get_permalink( $this->get_translated_page_id( $page_id ) ), 302 );
		exit;
	}

	/**
	 * Keep logged-in users whose role cannot bypass maintenance out of the
	 * dashboard. AJAX and admin-post.php stay reachable for front-end features.
	 */
	public function maybe_block_admin() {
		if ( ! $this->is_enabled() || ! is_user_logged_in() || $this->user_can_bypass() || wp_doing_ajax() ) {
			return;
		}
		if ( isset( $GLOBALS['pagenow'] ) && 'admin-post.php' === $GLOBALS['pagenow'] ) {
			return;
		}

		$page_id = $this->get_page_id();
		nocache_headers();
		wp_safe_redirect( $page_id ? get_permalink( $page_id ) : home_url( '/' ), 302 );
		exit;
	}

	/**
	 * Answer XML sitemap requests (e.g. those of WordPress and Yoast SEO) with a
	 * 503, so the list of the site URLs is not published during
	 * maintenance. Runs on init because SEO plugins serve their sitemaps before
	 * template_redirect.
	 */
	public function maybe_block_sitemap() {
		if ( $this->is_enabled() && $this->is_sitemap_request() && ! $this->user_can_bypass() ) {
			$this->send_sitemap_503();
		}
	}

	/**
	 * Same as maybe_block_sitemap(), once WordPress has read the request: the
	 * address can be written in other ways that lead to the same sitemap.
	 *
	 * @param WP $wp The WordPress environment.
	 */
	public function maybe_block_parsed_sitemap( $wp ) {
		if ( ! $this->is_enabled() ) {
			return;
		}
		$is_sitemap = $this->is_sitemap_path( (string) $wp->request );
		foreach ( $wp->query_vars as $name => $value ) {
			// E.g. "sitemap", "sitemap-stylesheet" or "yoast-sitemap-xsl".
			if ( false !== stripos( (string) $name, 'sitemap' ) && ! empty( $value ) ) {
				$is_sitemap = true;
			}
		}
		if ( $is_sitemap && ! $this->user_can_bypass() ) {
			$this->send_sitemap_503();
		}
	}

	/**
	 * Answer a sitemap request with a 503 and stop.
	 */
	private function send_sitemap_503() {
		$this->send_503_headers();
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo esc_html__( 'The site is undergoing maintenance. Please come back soon.', 'acw-maintenance-mode-by-page' );
		exit;
	}

	/**
	 * True for a sitemap or its stylesheet, from the parameters or the address
	 * of the request.
	 */
	private function is_sitemap_request() {
		// phpcs:ignore WordPress.Security.NonceVerification -- Read-only check of the request, WordPress reads these from GET and POST.
		if ( isset( $_GET['sitemap'] ) || isset( $_GET['sitemap-stylesheet'] ) || isset( $_POST['sitemap'] ) || isset( $_POST['sitemap-stylesheet'] ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Only compared with a pattern; sanitize_text_field() would drop encoded characters such as %2E.
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
		return $this->is_sitemap_path( strtok( $uri, '?' ) );
	}

	/**
	 * True for an address that ends like an XML file, its stylesheet or an RSS
	 * file, e.g. /sitemap_index.xml, /wp-sitemap-posts-page-1.xml,
	 * /main-sitemap.xsl or /sitemap.rss. SEO plugins let you rename the sitemap,
	 * and during maintenance WordPress has no other file of this kind to serve.
	 */
	private function is_sitemap_path( $path ) {
		return (bool) preg_match( '#\.(xml|xsl|rss)(\.gz)?/*$#i', rawurldecode( (string) $path ) );
	}

	/**
	 * When the option is on, answer the REST API routes that publish the site
	 * content (wp/v2, oEmbed and the products of WooCommerce) with a 503 for
	 * requests that are not authenticated. Signed-in users and application passwords keep working;
	 * the routes of other plugins (e.g. forms) are not affected.
	 */
	public function maybe_block_rest( $result, $server, $request ) {
		if ( null !== $result || ! get_option( self::OPTION_REST ) || ! $this->is_enabled() || is_user_logged_in() ) {
			return $result;
		}

		/**
		 * Filters the REST API namespaces closed to unauthenticated requests.
		 *
		 * @param string[] $namespaces Namespaces, e.g. "wp/v2", or beginnings of
		 *                             routes, e.g. "wc/store/v1/products".
		 */
		$namespaces = (array) apply_filters( 'acwmmbp_blocked_rest_namespaces', array( 'wp/v2', 'oembed/1.0', 'wc/store/products', 'wc/store/v1/products' ) );

		// WordPress matches routes case-insensitively.
		$route = strtolower( untrailingslashit( $request->get_route() ) );
		foreach ( $namespaces as $namespace ) {
			$namespace = '/' . strtolower( trim( $namespace, '/' ) );
			if ( $route === $namespace || 0 === strpos( $route, $namespace . '/' ) ) {
				$response = new WP_REST_Response(
					array(
						'code'    => 'acwmmbp_maintenance',
						'message' => __( 'The site is undergoing maintenance. Please come back soon.', 'acw-maintenance-mode-by-page' ),
						'data'    => array( 'status' => 503 ),
					),
					503
				);
				$response->header( 'Retry-After', '3600' );
				return $response;
			}
		}
		return $result;
	}

	/**
	 * When the option is on, filter what plugins and snippets print through
	 * wp_head(), wp_body_open() and wp_footer() on the maintenance page,
	 * removing tracking codes and other added scripts. Styles stay.
	 */
	public function maybe_hide_scripts() {
		if ( ! get_option( self::OPTION_SCRIPTS ) || ! $this->is_maintenance_request() ) {
			return;
		}
		foreach ( array( 'wp_head', 'wp_body_open', 'wp_footer' ) as $hook ) {
			add_action( $hook, array( $this, 'start_scripts_buffer' ), PHP_INT_MIN );
			add_action( $hook, array( $this, 'end_scripts_buffer' ), PHP_INT_MAX );
		}
	}

	/**
	 * Unless the option is off, keep out of the maintenance page what plugins
	 * add to every page: popups, slide-ins, chat and WhatsApp buttons, notice
	 * bars, cookie banners (printed in wp_body_open() and wp_footer()) and
	 * share buttons, ads, opt-in forms or related posts (added to the content).
	 * Plugins that provide the blocks, the shortcodes or the page builder used
	 * in the page are kept.
	 */
	public function maybe_hide_addons() {
		if ( ! get_option( self::OPTION_ADDONS, 1 ) || ! $this->is_maintenance_request() ) {
			return;
		}
		// Run first on each hook, when every plugin has added its callbacks.
		foreach ( array( 'wp_body_open', 'wp_footer', 'the_content' ) as $hook ) {
			add_filter( $hook, array( $this, 'remove_addon_callbacks' ), PHP_INT_MIN );
		}
		// Elementor Pro: no popup or floating buttons template for the page, so
		// neither they nor their styles and scripts are loaded.
		if ( get_option( self::OPTION_BUILDER, 1 ) ) {
			add_filter( 'elementor/theme/get_location_templates/template_id', array( $this, 'remove_elementor_popups' ), 10, 2 );
		}
	}

	/**
	 * Drop the templates of the Elementor Pro "popup" and "floating_buttons"
	 * locations.
	 */
	public function remove_elementor_popups( $template_id, $location = '' ) {
		return in_array( $location, array( 'popup', 'floating_buttons' ), true ) ? 0 : $template_id;
	}

	/**
	 * Remove from the running hook the callbacks of the plugins not needed by
	 * the maintenance page. Returns the first argument, for the_content.
	 */
	public function remove_addon_callbacks( $value = null ) {
		global $wp_filter;
		$hook = current_filter();
		if ( empty( $wp_filter[ $hook ] ) ) {
			return $value;
		}
		foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$plugin = $this->get_callback_plugin( $callback['function'] );
				if ( '' === $plugin ) {
					continue;
				}
				// The popups and floating buttons of a page builder (Elementor)
				// go away even when the page is built with it, unless their own
				// option is off.
				$is_popup = $this->is_popup_callback( $callback['function'] );
				if ( $is_popup ? ! get_option( self::OPTION_BUILDER, 1 ) : in_array( $plugin, $this->get_page_plugins(), true ) ) {
					continue;
				}

				/**
				 * Filters whether what a plugin adds to the maintenance page is
				 * kept, when the elements added by plugins are not shown.
				 *
				 * @param bool   $keep   Whether the plugin output is kept.
				 * @param string $plugin Plugin folder, e.g. "popup-maker".
				 * @param string $hook   "wp_body_open", "wp_footer" or "the_content".
				 */
				if ( ! apply_filters( 'acwmmbp_keep_plugin_output', false, $plugin, $hook ) ) {
					remove_filter( $hook, $callback['function'], $priority );
				}
			}
		}
		return $value;
	}

	/**
	 * True when a hook callback belongs to the popup module of a plugin that
	 * also builds pages: the Popup and Floating Buttons modules of Elementor
	 * and Elementor Pro.
	 */
	private function is_popup_callback( $callback ) {
		if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
			$callback = explode( '::', $callback, 2 );
		}
		$class = '';
		if ( is_array( $callback ) && isset( $callback[0] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
		} elseif ( $callback instanceof Closure ) {
			try {
				$scope = ( new ReflectionFunction( $callback ) )->getClosureScopeClass();
				$class = $scope ? $scope->getName() : '';
			} catch ( ReflectionException $e ) {
				$class = '';
			}
		} elseif ( is_object( $callback ) ) {
			$class = get_class( $callback );
		}
		if ( '' === $class ) {
			return false;
		}

		/**
		 * Filters the class name prefixes of the popup modules removed from the
		 * maintenance page even when their plugin is needed by the page.
		 *
		 * @param string[] $prefixes Class name prefixes, with namespace.
		 */
		$prefixes = (array) apply_filters( 'acwmmbp_popup_classes', array( 'ElementorPro\\Modules\\Popup\\', 'ElementorPro\\Modules\\FloatingButtons\\', 'Elementor\\Modules\\FloatingButtons\\' ) );
		foreach ( $prefixes as $prefix ) {
			// PHP class names are case-insensitive.
			if ( is_string( $prefix ) && '' !== $prefix && 0 === stripos( ltrim( $class, '\\' ), ltrim( $prefix, '\\' ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Folder of the active plugin that defines a hook callback, or an empty
	 * string for WordPress, the theme, must-use plugins and this plugin.
	 */
	private function get_callback_plugin( $callback ) {
		try {
			if ( is_string( $callback ) && false !== strpos( $callback, '::' ) ) {
				$callback = explode( '::', $callback, 2 );
			}
			if ( is_array( $callback ) && 2 === count( $callback ) ) {
				$reflection = new ReflectionMethod( $callback[0], $callback[1] );
			} elseif ( is_string( $callback ) || $callback instanceof Closure ) {
				$reflection = new ReflectionFunction( $callback );
			} elseif ( is_object( $callback ) && method_exists( $callback, '__invoke' ) ) {
				$reflection = new ReflectionMethod( $callback, '__invoke' );
			} else {
				return '';
			}
		} catch ( ReflectionException $e ) {
			return '';
		}
		$file = $reflection->getFileName();
		if ( ! $file ) {
			return '';
		}
		$file = wp_normalize_path( $file );
		foreach ( $this->get_plugin_folders() as $plugin => $path ) {
			if ( 0 === strpos( $file, $path ) ) {
				return $plugin;
			}
		}
		return '';
	}

	/**
	 * Real paths of the active plugins (symbolic links resolved, as in the file
	 * names given by Reflection), keyed by plugin folder. This plugin is left
	 * out.
	 */
	private function get_plugin_folders() {
		if ( null === $this->plugin_folders ) {
			$plugins = (array) get_option( 'active_plugins', array() );
			if ( is_multisite() ) {
				$plugins = array_merge( $plugins, array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) );
			}
			$this->plugin_folders = array();
			foreach ( $plugins as $basename ) {
				$folder = dirname( $basename );
				if ( plugin_basename( __FILE__ ) === $basename ) {
					continue;
				}
				// A plugin made of a single file, e.g. hello.php.
				$path = realpath( WP_PLUGIN_DIR . '/' . ( '.' === $folder ? $basename : $folder ) );
				if ( $path ) {
					$key                          = '.' === $folder ? basename( $basename, '.php' ) : $folder;
					$this->plugin_folders[ $key ] = wp_normalize_path( $path ) . ( '.' === $folder ? '' : '/' );
				}
			}
		}
		return $this->plugin_folders;
	}

	/**
	 * Folders of the plugins needed by the maintenance page: those of its
	 * blocks, of its shortcodes and of the page builder it was made with.
	 */
	private function get_page_plugins() {
		if ( null === $this->page_plugins ) {
			$plugins = $this->get_page_block_plugins();

			global $shortcode_tags;
			foreach ( $this->collect_shortcode_tags( $this->get_page_content() ) as $tag ) {
				if ( isset( $shortcode_tags[ $tag ] ) ) {
					$plugins[] = $this->get_callback_plugin( $shortcode_tags[ $tag ] );
				}
			}

			$page_id  = $this->get_shown_page_id();
			$builders = array(
				'elementor'                   => 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true ),
				'elementor-pro'               => 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true ),
				'pro-elements'                => 'builder' === get_post_meta( $page_id, '_elementor_edit_mode', true ),
				'bb-plugin'                   => (bool) get_post_meta( $page_id, '_fl_builder_enabled', true ),
				'beaver-builder-lite-version' => (bool) get_post_meta( $page_id, '_fl_builder_enabled', true ),
				'divi-builder'                => 'on' === get_post_meta( $page_id, '_et_pb_use_builder', true ),
				'siteorigin-panels'           => (bool) get_post_meta( $page_id, 'panels_data', true ),
			);
			foreach ( $builders as $plugin => $used ) {
				if ( $used ) {
					$plugins[] = $plugin;
				}
			}
			// Elementor popups and floating buttons need Elementor in the page.
			if ( ! get_option( self::OPTION_BUILDER, 1 ) ) {
				array_push( $plugins, 'elementor', 'elementor-pro', 'pro-elements' );
			}

			/**
			 * Filters the folders of the plugins needed by the maintenance page.
			 * Their scripts and what they add to the page are always kept.
			 *
			 * @param string[] $plugins Plugin folders, e.g. "contact-form-7".
			 */
			$plugins            = apply_filters( 'acwmmbp_page_plugins', $plugins );
			$this->page_plugins = array_values( array_unique( array_filter( (array) $plugins, 'is_string' ) ) );
		}
		return $this->page_plugins;
	}

	/**
	 * Shortcode tags used in a text, nested ones included.
	 */
	private function collect_shortcode_tags( $content, $depth = 0 ) {
		$tags = array();
		if ( $depth > 5 || false === strpos( $content, '[' ) || ! preg_match_all( '/' . get_shortcode_regex() . '/', $content, $matches, PREG_SET_ORDER ) ) {
			return $tags;
		}
		foreach ( $matches as $match ) {
			$tags[] = $match[2];
			if ( '' !== $match[5] ) {
				$tags = array_merge( $tags, $this->collect_shortcode_tags( $match[5], $depth + 1 ) );
			}
		}
		return $tags;
	}

	public function start_scripts_buffer() {
		ob_start();
	}

	public function end_scripts_buffer() {
		echo $this->remove_added_scripts( (string) ob_get_clean() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup printed by WordPress hooks, only filtered here.
	}

	/**
	 * Remove <noscript> blocks (tracking pixels, Tag Manager iframes) and the
	 * <script> tags that do not belong to WordPress, the theme or the blocks
	 * used in the maintenance page.
	 */
	private function remove_added_scripts( $html ) {
		$html = $this->filter_elements( $html, 'noscript', '__return_empty_string' );
		return $this->filter_elements(
			$html,
			'script',
			function ( $element, $attributes, $code ) {
				$keep = $this->is_page_script( $attributes, $code );

				/**
				 * Filters whether a script stays on the maintenance page when
				 * tracking codes are not loaded.
				 *
				 * @param bool   $keep Whether the script is kept.
				 * @param string $tag  The <script> tag.
				 */
				return apply_filters( 'acwmmbp_keep_script', $keep, $element ) ? $element : '';
			}
		);
	}

	/**
	 * Replace each element of a type with what a callback returns. The closing
	 * tag is searched without a regular expression, which gives up on very long
	 * scripts (over about 1 MB) and would lose the whole markup.
	 *
	 * @param string   $html     Markup.
	 * @param string   $tag      Tag name: "script" or "noscript".
	 * @param callable $callback Gets the element, its attributes and its content.
	 * @return string
	 */
	private function filter_elements( $html, $tag, $callback ) {
		$output  = '';
		$offset  = 0;
		$closing = '</' . $tag . '>';
		while ( preg_match( '#<' . $tag . '\b([^>]*+)>#i', $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start   = $match[0][1];
			$content = $start + strlen( $match[0][0] );
			$end     = stripos( $html, $closing, $content );
			if ( false === $end ) {
				break;
			}
			$next    = $end + strlen( $closing );
			$output .= substr( $html, $offset, $start - $offset );
			$output .= call_user_func( $callback, substr( $html, $start, $next - $start ), $match[1][0], substr( $html, $content, $end - $content ) );
			$offset  = $next;
		}
		return $output . substr( $html, $offset );
	}

	/**
	 * True when a <script> tag, from its attributes and code, belongs to
	 * WordPress, the theme or a block used in the maintenance page.
	 */
	private function is_page_script( $attributes, $code ) {
		$id  = preg_match( '#(?:^|\s)id=(["\'])(.*?)\1#i', $attributes, $m ) ? html_entity_decode( $m[2] ) : '';
		$src = preg_match( '#(?:^|\s)src=(["\'])(.*?)\1#i', $attributes, $m ) ? html_entity_decode( $m[2] ) : '';

		// Script modules and import map printed by WordPress.
		if ( 'wp-importmap' === $id || 0 === strpos( $id, 'wp-script-module-data-' ) ) {
			return true;
		}
		if ( '' !== $src && '-js-module' === substr( $id, -10 ) ) {
			return $this->is_page_script_url( $src );
		}

		// Scripts enqueued with wp_enqueue_script(): "{handle}-js", plus the
		// inline parts "{handle}-js-extra", "-before", "-after", "-translations".
		if ( preg_match( '#^(.+)-js(-extra|-before|-after|-translations)?$#', $id, $m ) && wp_script_is( $m[1], 'registered' ) ) {
			return in_array( $m[1], $this->get_page_script_handles(), true );
		}

		// Scripts printed directly by a block plugin, e.g. Spectra's
		// "uagb-script-frontend-{ID}".
		if ( '' !== $id && $this->starts_with_block_namespace( $id ) ) {
			return '' === $src || $this->is_page_script_url( $src );
		}

		// Inline settings printed by a block plugin without an id, e.g.
		// "var wpforms_settings = ..." for a WPForms form.
		if ( '' === $src ) {
			foreach ( $this->get_page_block_namespaces() as $namespace ) {
				if ( preg_match( '#\b' . preg_quote( $namespace, '#' ) . '[_-]#i', $code ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Handles of the registered scripts that belong to WordPress, the theme or
	 * a block used in the maintenance page, with their dependencies.
	 */
	private function get_page_script_handles() {
		$scripts = wp_scripts();
		$handles = array();
		foreach ( $scripts->registered as $handle => $script ) {
			if ( ( is_string( $script->src ) && '' !== $script->src && $this->is_page_script_url( $script->src ) ) || $this->starts_with_block_namespace( $handle ) ) {
				$handles[] = $handle;
			}
		}

		// A script that a kept script depends on is needed too, as are the
		// handles without a file that only group other scripts (e.g. "jquery").
		$queue = $handles;
		while ( $queue ) {
			$handle = array_shift( $queue );
			if ( empty( $scripts->registered[ $handle ] ) ) {
				continue;
			}
			foreach ( $scripts->registered[ $handle ]->deps as $dep ) {
				if ( ! in_array( $dep, $handles, true ) ) {
					$handles[] = $dep;
					$queue[]   = $dep;
				}
			}
		}
		return $handles;
	}

	/**
	 * True for a script file of WordPress, of the theme, of the uploads folder
	 * (where block plugins save the files generated for a page) or of a plugin
	 * whose blocks are used in the maintenance page. Files of other plugins and
	 * of other sites are not kept.
	 */
	private function is_page_script_url( $src ) {
		$src = $this->normalize_url( $src );
		if ( null === $this->page_script_paths ) {
			$uploads = wp_get_upload_dir();
			$paths   = array( includes_url(), get_template_directory_uri() . '/', get_stylesheet_directory_uri() . '/', trailingslashit( $uploads['baseurl'] ) );
			foreach ( $this->get_page_plugins() as $slug ) {
				$paths[] = plugins_url( $slug . '/' );
			}
			$this->page_script_paths = array_map( array( $this, 'normalize_url' ), $paths );
		}
		foreach ( $this->page_script_paths as $path ) {
			if ( 0 === strpos( $src, $path ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Make a script URL comparable: no scheme, and site host added to paths
	 * relative to the root (WordPress prints core scripts as /wp-includes/...).
	 */
	private function normalize_url( $url ) {
		$url = preg_replace( '#^https?:#i', '', trim( $url ) );
		if ( 0 === strpos( $url, '/' ) && 0 !== strpos( $url, '//' ) ) {
			$url = preg_replace( '#^(https?:)?(//[^/]+).*$#i', '$2', site_url() ) . $url;
		}
		return $url;
	}

	/**
	 * True when a handle or id starts with the namespace of a block used in the
	 * maintenance page, e.g. "uagb-countdown-js" for the Spectra "uagb/" blocks.
	 */
	private function starts_with_block_namespace( $name ) {
		foreach ( $this->get_page_block_namespaces() as $namespace ) {
			if ( 0 === strpos( $name, $namespace . '-' ) || 0 === strpos( $name, $namespace . '_' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Namespaces of the blocks used in the maintenance page (synced patterns
	 * included), except the WordPress "core" one.
	 */
	private function get_page_block_namespaces() {
		if ( null === $this->page_block_namespaces ) {
			$namespaces = array();
			foreach ( $this->get_page_block_names() as $name ) {
				$namespace = strtok( $name, '/' );
				if ( 'core' !== $namespace ) {
					$namespaces[] = $namespace;
				}
			}
			$this->page_block_namespaces = array_values( array_unique( $namespaces ) );
		}
		return $this->page_block_namespaces;
	}

	/**
	 * Folders of the plugins that provide the blocks used in the maintenance
	 * page: from the files of the block scripts and styles, or a plugin folder
	 * with the same name as the block namespace (e.g. "generateblocks").
	 */
	private function get_page_block_plugins() {
		$plugins_url = $this->normalize_url( plugins_url( '/' ) );
		$registry    = WP_Block_Type_Registry::get_instance();
		$slugs       = array();
		foreach ( $this->get_page_block_names() as $name ) {
			$namespace = strtok( $name, '/' );
			if ( 'core' === $namespace ) {
				continue;
			}
			if ( is_dir( WP_PLUGIN_DIR . '/' . $namespace ) ) {
				$slugs[] = $namespace;
			}
			$type = $registry->get_registered( $name );
			if ( ! $type ) {
				continue;
			}
			$handles = array();
			foreach ( array( 'editor_script_handles', 'script_handles', 'view_script_handles', 'editor_style_handles', 'style_handles', 'view_style_handles', 'editor_script', 'script', 'view_script', 'editor_style', 'style' ) as $property ) {
				if ( isset( $type->$property ) ) {
					$handles = array_merge( $handles, (array) $type->$property );
				}
			}
			foreach ( array_filter( $handles, 'is_string' ) as $handle ) {
				foreach ( array( wp_scripts(), wp_styles() ) as $dependencies ) {
					if ( empty( $dependencies->registered[ $handle ] ) || ! is_string( $dependencies->registered[ $handle ]->src ) ) {
						continue;
					}
					$src = $this->normalize_url( $dependencies->registered[ $handle ]->src );
					if ( 0 === strpos( $src, $plugins_url ) ) {
						$slugs[] = strtok( substr( $src, strlen( $plugins_url ) ), '/' );
					}
				}
			}
		}
		return array_values( array_unique( array_filter( $slugs ) ) );
	}

	/**
	 * Names of the blocks used in the maintenance page.
	 */
	private function get_page_block_names() {
		if ( null === $this->page_block_names ) {
			$this->page_block_names = function_exists( 'parse_blocks' )
				? array_values( array_unique( $this->collect_block_names( parse_blocks( $this->get_page_content() ) ) ) )
				: array();
		}
		return $this->page_block_names;
	}

	/**
	 * Content of the maintenance page, followed by the content of the patterns
	 * used in it.
	 */
	private function get_page_content() {
		if ( null === $this->page_content ) {
			$this->page_content = (string) get_post_field( 'post_content', $this->get_shown_page_id() );
			if ( function_exists( 'parse_blocks' ) ) {
				$seen                = array();
				$this->page_content .= $this->collect_pattern_content( parse_blocks( $this->page_content ), $seen );
			}
		}
		return $this->page_content;
	}

	/**
	 * Content of the patterns (synced or registered by the theme and plugins) in
	 * a list of parsed blocks, patterns inside other patterns included.
	 *
	 * @param array $blocks Parsed blocks.
	 * @param array $seen   Patterns already read, so that each one is read once.
	 * @return string
	 */
	private function collect_pattern_content( $blocks, &$seen ) {
		$content = '';
		foreach ( $blocks as $block ) {
			$pattern = '';
			if ( 'core/block' === $block['blockName'] && ! empty( $block['attrs']['ref'] ) ) {
				$key = (int) $block['attrs']['ref'];
				if ( ! isset( $seen[ $key ] ) ) {
					$pattern = (string) get_post_field( 'post_content', $key );
				}
			} elseif ( 'core/pattern' === $block['blockName'] && ! empty( $block['attrs']['slug'] ) && class_exists( 'WP_Block_Patterns_Registry' ) ) {
				$key = (string) $block['attrs']['slug'];
				if ( ! isset( $seen[ $key ] ) ) {
					$registered = WP_Block_Patterns_Registry::get_instance()->get_registered( $key );
					$pattern    = isset( $registered['content'] ) ? (string) $registered['content'] : '';
				}
			}
			if ( '' !== $pattern ) {
				$seen[ $key ] = true;
				$content     .= "\n\n" . $pattern . $this->collect_pattern_content( parse_blocks( $pattern ), $seen );
			}
			if ( ! empty( $block['innerBlocks'] ) ) {
				$content .= $this->collect_pattern_content( $block['innerBlocks'], $seen );
			}
		}
		return $content;
	}

	/**
	 * Block names in a list of parsed blocks, inner blocks included.
	 */
	private function collect_block_names( $blocks ) {
		$names = array();
		foreach ( $blocks as $block ) {
			if ( empty( $block['blockName'] ) ) {
				continue;
			}
			$names[] = $block['blockName'];
			if ( ! empty( $block['innerBlocks'] ) ) {
				$names = array_merge( $names, $this->collect_block_names( $block['innerBlocks'] ) );
			}
		}
		return $names;
	}

	/**
	 * On the maintenance page load a minimal template that shows only the
	 * content, without the theme header/footer/menu.
	 */
	public function maybe_use_blank_template( $template ) {
		if ( ! $this->is_maintenance_request() ) {
			return $template;
		}
		if ( defined( 'ELEMENTOR_PATH' ) ) {
			$folder  = wp_normalize_path( ELEMENTOR_PATH . 'modules/page-templates/templates/' );
			$current = wp_normalize_path( (string) $template );
			// "Elementor Canvas" already shows only the content.
			if ( $folder . 'canvas.php' === $current ) {
				return $template;
			}
			// "Elementor Full Width": keep the width, without header and footer.
			$this->is_full_width_template = $folder . 'header-footer.php' === $current;
		}
		return plugin_dir_path( __FILE__ ) . 'template-maintenance.php';
	}

	/**
	 * Enqueue the maintenance page styles (only on the maintenance page). The
	 * rules are added inline so the container width can follow the selected
	 * option and the theme.
	 */
	public function enqueue_styles() {
		if ( ! $this->is_maintenance_request() ) {
			return;
		}

		wp_register_style( 'acwmmbp', false, array(), self::VERSION );
		wp_enqueue_style( 'acwmmbp' );

		$width   = $this->get_container_width();
		$padding = 'none' === $width ? '0' : '8vh 24px';
		$css     = '.acw-mm-wrap{max-width:' . $width . ';margin:0 auto;padding:' . $padding . ';}';
		if ( get_option( self::OPTION_ADDONS, 1 ) && get_option( self::OPTION_BUILDER, 1 ) ) {
			// Elementor popups and floating buttons, also when a script opens
			// them: their documents and the dialog Elementor creates around a
			// popup.
			$css .= '[data-elementor-type="popup"],.elementor-location-popup,.elementor-popup-modal,[data-elementor-type="floating-buttons"],[data-elementor-type="floating-bars"]{display:none!important;}';
		}
		wp_add_inline_style( 'acwmmbp', $css );
	}

	/**
	 * Container width for the maintenance page.
	 * "full" spans the whole viewport; otherwise inherit from the theme
	 * (theme.json contentSize, then $content_width), with a fallback.
	 */
	private function get_container_width() {
		if ( $this->is_full_width_template || 'full' === get_option( self::OPTION_WIDTH ) ) {
			return 'none';
		}

		$theme_size = '';
		if ( function_exists( 'wp_get_global_settings' ) ) {
			$layout = wp_get_global_settings( array( 'layout' ) );
			if ( ! empty( $layout['contentSize'] ) && is_string( $layout['contentSize'] ) ) {
				$theme_size = $layout['contentSize'];
			}
		}

		if ( $this->is_simple_length( $theme_size ) ) {
			$fallback = $theme_size;
		} elseif ( ! empty( $GLOBALS['content_width'] ) ) {
			$fallback = (int) $GLOBALS['content_width'] . 'px';
		} else {
			$fallback = '720px';
		}

		// Themes with theme.json print the content size as a CSS custom
		// property, which also resolves values like clamp() or var().
		if ( '' !== $theme_size ) {
			return 'var(--wp--style--global--content-size, ' . $fallback . ')';
		}
		return $fallback;
	}

	/**
	 * True for a plain CSS length such as "720px", "40rem" or "100%".
	 */
	private function is_simple_length( $value ) {
		return (bool) preg_match( '/^\d+(\.\d+)?(px|rem|em|%|vw|ch)$/', $value );
	}

	/**
	 * Set the HTTP 503 headers for the maintenance page.
	 */
	private function send_503_headers() {
		if ( headers_sent() ) {
			return;
		}
		status_header( 503 );
		header( 'Retry-After: 3600' );
		nocache_headers();
	}

	/**
	 * Purge the caches once, at the end of the request that saves the settings,
	 * after all the options have been updated.
	 */
	public function schedule_cache_purge( $value ) {
		if ( ! has_action( 'shutdown', array( $this, 'purge_cache' ) ) ) {
			add_action( 'shutdown', array( $this, 'purge_cache' ) );
		}
		return $value;
	}

	/**
	 * The settings are kept while the plugin is not active: when it is activated
	 * again with maintenance on, the pages cached in the meantime must go.
	 */
	public function purge_cache_on_activation() {
		if ( $this->is_enabled() ) {
			$this->schedule_cache_purge( null );
		}
	}

	/**
	 * Purge the most common page caches, so visitors do not keep getting pages
	 * cached before maintenance was turned on (or the maintenance page after it
	 * was turned off).
	 */
	public function purge_cache() {
		if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			sg_cachepress_purge_cache();
		}
		if ( function_exists( 'rocket_clean_domain' ) ) {
			rocket_clean_domain();
		}
		if ( function_exists( 'w3tc_flush_all' ) ) {
			w3tc_flush_all();
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			wp_cache_clear_cache();
		}
		do_action( 'litespeed_purge_all' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- LiteSpeed Cache hook.
		do_action( 'wpfc_clear_all_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Fastest Cache hook.

		/**
		 * Fires after the maintenance settings change, to purge other caches.
		 */
		do_action( 'acwmmbp_purge_cache' );
	}

	public function add_settings_page() {
		add_options_page(
			__( 'Maintenance Mode', 'acw-maintenance-mode-by-page' ),
			__( 'Maintenance', 'acw-maintenance-mode-by-page' ),
			'manage_options',
			self::SETTINGS_SLUG,
			array( $this, 'render_settings_page' )
		);
	}

	public function register_settings() {
		register_setting( 'acwmmbp_group', self::OPTION_ENABLED, array(
			'type'              => 'boolean',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => false,
		) );
		register_setting( 'acwmmbp_group', self::OPTION_PAGE_ID, array(
			'type'              => 'integer',
			'sanitize_callback' => array( $this, 'sanitize_page_id' ),
			'default'           => 0,
		) );
		register_setting( 'acwmmbp_group', self::OPTION_WIDTH, array(
			'type'              => 'string',
			'sanitize_callback' => array( $this, 'sanitize_width' ),
			'default'           => 'default',
		) );
		// No default here: get_bypass_roles() needs to tell "never saved" apart from "no roles".
		register_setting( 'acwmmbp_group', self::OPTION_ROLES, array(
			'type'              => 'array',
			'sanitize_callback' => array( $this, 'sanitize_roles' ),
		) );
		register_setting( 'acwmmbp_group', self::OPTION_ALLOWED, array(
			'type'              => 'array',
			'sanitize_callback' => array( $this, 'sanitize_allowed_pages' ),
			'default'           => array(),
		) );
		register_setting( 'acwmmbp_group', self::OPTION_SCRIPTS, array(
			'type'              => 'boolean',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => false,
		) );
		register_setting( 'acwmmbp_group', self::OPTION_ADDONS, array(
			'type'              => 'boolean',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => 1,
		) );
		register_setting( 'acwmmbp_group', self::OPTION_BUILDER, array(
			'type'              => 'boolean',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => 1,
		) );
		register_setting( 'acwmmbp_group', self::OPTION_REST, array(
			'type'              => 'boolean',
			'sanitize_callback' => array( $this, 'sanitize_checkbox' ),
			'default'           => false,
		) );
	}

	public function sanitize_checkbox( $value ) {
		return ! empty( $value ) ? 1 : 0;
	}

	public function sanitize_page_id( $value ) {
		$page_id = absint( $value );
		if ( $page_id && ! $this->is_valid_page( $page_id ) ) {
			add_settings_error(
				self::OPTION_PAGE_ID,
				'acwmmbp_invalid_page',
				__( 'The selected page must be a published page without password and cannot be the posts page.', 'acw-maintenance-mode-by-page' )
			);
			return 0;
		}
		return $page_id;
	}

	public function sanitize_width( $value ) {
		return 'full' === $value ? 'full' : 'default';
	}

	public function sanitize_roles( $value ) {
		$roles = array_map( 'sanitize_key', (array) $value );
		return array_values( array_intersect( $roles, array_keys( wp_roles()->get_names() ) ) );
	}

	public function sanitize_allowed_pages( $value ) {
		return array_values( array_unique( array_filter( array_map( 'absint', (array) $value ) ) ) );
	}

	/**
	 * Warn administrators when maintenance is on but the selected page is not
	 * usable (deleted, unpublished...). The settings page shows its own notice.
	 */
	public function invalid_page_notice() {
		if ( ! $this->is_enabled() || $this->get_page_id() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && 'settings_page_' . self::SETTINGS_SLUG === $screen->id ) {
			return;
		}
		?>
		<div class="notice notice-error">
			<p>
				<?php esc_html_e( 'Maintenance mode is active but the selected page is not available: visitors see a generic maintenance message.', 'acw-maintenance-mode-by-page' ); ?>
				<a href="<?php echo esc_url( admin_url( 'options-general.php?page=' . self::SETTINGS_SLUG ) ); ?>"><?php esc_html_e( 'Choose a page', 'acw-maintenance-mode-by-page' ); ?></a>
			</p>
		</div>
		<?php
	}

	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$enabled        = $this->is_enabled();
		$page_id        = (int) get_option( self::OPTION_PAGE_ID );
		$width          = get_option( self::OPTION_WIDTH );
		$bypass_roles   = $this->get_bypass_roles();
		$allowed_pages  = array_map( 'absint', (array) get_option( self::OPTION_ALLOWED, array() ) );
		$posts_page_id  = (int) get_option( 'page_for_posts' );
		$login_page_ids = $this->get_login_page_ids();
		// The posts page cannot be used: on it is_page() is false.
		$pages = array_filter(
			get_pages(),
			function ( $page ) use ( $posts_page_id ) {
				return (int) $page->ID !== $posts_page_id;
			}
		);
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Maintenance Mode', 'acw-maintenance-mode-by-page' ); ?></h1>

			<?php if ( $enabled && $this->get_page_id() ) : ?>
				<div class="notice notice-warning inline">
					<p><strong><?php esc_html_e( 'Maintenance mode is ACTIVE.', 'acw-maintenance-mode-by-page' ); ?></strong>
					<?php esc_html_e( 'Visitors and users without access only see the selected page.', 'acw-maintenance-mode-by-page' ); ?></p>
				</div>
			<?php elseif ( $enabled ) : ?>
				<div class="notice notice-error inline">
					<p><strong><?php esc_html_e( 'Maintenance mode is ACTIVE, but no valid page is selected.', 'acw-maintenance-mode-by-page' ); ?></strong>
					<?php esc_html_e( 'Visitors see a generic maintenance message. Choose a published page.', 'acw-maintenance-mode-by-page' ); ?></p>
				</div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( 'acwmmbp_group' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Enable maintenance', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_ENABLED ); ?>" value="1" <?php checked( $enabled ); ?> />
								<?php esc_html_e( 'Show visitors only the selected page', 'acw-maintenance-mode-by-page' ); ?>
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( self::OPTION_PAGE_ID ); ?>"><?php esc_html_e( 'Page to display', 'acw-maintenance-mode-by-page' ); ?></label>
						</th>
						<td>
							<select name="<?php echo esc_attr( self::OPTION_PAGE_ID ); ?>" id="<?php echo esc_attr( self::OPTION_PAGE_ID ); ?>">
								<option value="0"><?php esc_html_e( '— Select a page —', 'acw-maintenance-mode-by-page' ); ?></option>
								<?php foreach ( $pages as $page ) : ?>
									<?php if ( '' === $page->post_password ) : ?>
										<option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( (int) $page->ID, $page_id ); ?>><?php echo esc_html( str_repeat( '— ', count( get_post_ancestors( $page ) ) ) . get_the_title( $page ) ); ?></option>
									<?php endif; ?>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Choose one of the published pages listed under “Pages” (the posts page and password-protected pages cannot be used).', 'acw-maintenance-mode-by-page' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Who can browse the site', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<fieldset>
								<?php foreach ( wp_roles()->get_names() as $role => $role_name ) : ?>
									<?php
									$role_object = get_role( $role );
									$is_admin    = $role_object && $role_object->has_cap( 'manage_options' );
									?>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION_ROLES ); ?>[]" value="<?php echo esc_attr( $role ); ?>" <?php checked( $is_admin || in_array( $role, $bypass_roles, true ) ); ?> <?php disabled( $is_admin ); ?> />
										<?php echo esc_html( translate_user_role( $role_name ) ); ?>
									</label>
									<br />
								<?php endforeach; ?>
							</fieldset>
							<p class="description"><?php esc_html_e( 'Checked roles keep browsing the site and using the dashboard. Everyone else, including logged-out visitors, only sees the maintenance page. Administrators always have access.', 'acw-maintenance-mode-by-page' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row">
							<label for="<?php echo esc_attr( self::OPTION_ALLOWED ); ?>"><?php esc_html_e( 'Pages always reachable', 'acw-maintenance-mode-by-page' ); ?></label>
						</th>
						<td>
							<select multiple size="8" name="<?php echo esc_attr( self::OPTION_ALLOWED ); ?>[]" id="<?php echo esc_attr( self::OPTION_ALLOWED ); ?>">
								<?php foreach ( $pages as $page ) : ?>
									<option value="<?php echo esc_attr( $page->ID ); ?>" <?php selected( in_array( (int) $page->ID, $allowed_pages, true ) ); ?>><?php echo esc_html( get_the_title( $page ) ); ?></option>
								<?php endforeach; ?>
							</select>
							<p class="description"><?php esc_html_e( 'Pages that stay reachable during maintenance, such as a front-end login, registration or account page. Hold Ctrl (Cmd on Mac) to select more than one.', 'acw-maintenance-mode-by-page' ); ?></p>
							<?php if ( $login_page_ids ) : ?>
								<p class="description">
									<?php
									printf(
										/* translators: %s: comma-separated list of page titles. */
										esc_html__( 'Detected automatically and always reachable: %s', 'acw-maintenance-mode-by-page' ),
										esc_html( implode( ', ', array_map( 'get_the_title', $login_page_ids ) ) )
									);
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Popups and other plugin elements', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_ADDONS ); ?>" value="1" <?php checked( (bool) get_option( self::OPTION_ADDONS, 1 ) ); ?> />
								<?php esc_html_e( 'Do not show popups, chat buttons, bars and other elements that plugins add to every page', 'acw-maintenance-mode-by-page' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Keeps out of the maintenance page popups and slide-ins (e.g. Hustle, Popup Maker, OptinMonster), chat and WhatsApp buttons, notice and cookie bars, share buttons, ads and opt-in forms added after the content. The plugins used to build the page keep working: those of its blocks, of its shortcodes and of the page builder (e.g. Elementor).', 'acw-maintenance-mode-by-page' ); ?></p>
							<p class="description"><?php esc_html_e( 'Recommended. Uncheck it if you want an element on the maintenance page, such as a floating WhatsApp button. Tracking codes are handled by the next option.', 'acw-maintenance-mode-by-page' ); ?></p>
							<?php if ( defined( 'ELEMENTOR_VERSION' ) || isset( $this->get_plugin_folders()['elementor'] ) ) : ?>
								<p>
									<label>
										<input type="checkbox" name="<?php echo esc_attr( self::OPTION_BUILDER ); ?>" value="1" <?php checked( (bool) get_option( self::OPTION_BUILDER, 1 ) ); ?> />
										<?php esc_html_e( 'Hide the Elementor popups and floating buttons too, also when the page is built with Elementor', 'acw-maintenance-mode-by-page' ); ?>
									</label>
								</p>
								<p class="description"><?php esc_html_e( 'Covers the popups of Elementor Pro and the floating buttons and bars of Elementor (e.g. a WhatsApp button). Uncheck it to keep them on the maintenance page, for example a popup opened by a button in the page. It works only together with the option above: when that one is unchecked, every popup is shown.', 'acw-maintenance-mode-by-page' ); ?></p>
							<?php else : ?>
								<?php // Keep the saved value while Elementor is not active. ?>
								<input type="hidden" name="<?php echo esc_attr( self::OPTION_BUILDER ); ?>" value="<?php echo esc_attr( get_option( self::OPTION_BUILDER, 1 ) ? '1' : '0' ); ?>" />
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Tracking codes', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_SCRIPTS ); ?>" value="1" <?php checked( (bool) get_option( self::OPTION_SCRIPTS ) ); ?> />
								<?php esc_html_e( 'Do not load tracking codes on the maintenance page', 'acw-maintenance-mode-by-page' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'Removes the scripts added to the site by plugins or by hand, such as Google Analytics, Tag Manager, Facebook Pixel or the cookie banner, so visits to the maintenance page are not tracked. The page keeps its look: the styles and the scripts of WordPress, of the theme and of the blocks, shortcodes and page builder used in the page are still loaded.', 'acw-maintenance-mode-by-page' ); ?></p>
							<p class="description"><?php esc_html_e( 'Recommended on a staging site or on a site not online yet. On a live site you can leave it unchecked, to keep counting visits. If something in the page stops working (e.g. a captcha added to a form by another plugin), leave it unchecked.', 'acw-maintenance-mode-by-page' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'REST API', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<label>
								<input type="checkbox" name="<?php echo esc_attr( self::OPTION_REST ); ?>" value="1" <?php checked( (bool) get_option( self::OPTION_REST ) ); ?> />
								<?php esc_html_e( 'Hide pages, posts and other content from the REST API to visitors who are not signed in', 'acw-maintenance-mode-by-page' ); ?>
							</label>
							<p class="description"><?php esc_html_e( 'During maintenance, the content of the site can still be read at addresses such as /wp-json/wp/v2/pages. When checked, these addresses answer “temporarily unavailable” to visitors who are not signed in. Signed-in users and connections with an application password keep working, and so do the forms of other plugins.', 'acw-maintenance-mode-by-page' ); ?></p>
							<p class="description"><?php esc_html_e( 'Recommended on a staging site or when the content is not public yet. Leave it unchecked if apps or external services read the site content.', 'acw-maintenance-mode-by-page' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Content width', 'acw-maintenance-mode-by-page' ); ?></th>
						<td>
							<fieldset>
								<label>
									<input type="radio" name="<?php echo esc_attr( self::OPTION_WIDTH ); ?>" value="default" <?php checked( $width, 'default' ); ?> />
									<?php esc_html_e( 'Default width (inherited from the theme)', 'acw-maintenance-mode-by-page' ); ?>
								</label>
								<br />
								<label>
									<input type="radio" name="<?php echo esc_attr( self::OPTION_WIDTH ); ?>" value="full" <?php checked( $width, 'full' ); ?> />
									<?php esc_html_e( 'Full width', 'acw-maintenance-mode-by-page' ); ?>
								</label>
							</fieldset>
						</td>
					</tr>
				</table>
				<p class="description">
					<?php esc_html_e( 'Saving purges the cache of SiteGround Speed Optimizer, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache and WP Fastest Cache. With other caching plugins, a CDN or a server cache, purge it manually after turning maintenance on or off.', 'acw-maintenance-mode-by-page' ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'During maintenance the XML sitemaps answer “temporarily unavailable” as well, while robots.txt stays reachable: this way search engines see that the pause is temporary.', 'acw-maintenance-mode-by-page' ); ?>
				</p>
				<p class="description">
					<?php esc_html_e( 'This is a maintenance mode, not a security barrier: direct media file URLs stay reachable, and so does the REST API unless you hide it above.', 'acw-maintenance-mode-by-page' ); ?>
				</p>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	/**
	 * Notice in the admin bar when maintenance is active.
	 */
	public function admin_bar_notice( $wp_admin_bar ) {
		if ( ! $this->is_enabled() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$wp_admin_bar->add_node( array(
			'id'    => 'acw-mm-notice',
			'title' => __( '⚠ Maintenance active', 'acw-maintenance-mode-by-page' ),
			'href'  => admin_url( 'options-general.php?page=' . self::SETTINGS_SLUG ),
		) );
	}
}

new ACWMMBP_Maintenance_Mode();
