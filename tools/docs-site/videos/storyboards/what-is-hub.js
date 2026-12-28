/* What is Hub? Your code on somebody else's servers — then one Laravel app on your own. */
const S = (n) => '/docs/img/shots/' + n + '.webp';
boot({
  scenes: [
    { d: 5.2, draw(t) {
      brandMark(640, 230, 2.2, { p: P(t, .2, 1.0, E.lin) });
      heading('Meet Hub.', 640, 420, t, .9, { size: 92 });
      text('a private Git platform for PHP teams, on your own server', 640, 492, { font: F.hand(40), align: 'center', c: C.ink2, p: P(t, 1.8, 3.0, E.lin) });
    } },
    { d: 8.2, draw(t) {
      person(170, 250, 1.0, { p: P(t, .1, .6), hair: 'long', shirt: C.cyan, mood: t > 4.2 ? 'worried' : 'happy', sweat: t > 5.0 });
      text('Sara, developer', 170, 440, { font: F.hand(32), align: 'center', p: P(t, .5, 1.1, E.lin) });
      cloud(980, 170, 1.7, { p: P(t, .6, 1.1) });
      text('somebody else’s servers', 980, 300, { font: F.hand(34), align: 'center', c: C.ink2, p: P(t, 1.0, 1.7, E.lin) });
      ['shop-api', 'billing', 'intranet'].forEach((n, i) => {
        const k = P(t, 1.4 + i * .5, 2.6 + i * .5, E.inOut);
        if (t > 1.4 + i * .5) folder(lerp(300, 815 + i * 112, k), lerp(230, 112 + (i % 2) * 22, k) - Math.sin(k * Math.PI) * 70, 104, 72, { fill: [C.amberSoft, C.limeSoft, C.cyanSoft][i], label: n, font: F.mono(15, 700) });
      });
      priceTag(740, 430, 'per seat', 'every month', { p: P(t, 3.6, 4.1), w: 300 });
      note(970, 380, 260, 100, ['their terms,', 'their rules'], { p: P(t, 4.4, 4.9), rot: .03, fill: C.pinkSoft });
      text('…and who else can read it?', 420, 540, { font: F.hand(34), align: 'center', c: C.red, p: P(t, 5.2, 6.0, E.lin) });
      caption('Your code lives on somebody else’s servers, at a price per seat.', t, .9, 8.2, { hl: 'somebody else’s servers', size: 31 });
    } },
    { d: 8.2, draw(t) {
      house(250, 250, 1.5, { p: P(t, .1, .6), roof: C.lime });
      server(520, 150, 200, 230, { p: P(t, .5, 1.0), mood: 'happy' }); brandMark(620, 130, .55, { p: P(t, .9, 1.3) });
      text('your server', 620, 440, { font: F.title(30, 800), align: 'center', p: P(t, 1.0, 1.5) });
      ['shop-api', 'billing', 'intranet'].forEach((n, i) => folder(815 + i * 132, 130, 112, 78, { p: P(t, 1.6 + i * .3, 2.0 + i * .3), fill: [C.amberSoft, C.limeSoft, C.cyanSoft][i], label: n, font: F.mono(15, 700) }));
      text('plain Git, on your own disk', 1010, 260, { font: F.hand(34), align: 'center', c: C.ink2, p: P(t, 2.6, 3.3, E.lin) });
      [['one Laravel app', C.limeSoft], ['SQLite by default', C.card], ['no telemetry', C.card]].forEach(([l, f], i) => chip(1010, 330 + i * 62, l, { p: P(t, 3.2 + i * .4, 3.6 + i * .4), align: 'center', size: 22, fill: f }));
      caption('Hub keeps it at home: one Laravel app, plain Git on your own disk.', t, .9, 8.2, { hl: 'plain Git on your own disk.', size: 31 });
    } },
    { d: 8.4, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('project'), url: 'hub.example.com/projects/acme-shop', focus: [.62, .36, 1.45], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.85, .47); ring(x, y, 170, 125, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      const r = [['reporter', 'reads'], ['developer', 'pushes'], ['maintainer', 'creates repos'], ['owner', 'creates repos']];
      r.forEach(([role, can], i) => { chip(950, 150 + i * 76, role, { p: P(t, 2.6 + i * .35, 3.0 + i * .35), align: 'center', size: 20, font: F.mono(19, 700), fill: C.limeSoft }); text(can, 1050, 158 + i * 76, { font: F.hand(30), c: C.ink2, p: P(t, 2.9 + i * .35, 3.4 + i * .35, E.lin) }); });
      text('not a member? not found', 1050, 490, { font: F.hand(32), align: 'center', c: C.red, p: P(t, 4.6, 5.3, E.lin) });
      caption('Projects keep repositories and people together, with a role each.', t, .9, 8.4, { hl: 'a role each.', size: 31 });
    } },
    { d: 8.6, draw(t) {
      terminal(50, 90, 800, 330, { p: P(t, .1, .5), title: 'laptop', size: 18, chars: typed(t, .7, 34), lines: [
        { c: 'git clone https://hub.example.com/git/acme-shop/shop-api.git', p: '~ $' },
        { o: 'Password: ••••••••••••', col: C.termDim },
        { o: 'Receiving objects: 100%, done.', ok: true },
        { c: 'git push origin fix/unpaid-refunds', p: '~/shop-api $' },
        { o: '* [new branch] fix/unpaid-refunds', ok: true },
      ] });
      note(890, 100, 340, 110, ['an access token,', 'not your password'], { p: P(t, 2.6, 3.1), rot: .03, fill: C.limeSoft });
      if (t > 3.0) ring(250, 181, 215, 20, { p: P(t, 3.0, 3.7), c: C.limeB });
      note(900, 270, 330, 110, ['shown once,', 'stored as a hash'], { p: P(t, 4.2, 4.7), rot: -.03 });
      note(890, 430, 340, 90, ['expires · revoked in a click'], { p: P(t, 5.2, 5.7), rot: .02, fill: C.cyanSoft });
      caption('Clone and push with standard Git, and a token instead of a password.', t, .9, 8.6, { hl: 'standard Git', size: 30 });
    } },
    { d: 8.2, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('file'), url: 'hub.example.com/…/RefundService.php', focus: [.58, .52, 1.3], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.58, .346); ring(x, y, 330, 26, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      note(870, 110, 360, 100, ['the last commit', 'of every file'], { p: P(t, 2.6, 3.1), rot: .03 });
      note(880, 260, 340, 100, ['syntax highlighting', 'for PHP and friends'], { p: P(t, 3.6, 4.1), rot: -.03, fill: C.limeSoft });
      note(870, 410, 360, 90, ['any branch as a ZIP'], { p: P(t, 4.6, 5.1), rot: .02, fill: C.cyanSoft });
      caption('Read the code in the browser: every file, with its last commit.', t, .9, 8.2, { hl: 'in the browser', size: 31 });
    } },
    { d: 8.4, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('commit'), url: 'hub.example.com/…/edit/main/…/RefundService.php', focus: [.42, .78, 1.5], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.3, .82); ring(x, y, 190, 60, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      branch(960, 210, 1.5);
      chip(1140, 166, 'fix/unpaid-refunds', { p: P(t, 3.0, 3.4), align: 'center', size: 19, font: F.mono(18, 700), fill: C.limeSoft });
      chip(1030, 276, 'main', { p: P(t, 2.6, 3.0), align: 'center', size: 19, font: F.mono(18, 700), fill: C.card });
      text('a push in the meantime', 1050, 400, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 4.2, 4.9, E.lin) });
      text('is never overwritten', 1050, 440, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 4.6, 5.3, E.lin) });
      check(1050, 500, 1.3, { p: P(t, 5.2, 5.7), c: C.limeInk });
      caption('Fix a line in the browser, and commit it to a branch of its own.', t, .9, 8.4, { hl: 'a branch of its own.', size: 31 });
    } },
    { d: 8.4, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('pipeline-run'), url: 'hub.example.com/…/shop-api/pipelines/1', focus: [.56, .3, 1.25], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.585, .184); ring(x + 6, y, 350, 42, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      note(870, 110, 360, 100, ['a .hub.yml', 'in the repository'], { p: P(t, 2.6, 3.1), rot: .03 });
      note(880, 260, 340, 100, ['every job in a', 'fresh container'], { p: P(t, 3.6, 4.1), rot: -.03, fill: C.limeSoft });
      note(870, 410, 360, 90, ['secrets, hidden in the logs'], { p: P(t, 4.6, 5.1), rot: .02, fill: C.cyanSoft });
      caption('Every push runs your pipeline: tests, code style, a security scan.', t, .9, 8.4, { hl: 'Every push', size: 31 });
    } },
    { d: 8.0, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('pull-request'), url: 'hub.example.com/…/shop-api/pulls/2', focus: [.46, .66, 1.4], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.35, .822); ring(x, y, 215, 26, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      note(870, 110, 360, 100, ['a conversation,', 'on the line it is about'], { p: P(t, 2.6, 3.1), rot: .03 });
      note(880, 260, 340, 100, ['main asks for', 'an approval…'], { p: P(t, 3.6, 4.1), rot: -.03, fill: C.limeSoft });
      note(870, 410, 360, 90, ['…and a pipeline that passed'], { p: P(t, 4.6, 5.1), rot: .02, fill: C.cyanSoft });
      caption('Somebody reads it before it goes in: pull requests and protected branches.', t, .9, 8.0, { hl: 'before it goes in', size: 29 });
    } },
    { d: 8.0, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('deployments'), url: 'hub.example.com/…/shop-api/deployments', focus: [.42, .5, 1.4], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.256, .622); ring(x, y, 62, 30, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      note(870, 110, 360, 100, ['production waits', 'for a yes'], { p: P(t, 2.6, 3.1), rot: .03 });
      note(880, 260, 340, 100, ['it does not answer?', 'the old one comes back'], { p: P(t, 3.6, 4.1), rot: -.03, fill: C.limeSoft });
      note(870, 410, 360, 90, ['a preview for each pull request'], { p: P(t, 4.6, 5.1), rot: .02, fill: C.cyanSoft });
      caption('Then it goes to your servers, with zero downtime and a way back.', t, .9, 8.0, { hl: 'to your servers,', size: 31 });
    } },
    { d: 6.8, draw(t) {
      const cols = [['on your server', () => house(250, 260, 1.4, { p: P(t, .2, .7), roof: C.lime }), 'a copy only where you say'], ['hashed tokens', () => key(640, 250, 1.2, { p: P(t, .6, 1.1), fill: C.lime }), 'and a role on every request'], ['open source', () => doc(970, 160, 130, 170, { p: P(t, 1.0, 1.5), title: 'open', lines: 6 }), 'no seat, no price per user']];
      cols.forEach(([h, draw, sub], i) => { draw(); text(h, 250 + i * 390, 420, { font: F.title(32, 800), align: 'center', p: P(t, .5 + i * .4, 1.0 + i * .4) }); text(sub, 250 + i * 390, 465, { font: F.hand(30), align: 'center', c: C.ink2, p: P(t, .9 + i * .4, 1.6 + i * .4, E.lin) }); });
      caption('Self-hosted, open source, and no price per seat.', t, .9, 6.8, { hl: 'no price per seat.' });
    } },
    { d: 5.6, draw(t) { endCard(t, 'Your code. On your server.', 'open source · self-hosted · for PHP teams', { size: 58, ul: 'On your server.' }); } },
  ],
}, [S('project'), S('file'), S('commit'), S('pipeline-run'), S('pull-request'), S('deployments')]);
