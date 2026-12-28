<?php

$faq = [
    ['Is Hub ready for my team?', 'What it does today, it does properly: projects and roles, Git over HTTPS and SSH, two-factor sign-in, the code browser and the web editor are covered by tests, the Git transport included. What it lacks is on one page: no pull requests yet, no protected branches, and members are added from the command line. Read the <a href="/docs/roadmap/">roadmap</a> and the <a href="/docs/security/#known-gaps">known gaps</a>, then decide.'],
    ['How do I install it?', 'One command on a fresh Ubuntu server, as root. It asks for the domain and the first account, then sets up nginx, a certificate, PHP, Git and Hub itself, and makes a backup every night. A command called <code>hub-admin</code> updates it, backs it up, restores a backup, makes accounts and, if you change your mind, removes it. <a href="/docs/installation/">The installation guide</a> has the details.'],
    ['Is Hub free?', 'Yes. Hub is open source and you install it on your own server, for as many people, projects and repositories as the server holds. There are no seats and no plan to outgrow.'],
    ['How is it different from Gitea, Forgejo or GitLab?', 'They are mature and complete, and if you need pull requests today you should use one of them. Hub is young and narrower on purpose: it is for PHP teams only, it is a Laravel application a PHP team can read and change, and it is designed around what such a team needs next to its code: <a href="/docs/pipelines/">pipelines made for PHP</a> and <a href="/docs/packages/">a registry for Composer and npm</a> that scans what it mirrors, and pushes that deploy to your servers with <a href="/docs/cipi/">Cipi</a>.'],
    ['Where is my code stored?', 'In bare Git repositories, in a directory of your server that you choose. People, projects, roles and the hashes of the access tokens are in one database. Nothing else, nowhere else: <a href="/docs/how-it-works/">how it works</a>.'],
    ['How do people sign in to Git?', 'With an SSH key, or over HTTPS with a personal access token as the password: never with the password of the account. The <strong>Clone</strong> button of a repository walks through both, and makes the token on the spot. <a href="/docs/git/">Clone and push</a>.'],
    ['Can it ask for more than a password?', 'Yes. Each person can turn on a code from an authenticator app, with recovery codes, or add passkeys, and one setting asks everybody for one of the two. A security log says who signed in, pushed, cloned or made a token, when and from where. <a href="/docs/security/">Security</a> has the details.'],
    ['Will my GitHub Actions workflows run on it?', 'No, by design. Hub has pipelines of its own, for PHP only: a <code>.hub.yml</code> file with stages of ready-made steps (Composer, npm, Pest or PHPUnit, PHPStan, Pint, a security scan), each job in a Docker container on your server. <a href="/docs/pipelines/">Pipelines</a> has the format.'],
    ['Can I keep my open-source projects on GitHub?', 'Today, with plain Git: add GitHub as a second remote and push to both. A sync towards GitHub made by Hub itself is planned.'],
    ['Can it replace Private Packagist or a private npm registry?', 'For a team that wants its packages next to its code, yes. Hub serves your private Composer packages straight from their repositories and your private npm packages from <code>npm publish</code>, and it mirrors Packagist and npm on demand: a public package is copied to your server the first time a project asks for it. New releases wait a few days, versions with a known advisory or on the malware list of Packagist are refused, and every archive is scanned before it is served. <a href="/docs/packages/">Packages</a> has the rules.'],
    ['What do I back up?', 'Three things: the database, the directory of the repositories and the one of the packages. The installer makes an archive of them every night, on the same server; <code>hub-admin restore</code> puts one back, and <a href="/docs/backups/">Backups</a> has the rest. Add a bucket or an SFTP server and an encrypted copy leaves the server every night too: one zip for each repository, and one with the projects, the people and the database. A repository comes back from the browser, a whole server with one command.'],
];

return [
    'path' => '/',
    'title' => 'Hub — Your code, on your server',
    'seo_title' => 'Hub — A private, self-hosted Git platform for PHP teams',
    'description' => 'Hub is an open-source, self-hosted Git platform for PHP teams, built with Laravel: projects with roles, repositories over HTTPS and SSH, two-factor sign-in and passkeys, a security log, a code browser with syntax highlighting, a web editor, pipelines for PHP that run in Docker on your server, a private registry for Composer and npm that mirrors public packages and scans them before it serves them, an API, and signed webhooks that deploy to Cipi. Pull requests are on the roadmap.',
    'layout' => 'home',
    'og' => ['title' => 'Your code. {On your server.}', 'kicker' => 'A private Git platform for PHP teams'],
    'faq' => $faq,
    'body' => function () use ($faq) { ?>

<section class="hero">
  <div class="wrap hero-in">
    <a class="pill" href="/docs/changelog/"><b>v<?= e(VERSION) ?></b><span>Git over HTTPS and SSH, passkeys, a security log, an API and pipelines work today</span><?= icon('arrow') ?></a>
    <h1>Your code.<span class="line2"><span class="mark draw">On your server.</span></span></h1>
    <p class="lede">Hub is <strong>a private Git platform for PHP teams</strong>, on a server you own: <strong>projects with roles</strong>, repositories over <strong>HTTPS and SSH</strong>, <strong>passkeys and a security log</strong>, a code browser, a web editor, <strong>pipelines for PHP</strong>, <strong>a private registry for Composer and npm</strong> that scans what it mirrors, and <strong>deploys to Cipi on every push</strong>, today. Pull requests are on the way.</p>
    <div class="hero-cta">
      <a class="btn btn-primary" href="/docs/installation/">Install Hub <?= icon('arrow') ?></a>
      <a class="btn btn-ghost" href="#tour" data-play-clips="tour"><?= icon('play') ?> Watch it work</a>
    </div>
    <div class="install-wrap">
      <?= install(INSTALL, 'install-hero') ?>
      <div class="install-note hand" aria-hidden="true">then push your first repository<?= scribble(3) ?></div>
    </div>
    <p class="tagline">Push it. Browse it. <strong>Keep it yours.</strong></p>
  </div>

  <div class="wrap">
    <div class="showcase reveal">
      <?= str_replace('<div class="clips" data-clips>', '<div class="clips" data-clips id="tour">', clips(['browse', 'git', 'edit', 'team'])) ?>
      <div class="annot annot-l" aria-hidden="true">real screens, in motion<?= scribble(2) ?></div>
    </div>
    <div class="agents">
      Clone it with
      <ul><li>the git command line</li><li>PhpStorm</li><li>VS Code</li><li>a deploy script</li><li>anything that speaks Git over HTTPS</li></ul>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">Why</span>
      <h2>Your source code is the company.<br>Keep it where you can see it.</h2>
      <p>Every line your team writes ends up on somebody else's servers, under somebody else's terms, at a price per seat that somebody else decides. Hub is the other way round: one application on a server you already know how to run, and repositories that are plain Git on your own disk.</p>
    </div>
    <div class="trio">
      <div class="card reveal">
        <div class="was">“who else can read our repositories?”</div>
        <h3>Your server, your code</h3>
        <p>Repositories are bare Git repositories in a directory you choose. Hub calls nobody: no telemetry, no assets from other servers.</p>
      </div>
      <div class="card reveal">
        <div class="was">“do we need a whole platform team for this?”</div>
        <h3>Small on purpose</h3>
        <p>One Laravel application, SQLite by default, and Git doing the Git part. If you run a PHP site, you can run Hub and read its code.</p>
      </div>
      <div class="card reveal">
        <div class="was">“and when the price per seat changes?”</div>
        <h3>No seats</h3>
        <p>Open source, on your hardware. As many people, projects and repositories as the server holds, and standard Git to leave with on the day you want to.</p>
      </div>
    </div>
  </div>
</section>

<?= mk_videos(['Watch', 'Hub, <span class="mark">in a minute</span>', 'A hand-drawn explainer, then the real screens and a real terminal at work. Pick one, sound on.'], ['what-is-hub', 'demo-panel', 'demo-terminal']) ?>

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">01 — Projects</span>
        <h2>Repositories and people, kept together</h2>
        <p>One project per product, client or team. A project holds its repositories and its members, and each member has one role in it. The role means the same thing in the browser, in Git and in the web editor.</p>
        <ul class="ticks">
          <li><strong>Reporter</strong> reads, clones and downloads</li>
          <li><strong>Developer</strong> pushes and edits in the browser</li>
          <li><strong>Maintainer</strong> and <strong>owner</strong> create repositories</li>
          <li>Not a member? The project answers <em>not found</em></li>
        </ul>
        <a class="more" href="/docs/projects/">Projects and roles <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('project', 'A project in Hub: its three repositories with their default branch and last push, and its four members with their roles', ['bare' => true]) ?>
        <div class="media-note" style="left:-30px;bottom:-70px" aria-hidden="true">a client as reporter: reads, cannot push<?= scribble(1) ?></div>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">02 — Git over HTTPS and SSH</span>
        <h2>Standard Git, at your own address</h2>
        <p>Clone, fetch and push with the Git you already use, with an SSH key or with an access token. Hub checks who you are and your role, then lets Git's own server do the rest: the protocol is Git's, so every client and every IDE works.</p>
        <ul class="ticks">
          <li>A <strong>Clone</strong> button that walks you through it, and makes the token on the spot</li>
          <li>Tokens that only read, that push, or that open the <a href="/docs/api/">API</a>, stored as <strong>SHA-256 hashes</strong></li>
          <li>Revoked in one click, with the date of the last use</li>
        </ul>
        <a class="more" href="/docs/git/">Clone and push <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= term([
            ['c' => 'git clone git@hub.example.com:acme-shop/shop-api.git'],
            ['o' => "Cloning into 'shop-api'…", 'd' => 300],
            ['o' => [['Receiving objects: 100% (41/41)', 'dim'], [' done.', 'ok']], 'd' => 500],
            ['wait' => 400],
            ['c' => 'cd shop-api && git push origin fix/unpaid-refunds'],
            ['o' => [['To hub.example.com:acme-shop/shop-api.git', 'dim']], 'd' => 500],
            ['o' => [[' * [new branch]      ', 'ok'], 'fix/unpaid-refunds -> fix/unpaid-refunds'], 'd' => 200],
        ], ['title' => 'laptop — clone and push', 'prompt' => '~$']) ?>
      </div>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">03 — Code browser</span>
        <h2>Read the code where it lives</h2>
        <p>Every folder lists its entries with the last commit that touched each one. Files open with line numbers and syntax highlighting for what a PHP project is made of, from Twig to <code>.env</code>. Any branch, tag or commit comes down as a ZIP.</p>
        <ul class="ticks">
          <li>PHP, Twig, JavaScript, YAML, SQL, Markdown and more</li>
          <li>Branches with slashes in their name, tags and commit ids</li>
          <li><strong>Download ZIP</strong> for every member, reporters included</li>
        </ul>
        <a class="more" href="/docs/code/">Code browser and ZIP downloads <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('file', 'A PHP file in the code browser of Hub, with line numbers and syntax highlighting, under its last commit', ['bare' => true]) ?>
        <div class="media-note" style="left:-30px;bottom:-70px" aria-hidden="true">who changed it last, and when<?= scribble(1) ?></div>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">04 — Web editor</span>
        <h2>A fix from the browser, on a branch of its own</h2>
        <p>Open a file, change it, say what changed. The commit goes to the branch you are on, or to a new one that Hub names for you. It is made without a working copy and only if the branch has not moved: a push that arrived in the meantime is never overwritten.</p>
        <ul class="ticks">
          <li>The same highlighting as the code browser</li>
          <li>A new branch for the commit, in one click</li>
          <li>The commit carries your name and your email</li>
        </ul>
        <a class="more" href="/docs/editor/">The web editor <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('commit', 'The commit form of the web editor: a message, and the choice between the current branch and a new one', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">05 — Pipelines</span>
        <h2>Every push tested, on your own server</h2>
        <p>Put a <code>.hub.yml</code> in the repository: stages of ready-made steps for PHP, in a format of Hub's own. Every push runs them, each job in a fresh Docker container that is thrown away afterwards, and the page of the run shows every step with what it printed.</p>
        <ul class="ticks">
          <li>Composer, npm, Pest or PHPUnit, PHPStan, Pint, a security scan, or a command of your own</li>
          <li>MariaDB, MySQL, PostgreSQL and Redis beside the job, ready for a Laravel application</li>
          <li>Secrets per project, encrypted and hidden in the logs</li>
          <li>Off until you turn them on: one command installs Docker and the runner</li>
        </ul>
        <a class="more" href="/docs/pipelines/">Pipelines <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('pipeline-run', 'A pipeline run in Hub: three stages that passed, the jobs of each, and the log of a step', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">06 — Packages</span>
        <h2>Every dependency through your own server</h2>
        <p>Hub is a registry for Composer and npm. It serves the private packages of your projects and, for everything else, a mirror of Packagist and npm: a public package is copied to your server the first time a project asks for it, and no version leaves it before the rules allowed it and its archive was scanned.</p>
        <ul class="ticks">
          <li>A repository with a <code>composer.json</code> is a private package: its tags are the versions</li>
          <li>New releases wait three days, where most poisoned ones are found and removed; a package can wait more, less or not at all</li>
          <li>Known advisories and the malware list of Packagist refuse a version; an administrator can approve one, with a note</li>
          <li>Reserved names are never looked up in public: no dependency confusion</li>
          <li>A direct list, kept by administrators, for the packages that go around the mirror</li>
          <li>What was stored is what is served, even if the tag moves upstream</li>
        </ul>
        <a class="more" href="/docs/packages/">Packages <?= icon('arrow') ?></a> <a class="more" href="/docs/mirror/">The mirror and its rules <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('package', 'A mirrored package in Hub: its versions, one waiting, one refused by the scan with the finding, one refused by an advisory', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section" id="screens">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">07 — The interface</span>
      <h2>Quiet screens, built with shadcn/ui</h2>
      <p>One short sidebar, the breadcrumb of where you are, and the code. Light or dark.</p>
    </div>
    <?php $tour = [
        ['projects', 'Projects', 'Your projects, with their stack, their repositories and your role in each.'],
        ['code', 'Repository', 'A branch of a repository: folders, files, and the last commit of every entry.'],
        ['file', 'File', 'A file with line numbers and syntax highlighting, and the Edit button for whoever may write.'],
        ['editor', 'Editor', 'The web editor: the file, its changes, and the commit form under it.'],
        ['pipeline-failed', 'Pipeline', 'A run that failed: the stage, the step, its exit code and what it printed.'],
        ['packages', 'Packages', 'The mirrored packages: the versions stored here, their installs in thirty days, and what needs a decision.'],
        ['clone', 'Clone', 'HTTPS or SSH, each with its steps in order, and a token made on the spot.'],
        ['security', 'Security', 'The second factor, the passkeys, and the browsers you are signed in with.'],
        ['audit', 'Security log', 'Who did what in a project, when, from where and through which door.'],
        ['backups', 'Backups', 'Encrypted copies on S3 and SFTP every night, and the day to bring something back from.'],
        ['updates', 'Updates', 'The version that runs, the newest one, and the update of every night. One button installs it now.'],
        ['code-dark', 'Dark', 'Light, dark, or the system’s.'],
    ]; ?>
    <div class="tour-tabs" role="tablist" aria-label="The interface" data-tabs>
      <?php foreach ($tour as $i => [$n, $label]): ?><button type="button" role="tab" id="tab-<?= $n ?>" aria-controls="panel-<?= $n ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" tabindex="<?= $i === 0 ? '0' : '-1' ?>"><?= e($label) ?></button><?php endforeach ?>
    </div>
    <?php foreach ($tour as $i => [$n, $label, $text]): ?>
      <div class="tour-panel" role="tabpanel" id="panel-<?= $n ?>" aria-labelledby="tab-<?= $n ?>"<?= $i === 0 ? '' : ' hidden' ?>>
        <?= shot($n, 'The '.$label.' screen of Hub', ['bare' => true, 'sizes' => '(max-width: 1200px) 100vw, 1150px']) ?>
        <p><?= e($text) ?></p>
      </div>
    <?php endforeach ?>
  </div>
</section>

<section class="section section-alt" id="planned">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">Planned · not built yet</span>
      <h2>Where Hub is going</h2>
      <p>The rest of the platform is designed and drawn, screen by screen. These pictures are the design, with sample data: none of it runs yet. The <a href="/docs/roadmap/">roadmap</a> says in which order it will be built.</p>
    </div>
    <?php $plan = [
        ['preview-pull-request', 'Pull requests', 'Coloured diffs, review, and the notes of the checks next to the lines they are about.'],
        ['preview-deployments', 'Deploys with Cipi', 'Zero-downtime releases on your own servers as the last stage of a pipeline, with gates, approvals and a way back.'],
        ['preview-security', 'Security scans', 'Secrets and risky code in your own repositories, found on every push with Checkpoint.'],
    ]; ?>
    <div class="tour-tabs" role="tablist" aria-label="What is planned" data-tabs>
      <?php foreach ($plan as $i => [$n, $label]): ?><button type="button" role="tab" id="tab-<?= $n ?>" aria-controls="panel-<?= $n ?>" aria-selected="<?= $i === 0 ? 'true' : 'false' ?>" tabindex="<?= $i === 0 ? '0' : '-1' ?>"><?= e($label) ?></button><?php endforeach ?>
    </div>
    <?php foreach ($plan as $i => [$n, $label, $text]): ?>
      <div class="tour-panel" role="tabpanel" id="panel-<?= $n ?>" aria-labelledby="tab-<?= $n ?>"<?= $i === 0 ? '' : ' hidden' ?>>
        <?= shot($n, 'Design preview, not built yet: '.$label, ['bare' => true, 'sizes' => '(max-width: 1200px) 100vw, 1150px']) ?>
        <p><strong>Planned.</strong> <?= e($text) ?></p>
      </div>
    <?php endforeach ?>
    <p style="text-align:center;margin-top:40px"><a class="btn btn-primary" href="/preview/">Open the design preview <?= icon('arrow') ?></a> <a class="btn btn-ghost" href="/docs/roadmap/">Read the roadmap</a></p>
  </div>
</section>

<?= mk_trust(['Security · GDPR · ownership', 'Your code never has to<br>leave the building.', 'A Git platform sees everything: the code, who wrote it, who read it and from where. A hosted one keeps all of that on its servers. Hub keeps it in a directory and a database on yours, under your rules.'], [
    ['server', 'You own the code', 'Repositories are plain bare Git repositories on your disk, and the rest is one database. No vendor in between, and nothing to export on the day you leave.', ['Self-hosted and open source', 'No seats, no plan to outgrow', 'Leaving is a git clone']],
    ['scale', 'GDPR, the short way', 'You run it, so the data goes to nobody but the server you chose: Hub adds no vendor to sign an agreement with. What it holds about a person fits in one table of the docs.', ['No telemetry, nothing loaded from other servers', 'A name, an email address, sessions, keys and a log with an expiry date', 'Deleting an account removes its roles and tokens']],
    ['shield', 'Careful by default', 'Permissions are checked on every request, from the browser and from Git alike, and Git never runs through a shell.', ['A second factor or a passkey, for one person or for everybody', 'Tokens shown once, hashed at rest', 'Outsiders cannot tell a project exists', 'Who signed in, pushed or cloned is written down', 'A commit from the browser never overwrites a push']],
], 'whose-code') ?>

<?= mk_audiences(['Built for', 'One Git server,<br>four ways to use it', 'From three developers to the repositories of every customer: Hub has no seats, no price per user and no plan to outgrow.'], [
    ['code', 'Developers', 'Push, browse, and fix a line from the browser, with the Git and the IDE you already use.', ['Plain Git over HTTPS or SSH', 'Highlighting for PHP, Twig, YAML, SQL', 'A new branch from the web editor']],
    ['building', 'Agencies', 'One project per client, and each person only in the projects they work on.', ['A role per person, per project', 'A client as reporter: reads, cannot push', 'Other clients’ projects do not exist for them']],
    ['cloud', 'Hosting providers', 'Offer private Git next to the servers you already run, on your own infrastructure.', ['One Laravel application per team', 'SQLite by default, nothing else to operate', 'Repositories in a directory you choose']],
    ['server', 'Sysadmins', 'Nothing exotic to keep alive: PHP, Git, and two things to back up.', ['Git’s own http-backend does the transport', 'A database and a directory hold everything', 'A handful of settings in .env']],
]) ?>

<?= mk_family(['Works with', 'Made to sit next to<br>the tools you host yourself', 'Hub speaks standard Git, a push deploys to your Cipi servers, and its pipelines run Checkpoint. What is still a design is labelled as one.'], [
    ['Any Git client', '/docs/git/', 'Today: the Git command line, PhpStorm, VS Code, a deploy script. Whatever clones over HTTPS or SSH works.', 'Clone and push'],
    ['Cipi', '/docs/cipi/', 'Today: connect a server with a token, and a push deploys there with zero downtime, through a read-only deploy token and a signed webhook that Cipi adds by itself. Planned: Hub decides when a release goes out.', 'Connect a server'],
    ['Studio', '/docs/api/', 'Today: Studio, where AI agents work on your projects, clones from Hub, opens repositories in it and is told about every push, with a token of the level <em>Git and API</em>.', 'The API'],
    ['Checkpoint', '/docs/pipelines/#steps', 'Today: the <code>checkpoint</code> step of a pipeline runs its scan on every push, and a finding fails the run. Planned: a security page of Hub\'s own, with the findings of every repository over time.', 'The steps of a pipeline'],
]) ?>

<section class="section">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">And also</span>
      <h2>What running it needs</h2>
    </div>
    <div class="connectors">
      <?php foreach ([
          ['/docs/tokens/', 'key', 'Access tokens', 'What each level opens, expiration, revoking'],
          ['/docs/projects/', 'users', 'Four roles', 'Reporter, developer, maintainer, owner'],
          ['/docs/code/', 'archive', 'ZIP downloads', 'Any branch, tag or commit'],
          ['/docs/repositories/', 'branch', 'Repositories', 'Names, the first README, the default branch'],
          ['/docs/configuration/', 'layers', 'Configuration', 'The settings of its own in .env'],
          ['/docs/production/', 'server', 'Production', 'What the installer sets up, and hub-admin'],
          ['/docs/updates/', 'rocket', 'Updates', 'By itself every night, with a way back'],
          ['/docs/backups/', 'archive', 'Backups', 'S3 and SFTP, encrypted, and the restore'],
          ['/docs/mirror/', 'layers', 'Mirror and proxy', 'Packagist and npm, checked on the way in'],
          ['/docs/security/', 'shield', 'Security', 'What is protected, and the known gaps'],
          ['/docs/roadmap/', 'rocket', 'Roadmap', 'What is built, and what comes next'],
      ] as [$href, $i, $n, $t]): ?>
        <a class="connector reveal" href="<?= $href ?>"><?= icon($i) ?><span><b><?= e($n) ?></b><span><?= e($t) ?></span></span></a>
      <?php endforeach ?>
    </div>
  </div>
</section>

<section class="section section-alt" id="quickstart">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">Quickstart</span>
      <h2>Five steps, a few minutes</h2>
      <p>One command on a fresh server, then a project and a token from the browser, and the first push from your laptop.</p>
    </div>
    <?= install_player() ?>
    <p style="text-align:center;margin-top:44px"><a class="btn btn-primary" href="/docs/installation/">Read the full guide <?= icon('arrow') ?></a></p>
  </div>
</section>

<section class="section" id="questions">
  <div class="wrap">
    <div class="section-head reveal"><span class="eyebrow">Questions</span><h2>Asked before installing</h2></div>
    <div class="faq">
      <?php foreach ($faq as [$q, $a]): ?><details><summary><?= e($q) ?></summary><p><?= $a ?></p></details><?php endforeach ?>
    </div>
  </div>
</section>

<section class="cta-band">
  <svg class="sketch-ring" viewBox="0 0 100 100" aria-hidden="true"><path d="M50 4C76 3 97 22 96 50S74 97 48 96 3 76 4 49 26 5 52 6" fill="none" stroke="currentColor" stroke-width=".9" stroke-linecap="round"/></svg>
  <?= logo() ?>
  <h2>Your code. On your server.</h2>
  <p>Open source. One Laravel application, your server, your team.</p>
  <div style="margin-top:32px"><?= install(INSTALL, 'install-cta') ?></div>
  <div class="hero-cta"><a class="btn btn-primary" href="/docs/installation/">Get started <?= icon('arrow') ?></a><a class="btn btn-ghost" href="<?= REPO ?>/tree/<?= BRANCH ?>"><?= icon('github') ?> Star on GitHub</a></div>
</section>
<?php },
];
