<?php

namespace App\Console\Commands;

use App\Status\StatusChecker;
use Illuminate\Console\Command;

/**
 * heimdall-gusgato: check every tile's address. The scheduler runs this every minute.
 */
class CheckStatus extends Command
{
    protected $signature = 'gusgato:status';

    protected $description = 'Check whether each tile\'s app answers (up = 2xx/3xx within 5 s)';

    public function handle(StatusChecker $checker): int
    {
        $counts = $checker->run();
        $this->line("up {$counts['up']}  down {$counts['down']}  not checked {$counts['skipped']}");

        return self::SUCCESS;
    }
}
