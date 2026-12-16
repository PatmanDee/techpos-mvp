<?php

namespace App\Console\Commands;

use App\Domain\Demo\DemoRefused;
use App\Domain\Demo\FillDemoBusiness;
use App\Support\Translation;
use Illuminate\Console\Command;

/**
 * Local and testing only: fills one empty business with made-up trade for
 * testing by hand (SETUP.md). See FillDemoBusiness.
 */
class FillDemoBusinessCommand extends Command
{
    protected $signature = 'demo:fill
        {business : The business id}
        {--till=POS1 : The code of the till the demo sales are made on}';

    protected $description = 'Fill an empty business with two weeks of made-up sales (local and testing only)';

    public function handle(FillDemoBusiness $fill): int
    {
        try {
            $filled = $fill->handle((string) $this->argument('business'), (string) $this->option('till'));
        } catch (DemoRefused $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(Translation::line($filled ? 'demo.filled' : 'demo.already'));

        return self::SUCCESS;
    }
}
