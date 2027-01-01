<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Repository storage
    |--------------------------------------------------------------------------
    |
    | Bare Git repositories live under this directory, grouped by the first
    | two characters of their storage key. It must be writable by the user
    | that runs PHP and should be included in your backups.
    |
    */

    'repositories_path' => env('HUB_REPOSITORIES_PATH', storage_path('app/repositories')),

    /*
    |--------------------------------------------------------------------------
    | Open registration
    |--------------------------------------------------------------------------
    |
    | When true, whoever reaches the sign-in page can create an account. Turn it
    | off on a server that others can reach: accounts are then created with
    | `php artisan hub:make-user`. The server installer turns it off unless you
    | ask for it.
    |
    */

    'registration' => filter_var(env('HUB_REGISTRATION', true), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Git binary
    |--------------------------------------------------------------------------
    */

    'git_binary' => env('HUB_GIT_BINARY', 'git'),

    /*
    |--------------------------------------------------------------------------
    | Largest file shown or edited in the browser, in bytes
    |--------------------------------------------------------------------------
    */

    'max_blob_bytes' => (int) env('HUB_MAX_BLOB_BYTES', 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Security scans
    |--------------------------------------------------------------------------
    |
    | Hub asks Packagist and npm for the known vulnerabilities of the packages
    | in the lock files of its repositories: it tells them the names of the
    | public ones, never of the private ones. False to ask nothing.
    |
    */

    'security' => [
        'advisories' => filter_var(env('HUB_SECURITY_ADVISORIES', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Directory entries that get a "last commit" lookup in the code browser
    |--------------------------------------------------------------------------
    */

    'tree_commit_lookups' => 100,

    /*
    |--------------------------------------------------------------------------
    | Second factor
    |--------------------------------------------------------------------------
    |
    | Ask everybody for a second factor or a passkey. Whoever has none can
    | still sign in, and finds only the page where to add one. Access tokens
    | and SSH keys go on working.
    |
    */

    'require_two_factor' => filter_var(env('HUB_REQUIRE_TWO_FACTOR', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Security log
    |--------------------------------------------------------------------------
    |
    | How many days its lines are kept. They hold names and IP addresses, so
    | keep them for as long as you need them and no more. 0 keeps them forever.
    |
    */

    'audit' => [
        'days' => (int) env('HUB_AUDIT_DAYS', 365),
    ],

    /*
    |--------------------------------------------------------------------------
    | Git over SSH
    |--------------------------------------------------------------------------
    |
    | "hub-admin ssh enable" prepares the server and turns it on. The user is
    | the one of the addresses (git@…), the host is the one of APP_URL unless
    | you give another. The command is what a key is allowed to run; the host
    | keys are read to show their fingerprints on the page of the SSH keys.
    |
    */

    'ssh' => [
        'enabled' => filter_var(env('HUB_SSH', false), FILTER_VALIDATE_BOOLEAN),
        'user' => env('HUB_SSH_USER', 'git'),
        'host' => env('HUB_SSH_HOST'),
        'port' => (int) env('HUB_SSH_PORT', 22),
        'command' => env('HUB_SSH_COMMAND', '/usr/local/lib/hub/ssh-serve'),
        'host_keys' => env('HUB_SSH_HOST_KEYS', '/etc/ssh/ssh_host_*_key.pub'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The API
    |--------------------------------------------------------------------------
    |
    | Requests a minute one person may make, all their tokens together.
    |
    */

    'api' => [
        'per_minute' => (int) env('HUB_API_PER_MINUTE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | The server
    |--------------------------------------------------------------------------
    |
    | On a server installed by installer/install.sh, hub-admin updates Hub. The
    | Updates page asks it through sudo and reads what it knows from the file.
    | Where they are missing, the page says that Hub was installed by hand.
    |
    */

    'server' => [
        'admin' => env('HUB_ADMIN_COMMAND', '/usr/local/bin/hub-admin'),
        'update_state' => env('HUB_UPDATE_STATE', '/var/lib/hub-update/state.json'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backups
    |--------------------------------------------------------------------------
    |
    | Where they go is set on the Backups page. This is the directory where the
    | zips are made and opened, one at a time: it needs room for twice the
    | largest repository.
    |
    */

    'backups' => [
        'path' => env('HUB_BACKUPS_PATH', storage_path('app/backups')),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | Hub calls the webhooks of a repository when a branch or a tag moves. It
    | calls https addresses on the public internet only: whoever manages a
    | repository chooses them, and the call leaves from this server. Turn
    | "allow_private" on when the servers to call are on your own network and
    | you trust everybody who can manage a repository.
    |
    */

    'webhooks' => [
        'allow_private' => filter_var(env('HUB_WEBHOOKS_ALLOW_PRIVATE', false), FILTER_VALIDATE_BOOLEAN),

        // Seconds a call may take.
        'timeout' => (int) env('HUB_WEBHOOKS_TIMEOUT', 10),

        // Events sent for one push at most (a push of many branches or tags).
        'max_refs_per_push' => 10,
    ],

    /*
    |--------------------------------------------------------------------------
    | Pipelines
    |--------------------------------------------------------------------------
    |
    | A repository with a .hub.yml file at its root gets a pipeline on every
    | push. Running a pipeline means running the code of the repository, so
    | pipelines are off until the server is ready for them: Docker installed,
    | and a queue worker on the "pipelines" queue (hub-admin pipelines enable
    | does both).
    |
    | The "docker" executor runs each job in a fresh container. The "local"
    | executor runs the commands on this machine, as the user of the worker,
    | with nothing between the code and the server: it is for developing Hub
    | itself and is refused in production.
    |
    */

    'pipelines' => [
        'enabled' => filter_var(env('HUB_PIPELINES', false), FILTER_VALIDATE_BOOLEAN),
        'executor' => env('HUB_PIPELINES_EXECUTOR', 'docker'),
        'file' => '.hub.yml',

        // Where the runs leave their artifacts, and the local executor its workspaces.
        'path' => env('HUB_PIPELINES_PATH', storage_path('app/pipelines')),

        // The PHP versions a .hub.yml may ask for, and the one used when it asks for none.
        'php_versions' => array_values(array_filter(array_map('trim', explode(',', (string) env('HUB_PIPELINES_PHP_VERSIONS', '8.2,8.3,8.4,8.5,8.6'))))),
        'default_php' => env('HUB_PIPELINES_DEFAULT_PHP', '8.4'),

        // The image of a job: %s is the PHP version. The default one is built on
        // this server from runner/Dockerfile the first time a version is needed.
        'image' => env('HUB_PIPELINES_IMAGE', 'hub-runner:php%s'),
        'docker_binary' => env('HUB_DOCKER_BINARY', 'docker'),
        'memory' => env('HUB_PIPELINES_MEMORY', '2g'),
        'cpus' => env('HUB_PIPELINES_CPUS', '2'),

        // Runs that go at the same time. Each job takes the memory and the processors above.
        'runs' => max(1, min(20, (int) env('HUB_PIPELINES_RUNS', 1))),

        // How long what a run leaves to be downloaded stays, when its file does not say, at most,
        // and the megabytes one run can leave.
        'artifact_days' => (int) env('HUB_PIPELINES_ARTIFACT_DAYS', 14),
        'artifact_days_max' => (int) env('HUB_PIPELINES_ARTIFACT_DAYS_MAX', 90),
        'artifact_mb' => (int) env('HUB_PIPELINES_ARTIFACT_MB', 500),

        // Seconds one step may take, and the most a step may write to its log.
        'step_timeout' => (int) env('HUB_PIPELINES_STEP_TIMEOUT', 1800),
        'max_log_bytes' => (int) env('HUB_PIPELINES_MAX_LOG_BYTES', 1024 * 1024),

        // Runs started by one push at most (a push of many branches or tags).
        'max_runs_per_push' => 10,

        // The services a .hub.yml may ask for: the image, what its container is
        // told, the command that says it is ready, and what the jobs are told.
        'services' => [
            'mariadb' => [
                'image' => env('HUB_PIPELINES_MARIADB_IMAGE', 'mariadb:11'),
                'env' => ['MARIADB_DATABASE' => 'hub', 'MARIADB_USER' => 'hub', 'MARIADB_PASSWORD' => 'hub', 'MARIADB_ROOT_PASSWORD' => 'hub'],
                'tmpfs' => '/var/lib/mysql',
                'ready' => ['healthcheck.sh', '--connect', '--innodb_initialized'],
                'job_env' => ['DB_CONNECTION' => 'mariadb', 'DB_HOST' => 'mariadb', 'DB_PORT' => '3306', 'DB_DATABASE' => 'hub', 'DB_USERNAME' => 'hub', 'DB_PASSWORD' => 'hub'],
            ],
            'mysql' => [
                'image' => env('HUB_PIPELINES_MYSQL_IMAGE', 'mysql:8.4'),
                'env' => ['MYSQL_DATABASE' => 'hub', 'MYSQL_USER' => 'hub', 'MYSQL_PASSWORD' => 'hub', 'MYSQL_ROOT_PASSWORD' => 'hub'],
                'tmpfs' => '/var/lib/mysql',
                'ready' => ['mysqladmin', 'ping', '-h', '127.0.0.1', '-uhub', '-phub', '--silent'],
                'job_env' => ['DB_CONNECTION' => 'mysql', 'DB_HOST' => 'mysql', 'DB_PORT' => '3306', 'DB_DATABASE' => 'hub', 'DB_USERNAME' => 'hub', 'DB_PASSWORD' => 'hub'],
            ],
            'postgres' => [
                'image' => env('HUB_PIPELINES_POSTGRES_IMAGE', 'postgres:17-alpine'),
                'env' => ['POSTGRES_DB' => 'hub', 'POSTGRES_USER' => 'hub', 'POSTGRES_PASSWORD' => 'hub'],
                'tmpfs' => '/var/lib/postgresql/data',
                'ready' => ['pg_isready', '-U', 'hub', '-d', 'hub'],
                'job_env' => ['DB_CONNECTION' => 'pgsql', 'DB_HOST' => 'postgres', 'DB_PORT' => '5432', 'DB_DATABASE' => 'hub', 'DB_USERNAME' => 'hub', 'DB_PASSWORD' => 'hub'],
            ],
            'redis' => [
                'image' => env('HUB_PIPELINES_REDIS_IMAGE', 'redis:7-alpine'),
                'env' => [],
                'tmpfs' => '/data',
                'ready' => ['redis-cli', 'ping'],
                'job_env' => ['REDIS_HOST' => 'redis', 'REDIS_PORT' => '6379'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Packages
    |--------------------------------------------------------------------------
    |
    | Hub is a Composer repository at /composer and an npm registry at /npm.
    | They serve the private packages of the projects and, for every other
    | name, a mirror of the public registry: a package is copied here the
    | first time a project asks for it, and no archive leaves this server
    | before it was scanned. The rules are edited under Packages, Rules.
    |
    */

    'packages' => [
        'enabled' => filter_var(env('HUB_PACKAGES', true), FILTER_VALIDATE_BOOLEAN),

        // Upstream documents and the archives of the mirrored versions.
        'path' => env('HUB_PACKAGES_PATH', storage_path('app/packages')),

        'composer' => [
            'upstream' => env('HUB_PACKAGES_COMPOSER_UPSTREAM', 'https://repo.packagist.org'),
            'advisories' => env('HUB_PACKAGES_COMPOSER_ADVISORIES', 'https://packagist.org/api/security-advisories/'),
            'malware' => env('HUB_PACKAGES_COMPOSER_MALWARE', 'https://repo.packagist.org/lists/all/summary.json'),
        ],

        'npm' => [
            'upstream' => env('HUB_PACKAGES_NPM_UPSTREAM', 'https://registry.npmjs.org'),
        ],

        // Seconds a mirror answers from what it has before it asks upstream again.
        'metadata_ttl' => (int) env('HUB_PACKAGES_METADATA_TTL', 300),

        // Seconds to wait for the public registry: for a document, and for an archive.
        'timeout' => (int) env('HUB_PACKAGES_TIMEOUT', 20),
        'download_timeout' => (int) env('HUB_PACKAGES_DOWNLOAD_TIMEOUT', 300),

        // The largest archive mirrored or published, and what one may unpack to.
        'max_archive_bytes' => (int) env('HUB_PACKAGES_MAX_ARCHIVE_BYTES', 200 * 1024 * 1024),
        'max_unpacked_bytes' => (int) env('HUB_PACKAGES_MAX_UNPACKED_BYTES', 1024 * 1024 * 1024),
        'max_files' => (int) env('HUB_PACKAGES_MAX_FILES', 60000),
        'max_publish_bytes' => (int) env('HUB_PACKAGES_MAX_PUBLISH_BYTES', 50 * 1024 * 1024),

        // Archives of GitHub are fetched without an account, which GitHub limits
        // per address. A token (no scope needed) raises the limit.
        'github_token' => env('HUB_PACKAGES_GITHUB_TOKEN'),

        // Hosts of archives that are known to be public. Any other host must
        // resolve to a public address before Hub connects to it.
        'known_hosts' => ['repo.packagist.org', 'packagist.org', 'registry.npmjs.org', 'api.github.com', 'codeload.github.com', 'gitlab.com', 'bitbucket.org'],

        'user_agent' => 'Hub (private registry; +https://hub.web.ap.it)',
    ],
];
