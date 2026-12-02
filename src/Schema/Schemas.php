<?php

namespace Folklore\JsonData\Schema;

use Folklore\JsonData\Contracts\CachesJsonDataSchema;
use Folklore\JsonData\Contracts\HasJsonDataSchema;
use Folklore\JsonData\JsonData;
use Illuminate\Database\Eloquent\Model;
use WeakMap;

/**
 * The schemas of the models' JSON attributes, memoized per instance and attribute, and,
 * for a model that gives a key (`CachesJsonDataSchema`), per class, attribute and key in
 * the registry of the application (#63).
 *
 * @internal
 */
final class Schemas
{
    /**
     * @var WeakMap<Model, array<string, ObjectType|false|null>>|null
     */
    private static ?WeakMap $schemas = null;

    /**
     * The schema of a model's JSON attribute, or null when it has none. A schema that reads
     * its own attribute while it is built reads it without a schema.
     */
    public static function for(Model $model, string $attribute): ?ObjectType
    {
        if (! $model instanceof HasJsonDataSchema) {
            return null;
        }
        self::$schemas ??= new WeakMap;
        $memo = self::$schemas[$model] ?? [];
        if (array_key_exists($attribute, $memo)) {
            return $memo[$attribute] === false ? null : $memo[$attribute];
        }

        $key = $model instanceof CachesJsonDataSchema ? $model->jsonDataSchemaKey($attribute) : null;
        $shared = is_null($key) ? null : $model::class."\0".$attribute."\0".$key;
        $registry = JsonData::registry();
        if (! is_null($shared) && array_key_exists($shared, $registry->schemas)) {
            self::$schemas[$model] = array_merge($memo, [$attribute => $registry->schemas[$shared]]);

            return $registry->schemas[$shared];
        }

        // false while it is built
        $memo[$attribute] = false;
        self::$schemas[$model] = $memo;
        $schema = $model->jsonDataSchema($attribute);
        if (! is_null($shared)) {
            $registry->schemas[$shared] = $schema;
        }
        // Read again: building it may have memoized the schemas of other attributes
        self::$schemas[$model] = array_merge(self::$schemas[$model], [$attribute => $schema]);

        return $schema;
    }
}
