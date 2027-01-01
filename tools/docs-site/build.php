<?php

/**
 * Builds hub.web.ap.it into docs/ (what Netlify publishes): the pages of pages/*.php in the layout, the search
 * index, the sitemap, robots.txt, llms.txt and llms-full.txt, the web manifest, the map of the old one-page anchors,
 * and the assets with a version in their address.
 *
 *   php tools/docs-site/build.php
 *
 * No dependency: PHP 8.1 and this folder. The pictures (media.mjs) and the social cards (og.mjs) are made by the
 * Node scripts beside it, and only when they change.
 */

declare(strict_types=1);

const SITE = 'https://hub.web.ap.it';
const REPO = 'https://github.com/andreapollastri/hub';
/** The branch of the repository: "Edit this page" and file links point here. */
const BRANCH = 'main';
/** The licence of the LICENSE file: its name, in the footer, and its address, in the structured data. */
const LICENSE_NAME = 'MIT';
const LICENSE_URL = REPO.'/blob/'.BRANCH.'/LICENSE';

$src = __DIR__;
$root = dirname(__DIR__, 2);
$out = $root.'/docs';
// The release the site describes, in its header and on the home page.
define('VERSION', trim((string) file_get_contents($root.'/VERSION')));

require $src.'/helpers.php';

// ------------------------------------------------------------------ assets

// Old anchors of the home page (hub.web.ap.it/#…) and the page each one lives on now: none yet.
$legacy = json_decode((string) file_get_contents($src.'/legacy.json'), true, 512, JSON_THROW_ON_ERROR);
$legacyJs = "// Old anchors of the home page (hub.web.ap.it/#…), and the page each one lives on now. Built by build.php from legacy.json.\n"
    .'window.HUB_LEGACY = '.json_encode((object) $legacy, JSON_UNESCAPED_SLASHES).";\n"
    ."(function () { var h = location.hash.slice(1), to = h && window.HUB_LEGACY[decodeURIComponent(h)]; if (to) location.replace(to); })();\n";

$assets = [];
@mkdir($out.'/assets/fonts', 0755, true);
foreach (['site.css' => null, 'site.js' => null, 'legacy.js' => $legacyJs] as $file => $body) {
    $body ??= (string) file_get_contents($src.'/assets/'.$file);
    file_put_contents($out.'/assets/'.$file, $body);
    $assets[$file] = '/assets/'.$file.'?v='.substr(sha1($body), 0, 10);
}
foreach (glob($src.'/assets/fonts/*') ?: [] as $font) {
    copy($font, $out.'/assets/fonts/'.basename($font));
}
// What the design preview needs and would otherwise load from a CDN: highlight.js (BSD-3-Clause, its licence beside it).
@mkdir($out.'/assets/vendor', 0755, true);
foreach (glob($src.'/assets/vendor/*') ?: [] as $file) {
    copy($file, $out.'/assets/vendor/'.basename($file));
    $assets['vendor/'.basename($file)] = '/assets/vendor/'.basename($file).'?v='.substr((string) sha1_file($file), 0, 10);
}
$GLOBALS['assets'] = $assets;

// ------------------------------------------------------------------ pages

$pages = [];
foreach (glob($src.'/pages/*.php') ?: [] as $file) {
    $page = require $file;
    $page['file'] = 'tools/docs-site/pages/'.basename($file);
    $pages[$page['path']] = $page;
}
// The docs are written once, in README.md and docs/*.md: readme-pages.php turns each section and file into a page.
foreach (require $src.'/readme-pages.php' as $page) {
    $pages[$page['path']] = $page;
}

$GLOBALS['docsNav'] = docs_nav($pages);
$GLOBALS['pages'] = $pages;
$search = [];
$full = [];

foreach ($pages as $path => $page) {
    $GLOBALS['page'] = $page;
    ob_start();
    ($page['body'])();
    $content = (string) ob_get_clean();
    $content = videos_for($path).$content.docs_clip($path);
    [$content, $toc] = anchor_headings($content, ($page['layout'] ?? 'docs') === 'docs');
    $page['toc'] = $toc;
    $GLOBALS['page'] = $page;

    ob_start();
    require $src.'/partials/layout.php';
    $html = (string) ob_get_clean();
    // Blank lines out, except inside <pre>, where they are content.
    $html = implode('', array_map(
        static fn (string $part): string => str_starts_with($part, '<pre') ? $part : (preg_replace("/\n\s*\n+/", "\n", $part) ?? $part),
        preg_split('/(<pre\b.*?<\/pre>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html]
    ));

    $target = $path === '/404.html' ? $out.'/404.html' : $out.rtrim($path, '/').'/index.html';
    @mkdir(dirname($target), 0755, true);
    file_put_contents($target, $html);

    if (($page['index'] ?? true) === true) {
        foreach (sections($content, $page) as $entry) {
            $search[] = $entry;
        }
        $full[] = '# '.html_entity_decode(strip_tags($page['h1'] ?? $page['title']), ENT_QUOTES | ENT_HTML5, 'UTF-8')."\n\nURL: ".SITE.$path."\n\n".($page['description'] ?? '')."\n\n".text_of($content, true);
    }
    echo str_pad($path, 34).' '.number_format(strlen($html) / 1024, 1)." KB\n";
}

// The design preview: the navigable mock Hub was drawn with (prototype/index.html), published as /preview/
// with a note that says what it is. It is not a page of the docs: not indexed, not searched, not link-checked.
$prototype = $root.'/prototype/index.html';
if (is_file($prototype)) {
    $note = '<style>.hub-preview-note{position:fixed;z-index:2147483000;right:16px;bottom:16px;display:flex;gap:10px;align-items:center;max-width:calc(100vw - 32px);padding:9px 12px 9px 14px;border-radius:999px;background:#12122b;color:#eef0ff;font:500 13px/1.3 ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;box-shadow:0 10px 30px -10px rgba(0,0,0,.55)}.hub-preview-note b{color:#a5b4fc;font-weight:600}.hub-preview-note a{color:#12122b;background:#818cf8;border-radius:999px;padding:5px 11px;text-decoration:none;font-weight:600;white-space:nowrap}@media (max-width:560px){.hub-preview-note span{display:none}}</style>'
        .'<div class="hub-preview-note" role="note"><b>Design preview</b><span>A mock with sample data, drawn before Hub was built.</span><a href="/docs/roadmap/">What works today</a></div>';
    $html = (string) file_get_contents($prototype);
    // Nothing from other servers: the fonts of this site and its own copy of highlight.js, not Google Fonts and a CDN.
    $html = (string) preg_replace('~<link[^>]+fonts\.(?:googleapis|gstatic)\.com[^>]*>\s*~', '', $html);
    $html = (string) preg_replace('~https://cdnjs\.cloudflare\.com/ajax/libs/highlight\.js/[^/"]+/highlight\.min\.js~', $assets['vendor/highlight.min.js'], $html);
    $fonts = '<style>@font-face{font-family:"Geist";src:url("/assets/fonts/Geist.woff2") format("woff2");font-weight:100 900;font-display:swap}'
        .'@font-face{font-family:"Geist Mono";src:url("/assets/fonts/GeistMono.woff2") format("woff2");font-weight:100 900;font-display:swap}</style>';
    $html = (string) preg_replace('/<head>/', "<head>\n<meta name=\"robots\" content=\"noindex\">\n".$fonts, $html, 1);
    $html = str_replace('</body>', $note."\n</body>", $html);
    @mkdir($out.'/preview', 0755, true);
    file_put_contents($out.'/preview/index.html', $html);
    echo str_pad('/preview/', 34).' '.number_format(strlen($html) / 1024, 1)." KB (prototype)\n";
}

// Every link inside the site leads to a page that exists, and every #anchor to an id on it.
$ids = [];
foreach (glob($out.'/{,*/,*/*/}index.html', GLOB_BRACE) ?: [] as $f) {
    $p = '/'.trim(substr(dirname($f), strlen($out)), '/').'/';
    $p = $p === '//' ? '/' : $p;
    preg_match_all('/\sid="([^"]+)"/', (string) file_get_contents($f), $m);
    $ids[$p] = array_flip($m[1]);
}
$broken = 0;
foreach ($ids as $p => $_) {
    if ($p === '/preview/') {
        continue;
    }
    $f = $out.rtrim($p, '/').'/index.html';
    preg_match_all('/href="(\/[^"#?]*)?(?:#([^"]+))?"/', (string) file_get_contents($f), $m, PREG_SET_ORDER);
    foreach ($m as $link) {
        $to = ($link[1] ?? '') === '' ? $p : $link[1];
        if (preg_match('~\.(svg|png|ico|webp|mp4|woff2|txt|xml|json|webmanifest|css|js)$~', $to) || str_starts_with($to, '/img/') || str_starts_with($to, '/og/')) {
            continue;
        }
        if ($to === '/preview/') {
            continue;
        }
        if (! isset($ids[$to]) || (isset($link[2]) && $link[2] !== '' && ! isset($ids[$to][$link[2]]))) {
            fwrite(STDERR, "! broken link on {$p}: {$link[0]}\n");
            $broken++;
        }
    }
}
foreach ($legacy as $anchor => $to) {
    [$p, $h] = array_pad(explode('#', $to, 2), 2, null);
    if (! isset($ids[$p]) || ($h !== null && ! isset($ids[$p][$h]))) {
        fwrite(STDERR, "! legacy #{$anchor} → {$to} leads nowhere\n");
        $broken++;
    }
}

file_put_contents($out.'/search.json', json_encode($search, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

// ------------------------------------------------------------------ sitemap, robots, llms, manifest

$today = date('Y-m-d');
$urls = '';
foreach ($pages as $path => $page) {
    if (($page['index'] ?? true) !== true) {
        continue;
    }
    $priority = $path === '/' ? '1.0' : ($path === '/docs/' || $path === '/docs/installation/' || $path === '/docs/git/' ? '0.9' : '0.8');
    $urls .= '  <url><loc>'.SITE.$path."</loc><lastmod>{$today}</lastmod><priority>{$priority}</priority></url>\n";
}
file_put_contents($out.'/sitemap.xml', "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n{$urls}</urlset>\n");
file_put_contents($out.'/robots.txt', "User-agent: *\nAllow: /\n\nSitemap: ".SITE."/sitemap.xml\n");

$llms = '# Hub

> Hub is a private, self-hosted Git platform for PHP teams, built with Laravel, Inertia and React (andreapollastri/hub). Today it has accounts, projects with four roles (owner, maintainer, developer, reporter), bare Git repositories stored on your server, clone, fetch and push over HTTPS with personal access tokens that are stored as hashes and have one of five levels, from packages only to everything, or over SSH with keys, two-factor authentication with recovery codes, passkeys, single sign-on with Checkin or any provider of OpenID Connect, a security log of accounts, projects and code with a retention period, a code browser with syntax highlighting and the last commit of every entry, ZIP downloads of any branch, tag or commit, a web editor that commits to the current branch or to a new one without overwriting a push made in the meantime, and pipelines: a .hub.yml file in the repository, in a format of Hub\'s own made for PHP (not compatible with GitHub Actions or GitLab CI), whose stages of ready-made steps (composer, npm, pest, phpunit, phpstan, pint, composer-audit, checkpoint, run) run on every push, each job in a fresh Docker container on the server, with services (MariaDB, MySQL, PostgreSQL, Redis) and encrypted secrets per project. It calls signed webhooks in the format of GitHub when a branch or a tag moves, has deploy tokens that read one repository, a REST API under /api/v1  and a copy of a repository on GitHub, or on another Git server, that follows every push and never overwrites the work of somebody else. The API does what the browser does, except what would open an account. It is also a private registry for Composer (/composer) and npm (/npm), reached with the same access tokens: private Composer packages are repositories of Hub with a composer.json (tags are versions, branches are dev versions), private npm packages are sent with npm publish into a project under a reserved scope, and every other name is a mirror of packagist.org or registry.npmjs.org that is created the first time a project asks for the package. A mirrored version is served only if the rules of the server allow it (a waiting time of three days for new releases, known security advisories from high severity, the malware list of Packagist, allowed, blocked and reserved names, approvals by an administrator), and its archive is fetched, scanned and stored the first time it is installed; reserved and private names are never looked up on a public registry. Every night it sends encrypted backups to S3 and SFTP destinations: one AES zip per repository with a Git bundle, sent again only when the repository changed, and one with the projects, members, settings and database; a single repository is restored from the browser, a whole server with hub-admin restore offsite and the recovery sheet. Changes go in through pull requests, with conversations on the lines, reviews, and protected branches that say who pushes, who merges, how many approvals it takes and whether the pipeline has to pass; the rules hold for Git, the web editor and the API. The deploy section of .hub.yml names environments on servers with Cipi: a commit goes there after its pipeline, waits for an approval where it takes one, is asked whether it answers, and the release before comes back when it does not; every open pull request can have a preview. A push with a key or a password in it is refused, and every push and every night the default branch is scanned for secrets, vulnerable dependencies and risky PHP. Administrators look after the people, invitations and access of the whole server from one page. Hub writes emails about what concerns each person. It has no issues, no wiki, no forks, no single sign-on and no runners on other machines.

'
    .'Install: `'.INSTALL.'` on a fresh Ubuntu 24.04 or 26.04 server, as root: it asks for the domain and the first account. The whole documentation as one text file: '.SITE.'/llms-full.txt
';
foreach (nav_sections() as $section => $paths) {
    $llms .= "
## {$section}

";
    foreach ($paths as $p) {
        if (isset($pages[$p])) {
            $llms .= '- ['.$pages[$p]['title'].']('.SITE.$p.'): '.($pages[$p]['description'] ?? '').'
';
        }
    }
}
$llms .= '
## Elsewhere

- [Source and README]('.REPO.'/tree/'.BRANCH.'): Hub on GitHub
- [Design preview]('.SITE.'/preview/): a mock with sample data, from before Hub was built
- [Cipi](https://cipi.sh/): servers and deploys for Laravel and PHP, which a push to Hub deploys to
';
file_put_contents($out.'/llms.txt', $llms);
file_put_contents($out.'/llms-full.txt', preg_replace('/[ \t]+$/m', '', '# Hub '.VERSION." — the documentation\n\nSource: ".SITE."/\n\n".implode("\n\n---\n\n", $full)."\n"));

file_put_contents($out.'/site.webmanifest', json_encode([
    'name' => 'Hub',
    'short_name' => 'Hub',
    'description' => 'A private Git platform for PHP teams, on a server you own.',
    'start_url' => '/',
    'display' => 'standalone',
    'background_color' => '#f7f7fc',
    'theme_color' => '#12122b',
    'icons' => [
        ['src' => '/icon-192.png', 'sizes' => '192x192', 'type' => 'image/png'],
        ['src' => '/icon-512.png', 'sizes' => '512x512', 'type' => 'image/png'],
        ['src' => '/icon-maskable.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

// The social cards og.mjs draws: one per page.
$cards = [];
foreach ($pages as $path => $page) {
    $cards[] = ['slug' => og_slug($path), 'title' => $page['og']['title'] ?? $page['title'], 'kicker' => $page['og']['kicker'] ?? 'Hub', 'path' => $path];
}
@mkdir($out.'/og', 0755, true);
file_put_contents($src.'/og-cards.json', json_encode($cards, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");

echo "\n".count($pages).' pages, '.count($search).' search entries'.($broken ? ", {$broken} broken links" : '')." → docs/\n";
exit($broken ? 1 : 0);
