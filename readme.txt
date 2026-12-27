=== Kiln Hierarchy Guard ===
Contributors: hrithikd
Tags: pages, hierarchy, subpages, redirects, permalinks
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Shows page hierarchy in wp-admin, warns before a change breaks subpage URLs, and records old URLs so they can be redirected.

== Description ==

A page's URL is built from its parent pages. Rename a parent, move it under another page or trash it, and the URL of every subpage below it changes. WordPress keeps old slugs for posts, but not for pages or other hierarchical post types, so the old URLs show "Page not found" or lead to a page that WordPress guesses.

Kiln Hierarchy Guard shows the structure of your pages in wp-admin, warns before a change moves subpages to new URLs, and records old URLs so they can still reach their pages.

It is for editors and site owners who manage many nested pages, such as documentation, locations or company sections.

= See the hierarchy =

* A Hierarchy column on the Pages list shows each page's parent and how many subpages are directly under it. The number, and the "View subpages" row action, filter the list to all pages below it.
* A Tree view, next to All and Published in the list's views, shows the top-level pages. Each page's subpages open below it on demand, 50 at a time. It works with the arrow keys and without JavaScript.
* In the block editor, a Hierarchy panel shows the page's subpages, and its parent pages when it has more than one level above it, and says what trashing the page does to them. The classic editor gets the same as a box.

= Warnings before a change =

* Changing the slug or parent of a page with subpages shows a warning before you save, in the block editor, Quick Edit and Bulk Edit. The classic editor asks you to confirm.
* Trashing a page with subpages from the Pages list, from its row or in bulk, opens a dialog. It says what will happen to the subpages and lets you choose another option.

= Trashing a page with subpages =

On its own, WordPress trashes the page and leaves its subpages under it, at URLs that contain `__trashed`. Hierarchy Guard applies one of three options instead:

* Move subpages up one level. This is the default.
* Trash subpages too. Restoring their parent restores them with their original status. The front page, posts page and privacy policy page stay out of the Trash. If a page has more than 1,000 subpages, they move up instead.
* Leave subpages where they are. Their URLs contain `__trashed` until you move them or restore the page, and their old URLs aren't recorded.

Where no dialog can ask, for example in the editor, the REST API or WP-CLI, the option chosen in Settings applies. Restoring the page, by Undo, Restore or a status change, moves its subpages back. Subpages the user can't change stay where they are, and the notice says so.

= Old URLs and redirects =

With pretty permalinks, old URLs are recorded when a page is renamed or moved, and when trashing a page moves its subpages. After each change, a notice says how many URLs changed.

If built-in redirects are off, "View redirects" in that notice lists each old URL with its new one, up to 1,000, with a CSV download. In the classic editor, the notice offers only the CSV. The list is kept for 30 minutes or until your next change.

Hierarchy Guard is not a redirect plugin. Redirects are a small add-on for sites that need them:

* If a redirect plugin is active, the notice asks you to add the redirects there and offers a CSV to import. Redirection, Safe Redirect Manager, Yoast SEO Premium, Rank Math and Simple 301 Redirects get their own import layout. Safe Redirect Manager imports a CSV only with WP-CLI, and Rank Math only in its PRO version. All in One SEO, SEOPress PRO and others get a plain source, target and code file.
* If there is none, turn on Built-in redirects in Settings › Hierarchy Guard. Old URLs then redirect to their pages' current URLs. A redirect runs only where WordPress would show "Page not found", so a live page at an old URL always wins. If another page later takes a renamed page's old URL, the old URLs of that page's subpages may stop redirecting.

Redirects use 301, or 302 while restoring a page from the Trash could still undo the move. Built-in redirects are off by default.

The Redirects tab in Settings › Hierarchy Guard lists the newest 1,000 redirects the plugin recorded, with where each one leads, its code and whether it is served. To find an older one, search for its full old URL. Administrators can point one at another page or URL, change its code or delete it. Redirects can't be added by hand there: that is a redirect plugin's job.

= Yoast SEO =

* Subpages moved by a trash or restore get their Yoast SEO indexables rebuilt, so their canonical URL, og:url and sitemap entry follow them.
* Yoast SEO Premium is detected as a redirect plugin, with a CSV in its import layout.
* Copies made with Yoast Duplicate Post leave out Hierarchy Guard's data, so a copy never takes over an old URL.

= WordPress VIP and large sites =

* Data is stored in post meta and options, plus one user setting for a dismissed notice. There are no custom tables.
* Large subtrees are handled in batches, so no single request has to process a whole subtree. Counts stop at 1,000 and show "1,000+".
* One request moves up to 200 subpages, or trashes or restores up to 25. The rest runs in background batches through WP-Cron, or Action Scheduler when it is installed, with a progress notice on the Pages list. Until it is done, the list of redirects is incomplete.
* On WordPress VIP, when a recorded redirect changes, its exact old URL is purged from VIP's edge cache, up to 50 URLs per request. URLs under it keep a cached redirect until it expires.

= Source code =

The source code is at https://github.com/HrithikDalal/kiln-hierarchy-guard. The files in build/ are compiled from src/ with @wordpress/scripts: run `npm install`, then `npm run build`.

== Installation ==

1. In Plugins › Add New Plugin, search for "Kiln Hierarchy Guard", then install and activate it.
2. Go to Settings › Hierarchy Guard to choose the post types and the trash option.
3. If the site has no redirect plugin, turn on Built-in redirects.

== Frequently Asked Questions ==

= Which post types does it cover? =

Pages and every other public hierarchical post type, unless you untick them in Settings. Its messages say "page" and "subpage" for every post type.

= Does it redirect old URLs on its own? =

Only when Built-in redirects is on, and only with a permalink structure other than Plain. It is off by default, so a site with a redirect plugin keeps using that plugin.

= What happens under plain permalinks? =

Hierarchy Guard records no URL changes, shows no URL warnings and serves no redirects.

= What if WP-Cron is disabled on my host? =

Large changes finish in the background. Run them with `wp kiln-hierarchy-guard process-jobs`. The Redirects tab's list of the newest records is rebuilt daily by WP-Cron. Rebuild it with `wp cron event run kiln_hierarchy_guard_rebuild_recent`.

= Does it work with ElasticPress? =

Moved subpages are updated directly in the database, so ElasticPress keeps their old URLs until its next sync. Developers can re-sync them from the `kiln_hierarchy_guard_children_reparented` action.

= Does it work with translation plugins? =

Yes, if the plugin puts the language in front of the path, such as `/de/about/`, or uses a domain per language. It is tested with Polylang. If pages in two languages had the same address apart from the language, only the newest of the old URLs redirects.

= Can developers change how it works? =

Yes. Filters and actions are listed in the README on GitHub.

= What happens when I delete the plugin? =

Deleting Hierarchy Guard from the Plugins screen removes its settings, the old URLs it recorded, its redirects and its background jobs, on every site of a network. Deactivating it keeps them.

== Screenshots ==

1. The Tree view of the Pages list, with one page's subpages open.
2. The Pages list filtered to one page's subpages, with the Hierarchy column.
3. The trash dialog for a page with subpages, with the other options shown.
4. The block editor's warning before a save changes subpage URLs, and the Hierarchy panel.
5. The Quick Edit warning before a slug change.
6. The notice after a trash, and the list of redirects it opens.
7. The Redirects tab in Settings › Hierarchy Guard.
8. The Settings tab.

== Changelog ==

= 1.0.1 =
* Clearer messages when you trash pages that have subpages, including the front page, posts page and privacy policy page.
* Clearer messages about redirects and Plain permalinks.
* Better screen reader texts in the editor and the Pages list.
* Fixed: with more than 50 pages selected, some subpages were not checked before trashing.
* Fixed: a redirect target with a space in its domain was accepted.
* Fixed: after trashing several pages, the notice could count subpages that were trashed with them.
* Fixed: some messages said that the front page’s URL would change.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.0.1 =
Clearer messages and fixes.

= 1.0.0 =
Initial release.
