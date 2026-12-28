<?php

use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| What Hub does by the clock
|--------------------------------------------------------------------------
|
| The worker (php artisan hub:worker, the hub-worker service) runs these.
| What only root can do, the updates and the backups, is in /etc/cron.d/hub.
|
*/

Schedule::command('hub:pipelines-schedule')->everyMinute()->withoutOverlapping(10);
Schedule::command('hub:notices')->everyMinute()->withoutOverlapping(10);
Schedule::command('hub:security-scan')->dailyAt('03:40');
Schedule::command('hub:pipelines-prune --artifacts')->dailyAt('02:20');
Schedule::command('hub:mirrors')->everyFiveMinutes()->withoutOverlapping(10);
Schedule::command('hub:mirrors --all')->dailyAt('04:10');
Schedule::command('hub:deployments')->everyMinute()->withoutOverlapping(10);
Schedule::command('hub:deployments --ask')->hourlyAt(17);
