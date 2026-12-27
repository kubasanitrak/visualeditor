# How to: run, update and deploy

Practical steps for keeping a Visual Editor site working, locally and live.
The short version: **after every update, run the installer.** It applies
whatever database changes are new and skips the rest.

Contents

1. [After every update: run the installer](#1-after-every-update-run-the-installer)
2. [Migration log](#2-migration-log)
3. [First local install (MAMP)](#3-first-local-install-mamp)
4. [Admin accounts and passwords](#4-admin-accounts-and-passwords)
5. [First deploy to a live server](#5-first-deploy-to-a-live-server)
6. [Updating a live site](#6-updating-a-live-site)
7. [Moving content between local and live](#7-moving-content-between-local-and-live)
8. [Writing a new migration (developers)](#8-writing-a-new-migration-developers)
9. [Compiling the CSS (developers)](#9-compiling-the-css-developers)
   and [choosing component variants](#choosing-component-variants-setup),
   [importing design tokens](#importing-design-tokens) and the
   [Figma convention](#figma-convention-for-designers)
10. [Removing the editor from a site](#10-removing-the-editor-from-a-site)
11. [Troubleshooting](#11-troubleshooting)
12. [Backups](#12-backups)

---

## 1. After every update: run the installer

Do this whenever the code changes: after `git pull`, after merging a branch,
or after uploading a new `admin/` folder to a live site.

**Locally**, open in the browser:

```
http://localhost:8888/visualeditor/admin/install.php
```

or run it from the project folder with MAMP's PHP (the system `php` on this
Mac is 7.4 and too old):

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/install.php
```

**Live**: log in and open the **Update** link in the editor bar (or
`/admin/update.php`), see [Updating a live site](#6-updating-a-live-site).
The browser installer itself only answers on localhost. A logged-in owner
sees the same Update link locally when migrations are pending.

What it prints:

- `skip 001_init (already applied)`: nothing to do for that one.
- `apply 003_redirects (1 statements)`: a new change was applied.
- `Database is up to date.`: everything was already in place.
- `FAILED …`: nothing after that migration ran. Fix the cause and run it again;
  migrations that already succeeded stay applied.

Running it twice is harmless. It never deletes content and never overwrites
an existing admin account.

## 2. Migration log

Every database change, in order. When a migration is added, add a row here.

| Migration        | Since          | What it does                                                                 | Notes |
|------------------|----------------|------------------------------------------------------------------------------|-------|
| `001_init`       | Phase 0        | Creates `media`, `pages`, `components`, `items`, `settings`, `users`.        |       |
| `002_seed_demo`  | Phase 0        | Inserts the demo pages (home, about, 404), demo images and theme settings.   | Runs on **any** empty database, live included. See [first deploy](#5-first-deploy-to-a-live-server). |
| `003_redirects`  | Phase 1 (gaps) | Creates `redirects`: old page addresses send visitors to the new one (301).  | Without it the site still works, but renamed pages lose their old address. |
| `004_palette_tokens` | Phase 2    | Switches the demo dark band (item 12) from raw colours to palette colours (`dark` / `light`). | Only touches that item, and only if it still has the original demo colours. Without it the band looks the same but ignores palette changes. |
| `005_login_attempts` | Phase 4    | Creates `login_attempts`: counts failed logins (hashed, deleted after a day). | Without it login works, but guessing passwords is not limited. |

To see what a database already has, look at the `schema_migrations` table in
phpMyAdmin: one row per applied migration.

## 3. First local install (MAMP)

1. Start MAMP (Apache on **8888**, MySQL on **8889**, document root
   `/Users/kuba/Sites_MAMP`, PHP 8.2).
2. In phpMyAdmin, create the database `visualeditor00_DB` with collation
   `utf8mb4_unicode_ci`.
3. Copy `config/config.example.php` to `config/config.php` and fill in the
   database (`127.0.0.1`, port `8889`, `root` / `root`), `debug => true`,
   and the admin email + password hash (see [section 4](#4-admin-accounts-and-passwords)).
   For development also set `library_path` to your checkout of the
   component bank (`visualeditor_lib`).
4. Run the installer ([section 1](#1-after-every-update-run-the-installer)).
   It creates the tables, the demo content and the admin account.
5. Open http://localhost:8888/visualeditor/ for the site and
   http://localhost:8888/visualeditor/admin/ to log in.
6. New project only: pick its component variants with the setup tool
   ([section 9](#choosing-component-variants-setup)).

## 4. Admin accounts and passwords

There is no password screen yet, so accounts are handled with a hash.
Passwords are never stored in plain text, only as a `password_hash()` value.

**Make a hash** (replace the password; run it in Terminal, not on a shared screen):

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php -r "echo password_hash('the-new-password', PASSWORD_DEFAULT), PHP_EOL;"
```

**First account**: put the email and the hash into `config/config.php`
under `admin`, then run the installer. It creates the account only if that
email does not exist yet.

**Change a password**: changing the hash in `config.php` does nothing for an
account that already exists. Instead, in phpMyAdmin run:

```sql
UPDATE users SET password_hash = 'PASTE-THE-HASH-HERE' WHERE email = 'owner@example.com';
```

**Add another account**: same idea, with an insert:

```sql
INSERT INTO users (email, password_hash) VALUES ('second@example.com', 'PASTE-THE-HASH-HERE');
```

**Remove an account**: `DELETE FROM users WHERE email = '…';`

Changing a password (or removing an account) logs that account out
everywhere at once.

**Login limit**: after 10 wrong passwords from one internet address within
15 minutes, or 100 for one account within an hour, the login refuses more
tries until the time shown has passed. A correct login clears the count. To
unlock at once, in phpMyAdmin:

```sql
DELETE FROM login_attempts;
```

The limits are in `admin/lib/throttle.php`. If the hosting puts a proxy in
front of PHP, all visitors may share one address: then somebody else's wrong
passwords can lock you out for those 15 minutes too. The limit does not
replace a long, unique password.

The login page is `/admin/` (it forwards to `admin/login.php`). After
logging in, the editor bar appears at the bottom of every page.

## 5. First deploy to a live server

**The host needs:** PHP 8.1 or newer (tested: 8.4) with `pdo_mysql`,
`mbstring`, `json` and `dom` (cleans SVG uploads); `gd` is optional
(thumbnails; without it the editor shows the full images). MySQL 5.7+ or
MariaDB 10.5+. Apache with `mod_rewrite` and `.htaccess` allowed
(`AllowOverride All`); most shared hosting has all of this. FTP access
and phpMyAdmin (or SSH) for the database.

**On your machine** (MAMP's PHP; commit your work first):

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/build.php
```

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/db.php export --with-users --gz
```

The first command builds the upload package: `build/visualeditor-<date>-<commit>/`
and a `.zip` of it, with only what the server needs (site, admin core,
`config/config.example.php`, `uploads/demo/`, this manual), taken from the
files committed in git. It leaves out `config/config.php`, your uploads,
the developer tools (`admin/tools/`), SCSS sources and the rest of
`docs/`. It refuses to build when there are uncommitted changes (`--force`
builds anyway, the name then ends in `-dirty`), when `site/css/site.css`
is older than its SCSS (recompile first, [section 9](#9-compiling-the-css-developers))
or when a PHP file has a syntax error. `config/build.json` in the package
records the commit and date (the folder is not served). Options:
`--site-only` (no `admin/`: a site with the editor removed, see
[section 10](#10-removing-the-editor-from-a-site)), `--no-zip`.

The second command writes your local content to `build/db/<database>-<date>.sql.gz`
([section 7](#7-moving-content-between-local-and-live)). `--with-users`
takes your admin account along, so you log in on live with your local
password; leave it out if you create the account on live instead.

**On the server:**

1. **Upload the package by FTP**: the *contents* of the `build/visualeditor-…`
   folder into the site's web folder (or upload the zip and unzip it in
   the host's file manager). Include the dot-file `.htaccess`; some FTP
   clients hide dot-files, so check it arrived.
2. **Upload your media**: your local `uploads/` folder into `uploads/` on
   the server (except `uploads/.htaccess`, which the package has). Fonts
   live in `uploads/fonts/`, logos and images in dated folders.
3. **Make `uploads/` writable** by PHP: permissions 755, or 775 if
   uploads fail (it depends on the host). The folders inside too.
4. **Create the database** in the hosting panel, collation
   `utf8mb4_unicode_ci`, with a user that has all rights on it.
5. **Create `config/config.php`** from `config/config.example.php` (copy it
   locally, edit, upload): the live database name, user, password, host
   (usually `localhost`), port (usually `3306`), `debug => false`. The
   `admin` block is only used by the installer (below); with
   `--with-users` you can leave it as it is. `base_url` stays `null`
   unless the site lives somewhere unusual. Never upload your local
   `config.php`.
6. **Fill the database**: phpMyAdmin → the new database → *Import* →
   choose the `.sql.gz` from `build/db/` → *Import*. It holds the
   migration log too, so live is up to date in one step.
   *Starting empty instead* (no local content): run the installer over SSH
   (`php admin/install.php`): it creates the tables, the demo pages
   (`002_seed_demo`; delete or edit them afterwards) and the admin account
   from `config.php`.
7. **Check** ([checklist below](#after-a-deploy-checklist)).

### After a deploy: checklist

- The home page and one more page open; an unknown address shows the 404
  page (this tests `.htaccess` and `mod_rewrite`).
- Images, fonts and the logo show (`uploads/` arrived).
- `/config/config.php` in the browser is refused (403), not downloaded.
- `/admin/` → log in → edit something small, reload: it stayed. Upload an
  image: it works (`uploads/` writable).
- Turn on HTTPS in the hosting panel if it is not on yet. Login works
  without it, but the password and the login cookie then travel
  unencrypted (over HTTPS the cookie is marked secure automatically).

## 6. Updating a live site

1. Upload the changed files by FTP; a fresh package (`build.php`, see
   section 5) holds them all, and you can upload just the folders that
   changed. For an editor update that is usually
   the whole `admin/` folder (replace it), plus any changed files in `site/`,
   `index.php` or `.htaccess`. After a style change that means the compiled
   `site/css/site.css` ([section 9](#9-compiling-the-css-developers)); the
   server never compiles SCSS. After running setup, upload `site/components/`,
   `site/js/`, `site/project.json` and `site/css/site.css`. Never overwrite `config/config.php` or
   `uploads/`.
2. Log in on the live site. When the uploaded editor code is newer than the
   database, the editor bar shows a red **Update** link. Open it, or go
   straight to `/admin/update.php`.
3. The Update page shows the editor code version, the version recorded in the
   database and the database changes (migrations) still to apply. Press
   **Back up and update**: it saves a backup of the whole database to
   `config/backups/` (the 5 newest are kept; the folder is never served to
   the web) and applies the migrations in order.
   - *The backup could not be written*: PHP cannot write into `config/`.
     Make it writable in the FTP client, or export the database in
     phpMyAdmin yourself, tick **I have my own backup** and press the
     button again.
   - *Migration … failed*: the ones before it stay applied. Note the message,
     restore the backup if the site misbehaves ([section 12](#12-backups)),
     and fix the cause.
   - *Database was updated by newer editor code*: older files were uploaded
     over newer ones. Upload the newer `admin/` folder again.
4. Reload the site and check that editing still works.

With SSH, `php admin/install.php` in the site folder does the same without
the backup. Without the Update page (very old sites, or `admin/` removed),
apply migrations by hand in phpMyAdmin: for each missing one, in order, run
the SQL of `admin/migrations/NNN_name.sql`, then record it:

```sql
INSERT INTO schema_migrations (version) VALUES ('003_redirects');
```

### Versions and releases (developers)

The admin core version is `VE_CORE_VERSION` in `admin/version.php`
(MAJOR.MINOR.PATCH). The database remembers which version last updated it
(setting `core`), so the Update page knows when new code arrived.

To release an editor update to live sites:

1. Raise `VE_CORE_VERSION` (PATCH for fixes, MINOR for features or a new
   migration, MAJOR when an update needs manual steps) and add a row to the
   changelog below.
2. Commit, then `php admin/tools/build.php`. The package is named
   `visualeditor-<version>-<date>-<commit>` and `config/build.json` records
   the version. The build notes when `admin/` changed after the last bump.
3. On each site: upload `admin/` (replace the folder) and any changed
   `site/` files, then run the Update page (above).

| Version | Date         | Changes                                                                 |
|---------|--------------|-------------------------------------------------------------------------|
| 0.4.0   | Dec 8, 2026  | First numbered version: Update page, version record (no new migration). |
| 0.5.0   | Dec 27, 2026 | Security: login limit (migration `005`), a password change ends other sessions, safer links, SVGs and uploads. Everyone logs in once more after this update. Also upload `index.php` and `uploads/.htaccess`. |
| 0.6.0   | Dec 27, 2026 | Backups page (full download) and a daily database backup on the server (no new migration). |

## 7. Moving content between local and live

Content lives in two places: the **database** (pages, text, settings,
reusable components, a header/footer built from blocks) and the
**`uploads/` folder** (images, videos, fonts, logo). Always move both
together, and in the same direction.

On your machine the tool `admin/tools/db.php` does the database side
(MAMP's PHP); on live, phpMyAdmin does it. A dump holds only this site's
tables, so other software sharing the live database is never touched.

**Local → live** (you built or changed the site locally):

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/db.php export --gz
```

1. The export goes to `build/db/<database>-<date>.sql.gz`. It warns about
   links to `http://localhost…` in the content: fix those in the editor
   (link to the page instead) and export again.
2. **Admin accounts are not in it** (unless `--with-users`), so importing
   it keeps the live passwords.
3. On live, phpMyAdmin → the site's database → *Import* → the file →
   *Import*. The site's tables are replaced; the live admin accounts stay.
4. Upload `uploads/` by FTP (new files are enough; never overwrite
   `uploads/.htaccess`).

**Live → local** (the owner edited the live site; you want it locally):

1. On live, phpMyAdmin → the site's database → *Export* → *Quick*, format
   SQL → *Export*. (Big site: *Custom* → compression *gzipped*.)
2. Download `uploads/` from live by FTP into your local `uploads/`.
3. Import locally:
   ```bash
   /Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/db.php import ~/Downloads/live_db.sql --keep-users
   ```
   It asks you to type the local database name to confirm. It first
   writes a full backup of the local database to `build/db/…-before-import-….sql.gz`
   (restore it with `db.php import <backup> --yes`). `--keep-users` keeps
   your local admin accounts; without it the live accounts come along and
   you log in with the live password. `USE` / `CREATE DATABASE` lines in a
   phpMyAdmin export are skipped, so it always lands in the local database.
4. If your local code is newer, the tool lists the migrations the imported
   database lacks: run the installer
   ([section 1](#1-after-every-update-run-the-installer)).

**Order when code and content both change:** upload the new code first
and apply its migrations on live (section 6), then import content that
was exported from a database with the same migrations. An older dump
imported into newer code works too; run the installer after it.

**Rules:** never edit the same site on both sides at once (an import
replaces everything, it does not merge). The dumps in `build/db/` contain
the whole site and, with `--with-users`, password hashes: keep them out
of shared folders and email. `build/` is ignored by git.

## 8. Writing a new migration (developers)

1. Create the next file, e.g. `admin/migrations/004_page_drafts.sql`.
   Numbers are three digits, applied in sort order.
2. Write plain SQL. One statement per `;` at the end of a line. Use
   `CREATE TABLE IF NOT EXISTS` and similar where possible so a re-run
   cannot fail.
3. Avoid double quotes inside JSON string values in SQL seeds (an escaped
   `\"` breaks the JSON). Use unquoted HTML attributes, or seed from PHP.
4. **Never edit a migration that has been applied anywhere.** Fix mistakes
   with a new migration.
5. Run the installer locally and check the output.
6. **Add a row to the [migration log](#2-migration-log)** with what it does
   and what happens on a site that does not have it yet.
7. If the site code (`site/`, `index.php`) depends on the new table, make it
   cope with the table missing, as `ve_redirect_target()` does. The site
   must never break because a live database is one migration behind.

## 9. Compiling the CSS (developers)

The site loads one stylesheet, `site/css/site.css`, compiled from the SCSS
in `site/scss/` on the developer's machine. The compiled file is committed
and uploaded like any other file; the server needs no build step.

```
site/scss/
  main.scss          entry point; order = CSS order
  _type.scss         text styles (Display, H1–H6, Lead, Body, Small): one map
                     for their defaults, elements and .type-* classes
  _tokens.scss       design tokens as CSS custom properties (+ dark mode)
  _base.scss         reset + element defaults
  _components.scss   installed component variants (generated by setup, Phase 2b)
  _library.scss      the predefined style classes the editor offers
```

**Tool: Dart Sass**, the standalone version (no Node). On a Mac with
Homebrew: `brew install sass/sass/sass`, then check `sass --version` shows
1.x. The old Ruby Sass (`/usr/local/bin/sass`, version 3.x) cannot compile
this SCSS; if `which sass` points there, call Dart Sass by its full path
(`/opt/homebrew/bin/sass`).

**Compile** from the project folder:

```
sass --no-source-map --load-path=site/scss site/scss/main.scss site/css/site.css
```

While working on styles, add `--watch` to recompile on every save. Reload
the page: `layout.php` adds the file's modification time to the URL, so
browsers fetch the new CSS.

**Rules:**

- Edit the `.scss` files, never `site/css/site.css` (it is overwritten).
- Values the owner or a token import can change are CSS custom properties
  (in `_tokens.scss`, overridden by the global settings at runtime). SCSS
  variables are only for structure and breakpoints; changing one needs a
  recompile.
- A new style class: add it to `_library.scss`, add its manifest entry in
  `site/styles.manifest.json`, recompile.
- Commit the `.scss` change and the compiled `site.css` together.
- Text styles: each style has `--type-<style>-family|size|weight|line|tracking|color`.
  Change a default in the `$styles` map in `_type.scss`. The choices the
  owner sees in Site > Typography are in the manifest (`theme.type`); write a
  default the same way as its choice (e.g. `-0.03em`, `0.95`) so the editor
  recognises it, otherwise it shows as "Custom".
- Responsive layout uses container queries: a row reads its **section's**
  width, anything inside a column reads that **column's** width (so a
  module in a narrow column adapts like it would on a phone). The widths
  are `$cq-medium` (720px: 3–4 columns become 2, "Stack sooner" rows
  stack) and `$cq-narrow` (480px: rows stack, 1/3–2/3 widths go full) at
  the top of the layout part of `_library.scss`. "Show on" (larger / small
  screens only) is a screen size: `$bp-mobile` in
  `core/settings/_breakpoints.scss`; the editor keeps such items visible,
  faded and hatched, so they stay selectable (its 40rem is in `editor.css`).
  To check a layout, narrow the browser window (a preview switch is
  planned for later).

### Choosing component variants (setup)

Header, menu button, navigation and footer come from the shared component
bank (`visualeditor_lib`, a separate git repo). Each project picks the
variants it uses with the setup tool, before editing starts. Setup copies
them into the project, so the live site never needs the bank.

1. In `config/config.php`, set `library_path` to the bank folder. Dart Sass
   is found automatically; set `sass_path` only if it is somewhere unusual.
2. Open http://localhost:8888/visualeditor/admin/tools/setup.php (localhost
   only), tick the variants and press *Install selected*. Tick more than one
   in a family to let the owner switch between them later. Or from the
   project folder with MAMP's PHP:
   ```
   /Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/setup.php
   /Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/setup.php install header/sticky menu-button/x nav/inline footer/default
   ```
   The first lists the bank (`*` = installed); the second installs exactly
   that set.
3. Setup then:
   - copies each variant and its family base into `site/components/<family>/`
     and removes families and variants that are no longer ticked;
   - copies the bank's SCSS tools into `site/scss/core/`. The breakpoints
     file `site/scss/core/settings/_breakpoints.scss` is copied only once,
     so you can tune it per project (then recompile);
   - writes `site/project.json` (what is installed, from which bank commit),
     `site/scss/_components.scss` and `site/js/components.js`;
   - copies GSAP to `site/js/vendor/` when a chosen variant needs it;
   - recompiles `site/css/site.css`.
4. Commit the result and upload it like any other change
   ([section 6](#6-updating-a-live-site)).

**Updating variants from the bank:** pull the bank, then run
`setup.php update` (or press *Install selected* again with the same ticks).
Installed variants are pinned: a change in the bank reaches a site only
when you run setup for it.

Never edit files in `site/components/` or the generated
`_components.scss` / `components.js`; setup overwrites them. Change the
variant in the bank instead.

**What the owner can change** in a variant is declared in its
`family.json` / `variant.json` (`tokens` and `options`; format in the
bank's README). Tokens with `choices`, and colours, appear in the Site
panel. Free-value tokens without choices (`length`, `duration`, `easing`,
`angle`, `number`, e.g. the menu link stagger or the social icon size)
are set only by a token import; a value outside the choices shows as
"Custom" in the panel. Owner values are stored in the settings key
`components`; a value that no longer fits its token (after a bank change)
is ignored, and the variant's default from its SCSS applies.

### Fonts

The owner uploads fonts in **Site > Typography > Uploaded fonts**: woff2
files only, one per weight and style (Regular, Italic, Bold…), or one
variable font file for all weights. The family name, weight and style are
guessed from the file name and can be corrected before uploading. Files go
to `uploads/fonts/`, so a deploy or backup of `uploads/` includes them; the
site writes the `@font-face` rules itself and loads nothing from font
services. TTF or OTF files must be converted to woff2 first (e.g. with
`woff2_compress` from Homebrew's `woff2` package). Check that the font's
licence allows use on the web.

Deleting a font family puts the text styles that used it back on their
default font.

### Logos and SVG files

The owner sets the logo in the editor (Site → Header & footer). An SVG
logo is inlined into the page, so it takes the header's text colour and
blend mode; draw it with `currentColor` (or a single colour) for that.
Every SVG upload is cleaned first: scripts, event handlers, links, embedded
images, `<style>` blocks and anything that points outside the file are
removed. Export SVGs with **presentation attributes** (Figma's default; in
Illustrator: *Styles: Presentation Attributes*), otherwise colours set in a
`<style>` block are lost.

### Header and footer built from blocks

Site → Header & footer → *Header layout* / *Footer layout*:

- **Template**: the installed header/footer variant (setup tool), styled
  in Site → Style.
- **Built from blocks**: the owner arranges it on the page like a section
  (rows, columns, text, buttons, images, reusable components). The first
  switch creates starter blocks: logo & site name plus the top menu, or
  copyright text plus the footer menu and social links. Switching back to
  Template keeps the blocks for later.

Two items exist for this (also usable on pages): **Menu** (top menu,
footer menu or social links; the links themselves are edited in Site →
Navigation) and **Logo & site name** (logo, title and tagline from Site →
Header & footer). The top menu uses the installed nav variant and menu
button, so it folds on small screens as in the template header; without a
nav variant it is a plain list.

The blocks are stored as items of a hidden page (`_header` / `_footer`,
status draft, never routed or listed). The region renders on every page
as `<header|footer class="ve-region" data-ve-region>` with
`display: contents`, so a section set to Position › Sticky sticks to the
whole page. A page's *Hide header/footer* setting hides them too. The last
section of a region cannot be deleted (switch to Template instead).
Removing `admin/` keeps them working: rendering is site code.

### Importing design tokens

A designer's tokens (W3C Design Tokens / DTCG JSON, e.g. a Figma variables
export) restyle the whole site in one go: palette, typography, buttons,
the installed header/menu/footer variants and the breakpoints. Run it
locally, then deploy as usual (the values live in the database; see
section 7 to move them).

```
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/import-tokens.php tokens.json
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/import-tokens.php light.json dark.json
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/import-tokens.php tokens.json --apply
```

Without `--apply` it only lists what would change (old -> new, with the
token path), what to check (tokens it could not use and why, or a guess
it made), and the tokens that match no setting. Run it again with `--apply` to write. Importing the
same file twice changes nothing the second time.

How tokens are matched (names are case-insensitive; spaces and
underscores count as dashes; a first level that matches nothing, such as
a Figma collection name, is skipped):

| Token path | Sets |
|---|---|
| `color/<bg\|text\|muted\|accent\|light\|dark>` | palette colour (Site → Style) |
| `font/body`, `font/display` | font roles: `sans`, `serif`, `mono` or an **uploaded** family name |
| `type/<style>/<family\|size\|weight\|line-height\|letter-spacing\|color>`, or `type/<style>` as one typography token | text styles `display`, `h1`–`h6`, `lead`, `body`, `small` |
| `button/<bg\|text\|border\|hover-bg\|hover-text\|focus\|border-width\|weight\|radius>`, `radius/media`, `radius/input`, `animation/duration` | Site → Style options |
| `<family>/<token>`, e.g. `header/pad-y`, `header/logo-h`, `nav/bg`, `nav/ease`, `menu-button/color`, `footer/pad-y` | component tokens (names in each variant's `variant.json` / `family.json`) |
| `breakpoint/<mobile\|tablet\|wide>` | `site/scss/core/settings/_breakpoints.scss`: **recompile the CSS** afterwards and commit it |

- **Modes:** a group or a file named *light* / *dark* is that colour mode.
  Only the palette colours Background, Text and Muted have a dark value;
  other tokens use their light value.
- **Colours** of buttons, text styles and components must be palette
  colours: alias them (`{color.accent}`, best) or use the exact hex of a
  palette colour, as it is after this import (an export that resolved its
  aliases still works when the designer changed the palette). When two
  palette colours share a hex (the default Background and Light do), the
  first is used and the import says so: alias the variable instead.
  Transparency is not supported in the palette.
- **Font weights** are numbers (600) or Figma style names ("Semi Bold",
  "ExtraBold", "Bold Italic": the italic is ignored).
- **Aliases** (`{group.token}`) are followed, also into primitives the
  site does not use directly.
- **Units:** a bare number is px. Text sizes and breakpoints in px are
  converted to rem; line height in % becomes a number (150% -> 1.5),
  letter spacing in % becomes em (-2% -> -0.02em); a duration as a bare
  number is ms; `cubicBezier` arrays become `cubic-bezier()`.
  Figma has one number type, so some exporters write every number as
  `{value, unit: "px"}` and a bézier as the string `"[0.2,0.7,0.2,1]"`.
  Where px is not the value's own unit (weight, line height, letter
  spacing, duration, number, angle) the import reads that px as the bare
  number: line height 0.95px is 0.95, letter spacing -3px is -3 %,
  a duration 40px is 40ms. A px length that equals an em or rem choice
  at 16px (25.6px = 1.6em) becomes that choice.
- Values outside the editor's choices are kept exactly and show as
  "Custom" in the Site panel; picking a choice there replaces them.
- **Fonts** are not uploaded by the import: upload the woff2 files first
  (above), then import.

### Figma convention (for designers)

Start every design from the site's own tokens, so the names already match:

```
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/import-tokens.php --export=site.tokens.json
```

This writes `site.tokens.json` (light mode) and `site.tokens.dark.json`
(the same set; only Background, Text and Muted differ), with the current
values of this site and its installed header/menu/footer variants.
Colours are written as DTCG colour objects (`colorSpace`, `components`,
`hex`): Figma's variables import turns a plain hex string into a *string*
variable that cannot fill a shape. Hand both files to the designer and
import them into one collection, one file per mode (rename the modes
Light and Dark).

In Figma:

- **One collection, modes Light and Dark,** holding everything, named
  exactly as in the starter file. The slashes are Figma's groups:
  - **Palette:** `color/bg`, `color/text`, `color/muted` (these three differ
    per mode), `color/accent`, `color/light`, `color/dark` (the same in both
    modes). The site has exactly these six colours; other colour names are
    ignored.
  - **Everything else:** `font/*`, `type/<style>/*`, `button/*`, `radius/*`,
    `animation/duration`, `header/*`, `nav/*`, `menu-button/*`, `footer/*`,
    `breakpoint/*`.
- **Why one collection:** Figma exporters may write an alias to a variable
  in *another* collection as an internal ID (`{VariableID:5308:1071}`)
  instead of its name. The import cannot resolve that, keeps the current
  value and says so. Split the palette into its own collection only with
  an exporter that writes names.
- **Primitives** (a raw colour scale, spacing steps…) may be aliased from
  the tokens above; primitives themselves are not imported. Keep them in
  the same collection, or export them in the same run with an exporter
  that writes alias names: an alias across collections written as an ID
  is not resolved.
- **Colours** of buttons, text styles and the header/menu/footer must alias
  a palette colour (`color/accent`), never a raw colour.
- **Text styles:** create Display, H1–H6, Lead, Body and Small and bind
  their font family, size, weight, line height and letter spacing to the
  `type/<style>/*` variables. Sizes are the **desktop** size: on the site
  the larger styles shrink fluidly on small screens, keeping the same
  proportion. Line height is a multiplier (1.2; a number above 4 counts
  as px), letter spacing is in % (as in Figma).
- **Fonts:** `font/body` and `font/display` hold the family name. Upload
  the woff2 files of those families to the site (Site → Typography) before
  importing. Text styles point at `{font.display}` or `{font.body}`, not at
  a family directly, so changing a font role restyles every text style
  that uses it.
- Tokens the site does not know (shadows, a spacing scale…) are listed as
  "No matching setting" and skipped. Nothing breaks.

Back from the designer, export the variables as DTCG JSON again (one file
per mode; the dark one needs "dark" in its file name), then run the import
**without** `--apply` and read the list before applying.
Importing an unchanged starter file reports "No changes".

## 10. Removing the editor from a site

When a project ends, remove the `admin/` folder. The site keeps rendering
from the database exactly as before; the login, the editor and the API are
gone.

1. **Back up**: export the whole database in phpMyAdmin (Export) and download
   `uploads/`. Keep a copy of the `admin/` folder too, or note its version
   (`admin/version.php`), in case the editor comes back.
2. **Delete `admin/` on the server. Do not just rename it**: a renamed folder
   is still reachable, so its login page would keep answering at the new
   address.
3. **Clean up what only the editor used** (recommended: these hold email
   addresses and password hashes):
   - `config/backups/`: delete the folder.
   - the `admin` block in `config/config.php`: delete it.
   - the accounts, in phpMyAdmin: `DELETE FROM users;`
4. **Check**: the home page, one more page and an unknown address (the 404
   page) look as before, and `/admin/` shows the 404 page.

**Keep** the rest: the database with its other tables, `uploads/`, `site/`,
`index.php`, `.htaccess` and `config/config.php`. The site still needs PHP
and the database, so the hosting has to stay as it is.

A site that never had the editor, or a clean re-upload without it:
`php admin/tools/build.php --site-only` ([section 5](#5-first-deploy-to-a-live-server)).

**Bringing the editor back**: upload `admin/` again (the same version or
newer) and add an account ([section 4](#4-admin-accounts-and-passwords),
*Add another account*) if you deleted them. Log in; if the bar shows
**Update**, run it ([section 6](#6-updating-a-live-site)).

**Quick check while developing** (on your machine only): rename `admin/` to
`_admin/`, reload the site, then rename it back.

## 11. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `Database error … Run admin/install.php` on the site | Tables missing (new database) | Run the installer. |
| `Cannot connect to the database` from the installer | Wrong values in `config/config.php`, or MySQL not running | Check host, port, name, user, password; start MAMP. |
| `Installer is available on localhost only.` | Opened `install.php` on the live server | Log in and use `/admin/update.php` ([section 6](#6-updating-a-live-site)). |
| Red **Update** link in the editor bar | New editor code is on the server, its database changes are not | Open it and press **Back up and update** ([section 6](#6-updating-a-live-site)). |
| **Version mismatch** in the editor bar | Older `admin/` files were uploaded over newer ones | Upload the newer `admin/` folder again. |
| PHP syntax errors when running the installer from Terminal | System `php` (7.4) instead of MAMP's | Use `/Applications/MAMP/bin/php/php8.2.0/bin/php`. |
| Login says *Wrong email or password* for a known account | Hash in `config.php` changed after the account existed | Update the hash in the `users` table ([section 4](#4-admin-accounts-and-passwords)). |
| Login says *Too many attempts* | 10 wrong passwords from one address in 15 minutes (or 100 for one account in an hour) | Wait the minutes shown, or in phpMyAdmin run `DELETE FROM login_attempts;` ([section 4](#4-admin-accounts-and-passwords)). |
| Uploads fail with *not writable* | `uploads/` permissions on the server | Make it writable by PHP (755 or 775). |
| Uploads fail with *too large* | PHP limits `upload_max_filesize` / `post_max_size`, or `upload_max_mb` in config | Raise the limit in the hosting panel or `config.php`. |
| Old page address shows 404 instead of redirecting | `003_redirects` not applied on that database | Apply it ([section 6](#6-updating-a-live-site)). |
| phpMyAdmin import: *file too large* | Its upload limit | Export with `--gz` (5–10× smaller); or raise the limit in the hosting panel. |
| phpMyAdmin import: *Unknown collation utf8mb4_0900_ai_ci* | A dump made by MySQL 8's phpMyAdmin, imported into MariaDB | Import with `db.php`, or replace `utf8mb4_0900_ai_ci` with `utf8mb4_unicode_ci` in the file; `db.php export` already writes it that way. |
| `db.php import` stops: *Cannot add foreign key constraint* | The file holds only some of the site's tables | Restore the backup it names (`db.php import <backup> --yes`) and export the whole database. |
| Links on live go to `localhost` | Absolute local links typed into text | Change them to page links in the editor; `db.php export` lists them. |
| Live login fails after an import | The dump carried other admin accounts (`--with-users`, or a phpMyAdmin export) | Log in with the password from the source site, or import again with `--keep-users` / without `--with-users`. |
| Editor bar missing after login | Old cached page, or `admin/` folder missing | Reload; check `admin/bootstrap.php` exists. |

## 12. Backups

The content lives in the database and in `uploads/`; a backup needs both.

**Full backup, by hand.** Log in, open **Site → Backups** (or
`/admin/backup.php`) and press **Download full backup**. You get one zip with
`database.sql` and the `uploads/` folder. Do it before bigger changes and
about once a month, and keep the file somewhere other than the hosting. Keep
it private: it holds the login accounts (passwords only as hashes). It does
not hold `config/config.php` or the site's code. Over 4 GB, download
`uploads/` by FTP instead.

**Database backups on the server, automatic.** Before the first change of
each day the editor saves the database to `config/backups/` (14 kept), and
the Update page does so before every update (5 kept). The Backups page lists
them for download. They help against a mistake in the texts, not against
losing the server, and they do not contain uploaded files. If PHP cannot
write into `config/`, the page says so; editing goes on without them.

**Restore on the live site**

1. Download a full backup first: restoring replaces everything written since.
2. phpMyAdmin → the site's database → **Import** → `database.sql` from the
   zip, or a `.sql.gz` from the server as it is.
3. Upload the zip's `uploads/` folder over the one on the server by FTP
   (after a database-only backup: skip this; files deleted since then stay
   missing).
4. Log in with the password from the time of the backup. If the editor bar
   shows **Update**, run it.

**Restore or look at it locally**: unzip, then
`php admin/tools/db.php import database.sql` (add `--keep-users` to keep your
local account) and copy `uploads/`. See [section 7](#7-moving-content-between-local-and-live).

**On a new server**: do the first deploy ([section 5](#5-first-deploy-to-a-live-server))
with `database.sql` and `uploads/` from the backup.
