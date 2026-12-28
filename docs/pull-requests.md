# Pull requests

A pull request proposes the commits of one branch for another. The others see what changes, talk about it line by line, and it goes in when the [rules of the branch](#protected-branches) are satisfied.

![A pull request: the conversation on a line of code, a review that asks for changes, and beside it the reviewers and the pipeline](img/shots/pull-request-1080.webp)

## Opening one

Push a branch, open **Pull requests** on the page of the repository and choose **New pull request**. Hub compares the two branches and shows the commits and the changes before you write a title. From there you can ask people to look at it, or mark it as a draft, which cannot be merged.

The [web editor](../README.md#web-editor) gets there by itself: a commit to a new branch can go on to its pull request.

Everybody who writes code opens pull requests. Whoever reads a repository can comment.

## Looking at the changes

**Changes** shows the files with the lines that were added and taken away. Point at a line and choose the button beside its number to say something about it. The comment follows its line when more commits arrive; when the line itself changes, the conversation stays, with the code it was about, and says so.

![The changes of a pull request, with a conversation under the line it is about](img/shots/pull-request-changes-1080.webp)

A conversation can be **resolved**, which folds it, and opened again. **Finish the review** says what you think of the whole:

| Review | What it does |
| --- | --- |
| **Approve** | Counts for the approvals the branch asks for, until the next push |
| **Ask for changes** | On a branch that asks for approvals, stops the merge until the same person approves |
| **Just say something** | Neither yes nor no |

Nobody approves their own pull request, and only the people who write code in the project count.

## Merging

The box at the end of the conversation lists what is missing: conflicts, approvals, the [pipeline](pipelines.md) of the last commit, and the [problems of security](security-scans.md#in-a-pull-request) it brings.

![The end of a pull request: a review that asks for changes, and the list of what the merge waits for](img/shots/pull-request-merge-1080.webp)

When nothing is missing, there are two ways:

- **Keep every commit** adds a merge commit, and the history of the branch stays as it was written;
- **As a single commit** puts all of it into one, with the title of the pull request, in the name of its author. Who else worked on it is in the message.

Hub never merges what you did not see: if a commit arrives while the page is open, it asks you to look again. On conflicts it names the files, and they are solved on your computer:

```sh
git switch feature/refunds
git merge origin/main     # choose what stays, then commit
git push
```

A pull request whose commits reach the target in another way, with a merge on somebody's computer, closes as merged by itself. Its commits stay readable for good, also after the branch is deleted.

## Protected branches

**Settings › Protected branches**, on the page of the repository, says what has to be true before something enters a branch. Without rules, whoever writes code can push to every branch, rewrite it and delete it.

![The protected branches of a repository: main takes only pull requests with an approval and a pipeline that passed](img/shots/branch-rules-1080.webp)

| Rule | Values |
| --- | --- |
| **Branch** | A name, or a pattern where `*` is anything: `main`, `release/*` |
| **Who pushes to it** | Nobody (only pull requests), owners, owners and maintainers, everybody who writes code |
| **Who merges pull requests into it** | Owners, owners and maintainers, everybody who writes code |
| **Approvals a pull request needs** | From 0 to 5, of other people, on the last commit |
| **The pipeline has to pass** | The last run of the last commit |
| **A pull request brings no problem of security** | None of high severity or worse that the branch has not already: [Security scans](security-scans.md#in-a-pull-request) |
| **Its history can be rewritten** | Off: a force-push is refused |
| **It can be deleted** | Off |

The rules hold for everybody, owners included, and for every way in: Git over HTTPS and SSH, the web editor, pull requests and the API. With more rules on the same branch, the strictest counts. A branch that nobody pushes to is still started by an owner or a maintainer: otherwise there would never be a `release/2.0`.

Git says why a push was refused:

```
remote: Hub: main is protected: nobody pushes to it. Push to another branch and open a pull request.
 ! [remote rejected] main -> main (hook declined)
```

Only the owners of the project change the rules, and each change is in the [security log](security.md#the-security-log). Tags are not branches: whoever pushes can create one.
