=== Kiln Hierarchy Guard – Page Tree and Subpage Redirects ===
Contributors: hrithikd
Tags: page tree, child pages, subpages, redirects, permalinks
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 8.0
Stable tag: 1.2.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

See your page tree, get a warning before a change breaks child page URLs, and redirect the old URLs automatically if you want.

== Description ==

Rename a parent page, move it or put it in the Trash, and the URLs of all its child pages change too. WordPress doesn't warn you. Old links and search results can then end at "Page not found".

Hierarchy Guard tells you before you save how many subpages (child pages) get a new URL. Afterwards it lists the redirects to add, or redirects the old URLs for you. It also shows your pages as a tree in the Pages list.

It is for editors and site owners who manage many nested pages, such as documentation, locations or company sections.

= Warnings before a change =

* Changing the slug or parent of a page with subpages shows a warning before you save, in the block editor, Quick Edit and Bulk Edit. The classic editor asks you to confirm.
* Trashing a page with subpages from the Pages list opens a dialog. You choose whether the subpages move up one level, go to the Trash too, or stay where they are.
* In the block editor, a line above "Move to trash" says what will happen to the subpages.

= Choose what it does =

In Settings › Hierarchy Guard, choose one of three options. You can switch at any time.

* **Only warn.** You see a warning, and WordPress does the rest. Old URLs aren't recorded.
* **Warn and list the redirects to add.** This is the default. After each URL change, you get a list of the old and new URLs, with a CSV download, to add in your redirect plugin.
* **Warn and redirect automatically.** Old URLs redirect to their pages' current URLs. You don't need a redirect plugin.

= See the hierarchy =

* A Tree view in the Pages list shows the top-level pages, and opens the subpages of each one below it.
* A Hierarchy column shows each page's parent and number of subpages. Click the number to list all pages below it.
* In the block editor, a Hierarchy panel shows the page's subpages and the pages above it. The classic editor gets the same as a box.

= Works with your redirect plugin =

Redirection, Safe Redirect Manager, Yoast SEO Premium, Rank Math, Simple 301 Redirects and 301 Redirects get a CSV in their own import layout. All in One SEO, SEOPress PRO and others get a plain source, target and code file.

= Why it exists =

It started with a deleted parent page and a late night spent putting its subpages back. The story, and more about how it works, is on [the Kiln Hierarchy Guard page at hrithikdalal.com](https://hrithikdalal.com/kiln/hierarchy-guard/).

= Source code =

The source code is [on GitHub](https://github.com/HrithikDalal/kiln-hierarchy-guard). The files in build/ are compiled from src/ with @wordpress/scripts: run `npm install`, then `npm run build`.

== Installation ==

1. In Plugins › Add New Plugin, search for "Kiln Hierarchy Guard", then install and activate it.
2. Go to Settings › Hierarchy Guard to choose what happens when a change affects subpages.
3. If the site has no redirect plugin, choose "Warn and redirect automatically".

== Frequently Asked Questions ==

= I already use a redirect plugin. Do I need this? =

Check what your plugin does when you rename a parent page. Some redirect only that page, not the pages below it. Hierarchy Guard covers the subpages too. "Warn and redirect automatically" also works next to a redirect plugin: the redirects in your plugin run first, and Hierarchy Guard redirects only old URLs that no page uses now. If you undo a change, delete the redirects you added in your plugin for it.

= Does it redirect old URLs on its own? =

Only when "Warn and redirect automatically" is selected, and only with a permalink structure other than Plain. By default, it only lists the redirects, so a site with a redirect plugin keeps using that plugin.

= How do I add the redirects to my redirect plugin? =

After a change, "View redirects" in the notice lists each old URL with its new one, up to 1,000, with a CSV to import. In the classic editor, the notice offers only the CSV. The list is kept for 30 minutes or until your next change. After that, administrators can download all recorded redirects, up to 50,000, on the Redirects tab in Settings › Hierarchy Guard.

Safe Redirect Manager imports a CSV only with WP-CLI, and Rank Math only in its PRO version.

= What if I undo a change after adding its redirects to my redirect plugin? =

Delete those redirects first. When a page is back at its earlier URL, a redirect from that URL leads visitors away from it, or in a loop. With "Warn and redirect automatically", Hierarchy Guard takes care of its own redirects. Those in your redirect plugin are still yours to delete.

= How do the automatic redirects work? =

A redirect runs only where WordPress would show "Page not found", so a live page at an old URL always wins. If another page later takes a renamed page's old URL, the old URLs of that page's subpages may stop redirecting. Redirects use 301, or 302 while restoring a page from the Trash could still undo the move. If you choose another option later, the redirects stop. They work again when you switch back.

The Redirects tab lists the newest 1,000. To find an older one, search for its full old URL. Administrators can point one at another page or URL, change its code or delete it. Redirects can't be added by hand there.

= What happens to the subpages when I trash a page? =

With "Only warn", they stay under it, as WordPress does it, at URLs that contain `__trashed`. Otherwise, one of three options applies:

* Move subpages up one level. This is the default.
* Trash subpages too. Restoring their parent restores them with their original status. The front page, posts page and privacy policy page stay out of the Trash. If a page has more than 1,000 subpages, they move up instead.
* Leave subpages where they are. Their URLs contain `__trashed` until you move them or restore the page, and their old URLs aren't recorded.

Where no dialog can ask, for example in the editor, the REST API or WP-CLI, the option chosen in Settings applies. Restoring the page moves its subpages back. Subpages the user can't change stay where they are, and the notice says so. Deleting a page permanently shows no warning: WordPress then moves its subpages up one level.

= What does "Only warn" leave out? =

It doesn't record old URLs, list or send redirects, or move subpages. The trash option, and any code on the site that sets it, has no effect: subpages of a trashed page stay where they are, and their URLs contain `__trashed` until you move them or restore the page. Redirects recorded earlier are kept, and administrators can still download them.

= Which post types does it cover? =

Pages and every other public hierarchical post type, unless you untick them in Settings. Its messages say "page" and "subpage" for every post type.

= Why are some pages missing in the Tree view? =

If a page's parent is missing or in the Trash, the tree can't show it. A line above the tree links to these pages. The tree works with the arrow keys and without JavaScript, and opens 50 subpages at a time.

= Does it notice pages moved with other tools? =

Yes. Old URLs are recorded when a tool saves pages the way WordPress does, as WP-CLI and the REST API do. There is no warning before the change. The Nested Pages plugin writes its moves directly to the database, and Hierarchy Guard records those too. It can't see other changes that are written directly to the database. With "Only warn", nothing is recorded.

= Does it work with Yoast SEO? =

Yes. Subpages moved by a trash or restore get their Yoast SEO data rebuilt, so their canonical URL, og:url and sitemap entry follow them. Copies made with Yoast Duplicate Post leave out Hierarchy Guard's data, so a copy never takes over an old URL.

= Does it work with translation plugins? =

Yes, if the plugin puts the language in front of the path, such as `/de/about/`, or uses a domain per language. It is tested with Polylang. If pages in two languages had the same address apart from the language, only the newest of the old URLs redirects. Polylang's "Page parent" synchronization is an exception: it writes to the database directly, so Hierarchy Guard doesn't see the translated pages move.

= Does it work with ElasticPress? =

Moved subpages are updated directly in the database, so ElasticPress keeps their old URLs until its next sync. Developers can re-sync them from the `kiln_hierarchy_guard_children_reparented` action.

= Does it work on large sites and WordPress VIP? =

Yes. Data is stored in post meta and options, plus one user setting for a dismissed notice. There are no custom tables. Counts stop at 1,000 and show "1,000+". One request moves up to 200 subpages, or trashes or restores up to 25. The rest runs in the background through WP-Cron, or Action Scheduler when it is installed, with a progress notice on the Pages list. Until it is done, the list of redirects is incomplete.

On a site with more than 2,000 published pages, the list of a page's subpages has no Parent field in Quick Edit and Bulk Edit, because WordPress would load every published page for it.

On WordPress VIP, when a recorded redirect changes, its exact old URL is purged from VIP's edge cache, up to 50 URLs per request. URLs under it keep a cached redirect until it expires.

= What if WP-Cron is disabled on my host? =

Large changes finish in the background. Run them with `wp kiln-hierarchy-guard process-jobs`. The Redirects tab's list of the newest records is rebuilt daily by WP-Cron. Rebuild it with `wp cron event run kiln_hierarchy_guard_rebuild_recent`.

= What happens with Plain permalinks? =

Renaming or moving a page doesn't change its URL then. Hierarchy Guard records no URL changes, shows no URL warnings and doesn't redirect.

= Can developers change how it works? =

Yes. Filters and actions are listed in the README on GitHub.

= What happens when I delete the plugin? =

Deleting Hierarchy Guard from the Plugins screen removes its settings, the old URLs it recorded, its redirects and its background jobs, on every site of a network. Deactivating it keeps them.

== Screenshots ==

1. Before you save: Quick Edit warns that a new slug changes the URLs of the page and its subpages.
2. After a change: the list of old and new URLs, with the CSV download.
3. The trash dialog for a page with subpages, with the other options shown.
4. The Tree view of the Pages list, with one page's subpages open.
5. The block editor's warning, the line above "Move to trash", and the Hierarchy panel.
6. The Settings tab, with the three options for a change that affects subpages.
7. The Redirects tab in Settings › Hierarchy Guard, with the CSV download.

== Changelog ==

= 1.2.0 =
* New: 301 Redirects is recognised as a redirect plugin and gets a CSV in its import layout.
* New: when a page is back at an earlier URL, the notice reminds you to delete the redirects you added from it.
* New: the Pages list tells you once when another plugin, such as Simple Page Ordering, changed URLs.
* The line above "Move to trash" says when the URLs of the subpages change.
* Quick Edit shows its notice in the row you saved.
* The buttons of the redirects window stay in view in long lists.
* Opened Tree rows use WordPress's own translation.
* Fixed: old URLs of subpages could be lost when a page and its subpages were renamed or moved in turn.
* Fixed: restoring several trashed pages could put subpages under the wrong parent.
* Fixed: the redirects window left out the subfolder on sites in a subfolder.
* Fixed: a redirect from a page to its own URL could be listed.
* Fixed: next to the Redirection plugin, browsers could store an automatic redirect and loop after a change was undone.
* Fixed: an automatic redirect could override a "410 Gone" rule of Redirection or Rank Math.

= 1.1.0 =
* New: choose between "Only warn", "Warn and list the redirects to add" and "Warn and redirect automatically". This replaces the Built-in redirects checkbox. Your site keeps working as before.
* New: administrators can download all redirects as a CSV on the Redirects tab.
* New: in the block editor, a line above "Move to trash" says what will happen to the subpages.
* New: a line above the Tree view links to pages whose parent is missing or in the Trash.
* Clearer settings and messages, with example URLs for the trash options.
* Fixed: changing the slug or parent of a private, draft, pending or scheduled page didn't warn about its published subpages or record their old URLs.
* Fixed: old URLs were not recorded when pages were moved in the Nested Pages plugin.
* Fixed: "View subpages" could run out of memory on very large sites.
* Fixed: some messages mentioned URLs that don't change.
* If you go back to 1.0.1, "Only warn" turns into the default option.

= 1.0.1 =
* Clearer messages when you trash pages that have subpages, including the front page, posts page and privacy policy page.
* Clearer messages about redirects and Plain permalinks.
* Better screen reader texts in the editor and the Pages list.
* Fixed: with more than 50 pages selected, some subpages were not checked before trashing.
* Fixed: a redirect target with a space in its domain was accepted.
* Fixed: after trashing several pages, the notice could count subpages that were trashed with them.
* Fixed: some messages said that the front page's URL would change.

= 1.0.0 =
* Initial release.

== Upgrade Notice ==

= 1.2.0 =
Keeps more old URLs of subpages, recognises the 301 Redirects plugin, and reminds you to delete redirects when a page is back at an earlier URL.

= 1.1.0 =
Choose whether Hierarchy Guard only warns, lists the redirects to add, or redirects automatically. Your site keeps working as before. New: download all redirects as a CSV. If you go back to 1.0.1, "Only warn" turns into the default option.

= 1.0.1 =
Clearer messages and fixes.

= 1.0.0 =
Initial release.
