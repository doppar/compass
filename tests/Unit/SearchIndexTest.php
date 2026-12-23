<?php

namespace Doppar\Compass\Tests\Unit;

use Doppar\Compass\Attributes\Indexed;
use Doppar\Compass\Concerns\Searchable;
use Doppar\Compass\Exceptions\CompassException;
use Doppar\Compass\Indexing\FieldType;
use Doppar\Compass\Indexing\SearchIndex;
use Doppar\Compass\Search\Terms;
use Doppar\Compass\Tests\Support\Models\Article;
use Doppar\Compass\Tests\TestCase;
use Phaseolies\Database\Entity\Model;
use PHPUnit\Framework\Attributes\DataProvider;

class SearchIndexTest extends TestCase
{
    public function testFieldsAreReadFromPropertiesAndTheClass(): void
    {
        $index = SearchIndex::for(Article::class);

        $this->assertSame('articles', $index->name);
        $this->assertSame(['title', 'body'], array_column($index->searchable(), 'name'));
        $this->assertSame(FieldType::Integer, $index->fields['views']->type);
        $this->assertSame(['views', 'published_at', 'status'], array_column($index->filterable(), 'name'));
        $this->assertFalse($index->fields['views']->searchable);
    }

    #[DataProvider('invalidModels')]
    public function testInvalidDeclarationsAreRejected(string $class, string $message): void
    {
        $this->expectException(CompassException::class);
        $this->expectExceptionMessage($message);

        SearchIndex::for($class);
    }

    public static function invalidModels(): array
    {
        return [
            'not a model' => [\stdClass::class, 'is not a model class'],
            'no trait' => [PlainModel::class, 'does not use'],
            'no field' => [EmptyModel::class, 'has no searchable'],
            'primary key' => [KeyModel::class, 'is indexed automatically'],
            'bad type' => [TypeModel::class, 'is not a valid type'],
            'bad name' => [NameModel::class, 'is not a valid index field name'],
        ];
    }

    #[DataProvider('values')]
    public function testValuesAreNormalizedToTheirType(FieldType $type, mixed $value, mixed $expected): void
    {
        $this->assertSame($expected, $type->normalize($value));
    }

    public static function values(): array
    {
        return [
            [FieldType::String, 12, '12'],
            [FieldType::String, null, null],
            [FieldType::String, ['a', ['b']], 'a b'],
            [FieldType::Strings, ['a', '', 3], ['a', '3']],
            [FieldType::Integer, '7', 7],
            [FieldType::Boolean, 'false', false],
            [FieldType::DateTime, '1970-01-02 00:00:00', 86400],
            [FieldType::DateTime, new \DateTimeImmutable('@5'), 5],
        ];
    }

    public function testWordsKeepCombiningMarks(): void
    {
        $this->assertSame(['বাংলা', 'ভাষা'], Terms::words('বাংলা, ভাষা!'));
        $this->assertSame(['über', 'php8'], Terms::words('Über -- PHP8'));
    }
}

class PlainModel extends Model {}

class EmptyModel extends Model
{
    use Searchable;
}

#[Indexed('id')]
class KeyModel extends Model
{
    use Searchable;
}

#[Indexed('title', type: 'nope')]
class TypeModel extends Model
{
    use Searchable;
}

#[Indexed('title; drop')]
class NameModel extends Model
{
    use Searchable;
}
