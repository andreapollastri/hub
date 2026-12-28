# Roadmap

Hub is being built in the open, one block at a time. This page is the plain list: what works today, what comes next, and what is still a design.

## Built

- **Accounts**: registration, sign-in, password reset, profile, light and dark
- **Two-factor authentication** with recovery codes, **passkeys**, and the list of the browsers one is signed in with
- **Projects** with four roles: owner, maintainer, developer, reporter
- **[People](people.md)**: invitations, a table of who reaches what, accounts suspended or deleted, registration opened and closed from the browser, and everything about a person in one file
- Projects and repositories **renamed, moved and deleted**, with the old addresses still working
- **Repositories** created from the browser, stored as bare Git repositories on your server
- **Git over HTTPS** with personal access tokens: hashed, with an expiration, and with a level (read only, Git, Git and API)
- **Git over SSH** with keys
- **Code browser** with syntax highlighting and the last commit of every entry
- **ZIP downloads** of any branch, tag or commit
- **Web editor** with commits to the current branch or to a new one
- **Pipelines** from a `.hub.yml` in the repository: stages of ready-made steps for PHP, each job in a fresh Docker container, on every push and [by the clock](pipelines.md#by-the-clock), as many at a time as the server can take
- **[Test results and remarks](pipelines.md#test-results-and-remarks)** of the checks on the page of the run and next to the lines of a pull request, and [artifacts](pipelines.md#artifacts) to download
- **[Pull requests](pull-requests.md)**: coloured diffs, comments on the lines, reviews, and the merge, with the state of the pipeline
- **[Protected branches](pull-requests.md#protected-branches)**: who pushes, who merges, approvals, a pipeline that passed, no rewriting
- **Secrets** for pipelines, per project, encrypted and hidden in the logs
- **Webhooks**, signed, in the format of GitHub, for pushes, pipelines and pull requests
- **Deploy tokens**, which read one repository, for the servers that deploy it
- **An [API](api.md)** for projects, repositories, branches, commits, pipelines, webhooks and deploy tokens
- **Cipi**: a server connected with a token deploys an application [on every push](cipi.md)
- A [security log](security.md#the-security-log) of accounts, projects and code, for each person, each project and the server, with a retention period
- **[Updates](updates.md)** by itself every night, from the releases or from the main branch, with the previous version back if the new one does not work
- **[Backups](backups.md)** every night to S3 and SFTP, encrypted: one zip for each repository and one with the projects, the people and the database. A repository comes back from the browser, a whole server with one command
- **Private packages** for Composer and npm: a repository with a `composer.json` is a Composer package, npm packages arrive with `npm publish`. They are [shared](packages.md#sharing-a-package) with other projects, and can [wait for their pipeline](packages.md#versions-that-wait-for-their-pipeline)
- **Tokens that open less**: one project, some packages, and [one of its own](packages.md#in-a-pipeline) for every run of a pipeline
- **A [mirror](mirror.md) of Packagist and npm**, filled on demand, with rules: a waiting time for new releases that each package can change, known advisories, the malware list of Packagist, a scan of every archive, reserved names, approvals, and a list of the packages that go around it

All of it is covered by tests, the Git transport, the pipelines and the registry included.

## Planned

What follows is designed, not built. The pictures come from the [design preview](https://hub.web.ap.it/preview/), a navigable mock with sample data.

#### Deployments through Cipi

Zero-downtime releases on your own servers, as the last stage of a pipeline: the `deploy:` section of `.hub.yml`, which is read and checked today and deploys nothing yet. What works today is simpler: a push deploys, [with a webhook](cipi.md#connect-a-server). In the design, nothing goes out unless the tests and the security scan passed, production waits for an approval, and a release that fails its health check never gets the traffic. [Deploying with Cipi](cipi.md#hub-in-charge-of-the-release) describes it.

![Design preview of a pipeline run with its deployments: staging, an approval, production](img/shots/preview-pipeline-1080.webp)

![Design preview of the deployments: production, staging and a preview environment, each with its release](img/shots/preview-deployments-1080.webp)

#### Security scans

Secrets left in the code and risky patterns in your own repositories, found on every push with [Checkpoint](https://checkpoint.web.ap.it/) and able to stop a release, next to the vulnerable dependencies the [registry](packages.md) already knows about.

![Design preview of the security page: advisories by severity, with the package and the fixed version](img/shots/preview-security-1080.webp)

#### GitHub sync, and the rest of the API

A mirror towards GitHub, to keep open-source projects there while working here. An API for everything the interface does.

#### Notifications

By email, about pipelines and what happens in a project. Today one is sent when a password is reset, and when the backups stop working.

## The design preview

The [design preview](https://hub.web.ap.it/preview/) is the whole platform as a navigable page with sample data. It is the reference for the screens that are not built yet, and it lives in `prototype/` in the repository. Nothing in it is connected to anything: it is a drawing you can click.
