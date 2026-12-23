<?php

namespace Doppar\Compass\Console;

use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\SearchIndex;
use Phaseolies\Database\Entity\Model;

trait ResolvesModels
{
    /**
     * Get the searchable model classes named on the command line.
     *
     * @return list<class-string<Model>>
     * @throws CompassException
     */
    protected function models(): array
    {
        $models = [];

        foreach ((array) $this->argument('model') as $name) {
            $class = str_replace('/', '\\', ltrim((string) $name, '\\/'));

            if (!class_exists($class) && class_exists("App\\Models\\{$class}")) {
                $class = "App\\Models\\{$class}";
            }

            if (!is_subclass_of($class, Model::class)) {
                throw new CompassException("[{$name}] is not a model class.");
            }

            SearchIndex::for($class);
            $models[] = $class;
        }

        return $models;
    }
}
