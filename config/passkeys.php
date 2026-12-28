<?php

/*
| Passkeys, by laravel/passkeys. Only what differs from the package: they are
| bound to the host of APP_URL, and changing it makes the existing ones useless.
*/

return [

    // Two requests for each sign-in, and a whole office can share one address
    'throttle' => 'throttle:30,1,passkeys',

    'redirect' => '/dashboard',

];
