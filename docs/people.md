# People

Who has an account on this Hub, what each of them reaches, and how somebody new comes in. **People**, in the menu under *Server*, is for the [administrators](#administrators); the members of one project are also on [the page of the project](../README.md#adding-people), for its owners.

![The people of a Hub: their projects with the role in each, how they sign in, and when they were last here](img/shots/people-1080.webp)

## Who reaches what

A person reaches a **project**, with a [role](../README.md#roles), and through it every repository in it. There is nothing else to set: no groups, no access to a single repository. When somebody should see one repository and not the others, put it in a project of its own.

**Access** shows everybody against every project. Choose a role where they meet and it counts at once; *No access* takes the person out.

![The access table: the people in the rows, the projects in the columns, and a role to choose where they meet](img/shots/people-access-1080.webp)

The page of a person says the same for one of them, and the page **Members** of a project for one project. They are three ways to the same thing.

## Invitations

**Add a person** takes an email address and, for each project, a role. If the address has an account on this Hub, the projects are added to it at once. If not, Hub makes a link:

- it is sent by email, when [the mailer is set](production.md#mail), and is shown once to whoever made it, to hand over in another way;
- it works once, for 14 days. **New link** makes another and stops the old one; **Withdraw** takes the invitation back;
- the person chooses a name and a password, or signs in with a [provider](sso.md) if there is one, and finds the projects already there.

One address has one invitation, whoever makes it: a second project is added to the one that is waiting. Hub stores the hash of a link and never the link.

## Who can come in

| Rule | Values |
| --- | --- |
| **New accounts** | *With an invitation*, or *Open to anyone who reaches the sign-in page*. What the installer asked is where it starts from |
| **Who invites somebody new** | *Administrators only*, or *The owners of a project too*. Any owner can add people who already have an account |
| **Who creates projects** | *Everybody*, or *Administrators only* |

From the server, `sudo hub-admin artisan hub:registration closed` (or `open`) does the first one, and `sudo hub-admin user` makes an account without an invitation. With [single sign-on](sso.md#who-gets-in), a provider can make the accounts too.

## Administrators

The first account is an administrator, and can make others. Administrators have the pages under *Server* (people, single sign-on, Cipi servers, backups, updates) and the [rules of the packages](mirror.md#the-rules).

An administrator also looks after every project: members, name, address, repositories, down to deleting them. That does not open the code. Browsing, cloning and downloading are for members, and an administrator who needs them adds themselves to the project, where its owners see it in the security log.

There is always one administrator who can act: the last one can be neither deleted, nor suspended, nor turned into an ordinary account.

## When somebody leaves

![The page of a person: their projects, the account, what opens Hub in their name, and how to suspend or delete it](img/shots/person-1080.webp)

- **Suspend** keeps the account and everything in it, and closes every door: the browser, Git, the API, the package registry, with the password as with tokens and keys. *Back in use* opens them again. With [single sign-on](sso.md#when-somebody-leaves) do this too: the provider knows nothing of tokens and keys.
- **Delete** takes the account away with its tokens, keys and places in the projects. Where the person was the only owner, choose who takes their place. The commits stay, with the name they were made with, as in every Git history.

## When a door is lost

| What happened | What to do |
| --- | --- |
| Forgot the password | **Link for a new password**: sent by email when Hub sends any, and shown to you to hand over. It works for an hour |
| Lost the phone and the recovery codes | **Turn off the second factor**. The passkeys go too. Be sure that it is them who asks |
| Has a new account on the [provider](sso.md#who-gets-in) | **Untie** the old one: the next sign-in with their address ties the new one |
| Lost a laptop | **Close everything**: signs them out everywhere and deletes their tokens and SSH keys |

Everything done to an account is in the security log, and the person sees it under **Settings › Activity**, with the name of who did it.

## Requests about personal data

- **Access.** *Their data* downloads one JSON file with everything Hub knows about a person: account, projects, sessions, tokens and keys (names, never values), the pipelines they started, their lines of the security log. Everybody can download their own under **Settings › Profile**.
- **Erasure.** Deleting an account can also take the name out of the security log: the lines stay, as *Deleted account*, without the address and the browser. Names in commits stay: changing them would rewrite the history of the repository for everybody.

[Security](security.md#personal-data-and-the-gdpr) lists what is kept, where and for how long.
