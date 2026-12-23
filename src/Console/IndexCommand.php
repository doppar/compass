<?php

namespace Doppar\Compass\Console;

use Doppar\Compass\CompassManager;
use Phaseolies\Console\Schedule\Command;

class IndexCommand extends Command
{
    use ResolvesModels;

    /**
     * The name and signature of the console command
     *
     * @var string
     */
    protected $name = 'compass:index {model*: The model classes}';

    /**
     * The description of the console command
     *
     * @var string
     */
    protected $description = 'Create the search index of a model and apply its settings';

    /**
     * Execute the console command
     *
     * @param CompassManager $compass
     * @return int
     */
    public function handle(CompassManager $compass): int
    {
        foreach ($this->models() as $model) {
            $compass->prepare($model);
            $this->info("✔ The search index of [{$model}] is up to date.");
        }

        return Command::SUCCESS;
    }
}
