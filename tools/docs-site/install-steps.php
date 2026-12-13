<?php

/**
 * The installation, step by step, for the terminal player of the home page:
 * what you type and what it prints. Steps: ['c' => command] typed, ['o' => line | [[text, class], …]] printed,
 * ['bar' => label, 'ms' => …] a progress bar, ['wait' => ms], ['ask' => question, 'a' => answer] a prompt typed into.
 */

return [
    [
        'label' => 'Install',
        'text' => 'One command on a fresh Ubuntu server, as root. It asks for the domain and the first account, and shows the DNS record to create.',
        'title' => 'server — install',
        'script' => [
            ['c' => 'wget -qO- https://raw.githubusercontent.com/andreapollastri/hub/refs/heads/platform/installer/install.sh | sudo bash'],
            ['o' => [['==> 1/4 · The domain', 'key']], 'd' => 300],
            ['ask' => 'Domain (for example hub.example.com):', 'a' => 'hub.example.com'],
            ['o' => [['==> 2/4 · DNS', 'key']], 'd' => 200],
            ['o' => [['    hub.example.com    A    203.0.113.10', 'dim']], 'd' => 200],
            ['o' => [['    ✓', 'ok'], ' hub.example.com resolves to 203.0.113.10'], 'd' => 400],
            ['o' => [['==> 3/4 · The first account', 'key']], 'd' => 200],
            ['ask' => 'Name:', 'a' => 'Andrea Pollastri'],
            ['ask' => 'Email:', 'a' => 'andrea@example.com'],
            ['o' => [['==> 4/4 · Who can register', 'key']], 'd' => 200],
            ['ask' => 'Let anyone who reaches the site register? [y/N]:', 'a' => 'n'],
            ['ask' => 'Saved them? Install now? [Y/n]:', 'a' => 'y'],
            ['bar' => 'Packages: nginx, PHP, Git, Node', 'ms' => 1400],
            ['bar' => 'Building the interface', 'ms' => 1200],
            ['o' => [['    ✓', 'ok'], ' certificate for hub.example.com in place; it renews by itself'], 'd' => 400],
            ['o' => [['==> Hub is installed', 'ok']], 'd' => 300],
        ],
    ],
    [
        'label' => 'Sign in',
        'text' => 'Open the address, sign in with the account you made, and create a project, a repository and an access token from the browser. <code>hub-admin</code> looks after the rest.',
        'title' => 'server — hub-admin',
        'script' => [
            ['c' => 'sudo hub-admin status'],
            ['o' => 'Address        https://hub.example.com (answers)', 'd' => 200],
            ['o' => 'Certificate    until Mar 13 2027', 'd' => 100],
            ['o' => 'Registration   closed', 'd' => 100],
            ['o' => ['nginx          ', ['active', 'ok']], 'd' => 100],
            ['o' => ['php-fpm        ', ['active', 'ok']], 'd' => 100],
            ['o' => 'Backups        7 in /var/backups/hub', 'd' => 100],
            ['wait' => 500],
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
    [
        'label' => 'Update',
        'text' => 'It backs up first and builds the new version aside: the one that runs is not touched until the build is done. Nothing updates by itself: you decide when.',
        'title' => 'server — update',
        'script' => [
            ['c' => 'sudo hub-admin update'],
            ['o' => [['==> Backup', 'key']], 'd' => 300],
            ['o' => '    Backup written: /var/backups/hub/hub-20261213-031700.tar.gz', 'd' => 400],
            ['o' => [['==> Building Hub', 'key']], 'd' => 200],
            ['bar' => 'Aside, in /opt/hub/next', 'ms' => 1500],
            ['o' => [['==> Switching to it', 'key']], 'd' => 400],
            ['o' => [['    ✓', 'ok'], ' Hub answers, and the interface is served'], 'd' => 300],
        ],
    ],
];
