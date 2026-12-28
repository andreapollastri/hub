# Updates

Hub updates itself every night at 04:23, after the [nightly backup](backups.md), when there is something newer to install. If the new version does not work, the one of before comes back by itself.

## From the browser

![The Updates page of Hub: the version installed, the newest release, the update of every night and the channel](img/shots/updates-1080.webp)

**Updates**, in the menu of administrators, says which version runs, which one is the newest and what came of the last update, with its log. From there an administrator can:

- **check now** whether there is something newer;
- **update** at once, without waiting for the night;
- **force an update**, which builds and installs Hub again even when it is on the newest build;
- turn the update of every night off and on;
- choose the [channel](#the-two-channels), stable or beta.

Hub asks for the password again before it opens the page. It belongs to servers set up by the [installer](../README.md#on-a-server): elsewhere the page says so, and Hub is updated [by hand](production.md#updating-by-hand).

## From a shell

| Command | What it does |
| --- | --- |
| `sudo hub-admin update` | Installs the newest build of the channel now |
| `sudo hub-admin update --force` | Builds and installs it again even when it is the one that runs, which also repairs an installation somebody changed by hand |
| `sudo hub-admin update check` | Says what there is, and installs nothing |
| `sudo hub-admin update channel stable` or `beta` | Chooses the builds to follow |
| `sudo hub-admin update auto off` or `on` | The update of every night. Off, Hub still looks, and the page says what it found |
| `sudo hub-admin update status` | The last check and the last update with its log, as JSON |

## The two channels

- **stable**, the default, follows the releases: the tags such as `1.2.3` or `v1.2.3`. A tag with something after the numbers, such as `1.3.0-rc.1`, is not one of them.
- **beta** follows the head of the `main` branch: every commit, the night after it lands and before it is part of a release.

An update never goes backwards: a build is installed only if it contains the commit that runs. Back on stable after beta, Hub keeps its build until a release contains it. `--force` does not change that. It does install a release whose history does not contain the installed commit, which a normal update refuses.

What each release brings is in the [changelog](../CHANGELOG.md), which the page links too. The version that runs is under the name of Hub, at the top of the menu.

A server installed before the channels existed takes `main` one last time with its next `hub-admin update`, then follows stable, with the update of every night on. A repository without releases, such as a fork, works too: on stable, Hub is installed from its `main` branch and stays on that commit until there is one.

## What an update does

It makes a backup first (the one of 03:17 will do for the update of the same night). Then the new version is built aside, in `/opt/hub/next`, while the one that is installed keeps answering. If the build fails, because a download did not come or the server ran out of memory, nothing has changed. Only when the build is done does Hub go into maintenance mode, for the seconds it takes to put the new code in place, migrate the database, write the configuration of nginx and PHP-FPM again and reload them. A clone or a push that is running at that moment is cut off and has to be repeated. The runner of the pipelines starts again with the new code: a pipeline that is running is stopped and marked as failed, to be run again.

Before Hub opens again, the new version has to answer its health check. If it does not, or if any step of the switch fails, the previous version comes back with its database as it was, and the page and `hub-admin update status` say what went wrong. An update cut short by a restart of the server is made good by the next one.

What happens during the night is in `/var/log/hub-update.log`.

## What the page can ask of the server

The web server runs as `hub`, which is not an administrator of the machine. `/etc/sudoers.d/hub-web` lets it run eight commands as root, written out word for word: the check, the update with and without `--force`, the two channels, automatic updates on and off, and the start of the [backups](backups.md#to-s3-or-sftp) somebody asked for. What root then installs comes from a copy of the Hub repository that belongs to root, in `/var/lib/hub-update`, and not from files the web server could have changed. To do without, delete the file: the page still shows everything, and only its buttons stop working until the next update writes it again.
