<?php

/**
 * The installation, step by step, for the terminal player of the home page:
 * what you type and what it prints. Steps: ['c' => command] typed, ['o' => line | [[text, class], …]] printed,
 * ['bar' => label, 'ms' => …] a progress bar, ['wait' => ms], ['ask' => question, 'a' => answer] a prompt typed into.
 */

return [
    [
        'label' => 'Clone',
        'text' => 'Get the code, on a server with PHP, Git and Node.',
        'title' => 'hub — clone',
        'script' => [
            ['c' => 'git clone -b platform https://github.com/andreapollastri/hub.git && cd hub'],
            ['o' => "Cloning into 'hub'…", 'd' => 300],
            ['o' => [['Receiving objects: 100%', 'dim'], [' done.', 'ok']], 'd' => 500],
        ],
    ],
    [
        'label' => 'Set up',
        'text' => 'Dependencies, <code>.env</code> and its key, the database and the interface, in one command.',
        'title' => 'hub — set up',
        'script' => [
            ['c' => 'composer run setup'],
            ['bar' => 'Installing dependencies from lock file', 'ms' => 1200],
            ['o' => [['INFO', 'ok'], ' Application key set successfully.'], 'd' => 300],
            ['bar' => 'Running migrations', 'ms' => 900],
            ['o' => [['✓', 'ok'], ' vite build — built in 5.2s'], 'd' => 300],
        ],
    ],
    [
        'label' => 'Start',
        'text' => 'Start it, open the address and register. Then a project, a repository and an access token, from the browser.',
        'title' => 'hub — start',
        'script' => [
            ['c' => 'php artisan serve'],
            ['o' => [['INFO', 'ok'], ' Server running on [', ['http://127.0.0.1:8000', 'key'], '].'], 'd' => 500],
            ['o' => [['  Press Ctrl+C to stop the server', 'dim']], 'd' => 200],
            ['wait' => 600],
        ],
    ],
    [
        'label' => 'Clone a repository',
        'text' => 'From your laptop: any user name, and the access token as the password.',
        'title' => 'laptop — clone',
        'script' => [
            ['c' => 'git clone https://hub.example.com/git/acme-shop/shop-api.git'],
            ['o' => "Cloning into 'shop-api'…", 'd' => 300],
            ['ask' => "Username for 'https://hub.example.com':", 'a' => 'andrea'],
            ['ask' => "Password for 'https://andrea@hub.example.com':", 'a' => '••••••••••••'],
            ['o' => [['Receiving objects: 100% (41/41)', 'dim'], [' done.', 'ok']], 'd' => 500],
        ],
    ],
    [
        'label' => 'Push',
        'text' => 'A branch, a commit, a push: the same Git as everywhere else.',
        'title' => 'shop-api — push',
        'script' => [
            ['c' => 'git switch -c fix/unpaid-refunds'],
            ['o' => "Switched to a new branch 'fix/unpaid-refunds'", 'd' => 300],
            ['c' => 'git commit -am "Refuse refunds on orders that were never paid"'],
            ['o' => [['[fix/unpaid-refunds 4c1e9d2]', 'key'], ' Refuse refunds on orders that were never paid'], 'd' => 300],
            ['c' => 'git push -u origin fix/unpaid-refunds'],
            ['o' => [['To https://hub.example.com/git/acme-shop/shop-api.git', 'dim']], 'd' => 500],
            ['o' => [[' * [new branch]      ', 'ok'], 'fix/unpaid-refunds -> fix/unpaid-refunds'], 'd' => 200],
        ],
    ],
];
