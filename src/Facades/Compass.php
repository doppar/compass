<?php

namespace Doppar\Compass\Facades;

use Doppar\Compass\CompassManager;
use Phaseolies\Facade\BaseFacade;

/**
 * @method static \Doppar\Compass\Contracts\SearchDriver driver(?string $name = null)
 * @method static string defaultDriver()
 * @method static CompassManager extend(string $name, callable $creator)
 * @method static \Doppar\Compass\Search\Locator locate(\Phaseolies\Database\Entity\Model|string $model, string $term = '')
 * @method static int import(\Phaseolies\Database\Entity\Builder|string $source, int $chunk = 500, ?callable $progress = null)
 * @method static void sync(\Phaseolies\Database\Entity\Model|iterable<\Phaseolies\Database\Entity\Model> $models)
 * @method static void syncKeys(string $model, array<int|string> $keys)
 * @method static void flush(string $model)
 * @method static void prepare(string $model)
 * @method static mixed withoutSyncing(callable $callback)
 *
 * @see CompassManager
 */
class Compass extends BaseFacade
{
    /**
     * Get the registered name of the component.
     *
     * @return string
     */
    protected static function getFacadeAccessor(): string
    {
        return CompassManager::class;
    }
}
