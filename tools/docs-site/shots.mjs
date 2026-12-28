// The screenshots of the site: Hub's real screens from the demo installation (demo/seed.php), 1440×900 at 2×, as
// PNGs in .shots/ (not committed), plus the screens of the design preview (prototype/index.html) for what is planned.
//
//   DB_DATABASE=/tmp/hub-demo/database.sqlite HUB_REPOSITORIES_PATH=/tmp/hub-demo/repositories php tools/docs-site/demo/seed.php
//   DB_DATABASE=… HUB_REPOSITORIES_PATH=… HUB_PIPELINES=true HUB_SSH=true APP_URL=https://hub.example.com APP_ENV=production APP_DEBUG=false php -S 127.0.0.1:8123 -t public tools/docs-site/demo/router.php
//   cd tools/docs-site && node shots.mjs --chrome=/path/to/chrome      # needs port 443 on this machine
//   node media.mjs && php build.php
//
// The demo is served as https://hub.example.com: this script puts a TLS proxy with a throwaway certificate in front
// of the PHP server and tells Chrome that the name is this machine, so the clone address in the pictures is the one
// a real installation shows. --hljs=/path/to/highlight.min.js serves highlight.js to the preview without the CDN,
// and --direct ignores a proxy set in the environment (HTTPS_PROXY), which cannot reach this machine.

import { mkdir, readFile } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { join, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import https from 'node:https';
import http from 'node:http';
import { chromium } from 'playwright-core';

const here = dirname(fileURLToPath(import.meta.url));
const root = join(here, '../..');
const out = join(here, '.shots');
const cache = join(here, '.cache');
const arg = n => process.argv.find(a => a.startsWith(`--${n}=`))?.slice(n.length + 3);
const chrome = arg('chrome');
const hljs = arg('hljs');
const upstream = Number(arg('port') || 8123);
const only = process.argv.slice(2).filter(a => !a.startsWith('--'));
const base = 'https://hub.example.com';
await mkdir(out, { recursive: true });
await mkdir(cache, { recursive: true });

// ---- the TLS proxy: https://hub.example.com → the PHP server
if (!existsSync(join(cache, 'demo.key'))) {
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '30', '-subj', '/CN=hub.example.com',
    '-addext', 'subjectAltName=DNS:hub.example.com', '-keyout', join(cache, 'demo.key'), '-out', join(cache, 'demo.crt')], { stdio: 'ignore' });
}
const proxy = https.createServer({ key: await readFile(join(cache, 'demo.key')), cert: await readFile(join(cache, 'demo.crt')) }, (req, res) => {
  const to = http.request({ host: '127.0.0.1', port: upstream, method: req.method, path: req.url, headers: req.headers }, r => { res.writeHead(r.statusCode, r.headers); r.pipe(res); });
  to.on('error', e => { res.writeHead(502); res.end(String(e)); });
  req.pipe(to);
});
await new Promise((ok, no) => proxy.once('error', no).listen(443, '127.0.0.1', ok));

const browser = await chromium.launch({ ...(chrome ? { executablePath: chrome } : {}), args: ['--no-sandbox', '--host-resolver-rules=MAP hub.example.com 127.0.0.1', '--force-color-profile=srgb', ...(process.argv.includes('--direct') ? ['--no-proxy-server'] : [])] });
const want = name => !only.length || only.includes(name);
let n = 0;

async function session(colorScheme) {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2, ignoreHTTPSErrors: true, colorScheme, reducedMotion: 'reduce' });
  const page = await context.newPage();
  const snap = async name => {
    if (!want(name)) return;
    await page.mouse.move(1439, 899);
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(450);
    await page.screenshot({ path: join(out, `${name}.png`) });
    n++; process.stdout.write(`${name} `);
  };
  const go = async path => { await page.goto(base + path, { waitUntil: 'networkidle' }); };
  const signIn = async () => {
    await go('/login');
    await page.fill('#email', 'andrea@example.com');
    await page.fill('#password', 'password');
    await page.click('button[type=submit]');
    await page.waitForURL('**/projects');
    await page.waitForLoadState('networkidle');
  };

  return { context, page, snap, go, signIn };
}

// ---- the application, light
{
  const { context, page, snap, go, signIn } = await session('light');
  await go('/login');
  await page.fill('#email', 'andrea@example.com');
  await snap('login');
  await signIn();
  await snap('projects');

  await page.getByRole('button', { name: 'New project' }).click();
  await page.fill('#project-name', 'Customer portal');
  await page.fill('#project-description', 'Where customers see their orders and invoices.');
  await snap('new-project');
  await page.keyboard.press('Escape');

  await go('/projects/acme-shop');
  await snap('project');
  await page.getByRole('button', { name: 'New repository' }).click();
  await page.fill('#repository-name', 'shop-mobile');
  await page.fill('#repository-description', 'The mobile app of the shop');
  await snap('new-repository');
  await page.keyboard.press('Escape');

  await go('/projects/acme-shop/shop-api');
  await page.waitForSelector('table tbody tr');
  await snap('code');
  await page.getByLabel('Branch').click();
  await snap('branches');
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Clone' }).click();
  await snap('clone');
  await page.getByRole('radio', { name: 'SSH' }).click();
  await snap('clone-ssh');
  await page.keyboard.press('Escape');

  await go('/projects/acme-shop/shop-api/tree/main/app/Services');
  await page.waitForSelector('table tbody tr');
  await snap('tree');

  await go('/projects/acme-shop/shop-api/blob/main/app/Services/RefundService.php');
  await page.waitForSelector('code .hljs-keyword');
  await snap('file');

  await page.getByRole('link', { name: 'Edit' }).click();
  await page.waitForSelector('#file-content');
  const source = await page.inputValue('#file-content');
  const guard = "        if ($order->paid_at === null) {\n            throw new InvalidArgumentException(\"Order {$order->number} was never paid.\");\n        }\n\n";
  await page.fill('#file-content', source.replace("        $left = $order->total", guard + "        $left = $order->total"));
  // The cursor back to the top and the new lines in the middle of the editor.
  await page.$eval('#file-content', el => { const lh = parseFloat(getComputedStyle(el).lineHeight) || 20; el.setSelectionRange(0, 0); el.scrollTop = lh * 7; el.dispatchEvent(new Event('scroll')); });
  await snap('editor');
  await page.fill('#commit-message', 'Refuse refunds on orders that were never paid');
  await page.getByLabel('Create a new branch for this commit').check();
  await page.fill('#commit-branch', 'fix/unpaid-refunds');
  await page.locator('#commit-branch').scrollIntoViewIfNeeded();
  await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight));
  await snap('commit');

  await go('/projects/acme-shop/storefront');
  await snap('empty');

  await go('/projects/acme-shop/shop-api/pipelines');
  await page.waitForSelector('table tbody tr');
  await snap('pipelines');
  // The newest run passed: open the job of the tests and the log of its step.
  await go('/projects/acme-shop/shop-api/pipelines/7');
  await page.getByRole('button', { name: /test · PHP/ }).click();
  await page.getByRole('button', { name: /phpunit/ }).click();
  await page.getByText('OK (15 tests, 47 assertions)').waitFor();
  await snap('pipeline-run');
  // A run that failed opens by itself on the step that failed.
  await go('/projects/acme-shop/shop-api/pipelines/6');
  await page.getByText('1 style issue').waitFor();
  await snap('pipeline-failed');
  await go('/projects/acme-shop/secrets');
  await snap('secrets');
  await go('/projects/acme-shop/shop-api/integrations');
  await snap('integrations');
  await go('/projects/acme-shop/-/audit');
  await snap('audit');

  await go('/settings/security');
  await snap('security');

  // The registry: what is mirrored, one package with every state a version can be in, and the rules.
  await go('/packages?tab=mirrored');
  await page.waitForSelector('table tbody tr');
  await snap('packages');
  await go('/packages/composer/example/pdf-renderer');
  await page.getByRole('button', { name: '2.2.0', exact: true }).click();
  await page.getByText('src/Support/Compat.php:38').waitFor();
  await snap('package');
  await go('/packages/rules');
  await snap('package-rules');

  // For administrators, who type their password again.
  await go('/backups');
  if (page.url().includes('confirm')) {
    await page.fill('#password', 'password');
    await page.click('button[type=submit]');
    await page.waitForURL('**/backups');
  }
  await page.getByText('History').waitFor();
  await snap('backups');
  await page.getByRole('link', { name: 'Open and restore' }).first().click();
  await page.waitForSelector('table tbody tr');
  await snap('backup');
  await page.getByRole('button', { name: /^Restore .*shop-api/ }).click();
  await page.getByRole('dialog').waitFor();
  await snap('restore');
  await page.keyboard.press('Escape');
  await go('/updates');
  await snap('updates');

  await go('/settings/tokens');
  await snap('tokens');
  if (want('token-new')) {
    await page.fill('#token-name', 'Staging server');
    await page.getByRole('button', { name: 'Create token' }).click();
    await page.getByLabel('New access token').waitFor();
    await snap('token-new');
  }
  await context.close();
}

// ---- the application, dark
{
  const { context, page, snap, go, signIn } = await session('dark');
  await signIn();
  await snap('projects-dark');
  await go('/projects/acme-shop/shop-api');
  await page.waitForSelector('table tbody tr');
  await snap('code-dark');
  await go('/projects/acme-shop/shop-api/blob/main/app/Services/RefundService.php');
  await page.waitForSelector('code .hljs-keyword');
  await snap('file-dark');
  await context.close();
}

// ---- the design preview: the screens that are planned, from the prototype
{
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, deviceScaleFactor: 2, colorScheme: 'light', reducedMotion: 'reduce' });
  const page = await context.newPage();
  if (hljs) await page.route('**/highlight.min.js', async route => route.fulfill({ contentType: 'text/javascript', body: await readFile(hljs, 'utf8') }));
  for (const [name, view] of [['preview-pull-request', 'pull-request'], ['preview-pipeline', 'pipeline-run'], ['preview-deployments', 'deployments'], ['preview-servers', 'servers'],
    ['preview-security', 'security'], ['preview-github-sync', 'github-sync'], ['preview-audit', 'audit'],
    ['preview-secrets', 'secrets'], ['preview-webhooks', 'webhooks'], ['preview-api', 'api']]) {
    if (!want(name)) continue;
    await page.goto('file://' + join(root, 'prototype/index.html') + '#' + view, { waitUntil: 'load' });
    await page.evaluate(() => document.fonts.ready);
    await page.waitForTimeout(500);
    await page.screenshot({ path: join(out, `${name}.png`) });
    n++; process.stdout.write(`${name} `);
  }
  await context.close();
}

await browser.close();
proxy.close();
console.log(`\n${n} screenshots → tools/docs-site/.shots/`);
