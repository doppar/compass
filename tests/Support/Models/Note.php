<?php

namespace Doppar\Compass\Tests\Support\Models;

use Doppar\Compass\Attributes\Indexed;
use Doppar\Compass\Concerns\Searchable;
use Phaseolies\Database\Entity\Model;

#[Indexed('text')]
#[Indexed('shout')]
class Note extends Model
{
    use Searchable;

    protected $table = 'notes';

    protected $timeStamps = false;

    protected $creatable = ['text', 'hidden'];

    public function toSearchDocument(): array
    {
        return [...$this->indexedAttributes(), 'shout' => strtoupper((string) $this->text)];
    }

    public function shouldBeSearchable(): bool
    {
        return !$this->hidden;
    }
}
