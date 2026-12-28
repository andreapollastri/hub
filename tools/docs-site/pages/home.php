<?php

$faq = [
    ['Is Hub ready for my team?', 'For the everyday work of a PHP team, yes: projects and roles, protected branches, pull requests with reviews, pipelines, deployments with a way back, security scans, a registry for Composer and npm, and backups you can restore from the browser. It is young, and it does not do everything: no issues, no wiki, no forks, no runners on other machines. Read <a href="/docs/roadmap/#what-hub-does-not-do">what Hub does not do</a> and the <a href="/docs/security/#known-gaps">known gaps</a>, then decide.'],
    ['How do I install it?', 'One command on a fresh Ubuntu server, as root. It asks for the domain and the first account, then sets up nginx, a certificate, PHP, Git and Hub itself, and makes a backup every night. A command called <code>hub-admin</code> updates it, backs it up, restores a backup, makes accounts and, if you change your mind, removes it. <a href="/docs/installation/">The installation guide</a> has the details.'],
    ['Is Hub free?', 'Yes. Hub is open source and you install it on your own server, for as many people, projects and repositories as the server holds. There are no seats and no plan to outgrow.'],
    ['How is it different from Gitea, Forgejo or GitLab?', 'They are mature, and they do more: issues, wikis, forks, any language. Hub is young and narrower on purpose. It is for PHP teams only, it is a Laravel application a PHP team can read and change, and it is designed around what such a team needs next to its code: <a href="/docs/pull-requests/">pull requests</a> with the remarks of the tests beside the lines, <a href="/docs/pipelines/">pipelines made for PHP</a>, <a href="/docs/packages/">a registry for Composer and npm</a> that scans what it mirrors, and <a href="/docs/deployments/">releases to your servers</a> with Cipi.'],
    ['Where is my code stored?', 'In bare Git repositories, in a directory of your server that you choose. People, projects, roles and the hashes of the access tokens are in one database. Nothing else, nowhere else: <a href="/docs/how-it-works/">how it works</a>.'],
    ['How do people sign in to Git?', 'With an SSH key, or over HTTPS with a personal access token as the password: never with the password of the account. The <strong>Clone</strong> button of a repository walks through both, and makes the token on the spot. <a href="/docs/git/">Clone and push</a>.'],
    ['Can it ask for more than a password?', 'Yes. Each person can turn on a code from an authenticator app, with recovery codes, or add passkeys, and one setting asks everybody for one of the two. A security log says who signed in, pushed, cloned or made a token, when and from where. <a href="/docs/security/">Security</a> has the details.'],
    ['Will my GitHub Actions workflows run on it?', 'No, by design. Hub has pipelines of its own, for PHP only: a <code>.hub.yml</code> file with stages of ready-made steps (Composer, npm, Pest or PHPUnit, PHPStan, Pint, a security scan), each job in a Docker container on your server. <a href="/docs/pipelines/">Pipelines</a> has the format. On <a href="/docs/github/">a copy on GitHub</a> they go on running there.'],
    ['Can I keep my open-source projects on GitHub?', 'Yes. Hub keeps <a href="/docs/github/">a copy on GitHub</a>, or on another Git server: every push here is there a few seconds later. What somebody else pushes there is never overwritten by itself. A pull request from outside comes in as a branch, and goes through your reviews and your pipelines like the others.'],
    ['Can it replace Private Packagist or a private npm registry?', 'For a team that wants its packages next to its code, yes. Hub serves your private Composer packages straight from their repositories and your private npm packages from <code>npm publish</code>, and it mirrors Packagist and npm on demand: a public package is copied to your server the first time a project asks for it. New releases wait a few days, versions with a known advisory or on the malware list of Packagist are refused, and every archive is scanned before it is served. <a href="/docs/packages/">Packages</a> has the rules.'],
    ['Is there an API?', 'For everything the browser does: code, pull requests, pipelines, deployments, packages, people, the server. A token opens the everyday work, or everything, and never the few things that would open an account. <a href="/docs/api/">The API</a>.'],
    ['What do I back up?', 'Three things: the database, the directory of the repositories and the one of the packages. The installer makes an archive of them every night, on the same server; <code>hub-admin restore</code> puts one back, and <a href="/docs/backups/">Backups</a> has the rest. Add a bucket or an SFTP server and an encrypted copy leaves the server every night too: one zip for each repository, and one with the projects, the people and the database. A repository comes back from the browser, a whole server with one command.'],
];

return [
    'path' => '/',
    'title' => 'Hub — Your code, on your server',
    'seo_title' => 'Hub — A private, self-hosted Git platform for PHP teams',
    'description' => 'Hub is an open-source, self-hosted Git platform for PHP teams, built with Laravel: projects with roles, repositories over HTTPS and SSH, two-factor sign-in and passkeys, a security log, a code browser, a web editor, pull requests with reviews and protected branches, pipelines for PHP that run in Docker on your server, deployments to Cipi servers with approvals and a way back, security scans of every push, a private registry for Composer and npm that scans what it mirrors, a copy on GitHub, and an API for all of it.',
    'layout' => 'home',
    'og' => ['title' => 'Your code. {On your server.}', 'kicker' => 'A private Git platform for PHP teams'],
    'faq' => $faq,
    'body' => function () use ($faq) { ?>

<section class="hero">
  <div class="wrap hero-in">
    <a class="pill" href="/docs/changelog/"><b>v<?= e(VERSION) ?></b><span>From the first push to production: reviews, pipelines, releases, scans</span><?= icon('arrow') ?></a>
    <h1>Your code.<span class="line2"><span class="mark draw">On your server.</span></span></h1>
    <p class="lede">Hub is <strong>a private Git platform for PHP teams</strong>, on a server you own: <strong>projects with roles</strong>, <strong>pull requests</strong> and protected branches, <strong>pipelines for PHP</strong>, <strong>releases to your Cipi servers</strong> with a way back, <strong>security scans</strong> of every push, and <strong>a private registry for Composer and npm</strong> that checks what it mirrors.</p>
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
      <?= str_replace('<div class="clips" data-clips>', '<div class="clips" data-clips id="tour">', clips(['browse', 'review', 'ship', 'edit', 'git', 'team'])) ?>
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
        <p>Repositories are bare Git repositories in a directory you choose. No telemetry, no assets from other servers, and a copy elsewhere only if you ask for one.</p>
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
          <li>One table for the administrators: who reaches what, and an invitation for who is new</li>
        </ul>
        <a class="more" href="/docs/projects/">Projects and roles <?= icon('arrow') ?></a> <a class="more" href="/docs/people/">People <?= icon('arrow') ?></a>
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
        <span class="eyebrow">05 — Pull requests</span>
        <h2>Read it before it goes in</h2>
        <p>Whoever changed something asks the others to look. The changes are there file by file, a conversation stays on the line it is about, and the tests and the scans leave their remarks beside the code. It goes in when the rules of the branch are satisfied.</p>
        <ul class="ticks">
          <li>Protected branches: who pushes, who merges, how many approvals, and a pipeline that passed</li>
          <li>Approve, ask for changes, or just say something</li>
          <li>A merge commit or a single one, never over a commit you did not see</li>
          <li>The rules hold for Git, for the web editor and for the API</li>
        </ul>
        <a class="more" href="/docs/pull-requests/">Pull requests <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('pull-request', 'A pull request in Hub: a conversation on a line of code, the reviewers, the pipeline and the size of the change', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">06 — Pipelines</span>
        <h2>Every push tested, on your own server</h2>
        <p>Put a <code>.hub.yml</code> in the repository: stages of ready-made steps for PHP, in a format of Hub's own. Every push runs them, each job in a fresh Docker container that is thrown away afterwards, and the page of the run shows every step with what it printed.</p>
        <ul class="ticks">
          <li>Composer, npm, Pest or PHPUnit, PHPStan, Pint, a security scan, or a command of your own</li>
          <li>MariaDB, MySQL, PostgreSQL and Redis beside the job, ready for a Laravel application</li>
          <li>Which test failed, coverage and files to download, also for runs that start by the clock</li>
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

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">07 — Deployments</span>
        <h2>To production, and back</h2>
        <p>A pipeline that passed goes to your <a href="https://cipi.sh/">Cipi</a> servers, with zero downtime. Production waits for a person, if you like. Hub asks the new release whether it answers, and brings the old one back when it does not.</p>
        <ul class="ticks">
          <li>Environments in the <code>.hub.yml</code>, next to the pipeline</li>
          <li>An approval before production, and a freeze with its reason</li>
          <li>A preview of every open pull request, at an address of its own</li>
          <li>Roll back with one button, with what each step printed</li>
        </ul>
        <a class="more" href="/docs/deployments/">Deployments <?= icon('arrow') ?></a> <a class="more" href="/docs/cipi/">Connect a Cipi server <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('deployments', 'The deployments of a repository in Hub: production with a commit that waits for an approval, staging with a release that was taken back, and the previews', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt">
  <div class="wrap">
    <div class="feature flip">
      <div class="feature-text reveal">
        <span class="eyebrow">08 — Packages</span>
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

<section class="section">
  <div class="wrap">
    <div class="feature">
      <div class="feature-text reveal">
        <span class="eyebrow">09 — Security scans</span>
        <h2>The key you did not mean to push</h2>
        <p>Hub reads every push before it takes it: one with a key or a password in it is sent back, with the file and the line. The rest is looked at after the push and every night, for dependencies with a known problem and for code that trusts a request too much.</p>
        <ul class="ticks">
          <li>Secrets, vulnerable dependencies and risky code, in one list for all your projects</li>
          <li>In a pull request, only what that pull request brings</li>
          <li>Dismiss one with a reason, and it stays dismissed</li>
          <li>The scan runs on your server: only the names and versions of public packages leave it</li>
        </ul>
        <a class="more" href="/docs/security-scans/">Security scans <?= icon('arrow') ?></a>
      </div>
      <div class="feature-media reveal">
        <?= shot('findings', 'The security page of Hub: a key in the code, a vulnerable dependency, and two risky lines, with their severity', ['bare' => true]) ?>
      </div>
    </div>
  </div>
</section>

<section class="section section-alt" id="screens">
  <div class="wrap">
    <div class="section-head reveal">
      <span class="eyebrow">10 — The interface</span>
      <h2>Quiet screens, built with shadcn/ui</h2>
      <p>One short sidebar, the breadcrumb of where you are, and the code. Light or dark.</p>
    </div>
    <?php $tour = [
        ['projects', 'Projects', 'Your projects, with their stack, their repositories and your role in each.'],
        ['code', 'Repository', 'A branch of a repository: folders, files, and the last commit of every entry.'],
        ['editor', 'Editor', 'The web editor: the file, its changes, and the commit form under it.'],
        ['pull-request-changes', 'Changes', 'What a pull request changes, line by line, with the remarks of the checks.'],
        ['pipeline-results', 'Pipeline', 'A run that failed: which tests, why, and at which line.'],
        ['deployment', 'Deployment', 'A release that did not answer, and went back by itself: every step, and what the server printed.'],
        ['packages', 'Packages', 'The mirrored packages: the versions stored here, their installs in thirty days, and what needs a decision.'],
        ['people', 'People', 'Everybody with an account: their projects, how they sign in, and when they were last here.'],
        ['sso', 'Single sign-on', 'Where people come in from: Checkin here, or Microsoft Entra ID, Google, Okta, Keycloak and any provider of OpenID Connect.'],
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

<?= mk_trust(['Security · GDPR · ownership', 'Your code never has to<br>leave the building.', 'A Git platform sees everything: the code, who wrote it, who read it and from where. A hosted one keeps all of that on its servers. Hub keeps it in a directory and a database on yours, under your rules.'], [
    ['server', 'You own the code', 'Repositories are plain bare Git repositories on your disk, and the rest is one database. No vendor in between, and nothing to export on the day you leave.', ['Self-hosted and open source', 'No seats, no plan to outgrow', 'Leaving is a git clone']],
    ['scale', 'GDPR, the short way', 'You run it, so the data goes to nobody but the server you chose: Hub adds no vendor to sign an agreement with. What it holds about a person fits in one table of the docs.', ['No telemetry, nothing loaded from other servers', 'A name, an email address, sessions, keys and a log with an expiry date', 'Deleting an account removes its roles and tokens']],
    ['shield', 'Careful by default', 'Permissions are checked on every request, from the browser and from Git alike, and Git never runs through a shell.', ['Single sign-on with Checkin, or with the provider you have', 'A second factor or a passkey, for one person or for everybody', 'Tokens shown once, hashed at rest', 'Outsiders cannot tell a project exists', 'Who signed in, pushed or cloned is written down', 'A commit from the browser never overwrites a push']],
], 'whose-code') ?>

<?= mk_audiences(['Built for', 'One Git server,<br>four ways to use it', 'From three developers to the repositories of every customer: Hub has no seats, no price per user and no plan to outgrow.'], [
    ['code', 'Developers', 'Push, browse, and fix a line from the browser, with the Git and the IDE you already use.', ['Plain Git over HTTPS or SSH', 'Highlighting for PHP, Twig, YAML, SQL', 'A new branch from the web editor']],
    ['building', 'Agencies', 'One project per client, and each person only in the projects they work on.', ['A role per person, per project', 'A client as reporter: reads and comments, cannot push', 'Other clients’ projects do not exist for them']],
    ['cloud', 'Hosting providers', 'Offer private Git next to the servers you already run, on your own infrastructure.', ['One Laravel application per team', 'SQLite by default, nothing else to operate', 'Repositories in a directory you choose']],
    ['server', 'Sysadmins', 'Nothing exotic to keep alive: PHP, Git, and two things to back up.', ['Git’s own http-backend does the transport', 'A database and a directory hold everything', 'A handful of settings in .env']],
]) ?>

<?= mk_family(['Works with', 'Made to sit next to<br>the tools you host yourself', 'Hub speaks standard Git, releases go to your Cipi servers, a copy goes to GitHub, and an API is there for the rest.'], [
    ['Any Git client', '/docs/git/', 'The Git command line, PhpStorm, VS Code, a deploy script. Whatever clones over HTTPS or SSH works.', 'Clone and push'],
    ['Cipi', '/docs/deployments/', 'Hub sends a commit there when the pipeline passed and the right person said yes, asks whether it answers, and goes back if it does not. Or a push deploys by itself, without Hub deciding.', 'Deployments'],
    ['Studio', '/docs/api/', 'Studio, where AI agents work on your projects, clones from Hub, opens repositories in it and is told about every push, with a token of the level <em>Git and API</em>.', 'The API'],
    ['GitHub', '/docs/github/', 'For the projects that live in both places: a copy that follows every push, and never throws away what somebody else did there.', 'A copy on GitHub'],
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
          ['/docs/people/', 'users', 'People', 'Invitations, access, and who leaves'],
          ['/docs/notifications/', 'code', 'Notifications', 'Emails about what concerns you'],
          ['/docs/backups/', 'archive', 'Backups', 'S3 and SFTP, encrypted, and the restore'],
          ['/docs/mirror/', 'layers', 'Mirror and proxy', 'Packagist and npm, checked on the way in'],
          ['/docs/security/', 'shield', 'Security', 'What is protected, and the known gaps'],
          ['/docs/roadmap/', 'rocket', 'Roadmap', 'What works, and what Hub does not do'],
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
