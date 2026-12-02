<?php

namespace Folklore\JsonData\Tests\Feature\Fixtures;

use Folklore\JsonData\Contracts\CachesJsonDataSchema;
use Folklore\JsonData\Schema\ObjectType;

/**
 * An offer whose schema is shared by the offers of the same `handle` prefix (`a-…`), and
 * that counts how often its schemas are built, across instances.
 */
class CachedOffer extends Offer implements CachesJsonDataSchema
{
    /**
     * The calls to jsonDataSchema() of every instance, by attribute.
     *
     * @var array<string, int>
     */
    public static array $builds = [];

    public function jsonDataSchemaKey(string $attribute): ?string
    {
        $handle = $this->getAttributes()['handle'] ?? null;

        return is_string($handle) ? explode('-', $handle)[0] : null;
    }

    public function jsonDataSchema(string $attribute): ?ObjectType
    {
        static::$builds[$attribute] = (static::$builds[$attribute] ?? 0) + 1;

        return parent::jsonDataSchema($attribute);
    }

    public function getMorphClass()
    {
        return Offer::class;
    }
}
