# Tinta — Technical Architecture

> Last reviewed 2026-12-14.

## 1. Topology

- One site = one workspace. No multi-workspace logic inside a site.

**Multisite rules:**
- Per-user data is per site: `get_user_option()` / `update_user_option()` (blog-prefixed keys). Never plain user meta for workspace state — user meta is network-wide.
- Roles and capabilities are per site.
- No network-wide options. Network activation sets up every site, including sites created later (`wp_initialize_site`).
- Site admins don't have `unfiltered_html` on multisite. Everything Tinta's blocks save must survive kses, and block comments must stay small (kses strips block comments over ~1 MB for these users).
- Object-cache groups are per site (core prefixes non-global groups with the blog ID).

## 2. Editor host — Tinta's own screen (decided 2026-11-03)

The workspace is one admin screen, `admin.php?page=tinta&doc=ID`. Tinta's React shell mounts the block editor with public `@wordpress/editor` and `@wordpress/block-editor` components and swaps pages in place. The target look is [`prototype/workspace.html`](prototype/workspace.html).

**Why.** The editor spike (branch `spike/editor-host`, `spike/SPIKE.md`) compared this with core's post editor reshaped. Switching pages took 16–46 ms here and 650–850 ms there (a full reload of ~12.5 MB of JS), which slow servers or computers would push to 2–3 s. The workspace has to feel like an app, so speed wins. The price: core's Notes and visual-revisions UI live only inside core's private `Editor` component, so Tinta builds those UIs itself on core's data.

**Screen setup (PHP).** On `load-{$hook}`: `get_current_screen()->is_block_editor( true )`, `wp_set_up_cross_origin_isolation()` (turns on 7.1's in-browser image processing), and the theme's styles are left out of the editor (`wp_theme_json_data_theme` and `_user` drop `styles`, `remove_editor_styles()`, no Additional CSS): the canvas gets core's `defaultEditorStyles`, core's block styles (`wp-block-library-theme`, on `enqueue_block_assets`) and the theme's presets, so a dark theme doesn't darken every page. On enqueue: `block_editor_rest_api_preload()`, `get_block_editor_settings()`, `do_action( 'enqueue_block_editor_assets' )`, Heartbeat and media. The root element needs the `block-editor` class: core CSS hides other divs on block-editor screens.

**Editor (JS).** One `EditorProvider` per page, remounted on switch (`key` = page ID), with `BlockCanvas` + `PostTitle` + `BlockList`, `BlockInspector`, the public `Inserter`, undo/redo, `PostSavedState`, `AutosaveMonitor`, `UnsavedChangesWarning`, editor keyboard shortcuts, notices and snackbars. `EditorProvider` uses its own data registry, so editor state isn't in the global `wp.data` stores. No private or `__experimental*` APIs.

**What Tinta builds because core's UI is private:**
- **Notes.** Tinta's panel on core's data, written exactly as core's own Notes UI writes it: comments with `type: note` (status `hold`; replies via `parent`), threads linked to blocks through `metadata.noteId` (an array), resolve/reopen as core does (thread `approved`/`hold` plus a child note with `_wp_note_status`), mentions as `<span class="wp-note-mention user-N">` chips (core emails mentioned people). Core's UI and Tinta's read each other's notes. "Add note" sits in every block's toolbar (`editor.BlockEdit` filter); the panel shares the right side with block settings. People to mention come from `tinta/v1/people` (core's user list shows non-admins only authors of published posts). Core's comments route also wants `edit_posts` to list notes by type and status; `Tinta\Docs\Notes_Access` grants it for that one request, on pages the user can edit. Notes on selected text come after the MVP.
- **Locks per page.** Core's `PostLockedModal` reads the lock from editor settings, which PHP computes for the first page only. A small route takes and reports the lock for each page Tinta opens (in parallel with loading the page), and Tinta releases the lock of the page it leaves. The dialog mounts after the editor stored the lock, since it reads it once. A 403 from the route means the user can't edit: they get a reader (`content.rendered`, view context) instead of the editor. A read-only view for the second editor comes after the MVP.
- **Page layout in the canvas.** Content width and spacing through editor styles (core's layout wrappers are private).

**Postponed:** History (core still saves revisions), Tinta Dark (core's editor UI doesn't follow a dark scheme), List View (only `__experimentalListView`).

## 3. Backend (PHP)

### Stack
- PHP 8.2+, WordPress 7.1+.
- Composer with **`classmap`** autoload (WPCS file names, `class-*.php`, don't fit PSR-4). No runtime dependencies yet; the zip ships the `vendor/` autoloader from `composer install --no-dev --optimize-autoloader`. `config.platform.php` pinned to 8.2.
- Modern PHP where WPCS allows it: typed properties, enums, readonly, `match`, first-class callables. Braces always; no alternative syntax.
- Naming per the WordPress handbook: namespace `Tinta\…` (parts in Capitalized_Words), classes like `Tree_Controller`, files like `class-tree-controller.php`, functions/methods/variables in `snake_case`, hooks `tinta_*`.

### Modules

| Class | File | Job |
|---|---|---|
| `Tinta\Plugin` | `includes/class-plugin.php` | Bootstrap; wires hooks on `plugins_loaded` |
| `Tinta\Setup\Setup_Redirect` | `includes/setup/class-setup-redirect.php` | After activation, sends the administrator who did it to the workspace, where the setup wizard opens (once; not for bulk or network activation, WP-CLI, or when setup is done) |
| `Tinta\Setup\Installer`, `Uninstaller` | `includes/setup/` | Roles and caps per site (on activation, new network sites and upgrades); a site's first install starts workspace mode off when the site already publishes content; creates and fills the search and values tables; on delete, removes roles, caps, settings, the search and values tables and people's preferences on every site — pages and their values stay. Upgrades and deletion also drop the whole-tree cache versions before 0.4 kept (`tinta_tree`) |
| `Tinta\Setup\Wizard` | `includes/setup/class-wizard.php` | Wizard state, sample content |
| `Tinta\Docs\Post_Type` | `includes/docs/class-post-type.php` | CPT, `_tinta_icon` meta, depth check, revisions cap |
| `Tinta\Docs\Pages` | `includes/docs/class-pages.php` | Creates and changes pages and rows' values outside the editor (imports, abilities), with the workspace's rules: private, last among siblings, depth, locks, values checked before anything is saved; keeps the versions before and after in revisions |
| `Tinta\Docs\Finder` | `includes/docs/class-finder.php` | Finds pages by text, by the page they're in, by when they changed and, in a database, by their values: through the search index when it can answer, with `LIKE` otherwise and whenever values are involved |
| `Tinta\Search\Search_Index` | `includes/search/class-search-index.php` | The full-text search table: filled in batches, kept up to date on save, trash and delete, searched in boolean mode |
| `Tinta\Databases\Schema` | `includes/databases/class-schema.php` | A database's properties (`_tinta_database`): eight types, ids that never change, keys for the values table, options with ids, colors and status groups; checks and saves them, on core REST saves too |
| `Tinta\Databases\Values` | `includes/databases/class-values.php` | A row's values (`_tinta_values`): checked against its database's properties on core REST saves and kept in one form per type; read by each property's current type, so changing a type rewrites nothing. A value sent back as it reads now isn't checked again: the editor saves a page's whole meta |
| `Tinta\Databases\Plain_Text` | `includes/databases/class-plain-text.php` | Names of properties, options and views, and text values, kept as typed: they aren't HTML, so nothing is stripped, and whatever shows them escapes them |
| `Tinta\Databases\Values_Index` | `includes/databases/class-values-index.php` | The values table: one row per value, kept up to date on value and property changes, saves, moves, trash and delete; filled in batches |
| `Tinta\Databases\Row_Order` | `includes/databases/class-row-order.php` | `tinta_sort` on `wp/v2/tinta-docs`: a database's rows sorted by a property, read from the values table |
| `Tinta\Databases\Row_Filter` | `includes/databases/class-row-filter.php` | `tinta_filter` on `wp/v2/tinta-docs`, and the same conditions for abilities: a database's rows found by their values, through the values table. `me` is whoever asks |
| `Tinta\Databases\Relative_Date` | `includes/databases/class-relative-date.php` | Dates that move with the calendar, for filters: today, this week, last month and so on, in the site's timezone and from the day its weeks start on |
| `Tinta\Databases\Views` | `includes/databases/class-views.php` | A database's saved views (`_tinta_views`): checks and saves them on core REST saves, only the ones sent |
| `Tinta\Docs\Page_Pulse` | `includes/docs/class-page-pulse.php` | When the open page last changed, over Heartbeat |
| `Tinta\Docs\Private_Status` | `includes/docs/class-private-status.php` | Every page `private`; no "Private:" title prefix; trash restores to `private` |
| `Tinta\Docs\Subtree_Trash` | `includes/docs/class-subtree-trash.php` | Cascade trash (`_tinta_trashed_with`), restore and delete, in steps for big subtrees; only admins delete for good |
| `Tinta\Rest\Restore_Controller` | `includes/rest/class-restore-controller.php` | `POST tinta/v1/docs/{id}/restore` |
| `Tinta\Docs\Last_Editor` | `includes/docs/class-last-editor.php` | Records `_edit_last` on title, content or icon changes (core sets it only on classic screens); `last_editor` REST field |
| `Tinta\Docs\Revisions` | `includes/docs/class-revisions.php` | Revision snapshots (one per author per 10 min), 10 kept; `snapshot()` saves one at once |
| `Tinta\Docs\Tree` | `includes/docs/class-tree.php` | Reads the tree straight from `post_parent`: levels, branches, subtrees, ancestors, title search with `LIKE`, and which pages are databases; the tree generation |
| `Tinta\Roles\Roles` | `includes/roles/class-roles.php` | Member and Viewer roles, caps; their names in the site's language wherever WordPress shows role names |
| `Tinta\Roles\People` | `includes/roles/class-people.php` | Who can edit pages, by name: for mentions, people properties and abilities |
| `Tinta\Workspace\Screen` | `includes/workspace/class-screen.php` | Workspace screen: block-editor setup, preloads, assets (§2); page edit/preview links and core's page screens lead to it; `tinta-fullscreen` body class for people in fullscreen mode |
| `Tinta\Workspace\Settings` | `includes/workspace/class-settings.php` | `tinta_settings` (workspace mode, revisions, setup done, pages pinned for everyone) and core's `default_role` in `wp/v2/settings` |
| `Tinta\Workspace\Public_Content` | `includes/workspace/class-public-content.php` | Counts what the site publishes (public post types, without WordPress's sample post and page while unedited): whether workspace mode starts on, and the warning beside its toggle |
| `Tinta\Workspace\Color_Scheme` | `includes/workspace/class-color-scheme.php` | Registers Tinta Light; gives it to people who join in workspace mode |
| `Tinta\Workspace\Conflicts` | `includes/workspace/class-conflicts.php` | Active plugins known to conflict, for the setup wizard |
| `Tinta\Workspace\Mode` | `includes/workspace/class-mode.php` | Workspace mode: login landing, `tinta-workspace-mode` body class (the screen hides admin menu and toolbar), keeps Members and Viewers in the workspace |
| `Tinta\Workspace\Private_Site` | `includes/workspace/class-private-site.php` | Workspace mode: logged-out visitors to the login screen (feeds and archives included), REST asks for a login, sitemaps off |
| `Tinta\Rest\Tree_Controller` | `includes/rest/class-tree-controller.php` | `GET tinta/v1/tree`, `GET tinta/v1/tree/{id}` |
| `Tinta\Rest\Page_Search_Controller` | `includes/rest/class-page-search-controller.php` | `GET tinta/v1/pages/search` (titles, with paths) |
| `Tinta\Rest\People_Controller` | `includes/rest/class-people-controller.php` | `GET tinta/v1/people` (who can edit pages: for @mentions and people properties); `POST` invites a Member or Viewer the way core's Users → Add New does: a new account and core's new-user email, or core's signup and activation email on multisite |
| `Tinta\Docs\Notes_Access` | `includes/docs/class-notes-access.php` | Grants `edit_posts`, to the requester only, while listing notes of pages the user can edit |
| `Tinta\Docs\Read_Access` | `includes/docs/class-read-access.php` | Reading a page takes `read_private_tinta_docs`, authors included |
| `Tinta\Docs\Other_Roles` | `includes/docs/class-other-roles.php` | Keeps pages' files and notes out of other roles' media library and comment queries |
| `Tinta\Rest\Move_Controller` | `includes/rest/class-move-controller.php` | `POST tinta/v1/docs/{id}/move` |
| `Tinta\Docs\Mover` | `includes/docs/class-mover.php` | Move checks (cycles, depth) and sparse sibling order (renumbers one parent's pages only when there's no room); only `post_parent`/`menu_order` change, so it fires `tinta_moved_page` and `tinta_renumbered_pages` instead of core's save hooks |
| `Tinta\Rest\Lock_Controller` | `includes/rest/class-lock-controller.php` | `POST`/`DELETE tinta/v1/docs/{id}/lock` |
| `Tinta\Rest\User_Prefs_Field` | `includes/rest/class-user-prefs-field.php` | `tinta_prefs` field on `wp/v2/users/me` |
| `Tinta\Rest\Profile_Fields` | `includes/rest/class-profile-fields.php` | Core's `admin_color` user meta in REST (edit context), and the `tinta_email_change` field: a new email waits for core's confirmation (`send_confirmation_on_profile_email()`, which reads `$_POST`) |
| `Tinta\Blocks\Allowlist` | `includes/blocks/class-allowlist.php` | `allowed_block_types_all` for `tinta_doc` |
| `Tinta\Blocks\Registry` | `includes/blocks/class-registry.php` | Registers blocks from the build manifest |
| `Tinta\Markdown\Converter` | `includes/markdown/class-converter.php` | A page's blocks to Markdown and back (below) |
| `Tinta\Markdown\Block_Reader`, `Inline_Reader`, `Block_Factory` | `includes/markdown/` | Markdown to blocks: document structure, text inside blocks, and the exact markup the editor saves for each block |
| `Tinta\Markdown\Block_Writer`, `Inline_Writer` | `includes/markdown/` | Blocks to Markdown |
| `Tinta\Markdown\Merger` | `includes/markdown/class-merger.php` | Edited Markdown over an existing page: blocks that say the same stay as they were, edited ones keep their notes |
| `Tinta\Transfer\Exporter`, `Importer` | `includes/transfer/` | A page and its subpages as Markdown files in folders, and files as pages (below) |
| `Tinta\Transfer\Markdown_File`, `Archive` | `includes/transfer/` | A page's file (icon and title as a heading, then content; reads front matter too), and zips, read in memory |
| `Tinta\Rest\Export_Controller`, `Import_Controller` | `includes/rest/` | `GET tinta/v1/docs/{id}/export`, `POST tinta/v1/import` |
| `Tinta\Abilities\Registry`, `Read_Abilities`, `Write_Abilities`, `Page_Data`, `Database_Data` | `includes/abilities/` | Abilities AI clients use to read and write pages, and how they describe a page, a database's properties and a row's values (§5) |
| `Tinta\Cache\Tree_Pulse` | `includes/cache/class-tree-pulse.php` | Tree generation over Heartbeat |
| `Tinta\Sharing\Share` (0.6) | `includes/sharing/class-share.php` | Share/unshare a subtree; inherit on create and move |
| `Tinta\Sharing\Public_View` (0.6) | `includes/sharing/class-public-view.php` | Public URL, minimal template, `noindex` |

Custom tables only as derived indexes: each is rebuilt from posts and meta, never the source of truth, so losing one loses nothing. Today there are two, the search table and the values table (§4 Scale). Only Tinta's PHP reads them, after the same capability checks as the pages; no route gives their contents, only pages found or sorted through them.

### Data layout

| Storage | Key | Purpose |
|---|---|---|
| `posts` | `post_type = tinta_doc` | Pages: `private` (always), `publish` (shared, 0.6), `trash` |
| `posts` | `post_parent`, `menu_order` | Tree and sibling order: spaced 1024 apart, so a move changes one page; new pages go last |
| `postmeta` | `_tinta_icon` | Page emoji |
| `postmeta` | `_tinta_share_root`, `_tinta_indexable` (0.6) | The page sharing was turned on from; search-engine opt-in |
| `postmeta` | `_edit_lock`, `_edit_last`, `_wp_trash_meta_*` | Core: locks, last editor (Tinta records it on REST saves), trash |
| `postmeta` | `_tinta_trashed_with` | Set on subpages trashed along with a page, so they come back with it |
| `postmeta` | `_tinta_database` | Makes a page a database: `{version, properties[{id, key, name, type, options[{id, name, color, group}]}], next_key, next_option, retired[]}`. Types: status, select, multi_select, person, date, number, checkbox, text. Ids are slugs that never change, and a removed one is never given out again; up to 50 properties and 200 options each. `null` turns the database back into a page, and its rows keep their values. A database is at most level 4, so its rows fit in the tree |
| `postmeta` | `_tinta_values` | A row's values by property id: an option id (status, select), option ids (multi_select), IDs of people who can edit pages (person), `YYYY-MM-DD` or `YYYY-MM-DDThh:mm` (date), a number, `true`/`false` (checkbox), text up to 2,000 characters. A row is a private page right inside a database |
| `postmeta` | `_tinta_views` | On a database, its saved views by id: `{name, layout, group_by?, filters[{property, operator, value[]}], sort?{by, order}}`, up to 50. The layout is `table` or `board`, and a board's `group_by` is a status or select property. The client makes up the ids, which start with a letter so JSON keeps their order; `default` is the view every database has, stored only once changed. Changing the properties doesn't rewrite views: the client leaves out what no longer fits |
| `comments` | `comment_type = note` | Notes (core's data, Tinta's UI) |
| block attributes | `metadata.noteId` | Links a note thread to a block (core's format) |
| user option | `tinta_prefs` | `pinned[]`, `recent[10]`, `expanded[]`, `emojis[]`, `views{}` (the view last open on each database, the latest 100), `fullscreen` — per user, per site |
| user meta | `admin_color`, `_new_email` | Core: admin color scheme; email waiting for confirmation (core's profile screen completes the change from the emailed link) |
| option | `tinta_settings` (autoload) | Workspace mode, revisions kept, setup done, `pinned[]` (pages pinned for everyone, at most 50); new users' role is core's `default_role` |
| option | `tinta_tree_generation` (autoload) | Bumped on every tree change |
| option | `tinta_version` | Upgrade routines |
| table | `{prefix}tinta_search` | Search index, per site: `post_id`, `title`, `body` (text without markup), FULLTEXT on `title` and on `title, body`. Private pages only; derived, rebuilt when its version changes |
| option | `tinta_search_index` (autoload) | The search table's version, how far filling it got, whether it's full, and the shortest word the database indexes |
| table | `{prefix}tinta_values` | Values index, per site: `post_id`, `database_id`, `property` (the property's key; 0 marks a row, with its position in `value_num`), `value_int`, `value_num`, `value_text` (whole: up to 2,000 characters); keyed by database, property and value. Private rows only; derived, rebuilt when its version changes |
| option | `tinta_values_index` (autoload) | The values table's version, and the databases still being filled with how far each got |
| core options | `blogname`, `site_icon` | Workspace name and icon |

### Markdown (decided 2026-12-14)
WordPress has no converter on the server, in either direction, so Tinta has its own, without dependencies: it has to write the markup the editor saves, down to the class names, or blocks open as invalid.
- Reads CommonMark plus GitHub's tables, task lists, strikethrough, bare links and alerts. It follows the spec's examples except where blocks differ: list items hold only text and lists, so anything else in one goes below it and the numbering goes on; an image's title is its caption; comments are dropped; a tag that isn't a text format is text (`List<String>`).
- What each block becomes: callouts are alerts (`> [!TIP]`, with the emoji after the marker when it isn't a default one), a page link is a paragraph with only a link to the page, toggles are `<details>` with Markdown inside, tasks are ☐ and ☑ at the start of a list item, a code block's language is its `language-…` class. Blocks without a Markdown form (columns, gallery, file, video, embed) are written as their own markup and read back unchanged.
- Lost in Markdown: colors, alignment, image sizes, links' "open in new tab" and empty blocks. `Merger` keeps them when a page is edited as Markdown, for blocks whose text didn't change; an edited block keeps its `metadata`, so its notes stay attached. It compares the two versions with core's `Text_Diff`.
- Files: `Handbook.md` is a page and the `Handbook` folder has its subpages; links between exported pages are relative paths, and become page links again on import. A folder with no file of its own uses its `index.md` or `README.md`, or becomes an empty page. Titles come from front matter, the first heading or the file name. An import is checked whole before anything is created (500 pages and 2 MB a file at most, and the depth limit); a zip's files are never written to disk.
- Markdown comes from anywhere, so the result always goes through `wp_kses_post()`, even for users with `unfiltered_html`.

### Privacy: every page is `private` (decided 2026-11-02)
Core only lets users with `read_private_tinta_docs` read a private post — in REST, queries, the front end, feeds and search — so WordPress does the gatekeeping. Tinta handles the edges:
1. Create every page as `private`, never `draft` or `publish` (only Share sets `publish`, 0.6).
2. Drop the "Private:" title prefix for `tinta_doc` (`private_title_format`).
3. Restore from trash as `private` (core restores to `draft` since 5.6; filter `wp_untrash_post_status`).
4. Setting any status needs `publish_tinta_docs`, so Members get it.
5. The core REST collection refuses `status=private` to users without `edit_tinta_docs` (Viewers). The tree and title-search routes serve everyone, so ⌘K finds pages for Viewers too. Full-text search for Viewers needs a small route or waits — decide during the build.
6. Core lets authors read their own private posts with just `read`; `Read_Access` makes reading a page (or its revisions) also take `read_private_tinta_docs`, so losing the Tinta role, or being made a page's author, gives no access.
7. Core hides the pages from other roles, but not their traces: `Other_Roles` keeps files attached to pages out of the media library, and notes on pages out of comment queries (and their counts), for people without a Tinta role. Uploaded files still have public URLs, as all WordPress uploads do.
8. Where a page can sit is checked on every write: REST explains a refused parent; other writes keep the current one (`wp_insert_post_parent`).
9. Tests: logged-out, Viewer, Member, Administrator and other roles, on single site and multisite.

## 4. Caching

### Rules
1. Signed-in users get current data. We cache only expensive reads that every user shares; every write clears them at once; expiry is a safety net.
2. Correctness never depends on the cache being there.

### What's cached
- Nothing of Tinta's own since 0.4. The tree is read a level at a time, straight from `post_parent` (core's `post_parent` and `type_status_date` indexes), so no request reads the whole tree and nothing has to be rebuilt after a change. Until 0.3 the whole tree was one cache entry: at 50,000 pages it was about 7 MB, rebuilt by the first request after every change.
- Not cached by Tinta: single pages (core REST + editor), user prefs (one user option, already in WP's meta cache), Notes, search.

### Scale (decided 2026-12-20)
- Levels: 100 pages per request (`offset` for the rest); the first request brings the top level, the levels the person keeps expanded, the open page's branch, and the pinned and recent pages. It's preloaded with the screen.
- Order: `menu_order` spaced 1024 apart. A move takes the number halfway between its new neighbours; only when there's none left are that parent's pages spread out again, in chunked `UPDATE … CASE` queries (no window functions: Playground runs on SQLite).
- Title search (⌘K, Move to…): `LIKE` on titles, starting matches first, with each result's path. It finds text inside words ("book" finds "Handbook"), as people expect while typing; about 120 ms with 50,000 pages.
- Text search (`tinta/find-pages`): the `{prefix}tinta_search` table with FULLTEXT indexes, searched in boolean mode, every word required and matched from its start (`+word*`), phrases in quotes as written, title matches first. With 50,000 pages it drops from 0.6–0.8 s with `LIKE` to under 15 ms.
- Text search falls back to core's `LIKE` search where the index can't answer: on SQLite (Playground), for words shorter than the database indexes (3 letters on InnoDB) or on InnoDB's stopword list, for scripts written without spaces (Chinese, Japanese, Thai), and until the table is full.
- Filling: installing or upgrading creates the table (`dbDelta`) and fills it 200 pages at a time — the first batch in the request, the rest in WP-Cron runs of up to 20 s (`tinta_fill_search_index`). A deleted network site's table goes with it (`wpmu_drop_tables`).
- Search results load their pages, meta and ancestors into the cache first, so describing each one costs no queries of its own.
- Database values: the source is one JSON meta per row (`_tinta_values`); `{prefix}tinta_values` repeats them one row per value, so filtering, sorting and counting a database's rows reads one index. On 20,000 rows, filters and counts take 1–6 ms there, against 50–86 ms with a meta per property and `meta_query` (700 ms sorted by date) and 16–40 ms with taxonomies, which can't sort by value. Options and checkboxes go in `value_int` (checkboxes only when checked), multi-select options and people one row each, dates in `value_num` as `YYYYMMDDhhmm`, numbers in `value_num`, text in `value_text`.
- Filling the values table works like the search table: 1,000 rows at a time, the first batch in the request, the rest in WP-Cron (`tinta_fill_values_index`). Changing a database's properties fills its part again; until that's done, `Values_Index::is_ready()` is false for it. Changing a property's type rewrites no meta: values are read by the type the property has now.
- Sorting a database's rows: core's collection route pages and counts them, and `Row_Order` joins each row's value from the values table. Options sort by their place in the property (statuses by group first), people by name, a list by its first; rows without a value go last both ways, except unchecked checkboxes, and ties keep the tree's order. Rows the table doesn't have yet sort as rows without a value and are never left out. With 20,000 rows, a page of 50 takes 30–100 ms, against 20–40 ms in the tree's order.
- Filtering a database's rows: `Row_Filter` turns each condition into an `IN` or `NOT IN` on the values table, all of them together, and one with several values holds for any of them. `is_not`, `does_not_contain` and `is_empty` also find rows without a value; a day covers all its times. Unlike a sort, a filter is refused (with a message) while the index is still filling the database, since rows would be missing. Measured on 20,000 rows, the query for a page of 50 with its total takes 1–30 ms, and about 70 ms for text inside text, which no index helps.
- Trash: a page and up to 100 of its subpages move in the request; the rest go in WP-Cron runs of up to 20 s (`tinta_continue_subtree_trash`), deepest pages first so what's left stays connected. Restore goes top-down. Every page still goes through `wp_trash_post()` / `wp_untrash_post()`, so other plugins' hooks run.
- The browser keeps only what it loaded: pages by ID and levels by parent. Checks that need a whole subtree (how deep it goes, how many pages it has) ask `tinta/v1/tree/{id}`.

### Invalidation
- On any tree change: bump `tinta_tree_generation`.
- Tree changes = create, trash, restore, delete, move, updates that change title, parent, order, status or icon (compared through `post_updated`'s before/after), and turning a page into a database or back (not changes to its properties), plus changes to the pages pinned for everyone (`update_option_tinta_settings`). Content-only saves and autosaves don't touch the tree.

### Freshness across users
- Heartbeat (`heartbeat_received`) returns `tinta_tree_generation` when the workspace sends `tinta_tree`; the client listens through `wp.hooks` (`heartbeat.send` / `heartbeat.tick`) and reads the loaded levels again only when the number changed. The workspace screen ticks every 15 s (WordPress slows background tabs down). Cost per tick: reading one autoloaded option.
- The open page: `Page_Pulse` sends when it last changed (`tinta_page`), and the lock's answer has the same date. When the server's version is newer than the one in core-data and nothing waits to be saved, the editor loads it (`loadOutsideChanges()`): on opening a page, before it can be edited, and on each tick, for what an AI client changes under the same person's lock. With edits waiting, the person's version wins; the client's stays in revisions.
- No ETags. Core already sends no-cache headers on REST responses for signed-in users (`rest_send_nocache_headers`).

### Storage conventions
- JSON strings saved to meta or options go through `wp_slash( wp_json_encode( … ) )` — WordPress unslashes on save.
- Options only admins read are created with autoload off. The first save of a new option fires `add_option_{$name}`, not `update_option_{$name}` — hook both.
- No `posts_per_page => -1`, no `post__not_in`. Internal queries set `no_found_rows` and skip cache priming they don't need.
- Read site-level switches late (`init` or later), never at file load.
- Mark rewrite rules for regeneration instead of flushing mid-request.
- Keep block attributes small (the kses limit in §1).
- Never call our own REST API server-side; controllers and hooks share service classes.

## 5. REST API

### Core endpoints (most of the app)

| Endpoint | Used for |
|---|---|
| `wp/v2/tinta-docs` (+ `/autosaves`, `/revisions`) | Page CRUD, autosave, revisions, full-text search (`?search=&status=private`, Members and Admins); a row's values in `meta._tinta_values` (reads show the values that fit the properties now; writes are checked against the database, take options by id or name, and change only the values sent, null clearing one), a database's rows (`?parent=&status=private`, a page at a time, by `orderby=menu_order` or `title`, or by a property's id in `tinta_sort`, and only those meeting every condition in `tinta_filter`, a list of `{property, operator, value}`; where a person can be `me` and a date can be relative, like `this_week`; both need the database alone in `parent` and give a 400 that says what's valid), a database's saved views in `meta._tinta_views` (Viewers read them; people who can edit the page change the ones they send, null deleting one), a database's properties in `meta._tinta_database` (people who can edit the page send `properties`, in order; the server gives new ones their ids, and `null` turns it back into a page) |
| `wp/v2/comments?type=note` | Notes and replies |
| `wp/v2/users` | People list, @mentions |
| `wp/v2/users/me` + field `tinta_prefs` | Pinned, recent, expanded, emojis, last views, fullscreen mode |
| `wp/v2/users/me`: `name`, `password`, `meta.admin_color`, field `tinta_email_change` | Settings → Profile |
| `wp/v2/settings` | `tinta_settings`, Site Title, Site Icon |
| `wp/v2/media` | Uploads |

### Tinta endpoints (`tinta/v1`)

| Method | Route | Purpose | Permission |
|---|---|---|---|
| GET | `/tree` | Levels of the tree (`parents`, 100 pages each, `offset` for more), `pages` with every page they're inside, or with `open` what the sidebar shows first; the generation and the pages pinned for everyone (read from `tinta_settings`, which only administrators can read through `wp/v2/settings`). Each page says whether it's a `database`; `open` leaves a database's rows to its own page | `tinta_access` |
| GET | `/tree/(?P<id>\d+)` | How deep a page's subtree goes and how many pages are inside it | `tinta_access` and `read_post` on the page |
| GET | `/pages/search` | Pages by title, with their paths; `moving` leaves out where a page can't go (inside itself, past level 5). Core's search has no paths and can't leave a subtree out | `tinta_access` |
| GET | `/people` | People who can edit pages: id, name, avatar (for @mentions and people properties). Viewers read it too: people properties show these names | `tinta_access` |
| POST | `/people` | Invite: name, email, role (Member or Viewer). Core's REST route can't: it sends no new-user email, and multisite site admins can't create users through it. A login comes from the email; someone with an account is sent to core's Users screen | `tinta_manage` and `create_users` (which covers multisite's "add new users" switch) |
| POST | `/docs/(?P<id>\d+)/move` | New parent and position (last when left out); depth ≤ 5, no cycles; changes the moved page only, unless its new parent's pages have to be spread out again | `edit_post` on the page and the new parent |
| POST, DELETE | `/docs/(?P<id>\d+)/lock` | Take the page's lock (or report who holds it) with the nonces `PostLockedModal` needs; release it on leaving | `edit_post` on the page |
| POST | `/docs/(?P<id>\d+)/share` (0.6) | Share or unshare a page and its subtree | `publish_post` on the page, "Allow public pages" on |
| GET | `/docs/(?P<id>\d+)/export` | The page as a `.md` file, or a `.zip` with its subpages; sent as a file, not JSON | `read_post` on the page |
| POST | `/import` | `.md` and `.zip` files (`files[]`) as pages under `parent`; returns their IDs | `edit_tinta_docs`, and `edit_post` on the parent |
| POST | `/docs/(?P<id>\d+)/restore` | `wp_untrash_post()`, which a `wp/v2` status update skips, so subpages come back too | `delete_post` on the page |

Nesting: `rest_pre_insert_tinta_doc` refuses a parent that isn't a page or sits at level 5, and puts new pages after their siblings.

- Plain `WP_REST_Controller` subclasses with full schemas, `args` validation and a `permission_callback`. No route-builder framework — three or four routes don't need one.
- Subtree trash is a hook (`trashed_post`), so core's DELETE does it; big subtrees finish in WP-Cron (§4).

### Abilities (decided 2026-12-14)
WordPress's Abilities API (`wp_register_ability()`) describes what a plugin can do; the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin offers those abilities to AI clients. Tinta registers abilities and nothing else: no MCP server, keys or settings of its own.

| Ability | Does | Who |
|---|---|---|
| `tinta/get-tree` | Pages in tree order, whole or in parts (inside a page, some levels, 200 at a time), and the pages pinned for everyone; a database's rows are only counted, unless it's the page asked for | Viewers, Members, administrators |
| `tinta/find-pages` | Pages by text, place and date, with path and excerpt; a database's rows also by their values (`where`), sorted by a property (`sort_by`) | Viewers, Members, administrators |
| `tinta/get-page` | A page as Markdown (or blocks), its place, its first 50 subpages and how many there are and, for people who can edit it, open notes; for a database, its properties with their options, and the people they can name | Viewers, Members, administrators |
| `tinta/create-page` | A new page from Markdown, with its values in a database | Members, administrators |
| `tinta/append-to-page` | Markdown at the end of a page | Members, administrators |
| `tinta/update-page` | Replaces title, icon or content, and the values sent; content goes through `Merger` | Members, administrators |
| `tinta/move-page` | A page to another place | Members, administrators |

- They run as the person the client is signed in as, with the same capabilities, locks and depth limit as the editor: they call the classes the REST routes use. None deletes pages.
- Databases go through the same abilities as pages, since a row is a page: a page in a database comes with its `values` wherever it's described, with the names of options and people. Values are set by option name or id and by user ID, never by email; one that doesn't fit is refused before anything is saved, with what's valid. Creating databases and changing their properties stays in the workspace.
- `meta.public` opens them to REST (`wp-abilities/v1`) and to the MCP Adapter. `required_capabilities` is WordPress 7.2's, so it's left out on 7.1; the permission callbacks check everything on both.
- `update-page` is idempotent but doesn't say so: core's run route takes abilities that are destructive and idempotent as `DELETE`, with the input in the URL, too short for a page.
- The adapter passes on an error's message, not its code, so messages say what's wrong on their own.
- `tinta_doc` doesn't opt in to core's own content abilities (`show_in_abilities`, 7.2): they don't search text, return Markdown or know the tree, and the ones that write would skip locks.

## 6. Frontend (TypeScript)

### Stack
- TypeScript everywhere. `@wordpress/scripts` 37 builds it (Babel strips types), so `tsc` runs as its own step (`pnpm typecheck`). `@wordpress/*` dev dependencies are for types and bundling; at runtime the app uses WordPress's own scripts. `@wordpress/block-editor` and `block-library` declare no types → shims in `src/types/`.
- React 18 via `@wordpress/element` (React 19 isn't in core yet).
- Saving: continuous. `ContinuousSave` calls core-data's `saveEditedEntityRecord` a second after the last edit and when a page closes (no editor "Page updated" notice each time); failures retry with backoff (up to 30 s). An expired login loses nothing: edits stay in the editor and retries go on while core's re-login dialog (wp-auth-check, through Heartbeat) is open; after logging in, `apiFetch` renews its REST nonce and the next retry saves (e2e test). `Tinta\Docs\Revisions` skips a revision when the same author saved one in the last 10 minutes (`wp_save_post_revision_post_has_changed`).
- Data: `@wordpress/data` + `@wordpress/core-data` (entities, undo, saving), plus two small stores: `tinta/workspace` (the tree, a level at a time) and `tinta/prefs` (pinned, recent, expanded, recently used emoji). Preference changes wait for the stored copy, apply at once and save in the background: one request at a time, always with the latest state; Recent waits 2 s so quick page switches send one request; a waiting save is sent right away (`keepalive`) when the page closes; the server drops pages that are gone or in the trash on save. `EditorProvider` runs on its own registry; stores it doesn't register (the workspace store, notices) fall through to the global one.
- Notices: `InlineNotices` / `SnackbarNotices` from `@wordpress/notices` (core deprecated `EditorNotices` / `EditorSnackbars` in 7.0; they go in 7.2).
- UI: `@wordpress/components`, `@wordpress/icons` (not a script handle in 7.1; wp-scripts bundles it). `@wordpress/ui` isn't registered in 7.1 either; use it only if wp-scripts bundles it cleanly. WordPress registers no script for DataViews (its screens carry their own copies), so using it means bundling about 300 KB gzipped, or 190 KB on top of `wp.components`; databases do without it. Its filters would come with a layout of its own, and it has no saved views, so `src/databases/` builds both from `@wordpress/components`.
- Theme: the user's admin color scheme. The accent is core's `--wp-admin-theme-color`; the sidebar takes its colors from CSS variables set per core scheme (`src/app/sidebar/colors.scss`), and themes its buttons through `--wp-components-color-foreground`.
- Commands: `@wordpress/commands` (`useCommand`, `useCommandLoader`) in core's palette. The palette renders in its own React root, so page commands open pages by URL (`navigateTo()` pushes `?doc=ID` and fires `popstate`, which the workspace follows like back/forward).
- Drag and drop: `@dnd-kit/core` (pointer sensor, 6 px to start, so clicks still open pages). Like Notion, the top or bottom quarter of a row drops above or below it, the middle drops inside; targets inside the page's own subtree or past level 5 aren't offered (how deep the dragged page's subtree goes comes from `tinta/v1/tree/{id}`). The tree updates at once, then syncs with `tinta/v1/docs/{id}/move`. No keyboard dragging: the page menu's Move up and Move down (among siblings, or within Pinned when opened there) and Move to… do the same with a keyboard or a single click (WCAG 2.5.7), and announce the new position (`@wordpress/a11y`).
- Blocks: `apiVersion: 3`; canvas styles through block.json `style` (the canvas is an iframe; admin body classes don't reach it), also enqueued on the workspace screen for the read-only view. Page link is dynamic (`render.php`), so titles and icons never go stale. Elements inside the canvas use plain buttons and our own CSS: wp-components styles don't reach the iframe, but popovers render in the main document.
- Allowlist: PHP `allowed_block_types_all` for pages; JS keeps headings at H1–H3 (`levelOptions`) and unregisters embed variations other than YouTube, Vimeo and X.
- Routing: `?page=tinta&doc=ID` with `history.pushState`; `popstate` reopens the page for back/forward.
- Keyboard and screen readers: core's own tools first. Dialogs are core `Modal`s that open on their first control (`focusOnMount="firstContentElement"`) and give focus back on close; a confirmation names its message with `aria.describedby`. The drawer uses `useFocusReturn`, `useConstrainedTabbing` and `useFocusOnMount`, in that order, so focus goes back to the button that opened it. When the sidebar shows or hides with the focused button, the first control takes focus (the sidebar's, or the button that shows it again); a page opened from the drawer puts it on the main area, since that page's header is still loading. A new page opens with focus in its title (`PostTitle`'s ref). In Notes, focus goes to a thread just posted, back to Reply after a reply, to where a cancelled note was started (`useFocusReturn`), to the panel when a thread leaves the list (announced with `speak`), and to the Notes button when the panel closes. Setup steps take focus on their first control and announce "Step N of M". The emoji grid is a core `Composite` (listboxes in rows): one Tab stop, arrow keys between emoji. Expand buttons in the tree name their page. Move to…'s combobox opens its list when you type, press ↓ or click, not on focus; Escape closes the list, then the dialog (core's `ComboboxControl` keeps Escape for itself). The save status isn't a live region, so it doesn't speak after every save.

### Modules
- `src/app/` — workspace shell: layout, sidebar and page tree, URL routing, page creation.
- `src/app/store/` — `tinta/workspace` (the tree, the pages pinned for everyone, and the actions that change them; administrators save pins through `wp/v2/settings`), `tinta/prefs` (per-user lists) and `tinta/ui` (open dialog, right-click menu, sidebar shown or hidden, the page just created) stores.
- `src/app/fullscreen-mode.tsx` — Fullscreen mode while workspace mode is off: the account menu's "Fullscreen mode", a ⌘K command and the post editor's shortcut (`secondary+f`, registered with core's `keyboard-shortcuts` store) hide the admin menu and toolbar with the same CSS as workspace mode. Each person's choice is `tinta_prefs.fullscreen`; the server adds the body class on load, and the app keeps it in step.
- `src/app/commands.tsx` — ⌘K commands. In workspace mode it unregisters every command and command loader not named `tinta/…`, including ones registered later (the editor's), since they lead to screens and panels workspace mode hides.
- `src/app/logo.tsx` — Tinta's mark (a nib drawn as a T), in the setup wizard. The admin menu icon is the same mark as an SVG data URI (`Workspace\Screen::MENU_ICON`), which core paints in each color scheme.
- `src/app/dialogs.tsx` — renders the open dialog (rename, move, import, a database's properties, turn into page, move to trash, trash, settings, setup), whichever menu or command opened it.
- `src/app/settings/` — Settings: core's `Modal` (large, fixed height) with core's `TabPanel`. A grey side column holds the title and the tabs (on top on small screens); each tab has a heading, its settings in core `Card`s (`settings-card.tsx`: title, description, controls, a toggle beside the title or actions in the card's footer) and a footer with its Save, kept in view while the tab scrolls. One file per tab. Administrators get General and People. People (`people-tab.tsx`) lists the workspace's people from core's `wp/v2/users` (roles that can read pages) and invites through `POST tinta/v1/people`. General (`general-tab.tsx`: workspace name, workspace mode (with `public-content-notice.tsx`'s warning while the site publishes posts or pages, also in the wizard), new people's role, versions kept, saved through `wp/v2/settings`); everyone gets Profile (`profile-tab.tsx`: name, email, password and admin color scheme through `wp/v2/users/me`; core's `password-strength-meter` script and labels; saving reloads, since a new password and color scheme apply on the next load). The account menu's "Your profile" opens Profile; the gear opens Settings for everyone.
- `src/admin-colors/` — Tinta Light: `tinta-light.scss` configures core's admin color partials (`core/`, copied unchanged from WordPress 7.1, the oldest version Tinta supports, and left out of linting), colors the menu and toolbar icons that WordPress 7.2 draws as SVGs (the 7.1 partials color them through `::before`), and sets the `--wp-admin-theme-color` variables core's `admin-schemes.css` sets for its own schemes.
- `src/app/setup/` — the setup wizard and its sample pages (built with `createBlock` + `serialize`, so the markup is what the editor saves).
- `src/app/sidebar/page-menu.tsx` — the page menu, shared by the "⋯" on tree, Pinned and Recent rows, the page header's "⋯" and right click. It knows which list it opened from, for Move up and Move down (`use-order-moves.ts`).
- `src/app/sidebar/use-sidebar.ts`, `sidebar-toggle.tsx`, `drawer.tsx` — the sidebar shown or hidden on wide screens, a drawer on small ones (`useViewportMatch( 'medium', '<' )`), and the button pages put in their header to bring it back.
- `src/app/sidebar/colors.scss` — the sidebar's colors for each core admin color scheme (values from core's compiled schemes); Tinta Light and plugin schemes keep the light defaults.
- `src/editor/` — page header (icon picker with a curated emoji list, title, "Edited by"), and the open page: `OpenPage` shows a database's `DatabaseView`, or picks `PageEditor` (`EditorProvider` per page, header, canvas, one side panel at a time — Blocks, Notes or block settings —, lock dialog, continuous save) or `PageView` (read-only). `EditorProvider` gives each page its own `core/editor` and `core/block-editor` stores, so anything that reads them (like which panel is open) renders inside it. The Blocks panel is Tinta's own, built on the public `getInserterItems` selector: core's block library component is `__experimental` and its lint rule forbids it. Callout's `__experimentalOnEnter` support flag is the one experimental key Tinta uses; without it, Enter would simply stay inside the callout. The hover drag handle is a native `draggable` button inside the canvas that sets the same `wp-blocks` drag data core's toolbar handle sets, so core's drop zones place and move the block (core's `BlockDraggable` isn't public).
- `src/databases/` — Databases. `DatabaseView` is a database's page: its icon, title, the text it had as a page (shown, not editable), and its pages (rows) in `DatabaseTable` or `DatabaseBoard`, as the open view says; it takes no lock. The table has a column per property and sorts from its headers (up, down, back to the tree's order), 50 rows at a time. The board has a column for each option of a property and one for pages without it, each a filter of its own that loads when it's first on screen, 20 cards at a time. A card dragged to another column, or moved from its menu, shows there at once while `useCardMoves` saves the property, and goes back if that fails; inside a column, cards follow the view's order. `ViewBar` has the saved views, the filters (`filters.tsx`: a chip per condition, with an editor for each type), the sort on boards, and "New page". `useView` holds the open view: the saved one (`views.ts` drops what no longer fits the properties) with the person's own changes on top, kept in the `tinta/ui` store until the screen reloads, so opening a row and coming back changes nothing. Everyone filters and sorts for themselves; people who edit pages save it for everyone, and `tinta_prefs.views` remembers which view each person had open. `useRows` reads the rows from core-data, which loads them again after any save there; the workspace store asks it to after moves and tree refreshes, which don't go through core-data. Values show in the table and change on the row's page. The sidebar shows a database without its rows. `PropertiesDialog` edits the properties and saves them together. `EditorRowFields` and `ReaderRowFields` show a row's properties under its title; edits go through the editor (`editPost` on `_tinta_values`), so they save and undo with the page. `SavedRowFields` does it for a row that is a database too, one save per change. The canvas is an iframe without the workspace's styles, so its copy of these styles is in `page-editor.tsx`.
- `src/notes/` — Notes: panel, thread cards, composer with @mentions, block toolbar button, markers beside blocks (a layer inside the canvas, placed from the blocks' positions), `tinta/notes` UI store. While core-data reloads the notes after one is added, the panel keeps showing the last ones loaded, so cards keep their state and focus.
- `src/types/` — type shims.
- `src/blocks/page-link/`, `src/blocks/callout/`.

## 7. Build & tooling

### Coding standards
- **PHP:** PHPCS with the stock `WordPress` standard (Core + Docs + Extra), `WordPress-VIP-Go` and `PHPCompatibilityWP` (`testVersion 8.2-`, `minimum_wp_version 7.1`). Severity 1; errors **and** warnings fail. `phpcbf` formats with the same ruleset (tabs, Yoda conditions, WordPress spacing).
  - An exception is a `phpcs:ignore` on that line, with the reason. No blanket exclusions.
  - When a VIP sniff points to a VIP-only helper (`wpcom_vip_*`), use the core function with caching and say why inline.
- **PHP static analysis:** PHPStan level 6 with `szepeviktor/phpstan-wordpress`.
- **JS/TS:** `@wordpress/eslint-plugin` (recommended + TypeScript), `@wordpress/stylelint-config`, Prettier with `@wordpress/prettier-config`. (camelCase is the WordPress *JavaScript* standard.)
- **Pre-commit:** `brainmaestro/composer-git-hooks` runs `composer run phpcs:staged` on staged PHP files. The script reads the ruleset's exclude patterns and passes them as `--ignore`, because PHPCS skips them for explicit file lists. Plus lint-staged for TS.

### Code style
- Clean Code: small functions and classes with clear names; simple and concise over clever.
- Each class and method gets a short header docblock: a one-line summary plus the tags WPCS requires.
- No comments inside methods unless the logic is complex enough to need one.

### Tests
- **PHP:** WordPress's own test suite (`WP_UnitTestCase`) with PHPUnit 9.6 + `yoast/phpunit-polyfills` — the setup core and most plugins use (core's suite doesn't run on newer PHPUnit). Runs in a separate wp-env (`.wp-env.test.json`, port 8889), because the suite wipes its database; single site and multisite (`WP_MULTISITE=1`). Strict config: fail on warnings, risky tests and deprecations.
- **JS unit:** none yet; Vitest (wp-scripts' default) when some logic needs it.
- **E2E:** Playwright via `wp-scripts test-playwright` against WordPress Playground (`@wp-playground/cli`), started from a blueprint: no Docker, a fresh site per run. Three projects: Chromium, Firefox and WebKit (Safari's engine); CI splits each into three jobs with `--shard`. `fullyParallel` makes the shards split by test, not by file, while the single worker still runs one test at a time, so each test sets up what it needs in `beforeEach` rather than `beforeAll`. Shared helpers live in `tests/e2e/utils.ts`.
- **Accessibility:** `tests/e2e/accessibility.spec.ts` runs axe-core (`@axe-core/playwright`, WCAG 2.2 A and AA) on Tinta's own UI (the workspace, page menu, dialogs, Notes panel, emoji picker, setup wizard, read-only view and mobile drawer) and fails on serious and critical problems. Core's own markup in the editor canvas (editable block text, the block appender) is left out: it's WordPress's. `tests/e2e/keyboard.spec.ts` checks where focus goes: new pages, page dialogs, Settings, Notes, the setup wizard and the emoji grid. Screen-reader output is checked by hand (VoiceOver).

### Build
- pnpm (one package, no turbo). `pnpm-workspace.yaml` holds pnpm 11's build-script approvals.
- `wp-scripts build` with `webpack.config.js` adding the workspace entry → `build/workspace.{js,css,asset.php}`; asset versions and script dependencies come from the `.asset.php` file. Blocks (`src/blocks/*/block.json`) build to `build/blocks/` with `--blocks-manifest`; PHP registers them all with `wp_register_block_types_from_metadata_collection()`. PHP tests need a build first (block registration reads it).
- `prettier` is aliased to `wp-prettier` (WordPress formatting); plain Prettier would undo it.

### CI (GitHub Actions)
- PHP tests run on PHP 8.2 and the latest WordPress (wp-env), single site and multisite. e2e tests run on the oldest versions Tinta supports, WordPress 7.1 and PHP 8.2, set in `tests/e2e/blueprint.json` (`preferredVersions`; Playground ignores `--wp` and `--php` when given a blueprint file). The blueprint turns off automatic updates (`AUTOMATIC_UPDATER_DISABLED`): otherwise WP-Cron updates the site to the latest WordPress a minute into the run, and requests get the maintenance page meanwhile. Screenshots use the latest WordPress. New WordPress versions are tested on their release candidates before they ship.
- Jobs: standards and types (phpcs, phpstan, tsc, eslint, stylelint), PHP tests (single site and multisite), e2e, and Plugin Check (`wordpress/plugin-check-action`) on the release build. `release.yml` reuses the whole workflow before publishing, so a failing check stops the release.
- e2e runs only on releases (Chromium), every Monday (schedule) and on manual runs (Chromium, Firefox and WebKit; a manual run can untick `all-browsers` for Chromium alone), three jobs per browser; pushes and pull requests skip it, since Playground runs are slow. A release waits only on Chromium, so it takes about as long as the slowest job; the weekly run catches Firefox and WebKit problems. Pushes that change only Markdown, `docs/`, `.wordpress-org/` or `LICENSE` skip CI.

### Release
- The zip holds only what WordPress runs: `bin/build-zip.sh` copies an explicit list (`tinta.php`, `uninstall.php`, `readme.txt`, `composer.json`, `includes/`, `build/`) and installs Composer's production autoloader beside it. Anything not on the list (tests, sources, docs, tool configs) stays out, so new repo files never leak into a release. `composer.json` stays because Plugin Check asks for it beside `vendor/`.
- CI's Plugin Check job builds those release contents on every push and runs `wordpress/plugin-check-action` on them.
- To release: set the version in `tinta.php` (header and `TINTA_VERSION`) and the readme's Stable tag, add its changelog entry, then push a `vX.Y.Z` tag. `.github/workflows/release.yml` runs the whole CI, checks that the versions match (`bin/release-notes.sh`), publishes a GitHub release with `tinta.zip` and the changelog entry as notes, then deploys that zip to wordpress.org. Run by hand on a branch, it builds the zip as a workflow artifact without publishing.
- wordpress.org ([wordpress.org/plugins/tinta](https://wordpress.org/plugins/tinta/)), `.github/workflows/wordpress-org.yml`, with the `SVN_USERNAME` and `SVN_PASSWORD` secrets (the SVN password from the wordpress.org profile). Manual runs are dry runs unless unticked.
  - **Releases:** the GitHub release's `tinta.zip` goes out with `10up/action-wordpress-plugin-deploy` (pinned): its files to SVN `trunk/` and `tags/<version>`, `.wordpress-org/` to `assets/`, in one commit, so wordpress.org gets the same files as GitHub. Run it by hand with a tag to deploy an existing release; a version already in `tags/` is skipped.
  - **Plugin page assets:** pushing changes to `.wordpress-org/` on trunk sends them to `assets/` (`bin/wporg-svn.sh assets`) without a release. The readme isn't sent: the stable version's readme would show unreleased changes.
  - **Development version:** at a string freeze, run it by hand with `deploy: development`. Trunk's build goes to SVN `trunk/` (`bin/wporg-svn.sh trunk`), so translate.wordpress.org gets the new strings before the release; `tags/` and the stable version stay as they are, and it stops if the readme's Stable tag isn't a released version.
- The slug is `tinta`, matching the text domain and folder: wordpress.org built `tinta-team-wiki` from the Plugin Name, and it was changed at submission (allowed once, before approval).
- `readme.txt` links the TypeScript and SCSS sources in the public repo and explains how to build them (guideline 4). Every built JS and CSS file also starts with a comment linking the sources, added after minification (`webpack.config.js`).
- `.wordpress-org/` holds the plugin page assets for SVN's `assets/`: icon (an animated GIF: the nib drawn in ink, then held; no SVG, which wordpress.org would show instead), banners (right-to-left ones, and `-pt_BR` ones that wordpress.org shows people browsing in Brazilian Portuguese), screenshots (and their `-pt_BR` versions), and `blueprints/blueprint.json` for the Live Preview button. `pnpm screenshots` (`tests/screenshots/`, `playwright.screenshots.config.js`) fills a sample workspace on a Playground site like the e2e one, in workspace mode, and retakes the screenshots: one Playwright project per locale (`en`, `pt_BR`), each with its own sample content, on a site with WordPress's pt_BR language pack (`tests/screenshots/blueprint.json`). Until wordpress.org has a language pack for Tinta, `TINTA_L10N_DIR` mounts a folder of Tinta translation files (`.mo` and `.json`) for the pt_BR screenshots. Captions are readme.txt's Screenshots section, translated with the readme.
- wp.org holds each release ~6 h for an automated security review.

### Local development
Setup, commands and checks are in [CONTRIBUTING.md](CONTRIBUTING.md). Two wp-env sites, each started only while needed: the dev site (`.wp-env.json`, port 8888) and the PHPUnit site (`.wp-env.test.json`, port 8889).

### Git
- Default branch: `trunk`.
- Conventional Commits; small commits; small PRs (stack bigger changes).
- No AI co-author trailers or AI attribution in commits or PRs.

## 8. Repo layout

```
tinta/
├── .github/                     workflows/, the setup action, issue and PR templates, Dependabot, README logos
├── AGENTS.md, CLAUDE.md         Instructions for AI coding agents (CLAUDE.md loads AGENTS.md)
├── docs/                        PLAN, ARCHITECTURE, ROADMAP, CONTRIBUTING, SECURITY; prototype/workspace.html (static layout prototype)
├── .wordpress-org/              Plugin page assets: icon, banners, screenshots, Live Preview blueprint
├── tinta.php                    Plugin header, Composer autoload, bootstrap
├── uninstall.php
├── bin/                         Release build and notes, wordpress.org SVN, pre-commit PHPCS
├── readme.txt                   wordpress.org readme (ships in the zip)
├── README.md, LICENSE           GitHub readme and GPL-2.0 text (repo only)
├── blueprint.json               README's "Try it in Playground": installs the latest GitHub release
├── composer.json                classmap autoload, dev tools, platform php 8.2
├── package.json, pnpm-lock.yaml, pnpm-workspace.yaml
├── tsconfig.json, webpack.config.js, playwright.config.js, playwright.screenshots.config.js
├── phpcs.xml.dist, phpstan.neon.dist, phpunit.xml.dist
├── .wp-env.json, .wp-env.test.json
├── includes/                    PHP, class-*.php
│   ├── class-plugin.php
│   └── abilities/ blocks/ cache/ databases/ docs/ markdown/ rest/ roles/ search/ setup/ transfer/ workspace/
├── src/                         TypeScript
│   └── admin-colors/ app/ databases/ editor/ notes/ blocks/ types/
├── tests/
│   ├── php/                     WP test suite, PHPUnit 9.6
│   ├── e2e/                     Playwright on Playground (the repo mounted as plugins/tinta; blueprint.json activates it)
│   └── screenshots/             Sample workspace and the wordpress.org screenshots (pnpm screenshots)
└── build/                       Generated, gitignored
```

## 9. Risk register

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Pages leak to logged-out users or non-members | Low | High | Every page `private` (§3) + REST login requirement; tests for every role and logged-out |
| Sharing exposes a page someone meant to keep private (0.6) | Med | High | Warn before moving a page into a shared section; globe markers; admin switch; private page links render without titles |
| Uploaded files have public URLs | High | Med | Said plainly in the readme |
| Editor host breaks on a WP update | Med | High | Public editor components only; tests on each release candidate |
| Core keeps editor features private (Notes UI, visual revisions, List View) | High | Med | Tinta's UI on core's data; switch to core's UI if `Editor` becomes public (`@wordpress/lazy-editor` hints at it) |
| Notes stop working (another plugin disables comments or removes the route) | Med | Med | Never disable comments; such plugins go on the conflict list |
| Tinta's notes drift from core's note format | Low | Med | Same storage as core (`note` comments, `metadata.noteId`, status and `_wp_note_status`); PHP and e2e tests on the data |
| Core changes who may list notes | Med | Med | The `edit_posts` grant is scoped to one request; a PHP test fails if Members can't list notes |
| Core real-time collaboration arrives with different assumptions | Low | Med | Stay on core locks and Notes so it can be switched on later (`wp_is_post_type_collaboration_disabled`) |
| Design System packages (`@wordpress/theme`, `ui`, `admin-ui`) change | Med | Low | Fallback to `--wp-admin-theme-color` |
| Multisite admins lack `unfiltered_html` | High | Med | kses-safe blocks; tests as a non-super-admin |
| Plugin conflicts | High | Med | Wizard warns; docs |
| wp.org review rejects a behaviour | Low | High | Reversible with one switch, shown by the wizard right after activation; a site that already publishes content starts with workspace mode off, and turning it on warns how many posts and pages it hides; Plugin Check in CI |
| Thousands of pages | High | Med | Levels load 100 pages at a time; no request reads the whole tree; moves change one page; big trashes finish in WP-Cron; search goes through a FULLTEXT table |
| The search table drifts from the pages, or is lost (a direct database edit, a site copied without it) | Low | Med | The table is derived: a new version rebuilds it, and searches still check each page's status in `posts`. A search that fails falls back to `LIKE` and creates and fills the table again |
| The values table drifts from the rows' meta (a direct database edit, a write that skips WordPress's hooks) | Low | Med | Derived: a new version rebuilds it, and the values stay in meta. It follows meta changes, saves, the tree's own move actions, trash and delete; core moving subpages up when a page is deleted for good is handled too |
