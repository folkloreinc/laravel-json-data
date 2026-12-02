<?php

namespace Folklore\JsonData;

use Folklore\JsonData\Contracts\PreparesManyReferences;
use Folklore\JsonData\Contracts\ReferenceHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The default reference handler (docs/json-data.md, "Default handler"): it takes models,
 * values that `JsonData::unwrapUsing()` turns into one (entities), references and
 * identifiers, and resolves identifiers with one `whereIn()` on
 * the key's column. Applications extend it for their own keys.
 *
 * The pending values of a key are prepared together (`prepareMany()`): the identifiers and
 * references they hold are looked up through `resolveMany()`, one query per key, the first
 * time `find()` or `fromReference()` needs one, and each value is then prepared with
 * `prepare()`, so that a subclass's `prepare()` still sees every value.
 */
class ModelReferences implements PreparesManyReferences, ReferenceHandler
{
    /**
     * The values being prepared by `prepareMany()`, and the models their identifiers resolved
     * to once one was needed, by key and identifier.
     *
     * @var array{values: array<string, mixed>, context: ReferenceContext, found: array<string, array<string, Model>>|null}|null
     */
    private ?array $batch = null;

    public function prepare(mixed $value, ReferenceContext $context): ?Model
    {
        $target = $context->target;
        $value = JsonData::unwrap($value, $target);

        if ($value instanceof Model) {
            return $target->accepts($value) ? $value : null;
        }

        if (is_string($value) && ! is_null($entry = JsonData::parse($value))) {
            return $this->fromReference($entry, $context);
        }

        if (is_array($value) && isset($value['id']) && (is_int($value['id']) || is_string($value['id']))) {
            return $this->find((string) $value['id'], $context);
        }

        if (is_int($value) || (is_string($value) && $value !== '')) {
            return $this->find((string) $value, $context);
        }

        return null;
    }

    public function prepareMany(array $values, ReferenceContext $context): array
    {
        // Kept and put back, should preparing a value save another model with this handler
        $previous = $this->batch;
        $this->batch = ['values' => $values, 'context' => $context, 'found' => null];

        try {
            $prepared = [];
            foreach ($values as $path => $value) {
                $prepared[$path] = $this->prepare($value, $context->withPath((string) $path));
            }

            return $prepared;
        } finally {
            $this->batch = $previous;
        }
    }

    public function resolveMany(array $identifiers, ReferenceContext $context): array
    {
        if (count($identifiers) === 0) {
            return [];
        }

        $target = $context->target;
        $column = $target->column();
        $identifiers = array_values(array_filter(
            array_unique($identifiers),
            fn (string $identifier) => $this->isIdentifierOf($target, $identifier),
        ));
        if (count($identifiers) === 0) {
            return [];
        }
        $models = [];
        foreach ($this->query($target)->whereIn($column, $identifiers)->get() as $model) {
            $identifier = $target->identifierOf($model);
            if (! is_null($identifier)) {
                $models[$identifier] = $model;
            }
        }

        return $models;
    }

    public function allows(Model $resolved, ReferenceContext $context): bool
    {
        return true;
    }

    /**
     * A reference of another accepted key, such as `medias://12` where the key writes
     * `media://`: found by that key's column.
     */
    protected function fromReference(JsonReferenceEntry $entry, ReferenceContext $context): ?Model
    {
        $target = $entry->target ?? ($entry->key === $context->key ? $context->target : null);
        if (is_null($target) || ! $context->target->accepts($target->model) || ! $this->isIdentifierOf($target, $entry->identifier)) {
            return null;
        }

        return $this->batched($entry->key, $entry->identifier)
            ?? $this->query($target)->where($target->column(), $entry->identifier)->first();
    }

    protected function find(string $identifier, ReferenceContext $context): ?Model
    {
        $target = $context->target;
        if (! $this->isIdentifierOf($target, $identifier)) {
            return null;
        }

        return $this->batched($context->key, $identifier)
            ?? $this->query($target)->where($target->column(), $identifier)->first();
    }

    /**
     * The model that an identifier of a key resolved to with the other values of
     * `prepareMany()`: on the first call, the identifiers and references of every value are
     * resolved together, with one call to `resolveMany()` per key. Null outside
     * `prepareMany()`, or when the identifier wasn't found that way: the caller then looks it
     * up on its own, as before.
     */
    protected function batched(string $key, string $identifier): ?Model
    {
        if (is_null($this->batch)) {
            return null;
        }
        $this->batch['found'] ??= $this->resolveBatch($this->batch['values'], $this->batch['context']);

        return $this->batch['found'][$key][$identifier] ?? null;
    }

    /**
     * Resolves the identifiers and references that values hold, as `prepare()` reads them,
     * with one call to `resolveMany()` per key.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, array<string, Model>> By key and identifier.
     */
    protected function resolveBatch(array $values, ReferenceContext $context): array
    {
        /** @var array<string, array{target: JsonReference, identifiers: list<string>}> $groups */
        $groups = [];
        foreach ($values as $value) {
            $value = JsonData::unwrap($value, $context->target);
            if (is_string($value) && ! is_null($entry = JsonData::parse($value))) {
                $target = $entry->target ?? ($entry->key === $context->key ? $context->target : null);
                if (! is_null($target) && $context->target->accepts($target->model)) {
                    $groups[$entry->key] ??= ['target' => $target, 'identifiers' => []];
                    $groups[$entry->key]['identifiers'][] = $entry->identifier;
                }

                continue;
            }
            if (is_array($value) && isset($value['id']) && (is_int($value['id']) || is_string($value['id']))) {
                $value = (string) $value['id'];
            }
            if (is_int($value) || (is_string($value) && $value !== '')) {
                $groups[$context->key] ??= ['target' => $context->target, 'identifiers' => []];
                $groups[$context->key]['identifiers'][] = (string) $value;
            }
        }

        $found = [];
        foreach ($groups as $key => $group) {
            $found[$key] = $this->resolveMany(array_values(array_unique($group['identifiers'])), new ReferenceContext(
                operation: $context->operation,
                key: $key,
                target: $group['target'],
                ownerClass: $context->ownerClass,
                owner: $context->owner,
                attribute: $context->attribute,
                path: $context->path,
                relation: $context->relation,
            ));
        }

        return $found;
    }

    /**
     * Whether a value can be an identifier of the key's column: an integer key only has
     * digits. Other strings (a URL) are not looked up, which databases with types refuse.
     */
    protected function isIdentifierOf(JsonReference $target, string $identifier): bool
    {
        return $target->canIdentify($identifier);
    }

    /**
     * The query of the key's model, with its global scopes (soft deletes, a tenant scope).
     *
     * @return Builder<Model>
     */
    protected function query(JsonReference $target): Builder
    {
        return (new $target->model)->newQuery();
    }
}
