<?php

namespace Doppar\Compass\Tests\Support\Models;

use Doppar\Compass\Attributes\Indexed;
use Doppar\Compass\Concerns\Searchable;
use Phaseolies\Database\Entity\Attributes\SoftDeletes;
use Phaseolies\Database\Entity\Model;

#[SoftDeletes]
#[Indexed('views', type: 'integer', filterable: true, sortable: true)]
#[Indexed('published_at', type: 'datetime', filterable: true, sortable: true)]
class Article extends Model
{
    use Searchable;

    protected $table = 'articles';

    protected $creatable = ['title', 'body', 'status', 'views', 'published_at', 'secret'];

    #[Indexed(weight: 5)]
    protected $title;

    #[Indexed]
    protected $body;

    #[Indexed(searchable: false, filterable: true)]
    protected $status;
}
