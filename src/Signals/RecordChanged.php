<?php

namespace Doppar\Compass\Signals;

use Phaseolies\Database\Entity\Model;

final readonly class RecordChanged
{
    /**
     * @param class-string<Model> $model
     * @param string|null $connection
     * @param list<string> $keys
     */
    public function __construct(
        public string $model,
        public ?string $connection,
        public array $keys,
    ) {}
}
