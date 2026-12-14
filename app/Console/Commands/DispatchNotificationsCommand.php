<?php

namespace App\Console\Commands;

use App\Services\Notifications\DispatchNotifications;
use Illuminate\Console\Command;

class DispatchNotificationsCommand extends Command
{
    protected $signature = 'uhc:dispatch-notifications';

    protected $description = 'Turn pending notification intents into in-app notifications and queued emails.';

    public function handle(DispatchNotifications $dispatcher): int
    {
        $this->info('Processed '.$dispatcher->run().' intent(s).');

        return self::SUCCESS;
    }
}
