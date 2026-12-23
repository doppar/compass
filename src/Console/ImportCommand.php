<?php

namespace Doppar\Compass\Console;

use Doppar\Compass\CompassManager;
use Phaseolies\Console\Schedule\Command;

class ImportCommand extends Command
{
    use ResolvesModels;

    /**
     * The name and signature of the console command
     *
     * @var string
     */
    protected $name = 'compass:import {model*: The model classes} {--chunk=500} {--fresh}';

    /**
     * The description of the console command
     *
     * @var string
     */
    protected $description = 'Send every record of a model to its search index (--fresh empties the index first)';

    /**
     * Execute the console command
     *
     * @param CompassManager $compass
     * @return int
     */
    public function handle(CompassManager $compass): int
    {
        $chunk = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($chunk === false) {
            $this->error('The --chunk option must be a number, one or more.');

            return Command::FAILURE;
        }

        foreach ($this->models() as $model) {
            if (!$compass->driver()->needsSync()) {
                $compass->prepare($model);
                $this->info("✔ [{$model}] is ready. The {$compass->defaultDriver()} driver does not need an import.");

                continue;
            }

            if ($this->option('fresh')) {
                $compass->flush($model);
            }

            $count = $compass->import($model, $chunk, function (int $done) use ($model): void {
                $this->line("  [{$model}] {$done} sent");
            });

            $this->info("✔ {$count} record(s) of [{$model}] imported.");
        }

        return Command::SUCCESS;
    }
}
