<?php

namespace App\Console\Commands;

use App\Services\Notices\Notices;
use Illuminate\Console\Command;

class SendNotices extends Command
{
    protected $signature = 'hub:notices';

    protected $description = 'Send the emails about pull requests, pipelines and projects that are ready. The worker runs it every minute';

    public function handle(Notices $notices): int
    {
        $sent = $notices->send();

        if ($sent > 0) {
            $this->line($sent.' '.str('email')->plural($sent).' sent.');
        }

        return self::SUCCESS;
    }
}
