<?php

/**
 * The docs, from the files people already read on GitHub: the "## " sections of README.md are pages, and so are the
 * files of docs/. One text to keep right; the site only frames it (helpers.php draws the code blocks, the tables, the
 * notes and the screenshots).
 *
 * A picture written as ![alt](docs/img/shots/<name>-1080.webp) — img/shots/… inside docs/ — becomes shot('<name>', alt):
 * framed, with its sizes.
 */

declare(strict_types=1);

// Inside a function: build.php requires this file in its own scope, and its variables must not meet these.
return (static function (): array {

    /** README section (or file) → [address, title, lead]. Add a page here and in nav_sections() of helpers.php. */
    $map = [
        'What you get' => ['/docs/', 'Overview', 'Everything Hub does today, and where each part is explained.'],
        'How it works' => ['/docs/how-it-works/', 'How it works', 'One Laravel application, bare repositories on disk, and the git command line behind both doors.'],
        'Requirements' => ['/docs/requirements/', 'Requirements', null],
        'Installation' => ['/docs/installation/', 'Installation', 'From an empty folder to the first push.'],
        'Projects and roles' => ['/docs/projects/', 'Projects and roles', 'Repositories and people, kept together, with four roles.'],
        'file:docs/people.md' => ['/docs/people/', 'People', 'Invitations, who reaches which project, and what happens when somebody leaves.'],
        'file:docs/sso.md' => ['/docs/sso/', 'Single sign-on', 'People sign in with Checkin, Microsoft Entra ID, Google, Keycloak or any provider of OpenID Connect.'],
        'Repositories' => ['/docs/repositories/', 'Repositories', 'Creating one, its name, its default branch, and how it is renamed, moved and deleted.'],
        'file:docs/git.md' => ['/docs/git/', 'Clone and push', 'Over HTTPS with an access token, or over SSH with a key, step by step.'],
        'Access tokens' => ['/docs/tokens/', 'Access tokens', 'A password for a program: shown once, stored as a hash, with a level and an expiration, revoked in one click.'],
        'Code browser and ZIP downloads' => ['/docs/code/', 'Code browser and ZIP downloads', 'Branches, the last commit of every entry, highlighted files, and any revision as an archive.'],
        'file:docs/notifications.md' => ['/docs/notifications/', 'Notifications', 'The emails about reviews, pull requests, pipelines and security, and how everybody chooses their own.'],
        'file:docs/pull-requests.md' => ['/docs/pull-requests/', 'Pull requests', 'Changes seen, discussed line by line and merged, and the branches that ask for it.'],
        'file:docs/security-scans.md' => ['/docs/security-scans/', 'Security scans', 'Keys left in the code, dependencies with a known problem and risky lines, found at every push.'],
        'Web editor' => ['/docs/editor/', 'Web editor', 'Edit a file in the browser and commit to the current branch or to a new one.'],
        'file:docs/pipelines.md' => ['/docs/pipelines/', 'Pipelines', 'A <code>.hub.yml</code> in the repository, and every push runs its stages, each job in a fresh Docker container.'],
        'file:docs/packages.md' => ['/docs/packages/', 'Packages', 'A private registry for Composer and npm: your own packages, and a mirror of the public ones that scans every archive before it serves it.'],
        'file:docs/mirror.md' => ['/docs/mirror/', 'Mirror and proxy', 'Composer and npm ask Hub instead of Packagist and npm: public packages are copied to your server, checked, and served from there.'],
        'file:docs/webhooks.md' => ['/docs/webhooks/', 'Webhooks and deploy tokens', 'How a server reads one repository, and how Hub tells it that the code changed.'],
        'file:docs/github.md' => ['/docs/github/', 'A copy on GitHub', 'Every push on Hub is on GitHub a few seconds later, and what somebody else did there is never lost.'],
        'file:docs/api.md' => ['/docs/api/', 'API', 'What the browser does, for your scripts: code, pull requests, pipelines, deployments, packages, people and the server.'],
        'Configuration' => ['/docs/configuration/', 'Configuration', 'The settings of Hub in <code>.env</code>.'],
        'file:docs/production.md' => ['/docs/production/', 'Production', 'What the installer sets up, <code>hub-admin</code>, SSH, pipelines, mail, HTTPS, and Hub set up by hand.'],
        'file:docs/updates.md' => ['/docs/updates/', 'Updates', 'Every night or when you ask, from the releases or from the main branch, with the previous version back if the new one does not work.'],
        'file:docs/backups.md' => ['/docs/backups/', 'Backups', 'Every night, on the server and encrypted on S3 and SFTP. One repository comes back from the browser, a whole server with one command.'],
        'file:docs/security.md' => ['/docs/security/', 'Security', 'What Hub protects today, how, and the known gaps.'],
        'Testing' => ['/docs/testing/', 'Testing', null],
        'file:docs/roadmap.md' => ['/docs/roadmap/', 'Roadmap', 'What works today, what comes next, and what Hub does not do.'],
        'file:docs/deployments.md' => ['/docs/deployments/', 'Deployments', 'Environments, approvals, health checks, rollbacks and a preview for each pull request.'],
        'file:docs/cipi.md' => ['/docs/cipi/', 'Deploying with Cipi', 'Connect a server with a token, and a push deploys.'],
        'Where things live' => ['/docs/code-map/', 'Where things live', 'A map of the code, for whoever wants to read or change it.'],
        // Last, so that a link to a section means the one that explains it and not the one of a release
        'file:CHANGELOG.md' => ['/docs/changelog/', 'Changelog', 'What each release of Hub brought. Servers on the stable channel install them by themselves.'],
    ];

    $root = dirname(__DIR__, 2);
    $sections = [];
    foreach (array_slice(preg_split('/\n(?=## )/', (string) file_get_contents($root.'/README.md')) ?: [], 1) as $part) {
        [$heading, $body] = array_pad(explode("\n", $part, 2), 2, '');
        $sections[trim(substr($heading, 3))] = trim((string) preg_replace('/\n---\s*$/', '', trim($body)));
    }

    $sources = [];
    foreach ($map as $key => [$path]) {
        if (str_starts_with($key, 'file:')) {
            $sources[$key] = trim((string) preg_replace('/^# .*\n/', '', (string) file_get_contents($root.'/'.substr($key, 5)), 1));
        } elseif (isset($sections[$key])) {
            $sources[$key] = $sections[$key];
        } else {
            fwrite(STDERR, "! README.md has no \"## {$key}\" section\n");
        }
    }

    // Where every heading of the README lives now, so a link between sections becomes a link between pages.
    $anchors = [];
    // The files of docs/, as GitHub links them: docs/oidc.md from the README, oidc.md from beside it.
    $files = [];
    foreach ($map as $key => [$path]) {
        if (str_starts_with($key, 'file:')) {
            $files[substr($key, 5)] = $path;
            $files[basename(substr($key, 5))] = $path;
        }
    }
    foreach ($sources as $key => $markdown) {
        [$path] = $map[$key];
        if (! str_starts_with($key, 'file:')) {
            $anchors[slugify($key)] = $path;
            // GitHub drops "&" and keeps both hyphens around it: #people-roles--permissions.
            $anchors[trim((string) preg_replace('/\s/', '-', (string) preg_replace('/[^a-z0-9 -]/', '', strtolower($key))), '-')] = $path;
        }
        preg_match_all('/^#{2,4} (.+)$/m', $markdown, $titles);
        foreach ($titles[1] as $title) {
            $anchors[slugify($title)] ??= $path.'#'.slugify($title);
        }
    }

    $inline = static function (string $text) use ($anchors, $files): string {
        $kept = [];
        $keep = static function (string $html) use (&$kept): string {
            $kept[] = $html;

            return "\x00".(count($kept) - 1)."\x00";
        };
        $text = (string) preg_replace_callback('/`([^`]+)`/', static fn (array $m): string => $keep('<code>'.e($m[1]).'</code>'), $text);
        $text = (string) preg_replace_callback('/<\/?(?:kbd|br)\b[^>]*>/', static fn (array $m): string => $keep($m[0]), $text);
        $text = e($text);
        $text = (string) preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/', static function (array $m) use ($anchors, $files): string {
            $to = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_starts_with($to, '#')) {
                $to = $anchors[substr($to, 1)] ?? $anchors[slugify(substr($to, 1))] ?? $to;
            } elseif (isset($files[explode('#', $to)[0]])) {
                [$file, $hash] = array_pad(explode('#', $to, 2), 2, null);
                $to = $files[$file].($hash !== null ? '#'.$hash : '');
            } elseif (preg_match('~^(?:\.\./)?README\.md#(.+)$~', $to, $section) === 1) {
                // A section of the README, as a file of docs/ links it on GitHub: ../README.md#access-tokens.
                $to = $anchors[$section[1]] ?? '/docs/';
            } elseif (! preg_match('~^(https?:|mailto:|/)~', $to)) {
                // Another file of the repository (tools/docs-site/README.md): on GitHub.
                $to = REPO.'/blob/'.BRANCH.'/'.$to;
            } elseif (str_starts_with($to, SITE.'/')) {
                // A page of this site, written in full so that it works on GitHub too.
                $to = substr($to, strlen(SITE));
            }

            return '<a href="'.e($to).'">'.$m[1].'</a>';
        }, $text);
        $text = (string) preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text);
        $text = (string) preg_replace('/(^|[\s(])\*([^*\s][^*]*)\*/', '$1<em>$2</em>', $text);

        return (string) preg_replace_callback('/\x00(\d+)\x00/', static fn (array $m): string => $kept[(int) $m[1]], $text);
    };

    $picture = static function (string $line): ?string {
        if (preg_match('/^!\[([^\]]*)\]\((?:docs\/)?img\/shots\/([a-z0-9-]+?)(?:-1080)?\.webp\)$/', trim($line), $m) === 1) {
            return shot($m[2], $m[1]);
        }
        if (preg_match('/^<img src="(?:docs\/)?img\/shots\/([a-z0-9-]+?)(?:-1080)?\.webp" alt="([^"]*)"/', trim($line), $m) === 1) {
            return shot($m[1], $m[2], ['class' => 'narrow']);
        }

        return null;
    };

    $render = static function (string $markdown) use ($inline, $picture): string {
        $lines = explode("\n", $markdown);
        $count = count($lines);
        $html = [];
        $i = 0;
        $isItem = static fn (string $line): bool => preg_match('/^\s*([-*]|\d+\.) /', $line) === 1;
        $fence = static function () use (&$lines, &$i, $count): string {
            $lang = trim(substr(trim($lines[$i]), 3)) ?: 'text';
            $body = [];
            for ($i++; $i < $count && ! str_starts_with(trim($lines[$i]), '```'); $i++) {
                $body[] = $lines[$i];
            }
            $i++;

            return code(implode("\n", $body), ['env' => 'dotenv', 'sh' => 'bash', 'shell' => 'bash', '' => 'text'][$lang] ?? $lang);
        };
        $list = static function (int $indent) use (&$list, &$lines, &$i, $count, $inline, $isItem, $fence): string {
            $ordered = preg_match('/^\s*\d+\. /', $lines[$i]) === 1;
            $items = [];
            while ($i < $count) {
                if (preg_match('/^(\s*)([-*]|\d+\.) (.*)$/', $lines[$i], $m) !== 1 || strlen($m[1]) < $indent) {
                    break;
                }
                if (strlen($m[1]) > $indent) {
                    $items[count($items) - 1] .= $list(strlen($m[1]));

                    continue;
                }
                $item = $inline($m[3]);
                $i++;
                // What follows an item, indented or after one empty line, belongs to it: more text, a code block.
                while ($i < $count) {
                    $line = $lines[$i];
                    $next = $lines[$i + 1] ?? '';
                    if (str_starts_with(trim($line), '```') && ! $isItem($line)) {
                        $item .= $fence();
                    } elseif (preg_match('/^\s{2,}\S/', $line) === 1 && ! $isItem($line)) {
                        $item .= ' '.$inline(trim($line));
                        $i++;
                    } elseif ($line === '' && (str_starts_with(trim($next), '```') || (preg_match('/^\s{2,}\S/', $next) === 1 && ! $isItem($next)))) {
                        $i++;
                    } else {
                        break;
                    }
                }
                $items[] = $item;
                if (($lines[$i] ?? null) === '' && $isItem($lines[$i + 1] ?? '')) {
                    $i++;
                }
            }
            $tag = $ordered ? 'ol' : 'ul';

            return "<{$tag}>".implode('', array_map(static fn (string $item): string => "<li>{$item}</li>", $items))."</{$tag}>";
        };

        while ($i < $count) {
            $line = $lines[$i];
            if (trim($line) === '' || preg_match('/^---+$/', trim($line)) === 1) {
                $i++;
            } elseif (str_starts_with($line, '```')) {
                $html[] = $fence();
            } elseif (preg_match('/^(#{2,4}) (.+)$/', $line, $m) === 1) {
                // The page title is the h1: "## " and "### " are its sections, "#### " their parts.
                $level = strlen($m[1]) === 4 ? 3 : 2;
                $title = (string) preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $m[2]);
                $html[] = "<h{$level}>".$inline($title)."</h{$level}>";
                $i++;
            } elseif (str_starts_with($line, '|') && preg_match('/^\|[\s:|-]+\|$/', trim($lines[$i + 1] ?? '')) === 1) {
                $cells = static fn (string $row): array => array_map(static fn (string $cell): string => $inline(trim($cell)), preg_split('/(?<!\\\\)\|/', trim(trim($row), '|')) ?: []);
                $head = $cells($line);
                $rows = [];
                for ($i += 2; $i < $count && str_starts_with($lines[$i], '|'); $i++) {
                    $rows[] = $cells($lines[$i]);
                }
                // A table of pictures (the README's gallery) is a row of framed screenshots here.
                $html[] = table($head, $rows);
            } elseif ($isItem($line)) {
                preg_match('/^\s*/', $line, $m);
                $html[] = $list(strlen($m[0]));
            } elseif (str_starts_with($line, '>')) {
                $quote = [];
                for (; $i < $count && str_starts_with($lines[$i], '>'); $i++) {
                    $quote[] = (string) preg_replace('/^> ?/', '', $lines[$i]);
                }
                $html[] = callout('<p>'.$inline(implode(' ', $quote)).'</p>');
            } elseif (($figure = $picture($line)) !== null) {
                $html[] = $figure;
                $i++;
            } else {
                $paragraph = [];
                for (; $i < $count && trim($lines[$i]) !== '' && preg_match('/^(```|#{2,4} |\||>|!\[|\s*([-*]|\d+\.) )/', $lines[$i]) !== 1; $i++) {
                    $paragraph[] = trim($lines[$i]);
                }
                $html[] = '<p>'.$inline(implode(' ', $paragraph)).'</p>';
            }
        }

        return implode("\n", $html);
    };

    $section = [];
    foreach (nav_sections() as $name => $paths) {
        foreach ($paths as $path) {
            $section[$path] = $name;
        }
    }

    $pages = [];
    foreach ($sources as $key => $markdown) {
        [$path, $title, $lead] = $map[$key];
        $html = $render($markdown);
        $plain = trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags((string) preg_replace('/<(div class="code"|figure|table).*?<\/(div>\s*<\/div|figure|table)>/s', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $description = $lead !== null ? html_entity_decode(strip_tags($lead), ENT_QUOTES | ENT_HTML5, 'UTF-8') : mb_substr($plain, 0, 155).(mb_strlen($plain) > 155 ? '…' : '');
        $pages[] = [
            'path' => $path,
            'title' => $title,
            'description' => $description,
            'lead' => $lead,
            'file' => str_starts_with($key, 'file:') ? substr($key, 5) : 'README.md',
            'og' => ['title' => $title, 'kicker' => 'Docs · '.($section[$path] ?? 'Hub')],
            'body' => static function () use ($html, $path): void {
                if ($path === '/docs/') {
                    echo cards([
                        ['/docs/installation/', 'Install it', 'PHP, Git and Node: one command sets it up, the next one starts it.', 'terminal'],
                        ['/docs/git/', 'Clone and push', 'Over HTTPS with an access token, or over SSH with a key.', 'git'],
                        ['/docs/projects/', 'Give out roles', 'Reporter, developer, maintainer, owner: per project and per person.', 'users'],
                        ['/docs/security/', 'Know what is protected', 'A second factor, passkeys, a security log, and the list of known gaps.', 'shield'],
                    ]);
                }
                echo $html;
            },
        ];
    }

    return $pages;

})();
