<?php

namespace Doppar\Compass\Tests\Support;

use Phaseolies\DI\Container;

class TestContainer extends Container
{
    public function basePath(string $path = ''): string
    {
        $base = sys_get_temp_dir() . '/doppar_compass_test_' . getmypid();

        foreach (['/runtime/config', '/storage/framework/cache'] as $directory) {
            if (!is_dir($base . $directory)) {
                mkdir($base . $directory, 0777, true);
            }
        }

        $database = $base . '/runtime/config/database.php';

        if (!file_exists($database)) {
            file_put_contents($database, "<?php\n\nreturn ['default' => 'default', 'connections' => []];\n");
        }

        return $path ? $base . DIRECTORY_SEPARATOR . $path : $base;
    }

    public function storagePath(string $path = ''): string
    {
        return $this->basePath('storage') . ($path ? DIRECTORY_SEPARATOR . $path : '');
    }

    public function runningInConsole(): bool
    {
        return true;
    }
}
