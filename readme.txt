=== Style Guard for Elementor ===
Contributors: borshidze
Donate link: https://paypal.me/BORSHIDZE
Tags: elementor, css, page cache, cache, diagnostics
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Repairs missing or stale Elementor CSS and refreshes supported page caches after verified recovery.

== Description ==

When an Elementor stylesheet disappears, a cached page can still point to it. Style Guard for Elementor looks for missing or stale document CSS, lets Elementor regenerate it, and requests a cache refresh after checking the result.

* Checks Elementor pages, templates and the active Site Kit.
* Supports external files and inline CSS.
* Runs periodic scans and processes rebuilds in background batches with retries.
* Checks generated styles on uncached visitor requests when WordPress runs.
* Shows recent repairs, scheduled jobs and HTTP results for a selected public page.
* Integrates with LiteSpeed Cache, W3 Total Cache, WP Fastest Cache and WP-Optimize page caching.

Additional cache purge hooks are available for WP Rocket, Autoptimize and SiteGround Speed Optimizer. The HTTP check samples recognized stylesheets. It helps identify missing files or unusable HTTP responses. Visual layout, CDN freshness and CSS optimizer rules are outside that check.

Translations are distributed through WordPress.org language packs. Created by [Ilya BORSHIDZE](https://profiles.wordpress.org/borshidze/).

**Contact:** [Telegram](https://t.me/borshidzee) · [Email](mailto:prototip1029@gmail.com) · [Instagram](https://www.instagram.com/borshidze/) · [WhatsApp](https://wa.link/1b4xfa).

== Installation ==

1. Install and activate Elementor and Style Guard for Elementor.
2. The overview opens on first individual activation. Use **Style Guard → Diagnostics** to check the site.
3. Select **Check and repair missing CSS**. Enter a public page ID and select **Check CSS URLs** to inspect the styles loaded by that page.
4. Keep WP-Cron running for background repairs.

== Frequently Asked Questions ==

= Do I need Elementor Pro? =

Elementor is required. Elementor Pro templates are included when Elementor Pro is active.

= What if the server serves HTML directly from cache? =

The PHP plugin may not run for that visit. Scheduled checks can still discover missing Elementor files and request a refresh from supported caches.

= How does the HTTP check work? =

WordPress requests the selected public permalink and a limited set of recognized CSS URLs without login cookies. Results and recent events are stored locally in WordPress.

= What does LiteSpeed require? =

For a background purge, WordPress must be able to make an HTTP request to its own admin endpoint. A failed loopback is shown in the activity log.

= What settings does WP Fastest Cache need? =

In WP Fastest Cache 1.5.5, Elementor should use Internal Embedding and have Element Caching disabled before enabling the page cache. The diagnostics screen flags incompatible values.

== Screenshots ==

1. Plugin overview with contact links and the interactive CSS recovery demo.
2. Diagnostics screen with scan results, stylesheet HTTP results and recent recovery events.

== Changelog ==

= 1.2.2 =
* Use the WordPress.org language pack loader and omit bundled translations from the directory ZIP.

= 1.2.1 =
* Added an overview in the WordPress admin menu, a local demo, and a first-activation welcome screen.
* Added Details, Telegram, Email and PayPal to the installed plugins row.
* Kept the overview and links available if the old development build is still active.

= 1.2.0 =
* Added WP-Optimize page cache detection and targeted or site-wide purging after verified recovery.
* Updated the directory name, dashboard, translations and author links.
* Added GPL license information and resolved publication check issues.

= 1.1.0 =
* Added background batches, retries, output verification, public HTTP diagnostics and cache integration improvements.
