<?php

/*
| Single sign-on. The variables are the same in every application that Checkin
| connects, so its lines can be pasted in any of them.
*/

return [

    // Providers are normally added in the browser, under Server › Single sign-on.
    // One can be written here instead: the page shows it, and does not change it.
    // It counts when it has an issuer and a client id.
    'provider' => [
        'slug' => env('SSO_OIDC_SLUG', 'sso'),
        'name' => env('SSO_OIDC_NAME', 'Single sign-on'),
        'issuer' => env('SSO_OIDC_ISSUER'),
        'client_id' => env('SSO_OIDC_CLIENT_ID'),
        'client_secret' => env('SSO_OIDC_CLIENT_SECRET'),
        'scopes' => env('SSO_OIDC_SCOPES', 'openid profile email'),
        'email_claim' => env('SSO_OIDC_EMAIL_CLAIM', 'email'),
        'trust_email' => (bool) env('SSO_OIDC_TRUST_EMAIL', false),
        'create_users' => (bool) env('SSO_OIDC_CREATE_USERS', false),
        'allowed_domains' => env('SSO_OIDC_ALLOWED_DOMAINS'),
        'default_role' => env('SSO_OIDC_DEFAULT_ROLE'),
        // The claim with the roles or the groups. A dot goes inside an object: realm_access.roles
        'role_claim' => env('SSO_OIDC_ROLE_CLAIM'),
        // What its values mean here: "value=admin, other-value=member"
        'role_map' => env('SSO_OIDC_ROLE_MAP'),
        'sync_roles' => (bool) env('SSO_OIDC_SYNC_ROLES', false),
        'requires_second_factor' => (bool) env('SSO_OIDC_REQUIRES_SECOND_FACTOR', false),
        'logout_at_provider' => (bool) env('SSO_OIDC_LOGOUT_AT_PROVIDER', false),
    ],

    // Providers are reached over HTTPS. Plain HTTP is for one on this machine, or
    // for all of them with this: for development, never in production.
    'allow_insecure_http' => (bool) env('SSO_ALLOW_INSECURE_HTTP', false),

    'http_timeout' => (int) env('SSO_HTTP_TIMEOUT', 8),

    // How long the configuration and the keys of a provider are kept, in seconds
    'cache_seconds' => (int) env('SSO_CACHE_SECONDS', 3600),

    // How far apart the two clocks may be, in seconds
    'clock_skew' => 60,

];
