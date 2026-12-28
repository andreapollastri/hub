/* Who else has a copy of your code? A directory and a database on your server, hashed tokens, a role on every request. */
const S = (n) => '/docs/img/shots/' + n + '.webp';
boot({
  scenes: [
    { d: 4.8, draw(t) {
      heading('Who else has a copy', 640, 280, t, .3, { size: 76, ul: false });
      heading('of your code?', 640, 370, t, .8, { size: 76, ul: 'your code?' });
      text('three things to ask of the place it lives in', 640, 450, { font: F.hand(40), align: 'center', c: C.ink2, p: P(t, 1.8, 2.8, E.lin) });
    } },
    { d: 8.0, draw(t) {
      cloud(330, 190, 1.9, { p: P(t, .1, .6) });
      ['code', 'history', 'who reads it'].forEach((n, i) => folder(150 + i * 125, 140 + (i % 2) * 26, 118, 76, { p: P(t, .7 + i * .3, 1.1 + i * .3), fill: [C.amberSoft, C.cyanSoft, C.pinkSoft][i], label: n, font: F.mono(13, 700) }));
      text('a hosted platform', 330, 340, { font: F.title(30, 800), align: 'center', p: P(t, 1.2, 1.7) });
      note(720, 100, 300, 100, ['their servers'], { p: P(t, 2.2, 2.7), rot: -.03, fill: C.pinkSoft, size: 34 });
      note(900, 240, 300, 100, ['their terms'], { p: P(t, 3.0, 3.5), rot: .03, fill: C.amberSoft, size: 34 });
      note(720, 380, 300, 100, ['their price list'], { p: P(t, 3.8, 4.3), rot: -.02, fill: C.cyanSoft, size: 34 });
      caption('On a hosted platform your code, and who reads it, live on their servers.', t, .9, 8.0, { hl: 'their servers.', size: 30 });
    } },
    { d: 8.2, draw(t) {
      house(230, 260, 1.5, { p: P(t, .1, .6), roof: C.lime });
      server(470, 150, 200, 230, { p: P(t, .5, 1.0), mood: 'happy' }); brandMark(570, 130, .55, { p: P(t, .9, 1.3) });
      text('your server', 570, 440, { font: F.title(30, 800), align: 'center', p: P(t, 1.0, 1.5) });
      folder(795, 130, 160, 104, { p: P(t, 1.8, 2.2), fill: C.limeSoft, label: 'repositories', font: F.mono(17, 700) });
      db(1080, 185, 1.4, { p: P(t, 2.4, 2.8) });
      text('a directory', 875, 290, { font: F.hand(34), align: 'center', c: C.ink2, p: P(t, 2.2, 2.9, E.lin) });
      text('a database', 1080, 290, { font: F.hand(34), align: 'center', c: C.ink2, p: P(t, 2.8, 3.5, E.lin) });
      chip(975, 370, 'no telemetry', { p: P(t, 3.8, 4.2), align: 'center', size: 22, fill: C.card, icon: 'check' });
      chip(975, 432, 'nothing loaded from other servers', { p: P(t, 4.4, 4.8), align: 'center', size: 22, fill: C.card, icon: 'check' });
      caption('With Hub they live in a directory and a database, on your server.', t, .9, 8.2, { hl: 'on your server.', size: 31 });
    } },
    { d: 8.2, draw(t) {
      const map = screen(60, 70, 760, 490, { p: P(t, .1, .5), img: S('token-new'), url: 'hub.example.com/settings/tokens', focus: [.6, .38, 1.7], k: P(t, .8, 1.9) });
      if (t > 2.2) { const [x, y] = map(.555, .372); ring(x, y, 250, 34, { p: P(t, 2.2, 2.9), c: C.limeInk }); }
      note(870, 110, 360, 100, ['shown once'], { p: P(t, 2.6, 3.1), rot: .03, fill: C.limeSoft, size: 34 });
      note(880, 250, 340, 110, ['only a hash', 'in the database'], { p: P(t, 3.6, 4.1), rot: -.03 });
      note(870, 410, 360, 100, ['expires · revoked', 'in one click'], { p: P(t, 4.6, 5.1), rot: .02, fill: C.cyanSoft });
      caption('Access tokens are shown once, and stored as hashes.', t, .9, 8.2, { hl: 'stored as hashes.' });
    } },
    { d: 8.2, draw(t) {
      shield(640, 250, 1.5, { p: P(t, .1, .6), fill: C.limeSoft });
      text('a role, checked on every request', 640, 420, { font: F.title(30, 800), align: 'center', p: P(t, .8, 1.3) });
      person(170, 250, .9, { p: P(t, 1.2, 1.7), hair: 'short', shirt: C.cyan, mood: 'happy' });
      chip(170, 420, 'developer', { p: P(t, 1.6, 2.0), align: 'center', size: 20, font: F.mono(19, 700), fill: C.limeSoft });
      arrow(270, 250, 540, 250, { p: P(t, 2.0, 2.6), c: C.limeInk }); check(405, 215, 1.0, { p: P(t, 2.6, 3.0), c: C.limeInk });
      thief(1110, 250, .9, { p: P(t, 3.2, 3.7) });
      chip(1110, 420, 'not a member', { p: P(t, 3.6, 4.0), align: 'center', size: 20, font: F.mono(19, 700), fill: C.card });
      arrow(1010, 250, 740, 250, { p: P(t, 4.0, 4.6), c: C.red }); cross(875, 215, 1.0, { p: P(t, 4.6, 5.0) });
      text('404 — not found', 875, 310, { font: F.mono(24, 700), align: 'center', c: C.red, p: P(t, 5.0, 5.5) });
      caption('From the browser and from Git: to outsiders, a project does not exist.', t, .9, 8.2, { hl: 'does not exist.', size: 30 });
    } },
    { d: 7.6, draw(t) {
      doc(230, 160, 220, 290, { p: P(t, .1, .6), title: 'GDPR', lines: 8 });
      text('you are the controller', 800, 200, { font: F.title(34, 800), align: 'center', p: P(t, .8, 1.3) });
      text('and Hub adds no vendor in between', 800, 250, { font: F.hand(36), align: 'center', c: C.ink2, p: P(t, 1.3, 2.1, E.lin) });
      ['a name', 'an email address', 'sessions', 'tokens'].forEach((l, i) => chip([536, 724, 921, 1064][i], 335, l, { p: P(t, 2.4 + i * .35, 2.8 + i * .35), align: 'center', size: 22, fill: i === 1 ? C.limeSoft : C.card }));
      text('what Hub holds about a person, in your database', 800, 410, { font: F.hand(32), align: 'center', c: C.ink2, p: P(t, 3.6, 4.3, E.lin) });
      text('delete an account: its roles and tokens go with it', 800, 475, { font: F.hand(32), align: 'center', c: C.limeInk, p: P(t, 4.6, 5.4, E.lin) });
      caption('For the GDPR you are the controller, with no vendor in between.', t, .9, 7.6, { hl: 'no vendor in between.', size: 31 });
    } },
    { d: 5.4, draw(t) { endCard(t, 'Your code stays home.', 'self-hosted · hashed tokens · no telemetry', { size: 58, ul: 'stays home.' }); } },
  ],
}, [S('token-new')]);
