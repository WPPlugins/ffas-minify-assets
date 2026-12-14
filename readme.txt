=== FFAS Minify Assets ===
Contributors: fernandofas2909
Tags: minify, css, javascript, performance
Requires at least: 5.8
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Discover local CSS and JavaScript by page template, review generated files, then enable them on the public site.

== Description ==

FFAS Minify Assets lets administrators generate and inspect smaller copies of individual stylesheets and scripts before serving them. The generator requests pages on your own site: the homepage, the configured posts page, a published contact page and a sample WooCommerce product when available. Each template has its own list of sources and generated files. Source files stay in place.

CSS optimisation reduces whitespace while preserving quoted strings. JavaScript optimisation removes indentation while preserving line breaks. Files with no size saving are skipped. Stylesheets with URL dependencies, JavaScript modules, already minified files and external assets are also skipped. On WordPress 6.9 or later, optional HTML optimisation uses the template enhancement filter and compacts whitespace around leading metadata in the document head.

== Installation ==

1. Install and activate FFAS Minify Assets. Open FFAS Minify Assets in the dashboard.
2. Leave Apply minified assets off initially. Add any source URLs or paths to Exclude, one per line. A trailing asterisk matches a prefix. Save settings.
3. Click Generate minified CSS and Generate minified JS. Review generated URLs, exclusions and errors for each template.
4. Enable Apply minified assets, save, and clear any existing page or CDN cache. Check the page source for the new URLs and test navigation, forms and interactive scripts.
5. Optionally enable HTML optimisation, featured-image preload or async/defer for eligible scripts. Test each change separately.

== Frequently Asked Questions ==

= Where are files stored and how do I undo the change? =

Generated files live under ffas-minify-assets in this site's WordPress uploads directory. Disable Apply minified assets and save to use the original enqueued URLs. Purge page/CDN caches before clearing generated files so cached HTML no longer points to them. Clear minified files removes generated copies and reports. It retains your settings. Disable HTML optimisation separately.

= When should I regenerate? =

Generate again after theme or plugin asset updates. With asset substitution enabled, saving a published page, post or product schedules regeneration for that page through WP-Cron. Discovery requires public pages that the server can request directly and a writable uploads directory. No external optimisation service or account is required.

= Can I copy the configuration to another site? =

Use FFAS Minify Assets > Export / Import to download or import settings JSON. Imported settings replace this site's configuration. Review any site-specific exclusion URLs and generate files on the receiving site.

== Changelog ==

= 1.0.2 =
* Use the WordPress-managed template enhancement buffer for HTML optimisation. CSS and JavaScript optimisation remain available on older supported versions.

= 1.0.1 =
* Store generated assets in site-specific uploads, validate settings imports and preserve sensitive whitespace and asset exclusions.

= 1.0.0 =
* Initial standalone package.
