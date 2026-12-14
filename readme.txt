=== W-Ray Scanner ===
Contributors: dahaimakalebotu
Tags: seo audit, internal links, woocommerce seo, webp checker, llms.txt
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.4.6
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

SEO, WooCommerce & AI GEO site scanner. Audits keywords, WebP/Alt issues, internal links, and serves virtual llms.txt & robots.txt.

== Description ==

**W-Ray Scanner** is a WordPress diagnostic & GEO tool that scans your entire site in a single dashboard — without modifying your posts, products, theme, or SEO plugin database settings. When enabled in Settings, it can also serve virtual `llms.txt`, `llms-full.txt`, and `?format=md` Markdown endpoints, and append AI crawler rules via the `robots_txt` filter.

= Key Features =

* **Blog & Pages X-Ray:** Audits posts and pages for Rank Math focus keywords, keyword density (0.5%-2.5% range aligned with Rank Math), duplicate keyword conflicts, H1/URL/Intro/Meta placement, tables, FAQ schema, and category gaps.
* **Image, WebP & Alt Radar:** Pinpoints missing featured images, non-WebP images, and empty alt attributes by exact position.
* **Internal & External Link Network:** Tracks incoming and outgoing internal links, flags duplicate links, and highlights unlinked posts (`0 Incoming`).
* **Zero-Clutter Error Mode:** Switch to **Only Errors** to hide all green checkmarks and view strictly the red issues.
* **Single-Layer AI Copy:** Copy any individual post or product's exact findings directly for an AI assistant.
* **WooCommerce X-Ray:** Automatically appears when WooCommerce is active to audit product descriptions, tags, categories, gallery WebP/Alt status, and incoming guide links.
* **GEO & AI Bot Center:** Modular toggles for virtual `llms.txt` / `llms-full.txt`, `?format=md`, `robots.txt` AI rules, and AI bot visit statistics.
* **One-Click Exports:** Export UTF-8 CSV reports or an **AI Knowledge Base (.txt)** file with a ready-to-copy prompt.

== Installation ==

1. Upload `w-ray-scanner` to `/wp-content/plugins/` or upload `w-ray-scanner.zip` via **Plugins > Add New > Upload Plugin**.
2. Activate the plugin through the **Plugins** menu in WordPress.
3. Open **W-Ray Scanner** in your admin sidebar, choose **English** or **Türkçe**, and click **Next**.

== Frequently Asked Questions ==

= Does W-Ray Scanner modify my posts or SEO settings? =
No. It never modifies your post content, titles, or database tables; optional `llms.txt` and `robots.txt` outputs are served virtually when enabled in Settings.

= Does it slow down my live website? =
No. Scans only run inside `wp-admin` and are cached for 10 minutes with pagination (`10 / 25 / 50`).

== Changelog ==

= 1.4.4 =
* Enqueued admin inline scripts and styles properly via `admin_enqueue_scripts` (`wp_add_inline_script` / `wp_add_inline_style`).
* Added spreadsheet formula-injection protection (`=`, `+`, `-`, `@`, tab, CR) to all CSV export cells.
* Clarified readme description regarding optional virtual `llms.txt` and `robots.txt` features and removed directory assets from plugin archive.

= 1.4.3 =
* Added **Pages X-Ray** (`page`) audit tab with toggle & custom excluded IDs in Settings, auto-excluding WooCommerce system pages and `noindex` pages.
* Accepted both `.webp` and `.avif` as valid next-gen image formats.
* Aligned keyword density calculation (`occurrences / total words * 100`) and healthy range (`0.5%–2.5%`) with Rank Math.
* Added in-content `<h1>` tag detection and Turkish `İ/I` case-insensitive matching for H1/Intro/Meta placement checks.

= 1.4.2 =
* Matched readme Contributors to WordPress.org username.
* Excluded password-protected posts from virtual llms.txt output.
* Added automatic cache invalidation on term/category edits.

= 1.4.1 =
* Renamed plugin to W-Ray Scanner for WordPress.org compliance and passed Plugin Check.
* Tightened keyword density warning threshold to above 1.85% (1.7%-1.8% ideal).
* Added per-row Copy for AI button on Blog and WooCommerce tables.
* Updated Tested up to 7.1 and replaced direct stream calls in CSV export.
