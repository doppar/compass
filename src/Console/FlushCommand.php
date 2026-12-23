<?php

namespace Doppar\Compass\Console;

use Doppar\Compass\CompassManager;
use Phaseolies\Console\Schedule\Command;

class FlushCommand extends Command
{
    use ResolvesModels;

    /**
     * The name and signature of the console command
     *
     * @var string
     */
    protected $name = 'compass:flush {model*: The model classes}';

    /**
     * The description of the console command
     *
     * @var string
     */
    protected $description = 'Remove every record of a model from its search index';

    /**
     * Execute the console command
     *
     * @param CompassManager $compass
     * @return int
     */
    public function handle(CompassManager $compass): int
    {
        foreach ($this->models() as $model) {
            if (!$compass->driver()->needsSync()) {
                $this->comment("The {$compass->defaultDriver()} driver keeps no separate records of [{$model}].");

                continue;
            }

            $compass->flush($model);
            $this->info("✔ The search index of [{$model}] is empty.");
        }

        return Command::SUCCESS;
    }
}
