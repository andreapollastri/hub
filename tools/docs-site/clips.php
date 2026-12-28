<?php

/**
 * The clips of the site: short scenes played over the real screenshots of docs/img/shots/ (assets/site.js).
 *
 * A shot: img (the screenshot), cam [scale, focus x, focus y] (the camera: 1 shows the whole width, the focus is
 * a fraction of the picture that the stage centres on), cur [x, y] (where the cursor goes, fractions of the
 * picture, or null), click (the cursor clicks), cap (the caption), ms (how long it lasts).
 *
 * Only the real screens of the application are in the clips: the pictures of the design preview (preview-…) are
 * not, so that nothing that is not built is shown in motion. When a screenshot is taken again and its layout moves,
 * check the clips that use it.
 */

return [
    'browse' => [
        'title' => 'Read the code',
        'sub' => 'Branches, last commits, highlighted files',
        'shots' => [
            ['img' => 'code', 'cam' => [1, .5, 0], 'cur' => [.61, .376], 'cap' => 'A repository: every file and folder, with the last commit that touched it.', 'ms' => 3000],
            ['img' => 'branches', 'cam' => [1.9, .26, .26], 'cur' => [.271, .298], 'click' => true, 'cap' => 'Every branch, names with slashes included.', 'ms' => 2800],
            ['img' => 'tree', 'cam' => [1.5, .4, .36], 'cur' => [.269, .464], 'click' => true, 'cap' => 'Open a folder: the same list, one level down.', 'ms' => 2800],
            ['img' => 'file', 'cam' => [1.3, .58, .6], 'cur' => [.55, .6], 'cap' => 'A file, with line numbers and syntax highlighting.', 'ms' => 3000],
            ['img' => 'code', 'cam' => [1.9, .8, .2], 'cur' => [.926, .142], 'click' => true, 'cap' => 'Download ZIP: the branch on screen, as an archive.', 'ms' => 2800],
            ['img' => 'code-dark', 'cam' => [1, .5, 0], 'cur' => null, 'cap' => 'Light or dark, as you prefer.', 'ms' => 2400],
        ],
    ],
    'git' => [
        'title' => 'Clone and push',
        'sub' => 'A token, an address, standard Git',
        'shots' => [
            ['img' => 'tokens', 'cam' => [1.6, .5, .4], 'cur' => [.555, .322], 'cap' => 'Settings › Access tokens: a name, and an expiration.', 'ms' => 3000],
            ['img' => 'token-new', 'cam' => [1.7, .55, .36], 'cur' => [.412, .428], 'click' => true, 'cap' => 'The token is shown once. Hub keeps only its hash.', 'ms' => 3200],
            ['img' => 'clone', 'cam' => [1.9, .5, .5], 'cur' => [.631, .556], 'click' => true, 'cap' => 'Clone: the HTTPS address of the repository, one click to copy.', 'ms' => 3000],
            ['img' => 'empty', 'cam' => [1.4, .42, .42], 'cur' => [.39, .356], 'cap' => 'An empty repository shows the commands of the first push.', 'ms' => 3000],
            ['img' => 'token-new', 'cam' => [1.7, .55, .9], 'cur' => [.717, .856], 'cap' => 'Each token says when it was last used. Revoke one, and it stops at once.', 'ms' => 3200],
        ],
    ],
    'edit' => [
        'title' => 'Fix it in the browser',
        'sub' => 'The web editor, a branch of its own',
        'shots' => [
            ['img' => 'file', 'cam' => [1.8, .8, .25], 'cur' => [.949, .212], 'click' => true, 'cap' => 'Edit, on any text file of a branch.', 'ms' => 2600],
            ['img' => 'editor', 'cam' => [1.35, .48, .55], 'cur' => [.45, .56], 'cap' => 'Change the file, with the same highlighting.', 'ms' => 3200],
            ['img' => 'commit', 'cam' => [1.5, .5, .75], 'cur' => [.585, .692], 'click' => true, 'cap' => 'Say what changed…', 'ms' => 2600],
            ['img' => 'commit', 'cam' => [1.7, .36, .85], 'cur' => [.216, .78], 'click' => true, 'cap' => '…and send it to a new branch, or straight to the current one.', 'ms' => 3200],
            ['img' => 'commit', 'cam' => [1.7, .36, .9], 'cur' => [.261, .914], 'click' => true, 'cap' => 'If somebody pushed in the meantime, nothing is overwritten.', 'ms' => 3200],
        ],
    ],
    'team' => [
        'title' => 'Projects and people',
        'sub' => 'One project per product, a role per person',
        'shots' => [
            ['img' => 'projects', 'cam' => [1, .5, 0], 'cur' => [.32, .36], 'cap' => 'Projects: one per product, client or team.', 'ms' => 2800],
            ['img' => 'new-project', 'cam' => [1.8, .5, .5], 'cur' => [.616, .674], 'cap' => 'A name, a description and the PHP stack. You become the owner.', 'ms' => 3200],
            ['img' => 'project', 'cam' => [1.4, .36, .36], 'cur' => [.33, .404], 'cap' => 'Its repositories, each with its default branch and its last push.', 'ms' => 3000],
            ['img' => 'project', 'cam' => [1.8, .82, .4], 'cur' => [.93, .51], 'cap' => 'Its members: reporter, developer, maintainer, owner.', 'ms' => 3000],
            ['img' => 'new-repository', 'cam' => [1.8, .5, .5], 'cur' => [.61, .654], 'cap' => 'A new repository, with a first README to clone it right away.', 'ms' => 3000],
        ],
    ],
];
