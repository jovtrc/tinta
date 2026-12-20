=== Tinta – Team Wiki ===
Contributors: jcarvalho
Tags: wiki, knowledge base, documentation, team, intranet
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.3.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A private team wiki in WordPress: pages inside pages, written in the block editor.

== Description ==

Tinta turns a WordPress site into a private wiki for your team. Write docs, notes and plans in the block editor, keep them in a tree of pages, and share them only with the people you invite.

= Features =

* Pages inside pages, up to five levels deep, in a sidebar tree you can drag to reorganize.
* The block editor, with a focused set of blocks plus two of Tinta's own: Callout and Page link.
* Saves as you type. One person edits a page at a time; others see who is editing.
* Notes on blocks, with replies, @mentions and resolve.
* Pinned and recent pages, pages that administrators pin for everyone, emoji page icons, and ⌘K to find any page.
* Markdown in and out: import `.md` files or a `.zip` of them as pages, and export a page with its subpages.
* Works with AI clients: with the MCP Adapter plugin, an AI assistant can find, read and write pages as you, with your permissions.
* Two roles: Members read and write every page, Viewers only read.
* Settings in one window: administrators invite people as Members or Viewers, and everyone edits their own name, email, password and color scheme.
* Workspace mode: everyone lands in the workspace after logging in, and the site becomes private. It starts on, unless the site already has published posts or pages.
* Fullscreen mode: with workspace mode off, anyone can hide the WordPress menu and toolbar to give the workspace the whole window.
* Follows each person's admin color scheme. Works with a keyboard and screen readers, on mobile, in right-to-left languages, and on multisite (each site has its own workspace).

= Privacy =

Every page is private: only people with a Tinta role (and administrators) can read them, and nothing is ever public. Tinta stores everything in your own WordPress database and sends no data anywhere. Inviting someone from Settings sends them WordPress's own invitation email.

AI clients get in only if an administrator installs the MCP Adapter plugin and someone connects a client with their own account. From then on, that client reads the pages it asks for, and what happens to them there is up to the service it belongs to.

Images and files you add to pages go to the media library, like any WordPress upload. Tinta keeps them out of the media library for people without a Tinta role, but, as with all WordPress uploads, anyone who has a file's link can open it.

= Source code and how to build it =

The JavaScript and CSS in `build/` are compiled from the TypeScript and SCSS sources in Tinta's public repository, in the `src/` folder: https://github.com/jovtrc/tinta/tree/trunk/src

To build them yourself:

1. Install Node.js 24 with pnpm, and PHP 8.2 with Composer.
2. In a clone of the repository, run `composer install` and `pnpm install`.
3. Run `pnpm build`. It compiles `src/` into `build/` with `@wordpress/scripts` (webpack).

`bin/build-zip.sh` builds the same zip as a release. Issues and contributions are welcome on GitHub.

== Installation ==

1. Install and activate Tinta.
2. The setup wizard opens right away. It walks you through naming the workspace, choosing who new people are, adding sample pages, and workspace mode.
3. Invite your team from **Settings → People** in the workspace, as Members or Viewers. To add someone who already has an account, give them the Member or Viewer role in **Users**.

== Frequently Asked Questions ==

= Who can see the pages? =

Administrators, Members and Viewers. Other roles, and logged-out visitors, can't.

= Do I have to make my whole site private? =

No. Workspace mode, which makes the site private, starts on when you install Tinta on a new site, and off on a site that already has published posts or pages. Change it in the setup wizard or later in Settings. With it off, the rest of the site works as usual, with the workspace in the admin.

= Can I bring pages from another tool, or take them out? =

Yes, as Markdown. **Import here…** in a page's menu, or the import button beside **Pages**, turns `.md` files into pages; in a `.zip`, folders become pages with subpages, and links between files become links between pages. **Export as Markdown** in a page's menu downloads the page, with its subpages in a `.zip`. Images aren't copied: pages link to them where they are.

= Can an AI assistant use the wiki? =

Yes. Tinta registers abilities with WordPress to list, find, read, create, add to, change and move pages, in Markdown. Install the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin and connect any client that speaks MCP, following the plugin's instructions. The client works as the person it signs in as: a Viewer's only reads, a Member's also writes. It can't delete pages or change one that someone else is editing, and the version before each change stays in the page's revisions.

= What happens to the pages if I delete Tinta? =

They stay in your database. Deleting the plugin removes its roles, settings and preferences, but never your team's pages.

== Screenshots ==

1. Pages inside pages in the sidebar, with pinned and recent pages, and the block editor.
2. Notes on a block, with replies and mentions.
3. Find any page with ⌘K (Ctrl+K on Windows and Linux).
4. The setup wizard opens when you activate Tinta.
5. The sidebar follows each person's admin color scheme.
6. On a phone, the sidebar opens as a drawer.

== Changelog ==

= 0.3.1 =
* Installing Tinta on a site that already has published posts or pages no longer makes the site private: workspace mode starts off there. Before you turn it on, the setup wizard and Settings say how many posts and pages only people who log in would see.
* Fullscreen mode: with workspace mode off, hide the WordPress menu and toolbar from your account menu, with ⌘K, or with ⇧⌥⌘F (Ctrl+Shift+Alt+F on Windows and Linux). It stays on for you until you turn it off.

= 0.3.0 =
* Import Markdown: **Import here…** in a page's menu, or the import button beside **Pages**, turns `.md` files into pages. In a `.zip`, folders become pages with subpages, and links between files become links between pages.
* Export a page as Markdown from its menu, with its subpages in a `.zip`.
* AI assistants can list, find, read, create, add to, change and move pages, in Markdown, through the [MCP Adapter](https://wordpress.org/plugins/mcp-adapter/) plugin. Each works as the person it signs in as: a Viewer's only reads.
* A change made elsewhere, by an AI assistant or by someone else, shows on the page you have open, and a page you come back to opens in its latest version, so you never type over it.
* Pages no longer take the theme's look in the editor: a dark theme made every page dark. They use WordPress's default editor styles, and blocks can still use the theme's colors and font sizes.
* WP-CLI commands run right after Tinta is activated no longer stop at the setup wizard.

= 0.2.0 =
* Settings opens in one window, with tabs on the side: General, People and Profile. Members and Viewers see only Profile.
* Invite people from Settings, as Members or Viewers. They get WordPress's own invitation email, or on multisite its signup and activation email.
* Edit your name, email, password and admin color scheme from Settings. A new email address waits for its confirmation link, as on the profile screen.
* Administrators pin pages for everyone. They show in "Pinned for everyone", above each person's own pins.
* Better with a keyboard and screen readers: focus goes to a new page's title and to the first control of each dialog, comes back to where you were when a dialog or the drawer closes, and stays with the note you're working on. The emoji picker moves with the arrow keys.
* "Admin tools" in the account menu is now "WP Admin", and the account button's name starts with the name and role it shows.
* Ready for WordPress 7.2: in Tinta Light, the toolbar icons on phones are no longer light grey on the light toolbar.
* The Notes panel's "Open" tab and the Page link's "Open" are separate strings, so translations can tell them apart.
* Member and Viewer show in the site's language wherever WordPress names roles, as on the Users screen.

= 0.1.1 =
* Tinta's logo in the admin menu and the setup wizard. The Workspace menu item now sits after WordPress's own items.
* Move pages and pins up and down from their menu, without dragging. Screen readers hear the new position.
* The open page is highlighted once, in the page tree; Recent leaves out pinned pages and the open page.
* In workspace mode, the command palette shows only Tinta's commands.
* Better contrast for secondary text in the sidebar.
* The default role setting is sanitized, and the readme explains how to build the JavaScript from its sources.

= 0.1.0 =
First release: a private team wiki inside WordPress, written in the block editor. Requires WordPress 7.1 and PHP 8.2 or later.

* Pages inside pages, up to five levels deep, in a sidebar tree you can drag to reorganize.
* The block editor with a focused set of blocks, plus Tinta's own Callout and Page link.
* Saves as you type. One person edits a page at a time; others see who is editing.
* Notes on blocks, with replies, mentions and resolve.
* Pinned and recent pages, emoji page icons, and ⌘K (Ctrl+K) to find any page.
* Two roles: Members read and write every page, Viewers only read.
* Workspace mode, on by default: the site becomes private and everyone lands in the workspace after logging in.
* A setup wizard that opens on activation, with optional sample pages.
* Follows each person's admin color scheme. Works on mobile, in right-to-left languages, and on multisite.
* Private by design: pages are never public, and Tinta sends no data anywhere.
