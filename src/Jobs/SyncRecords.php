<?php

namespace Doppar\Compass\Jobs;

use Doppar\Compass\CompassManager;
use Doppar\Queue\Job;
use Phaseolies\Database\Entity\Model;

class SyncRecords extends Job
{
    /**
     * The number of times the job may be attempted.
     *
     * @var int
     */
    public $tries = 6;

    /**
     * The number of seconds to wait before retrying the job.
     *
     * @var int
     */
    public $retryAfter = 10;

    /**
     * The number of seconds to wait before each retry.
     *
     * @var int|array<int, int>|null
     */
    public $backoff = [10, 60, 300, 900, 3600];

    /**
     * @param class-string<Model> $model
     * @param string|null $modelConnection
     * @param list<string> $keys
     */
    public function __construct(
        public string $model,
        public ?string $modelConnection,
        public array $keys,
    ) {}

    /**
     * Bring the index up to date with the database.
     *
     * @return void
     */
    public function handle(): void
    {
        app(CompassManager::class)->synchronizer()->sync($this->model, $this->modelConnection, $this->keys);
    }
}
