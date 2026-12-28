/* Product demo: the real interface, from a project to a commit made in the browser */
bootDemo({
  "kicker": "Demo · Web interface",
  "title": "Fix it, review it, ship it",
  "sub": "The real screens, on the demo data: about two minutes.",
  "cta": "hub.web.ap.it/docs/installation",
  "points": ["Projects with a role for each person", "A web editor, and pull requests with rules", "Releases that wait for a yes, and go back"],
  "chapters": [
    { "clip": "team", "label": "Projects and people", "sub": "One project per product, a role per person", "short": "Projects", "pick": [0, 1, 2, 3] },
    { "clip": "git", "label": "Clone and push", "sub": "A token, an address, standard Git", "short": "Git", "pick": [0, 1, 2, 3] },
    { "clip": "browse", "label": "Read the code", "sub": "Branches, last commits, highlighted files", "short": "Code", "pick": [0, 1, 2, 3, 4] },
    { "clip": "edit", "label": "Fix it in the browser", "sub": "The web editor, a branch of its own", "short": "Editor", "pick": [0, 1, 2, 3, 4] },
    { "clip": "review", "label": "Review it", "sub": "Pull requests and protected branches", "short": "Review", "pick": [0, 1, 3, 4] },
    { "clip": "ship", "label": "Ship it", "sub": "From a pipeline to production, and back", "short": "Ship", "pick": [0, 1, 2, 3] }
  ]
});
