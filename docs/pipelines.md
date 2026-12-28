# Pipelines

A repository with a `.hub.yml` file at its root gets a pipeline on every push. Its stages run one after the other, each job in a fresh Docker container on your server, and the page of the run shows every step with what it printed.

![A pipeline that passed: its stages, its jobs, and the log of a step](img/shots/pipeline-run-1080.webp)

> **Pipelines are off until the server is ready for them.** They run the code of your repositories, so they need Docker and a runner: `sudo hub-admin pipelines enable` sets up both. [Production](production.md#pipelines) has the details, and [Security](security.md#pipelines) says what that means for the server.

## A first file

```yaml
php: 8.4

stages:
  build:
    - composer
    - npm: build
  test:
    - pest
  quality:
    - phpstan: { level: 8 }
    - pint
```

Commit it as `.hub.yml` at the root of the repository and push. The pipeline installs the dependencies, builds the front end, runs the tests, and checks the code: three stages, one after the other, and the first that fails stops the rest.

The format is Hub's own, and it is made for PHP: a stage is a list of steps, and a step is a name Hub knows, with a few options. It is not compatible with the workflow files of other platforms, on purpose.

## The file

| Key | What it is | Example |
| --- | --- | --- |
| `php` | The PHP version of the jobs, or a list of versions: every stage then runs once per version. Without it, 8.4. | `php: [8.3, 8.4]` |
| `services` | What runs beside every job: `mariadb`, `mysql`, `postgres`, `redis`. One database at most. | `services: [mariadb, redis]` |
| `secrets` | The [secrets](#secrets) of the project the steps get as environment variables | `secrets: [STRIPE_KEY]` |
| `env` | Variables of your own, for every step | `env: { APP_ENV: testing }` |
| `stages` | The stages, in the order they run. Each one is a list of [steps](#steps). The names are yours. | see above |
| `schedule` | When it runs by itself: see [by the clock](#by-the-clock) | `schedule: 0 3 * * *` |
| `artifacts` | What stays to be [downloaded](#artifacts) after the run | `artifacts: { app: dist/app.zip }` |
| `deploy` | Read and checked, and **not run yet**: see [what is not there yet](#what-is-not-there-yet) | |

A file with a mistake does not fail in silence: the push still gets a run, already failed, that lists every problem found in the file.

## Steps

| Step | What it runs, and its options |
| --- | --- |
| `composer` | `composer install`, without questions or progress bars. `dev: false` leaves out the development packages; `scripts: false` skips the Composer scripts. |
| `npm` | `npm ci`, then the scripts of `package.json` you name: `npm: build`, or `npm: [lint, build]`. |
| `pest` | `vendor/bin/pest`, with its [results](#test-results-and-remarks) on the page of the run. `parallel: true` runs the tests in parallel; `min_coverage: 80` fails under that percentage of coverage. |
| `phpunit` | `vendor/bin/phpunit`, with its results too. `testsuite: Unit` runs one suite. |
| `phpstan` | `vendor/bin/phpstan analyse`. `level: 8` sets the level (0 to 10, or `max`); `memory: 2G` gives it more memory. |
| `pint` | `vendor/bin/pint --test`: fails if the code style is off, and changes nothing. |
| `composer-audit` | `composer audit`: fails on a known vulnerability in a dependency. `dev: false` leaves out the development packages. |
| `checkpoint` | `php artisan checkpoint:scan`, the scan of [Checkpoint](https://checkpoint.web.ap.it/): the project must require it. It looks deeper than the [scans Hub makes by itself](security-scans.md). `fail_on: warning` fails on warnings too; `only` and `skip` take a list of checks. |
| `run` | A command of your own: `run: php artisan about`. It can have a name of its own, as below. |

Options go between braces: `- pest: { parallel: true, min_coverage: 80 }`. A `run` step with a name is written the same way, and its command can take several lines with YAML's `|`: it stops at the first line that fails.

```yaml
stages:
  test:
    - run:
        name: Migrate and seed
        command: |
          cp .env.ci .env
          php artisan migrate --seed
    - pest
```

## How a run goes

- **Stages run in the order of the file.** Each stage is one job per PHP version: with `php: [8.3, 8.4]` and three stages, six jobs.
- **A job is a fresh container** from the image of its PHP version, with the services beside it. Its steps run one after the other in that container.
- **A step that fails ends its job**, and a stage with a failed job ends the run: the stages after it are skipped. The other PHP versions of the same stage still run, so you see whether it fails everywhere.
- **The workspace is shared between the stages** of a run on the same PHP version: what `build` leaves (`vendor/`, `node_modules/`, a compiled front end) is there for `test`. It is removed when the run ends.
- **The workspace holds the files of the commit, without the Git history**: there is no `.git` directory in it.
- **The caches of Composer and npm are kept from run to run**, one set per project.

A run is *queued*, then *running*, then *passed*, *failed* or *canceled*. One run goes at a time and the others wait their turn, until you say otherwise: `sudo hub-admin pipelines runs 3` lets three go together. Each job can take the memory and the processors of [the settings](#settings), so size the number for the server.

### What a step finds

| Variable | Value |
| --- | --- |
| `CI`, `HUB` | `true` |
| `HUB_RUN` | The number of the run |
| `HUB_COMMIT` | The full id of the commit |
| `HUB_REF`, `HUB_REF_TYPE` | The branch or tag (`main`, `v1.2.0`), and `branch` or `tag` |
| `HUB_STAGE`, `HUB_PHP` | The stage and the PHP version of the job |
| `HUB_REPOSITORY` | `project/repository` |
| `HUB_REPORTS` | A directory for the [reports](#test-results-and-remarks) of the step |
| `HUB_TOKEN` | A token for the time of the run: it clones the repositories of the project (as the password, with any user name), and installs and publishes its [packages](packages.md#in-a-pipeline). Composer and npm have it already |

Plus the variables of the [services](#services), your `env`, and the secrets the file lists. Nothing of Hub's own environment reaches a step: not its key, not its database.

### Limits

A step has 30 minutes, and its log stops at 1 MB (the end is what is kept on the page; the whole log can be downloaded). A job has 2 GB of memory and 2 processors. All four can be changed in [the settings](#settings).

## What starts a run

- **A push**, for every branch and tag it creates or moves (10 runs per push at most)
- **A commit from the web editor**
- **Run pipeline**, on the Pipelines page of the repository: pick a branch
- **Re-run**, on the page of a run: the same commit again, with the secrets of now
- **The clock**, for the times the file asks for

A commit whose message contains `[skip ci]` starts nothing when it is pushed. A commit without a `.hub.yml` starts nothing either.

Everybody in the project sees the runs and their logs. Developers, maintainers and owners can start, cancel and re-run them: the same people who can push.

![The pipelines of a repository: each run with its status, commit, branch, trigger and duration](img/shots/pipelines-1080.webp)

When a step fails, the page opens on it:

![A failed run: the stage that failed, the step, its exit code and its log](img/shots/pipeline-failed-1080.webp)

### By the clock

```yaml
schedule: 0 3 * * *          # every night at three, UTC
```

The five fields are the ones of cron. A list has more times, each with a branch and a time zone of its own:

```yaml
schedule:
  - 0 3 * * *
  - { cron: "30 8 * * 1", branch: develop, timezone: Europe/Rome }
```

Hub reads the times from the file of the **default branch**, whatever branch they run, and the Pipelines page says when the next one is. Two runs are at least ten minutes apart. A time that comes while the last scheduled run is still going is skipped, and so are the ones that passed while the server was off: it runs once, not once for each.

## Test results and remarks

The page of a run shows how the tests went and what the checks say, without opening a log: the tests that failed, with their message and the line that did not hold, and the remarks of PHPStan, Pint and Checkpoint.

![The results of a run: the test that failed, with its message, and a remark of Pint](img/shots/pipeline-results-1080.webp)

On a [pull request](pull-requests.md) the same remarks stand next to the lines they are about.

The `pest`, `phpunit`, `phpstan`, `pint` and `checkpoint` steps need nothing for this. A `run` step has two ways to say as much:

- **A report** in the directory `$HUB_REPORTS`: any `.xml` file in the format of JUnit (test results) or of Checkstyle (remarks), which nearly every tool can write.
- **A line in the log**, as on GitHub: `::error file=app/Order.php,line=12::What is wrong`. It can be `error`, `warning` or `notice`.

```yaml
stages:
  test:
    - run: { name: Vitest, command: npx vitest run --reporter=default --reporter=junit --outputFile.junit="$HUB_REPORTS/vitest.xml" }
```

A remark fails nothing: the exit code of the step does. A step keeps 100 of them.

## Artifacts

```yaml
artifacts:
  app: dist/app.zip
  coverage: [coverage/, clover.xml]
  screenshots: { paths: [tests/Browser/screenshots/], days: 3 }
```

When the run ends, **also when it failed**, Hub takes these paths out of the workspace and everybody in the project can download them from the page of the run. One file is downloaded as it is, more of them as a `.tar.gz`. `*` stands for any name in a directory. With several PHP versions there is one for each.

They stay for 14 days, or for the `days` you write (90 at most), and one run can leave 500 MB. A path that matches nothing is written on the page of the run, and fails nothing. Artifacts are not in the [backups](backups.md).

## Webhooks

A [webhook](webhooks.md#pipelines-and-pull-requests) of the repository can hear of pipelines: it is called when one starts and when it is over, with its state.

## Services

| Service | Image | Where the job finds it |
| --- | --- | --- |
| `mariadb` | `mariadb:11` | `DB_CONNECTION=mariadb`, `DB_HOST=mariadb`, `DB_PORT=3306`, `DB_DATABASE=hub`, `DB_USERNAME=hub`, `DB_PASSWORD=hub` |
| `mysql` | `mysql:8.4` | The same, with `DB_CONNECTION=mysql` and `DB_HOST=mysql` |
| `postgres` | `postgres:17-alpine` | `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_PORT=5432`, and the same database, user and password |
| `redis` | `redis:7-alpine` | `REDIS_HOST=redis`, `REDIS_PORT=6379` |

A service starts empty before the job and is thrown away after it. Its data is kept in memory, so it is fast and nothing is left on disk. The variables are the ones a Laravel application reads, so the tests find the database without a line of configuration; your `env` can override any of them.

## Secrets

A secret is a value the pipelines of a project need and its repositories must not contain: an API key, a licence, a password.

![The secrets of a project: their names, who set them and when, and the form to add one](img/shots/secrets-1080.webp)

**Project › Secrets**, for owners and maintainers. A secret has a name, in capital letters (`STRIPE_KEY`), and a value. The value is stored encrypted with the key of the application and is never shown again, there or anywhere else: it can be replaced or deleted.

A pipeline gets the secrets its file lists, as environment variables:

```yaml
secrets: [STRIPE_KEY]

stages:
  test:
    - pest
```

A secret the project does not have stops the run before it starts, and the run says which one is missing.

The value of a secret is replaced with `••••••` in the logs. That is a courtesy, not a wall: **whoever can push to a repository of the project can write a step that uses a secret**, and can make it leave the job. Give a secret the narrowest rights it can have, and a test key where a test key will do.

## The image

A job runs in `hub-runner:php<version>`, an image Hub builds on your server from `runner/Dockerfile`: the PHP version with the extensions Laravel applications use (bcmath, exif, gd, intl, pcntl, pcov, pdo_mysql, pdo_pgsql, pdo_sqlite, redis, sockets, zip), Composer, Node 22 with npm, and Git. Steps run as an ordinary user, not as root.

The image of a version is built the first time a pipeline asks for it, which takes a few minutes, once. To build it beforehand:

```sh
sudo hub-admin pipelines build 8.3 8.4
```

For what your projects need beyond that (another extension, a system package), change `runner/Dockerfile` and build again, or set `HUB_PIPELINES_IMAGE` to an image of your own.

## Settings

In `.env`, followed by `sudo hub-admin artisan optimize` and `sudo systemctl restart hub-runner`:

| Setting | Default | What it is |
| --- | --- | --- |
| `HUB_PIPELINES` | `false` | Whether pipelines run. `hub-admin pipelines enable` sets it. |
| `HUB_PIPELINES_PHP_VERSIONS` | `8.2,8.3,8.4,8.5` | The versions a `.hub.yml` may ask for |
| `HUB_PIPELINES_DEFAULT_PHP` | `8.4` | The version of a file that names none |
| `HUB_PIPELINES_IMAGE` | `hub-runner:php%s` | The image of a job; `%s` is the PHP version. An image that is not Hub's own is pulled, not built. |
| `HUB_PIPELINES_MEMORY`, `HUB_PIPELINES_CPUS` | `2g`, `2` | The memory and the processors of a job |
| `HUB_PIPELINES_STEP_TIMEOUT` | `1800` | The seconds a step may take |
| `HUB_PIPELINES_MAX_LOG_BYTES` | `1048576` | The most a step may write to its log |
| `HUB_PIPELINES_RUNS` | `1` | The runs that go at the same time. `hub-admin pipelines runs` sets it. |
| `HUB_PIPELINES_ARTIFACT_DAYS`, `HUB_PIPELINES_ARTIFACT_DAYS_MAX` | `14`, `90` | The days an artifact stays when the file does not say, and at most |
| `HUB_PIPELINES_ARTIFACT_MB` | `500` | The megabytes one run can leave |
| `HUB_PIPELINES_EXECUTOR` | `docker` | `local` runs the steps on the machine itself, with nothing in between. It is for working on Hub, and it is refused in production. |

## What is not there yet

- **Deployments.** The `deploy:` section of the file is read and checked, so a file written today will not need to change, and nothing is deployed: [releases decided by Hub](cipi.md#hub-in-charge-of-the-release) are designed, not built. A push can deploy already, [with a webhook](cipi.md). The page of a run says so.
- **Runners on other machines**: the jobs run on the server Hub is on. Size it for them.

The [roadmap](roadmap.md) says what comes next.
