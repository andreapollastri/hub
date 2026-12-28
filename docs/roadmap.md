# Roadmap

Hub is being built in the open, one block at a time. This page is the plain list: what works today, what comes next, and what Hub does not do.

## Built

- **Accounts**: registration, sign-in, password reset, profile, light and dark
- **Two-factor authentication** with recovery codes, **passkeys**, and the list of the browsers one is signed in with
- **[Single sign-on](sso.md)** with Checkin, Microsoft Entra ID, Google, Okta, Keycloak or any provider of OpenID Connect
- **Projects** with four roles: owner, maintainer, developer, reporter
- **[People](people.md)**: invitations, a table of who reaches what, accounts suspended or deleted, registration opened and closed from the browser, and everything about a person in one file
- Projects and repositories **renamed, moved and deleted**, with the old addresses still working
- **Repositories** created from the browser, stored as bare Git repositories on your server
- **Git over HTTPS** with personal access tokens: hashed, with an expiration, and with a level, from packages only to everything
- **Git over SSH** with keys
- **Code browser** with syntax highlighting and the last commit of every entry
- **ZIP downloads** of any branch, tag or commit
- **Web editor** with commits to the current branch or to a new one
- **Pipelines** from a `.hub.yml` in the repository: stages of ready-made steps for PHP, each job in a fresh Docker container, on every push and [by the clock](pipelines.md#by-the-clock), as many at a time as the server can take
- **[Test results and remarks](pipelines.md#test-results-and-remarks)** of the checks on the page of the run and next to the lines of a pull request, and [artifacts](pipelines.md#artifacts) to download
- **[Pull requests](pull-requests.md)**: coloured diffs, comments on the lines, reviews, and the merge, with the state of the pipeline
- **[Protected branches](pull-requests.md#protected-branches)**: who pushes, who merges, approvals, a pipeline that passed, no rewriting
- **[Security scans](security-scans.md)** of the code after every push and every night: keys, dependencies with a known problem, risky lines. A push with a key is refused, and a protected branch takes nothing dangerous
- **[Notifications](notifications.md)** by email about reviews, pull requests, pipelines and security, chosen by each person
- **Secrets** for pipelines, per project, encrypted and hidden in the logs
- **Webhooks**, signed, in the format of GitHub, for pushes, pipelines, deployments and pull requests
- **Deploy tokens**, which read one repository, for the servers that deploy it
- **[A copy on GitHub](github.md)**, or on any Git server, that follows every push and never overwrites the work of somebody else
- **An [API](api.md)** for what the interface does: code, pull requests, pipelines, deployments, packages, people and the server
- **[Deployments](deployments.md)** through [Cipi](cipi.md): environments in the `.hub.yml`, a commit that goes out when its pipeline and its scan are good, approvals, a health check with the release of before back if it fails, a preview for each pull request. Or simply [on every push](cipi.md#create-an-application), with a webhook
- A [security log](security.md#the-security-log) of accounts, projects and code, for each person, each project and the server, with a retention period
- **[Updates](updates.md)** by itself every night, from the releases or from the main branch, with the previous version back if the new one does not work
- **[Backups](backups.md)** every night to S3 and SFTP, encrypted: one zip for each repository and one with the projects, the people and the database. A repository comes back from the browser, a whole server with one command
- **Private packages** for Composer and npm: a repository with a `composer.json` is a Composer package, npm packages arrive with `npm publish`. They are [shared](packages.md#sharing-a-package) with other projects, and can [wait for their pipeline](packages.md#versions-that-wait-for-their-pipeline)
- **Tokens that open less**: one project, some packages, and [one of its own](packages.md#in-a-pipeline) for every run of a pipeline
- **A [mirror](mirror.md) of Packagist and npm**, filled on demand, with rules: a waiting time for new releases that each package can change, known advisories, the malware list of Packagist, a scan of every archive, reserved names, approvals, and a list of the packages that go around it

All of it is covered by tests, the Git transport, the pipelines and the registry included.

## Next

The list that was here is built: people, protected branches, pull requests, pipelines by the clock with their results, security scans, notifications, deployments, the copy on GitHub and the rest of the API. What comes next is not decided. If something is missing for your team, [open an issue](https://github.com/andreapollastri/hub/issues) and say what you would do with it.

## What Hub does not do

- **Issues, boards, wikis.** Hub is for the code and what happens to it.
- **Forks.** Whoever may write to a repository works on a branch of it. For contributions from outside, a [copy on GitHub](github.md#when-somebody-pushes-on-github).
- **LDAP and SAML.** [Single sign-on](sso.md) speaks OpenID Connect, which Keycloak, Authentik and Checkin put in front of the others.
- **Rules about tags**, and rules that ask for the review of a certain person for certain files.
- **Runners on other machines**: the pipelines run on the server of Hub.
- **Git LFS.** Large files go into the repository like the others, or somewhere else.
- **Databases other than SQLite** have not been tried.

## The design preview

The [design preview](https://hub.web.ap.it/preview/) is a navigable page with sample data, drawn before Hub was built. What was built follows it in the main, and differs where the real thing asked for something else: the screens to look at are the ones in these docs. It lives in `prototype/` in the repository, and nothing in it is connected to anything.
