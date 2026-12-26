=== ACW Maintenance Mode by Page ===
Contributors: lorenzof
Tags: maintenance, maintenance mode, coming soon, under construction, 503
Requires at least: 5.0
Tested up to: 7.2
Requires PHP: 7.2
Stable tag: 1.3.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Put your site in maintenance mode using one of your existing pages. No templates, no page builder: pick a page and you are done.

== Description ==

ACW Maintenance Mode by Page lets you put your site into maintenance by showing visitors **one single page**, chosen from your existing Pages. No dedicated templates and no page builder are required: you design the page with your own theme, then simply select it.

When the mode is active:

* Logged-out visitors who open any URL are redirected to the selected page.
* You choose which user roles keep browsing the whole site and using the dashboard (administrators always can). Users with other roles, such as subscribers or customers, see the maintenance page like visitors.
* Front-end login, registration and lost password pages (e.g. Paid Memberships Pro) are detected and stay reachable. You can add other pages that must stay reachable, such as an account page.
* The maintenance page is served with an HTTP **503 Service Unavailable** status and a `Retry-After` header, which is the correct signal for search engines during a temporary maintenance.
* The page is displayed with a minimal template (**content only**, without the theme header, footer and menu). Choose the content width: **default** (inherited from the theme via `theme.json` or `$content_width`, with a fallback) or **full width**. With Elementor, the "Elementor Full Width" template keeps its width but not the header and footer of the theme, and "Elementor Canvas" is shown as it is.
* On multilingual sites made with WPML or Polylang, visitors see the translation of the maintenance page in their language, when it exists and is published. The translations of the pages always reachable are reachable too.
* Popups, slide-ins, chat and WhatsApp buttons, notice bars, share buttons, ads and the other elements that plugins add to every page (e.g. Hustle, Popup Maker, OptinMonster, Join.chat, AddToAny) are kept out of the maintenance page. The plugins used to build the page keep working: those of its blocks, of its shortcodes and of the page builder (Elementor, Beaver Builder, Divi Builder, SiteOrigin Page Builder). Elementor popups and floating buttons or bars (Elementor Pro, Pro Elements and the Floating Buttons of the free Elementor) are hidden even when the page is built with Elementor, unless you uncheck the dedicated option.
* Sitemaps (such as `sitemap.xml`, `sitemap_index.xml`, `wp-sitemap.xml` or `sitemap.rss`) also answer 503, so the list of your URLs is not published during maintenance. `robots.txt` is served normally, so search engines keep crawling and see that the pause is temporary.
* Optional, for staging sites and sites not online yet: do not load tracking codes (Google Analytics, Tag Manager, Facebook Pixel, cookie banner...) on the maintenance page. Styles and the scripts of WordPress, of the theme and of the blocks, shortcodes and page builder used in the page stay.
* Optional: hide pages, posts and other content from the REST API (`/wp-json/wp/v2/...`), WooCommerce products included, to visitors who are not signed in. Signed-in users and application passwords keep working.
* The login page and AJAX remain reachable, so you can always sign in and turn the mode off.
* If the selected page is deleted, unpublished or password-protected, visitors get a generic 503 maintenance message (never a redirect loop) and administrators see a warning.
* Saving the settings, or activating the plugin again with maintenance on, purges the cache of SiteGround Speed Optimizer, WP Rocket, LiteSpeed Cache, W3 Total Cache, WP Super Cache and WP Fastest Cache.

No complex configuration required: one checkbox to enable it and one dropdown to pick the page.

== Installation ==

1. Upload the `acw-maintenance-mode-by-page` folder to `/wp-content/plugins/`, or install the plugin from the WordPress dashboard.
2. Activate the plugin through the "Plugins" screen.
3. Go to **Settings → Maintenance**.
4. Check "Enable maintenance", choose the page to display and save.

== Frequently Asked Questions ==

= Do logged-in users see the maintenance page? =

It depends on their role. In **Settings → Maintenance** check the roles that keep browsing the site: by default these are the roles that can write content (Administrator, Editor, Author, Contributor). Users with unchecked roles see the maintenance page and cannot open the dashboard. Administrators always have access.

= My site uses a front-end login page. Can users still sign in? =

Yes. Login, registration and lost password pages moved to the front end by plugins such as Paid Memberships Pro are detected automatically. Other pages can be kept reachable with the "Pages always reachable" setting.

= Visitors still see the normal site after enabling maintenance =

A page cache is serving pages saved before maintenance was enabled. The most common caching plugins are purged automatically when you save; with other caches, a CDN or a server cache, purge it manually.

= Does the maintenance page show the theme header and footer? =

No, only the page content is shown through a minimal template. The theme styles (CSS/fonts) are still loaded. Popups, chat buttons, bars and the other elements that plugins add to every page are not shown, unless you uncheck "Popups and other plugin elements". Tracking codes are still loaded, unless you check "Tracking codes".

= A popup or a chat button still appears on the maintenance page =

"Popups and other plugin elements" removes what plugins print on the page and add to its content. A few services, such as some chat or popup services loaded from an external site, are added only through a script: check "Tracking codes" as well. If the element comes from the plugin that also provides a block or a shortcode used in the maintenance page, that plugin is kept on purpose; you can drop it with the `acwmmbp_page_plugins` filter. The popup modules of other page builders can be added with the `acwmmbp_popup_classes` filter.

= An element I want disappeared from the maintenance page =

Uncheck "Popups and other plugin elements", or keep a single plugin with the `acwmmbp_keep_plugin_output` filter.

= Which settings should I use on a staging site? =

Check "Tracking codes", so visits to the maintenance page are not tracked, and "REST API", so the content cannot be read through `/wp-json/`. On a live site you can leave both unchecked: visits keep being counted and apps or services that read the site through the REST API keep working.

= Can I use it on a live site that is already indexed by search engines? =

Yes. Every page sends visitors and search engines to the maintenance page with a temporary redirect (302), and the maintenance page answers 503 with a `Retry-After` header, the signal for a temporary maintenance. `robots.txt` stays reachable. Keep the pause short, though: if the site stays closed for more than a couple of days, search engines may start dropping its pages from their results.

= Something in the maintenance page stopped working after checking "Tracking codes" =

The option keeps the scripts of WordPress, of the theme and of the blocks, shortcodes and page builder used in the page, and removes the others. A feature that comes from another plugin, such as a captcha added to a form, may lose its script. Uncheck the option, or keep a specific script with the `acwmmbp_keep_script` filter.

= A tracking script is still loaded with "Tracking codes" checked =

The scripts saved in the uploads folder are kept, because block plugins save there the files needed by the page. Some analytics plugins save there a copy of their script as well (e.g. to load Google Analytics from your own site): you can remove it with the `acwmmbp_keep_script` filter, or turn that plugin off during maintenance.

= Is this a security feature for private content? =

No. It is a maintenance mode: it blocks browser navigation of the theme-rendered pages. It does not protect direct media file URLs, and the REST API only when you check the "REST API" option. To protect truly private content you need server-level protection.

= How do I turn it off if I get locked out? =

The login page (`wp-login.php`) always remains accessible and administrators always have access to the dashboard. Sign in and disable the mode from the settings.

== Screenshots ==

1. The settings screen: enable the mode, choose the page, the roles with access, the pages always reachable, the popups and scripts to keep out of the page and the content width.

== Changelog ==

= 1.3.2 =
* Security: during maintenance some sitemaps could still be read, and with them the list of the addresses of the site: the RSS sitemap of All in One SEO, and the sitemaps of WordPress and Yoast SEO when requested in unusual ways. They now answer 503 like the others.
* Fix: endless redirect with Polylang, when the maintenance page is the home page and Polylang detects the language of the browser. Visitors now see the translation of the maintenance page in their language or, when there is none, the page you selected. This works with WPML too.
* Fix: with WPML and Polylang, the translations of the pages always reachable (such as a front-end login page) are reachable too.
* Fix: with Polylang, addresses with an ID (such as `/?page_id=5`) no longer reveal the full address of the content during maintenance.
* Fix: the page cache is also purged when the plugin is activated again with maintenance already on.
* Fix: the header, menu and footer of the theme no longer appear when the page uses the "Elementor Full Width" template.
* Fix: the plugins of the shortcodes placed inside a pattern are recognized as used in the page, so a form in a pattern keeps its scripts.
* Fix: with "REST API" checked, the products of WooCommerce are hidden too (`/wp-json/wc/store/v1/products`).
* Fix: with "Tracking codes" checked, a very long inline script (over about 1 MB) no longer makes the styles of the page disappear.
* Readme: the other addresses of the site answer with a temporary redirect to the maintenance page, which answers 503; tracking scripts saved in the uploads folder are not removed.

= 1.3.1 =
* Security: during maintenance, visitors could read the content of other published pages by adding the `page_id` parameter to the address of the maintenance page or of a page always reachable. They are now redirected to the maintenance page.
* Fix: incomplete addresses and addresses with an ID (such as `/?p=5`) no longer reveal the full address of the content during maintenance.

= 1.3.0 =
* New: "Popups and other plugin elements" option, on by default. Popups, slide-ins, chat and WhatsApp buttons, notice bars, share buttons, ads and the other elements that plugins add to every page (e.g. Hustle, Popup Maker, OptinMonster, Join.chat, AddToAny) no longer appear on the maintenance page. The plugins of the blocks, shortcodes and page builder used in the page keep working, while Elementor popups and floating buttons are hidden even on a page built with Elementor (a dedicated checkbox, shown when Elementor is active, keeps them).
* Tweak: with "Tracking codes" checked, the scripts of the shortcodes and of the page builder used in the page are kept too, not only those of its blocks.

= 1.2.1 =
* New: Italian translation included. The settings page, the admin notices and the generic maintenance message (shown when no valid page is selected) appear in Italian on sites set to Italian, and in English on sites in other languages.

= 1.2.0 =
* New: "Tracking codes" option, to remove analytics, tracking pixels, cookie banners and other added scripts from the maintenance page. Styles and the scripts of WordPress, of the theme and of the blocks used in the page stay.
* New: "REST API" option, to hide pages, posts and other content from the REST API to visitors who are not signed in. Signed-in users, application passwords and the routes of other plugins keep working.
* New: XML sitemaps (WordPress, Yoast SEO and similar) answer 503 during maintenance, instead of listing the site URLs.
* Fix: robots.txt is served normally instead of being redirected to the maintenance page.

= 1.1.0 =
* New: choose which user roles keep browsing the site during maintenance. Users with other roles see the maintenance page and cannot open the dashboard. Administrators always have access.
* New: front-end login, registration and lost password pages (e.g. Paid Memberships Pro) stay reachable.
* New: "Pages always reachable" setting.
* New: saving the settings purges the most common page caches.
* Fix: redirect loop when the selected page is the posts page, or is deleted, trashed or unpublished. Visitors now get a generic 503 message and administrators a warning.
* Fix: a password-protected page can no longer be used as maintenance page (visitors would see the password form).
* Fix: theme content widths using clamp() or var() are no longer broken.
* Fix: the redirect is no longer cacheable.
* Tweak: the maintenance template calls wp_body_open().
* Tweak: uninstall removes the options on every site of a multisite network.

= 1.0.0 =
* First release.

== Upgrade Notice ==

= 1.3.2 =
Closes some sitemaps that could still be read during maintenance and fixes an endless redirect with Polylang. Update recommended.

= 1.3.1 =
Security fix: visitors could read other published pages during maintenance with a specially written address. Update recommended.

= 1.3.0 =
Popups, chat buttons, bars and the other elements added by plugins no longer appear on the maintenance page. Uncheck "Popups and other plugin elements" in Settings → Maintenance to show them again.

= 1.2.1 =
The plugin now appears in Italian on sites set to Italian.

= 1.2.0 =
New options to keep tracking codes off the maintenance page and to hide content from the REST API. XML sitemaps now answer 503 during maintenance; robots.txt is served normally.

= 1.1.0 =
Logged-in users without a content role (e.g. subscribers, customers) now see the maintenance page. Review "Who can browse the site" in Settings → Maintenance.
