# Single sign-on

People sign in to Hub with the account they have elsewhere: [Checkin](https://checkin.web.ap.it/), Microsoft Entra ID, Google, Okta, Keycloak, Authentik, Pocket ID, Zitadel, or any other provider of OpenID Connect. **Single sign-on**, in the menu under *Server*, is for the [administrators](people.md#administrators).

![The sign-in page of Hub: a button that continues with Checkin, and the form with the password under it](img/shots/login-1080.webp)

## With Checkin

On the server of Checkin, register Hub. The first address is where people come back to, the second one opens Hub from the page with their applications:

```sh
php artisan checkin:client Hub \
  --redirect=https://hub.example.com/auth/sso/checkin/callback \
  --launch=https://hub.example.com/auth/sso/checkin
```

It prints a client ID and a secret. In Hub, **Single sign-on › Add provider**:

| Field | What goes in it |
| --- | --- |
| Provider | *Checkin*. It fills in the scopes and the claim with the roles |
| Address | The one of your Checkin, `https://checkin.example.com` |
| Client ID, client secret | The ones it printed |
| Make an account for who has none | On, if everybody you let in on Checkin may have an account here |
| Rules | `admin` is *Administrator*, `member` is *Not an administrator*. Add **Follow it at every sign-in** to keep them so |

Save. Hub asks Checkin for its configuration at once, and says whether it answers. On Checkin, give the application to who may come in, and the role `admin` to who looks after Hub.

![The Single sign-on page: a provider with its two addresses, what it decides, and the switch that leaves passwords to administrators](img/shots/sso-1080.webp)

## With another provider

Register Hub there as a web application, with the *authorization code* flow. The address to come back to is `https://hub.example.com/auth/sso/{name}/callback`, where `{name}` is the name you give to the provider in Hub, in small letters and with dashes: *Google* is `google`, *Acme ID* is `acme-id`. The page shows it, to copy. It stays the same if you change the name later.

The address of the provider is its *issuer*. Hub reads the rest from `/.well-known/openid-configuration` under it.

| Provider | Address |
| --- | --- |
| Microsoft Entra ID | `https://login.microsoftonline.com/{tenant-id}/v2.0` |
| Google | `https://accounts.google.com` |
| Okta | `https://{your-domain}.okta.com` |
| Keycloak | `https://{host}/realms/{realm}` |
| Authentik | `https://{host}/application/o/{application}/` |
| Pocket ID, Zitadel, others | What their documentation calls *issuer* |

- **Microsoft Entra ID** does not say that it checked an email address: see [who gets in](#who-gets-in).
- **Google** has an account for everybody: write your domain in **Only these domains**.
- **Keycloak** keeps its roles in `realm_access.roles`. A dot goes inside an object, so that is the claim to write. Groups, there and in the others, usually arrive in `groups`, if the application is set to send them.

A provider is reached over HTTPS. Plain HTTP works only for one on the same machine.

## Who gets in

The first time, Hub looks for an account with the same email address. It believes the address only if the provider says that it checked it. From then on the account is tied to the person, not to the address: when the address changes there, they find the same account here, and whoever gets their old address does not.

Who has no account gets in in two ways:

- with an [invitation](people.md#invitations). Its page has the button of the provider too, and the projects are there after the sign-in. The link is good also when their address on the provider is another one;
- without one, if the provider **makes an account for who has none**. A new account is in no project until somebody adds it. **Only these domains** keeps out the addresses of others.

Two settings and two refusals to know:

- **Believe the address also when it does not say that it checked it** is for providers that never say it, such as Microsoft Entra ID. Turn it on only where nobody can write the address of somebody else.
- *There is an account with your address already, and nobody confirmed that it is yours*: somebody wrote that address on an account by themselves, with an open registration or in their profile. If it is you, sign in with the password and use **Settings › Security › Connect**. If not, an administrator looks at the account under **People**: saving it there says that the address is right.
- *The account with this address belongs to another person*: the address passed from one person to another, or somebody has a new account on the provider. If it is the same person, **Untie** the old one on their page under **People**, and they come in.

## Who is an administrator

The provider can say it, in a claim with roles or groups. The rules say what its values mean here, and the first one that matches counts. They are read when the account is made, or at every sign-in with **Follow it at every sign-in**. When no rule matches, nothing changes. The only administrator stays one, whatever the provider says.

That is all it decides. What a person does in each project, their [role](../README.md#roles), is given in Hub.

## The second factor

Who comes from a provider is not asked for the second factor of Hub: the provider asked for its own, and [a Hub that wants one from everybody](security.md#for-everybody) is happy with that. If yours does not ask for one, turn on **Ask for the second factor of Hub too**.

The pages that open an account or the code to others ask again who you are, after three hours. Who came in through a provider confirms there. If the provider says when it last asked who they are, as Checkin does, and that was too long ago, Hub has it ask once more: a browser left open is not enough.

## Single sign-on only

With this switch passwords and passkeys are for administrators alone, as the way in when the provider is down. The form is at `/login?local=1`. Registration closes, invitations are accepted with the provider, and whoever is in with a password is signed out at the next page.

When the last provider is removed or turned off, the switch goes off by itself, or nobody could come in.

## When somebody leaves

Removing somebody on the provider stops their next sign-in. It does not close the session they have, nor their **access tokens and SSH keys**, which open Git without asking the provider. To close everything, [suspend them in Hub](people.md#when-somebody-leaves).

## From the file .env

The first provider can also be written in the `.env` of Hub, `/opt/hub/app/.env` on a server made by the installer. The variables are the same in every application of the family, and Checkin prints most of them when it registers one. The page shows the provider and does not change it.

```dotenv
SSO_OIDC_SLUG=checkin
SSO_OIDC_NAME=Checkin
SSO_OIDC_ISSUER=https://checkin.example.com
SSO_OIDC_CLIENT_ID=…
SSO_OIDC_CLIENT_SECRET=…
SSO_OIDC_SCOPES="openid profile email roles"
SSO_OIDC_ROLE_CLAIM=roles
SSO_OIDC_ROLE_MAP="admin=admin,member=member"
SSO_OIDC_SYNC_ROLES=true
SSO_OIDC_CREATE_USERS=true
```

Then `sudo hub-admin artisan optimize`, which makes Hub read the file again. `SSO_OIDC_SLUG` is the name in the two addresses.

| Setting | Default | What it is |
| --- | --- | --- |
| `SSO_OIDC_EMAIL_CLAIM` | `email` | The claim with the address |
| `SSO_OIDC_TRUST_EMAIL` | `false` | Believes the address also when the provider does not say that it checked it |
| `SSO_OIDC_ALLOWED_DOMAINS` | any | Only addresses of these domains, separated by commas |
| `SSO_OIDC_DEFAULT_ROLE` | `member` | What a new account is when no rule matches: `member` or `admin` |
| `SSO_OIDC_REQUIRES_SECOND_FACTOR` | `false` | Asks for the second factor of Hub too |
| `SSO_OIDC_LOGOUT_AT_PROVIDER` | `false` | Who signs out of Hub signs out there too |
| `SSO_ALLOW_INSECURE_HTTP` | `false` | Lets any provider be reached over plain HTTP. For development |

## How it is done

The *authorization code* flow with PKCE, a state and a nonce that work once and for ten minutes. The ID token has to be signed with a key the provider publishes, for this application, by this provider, and not expired. Hub takes the signatures a provider makes with a private key, and never a token without one. The client secret is stored encrypted and never shown again, and a new address asks for it again.

Sign-ins, the ones that were refused with the reason, accounts tied and untied, and every change to the providers are in the [security log](security.md#the-security-log).
