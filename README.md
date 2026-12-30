<p align="center"><img src="docs/brand/banner.png" width="880" alt="Hierarchy Guard, by Kiln: protects subpage URLs when pages move"></p>

# Kiln Hierarchy Guard

<sub>Made by <a href="https://hrithikdalal.com/kiln/">Kiln</a></sub>

**A WordPress plugin that protects subpage URLs when pages move.** It shows page hierarchy in wp-admin, warns before a change breaks subpage URLs, and lists or redirects the old URLs.

A page's URL is built from its parent pages. Rename a parent, move it under another page or trash it, and the URL of every subpage below it changes. WordPress keeps old slugs for posts, but not for pages or other hierarchical post types, so the old URLs show "Page not found" or lead to a page that WordPress guesses.

Hierarchy Guard shows the structure of your pages in wp-admin and warns before a change gives subpages new URLs. It can also list the redirects to add, or redirect the old URLs itself. It is for editors and site owners who manage many nested pages, such as documentation, locations or company sections.

<p align="center"><img src=".wordpress-org/screenshot-3.png" width="760" alt="The trash dialog for a page with 11 subpages: move them up, trash them too or leave them where they are, with example URLs"></p>

<p align="center"><sub>Screenshots show a demo site on WordPress 7.2.</sub></p>

## Features

### See the hierarchy

- A Hierarchy column on the Pages list shows each page's parent and how many subpages are directly under it. The number, and the "View subpages" row action, filter the list to all pages below it.
- A Tree view, next to All and Published in the list's views, shows the top-level pages. Each page's subpages open below it on demand, 50 at a time. It works with the arrow keys and without JavaScript. If a page's parent is missing or in the Trash, the tree can't show it, so a line above the tree links to these pages.
- In the block editor, a Hierarchy panel shows the page's subpages, and its parent pages when it has more than one level above it, and says what trashing the page does to them. The classic editor gets the same as a box.

<p align="center"><img src=".wordpress-org/screenshot-4.png" width="760" alt="The Tree view of the Pages list, with the subpages of Our Company open"></p>

### Choose what it does

In Settings › Hierarchy Guard, choose what happens when a change affects subpages:

- **Only warn.** You see a warning, and WordPress does the rest. Subpages of a trashed page stay where they are. Old URLs aren't recorded, so Hierarchy Guard can't list or redirect them later.
- **Warn and list the redirects to add.** This is the default. You choose what happens to the subpages of a trashed page. After each URL change, you get a list of the old and new URLs, with a CSV download, to add in your redirect plugin.
- **Warn and redirect automatically.** You choose what happens to the subpages of a trashed page. Hierarchy Guard redirects old URLs to the new ones, so you don't need a redirect plugin.

You can switch at any time. Recorded URLs are kept, and redirect again if you switch back to "Warn and redirect automatically".

### Warnings before a change

- Changing the slug or parent of a page with subpages shows a warning before you save, in the block editor, Quick Edit and Bulk Edit. The classic editor asks you to confirm.
- Trashing a page with subpages from the Pages list, from its row or in bulk, opens a dialog. It says what will happen to the subpages and, unless "Only warn" is selected, lets you choose another option.
- In the block editor, a line above "Move to trash" says what will happen to the subpages, and when their URLs change.

Changes made with other tools, such as WP-CLI, the REST API or another plugin, show no warning. Deleting a page permanently shows none either: WordPress then moves its subpages up one level.

<p align="center"><img src=".wordpress-org/screenshot-5.png" width="760" alt="The block editor: a warning that saving changes the URLs of the page and its 11 subpages, above the Hierarchy panel"></p>

### Trashing a page with subpages

On its own, WordPress trashes the page and leaves its subpages under it, at URLs that contain `__trashed`. With "Only warn", Hierarchy Guard leaves it that way. Otherwise, it applies one of three options:

- Move subpages up one level. This is the default.
- Trash subpages too. Restoring their parent restores them with their original status. The front page, posts page and privacy policy page stay out of the Trash. If a page has more than 1,000 subpages, they move up instead.
- Leave subpages where they are. Their URLs contain `__trashed` until you move them or restore the page, and their old URLs aren't recorded.

Where no dialog can ask, for example in the editor, the REST API or WP-CLI, the option chosen in Settings applies. Restoring the page, by Undo, Restore or a status change, moves its subpages back. Subpages the user can't change stay where they are, and the notice says so.

### Old URLs and redirects

Unless "Only warn" is selected, old URLs are recorded when a page is renamed or moved, and when trashing a page moves its subpages. This needs a permalink structure other than Plain. After a change in the editor or the Pages list, a notice says how many old URLs are affected.

With "Warn and list the redirects to add", "View redirects" in that notice lists each old URL with its new one, up to 1,000, with a CSV download. In the classic editor, the notice offers only the CSV. The list is kept for 30 minutes or until your next change. After that, administrators can download a CSV on the Redirects tab.

<p align="center"><img src=".wordpress-org/screenshot-2.png" width="760" alt="The Redirects needed window after a slug change, with each old URL, its new URL and a CSV download"></p>

Hierarchy Guard is not a redirect plugin. Redirects are a small add-on for sites that need them:

- If you use a redirect plugin, keep "Warn and list the redirects to add". The notice asks you to add the redirects there and offers a CSV to import. Redirection, Safe Redirect Manager, Yoast SEO Premium, Rank Math, Simple 301 Redirects and 301 Redirects get their own import layout. Safe Redirect Manager imports a CSV only with WP-CLI, and Rank Math only in its PRO version. All in One SEO, SEOPress PRO and others get a plain source, target and code file.
- If you don't, choose "Warn and redirect automatically". Old URLs then redirect to their pages' current URLs. A redirect runs only where WordPress would show "Page not found", so a live page at an old URL always wins. If another page later takes a renamed page's old URL, the old URLs of that page's subpages may stop redirecting.

"Warn and redirect automatically" also works next to a redirect plugin: the redirects in that plugin run first, and Hierarchy Guard redirects only old URLs that no page uses now.

If you undo a change, delete the redirects you added for it in your redirect plugin. A redirect from a URL that a page uses again leads visitors away from the page, or in a loop. With "Warn and list the redirects to add", the notice reminds you when a page is back at an earlier URL.

Redirects use 301, or 302 while restoring a page from the Trash could still undo the move. If you choose another option later, the redirects stop.

The Redirects tab in Settings › Hierarchy Guard lists the newest 1,000 redirects the plugin recorded, with where each one leads, its code and its status. To find an older one, search for its full old URL. Administrators can point one at another page or URL, change its code or delete it. Redirects can't be added by hand there: that is a redirect plugin's job.

Administrators can also download all recorded redirects there as a CSV, at any time. The file has one line for each old URL, including the URLs of subpages, up to 50,000. It leaves out redirects that aren't needed or can't work right now.

<p align="center"><img src=".wordpress-org/screenshot-7.png" width="760" alt="The Redirects tab: a button to download a CSV, and a list with each old URL, where it leads, its code and its status"></p>

### Yoast SEO

- Subpages moved by a trash or restore get their Yoast SEO indexables rebuilt, so their canonical URL, og:url and sitemap entry follow them.
- Yoast SEO Premium is detected as a redirect plugin, with a CSV in its import layout.
- Copies made with Yoast Duplicate Post leave out Hierarchy Guard's data, so a copy never takes over an old URL.

### WordPress VIP and large sites

- Data is stored in post meta and options, plus one user setting for a dismissed notice. There are no custom tables.
- Large subtrees are handled in batches, so no single request has to process a whole subtree. Counts stop at 1,000 and show "1,000+".
- On a site with more than 2,000 published pages, the list of a page's subpages has no Parent field in Quick Edit and Bulk Edit, because WordPress would load every published page for it.
- One request moves up to 200 subpages, or trashes or restores up to 25. The rest runs in background batches through WP-Cron, or Action Scheduler when it is installed, with a progress notice on the Pages list. Until it is done, the list of redirects is incomplete.
- On WordPress VIP, when a recorded redirect changes, its exact old URL is purged from VIP's edge cache, up to 50 URLs per request. URLs under it keep a cached redirect until it expires.

### Without WP-Cron

Large changes finish in the background. Where WP-Cron is disabled or only runs on traffic, run queued jobs with:

```bash
wp kiln-hierarchy-guard process-jobs
```

This also updates the Yoast SEO data that is waiting for WP-Cron.

The Redirects tab's list of the newest records is rebuilt daily by WP-Cron. Rebuild it with:

```bash
wp cron event run kiln_hierarchy_guard_rebuild_recent
```

### Plain permalinks

Renaming or moving a page doesn't change its URL then. Hierarchy Guard records no URL changes, shows no URL warnings and doesn't redirect.

### Pages moved with other tools

Old URLs are recorded when a tool saves pages the way WordPress does, as WP-CLI and the REST API do. There is no warning before the change. The Nested Pages plugin writes its moves directly to the database, and Hierarchy Guard records those too. It can't see other changes that are written directly to the database. With "Only warn", nothing is recorded.

With "Warn and list the redirects to add", the Pages list shows a notice once when another plugin, such as Simple Page Ordering, changed URLs.

### Translation plugins

Old URLs redirect if the translation plugin puts the language in front of the path, such as `/de/about/`, or uses a domain per language. This is tested with Polylang. If pages in two languages had the same address apart from the language, only the newest of the old URLs redirects. Polylang's "Page parent" synchronization writes to the database directly, so Hierarchy Guard doesn't see the translated pages move.

### ElasticPress

Moved subpages are updated directly in the database, so ElasticPress keeps their old URLs until its next sync. Re-sync them from the `kiln_hierarchy_guard_children_reparented` action.

## What you need

- WordPress 6.6 or later. Tested up to WordPress 7.2.
- PHP 8.0 or later.
- A permalink structure other than Plain, for URL warnings and redirects.

## Install

### Option 1: From WordPress.org

In your WordPress dashboard, go to **Plugins › Add New Plugin**, search for "Kiln Hierarchy Guard", then install and activate it. You can also download it from the [WordPress.org plugin directory](https://wordpress.org/plugins/kiln-hierarchy-guard/).

### Option 2: Build it yourself

In your site's `wp-content/plugins` folder, with a Node.js version listed under [Development](#development):

```bash
git clone https://github.com/HrithikDalal/kiln-hierarchy-guard.git
cd kiln-hierarchy-guard
npm install
npm run build
```

Then activate **Kiln Hierarchy Guard** on the Plugins screen.

### First steps

1. Go to **Settings › Hierarchy Guard** to choose what happens when a change affects subpages.
2. If the site has no redirect plugin, choose **Warn and redirect automatically**.

<p align="center"><img src=".wordpress-org/screenshot-6.png" width="760" alt="The Settings tab: what happens when a change affects subpages, trashing a page with subpages, and post types"></p>

## Going back to version 1.0.1

Version 1.0.1 doesn't know "Only warn" and uses its default instead: old URLs are recorded, and the trash option applies again, so subpages move up unless you chose another option. The other two options keep working, as Built-in redirects off and on.

## Removing it

Deactivating the plugin keeps its data. Deleting it from the Plugins screen removes its settings, the old URLs it recorded, its redirects and its background jobs, on every site of a network.

## Report an issue

If something looks wrong, [open an issue](https://github.com/HrithikDalal/kiln-hierarchy-guard/issues/new). Include:

- what you did, what you expected, and what happened instead;
- your WordPress and PHP versions, and any redirect, SEO or translation plugins you use;
- a screenshot, if it helps.

## Hooks

Filters:

| Hook | Arguments | Use |
| --- | --- | --- |
| `kiln_hierarchy_guard_post_types` | `string[] $types` | Change the supported post types. |
| `kiln_hierarchy_guard_default_trash_policy` | `string $policy` | Override the trash option from Settings for the whole site: `reparent`, `trash_children` or `keep`. No effect with "Only warn". |
| `kiln_hierarchy_guard_trash_policy` | `string $policy, WP_Post $post` | Choose the trash option for one page. No effect with "Only warn". |
| `kiln_hierarchy_guard_batch_threshold` | `int $threshold` | Subpages one request moves directly. Default 200. |
| `kiln_hierarchy_guard_core_call_threshold` | `int $threshold` | Subpages one request trashes or restores through core. Default 25. |
| `kiln_hierarchy_guard_count_cap` | `int $cap` | Where counts, subtree lists and redirect lists stop, and the most subpages "Trash subpages too" accepts. Default 1,000. |
| `kiln_hierarchy_guard_redirect_providers` | `array $providers` | Add or remove detected redirect plugins. |
| `kiln_hierarchy_guard_redirect_url` | `string $url, ?WP_Post $post, string $path` | Change the target of a redirect that Hierarchy Guard sends. CSV files don't use it. `$post` is null for a URL target. A host other than the saved one must be allowed with `allowed_redirect_hosts`. |
| `kiln_hierarchy_guard_redirect_status` | `int $status, ?WP_Post $post, string $path` | Change a redirect's status code to 301, 302, 307 or 308. CSV files use it too, with 301 for 308 and 302 for 307. |
| `kiln_hierarchy_guard_should_record` | `bool $record, WP_Post $post, string $old_path` | Skip recording an old URL. "Only warn" records none. |
| `kiln_hierarchy_guard_max_segments` | `int $segments` | The deepest URL path that Hierarchy Guard redirects. Default 20. |

Actions:

| Hook | Arguments | Use |
| --- | --- | --- |
| `kiln_hierarchy_guard_children_reparented` | `int[] $ids, int $from, int $to` | Subpages moved directly in the database, on a trash and again on a restore. |
| `kiln_hierarchy_guard_job_finished` | `array $job` | A background job finished. |

`KilnHierarchyGuard\Plugin::instance()->get( $class_name )` returns the plugin's object of a class as it was hooked in, so an integration can unhook one part, such as the redirects. Run it on `init`, when the plugin is loaded:

```php
use KilnHierarchyGuard\Plugin;
use KilnHierarchyGuard\Redirects\Server;

add_action(
	'init',
	static function (): void {
		remove_action( 'template_redirect', [ Plugin::instance()->get( Server::class ), 'maybe_redirect' ], Server::PRIORITY );
	}
);
```

## Development

Requirements:

- Docker, for wp-env.
- Node.js 22.22.2 or later in the 22 line, 24.15.0 or later in the 24 line, or 26 and later.
- Composer and PHP 8.0 or later.

Set up and build:

```bash
npm install
composer install
npm run build              # compile src/ into build/; npm start watches
```

Run WordPress locally with wp-env:

```bash
npm run env:start          # WordPress at http://localhost:8888 (admin / password)
npm run env:stop
npm run env:destroy        # remove the containers and their data
```

Test and lint:

```bash
npm run test:php           # PHPUnit inside the wp-env tests container
npm run test:php:multisite # the same suite on a multisite network
npm run test:js            # JavaScript unit tests
composer lint              # PHPCS
composer lint:strict       # nonces, input, escaping, SQL and redirects in the shipped PHP, ignore comments not counted
npm run lint:js
npm run lint:style
```

`build/` is not committed. The files in it are compiled from `src/` with `@wordpress/scripts`, and release zips include them.

The banner is drawn from [docs/brand/banner.html](docs/brand/banner.html): open it in a browser and save a 1280 × 640 screenshot of the banner as `docs/brand/banner.png`. The screenshots are the ones for the WordPress.org page, in `.wordpress-org/`.

## Made by Kiln

<a href="https://hrithikdalal.com/kiln/"><img src="docs/brand/kiln-badge.svg" height="56" alt="Kiln"></a>

Hierarchy Guard is made by [Kiln](https://hrithikdalal.com/kiln/), Hrithik's personal brand for things made with AI in spare time. Each Kiln tool is small and started with something that was annoying enough to fix. They're all free, and the code is on GitHub. Hierarchy Guard also has a page on [Kiln's site](https://hrithikdalal.com/kiln/hierarchy-guard/).

## License

Hierarchy Guard is released under the [GPLv2 or later](https://www.gnu.org/licenses/gpl-2.0.html). You can use, change and share it freely.
