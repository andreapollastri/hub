<?php

/**
 * The clips of the site: short scenes played over the real screenshots of docs/img/shots/ (assets/site.js).
 *
 * A shot: img (the screenshot), cam [scale, focus x, focus y] (the camera: 1 shows the whole width, the focus is
 * a fraction of the picture that the stage centres on), cur [x, y] (where the cursor goes, fractions of the
 * picture, or null), click (the cursor clicks), cap (the caption), ms (how long it lasts).
 *
 * Only the real screens of the application are in the clips. When a screenshot is taken again and its layout moves,
 * check the clips that use it.
 */

return [
    'browse' => [
        'title' => 'Read the code',
        'sub' => 'Branches, last commits, highlighted files',
        'shots' => [
            ['img' => 'code', 'cam' => [1, .5, 0], 'cur' => [.6, .53], 'cap' => 'A repository: every file and folder, with the last commit that touched it.', 'ms' => 3000],
            ['img' => 'branches', 'cam' => [1.6, .3, .36], 'cur' => [.27, .361], 'click' => true, 'cap' => 'Every branch, names with slashes included.', 'ms' => 2800],
            ['img' => 'tree', 'cam' => [1.5, .4, .36], 'cur' => [.263, .527], 'click' => true, 'cap' => 'Open a folder: the same list, one level down.', 'ms' => 2800],
            ['img' => 'file', 'cam' => [1.3, .58, .6], 'cur' => [.55, .6], 'cap' => 'A file, with line numbers and syntax highlighting.', 'ms' => 3000],
            ['img' => 'code', 'cam' => [1.9, .8, .2], 'cur' => [.926, .142], 'click' => true, 'cap' => 'Download ZIP: the branch on screen, as an archive.', 'ms' => 2800],
            ['img' => 'code-dark', 'cam' => [1, .5, 0], 'cur' => null, 'cap' => 'Light or dark, as you prefer.', 'ms' => 2400],
        ],
    ],
    'git' => [
        'title' => 'Clone and push',
        'sub' => 'HTTPS or SSH, step by step',
        'shots' => [
            ['img' => 'clone', 'cam' => [1.7, .5, .45], 'cur' => [.427, .458], 'click' => true, 'cap' => 'Clone has the steps in order, and makes the token on the spot.', 'ms' => 3400],
            ['img' => 'clone', 'cam' => [1.9, .5, .62], 'cur' => [.65, .592], 'click' => true, 'cap' => 'Copy the command. Git asks for a password: it is the token.', 'ms' => 3200],
            ['img' => 'clone-ssh', 'cam' => [1.9, .5, .5], 'cur' => [.65, .643], 'click' => true, 'cap' => 'Prefer SSH? Add your key once, and Git asks for nothing.', 'ms' => 3200],
            ['img' => 'token-new', 'cam' => [1.6, .5, .3], 'cur' => [.7, .134], 'click' => true, 'cap' => 'For a script or a server: say what the token is for. It is shown once.', 'ms' => 3400],
            ['img' => 'empty', 'cam' => [1.4, .42, .42], 'cur' => [.42, .42], 'cap' => 'An empty repository shows the commands of the first push.', 'ms' => 3000],
        ],
    ],
    'edit' => [
        'title' => 'Fix it in the browser',
        'sub' => 'The web editor, a branch of its own',
        'shots' => [
            ['img' => 'file', 'cam' => [1.8, .8, .25], 'cur' => [.949, .273], 'click' => true, 'cap' => 'Edit, on any text file of a branch.', 'ms' => 2600],
            ['img' => 'editor', 'cam' => [1.35, .48, .55], 'cur' => [.5, .62], 'cap' => 'Change the file, with the same highlighting.', 'ms' => 3200],
            ['img' => 'commit', 'cam' => [1.5, .5, .75], 'cur' => [.42, .643], 'click' => true, 'cap' => 'Say what changed…', 'ms' => 2600],
            ['img' => 'commit', 'cam' => [1.7, .36, .85], 'cur' => [.216, .75], 'click' => true, 'cap' => '…and send it to a new branch. This one is protected, so nothing goes straight into it.', 'ms' => 3200],
            ['img' => 'commit', 'cam' => [1.7, .36, .9], 'cur' => [.261, .914], 'click' => true, 'cap' => 'The pull request is next. And if somebody pushed in the meantime, nothing is overwritten.', 'ms' => 3200],
        ],
    ],
    'review' => [
        'title' => 'Review it',
        'sub' => 'Pull requests and protected branches',
        'shots' => [
            ['img' => 'pull-requests', 'cam' => [1, .5, 0], 'cur' => [.317, .495], 'click' => true, 'cap' => 'What waits to go in: who proposes it, from which branch, and how its pipeline went.', 'ms' => 3400],
            ['img' => 'pull-request', 'cam' => [1.5, .42, .66], 'cur' => [.36, .823], 'cap' => 'A question stays on the line it is about.', 'ms' => 3400],
            ['img' => 'pull-request-changes', 'cam' => [1.35, .6, .7], 'cur' => [.52, .739], 'cap' => 'The changes, file by file. Point at a line to say something about it.', 'ms' => 3400],
            ['img' => 'branch-rules', 'cam' => [1.6, .42, .4], 'cur' => [.35, .374], 'cap' => 'The rules of a branch: only pull requests, an approval, and a pipeline that passed.', 'ms' => 3600],
            ['img' => 'pull-request-merge', 'cam' => [1.6, .36, .5], 'cur' => [.32, .467], 'cap' => 'Hub says what is missing. When nothing is, one button merges it.', 'ms' => 3600],
        ],
    ],
    'ship' => [
        'title' => 'Ship it',
        'sub' => 'From a pipeline to production, and back',
        'shots' => [
            ['img' => 'pipeline-run', 'cam' => [1.2, .55, .2], 'cur' => [.62, .185], 'cap' => 'The pipeline passed: every stage, with what it printed.', 'ms' => 3000],
            ['img' => 'deployments', 'cam' => [1.6, .34, .5], 'cur' => [.256, .622], 'click' => true, 'cap' => 'Production waits for a person. Approve, and the commit goes out.', 'ms' => 3600],
            ['img' => 'deployments', 'cam' => [1.6, .55, .5], 'cur' => [.53, .581], 'cap' => 'On staging a release did not answer, and the one before came back.', 'ms' => 3400],
            ['img' => 'deployment', 'cam' => [1.4, .5, .66], 'cur' => [.29, .667], 'cap' => 'Every step of it, with what the server said.', 'ms' => 3400],
            ['img' => 'deployments', 'cam' => [1.6, .8, .35], 'cur' => [.82, .409], 'cap' => 'And every open pull request has a preview, at an address of its own.', 'ms' => 3400],
        ],
    ],
    'team' => [
        'title' => 'Projects and people',
        'sub' => 'One project per product, a role per person',
        'shots' => [
            ['img' => 'projects', 'cam' => [1, .5, 0], 'cur' => [.32, .36], 'cap' => 'Projects: one per product, client or team.', 'ms' => 2800],
            ['img' => 'new-project', 'cam' => [1.8, .5, .5], 'cur' => [.616, .674], 'cap' => 'A name, a description and the PHP stack. You become the owner.', 'ms' => 3200],
            ['img' => 'project', 'cam' => [1.4, .36, .36], 'cur' => [.33, .437], 'cap' => 'Its repositories, each with its default branch and its last push.', 'ms' => 3000],
            ['img' => 'project', 'cam' => [1.8, .82, .4], 'cur' => [.93, .51], 'cap' => 'Its members: reporter, developer, maintainer, owner.', 'ms' => 3000],
            ['img' => 'new-repository', 'cam' => [1.8, .5, .5], 'cur' => [.61, .654], 'cap' => 'A new repository, with a first README to clone it right away.', 'ms' => 3000],
        ],
    ],
];
