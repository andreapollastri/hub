# hub.web.ap.it — the docs site

The site Netlify publishes from `docs/` is **built**, not written by hand: change the sources here, run the build,
and commit both. It shares the look and the machinery of [checkin.web.ap.it](https://checkin.web.ap.it/),
[conn.web.ap.it](https://conn.web.ap.it/), [larapilot.web.ap.it](https://larapilot.web.ap.it/),
[studio.web.ap.it](https://studio.web.ap.it/), [hackly.web.ap.it](https://hackly.web.ap.it/) and the other sites of
the family, in Hub's indigo. The generator was copied from `andreapollastri/checkin` and adapted.

It lives beside the application, on `main`.

| Source | What it is |
| --- | --- |
| `pages/home.php`, `pages/404.php` | The home page and the page for an address that is not there |
| `readme-pages.php` | **The docs.** The `## ` sections of `README.md` are pages, and so are the files of `docs/` (`git.md`, `webhooks.md`, `api.md`, `packages.md`, `mirror.md`, `production.md`, `updates.md`, `backups.md`, `security.md`, `roadmap.md`, `cipi.md`) and `CHANGELOG.md`: one text to keep right. The map at the top says which section or file goes to which address |
| `partials/layout.php` | The shell of every page: head and SEO, header, docs sidebar and table of contents, footer with the family, search |
| `helpers.php` | `shot()`, `clips()`, `term()`, `install_player()`, `code()`, `callout()`, `table()`, `cards()`, `icon()`, `logo()`, the addresses of the screenshots (`shot_url()`) and the order of the docs (`nav_sections()`) |
| `family.php` | The products of the family, scrolling in the footer — the same band on every site of the family, here with Hub added |
| `clips.php` | The clips: short scenes over the real screenshots — a camera that pans and zooms, a cursor that clicks, a caption |
| `install-steps.php` | The installation step by step, for the terminal of the home page |
| `legacy.json` | Old anchors of the home page and the page each one lives on now (none yet) |
| `assets/` | `site.css`, `site.js` (search, theme, clips, terminal), the fonts — Geist, Geist Mono, Caveat (OFL) — and `vendor/highlight.min.js` (BSD-3-Clause) for the design preview |
| `demo/seed.php`, `demo/router.php`, `demo/hub.php` | The demo installation the screenshots are taken from. Its backups are real ones, sent to directories beside its database, so that a picture can open one |
| `shots.mjs` | The screenshots: the real screens of the demo, and the screens of the design preview |
| `media.mjs` | The PNGs of `.shots/` as WebP in `docs/img/shots/` (full size and 1080 wide), and the icons from `docs/favicon.svg` |
| `og.mjs` | One 1200×630 social card per page in `docs/og/` |

## Build

```bash
php tools/docs-site/build.php      # always: pages, search.json, sitemap.xml, robots.txt, llms.txt, llms-full.txt, manifest, /preview/
cd tools/docs-site && npm install  # sharp, playwright-core — only for the Node steps
node media.mjs                     # when a screenshot changed
node og.mjs --chrome=/path/to/chrome   # when a title changed
```

`build.php` needs only PHP 8.1. It writes every page to `docs/<path>/index.html` and the search index the ⌘K dialog
reads, checks every link between the pages, and reports each one that leads nowhere. Preview with
`php -S 127.0.0.1:8090 -t docs`, then open what you changed in light and dark, on a laptop and on a phone.

**Changing the docs means changing `README.md` or a file of `docs/`** and building again. A picture is written
`![what it shows](docs/img/shots/<name>-1080.webp)` in the README, `![what it shows](img/shots/<name>-1080.webp)` in
`docs/`, on a line of its own: GitHub shows it, and the site frames it. Keep the sections that become pages free of
raw HTML blocks (`<details>`, `<table>`): the site does not draw them.

Three constants at the top of `build.php` are worth knowing: `SITE` (the address of the site), `BRANCH` (where
"Edit this page" points) and `LICENSE_NAME` (empty until the repository has a `LICENSE` file: the footer then says
only "Open source"). The number in the header comes from the `VERSION` file at the root: build the site again in the commit of a release.

## What is built, and what is a design

The site is plain about it. Everything on the home page above "Where Hub is going", every clip and every page of
the docs describes the application as it is on this branch. What is planned appears in three places only, each one
labelled: the "Where Hub is going" section of the home page, the Roadmap and Deploying with Cipi pages, and
`/preview/`.

`/preview/` is `prototype/index.html`, copied by the build with a note that says what it is, its fonts and its copy
of highlight.js served by this site instead of a CDN, and `noindex`. A picture named `preview-…` is a screen of it:
its frame says "design preview · not built yet" instead of an address (`shot_url()`), and it is never used in a clip.

When a planned part gets built: take its real screenshots, move it from the planned sections to the features of the
home page, give it a page in the docs, and remove its line from the roadmap.

## Screenshots

The pictures are Hub's real screens, 1440×900 at 2×, as PNGs in `.shots/` (not committed), taken from a demo
installation served as `https://hub.example.com`: four people of an imaginary company, five projects, and a
`shop-api` repository with three weeks of history on four branches, seven pipeline runs and the secrets of its
project. The demo has no Docker: its runs are written by the seed as they would have ended.

```bash
export DB_DATABASE=/tmp/hub-demo/database.sqlite HUB_REPOSITORIES_PATH=/tmp/hub-demo/repositories HUB_PACKAGES_PATH=/tmp/hub-demo/packages
php tools/docs-site/demo/seed.php                                   # an empty database, then the demo data
HUB_PIPELINES=true HUB_SSH=true APP_URL=https://hub.example.com APP_ENV=production APP_DEBUG=false php -S 127.0.0.1:8123 -t public tools/docs-site/demo/router.php &
cd tools/docs-site && node shots.mjs --chrome=/path/to/chrome       # needs port 443 on this machine
node media.mjs && php build.php
```

`shots.mjs` puts a TLS proxy with a throwaway certificate in front of the PHP server and tells Chrome that
`hub.example.com` is this machine, so the clone address in the pictures is the one a real installation shows. Run
`npm run build` at the root first: the demo serves the built interface. When the menu of the application changes, take
all of them again, not only the ones of the new page. The dates of the demo are relative to the
moment it was seeded ("3 hours ago"), so seed again before taking the pictures again.

The access token readable in `token-new` belongs to that throwaway demo and opens nothing.

A clip is a list of shots in `clips.php`. `cam` is `[scale, focus x, focus y]` and `cur` is `[x, y]`, fractions of the
screenshot: when a picture is taken again and its layout moved, check the clips that use it.

## Videos

The explainers and demos of the site (`docs/video/`) are rendered from `videos/`: see [videos/README.md](videos/README.md).
The product sections of the home page (videos, security & GDPR, who it is for, works with) are the `mk_*()` helpers
of `helpers.php`; `docs_clip()` adds the interactive clip of a page of the docs at its end.

## The family band

`family.php` has Hub in it. The other sites of the family do not know Hub yet: to show it there, copy this file to
their `tools/docs-site/` and build them. With twelve products the row of tabs needs `minmax(84px, 1fr)` instead of
`minmax(92px, 1fr)` in `.family-tabs` (`assets/site.css`), or the last tab wraps.
