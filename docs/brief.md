# Visual Editor – Project Brief

Nov 22, 2026 · @kubaS

## Overview & aim

A lightweight, edit-what-you-see visual editor that attaches to simple
websites, mostly portfolios, and lets the owner manage content and its
styling directly on the page.

- **Content:** text, images and video, placed and replaced in place on
  the live page layout.

- **Styling:** chosen from a predefined library of CSS classes (layout,
  typography, transitions, animations), never free-form CSS. Styling
  management arrives in Phase 2, after content editing.

- **Component variants:** layout components (header, menu button,
  navigation, later more) come from a growing, cross-project bank of
  variants written in SCSS + vanilla JS (+ GSAP). The developer picks
  variants per project at setup; the owner tweaks their options in the
  editor.

- **Architecture:** a reusable, updatable **admin core** that sits on
  top of project-specific **content**. If the admin layer is removed,
  the site keeps working as a plain website.

- **Target sites:** visual pages that rely on image positioning,
  responsive layouts, container queries and CSS-driven motion.

## Core features

Everything is edited on the rendered page itself. An **edit mode
switch** shows or hides the editor layer.

### Editing in place

- Edit what you see: text, captions and headings directly on the page.

- Replace an image or video in its container.

- Drag items to change their position.

- Layers panel for sorting and reordering items in a container.

### Components

- Add modules from a predefined component library.

- Repeat or duplicate a component.

- Save any component as a **reusable component**, so editing the master
  updates every instance.

- **Unlink** an instance so it can be edited on its own.

### Media

- Upload media to the project: multiple images and videos at once.

- Uploaded media is stored as thumbnails in a **media tray**.

- Two ways to place media:

  1.  **Container first:** add a row or column placeholder, pick media
      from a dropdown of uploaded items, and it fills the container.
      Then set width, aspect ratio and a predefined animation.

  2.  **Tray first:** pick a thumbnail from the tray and drop it onto
      the page.

- Image fit and position within its container (cover, contain, focal
  point).

### Page meta

- Custom slug per page.

- Social share image (OG thumbnail) per page.

## Settings levels

Settings cascade from global to page to item. The more specific level
overrides the broader one.

| Level  | Settings                                                                                                                            |
|--------|-------------------------------------------------------------------------------------------------------------------------------------|
| Global | Colour palette, background colour, light/dark mode, animation timing, border radius for media containers, buttons and form inputs   |
| Page   | Background colour, font colour, full width, predefined grid, parallax scrolling items, fullscreen slider                            |
| Item   | Background colour, font colour (caption if present), animation (fade-in, slide-in…), position (sticky, fixed…), width, aspect ratio |

Global settings map naturally to CSS custom properties (--color-bg,
--radius-media, --anim-duration), so a change updates the whole site
without touching markup.

## Styling & animation library

All styling is applied by toggling predefined CSS classes. The library
is defined upfront and grows as maintenance and development continue,
for example a scroll-reveal effect or fake parallax added later.

- **Layout:** grids, rows/columns, full width, container queries for
  responsive modules.

- **Media fit:** cover, contain, focal-point positioning, aspect ratios.

- **Typography:** predefined type scale and styles, responsive.

- **Transitions & animations:** fade-in, slide-in, scroll reveal,
  parallax, all as CSS classes, with JS only where needed (e.g. an
  IntersectionObserver to trigger reveals).

- **Position:** sticky, fixed.

Each class is registered in a manifest (name, label, group, icon), so
the editor UI builds its pickers from the manifest instead of
hard-coding them. Adding a style = add CSS + one manifest entry.

## Component variant library

Layout components with their own markup, styling and behaviour (header,
menu button, navigation; later sliders, galleries, footers) are built
as **variants** in a shared bank that grows with every project.

- **The bank** is a separate git repo used by all projects. One folder
  per variant: `<family>/<variant>/` with `variant.json`, a SCSS
  partial, an optional PHP template and an optional ES module (vanilla
  JS, GSAP where it helps).

- **Setup (developer, before editing starts)** picks the variants a
  project uses and copies them into the project, pinned to that
  version, so later changes in the bank never break a finished site.
  Only the chosen SCSS and JS end up in the site.

- **Variant vs option:**

  | | Who | When | How |
  |---|---|---|---|
  | Variant (sticky header that slides out on scroll, dots menu button, foldable navigation) | Developer | Setup | SCSS, JS, template |
  | Option (colours, blend mode, transition, easing, duration, animation) | Owner | Editor | Manifest classes and CSS variables declared in `variant.json` |

- **Tokens:** values the owner or a Figma import can change are CSS
  custom properties (runtime); SCSS uses them through `var(--…)`.
  SCSS variables are only for structure, mixins and breakpoints
  (compile-time, changed by recompiling).

- **Adding a variant** = a new folder in the bank, then setup + Sass
  compile in the project. The editor picks up its options from
  `variant.json` without code changes.

## Editor UI principles

- **Minimal:** the editor stays out of the way of the content. A
  floating toolbar and contextual item panels only.

- **Icons:** simple icons, possibly pixel-art from [Pixelarticons
  Mini](https://pixelarticons.com/mini/).

- **One-step edits by default:** changes apply immediately.

- **Two-step only for destructive actions:** delete (or similar) opens a
  confirmation dialog before the action runs.

- **Isolated:** editor CSS and JS are namespaced so they never clash
  with site styles.

## Architecture & tech stack

The system is split into a shared **admin core** and per-project
**content**, built with plain PHP, vanilla JS and CSS/SCSS. There is
no Node, bundler or server-side build: SCSS is compiled on the
developer's machine with Dart Sass and the compiled CSS is committed and
uploaded, so the runtime never needs a build step.

<img src="media/image1.png" style="width:6in;height:3.33928in"
alt="architecture · admin core over site content" />

architecture · admin core over site content

### Admin core vs content

- **Admin core:** editor UI, admin API, auth. The same package is copied
  into each project and can be updated on its own, with no ties to any
  project's content.

- **Content:** page templates, CSS class library, the variants copied
  from the bank, database records and media. It belongs to the project.

- **Component bank:** a third, shared part next to the admin core: the
  source of component variants. Projects copy from it at setup and do
  not depend on it at runtime.

- **Detachable:** when a project ends (client leaves, maintenance
  stops), the admin folder is removed or disabled. The site does not
  crash. Pages render from the DB as before and the editing layer is
  simply no longer there.

- Core updates ship as a versioned folder with DB migrations, so one
  improvement can be rolled out across all projects.

### Stack

| Layer           | Choice                                                                                             |
|-----------------|----------------------------------------------------------------------------------------------------|
| Server language | PHP (runs on MAMP and on standard shared hosting)                                                  |
| Front end       | Vanilla JS (ES modules) + CSS. Avoid Node, React and JS build tools                                |
| Styles          | SCSS compiled with Dart Sass (standalone, no Node) at development time; compiled CSS is deployed   |
| Motion          | CSS first; GSAP (vendored) for component variants that need it                                    |
| Database        | MariaDB / MySQL to start. PostgreSQL kept as an option via PDO                                     |
| Local dev       | MAMP on localhost (MySQL)                                                                          |
| Production      | MariaDB on the live server                                                                         |
| Deployment      | A build folder/package uploaded via FTP, plus a simple config file with DB name, user and password |

## Local dev setup

The project runs on MAMP at /Users/kuba/Sites_MAMP/visualeditor with the
MySQL database visualeditor00_DB (user root, password root, local only).

1.  **Configure MAMP:** set the document root to /Users/kuba/Sites_MAMP
    (or the project folder itself), PHP 8.2+, and note the ports (MAMP
    default: Apache 8888, MySQL 8889).

2.  **Create the database:** in phpMyAdmin (MAMP start page), create
    visualeditor00_DB with collation utf8mb4_unicode_ci.

3.  **Create the folder structure:**

    - /admin/: admin core (editor JS/CSS, API endpoints, auth,
      migrations). Self-contained and removable.

    - /site/: page templates, partials, the CSS class library and the
      style manifest.

    - /uploads/: media files and generated thumbnails (writable).

    - /config/config.php: DB host, port, name, user, password, base URL.
      Kept out of git, with a config.example.php beside it.

    - index.php: front controller that resolves slugs and renders pages,
      and loads /admin/ only if it exists and the user is logged in.

4.  **Connect with PDO:** one small db.php helper using PDO (host
    localhost, port 8889, charset utf8mb4). PDO keeps the
    MySQL/MariaDB/PostgreSQL switch open.

5.  **Run the first migration:** SQL files in /admin/migrations/ create
    the starter tables: pages, items (page, parent, order, type, content
    JSON, classes), components, media, settings, users.

6.  **Seed a test page:** one page with a few items, rendered by
    index.php, to confirm the stack end to end.

7.  **Version control:** git init, with .gitignore covering
    config/config.php and /uploads/.

8.  **Pretty URLs:** an .htaccess rewrite sending all non-file requests
    to index.php, so custom slugs work locally and on Apache hosting.

## Development phases

The MVP is content editing on fixed templates. Styling, layout freedom
and distribution follow in that order, and each phase ends at a gate
that must pass before the next starts.

<img src="media/image2.png" style="width:6in;height:2.1875in"
alt="roadmap · 5 phases, a gate after each" />

roadmap · 5 phases, a gate after each

Phases 2b (component variant library, header, footer & navigation) and
2c (design tokens & Figma import) were added after kick-off, between
Phase 2 and Phase 3; the roadmap image predates them.

### Phase 0: Foundation

- [x] Local setup as above: MAMP, DB, folder structure, config, PDO
  helper

- [x] DB schema v1 + migrations runner

- [x] Front controller + page renderer from DB (no admin)

- [x] CSS class library v1 + style manifest

- [x] One seeded portfolio page

**Gate:** the test page renders from the DB with the admin folder
absent. *Passed.*

### Phase 1: Content editing (MVP)

- [x] Login with email + password, sessions, logout

- [x] Edit mode show/hide switch; editor assets load only when logged in

- [x] Inline text editing, saved to DB

- [x] Media upload (multiple images and videos) + thumbnail tray

- [x] Replace image/video in a container (pick from tray)

- [x] Add items from a small predefined component library; repeat
  components

- [x] Delete with confirmation dialog

- [x] Page meta: custom slug, social share image

**Gate:** the site owner updates a portfolio page end to end without
touching code. *Passed (Nov 23, 2026).*

### Phase 2: Styling from predefined classes

- [x] Item settings: background, font colour, animation, position,
  width, aspect ratio, image fit/focal point

- [x] Page settings: background, font colour, full width, predefined
  grid

- [x] Global settings as CSS variables: colours, light/dark mode,
  animation timing, border radius

- [x] Pickers generated from the style manifest

**Gate:** a page can be fully restyled without editing CSS. *Passed
(Nov 24, 2026).*

### Phase 2b: Component variant library + header, footer & navigation

Header, menu button and navigation become the first families of a
**component variant library** (see [Component variant
library](#component-variant-library)). The developer picks variants
per project at setup; the owner edits content and the options each
variant exposes. Free-form header/footer layouts built from reusable
components still come in Phase 3.

**Library mechanism**

- [x] Variant format in the shared bank (`visualeditor_lib`, see
  [Component variant library](#component-variant-library); path set in
  `config.php` as `library_path`): one folder per variant,
  `<family>/<variant>/` with `variant.json` (id, label, family, needs
  such as `gsap`, editor options), a SCSS partial, optional template
  `<family>.php` (only when the markup differs from the family
  default) and an optional ES module.
  *Done in the bank (Nov 27, 2026): `core/` + families `header`,
  `menu-button`, `nav`, `footer`, each with `family.json` and a shared
  `_base.scss`; format documented in the bank's README. `library_path`
  arrives with the setup tool.*

- [x] Setup tool `admin/tools/setup.php` (CLI and localhost page, like
  the installer): pick variants per family, copy them into
  `site/components/<family>/<variant>/` (pinned; re-run to update),
  write `site/project.json` (chosen variants), the generated
  `site/scss/_components.scss` and `site/js/components.js`.
  *Done (Nov 27, 2026): also copies the bank's SCSS tools to
  `site/scss/core/` (breakpoints once, then project-owned), records the
  bank commit in `project.json` and recompiles `site.css`.*

- [x] SCSS pipeline: `site/scss/main.scss` → `site/css/site.css`,
  compiled with Dart Sass on the developer's machine; the compiled CSS
  is committed and uploaded. `base.css` and `library.css` move into
  SCSS partials (`_tokens`, `_base`, `_library`) so the site loads one
  stylesheet. Steps documented in `docs/howto.md`.
  *Done (Nov 27, 2026): compiled output matches the old two files rule
  for rule.*

- [x] Runtime stays build-free: `site.js` imports
  `components.js` (chosen variant modules only); GSAP vendored in
  `site/js/vendor/`, loaded only when a chosen variant needs it. Every
  variant works without JS where it can (progressive enhancement).
  *Done (Nov 27, 2026): `site.js` is an ES module; GSAP is loaded by
  `components.js` only when an installed variant lists it in `needs`.*

- [x] Editor: the manifest is merged from `site/styles.manifest.json`
  and the installed variants' `variant.json` options, so the existing
  pickers offer variant options without editor code changes. When
  setup installs more than one variant of a family, the owner can
  switch between them.
  *Done (Nov 27, 2026): `site/lib/components.php` merges what setup
  installed; the owner's choices live in `settings.components` (variant,
  option classes, tokens per family), shown in the Site panel in
  `family.json` `order`. Options and tokens of a variant appear only
  while that variant is selected.*

**Header, footer & navigation**

- [x] Data in `settings` (no new table): `nav` with three menus (`top`,
  `footer`, `social`), plus `header` and `footer` (logo, site title,
  tagline, footer text, chosen variant + options). Menu links point to
  a page **by id** (slug changes never break a menu), an external URL
  or an anchor. Social links = network + URL, icons from a small SVG
  set in `site/icons/social/`.
  *Done (Nov 27, 2026): format in `site/lib/chrome.php`; until a menu is
  saved the top menu lists the published pages. Editing them is the
  Editor item below.*

- [x] Family default templates `site/templates/header.php` and
  `footer.php`, included by `layout.php`, with slots (logo, title,
  tagline, menu, menu button); fall back to the site name when
  settings are missing, so the site works without `admin/` or the
  migration.
  *Done (Nov 27, 2026): plus `nav.php` and `menu-button.php`; a variant's
  own `<family>.php` replaces the default. A family that is not
  installed is not rendered.*

- [x] Mobile menu with the **checkbox hack** (opens without JS), using
  the markup of the existing starter kit
  (`visualeditor_lib`, `index.html` + `5-components/_03.*`):

  ```html
  <div class="nav">
    <input type="checkbox" id="nav-top" class="nav-switch desktop-hide">
    <label for="nav-top" class="hamburger hamburger--x desktop-hide"><span>menu</span></label>
    <div class="menu" style="--menu-items:5">
      <ul class="main-nav-list nav-list list-none">
        <li style="--i:0"><a href="…">…</a></li> …
      </ul>
    </div>
  </div>
  ```

  Changes when the starter kit's partials move into the bank:
  - The checkbox is **visually hidden, not `display: none`**, so
    keyboard users can focus it and toggle it with Space; the label
    shows a focus ring via `.nav-switch:focus-visible ~ label`.
  - Ids come from the renderer (`nav-top`, `nav-footer`), never
    hard-coded, so two menus on a page never clash.
  - The open height never depends on a hard-coded item count (the
    owner edits menus): open with a `grid-template-rows: 0fr → 1fr`
    transition, or from `--menu-items`, which the renderer outputs.
    It also outputs `--i` per item for staggered reveals.
  - Each menu-button variant is scoped under its modifier class
    (`.hamburger--x`, `.hamburger--dots`) instead of redefining
    `.hamburger`, so several can be installed and the owner can switch.
  - Colours and timings the owner or Figma can change become CSS
    custom properties (`--nav-bg`, `--nav-duration`, `--ham-color`…,
    defaulting to palette tokens); SCSS variables stay for sizes and
    breakpoints (`mq()` mixin).
  - The collapse breakpoint (`desktop-hide`, `mq-L-UP`) is a precompiled
    class per option (never, tablet, mobile).
  - Small JS layer on top: Escape closes, a link click closes, focus
    returns to the button. Without JS the menu still works.
  *Done (Nov 27, 2026), in the bank's `nav` and `menu-button` families.*

- [x] First variants:
  - header: static, sticky, fixed with slide out/in on scroll
  - menu button: hamburger to X (`_03.02-hamburgerX`), dots
    (`_03.02-hamburgerDOTS`), logo, text label
  - navigation: inline with collapse breakpoint, foldable (mobile
    style) on all screens
  *Done (Nov 27, 2026): all of the above, the logo button with its own
  template.*

- [x] Logo as SVG, inlined so it follows `currentColor` and blend
  modes; SVG sanitised on upload (no scripts, `on*` attributes,
  `foreignObject` or external references).
  *Done (Nov 27, 2026): SVG uploads go through an allowlist sanitiser
  (`admin/lib/svg.php`; `<style>` is removed too, so export with
  presentation attributes); `uploads/.htaccess` adds a sandbox CSP for
  SVGs opened directly. Other image types are shown with `<img>`.*

- [x] Editor: Navigation tab in the Site panel (add, reorder, remove
  links, page picker); inline editing of site title and tagline;
  "Show in menu" option when creating a page; header/footer style
  (palette colours, blend mode, variant options such as transition,
  easing, duration, collapse breakpoint).
  *Done (Nov 27, 2026): the Site panel has tabs Style / Navigation /
  Header & footer; every change re-renders header and footer live. The
  footer text is edited in the panel only (its {year}/{site} placeholders
  would be lost inline).*

- [x] Page-level option: hide header and/or footer on a page.
  *Done (Nov 28, 2026): Page panel → Header and footer; stored as
  `hide_header` / `hide_footer` in the page settings.*

**Gate:** the owner changes the logo, all three menus, header colours,
blend mode, menu button and mobile behaviour, and hides the header on
one page, without editing code. A new variant added to the bank and
installed with setup shows up in the editor with no editor code
changes. Removing `admin/` leaves header, footer and the mobile menu
working (also with JS off). *Passed (Nov 28, 2026): owner checks 1–4 in the editor;
a test variant (footer/centered) appeared with its option and token
and was removed again; without `admin/` and with no scripts the header,
footer and folded menu work. Fixed on the way: SVG logos in dated upload
folders, and the header blend mode hiding the open menu panel.*

### Phase 2c: Design tokens & Figma import

Tokens feed the variant library: anything the owner or an import can
change is a CSS custom property that the SCSS reads with `var(--…)`.
Values that cannot be custom properties (media/container query
breakpoints) go into `site/scss/_settings.scss` and need a recompile.

*Decisions (Nov 28, 2026): the importer reads W3C Design Tokens (DTCG)
JSON, so it is not tied to one Figma plugin. The owner edits typography
with preset choices and a font picker; exact values come from the import
and show as "Custom". Buttons get a new Button item. Fonts are self-hosted
woff2 uploads only (no external font services).*

Order: typography, fonts, Button item, component tokens, importer, Figma
convention.

- [x] Typography: text styles Display, H1–H6, Lead, Body, Small, each with
  font, size, weight, line height, letter spacing and colour token, as
  CSS variables (`--type-<style>-<prop>`, defaults in `_tokens.scss`).
  Stored in `settings.theme.type` (+ `theme.fonts` for the body and
  headings font), rendered by `ve_theme_css()`; headings, `body` and the
  `.type-*` classes read them. Site panel tab Typography with choices
  from the manifest (`theme.type`). *Done (Nov 28, 2026): `_type.scss`
  map; the default look is unchanged; an item's own font colour
  (`has-color`) beats its text style; the item "Text style" picker
  gained H4–H6 and Body.*

- [x] Fonts: woff2 upload in the Site panel (family name, weight, style
  per file) generating `@font-face`; uploaded families join the font
  picker. Self-hosted only. *Done (Nov 28, 2026): settings key `fonts`,
  files in `uploads/fonts/`, variable fonts as a weight range; name,
  weight and style guessed from the file name.*

- [x] Button item: label + link (page, URL or anchor), primary/secondary
  style, styled by button tokens (border, radius, background, text,
  focus colour, hover state). Other form elements (inputs, radios,
  checkboxes) wait until a form item type exists. *Done (Nov 28, 2026):
  styles Primary / Outline / Text link, sizes, alignment; the tokens
  are in Site > Style > Buttons and follow the palette (dark mode too).*

- [x] Component tokens for the variant library (e.g. header height, menu
  panel background, transition duration and easing), declared in
  `variant.json` with free-value types (length, duration, easing) so
  imports can set them; the editor shows only the ones with choices.
  *Done (Nov 28, 2026): types `length`, `duration`, `easing`, `angle`,
  `number` beside `color` and `choice`; one value check
  (`ve_token_check()`) for the site, the editor and the importer; an
  imported value outside the choices shows as "Custom". New tokens:
  header height and logo size, footer spacing, full-screen menu text
  size, menu button focus ring (in the editor); menu link stagger, menu
  button size and easing, social icon size (import only).*

- [x] Token import: a DTCG JSON export from Figma variables; a PHP
  importer maps it to `settings.theme` (runtime tokens), component
  tokens and `_settings.scss` (compile-time values). First as a command
  (`php admin/tools/import-tokens.php tokens.json`) that lists the
  changes before applying them, later as an admin upload with a preview.
  *Done (Nov 28, 2026): `admin/lib/tokens.php` (matching, units, aliases,
  light/dark modes) + `admin/tools/import-tokens.php` (CLI only; dry run
  by default, `--apply` writes). Compile-time values go to
  `core/settings/_breakpoints.scss` (there is no `_settings.scss`). Theme
  options gained value types so exact imported values are kept; the
  Site panel shows them as "Custom". Mapping rules in `docs/howto.md`.
  The admin upload with a preview is still to do.*

- [x] Starter Figma file convention: variable collections named like
  the tokens (`color/*`, `type/h1/*`, `button/*`, `header/*`), light and
  dark as modes, so the import maps 1:1. Document it in `docs/howto.md`.
  *Done (Nov 29, 2026): the starter file is generated, not drawn:
  `import-tokens.php --export=site.tokens.json` writes the site's current
  tokens (+ `.dark.json`) in the import's names; importing it unchanged
  reports "No changes". One collection with Light/Dark modes (exporters
  may write aliases across collections as variable IDs); text sizes are
  desktop sizes and fluid styles keep scaling; defaults are read from the
  compiled `site.css`. Convention in `docs/howto.md`.*

**Gate:** importing a designer's Figma variables export restyles
colours, typography, buttons and the installed header/navigation
variants across the whole site. *Passed (Nov 29, 2026): the starter
export round-tripped through Figma with no changes; a real Figma export
with edited values, a new uploaded font and dark mode restyled the site.
Fixed on the way: colours exported as DTCG colour objects (Figma made
hex strings string variables), a full dark-mode file, lossy exporter
numbers (`{value, unit: px}` for weights, line heights, durations;
béziers as strings), em choices coming back as px, and a clear warning
for aliases written as Figma variable IDs.*

### Phase 3: Layout & components

*Decisions (Nov 29, 2026): reusable components have no per-copy
overrides: editing any copy edits the master, so every copy changes;
Unlink makes a copy independent. The responsive preview at breakpoints
moves to a later phase. Dragging uses pointer events (touch works, exact
drop line); moving an item never changes its content or styles.*

Order: move API + layers panel, drag on the page, row/column placeholder
with media, reusable components, extended motion, free-form
header/footer.

- [x] Drag to reposition; layers panel for sorting. *Layers panel done
  (Nov 29, 2026): editor bar → Layers shows the page's item tree (read
  from the rendered page), selection synced both ways, containers
  collapse; drag a layer to move its item (before / after / into, with a
  drop line; invalid places show no drop), Alt + ↑ / ↓ among siblings.
  API `item.move` (`ve_admin_move()`: same page, nesting rules from
  `VE_ADMIN_ACCEPTS`, never into itself). Drag on the page done
  (Nov 30, 2026): the grip in the item bar starts it; the deepest
  container under the pointer that takes the item is the target, the
  position follows the pointer (left/right between columns side by
  side); a line or, for an empty container, a box shows where it lands;
  the page scrolls near the window edges; Escape cancels; it looks
  through an overlay header. Move up/down (left/right for columns)
  buttons in the item bar.*

- [x] Add row/column placeholder → pick media from dropdown → set params.
  *Done (Nov 30, 2026): presets "Row, 2 / 3 empty columns" and "Column";
  in edit mode an empty section or column shows "Image or video" (a
  dropdown of the uploaded media with an Upload tile; the pick fills the
  container) and "Add…", an empty row "Add a column", an image or video
  without a file "Choose image / video". Then a small popover sets
  width, aspect ratio and animation (the manifest groups; More styles
  opens the Style panel). The slots are editor UI, never saved. API
  `item.add` takes `media_id`. "Tray first" (drop a thumbnail from the
  tray onto the page) is not done yet.*

- [x] Reusable components (master/instance) + unlink instance.
  *Done (Nov 30, 2026), no migration (migration 001 already had the
  `components` table and `items.component_id`): a copy is ordinary items
  on its page whose root carries `component_id`; after any change inside
  a copy the server stores its tree as the master and rewrites every
  other copy (`admin/lib/reusable.php`, `ve_admin_component_sync()`), the
  API returns the other copies on the page re-rendered (`synced`). Item
  bar: Save as reusable (named), Unlink on a copy; the bar says "in
  <name>" inside a copy. Add menu lists the components; Manage drawer
  renames and deletes (copies stay as plain items). Components never go
  inside each other. A duplicated copy is linked too.*

- [x] Extended motion: scroll reveal, parallax items, fullscreen slider.
  *Done (Nov 30, 2026), all style classes in the manifest, driven by
  `site/js/site.js` (no GSAP needed): reveal effects Blur in and Wipe up
  (a mask, not clip-path: a fully clipped item never counts as in view),
  Animation replay (`anim-repeat`, every time it scrolls into view),
  Items inside one after another (`reveal-children`); Parallax Subtle /
  Medium / Strong (media drift inside their frame, other items move;
  the `translate`/`scale` properties, so it adds to reveal transforms);
  Slider on a row, each column a slide: Slider or Full-screen slider
  (edge to edge, the window's height, text over the image), arrows,
  dots, keys, swipe, Autoplay 5 s (pauses on hover, focus, hidden tab,
  reduced motion, while editing). Without JS: a scroll-snap strip and
  everything shown. Reduced motion: no parallax, no autoplay. site.js
  runs again on a `ve:refresh` event, which the editor sends after
  changes.*

- [x] Container queries for responsive modules (the preview at
  breakpoints moved to "Later").
  *Done (Nov 30, 2026): sections and columns are named containers
  (`section`, `col`). Rows collapse by their section's width (720px: 3–4
  columns become 2; 480px: one column), anything inside a column by the
  column's width (1/3–2/3 widths go full below 480px, captions shrink).
  New row styles "On small screens": Stack when narrow (default), Stack
  sooner, Keep columns; "Order when stacked": Last column first. Every
  item: "Show on" All screens / Larger screens only / Small screens only
  (screen size `$bp-mobile`; while editing such items stay visible,
  faded and hatched). Container widths are SCSS variables in
  `_library.scss`. Type sizes stay viewport-fluid (the token importer
  rescales their `vw` clamp).*

- [x] Free-form header/footer layouts built from reusable components
  (beyond the fixed templates of Phase 2b).
  *Done (Dec 4, 2026): Site › Header & footer › Layout: Template (the
  installed variant) or Built from blocks. Built from blocks stores the
  region as ordinary items on a hidden page (`_header` / `_footer`, draft,
  never routed or listed), rendered on every page in a `display: contents`
  landmark and edited in place like any section: drag, Style, Add,
  reusable components (copies in the header/footer and on the page stay
  in step both ways). Starter blocks on the first switch. New items Menu
  (top / footer menu or social links; the top menu reuses the installed
  nav variant and menu button, so it folds on phones) and Logo & site
  name. The last section of a region cannot be deleted. The editor now
  treats the page and the regions as item roots; the Layers panel still
  shows the page only.*

**Gate:** a new page is built from components alone. *Passed (Dec 7,
2026).*

### Phase 4: Production-ready add-on

- [x] Build script that produces an upload package (admin core + site +
  example config). *Done (Dec 7, 2026): `admin/tools/build.php` (CLI,
  PHP): a folder + zip in `build/`, from the git-tracked files only
  (never `config/config.php`, uploads or local exports), without
  developer parts (`admin/tools/`, SCSS sources, docs except howto).
  Checks first: clean working tree (or `--force`), site.css newer than
  its SCSS, every PHP file lints. `config/build.json` records the commit.
  `--site-only` packs a detached site (no `admin/`). Tested: the package
  installed into an empty database with the installer and served the
  site; with `admin/` removed it still did.*

- [x] FTP deployment guide; DB import/export between localhost and live.
  *Done (Dec 7, 2026): docs/howto.md §5 (host requirements, package,
  upload, config, database, after-deploy checklist) and §7 (both
  directions). `admin/tools/db.php` (CLI) + `admin/lib/dbdump.php` (pure
  PHP, no mysqldump): `export` writes only the project's tables (from the
  migrations), phpMyAdmin-importable, gzip optional, MySQL 8 collations
  written as utf8mb4_unicode_ci for MariaDB, admin accounts only with
  `--with-users`, warns about absolute localhost links; `import` takes its
  own dumps or a phpMyAdmin export of live (skips USE / CREATE DATABASE,
  `--keep-users`), confirms by database name, backs up the local database
  first and lists pending migrations. Live side: phpMyAdmin.*

- [x] Admin core versioning + update mechanism with migrations
  *Done (Dec 8, 2026). Decision: updates arrive by FTP upload of `admin/`
  (no download from a central source; closes the open question).
  `VE_CORE_VERSION` in `admin/version.php` (0.4.0); the database records the
  version that last updated it (setting `core`). `admin/lib/migrate.php` is
  the one migrations runner (installer and Update page). `admin/update.php`
  (logged-in owner, live too): code vs database version, pending
  migrations, backup to `config/backups/` (5 kept, denied to the web) then
  migrate; refuses nothing silently (backup failure stops it unless "I have
  my own backup"); warns when the database is newer than the code. The
  editor bar shows Update / Version mismatch. build.php names the package
  with the version and notes admin/ changes since the last bump. Changelog
  and release steps in howto §6.*

- [x] Detach procedure, tested: remove /admin/, site keeps working
  *Done (Dec 27, 2026): howto §10. Tested with the upload package on a copy
  of the dev site (own database): every page, the 404 page and a redirect,
  with template and block-built header/footer, came out byte-identical
  with `admin/`, without it, and with the accounts and the config `admin`
  block removed too. Renaming the folder is not enough on a live server
  (the login still answers at the new address), so the guide says delete.
  Reattaching (upload `admin/`, add an account) works. No code changes
  were needed.*

- [x] Security: password hashing, CSRF tokens, upload type/size checks,
  rate-limited login
  *Done (Dec 27, 2026), core 0.5.0. Login limit: `admin/lib/throttle.php`,
  migration 005: 10 failures per address in 15 minutes, 100 per account in
  an hour; hashed, kept a day, never exported; off until the migration has
  run so the owner can still log in to update. Reviewed and sound: password
  hashing, CSRF on every write (GET never changes anything), upload type by
  content, size limits. Fixed: response time revealed which emails have an
  account; the login could redirect to another site; sessions outlived a
  password change; `javascript:` links could be disguised in rich text;
  localhost-only tools trusted a proxy's address; a host could show PHP
  errors to visitors; admin pages could be framed; uploads lacked nosniff;
  very large photos could exhaust memory.*

- [x] Backups of DB and uploads
  *Done (Dec 27, 2026), core 0.6.0. `admin/backup.php` (link in the Site
  panel): one zip with `database.sql` + `uploads/`, streamed without a
  temporary copy or the zip extension (up to 4 GB). Automatic: the database
  is saved to `config/backups/` before the first change of each day (14
  kept) and before updates (5 kept); a failure never blocks editing.
  Restore is by phpMyAdmin / FTP or `db.php import`, not a button in the
  editor. Tested on a copy: both kinds restored to identical data and
  files. Guide: howto §12.*

- [ ] Google login (next wave)

**Gate:** deployed to a live client site, and removing the admin core
leaves it intact.

### Later (not scheduled)

- [ ] Responsive preview: the page at each breakpoint (an iframe of the
  public page, view only). Moved out of Phase 3 (Nov 29, 2026).

- [ ] Token import as an admin upload with a preview (the command line
  import exists since Phase 2c).

## Open questions

- [ ] Production DB: MariaDB confirmed, or keep PostgreSQL support from
  day one?

- [ ] Content storage: one JSON blob per item, or typed columns per
  field?

- [ ] Rendering on detach: keep PHP rendering from the DB, or export
  static HTML when a project ends?

- [x] Admin core updates: manual FTP copy, or a version check that pulls
  updates from a central source? *FTP upload + Update page (Dec 8, 2026).*

- [ ] Media: generate resized versions and WebP on upload (needs
  GD/Imagick on the host)?

- [ ] Multiple editors per site, or a single owner account?

- [x] Component bank: the starter kit, now its own repo
  `visualeditor_lib` (local `~/Sites/visualeditor/visualeditor_lib`,
  GitHub `kubasanitrak/visualeditor_lib`). ITCSS layers 1–4 become the
  project core, `5-components/` the variant families, restructured
  into `<family>/<variant>/` folders in Phase 2b. *Decided Nov 24, 2026.*

- [ ] How setup shows that a project's pinned variant is older than the
  bank's.

- [x] Starter kit SCSS under Dart Sass: fixed, not silenced. `@use`
  instead of `@import` (each partial loads the settings and mixins it
  needs), `math.div()` instead of `/`, `color.adjust()` instead of
  `darken()`, declarations moved above nested rules. Ruby Sass can no
  longer compile it. *Decided Nov 24, 2026.*
