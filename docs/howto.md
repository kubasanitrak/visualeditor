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

**Live**: see [Updating a live site](#6-updating-a-live-site). The browser
installer only answers on localhost, so live needs SSH or phpMyAdmin.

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

The login page is `/admin/` (it forwards to `admin/login.php`). After
logging in, the editor bar appears at the bottom of every page.

## 5. First deploy to a live server

Target: PHP 8.4, MariaDB 10.5, Apache with `mod_rewrite`.

**Build the upload package first** (on your machine, MAMP's PHP):

```bash
/Applications/MAMP/bin/php/php8.2.0/bin/php admin/tools/build.php
```

It writes `build/visualeditor-<date>-<commit>/` and a `.zip` of it: only
what the server needs (site, admin core, `config/config.example.php`,
`uploads/demo/`, this manual), taken from the files committed in git. It
leaves out `config/config.php`, your uploads, the developer tools
(`admin/tools/`), SCSS sources and the rest of `docs/`. It refuses to
build when there are uncommitted changes (`--force` builds anyway, the
name then ends in `-dirty`), when `site/css/site.css` is older than its
SCSS (recompile first, [section 9](#9-compiling-the-css-developers)) or
when a PHP file has a syntax error. `config/build.json` in the package
records the commit and date (the folder is not served). Options:
`--site-only` (no `admin/`: a site with the editor removed, see
[section 10](#10-removing-the-editor-from-a-site)), `--no-zip`.

1. **Upload the package by FTP**: the contents of the `build/…` folder
   (or unzip it on the server if the host's file manager can). Then copy
   your `uploads/` folder over (except `.htaccess`, which is in the
   package), unless you start empty.
2. **Create the live database** in the hosting panel (collation
   `utf8mb4_unicode_ci`).
3. **Create `config/config.php` on the server** from `config.example.php`:
   live database name, user, password, host (usually `localhost`), port
   (usually `3306`), `debug => false`, and the admin email + hash.
   Leave `base_url` as `null` unless the site lives somewhere unusual.
4. **Fill the database.** Pick one:
   - **Start from your local content (recommended).** Export the local
     database in phpMyAdmin and import it on live
     ([section 7](#7-moving-content-between-local-and-live)). It already
     contains `schema_migrations`, so live is up to date in one step.
   - **Start empty** with the installer (needs SSH, see section 6). Note
     that `002_seed_demo` puts the demo pages in; edit or delete them in
     the editor afterwards.
5. Make sure `uploads/` is **writable** by PHP (permissions 755 or 775,
   depending on the host), or uploads will fail.
6. Open the site, then `/admin/`, log in, and edit something small to check
   saving works.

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
2. Check the [migration log](#2-migration-log) for migrations the live
   database does not have yet (compare with its `schema_migrations` table).
3. Apply them, one of two ways:
   - **With SSH**: `cd` to the site folder and run `php admin/install.php`.
   - **Without SSH (phpMyAdmin only)**: for each missing migration, in order,
     open `admin/migrations/NNN_name.sql`, paste its SQL into phpMyAdmin's
     SQL tab and run it. Then record it, so the installer knows later:
     ```sql
     INSERT INTO schema_migrations (version) VALUES ('003_redirects');
     ```
4. Reload the site, log in, and check that editing still works.

A live-friendly installer (run from the browser once logged in) is planned
for Phase 4 (*admin core versioning + update mechanism*). Until then, use
the steps above.

## 7. Moving content between local and live

Content lives in two places: the **database** (pages, text, settings) and
the **`uploads/` folder** (images and videos). Always move both together.

**Local → live** (or live → local, the other way round):

1. phpMyAdmin on the source: select the database, *Export*, format SQL,
   default options. Save the `.sql` file.
2. phpMyAdmin on the target: select the (empty or to-be-replaced) database,
   *Import*, choose the file. To replace existing content, drop the old
   tables first.
3. Copy the `uploads/` folder over by FTP (except `.htaccess`, which is
   already there).
4. Run the installer on the target if the code there is newer than the
   source database ([section 1](#1-after-every-update-run-the-installer)).

Admin accounts travel with the database. If you import a live database
locally, log in with the live password. So do a header and footer built
from blocks: they are kept as hidden pages (`_header`, `_footer`) in the
`pages` table.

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

When a project ends, delete (or rename) the `admin/` folder on the server.
The site keeps rendering from the database; the login, editor and API are
gone. Leave the database and `uploads/` as they are.

To check it locally: rename `admin/` to `_admin/`, reload the site, then
rename it back.

## 11. Troubleshooting

| Symptom | Likely cause | Fix |
|---|---|---|
| `Database error … Run admin/install.php` on the site | Tables missing (new database) | Run the installer. |
| `Cannot connect to the database` from the installer | Wrong values in `config/config.php`, or MySQL not running | Check host, port, name, user, password; start MAMP. |
| `Installer is available on localhost only.` | Opened `install.php` on the live server | Use SSH or phpMyAdmin ([section 6](#6-updating-a-live-site)). |
| PHP syntax errors when running the installer from Terminal | System `php` (7.4) instead of MAMP's | Use `/Applications/MAMP/bin/php/php8.2.0/bin/php`. |
| Login says *Wrong email or password* for a known account | Hash in `config.php` changed after the account existed | Update the hash in the `users` table ([section 4](#4-admin-accounts-and-passwords)). |
| Uploads fail with *not writable* | `uploads/` permissions on the server | Make it writable by PHP (755 or 775). |
| Uploads fail with *too large* | PHP limits `upload_max_filesize` / `post_max_size`, or `upload_max_mb` in config | Raise the limit in the hosting panel or `config.php`. |
| Old page address shows 404 instead of redirecting | `003_redirects` not applied on that database | Apply it ([section 6](#6-updating-a-live-site)). |
| Editor bar missing after login | Old cached page, or `admin/` folder missing | Reload; check `admin/bootstrap.php` exists. |
