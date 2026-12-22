=== Trimwise ===
Contributors: desarrollowebdigital
Tags: performance, unload scripts, asset cleanup, page speed, abilities
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Finds scripts and styles your pages load but don't use, lets you test unloading them, and leaves a tiny file so you can delete it.

== Description ==

Most sites load every plugin's JavaScript and CSS on every page: the booking calendar on the blog, the map library on the contact page, the slider on pages without sliders. Trimwise finds those files and helps you unload them where they are not needed.

**How it works**

1. **Scan.** Trimwise requests a sample of your own pages as an anonymous visitor: the front page, posts, pages of every template, archives, search results and a 404 page. For each page it records which scripts and styles were loaded.
2. **Analyze.** It reads each file and extracts what it looks for in the page (ids, classes, data attributes). If a file is loaded on a type of page and none of those things exists on any sampled page of that type, it is proposed for unloading. Files other used scripts depend on are always kept.
3. **Test.** Proposals you select are applied only for you, the administrator, while test mode is on. Browse your site: Trimwise records any JavaScript error and shows it next to the page type.
4. **Apply.** Rules you approve are written to `wp-content/mu-plugins/trimwise-rules.php`, a small standalone file. It keeps working after you deactivate and delete Trimwise.
5. **Measure.** Trimwise requests a page of each type with and without your rules and shows how many files and KB you save.

Trimwise is conservative on purpose: when it cannot tell whether a file is used, it does not propose it.

**Plugin usage report**

For each active plugin, Trimwise looks for traces of use: its shortcodes, blocks, classic widgets and Elementor widgets in your content; the data it keeps (its own tables, post/term/user meta, large saved options, WooCommerce orders paid with its payment methods); its files and HTML comments on the front end; and other active plugins that require it. "No traces found" does not mean unused: admin tools and background tasks leave no traces. It is evidence to help you decide, not an automatic verdict.

**Built for agents too**

Every action is registered with the WordPress Abilities API (`trimwise/start-scan`, `trimwise/scan-next`, `trimwise/analyze`, `trimwise/get-report`, `trimwise/set-rule-status`, `trimwise/write-rules-file`…). The admin screen uses them through the REST API, and AI agents connected through the MCP adapter can run the whole process with the same permissions as an administrator. No AI provider is needed to use Trimwise.

**Switching rules off**

* While logged in as an administrator, add `?trimwise_off=1` to any URL to see it without rules.
* Add `define( 'TRIMWISE_DISABLE_RULES', true );` to `wp-config.php` to switch all rules off.
* Delete `wp-content/mu-plugins/trimwise-rules.php` to remove them for good.

== Frequently Asked Questions ==

= Do I need to keep Trimwise installed? =

No. Once the rules file is written, you can deactivate and delete the plugin. Deleting it removes all its data except the rules file.

= Will it break my site? =

Nothing changes for visitors until you apply a rule, and you test every rule yourself first. Still, check pop-ups, sliders, forms and other interactive parts while in test mode: some scripts only act after a click.

= Can I go back to the rules I had before? =

Yes. Each time the applied rules change, the previous ones are kept (the last 10 sets) and you can go back to any of them from the **Apply** step.

= What happens when I update a plugin? =

An update may need a file it did not use before. While Trimwise is installed, it compares your plugins and theme with those of the last scan and, if something has changed, asks you to scan again. If you have deleted Trimwise, install it again after big updates to check.

= What if my server does not allow writing files? =

Trimwise shows the code of the rules file so you can upload it yourself. Until then it applies the approved rules itself.

= Does it work with page caches? =

Scan requests ask caches not to serve or store them. If a page is still served from a cache, Trimwise reports it as not analyzed. Clear your page cache after applying rules.

= Why does Trimwise write a file to wp-content/mu-plugins? =

So your rules keep working without Trimwise. The file is only written when an administrator clicks **Apply** (or runs the `trimwise/write-rules-file` ability), it only contains the rules that administrator approved, and it is never changed by an update. If you prefer, Trimwise shows the code so you can upload the file yourself. Deleting Trimwise keeps the file on purpose; delete it by hand to remove the rules.

= Does it send data anywhere? =

No. Trimwise only requests pages of your own site (loopback requests, like the ones WordPress uses for Site Health). It does not connect to any external service.

== Screenshots ==

1. The four steps: scan, proposals, test and apply.
2. Proposals by type of page, with the size of each file and the confidence.
3. Test mode: the rules apply only to you while you check your site.
4. Plugin usage: traces of use found for each active plugin.

== Changelog ==

= 1.0.0 - 2026-12-22 =
* New: measure the savings. Files and KB of a page of each type with and without your rules.
* New: go back to previous rules. The last 10 sets of applied rules are kept.
* New: Trimwise asks for another scan when a plugin or theme is updated, activated or deactivated after the last one. Scan once after updating to start noting changes.
* New abilities: `trimwise/start-measure`, `trimwise/measure-next`, `trimwise/get-measure` and `trimwise/restore-rules`.
* Deleting the plugin on a multisite network now cleans every site.

= 0.1.3 - 2026-12-21 =
* Fixed: attributes written without quotes or without spaces between them are now read, so what they use is no longer proposed for removal.

= 0.1.2 - 2026-12-21 =
* Better sample: entries are chosen by what they contain (blocks, shortcodes, Elementor widgets, product types, comment form) instead of taking only the latest 5.
* Archives, search results and the 404 page are always sampled, also on sites with many pages.
* A proposal is only "high confidence" when the sampled pages cover the content of that type. Otherwise it is medium and the screen says so. Please scan again after updating.
* New filter: `trimwise_entry_features`.

= 0.1.1 - 2026-12-12 =
* Readme: explains the rules file in mu-plugins and the loopback requests.
* Tested with WordPress 7.2.

= 0.1.0 - 2026-11-12 =
* First version: scan, analysis, test mode with JavaScript error recording, standalone rules file, plugin usage report, Abilities API.
