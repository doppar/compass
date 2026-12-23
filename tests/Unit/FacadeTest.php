<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\CompassManager;
use Doppar\Compass\Facades\Compass;
use Phaseolies\DI\Container;
use PHPUnit\Framework\TestCase;

class FacadeTest extends TestCase
{
    protected function tearDown(): void
    {
        Compass::setFacadeApplication(null);
    }

    public function testTheFacadeWorksAsTheFirstUseOfAGhostLoadedLauncher(): void
    {
        $container = new class extends Container {
            public function loadGhostProvider(string $abstract): bool
            {
                if (!in_array($abstract, ['compass', CompassManager::class], true)) {
                    return false;
                }

                $this->singleton(CompassManager::class, fn() => new CompassManager());
                $this->alias(CompassManager::class, 'compass');

                return true;
            }
        };

        Compass::setFacadeApplication($container);

        $this->assertSame('done', Compass::withoutSyncing(fn() => 'done'));
    }
}
