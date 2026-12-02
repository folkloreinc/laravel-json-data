<?php

namespace Folklore\JsonData;

use Closure;
use Folklore\JsonData\Contracts\LooksUpReferencesTogether;
use Folklore\JsonData\Contracts\ReferenceHandler;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The default reference handler (docs/json-data.md, "Default handler"): it takes models,
 * values that `JsonData::unwrapUsing()` turns into one (entities), references and
 * identifiers, and resolves identifiers with one `whereIn()` on
 * the key's column. Applications extend it for their own keys.
 *
 * The pending values of a key are looked up together (`lookingUpTogether()`): the first time
 * `find()` or `fromReference()` looks one up, the identifiers and references of every value
 * are resolved through `resolveMany()`, one query per key. Each value is still prepared by
 * `prepare()`, one at a time, and the lookup has no other effect.
 */
class ModelReferences implements LooksUpReferencesTogether, ReferenceHandler
{
    /**
     * The values being looked up together, by context (relation, key and target), and the
     * models their identifiers resolved to once one was needed, by key and identifier: an
     * identifier that wasn't found isn't there.
     *
     * @var array<string, array{values: array<string, mixed>, context: ReferenceContext, found: array<string, array<string, Model>>|null}>
     */
    private array $batches = [];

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

    public function lookingUpTogether(array $values, ReferenceContext $context, Closure $prepare): mixed
    {
        // Kept and put back, should preparing a value save another owner with this handler
        $batch = $this->batchOf($context);
        $previous = $this->batches[$batch] ?? null;
        $this->batches[$batch] = ['values' => $values, 'context' => $context, 'found' => null];

        try {
            return $prepare();
        } finally {
            if (is_null($previous)) {
                unset($this->batches[$batch]);
            } else {
                $this->batches[$batch] = $previous;
            }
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
            // On a column that isn't unique, the first row, as `first()` would find
            if (! is_null($identifier) && ! isset($models[$identifier])) {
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

        return $this->lookUp($context, $entry->key, $target, $entry->identifier);
    }

    protected function find(string $identifier, ReferenceContext $context): ?Model
    {
        $target = $context->target;
        if (! $this->isIdentifierOf($target, $identifier)) {
            return null;
        }

        return $this->lookUp($context, $context->key, $target, $identifier);
    }

    /**
     * The model of an identifier of a key: while the values of the context are looked up
     * together (`lookingUpTogether()`), the first call resolves the identifiers and
     * references of every value, with one call to `resolveMany()` per key, and an identifier
     * found that way is answered from it. Otherwise it is looked up on its own: the
     * database may find a row under another spelling than the one its column stores (`01`
     * for `1`, or another case under a case-insensitive collation), which `resolveMany()`
     * can't map back to the identifier, so an identifier the batch didn't find costs one
     * more query.
     */
    protected function lookUp(ReferenceContext $context, string $key, JsonReference $target, string $identifier): ?Model
    {
        $batch = $this->batchOf($context);
        if (isset($this->batches[$batch])) {
            $this->batches[$batch]['found'] ??= $this->resolveBatch($this->batches[$batch]['values'], $this->batches[$batch]['context']);
            $found = $this->batches[$batch]['found'][$key][$identifier] ?? null;
            if (! is_null($found)) {
                return $found;
            }
        }

        return $this->query($target)->where($target->column(), $identifier)->first();
    }

    /**
     * The values looked up together are those of a relation and key of an owner's attribute.
     */
    private function batchOf(ReferenceContext $context): string
    {
        return implode('|', [$context->ownerClass, spl_object_id($context->owner ?? $this), $context->attribute, $context->relation ?? '', $context->key, $context->target->describe()]);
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
            $models = $this->resolveMany(array_values(array_unique($group['identifiers'])), new ReferenceContext(
                operation: $context->operation,
                key: $key,
                target: $group['target'],
                ownerClass: $context->ownerClass,
                owner: $context->owner,
                attribute: $context->attribute,
                path: $context->path,
                relation: $context->relation,
            ));
            $found[$key] = $models;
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
