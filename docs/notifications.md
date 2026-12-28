# Notifications

Hub writes an email when something waits for you or concerns what you did: a review somebody asks for, a pipeline of yours that broke. Everybody chooses their own, in **Settings › Notifications**.

![The choice of the notifications: which events, and from which projects](img/shots/notifications-1080.webp)

| What | When | Without choosing |
| --- | --- | --- |
| **Somebody asks for my review** | A pull request waits for you | Yes |
| **News on the pull requests I take part in** | Comments, reviews, and the end of the ones you opened, reviewed or commented. New commits, if you have reviewed the ones before | Yes |
| **Every new pull request** | In all your projects, also when nobody asks you | No |
| **My pipelines** | One you started fails, or passes after one that failed on the same branch. The ones that [start by the clock](pipelines.md#by-the-clock) belong to the owners and the maintainers of the project | Yes |
| **The pipelines of the default branch** | The same, whoever started them | No |
| **Deployments** | One [waits for an approval](deployments.md#what-happens-to-a-commit), for the owners and the maintainers of the project. One you sent fails, is rejected or is taken back: the owners and the maintainers hear of that too, unless it is a preview | Yes |
| **Problems of security** | A [scan](security-scans.md) finds a new one in the default branch, high or critical. For the owners and the maintainers of the project | Yes |
| **Copies on GitHub** | [One](github.md#when-it-stops) no longer follows its repository here. For the owners and the maintainers of the project | Yes |
| **My place in a project** | Somebody adds you, changes your role or removes you | Yes |

Below, each of your projects has a mark: without it the project stays quiet, whatever the list says. Only the news about your own role still arrives.

You never hear of what you did yourself, and a pipeline that passes as always is not news.

## One email, not ten

Things about the same pull request wait for each other. Hub writes after a minute and a half of quiet, or after ten minutes when the conversation does not stop, and puts everything in one email. Mail programs keep the ones about the same pull request together.

The email about a pipeline leaves within a minute, and says what failed: the step, how many tests, and the first [remarks](pipelines.md#test-results-and-remarks) with their file and line.

What other people wrote is shown as plain text, with no link and no formatting: a comment cannot be made to look like a message of Hub. Whoever left a project, or has a suspended account, gets nothing more, not even what was waiting.

## What it takes

A [mailer](production.md#mail), which the installer does not set, and [the worker](production.md), which it does. Until there is a mailer, nothing is written down either: the first emails are about what happens after.

When the mail server does not answer, Hub tries again every minute for a day, then drops them. `journalctl -u hub-worker -n 50` says why.

For a program instead of a person, there are the [webhooks](webhooks.md): they hear of the same pull requests and pipelines.
