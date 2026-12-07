=== Gatemark – Markdown & AI Crawler Control ===
Contributors: warps
Tags: markdown, robots-txt, content negotiation, artificial intelligence, llms-txt
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Publish Markdown representations and a paginated content index, configure crawler signals, and inspect optional local request logs.

== Description ==

Gatemark provides Markdown representations of eligible public content, a curated llms.txt index, a paginated Markdown corpus, crawler policy signals, and optional local telemetry. Configure features from the Gatemark admin page.

* Serve Markdown through content negotiation, a .md URL, or a query parameter. Negotiation selects an acceptable Markdown media type for GET and HEAD requests.
* Publish a curated `/llms.txt` index (with optional pinned Key Pages) and paginated `/llms-full.txt` corpus pages containing up to 100 documents each. Download a bounded corpus sample from admin, follow the next link to retrieve subsequent pages, or use WP-CLI to export the full corpus.
* Audit editorial eligibility across Markdown, `/llms.txt`, and `/llms-full.txt` with the Content Coverage Report, and exclude or include posts in bulk from WordPress post lists.
* Configure `robots.txt` rules for known crawlers, per-post exclusions, and previewable configuration presets.
* Optionally collect local request telemetry, filter by date range and delivery type, and export matching CSV logs for review.
* Expose optional REST search and discovery documents for compatible clients.

Crawler directives are advisory and do not restrict access to public HTML. Content discovery formats and crawler support vary by client. Password-protected, unpublished, nonpublic, and per-post excluded entries are not included in the public corpus. Corpus pages render as an anonymous user, strip registered shortcodes, and omit dynamic blocks. Custom Markdown overrides may still be included.

The corpus is paginated rather than a single atomic snapshot. Publishing or editing during an export can change page boundaries. Run an export while content is stable. Markdown and corpus responses use private, no-store cache headers; purge any existing external caches after changing visibility settings.

== Installation ==

1. Upload the plugin directory to `/wp-content/plugins/` and activate it in WordPress.
2. Open **Gatemark** in the admin menu and review the delivery and crawler settings.
3. To enable local telemetry, opt in using **Inspector & Logs**.
4. For `.md` URLs, use pretty permalinks. With plain permalinks, the configured query parameter can provide Markdown when enabled.

= Upgrading from earlier versions =

Back up the site first. Deactivate any older version before activating Gatemark; both versions share PHP classes and database data. Settings and post metadata are retained. Do not use the older plugin's Delete or Uninstall action after upgrading: its uninstall handler can remove the data used by this plugin. If you no longer need the old code, remove its files using your hosting file manager or deployment process without running its uninstall handler. Purge page and CDN caches after changing versions. Test the upgrade on a staging copy first.

== External services ==

This plugin does not connect to or transmit data to any external or third-party service.

When the optional `/.well-known/agent-skills/index.json` discovery document is requested by a client, the JSON output includes the static JSON Schema identifier URL `https://agentskills.io/schema/v1/discovery.json` (`$schema` field) to indicate the document format. Gatemark never makes outbound HTTP requests to `agentskills.io`, and no site or user data is sent there.

== Frequently Asked Questions ==

= How do I retrieve every corpus page? =

Request `/llms-full.txt` and follow the next link in the response body or `Link` header. The `X-Corpus-Page`, `X-Corpus-Total-Pages`, and `X-Corpus-Total-Items` headers describe each page. From a shell, `wp llm export-corpus > corpus.md` streams all pages to stdout.

= Does this plugin block AI crawlers? =

The plugin can publish robots.txt rules and HTTP signals requesting that crawlers follow your preferences. Those signals do not prevent a client from accessing public content and are not an access-control mechanism.

= What information does telemetry collect? =

Telemetry is disabled by default for new installations. When enabled, it records request paths, delivery type, user agent, referrer host, a salted truncated IP hash, and timestamps in the site's database. Request query strings and full referrer URLs are not stored in new entries. Logs are retained for 30 days by default and can be exported or cleared by an administrator. Existing logs from previous versions may include older fields until cleared or expired. Cleanup depends on WordPress scheduled events. The site administrator is responsible for the site's privacy disclosures and applicable consent requirements.

= Does the plugin send telemetry to an external service? =

The plugin stores its telemetry locally and does not send it to the plugin author. The optional request simulator performs a request to the site's own URL when an administrator runs it. Third-party WordPress components may have their own data practices.

= What happens on uninstall? =

Uninstall deletes this plugin's settings, its telemetry table, cached index data, and per-post LLM metadata, unless an older version is active and still uses that shared data. Legacy settings from the earlier optimizer plugin are retained for rollback. Back up the site before uninstalling if you need this data.

== Screenshots ==

1. Overview dashboard with live endpoint links, First Delivery Checklist, and one-click configuration presets.
2. Markdown delivery settings for HTTP Content Negotiation (`Accept: text/markdown`), `.md` URLs, and query parameter triggers.
3. Curated `/llms.txt` index and paginated `/llms-full.txt` corpus settings with portable Markdown sample download.
4. Granular `robots.txt` AI crawler governance matrix, `Content-Signal` directives, and `X-Robots-Tag` controls.
5. Interactive AI Agent Request Simulator showing live `text/markdown` headers and token counts alongside local observed traffic telemetry.
6. Editorial Content Surface Coverage Report auditing eligibility across Markdown delivery, `/llms.txt`, and `/llms-full.txt`.

== Changelog ==

= 1.0.0 =
* Initial release with Markdown delivery, paginated corpus, crawler controls, optional telemetry, REST discovery, and WP-CLI commands.
