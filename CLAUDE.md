# Foundation Theme (Dev) - Omeka S 4.2

## Project Structure

This is a customized version of the Omeka S Foundation theme ("Foundation-Dev", v1.5.3). It is a PHP theme built on the ZURB Foundation CSS framework.

### Repo setup

- **Theme repo** (this directory): `C:\Users\gilsh\source\repos\omeka-foundation-theme - Dev`
  Contains the theme files that get deployed to an Omeka S installation's `themes/` directory.
- **`Relationships.md`** (this directory): the data model — resource templates, the properties
  used as edges, edge directions, standard traversals, and known inconsistencies. **Read it
  before writing or changing any code that walks between item types.**
- **Omeka S core** (read-only reference): `C:\Users\gilsh\source\repos\omeka-s`
  The full Omeka S 4.2 source. Use this to look up core view helpers, controllers, API behavior, default templates, and resource page block logic. Do not modify files here.
- **AdvancedSearch module** (read-only reference): `C:\Users\gilsh\source\repos\Omeka-S-module-AdvancedSearch`
  Installed on the live site. Adds extended property-query types used by the theme's search,
  e.g. `in` (contains), `yrgte`/`yrlte` (year range) and `lres` (is linked with resource
  with ID — the People/Org decade path of the search), available on normal item API
  queries. Never use `lkq`/`resq` alongside another clause: their nested API search reuses
  the adapter's parameter names and corrupts the outer query.
- **Reference module** (read-only reference): `C:\Users\gilsh\source\repos\Omeka-S-module-Reference`
  Installed on the live site. Used for distinct-value aggregation (facet/checkbox lists) via the
  `references()` view helper: `$view->references()->list($fields, $query, $options)`.

### Key directories

- `view/` — Theme view templates (`.phtml` files). Overrides core templates from `omeka-s/application/view/`.
- `view/common/resource-page-block-layout/` — Custom resource page blocks (tab navigation, custom callouts).
- `view/common/block-template/` — Block templates for browse preview, assets, list-of-sites, etc.
- `asset/css/` — Compiled CSS stylesheets (default, inkwell, revolution, seafoam).
- `asset/scss/` — SCSS source files. Compiled via gulp (`gulpfile.js`).
- `asset/js/` — JavaScript files. `site.js` drives the active design chrome (search panel,
  filter drawer, view switcher); `show.js` / `browse.js` are legacy.
- `helper/` — PHP view helper classes (`TabManager.php`, `SecondDegreeResources.php`,
  `ItemRelations.php`, `HomeGraph.php`, `ComposeResourceTitle.php`, `FacetedSearch.php`,
  `ResourcePlaceholder.php`, `ResourceTypeLabel.php`).
- `config/theme.ini` — Theme configuration: metadata, form elements for admin settings, resource page regions/blocks, block templates, page templates.

### Custom additions beyond upstream Foundation theme

- **TabManager** helper — manages tab-based navigation on resource show pages.
- **SecondDegreeResources** helper — fetches and displays resources connected through intermediate resources (second-degree connections).
- Custom resource page block layouts: `tab-navigation`, `customCallout`, `customCalloutFrame`.
- Custom block templates for browse preview (grid/list/toggle), assets (card), list-of-sites (card), page title (accent).
- Multiple resource page regions: `full_width_main`, `main`, `right` sidebar, `left` sidebar.

### Design considerations

- All pages and views should be mobile firendly

## Local tooling

- **PHP 8.3** (matches the omeka.net host) is installed but not on PATH. Full
  path: `C:\Users\gilsh\AppData\Local\Microsoft\WinGet\Packages\PHP.PHP.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe\php.exe`.
  Use it for syntax linting, e.g. `& "<that path>" -l <file.phtml>`. Note: this is
  CLI-only — there is no local Omeka install or database, so the theme cannot be
  rendered locally; render/test by deploying into the VM sandbox site.

## Live site and deployment

- Live site: `https://benyaminiceramics.omeka.net/s/ICDB/page/home`. The site slug was
  `CCC-1` until December 2026; older notes (e.g. `org-event-relationships.md`) still use
  `/s/CCC-1/` URLs, so read those as `/s/ICDB/`. The installation lists two sites; **ICDB is
  the only one that counts** — ignore `/s/CCC`.
- Despite the domain, this is **not** omeka.net shared hosting: it is an isolated host run
  for us by the Omeka team, at `/var/www/html` on AlmaLinux 10.2 (Apache + PHP-FPM 8.3,
  MySQL on localhost, files served from S3 via the S3FileStore module). Gil has SSH with
  full command access as an unprivileged user; root-level changes (PHP extensions, ini
  settings, file ownership outside the theme) are requested from the Omeka team.
- Deployment is `git pull` on the host, so pushing to `master` ships.

## Performance probes

`helper/PerfProbe.php` is the theme's own request profiler, built for optimization.md and
kept afterwards. **It stays in the theme deliberately** — it is inert without the token, it
costs nothing when unarmed, and it is the only way to see where a page's time goes on this
host. Read `optimization.md` before using it: that file holds every measurement taken so
far, what turned out to be true, and what turned out to be an artefact.

It is inert unless both a stage param and the shared token are present:

| Page | URL |
|---|---|
| Home | `…/page/home?hgdebug=N&probe=TOKEN` |
| Search results | `…/item?types[]=17&fsdebug=N&probe=TOKEN` |
| Item show (any of the three partials) | `…/item/<id>?irdebug=N&probe=TOKEN` |

`TOKEN` is the `PerfProbe::TOKEN` constant — the only copy; rotate by editing it. Without
it the page renders normally, which matters because the dump reports the database host and
name and the PHP configuration.

`N` is the stage to stop after, numbered per call site. Home: 1 = image pool, 2 = hero,
3 = discover tiles, 4 = selected-items fragment (add `&selected_items=1`). Search:
1 = parseParams, 2 = computeResultIds, 3 = sectionResults (every section's first batch),
4 = decadeFacets, 5 = columns (every drawer column; 5 runs everything). Stages 4 and 5 include the facet counts.
The per-section title sort runs inside stage 2 (`totalCount()` builds the sorted section
lists), so stage 3 is only the hydration of each section's first batch.

`irdebug` is shared by all three item-show partials — a request renders exactly one of
them, so there is no ambiguity, but the stage numbers mean different things per template:

| Partial | Templates | Stages |
|---|---|---|
| `item-person-org.phtml` | 17, 18 | 1 = eventsByRole (Person) / eventPeople (Org), 2 = events (Person: and eventOrganizations), 3 = documents |
| `item-event.phtml` | 16 | 1 = parentResource, 2 = creatorGroups, 3 = eventAgents (orgs and people), 4 = relatedDocsAndPhotos |
| `item-document.phtml` | 15, 20 | 1 = parentResource, 2 = files |

Stage 2 is the useful one in each: on a Person/Org it brackets the reverse role-property
traversal, and on an Event it brackets `creatorGroups()`, whose cost is the
lazy-loading of each credited resource rather than queries of its own.

The dump prints each stage twice — template-relative and request-relative — so bootstrap
time before the template appears as its own line. It installs a Doctrine `DebugStack` SQL
logger for per-stage query counts and timings, lists the slowest and most-repeated
statements, and prints an environment block (Xdebug / OPcache / APCu state, raw ini values,
Doctrine cache driver classes, `files/` writability, DB round-trip latency).

Add `&probeexplain=N` to also `EXPLAIN` the N slowest logged `SELECT`s, printing each
statement in full with its bound parameters and MySQL's plan. Off by default; the ordinary
report truncates statements at 150 characters, which is fine for spotting an N+1 but not for
diagnosing one query.

Helpers that keep their own marks (`HomeGraph`) expose `marks()` and `startedAt()` and are
merged into the timeline via `$probe->attach($helper)`. To instrument a new page: call
`$this->PerfProbe()->begin('<param>')` at the top of the template, then `$probe->stage(N,
'label', $detail)` at each point of interest — `stage()` dumps and exits when `N` matches
the requested level, so numbering runs in template order.

### Running it

**Measure from the host over loopback, never from Windows** — WAN and TLS add about a
second and hide what changed. Plain `http://127.0.0.1` 301-redirects to HTTPS, so resolve
the real hostname to loopback instead:

```
curl -sk --max-time 120 -w '\n== total %{time_total}s ==\n' \
  --resolve benyaminiceramics.omeka.net:443:127.0.0.1 \
  'https://benyaminiceramics.omeka.net/s/ICDB/page/home?hgdebug=3&probe=TOKEN'
```

Pipe through `sed -n '1,12p'` rather than `head` if you only want the timing table; `head`
closes the pipe under curl. Do not wrap the call in `sleep`: the dump only arrives when the
page finishes, so a foreground sleep looks like a hang.

### Reading the output

Columns are: `req` (seconds since `REQUEST_TIME_FLOAT`), `tpl` (since template start), `+q`
and `q` (queries in this stage / cumulative), `+sql` and `sql` (SQL seconds, same). The
first row is framework bootstrap — everything before the template runs. A stage that is slow
with few queries and little SQL time is PHP work, usually class loading.

**Check the environment block before trusting any number.** Two traps cost real time during
Phase 0–2: measurements taken with no opcode cache are not comparable to current ones (they
were ~20× slower at bootstrap), and measurements taken while the host is busy with something
else inflate SQL times several-fold. If DB round-trip max is far above the median, the box is
contended — re-measure later rather than optimising against it.

## Conventions

- Templates use PHP short echo tags (`<?= ?>`).
- View helpers are called via `$this->helperName()` in `.phtml` files.
- Theme settings are accessed via `$this->themeSetting('setting_name')`.
- CSS: the **legacy** theme stylesheets (`default`, `inkwell`, `revolution`, `seafoam`) are
  compiled from SCSS via gulp — edit `.scss`, not those `.css`. The **new design system** lives
  in `asset/css/site.css`, which is **hand-maintained** (ported from `designs/*.css`, no SCSS
  source) — edit it directly. `site.css` is appended last in `layout.phtml` so it wins.
- The theme targets Omeka S ^4.1.0 (currently running 4.2).

## Content type order

Whenever content types are listed, or items are shown grouped by content type, the order is:

1. ארגונים (Organizations, 18)
2. אירועים (Events, 16)
3. א.נשים (People, 17)
4. מדיה (Media / Documents, 15)

`ResourceTypeLabel::TYPES` is the one copy of every type label, keyed by template id
(`label`, `single` — the singular form, the item-page hero label — `desc` — the
search-panel description — and `browsable`), in this order. It also holds Photographs
(20, `צילומים` / `צילום`), marked not browsable. People are `א.נשים` everywhere, singular
included: the chrome, the search drawer, the item-page hero label and the parent-bar
back-link.

To list the content types, iterate `$this->plugin('ResourceTypeLabel')->contentTypes()`
(template id => entry, browsable types only, in order) rather than writing the four types
out at a call site. The search drawer does the same through `FacetedSearch::typeFacets()`.
Never reference a theme helper by class name (`OmekaTheme\Helper\...`), constants included:
Omeka only `require_once`s a theme helper's file when the helper is first fetched from the
helper manager, so a bare class reference is a fatal "class not found" on any page where
nothing has used that helper yet.

## Site chrome (header and footer)

`view/common/site-header.phtml`, rendered on every page by `layout.phtml`, has three parts:

- `.top-menu` — its own row at the very top: حول (`about-a`), אודות (`about-h`), About
  (`about-e`), יצירת קשר (`contact`).
- `.utility-bar` — the logo (`max-height: 64px`) and the search trigger. **There is no
  hamburger menu.**
- `#search-panel` — the slide-in panel: a search form (`q` + `types[]` checkboxes) and, below
  it, the content-type browse links (`?types[]=<id>`), each with its item count and a
  one-line description. The counts are one `HomeGraph::typeCount()` query per type, on
  every page.

`view/common/site-footer.phtml`: site logo, two link columns — the About pages (אודות
`about-h`, حول `about-a`, About `about-e`), then יצירת קשר (`contact`), שליחת חומרים
(`send`), מדיניות פרטיות (`privacy`), מדיניות נגישות (`accessibility`) — and the Beit
Benyamini partner logo (`asset/img/benyamini-logo.svg`) above the social icons. The
footer no longer lists content types.

For a logged-in user who may open the admin (`userIsAllowed('Omeka\Controller\Admin\Index',
'index')`, the same check as core `UserBar`), the footer adds a third column,
`.footer-links.footer-admin`: ממשק ניהול (admin dashboard) and, on an item show page,
עריכת הפריט (that item's admin edit page, only if `userIsAllowed('edit')`). Both open in a
new tab. The footer is rendered by the layout and has no
`$item`, so the item id is read from the route (`__CONTROLLER__` = item, action show). This
is independent of the site's "show user bar" setting.

The home hero (`page-template/home.phtml`, `.hero-split`) puts the search box with
content-type checkboxes on the right and the banner image on the left; it submits the same
`q` / `types[]` params as the panel.

Below the hero, the home page has two sections:

- **סוגי תוכן** — one tile per content type, iterating `contentTypes()`. Each label is
  `.label-name` (type), `.label-count` (live count) and `.label-desc` (the type's `desc`).
- **פריטים נבחרים** — a 4-column masonry of random Documents and Photographs connected to
  the Organizations in item set 4211 (`HomeGraph::orgDescendantPool()`): media that credit
  an Organization directly (`ItemRelations::DIRECT_DOC_PROPS`), and media of its Events
  (Events found through 13 and the role properties, media through 13). Fetched by
  `site.js` as the `?selected_items=1` fragment. An item with no image of its own shows its `ResourcePlaceholder` image, capped
  at 200px (`.masonry-image-wrapper.is-placeholder`). Each caption is
  `ComposeResourceTitle::tagged()` — the one copy of this construction, shared with the
  search-results cards: `<span class="type-tag">type name</span>` (orange), two spaces
  (`&nbsp;` plus a space, so they don't collapse), then `withoutType()`, returned as
  escaped HTML. The type name comes from
  `ComposeResourceTitle::typeName()`: `dcterms:type` for Organizations, Events, Documents
  and Photographs; for a Person, `ItemRelations::personRoleLabel()` — the role they hold
  in Events (one role: that one; several: creator 501, else curator 502, else the first
  role label sorted ascending). With media only, the Person branch does not occur in
  this grid today. A resource with no type name gets the tag חסר
  (`ComposeResourceTitle::MISSING_TYPE`) in `#f4b5a5` (`.type-tag.is-missing`); that
  fallback lives only in `typeTag()`.

Every page ends with an orange back-to-top button (`.back-to-top`, `href="#top"`), rendered
by `layout.phtml` between `<main>` and the footer.

## Documentation policy

When a change is **major** — a new view helper or feature, an architectural decision, a new
param/URL scheme, a new module dependency, or a change to established traversal/query rules —
**flag that documentation is needed and update it in the same change.** At minimum: add or
update the relevant section of this `CLAUDE.md`, and update docblocks on any new/changed
helper. Do not leave a major change documented only in commit messages or chat. Trivial
changes (copy tweaks, small style/markup fixes, bug fixes with no interface change) do not
require this.

Anything that touches the **data model or graph traversal** — a new edge, a new property id, a
changed direction, a new item type, or a newly discovered inconsistency — must also be recorded
in `Relationships.md` in the same change.

## SecondDegreeResources usage policy

The edges themselves are documented in `Relationships.md`; this section covers which code may
implement them.

The `SecondDegreeResources` helper encapsulates tested traversal logic for the
site's Event-centric graph (Document/Photograph → Event → Organization, and
Event → Person via creator roles). On all pages **other than the home page**,
use this helper for second-degree connections. Its logic has been tested in
production; **any change to its behavior must be discussed before implementation.**

The home page may use a leaner, purpose-built lookup for performance (it resolves
many random items per request), but it should **reuse code/logic from
`SecondDegreeResources` where possible** rather than diverging. Do not silently
fork its traversal rules.

## Item show pages

`view/omeka/site/item/show.phtml` routes by resource template id to a bespoke full-page
partial; anything not in the table below falls through to the block-based rendering
configured in `config/theme.ini`.

| Template | Partial | Design |
|---|---|---|
| People (17), Organizations (18) | `view/common/item-person-org.phtml` | `Designs/item.html` |
| Documents (15), Photographs (20) | `view/common/item-document.phtml` | `Designs/item-child.html` |
| Events (16) | `view/common/item-event.phtml` | `Designs/item-child.html` |

All three share the same chrome: a back-link parent bar, a hero, an expandable details
drawer and the `commentForm` feedback card. Person/Org and Event pages add a results
grid with a grid/list switcher: a Person gets their Organizations, Events and
Documents, an Organization its Events, People and Documents, an Event its
Organizations, People and the Documents and Photographs that reference it.
**A Document/Photograph page** has a single section, קבצים, and only when the item has more
than one file (`ItemRelations::files()`, media with an original file): all its files, the
hero's included, in the same section style, 8 at a time (`?section=files&offset=N`). Each is
a `view/common/file-card.phtml` card (thumbnail; the media's title, else its file name) that
opens the original file in a new tab. The page does not list the Event's credited Agents.

**An unavailable Document** is one (template 15 only) with any `dcterms:accessRights` value,
whatever its text (`ItemRelations::isUnavailable()`). Its page gets the body class
`is-unavailable` (muted hero, gray image under an orange gradient) and the note
הפריט אינו זמין כרגע לצפייה, and prints no link to its files: no hero link, no קבצים section,
and an empty `?section=files` fragment. `bibo:uri` links still show, and cards elsewhere are
unchanged. This is display only: the files themselves stay public at their URLs.

### Hero intro

The top of every item hero is one shared partial, `view/common/item-hero-intro.phtml`
(params `item`, and `roleAnchors` for a Person). In order, each line only when it has
content:

| Line | Content |
|---|---|
| `.hero-label` | `ResourceTypeLabel::single()`: ארגון / אירוע / א.נשים / מדיה (צילום) |
| `.hero-title` | `displayTitle()`; on a media page `ItemRelations::titleOrFileName()`: an untitled item shows its first file's uploaded name (`fileName()`) |
| `.hero-dates` | Event: `dcterms:date`. Person: `ceramic:birthDate - ceramic:deathDate`; birth alone `נ׳ <birth>`, death alone `נפ׳ <death>`. Orgs and media: none |
| `.hero-anchors` | joined by ` / `. Org and media: `dcterms:type`; media related to an Event get a second `.hero-anchors` line with that Event's types. Event: `dcterms:type` then `cidoc:P19i_was_made_for`. Person: their role names, each linking to its `#event-group-N` subsection |
| `.unavailable-note` | an unavailable Document only |
| `.hero-description` | `dcterms:description` |
| `.hero-external-links` | `bibo:uri`, headed קישורים חיצוניים |

`bibo:uri` is therefore not in any details drawer. The parent bar (child pages) sits
above the partial; the creators cloud (Event pages only) and the details drawer follow it,
per template.

### Thumbnail titles and the shared card

Every thumbnail on the site that is **not a hero image** is labelled with the
`ComposeResourceTitle` construction rather than the bare `dcterms:title`: the home page's
masonry and discover tiles, and the `.archive-item`
result cards on the search-results, Person/Org and Event pages. Hero images keep
`displayTitle()`. `ComposeResourceTitle` is the single source of truth — do not rebuild a
title anywhere else.

Where the card prints an `.item-type-grid` chip above the title, the title must not repeat
the type. `ComposeResourceTitle::withoutType()` / `partsWithoutType()` own that rule: they
drop the leading part **only for Documents (15) and Photographs (20)**, the sole branch
whose `parts()[0]` is a type. An Event, Person or Organization leads with its own title, so
dropping the first part there would lose the name. Never do the dropping at a call site.

`view/common/archive-item-card.phtml` is the one copy of the result-card markup, shared by
`search-results.phtml`, `item-person-org.phtml` and `item-event.phtml` (each previously held
an identical copy). Params: `resource` and `showType` (default true; no
page passes false today), `tagged` (default false — the search-results and item-page sections pass true: the
grid title becomes `ComposeResourceTitle::tagged()`, the home masonry's caption, the list
title becomes `taggedName()` — the same orange type tag before the plain title — and the
chip is dropped since the tag names the type) and `namesOnly` (default false — the People
section passes true: its list view is the plain name alone, no tag, thumbnail or other
columns, via `.archive-item.names-only`); the placeholder image is no longer passed in, it
comes from `cardData()` (see **Thumbnail placeholders**). It renders **both** titles —
`.item-name-composed` and `.item-name-plain` — and `site.css` picks one per view mode: the
composed title in grid view, where `.is-grid .meta-col:not(.title-col)` hides every other
column, and the plain title in list view, which has its own artist/date/medium columns and
would otherwise say the same things twice. Flipping that choice is deleting the
`.is-list .item-name-*` rules; no JS is involved, the switcher is a class toggle.

A tagged **Event** card (`.is-linked-card`) has one title in both views,
`ComposeResourceTitle::taggedLink()`: the orange `dcterms:type` tag, two spaces, then the
plain title as a link to the Event. Grid view shows that title alone; list view has four
columns: thumbnail, title, year (`cardData()`'s `year`, the first four digits of
`dcterms:date`) and participants (`ItemRelations::participantLinks()`: every Agent
`creatorGroups()` returns — all role properties, no role labels, each Agent once — sorted
by name with `ComposeResourceTitle::nameSortKey()`, the section-sort rule, Hebrew first;
each name links to its page, names separated by a space with no-break spaces inside each
name). The title and participant links are underlined. Links cannot nest, so such a
card's `.item-link` is a `<div>` and only the image (`.item-visual-link`) and the links
inside it are links.

A tagged **Document or Photograph** card (the מדיה section of the search results, the
`?types[]=15` list page and the item pages) shares the Event card's `.is-linked-card`
markup, list columns and column widths: thumbnail, `taggedLink()` title, year (its own
`dcterms:date`) and participants (`participantLinks()`, which reads its parent Event's
credits through `creatorGroups()`). Grid view keeps the `tagged()` caption, as a
non-underlined link.

### Section labels and the parent bar

`helper/ResourceTypeLabel.php` owns the resource-template -> section-label mapping
(`ResourceTypeLabel::TYPES`, the same list as **Content type order** above):
Documents (15) `מדיה`, Events (16) `אירועים`, People (17) `א.נשים`,
Organizations (18) `ארגונים`, Photographs (20) `צילומים`; anything else is `null`.
The item-show hero label is the singular form, `single()` (see **Hero intro**). Do not
hard-code one of these strings at a call site.

The `.item-parent-bar` back-link text is built by **`ItemRelations::parentLinkTitle()`**,
which takes whatever `parentResource()` returned and composes it by template. The
`חזרה אל: ` prefix stays in the template; everything after it comes from the helper:

| Parent | Link text |
|---|---|
| Event (16) | `<dcterms:type> - <event title>, <org>, <year>` — the org is the Event's own `parentResource()`, the year its raw `dcterms:date`; an Event with no `dcterms:type` falls back to the section label (`אירועים`) |
| Person (17) / Organization (18) | `<section label>, <title>` |

Empty parts are dropped, so a missing org or date leaves no stray comma. This is **not**
`ComposeResourceTitle` — that helper's Event form leads with the title and carries creators
and solo/group, and it stays the single source of truth for *thumbnail* titles.

The search drawer's type checkboxes come from the same list
(`FacetedSearch::typeFacets()` -> `contentTypes()`), which leaves Photographs out.

The parent bar is rendered **inside** `.hero-text`, above the `.hero-label`, so the hero
`<section class="section-container item-hero-grid condensed">` is the first element in
`<main>`. It carries no `section-container` class of its own there, and
`.hero-text .item-parent-bar` drops the full-width divider and the leading padding.

### Thumbnail placeholders

A resource with no image of its own gets a per-template stand-in, and
`helper/ResourcePlaceholder.php` is the single source of truth for that mapping:
Documents (15) and Photographs (20) `place-holder_51.png`, Events (16)
`event-placeholder.png`, People (17) `person-placeholder.jpg`, Organizations (18)
`org-placeholder.jpg`. Any other template gets `null`. Do not hard-code a placeholder
path at a call site. The helper owns the mapping and nothing else — resolving a
resource's *real* thumbnail stays in `ItemRelations::cardData()` (including the
Event's borrowed Document image) and in `thumbnailDisplayUrl()` at the hero call sites,
so it forks no traversal rule.

It applies in two places. `cardData()` falls back to it after the real-thumbnail
resolution and reports `isPlaceholder`, so **every** result card on every page is
covered; the `placeholderThumb` param `search-results.phtml` used to pass into
`archive-item-card.phtml` is gone. The three item-show heroes fall back to it inline
(`$this->ResourcePlaceholder($item)` — exact case, as with every theme helper) and set
`$heroIsPlaceholder`, which puts `.is-placeholder` on the `.hero-visual` wrapper.

**A placeholder is never blown up to the size of a real image.** In the grid it is
capped at 200×200, where the inherited `object-fit: contain` letterboxes the taller
`event-placeholder.png` (544×701) rather than stretching it. In both heroes — full-size
and condensed — it renders 200px wide with auto height instead of filling the column;
on a video Document the surrounding `.hero-file-link` shrinks to match, which is why
that selector is repeated at higher specificity in `site.css`.

On a **video Document** — a `bibo:uri` and no media — `primaryFileLink()` is non-null
while the thumbnail is null, so the placeholder renders wrapped in the
"צפייה בסרטון" `.hero-file-link`. That is intended: the affordance is real.

On the home page, the content-type tiles (`HomeGraph::imagePool()` / `discoverTile()`)
only select resources with a confirmed image, so they never show a placeholder. The
פריטים נבחרים masonry does: `orgDescendantPool()` falls back to `ResourcePlaceholder`.

**Person and Organization pages** both render sections in the search-results style, but
not the same ones.

A **Person** page has three, with tagged cards and the sticky header and count described
for an Organization below:

| Section | Source | Order |
|---|---|---|
| **ארגונים** | `eventOrganizations()` — the Organizations of their Events, hosts (`dcterms:relation`) and credited alike | by name, `nameSortKey()` |
| **אירועים** | `eventsByRole()` — one subsection per role, in the order of the hero's role list, with the `#event-group-N` anchors that list links to | by date within a role |
| **מדיה** | `relatedByTemplate($events, 15)` — the Documents of their Events, each once | by date |

Each role subsection renders its own first 8 cards and has its own load-more button, so
every anchor exists from the start; its fragment adds `&group=<index>` to
`?section=16&offset=N`. An Event under two roles appears in both subsections and is counted
once in the section header. A Person has no direct Document edge: do not change what
**מדיה** means for a Person.

An **Organization** page renders three flat sections in the search-results style, in
the content-type order, each headed by its `ResourceTypeLabel` label and count (the
sticky `.result-group-header`), with tagged cards (`tagged => true`, as on the search
page) in four columns (`.search-sections`):

| Section | Source | Order |
|---|---|---|
| **אירועים** | `events()` — `dcterms:relation` and the role properties | by date, oldest first |
| **א.נשים** | `eventPeople()` — People credited on those Events under any role property; names-only in list view | by name, `nameSortKey()` |
| **מדיה** | `orgDocuments()` — `directDocuments()` plus the Documents of its Events, each once | by date |

Each section renders its first 8 cards; **טען עוד פריטים** fetches the next 8 from
the item URL's `?section=<template id>&offset=N` fragment, which computes only that
section's list and returns the bare cards (`site.js` `setupSectionLoadMore()`, shared
with the search page). Rendering every card up front took ~4s on an Org with 295
People (item 1819). The feedback card
follows, as on a Person page. The details drawer (after the hero's external links)
holds only שמות נוספים (`dcterms:alternative`) and קישורים לזהות
(`dcterms:isReferencedBy`) on an Organization; a Person also has שם פרטי / שם משפחה.

The section markup — header with count, first batch of tagged cards, load-more button —
is one shared partial, `view/common/item-sections.phtml` (params `item`, `sections`
keyed by template id with `label` / `resources` / `namesOnly` and optional `groups`, and
`batch`; a section's optional `card` names another card partial), used by the Person,
Organization, Event and media pages. Each page answers its own `?section=&offset=` fragment,
since only it knows how to compute one section's list.

An **Event** page has the same kind of sections below the hero,
with the grid/list switcher, then the feedback card:

| Section | Source | Order |
|---|---|---|
| **ארגונים** | `eventAgents($event, 18)` — Orgs the Event references via `dcterms:relation`, plus Orgs credited under any role property | by name, `nameSortKey()` |
| **א.נשים** | `eventAgents($event, 17)` — People credited under any role property; names-only in list view | by name |
| **מדיה** | `relatedDocsAndPhotos([$event])` — Documents and Photographs that reference it via `dcterms:relation`, each once (`?section=15` covers both) | by date |

Mentioned Orgs and People (`ceramic:mentionedOrganization` / `ceramic:mentionedPerson`)
stay in the details drawer only. The hero's creators cloud stays as well, so a credited
Agent appears both there (under their role) and as a card.

The item-child pages set the body class to `item-child` **only**. Adding `item` would pull
in `.item .item-hero-grid` and `.item .hero-title` from `site.css`, which restyle the
full-size hero and must not apply to the condensed layout.

All the CSS these pages need already exists in `asset/css/site.css` (`.item-parent-bar`,
`.item-hero-grid.condensed`, `.item-child .hero-file-link`, `.creators-link-cloud`,
…) and all the JS in `asset/js/site.js` (`setupItemDetails`,
`setupViewSwitcher`, and `setupSectionLoadMore` for the item-page
sections' load-more).

**Not implemented:** the newer modal feedback form (`.item-feedback-open-btn` /
`#item-feedback-modal`) from the design has no CSS in `site.css` and no JS in `site.js`;
the pages use the inline `commentForm` card instead.

`helper/ItemRelations.php` supplies the data. Beyond the Person/Org methods it exposes:
`parentResource()` (the parent-bar target), `creatorGroups()` (**Agents** grouped by
creator-role property), `relatedDocsAndPhotos()`, `eventAgents()` (an Event's Organizations or People, for
its page's sections), `orgDocuments()` and `eventPeople()` (the Organization page's
מדיה and א.נשים sections above), `eventOrganizations()` (the Person page's ארגונים section; it
and `eventPeople()` read `eventAgents()` per Event), `directDocuments()` (an Org's own Documents, read by
`orgDocuments()`; these four return `[]` for any other template), and
`primaryFileLink()` (the hero "open file" target, or the YouTube link for a video
Document), and `cardData($resource, $showType = true)` (one card's columns; its `composed`
key is the ComposeResourceTitle title, with the type dropped when `$showType` and a type
chip will be shown, and `name` stays the plain display title for list view).

**The creators cloud carries Organizations as well as People.** The role properties in
`ItemRelations::ROLE_PROPS` take an *Agent* — template 17 or 18 — so `creatorGroups()`
returns both, People first then Orgs within each role group, with no visual distinction.
Its groups are ordered יוצר.ת (`ceramic:creator` 501), אוצר.ת (`ceramic:curator` 502), then
the other roles by label, ascending. For a Document/Photograph it returns its Event's groups,
which only the cards' participants column uses. A Person/Org page's `eventsByRole()` keeps the
`ROLE_PROPS` order.
Its group key is therefore **`agents`**, not `people`; `item-event.phtml`
iterates `$group['agents']`. Symmetrically,
`eventsByRole()` groups an Organization's Events by role the way a Person's already were,
with the `dcterms:relation` (affiliation) Events kept as one leading *unlabeled* group and
never duplicated into a role group. See `Relationships.md` §2–§4.

## Faceted search / results page

The site search and its results page are implemented **theme-side**, deliberately **not** using
the AdvancedSearch module's facets. The *domain* column holds values that live on Events but
must also filter Documents by walking the graph (Document → its Event → the Event's domain),
which AdvancedSearch/Reference cannot facet across.

**Two drawer modes** (`FacetedSearch::columns()`, fixed when the request is parsed):

| Mode | When | Columns |
|---|---|---|
| Search | zero or several `types[]` (header search, home hero) | סוגי תוכן (types, no counts), שנים, תחום (Events/Documents only) |
| List | exactly one `types[]` — the content-type pages linked from the home page, e.g. `?types[]=18` | that type's own columns, below; no type column, the type rides as a hidden `types[]` |

| List page | Columns |
|---|---|
| ארגונים (18) | שנים and תחום through the Org's Events; סוג ארגון = own `dcterms:type` (custom vocab #3) |
| אירועים (16) | שנים, תחום and סוג אירוע (`dcterms:type`, custom vocab #8) — all the Event's own |
| א.נשים (17) | שנים and תחום through their Events; תפקיד = the role properties (`ROLE_PROPS`) under which an Event credits them, labelled by the Event template's alternate labels, plus **אחר** for People holding no role |
| מדיה (15) | שנים (own date, else the related Events' dates); סוג מדיה = הזמנה / קטלוג / עיתונות (`MEDIA_KINDS`, exact `dcterms:type` match) + **אחר** for every other type or none; שיוך = the template of the `dcterms:relation` target (ארגונים / אירועים / א.נשים) |

An Org's Events are those that point at it via `dcterms:relation` **or** a role property
(as `ItemRelations::events()`), in both modes. Each column is matched on its own: an Agent
ticked for a decade and a domain may match through two different Events. Params of another
mode or type are dropped by `parseParams()`.

**Facet counts.** Every checkbox except the search-mode type column shows `(N)`: the number of results the search
would return with that entry as its column's only selection and every *other* column as it is,
so ticking entries never changes the counts in their own column. Unticked entries with a count
of 0 are hidden; ticked ones always show, so they can be unticked. In search mode, domain
counts cover Events and Documents only, since the domain filter does not apply to People/Orgs
there; when neither type is selected (the column is disabled) both are counted. Counts are computed on the server for
the submitted search, so ticking types in the open drawer does not update them until
**סינון** is pressed. Each count re-runs the result resolution with the state swapped
(`resolveWith()`), with `scalarIds()` memoized per query. The People/Org decade path is one
id-only query per decade (`agentsLinkedFromEvents()`, AdvancedSearch `lres`); no Event is
hydrated; the domain and role paths use the same query. A Document's relation targets (for
שיוך and the decade fallback) come from one DQL read of its `dcterms:relation` values
(`documentRelations()`, as `ComposeResourceTitle::sortKeys()` does). Until 2026-12-16 the decade
path read every dated Event's values, which took the default search to 7–15s (see
`optimization.md`). Measure the counts with `fsdebug=4` (decades) and `fsdebug=5` (every column).

**Pieces:**
- `helper/FacetedSearch.php` — all query logic. Parses the request, does a *resolve-then-union*
  of id-only (scalar) item queries per selected type, returns the sectioned results plus the
  drawer's columns with their counts (`columns()`). It **reuses `ItemRelations`
  constants/traversal rules and must not fork them** (same policy as SecondDegreeResources
  below). Candidate decade and domain values come from the Reference module.
- `view/common/search-results.phtml` — the results layout: 3-column filter drawer rendered from
  `columns()` (with
  **סינון** and **חיפוש חדש**) and the result sections. Rendered by a branch in
  `view/omeka/site/item/browse.phtml` when search params are present (item-set / plain browse
  are unaffected). The result cards come from the shared `view/common/archive-item-card.phtml`
  with `tagged => true` (see **Thumbnail titles and the shared card**).
- `view/common/site-header.phtml` — the search panel form and its content-type links feed the
  results page, as does the home hero's search form.
- `asset/js/site.js` → `setupSearchFilters()` — filter-drawer toggle and, in search mode only,
  gating of the domain column; `setupSectionLoadMore()` — the per-section load-more buttons; `setupOverlays()` —
  any `.open-search-panel` element (the drawer's **חיפוש חדש**) opens the search panel like the
  header magnifier, first copying its own form's state into the panel: the search term and
  the content types currently ticked in the drawer (including changes not yet submitted), or a
  list page's hidden type.

**Sections, no paging.** Results are grouped into one section per selected content type,
in the content-type order (`FacetedSearch::sections()`, iterating `contentTypes()`), each
headed by its `ResourceTypeLabel` label and result count; empty sections are omitted. A
section renders its first `FacetedSearch::SECTION_BATCH` (8) cards in 4 columns
(`.search-sections`, desktop only; the 1024px/600px rules take over below that). Its **טען עוד פריטים** button fetches the next 8 from a fragment of the
same browse URL: the current search params plus `section=<template id>&offset=N`, answered
by `browse.phtml` with the bare cards (`sectionResults()`) and appended by `site.js`. Ids are
resolved per type (`sectionIds()`, memoized); only the shown batch is hydrated. The old
`page` param and pager are gone.

**Section sort.** `FacetedSearch::sortSection()` orders each section's full id list once
(memoized with it), so offsets page through a stable order. **Events and Media sort by year,
oldest first** (`sortYears()`: the earliest four-digit year of `dcterms:date`; a Document with
none takes its related Events' earliest year, as the decade column does; undated last), then
by title. **People and Organizations sort by title.** The title keys come from
**`ComposeResourceTitle::sortKeys($ids, $templateId)`** — the text
`withoutType()` starts with, computed without hydrating: the own title for People, Orgs and
Events (an Event's composed title leads with it); for Documents/Photographs, the title of the
first `dcterms:relation` target when it is an Event, else the Document's own title — the same
branches as `documentParts()`, which must be kept in step with it. That costs one API
`return_scalar => title` query per section plus, for Documents, one DQL read of their relation
values (entity manager reached through a representation's service locator, as `PerfProbe`
does; Omeka's visibility filters apply). Comparison is case-insensitive by code point
ignoring leading punctuation; **Hebrew titles come first** in every section, then all others
(digits, then Latin); untitled last, ties by id.

**Param scheme** (on the item browse route): `q` (title *contains*, property `dcterms:title`
type `in`), `types[]` (template ids 18/16/17/15 = Organizations/Events/People/Documents),
`decades[]` (start year, or `none`), `domains[]` (`cidoc:P19i_was_made_for`, custom vocab #9,
or `none`), and in list mode `kinds[]` (the type column: a `dcterms:type` value, or `none`),
`roles[]` (role property id, or `none`) and `links[]` (template id 18/16/17). In search mode
the domain column is active only when Events(16) or Documents(15) are selected, and a Document
is matched through the Event it relates to. Event *domain* lives in `cidoc:P19i_was_made_for`
on the Event, whatever its `dcterms:type` (most domain-bearing Events are untyped or תערוכה).

`decades[]`, `domains[]`, `kinds[]` and `roles[]` accept the value `none` (`FacetedSearch::NONE`),
shown as the last checkbox in its column and OR'd with the other values:

- `decades[]=none` (ללא תאריך) — Events with no `dcterms:date`; Documents with no date of their
  own and no dated related Event; People/Orgs linked to no dated Event, including those with
  no Event at all.
- `domains[]=none` (ללא תחום) — Events with no domain; Documents none of whose related Events
  has a domain, including Documents related to no Event (a Document related to one Event with
  a domain and one without does **not** match); People/Orgs linked to no Event with a domain.
- `kinds[]=none` — items with none of the column's listed values: for Orgs/Events every type
  present, so "no type" (ללא סוג); for Documents every type but `MEDIA_KINDS` (אחר).
- `roles[]=none` (אחר) — People credited by no Event under any role property.

The decade list itself comes from Events and Documents only; Photographs are left out because
the search never returns them.

Fragment-only params: `section` (template id) and `offset` (see **Sections, no paging**).
The same two params on a Person's, Organization's or Event's item URL return that page's section
cards, with `group` (role index) added for a Person's Events (see **Item show pages**).

**Open items:** Photographs (template 20) are currently folded into Documents rather than shown as their
own checkbox.

## Looking up Omeka S internals

When you need to understand how a core feature works (view helpers, API queries, resource representations, block layouts), look in the omeka-s repo:

- View helpers: `omeka-s/application/src/View/Helper/`
- Default site templates: `omeka-s/application/view/omeka/site/`
- Common partials: `omeka-s/application/view/common/`
- API adapters: `omeka-s/application/src/Api/Adapter/`
- Entity representations: `omeka-s/application/src/Api/Representation/`
- Block layouts: `omeka-s/application/src/Site/BlockLayout/`
- Resource page block layouts: `omeka-s/application/src/Site/ResourcePageBlockLayout/`
