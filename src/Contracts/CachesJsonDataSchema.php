<?php

namespace Folklore\JsonData\Contracts;

/**
 * A model whose schemas are shared by the models of its class that give the same key
 * (docs/json-data.md, "Schema"): a schema is then built and compiled once per key and
 * application, instead of once per model, for instance when a batch of rows is loaded.
 */
interface CachesJsonDataSchema extends HasJsonDataSchema
{
    /**
     * The key of the schema of a JSON attribute among the models of this class: what the
     * schema depends on, such as an attribute of the model that chooses its blocks, or a
     * constant when it depends on nothing. Null builds the schema for this model only.
     */
    public function jsonDataSchemaKey(string $attribute): ?string;
}
