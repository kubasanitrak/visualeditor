# Visual Editor: notes for Claude

An edit-what-you-see content editor add-on for simple portfolio websites. **Read `docs/brief.md` first**: it holds the scope, settings levels, architecture and the phase plan, each phase with a gate.

## Status

- **Phase 0 (Foundation): done.** Pages render from the DB; style library v1 + manifest; migrations runner; demo seed; first admin account created by the installer.
- **Phase 1 (Content editing MVP): done.** Login at `/admin/` (email + password, session cookie `ve_admin`), `admin/bootstrap.php` injects the editor only for a logged-in owner, `admin/api.php` JSON API (CSRF header `X-VE-CSRF`), editor in `admin/assets/` (ES modules, no build). Component presets live in `site/components.json`.
- **Phase 2 (Styling from predefined classes): done** (gate passed Nov 24, 2026). Item Style panel, page style in the Page panel, Site panel for the global theme; all pickers come from `site/styles.manifest.json` (`groups` with `applies`, plus `theme.palette` and `theme.options`). Colours are stored as palette tokens (`"bg": "accent"` -> `var(--color-accent)`); the theme lives in `settings.theme` as `{mode, vars, dark}` and is rendered by `ve_theme_css()`. Server-side checks in `admin/lib/styles.php`.
- **Phase 2b (Component variant library + header, footer & navigation): done** (gate passed Nov 28, 2026). Bank of `<family>/<variant>/` folders picked per project by `admin/tools/setup.php`, compiled with Dart Sass; header, nav, menu-button and footer families.
- **Phase 2c (Design tokens & Figma import): done** (gate passed Nov 29, 2026; decisions in the brief). Typography done: text styles Display, H1–H6, Lead, Body, Small as `--type-<style>-<prop>` (defaults in `site/scss/_type.scss`), owner choices in `settings.theme.type` + `theme.fonts` (body/display font roles), choices in the manifest `theme.type`, rendered by `ve_type_css()`; `ve_type_value()` is the one value check (editor, import). Site panel tab Typography: `admin/assets/js/type.js`. An item's own font colour adds `has-color`, which beats its text style. Fonts done: woff2 uploads in settings `fonts` (`site/lib/fonts.php` renders `@font-face` + `--font-<id>` into `<style id="ve-fonts">`; `admin/lib/fonts.php` upload/delete; API `fonts.upload|update|delete`). Button item done: content `{label, link (menu link format, `ve_link_href()` / `ve_admin_check_link()`), new_tab}`, label edited in place, Link popover in the item bar; style groups `button-style|size|align` (a group's `none` key labels its None chip); tokens `--button-*` as theme options with `group: Buttons`, colour options (`type: color`) stored as `var(--color-<token>)`.
Component tokens done: token types `color`, `choice` and free values `length|duration|easing|angle|number` (`ve_token_value()` / `ve_token_check()` in `site/lib/components.php`, admin `ve_admin_component_token()`); the editor shows only colours and tokens with `choices` (`editable`), an outside value reads "Custom".
Token import done: `admin/lib/tokens.php` (`ve_tokens_flatten|plan|apply`) and the CLI `admin/tools/import-tokens.php` (dry run, `--apply`); theme options may have `type` (length/duration/number) so imported exact values are kept.
Figma convention done: `import-tokens.php --export=site.tokens.json` writes the starter files (light + `.dark.json`); defaults for comparing come from the compiled `site.css` (`ve_tokens_css_defaults()`); a text size for a fluid style rescales its clamp(). Convention in `docs/howto.md` ("Figma convention").
- **Phase 3 (Layout & components): done** (gate passed Dec 7, 2026; decisions and order in the brief: reusable components without per-copy overrides, responsive preview moved to "Later"). Layers panel done: `admin/assets/js/layers.js` (tree from `data-ve-id`, drag with pointer events, Alt+↑/↓), API `item.move` {id, parent_id, index (counted without the item)} -> `ve_admin_move()`; nesting rules `VE_ADMIN_ACCEPTS` reach the editor as `config.accepts`; the editor fires `ve-admin:select` (detail = item element) on every selection. Drag on the page done: `admin/assets/js/dragmove.js` (`startDrag()` from the item bar grip; shares `LABEL`, `accepts`, `describe`, `childItems` with layers.js), move up/down buttons in the item bar. Container-first media done: `admin/assets/js/mediapick.js` (media dropdown + quick width/ratio/animation popover), slots in empty containers and media placeholders added by `editor.js` (`refreshSlots()`, `.ve-admin-slot`, editor-only), `item.add` takes `media_id`; presets `row-2`, `row-3`, `column`. Reusable components done: `admin/lib/reusable.php` (a copy = items with `component_id` on the root, rendered as `data-ve-instance`; `ve_admin_component_sync()` makes the changed copy the master and rewrites the others, so their inner item ids change), API `component.list|save|place|rename|delete`, `item.unlink`; item APIs return `synced` [{id, html}] that the editor's queue swaps in; editor UI in `admin/assets/js/reusable.js` + `editor.js`. Extended motion done: classes `anim-blur-in|wipe-up`, `anim-repeat`, `reveal-children`, `parallax-s|m|l`, `slider|slider-full` + `slider-autoplay` (row: columns = slides) in `_library.scss` + manifest, run by `site/js/site.js` (re-runs on the `ve:refresh` event the editor sends; slider controls are a `.ve-slider-ui` sibling after the row).
Container queries done: `.ve-section` / `.ve-col` are named containers `section` / `col`; rows collapse by their section's width, items in a column by the column's (`$cq-medium` 720px, `$cq-narrow` 480px in `_library.scss`); row groups `stack` (`stack-early|stack-never`) and `stack-order` (`stack-reverse`, flex column-reverse once stacked); item group `visibility` (`hide-small|only-small`, screen `$bp-mobile`, hidden only outside `.ve-admin-editing`; editor.css fades them).
Header/footer built from blocks done: settings `header.layout` / `footer.layout` = `template|custom`; custom = items on a hidden page `_header` / `_footer` (`VE_REGION_PAGES`, `ve_region_page()`, `ve_region_custom()`, `ve_render_region()` in `site/lib/chrome.php`; created with starter blocks by `ve_admin_region_create()`), rendered as `<header|footer class="ve-region" data-ve-region>`; item types `menu` (content `{menu: top|footer|social}`, top = `ve_render_top_nav()` with a per-item id) and `brand`; `ve_current_page()` (render.php) marks current links. `item.add` / `component.place` add to the selected item's own page (`ve_admin_target_page()`); the editor sends the shown page as header `X-VE-Page`, so synced copies come back for the page and both regions. Editor item roots: `ROOTS = '.ve-main, [data-ve-region]'` (`inRoot()`, `rootOf()`, document-level listeners via `onItems()`).
- **Phase 4 in progress** (production-ready add-on). Upload package done: `admin/tools/build.php` (git-tracked files only, a whitelist of roots minus `admin/tools/`, `*.scss`; checks clean tree / CSS freshness / lint; `config/build.json`; `--site-only`, `--no-zip`, `--force`), output in `build/` (git-ignored).
Deploy guide + DB moves done: `admin/tools/db.php export|import` over `admin/lib/dbdump.php` (`ve_dump_write()`, `ve_sql_statements()` splitter, `ve_sql_import()`, `ve_dump_local_links()`; tables = those the migrations create + schema_migrations; users only with `--with-users`; import backs up to `build/db/` first). Guide: howto §5 and §7.
Core versioning done: `VE_CORE_VERSION` in `admin/version.php` (bump per release + changelog row in howto §6), setting `core` = {version, updated_at}; `admin/lib/migrate.php` (`ve_migrations_status|run()`, `ve_core_state()` -> `update|newer-db|null`) shared by `install.php` and `admin/update.php` (logged-in owner, backs up to `config/backups/` first, git-ignored); bootstrap passes `config.update`, editor bar shows the link. Updates arrive by FTP (no remote download).
Detach procedure done (howto §10): delete `admin/` (on live never just rename: the login stays reachable), then `config/backups/`, the config `admin` block and `users` rows; pages come out byte-identical.
Security done (core 0.5.0): login limit `admin/lib/throttle.php` (`ve_login_attempt()` before `ve_admin_login()`, table `login_attempts`, no limit while the table is missing); sessions carry `ve_key` (from the password hash), so a password change ends them; `ve_admin_headers()` on every admin page; localhost-only tools use `ve_is_local_request()` (`admin/lib/local.php`); rich-text links allow only http(s), mailto, tel or no scheme.
Backups done (core 0.6.0): `admin/lib/backup.php` (`ve_backup_save(kind)` daily|before into `config/backups/`, `ve_backup_daily()` called by every API POST, `ve_backup_stream()` = store-only zip written straight to the output), page `admin/backup.php`; restore by phpMyAdmin or `db.php import` (howto §12).
- **Next:** Phase 4 gate: deploy to a live client site, then remove the admin core there. Google login is the next wave.

## Hard constraints

- Plain PHP + vanilla JS (ES modules) + CSS/SCSS. **No Node, React or bundlers, and no build step at runtime or on the server.** SCSS is compiled on the developer's machine with Dart Sass (standalone, not the old Ruby Sass at `/usr/local/bin/sass`); the compiled CSS is committed and deployed. GSAP is allowed, vendored, for component variants that need it. No Composer dependencies unless agreed.
- MySQL/MariaDB through PDO only (`site/lib/db.php`: `db()`, `q()`); always prepared statements.
- Targets: local MAMP (PHP 8.x, MySQL on 127.0.0.1:8889); live PHP 8.4 + MariaDB 10.5 on Apache with mod_rewrite. Deploy = upload a folder via FTP + `config/config.php`.
- **The admin core must stay detachable.** `site/` and `index.php` must never depend on `admin/`. `index.php` loads `admin/bootstrap.php` only if it exists. Removing `admin/` must leave a working site.
- Styling is applied only through classes registered in `site/styles.manifest.json` (SCSS in `site/scss/_library.scss`, compiled to `site/css/site.css`). New style = CSS + one manifest entry; new component variant = a folder in the bank with `variant.json`.
- Owner-editable values are CSS custom properties (runtime); SCSS variables only for structure and breakpoints. Variants degrade without JS where possible.
- Editor UI: minimal, namespaced (`ve-admin-` prefix for classes/ids so it never clashes with site CSS), simple icons (possibly pixelarticons mini). Destructive actions need a confirmation dialog; everything else applies in one step.

## Layout

```
index.php            front controller (slug -> page), optional admin hook
site/lib/            db.php, render.php, components.php, chrome.php, fonts.php (site runtime, no admin knowledge)
site/templates/      layout.php, header/nav/menu-button/footer.php (family defaults; a variant's own <family>.php wins) + items/<type>.php (section, row, col, heading, text, button, image, video)
site/icons/social/   one SVG per social network the footer knows
site/scss/           main.scss + _type (text styles map), _tokens, _base, _components (generated), _library (style classes)
site/css/site.css    compiled from site/scss (Dart Sass, committed; never edit by hand)
site/components.json component presets the editor can add (item trees)
site/js/site.js      ES module: scroll-triggered animations, imports components.js
site/components/     installed component variants (copied by setup; never edit here)
site/project.json    variants installed + bank commit (written by setup)
admin/               admin core: install.php, migrations/, bootstrap.php, login/logout.php, api.php, lib/, assets/ (editor.js, editor.css, js/)
config/config.php    local settings + admin email/password hash. NOT in git; never commit it.
uploads/             media; uploads/demo/ holds seed placeholders
docs/brief.md        project brief
```

Rendered items carry `data-ve-id` and `data-ve-type`; the editor should find items through those.

## Data

Tables: `pages`, `items` (tree via `parent_id` + `sort`; `content`/`settings` are JSON in LONGTEXT; `classes` = space-separated manifest classes), `components`, `media`, `settings` (key -> JSON), `users`, `redirects` (old slug -> page, 301 after a slug change), `login_attempts` (failed logins, hashed; dumped without rows), `schema_migrations`.

Component variants: `site/lib/components.php` reads what setup installed (`site/project.json` + copied `family.json`/`variant.json`) and the owner's choices in `settings.components` (`{family: {variant, classes, tokens}}`); `ve_component_state()` gives the cleaned state (defaults filled in), `ve_components_css()` the token `:root` block (`<style id="ve-components">`). The editor's Site panel builds its component pickers from `style.config.components`; saves go to `components.update` (checked in `admin/lib/styles.php`). Rendered components carry `data-ve-component="<family>"`. Header, menus and footer content: `site/lib/chrome.php`, settings `nav` (`top`/`footer` links by page id, url or anchor; `social`), `header`, `footer`; editable text carries `data-ve-field` (`header.title`, `header.tagline`, `footer.text`). Editing: `admin/lib/chrome.php` (validation, `chrome.get` / `chrome.update`, new page -> top menu), `admin/assets/js/chrome.js` (Site panel tabs Navigation and Header & footer); after a change the API returns fresh header/footer HTML and the panel fires `ve-admin:chrome`, which `editor.js` swaps in. SVG uploads are sanitised by `admin/lib/svg.php`. A page hides the header/footer with `hide_header` / `hide_footer` in its settings (Page panel).

- Schema changes = a new `admin/migrations/NNN_name.sql`; never edit an applied migration. Run the installer to apply. **Add a row to the migration log in `docs/howto.md`** (what it does, what happens without it), and keep site code working if the table is missing.
- In SQL seeds, avoid double quotes inside JSON string values (an escaped `\"` in a SQL literal breaks the JSON). Use unquoted HTML attributes or JSON-encode in PHP instead.
- Passwords: only `password_hash()` / `password_verify()`. Never store or log a plaintext password.

## Commands

- Operator manual (install, update, deploy, passwords, migrations): `docs/howto.md`. Keep it current when a step changes.

- Install / migrate: http://localhost:8888/visualeditor/admin/install.php (localhost only), or `php admin/install.php` with MAMP's PHP. Live: `/admin/update.php` when logged in.
- Site: http://localhost:8888/visualeditor/ (also `/about`, and any unknown slug shows the 404 page).
- Lint: `php -l <file>` (system `php` is 7.4; use MAMP's `/Applications/MAMP/bin/php/php8.2.0/bin/php` to run tools).
- Component variants: `admin/tools/setup.php` (localhost page or CLI: no args = list, `install <id>...`, `update`); bank path in config `library_path`. Generates `site/scss/_components.scss`, `site/js/components.js`, `site/project.json`.
- Import design tokens: `php admin/tools/import-tokens.php tokens.json [dark.json] [--apply]` (MAMP PHP; lists changes first); starter file for a designer: `--export=site.tokens.json`.
- Database to/from live: `php admin/tools/db.php export [--gz] [--with-users]` / `import <file> [--keep-users]` (MAMP PHP; live side = phpMyAdmin; never test imports against the real local DB: point a copy's config at a throwaway database and check `SELECT DATABASE()` first).
- Upload package: `php admin/tools/build.php` (MAMP PHP; commit first) -> `build/visualeditor-<date>-<commit>/` + `.zip`.
- Compile CSS: `sass --no-source-map --load-path=site/scss site/scss/main.scss site/css/site.css` (Dart Sass, `/opt/homebrew/bin/sass`; never the Ruby Sass in `/usr/local/bin`). Commit SCSS + compiled CSS together.
- Phase 0 check: rename `admin/` to `_admin/`, the site must still render, then rename it back.

## Working style

- Keep the brief's phase order and gates; check items off in `docs/brief.md` as they land.
- Small, focused commits.
