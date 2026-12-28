/* Product demo: install Hub, clone a repository with a token, push a branch — and what a reporter gets */
bootDemo({
  "kicker": "Demo · Terminal",
  "title": "Install it, clone, push",
  "sub": "The real commands, start to finish.",
  "cta": "hub.web.ap.it/docs/installation",
  "points": ["One command sets Hub up", "Any user name, a token as the password", "A reporter reads, a developer pushes"],
  "chapters": [
    { "term": "install", "label": "Install Hub", "short": "Install", "sub": "Clone it, set it up, start it", "notes": [[5.0, "Dependencies, .env and its key, the database and the interface."]] },
    { "term": "clone", "label": "Clone and push", "short": "Push", "sub": "Standard Git over HTTPS", "speed": 1.1, "notes": [[4.2, "The password is an access token: shown once, stored as a hash."]] },
    { "term": "reporter", "label": "A reporter cannot push", "short": "Roles", "sub": "The same roles as in the browser", "notes": [[3.6, "Hub checks the role on every Git request."]] }
  ]
});
