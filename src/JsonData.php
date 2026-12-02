<?php

namespace Folklore\JsonData;

use Closure;
use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\Exceptions\InvalidJsonReference;
use Folklore\JsonData\Schema\Compiler;
use Folklore\JsonData\Schema\Filler;
use Folklore\JsonData\Schema\ObjectType;
use Folklore\JsonData\Schema\Schemas;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use WeakMap;

/**
 * The registry of reference keys in JSON data, like Eloquent's morph map
 * (docs/json-data.md, docs/decisions/0005). It is set in a service provider:
 *
 *     JsonData::map([
 *         'media' => JsonReference::to(Media::class)->by('uid')->using(MediaReferences::class),
 *         'prize' => [Prize::class, 'handle'],
 *         'blocks' => Block::class,
 *     ]);
 *
 * Without `enforceMap()`, a key that isn't mapped falls back to the relation of the same
 * name on the model that holds it, as in 1.x.
 *
 * The keys and the hooks belong to the current application: they are held in its
 * container, so that a new application, such as the one each test boots, starts without
 * them, and a service provider that sets them on every boot sets them once per application
 * (docs/json-data.md, "Hooks").
 */
final class JsonData
{
    /**
     * A key: a letter, then letters, digits, `_` or `-`. Mapped keys are lowercase by
     * convention; unmapped 1.x keys are relation names, which may be in camel case.
     */
    public const string KEY_PATTERN = '[A-Za-z][A-Za-z0-9_-]*';

    /**
     * The registry of the application that was last resolved, by its container.
     *
     * @var WeakMap<Container, JsonDataRegistry>|null
     */
    private static ?WeakMap $registries = null;

    /**
     * Maps keys to their targets. Can be called more than once: a later call adds keys.
     * Mapping a key again to the same target does nothing; to another target, it throws.
     *
     * @param  array<string, mixed>  $map  A model class, a `[model, column]` pair or a JsonReference, by key.
     */
    public static function map(array $map): void
    {
        $targets = [];
        foreach ($map as $key => $definition) {
            if (preg_match('/^'.self::KEY_PATTERN.'$/', $key) !== 1) {
                throw InvalidJsonReference::invalidKey($key);
            }
            $target = JsonReference::from($key, $definition);
            $existing = self::registry()->map[$key] ?? $targets[$key] ?? null;
            if ($existing !== null && ! $existing->equals($target)) {
                throw InvalidJsonReference::conflictingKey($key, $existing->describe(), $target->describe());
            }
            $targets[$key] = $target;
        }

        self::registry()->map = array_merge(self::registry()->map, $targets);
    }

    /**
     * Maps the given keys, and rejects every key that isn't mapped, on read and on write.
     *
     * @param  array<string, mixed>  $map
     */
    public static function enforceMap(array $map = []): void
    {
        self::map($map);
        self::registry()->enforced = true;
    }

    public static function enforcesMap(): bool
    {
        return self::registry()->enforced;
    }

    /**
     * @return array<string, JsonReference>
     */
    public static function keys(): array
    {
        return self::registry()->map;
    }

    public static function target(string $key): ?JsonReference
    {
        return self::registry()->map[$key] ?? null;
    }

    /**
     * The keys whose target is this model or one it extends, in the order they were mapped.
     *
     * @param  Model|class-string<Model>  $model
     * @return list<string>
     */
    public static function keysFor(Model|string $model): array
    {
        return array_keys(array_filter(
            self::registry()->map,
            fn (JsonReference $target): bool => $target->accepts($model),
        ));
    }

    /**
     * The key written for a model by default: the first one mapped to it.
     *
     * @param  Model|class-string<Model>  $model
     */
    public static function keyFor(Model|string $model): ?string
    {
        return self::keysFor($model)[0] ?? null;
    }

    /**
     * Parses a stored reference. Null when the value is not `{key}://{identifier}`, or,
     * under `enforceMap()`, when its key isn't mapped. Without it, a reference with an
     * unmapped key is returned without a target.
     */
    public static function parse(string $value): ?JsonReferenceEntry
    {
        if (preg_match('#^('.self::KEY_PATTERN.')://(\S+)$#', $value, $matches) !== 1) {
            return null;
        }
        $target = self::registry()->map[$matches[1]] ?? null;
        if ($target === null && self::registry()->enforced) {
            return null;
        }

        return new JsonReferenceEntry($matches[1], $matches[2], $target);
    }

    /**
     * Builds the reference of a model, with the given key or its first mapped key.
     */
    public static function reference(Model $model, ?string $key = null): string
    {
        $key ??= self::keyFor($model) ?? throw InvalidJsonReference::unmappedModel($model::class);
        $target = self::registry()->map[$key] ?? throw InvalidJsonReference::unmappedKey($key);
        if (! $target->accepts($model)) {
            throw InvalidJsonReference::keyForAnotherModel($key, $model::class);
        }
        $identifier = $target->identifierOf($model)
            ?? throw InvalidJsonReference::missingIdentifier($key, $model::class);

        return $key.'://'.$identifier;
    }

    /**
     * Resolves the references of a collection of models together: one query per key for
     * the whole collection, and the relations of unmapped keys eager-loaded. With a depth,
     * the models they resolve to are loaded in turn, one level at a time, such as the
     * blocks of a page's blocks and their media (`depth: 3`).
     *
     * @param  iterable<mixed>  $models
     * @param  list<string>|null  $attributes  The JSON attributes of the given models, or every one.
     * @param  int  $depth  How many levels of resolved models to load: 1, the given models only.
     */
    public static function load(iterable $models, ?array $attributes = null, int $depth = 1): void
    {
        JsonDataCast::load($models, $attributes, $depth);
    }

    /**
     * The references stored in a model's JSON attributes, whether they resolve or not.
     *
     * @param  list<string>|null  $attributes  The JSON attributes, or every one.
     * @return Collection<int, JsonReferenceEntry>
     */
    public static function references(Model $model, ?array $attributes = null): Collection
    {
        return JsonDataCast::references($model, $attributes);
    }

    /**
     * The decoded value of a JSON attribute as it is stored, with its references as
     * `{key}://{identifier}` strings instead of models. A value assigned to a reference
     * path and not saved yet reads as the reference stored before at its path, or null,
     * until the model is saved (docs/json-data.md, "Reading").
     *
     * With `withPending`, those values are put back at their paths, as they were assigned:
     * what `JsonData::fill()` merges its input into.
     *
     * @return array<array-key, mixed>|null
     */
    public static function stored(Model $model, string $attribute, bool $withPending = false): ?array
    {
        return $withPending
            ? JsonDataCast::storedWithPending($model, $attribute)
            : JsonDataCast::stored($model, $attribute);
    }

    /**
     * The value of a JSON attribute to merge an update into: the resolved value, with the
     * stored references that don't resolve put back (a lazy relation that isn't loaded, a
     * related model that is gone), so that writing the value back doesn't replace them
     * with null (docs/json-data.md, "Partial updates"). An attribute that isn't cast with
     * `JsonDataCast`, or whose value isn't an array, is returned as it is.
     */
    public static function withUnresolvedReferences(Model $model, string $attribute): mixed
    {
        return JsonDataCast::getValueWithUnresolvedReferences($model, $attribute);
    }

    /**
     * The schema of a model's JSON attribute (`HasJsonDataSchema`), or null when it has
     * none. Memoized per instance and attribute.
     */
    public static function schema(Model $model, string $attribute): ?ObjectType
    {
        return Schemas::for($model, $attribute);
    }

    /**
     * Puts a flat input into the JSON attributes of a model that have a schema
     * (docs/json-data.md, "Filling"). Each key that a schema declares (a property of its
     * root, or a node's `input()` name) is put at its path, and the other paths are kept;
     * `null` clears a path. The model's own attributes are left to `fill()`.
     *
     * A key that is neither fillable nor in a schema is refused when the root of one of
     * the model's schemas doesn't allow additional keys, which is the default under
     * `enforceMap()`; otherwise it is ignored.
     *
     * @param  array<array-key, mixed>  $input
     *
     * @throws InvalidJsonData
     */
    public static function fill(Model $model, array $input): void
    {
        (new Filler)->fill($model, $input);
    }

    /**
     * Adds a callback that declares the JSON attributes of models without a schema
     * (docs/json-data.md, "Hooks"), such as laravel-folklore's adapter of its 1.x
     * declarations. It is given the model, the attribute, its decoded value and the
     * model's raw attributes, and returns null when it doesn't declare the attribute, or:
     *
     * - `references`: the reference paths, as `path => relation`, or `path => options`
     *   (`relation`, `key`, `using`, `lazy`, `sync`, `delete`, `skip`, `get`, `set`,
     *   `before_set`, `callbacks`);
     * - `columns`: the paths copied into columns, as `path => column`.
     *
     * The callbacks are asked in the order they were added; the first that declares the
     * attribute wins.
     *
     * @param  Closure(Model, string, mixed, array<array-key, mixed>): (array{references?: iterable<mixed>, columns?: array<string, string>}|null)  $declarer
     */
    public static function declareUsing(Closure $declarer): void
    {
        self::registry()->declarers[] = $declarer;
    }

    /**
     * What is declared for a JSON attribute of a model: its reference paths and the
     * columns it is copied into, from its schema, or else from the declarations hook.
     * Empty when nothing declares it. Outside the package, `referencePaths()` reads the
     * reference paths.
     *
     * @param  array<array-key, mixed>  $attributes
     * @return array{references: iterable<mixed>, columns: array<string, string>}
     *
     * @internal
     */
    public static function declarations(Model $model, string $attribute, mixed $value, array $attributes): array
    {
        $schema = Schemas::for($model, $attribute);
        if (! is_null($schema)) {
            $compiled = Compiler::compile($schema);

            return ['references' => $compiled['references'], 'columns' => $compiled['columns']];
        }

        foreach (self::registry()->declarers as $declarer) {
            $declared = $declarer($model, $attribute, $value, $attributes);
            if (is_array($declared)) {
                return [
                    'references' => $declared['references'] ?? [],
                    'columns' => $declared['columns'] ?? [],
                ];
            }
        }

        return ['references' => [], 'columns' => []];
    }

    /**
     * The reference paths declared for a JSON attribute of a model, from its schema or
     * else from the declarations hook (docs/json-data.md, "Reading the declared paths"):
     * one entry per relation and key, in the order they are declared, with the path
     * patterns of its references (`image.*`, `body.**`).
     *
     * `relation` is null for a reference that isn't synced to a relation (a node without
     * one, or a relation given as a callable), and `key` is null when the declaration
     * doesn't name one: the references are then written with the first key mapped to the
     * relation's model, or else with the relation's name.
     *
     * `paths` are the plain patterns, whatever their conditions: they match the references
     * of every variant of a union. `patterns` gives each path with the conditions it applies
     * under (`when`), as data that `PathPattern::from()` and `PathPattern::matching()` read.
     *
     * @param  array<array-key, mixed>|null  $value  The value the declarations are read for, which the declarations hook is given; by default, the attribute's stored value.
     * @return list<array{relation: string|null, key: string|null, paths: list<string>, patterns: list<array{path: string, when: list<array{at: string, key: string, in: list<string>}>}>}>
     *
     * @throws InvalidArgumentException When the attribute isn't cast with `JsonDataCast`.
     */
    public static function referencePaths(Model $model, string $attribute, ?array $value = null): array
    {
        $stored = JsonDataCast::stored($model, $attribute);
        $declared = self::declarations($model, $attribute, $value ?? $stored, $model->getAttributes())['references'];

        $entries = [];
        foreach (JsonDataCast::normalizeJsonDataRelations(is_array($declared) || $declared instanceof Collection ? $declared : []) as $relation) {
            if (! is_array($relation)) {
                continue;
            }
            $relationName = is_string($relation['relation'] ?? null) ? $relation['relation'] : null;
            $key = is_string($relation['key'] ?? null) ? $relation['key'] : null;
            $paths = is_array($relation['path'] ?? null) ? array_values(array_filter($relation['path'], 'is_string')) : [];
            $when = is_array($relation['when'] ?? null) ? $relation['when'] : [];
            $id = serialize([$relationName, $key]);
            $entries[$id] ??= ['relation' => $relationName, 'key' => $key, 'paths' => [], 'patterns' => []];
            $entries[$id]['paths'] = array_values(array_unique([...$entries[$id]['paths'], ...$paths]));
            foreach ($paths as $path) {
                $pattern = (new PathPattern($path, $when))->toArray();
                if (! in_array($pattern, $entries[$id]['patterns'], true)) {
                    $entries[$id]['patterns'][] = $pattern;
                }
            }
        }

        return array_values($entries);
    }

    /**
     * Turns a value that isn't a model, such as an application's entity, into the model or
     * the identifier it stands for, before a handler prepares it (docs/json-data.md,
     * "Hooks"). The callback is given the value and the target of the key being prepared,
     * if any, and returns the value unchanged when it doesn't know it.
     *
     * It is asked last, after the callbacks of `unwrapFirstUsing()`. A later call replaces
     * it, and null removes it; the callbacks of `unwrapFirstUsing()` are kept.
     *
     * @param  (Closure(object, JsonReference|null): mixed)|null  $unwrapper
     */
    public static function unwrapUsing(?Closure $unwrapper): void
    {
        self::registry()->unwrapper = $unwrapper;
    }

    /**
     * Adds a callback asked before the other unwrappers: the ones added before it with this
     * method, then the one of `unwrapUsing()` (docs/json-data.md, "Unwrapping values"). An
     * application uses it to handle its own values, such as an entity that isn't saved yet,
     * without replacing the callback that a package set with `unwrapUsing()`.
     *
     * It is given the same arguments as the callback of `unwrapUsing()`, and returns the
     * value unchanged when it doesn't know it: the next callback is then asked. The first
     * callback that returns something else wins.
     *
     * @param  Closure(object, JsonReference|null): mixed  $unwrapper
     */
    public static function unwrapFirstUsing(Closure $unwrapper): void
    {
        array_unshift(self::registry()->firstUnwrappers, $unwrapper);
    }

    /**
     * The model or identifier a value stands for, through the callbacks of
     * `unwrapFirstUsing()`, then the one of `unwrapUsing()`: the first that doesn't return
     * the value unchanged wins. Models, scalars and arrays are returned as they are.
     */
    public static function unwrap(mixed $value, ?JsonReference $target = null): mixed
    {
        if (! is_object($value) || $value instanceof Model) {
            return $value;
        }

        $unwrappers = self::registry()->firstUnwrappers;
        if (! is_null(self::registry()->unwrapper)) {
            $unwrappers[] = self::registry()->unwrapper;
        }
        foreach ($unwrappers as $unwrapper) {
            $unwrapped = $unwrapper($value, $target);
            if ($unwrapped !== $value) {
                return $unwrapped;
            }
        }

        return $value;
    }

    /**
     * Adds a callback that syncs the references of a relation itself, instead of the sync
     * by kind of relation (docs/json-data.md, "Hooks"). It is given the model, the name
     * of the relation, the relation and the keys of the referenced models, and returns
     * true when it synced them. The callbacks are tried in the order they were added.
     *
     * `$synced` tells what the callback has synced, so that a sync can be planned without
     * writing (`JsonDataCast::syncRelations()` with `pretend`, `json-data:sync-references
     * --dry-run`). It is given the model, the name of the relation and the relation, and
     * returns the keys the callback has synced for it, or null when the callback doesn't
     * sync that relation. Without it, a plan can't tell what the callback would change.
     *
     * @param  Closure(Model, string, Relation<Model, Model, mixed>, list<mixed>): bool  $syncer
     * @param  (Closure(Model, string, Relation<Model, Model, mixed>): (list<mixed>|null))|null  $synced
     */
    public static function syncUsing(Closure $syncer, ?Closure $synced = null): void
    {
        self::registry()->syncers[] = $syncer;
        self::registry()->syncedReaders[] = $synced;
    }

    /**
     * @return list<Closure(Model, string, Relation<Model, Model, mixed>, list<mixed>): bool>
     *
     * @internal
     */
    public static function syncers(): array
    {
        return self::registry()->syncers;
    }

    /**
     * The keys that the callbacks of `syncUsing()` have synced for a relation, from the
     * first callback, in order, whose reader says it syncs the relation. False when no
     * callback syncs it, and null when a callback without a reader comes first, since it
     * may sync it.
     *
     * @param  Relation<Model, Model, mixed>  $relation
     * @return list<mixed>|false|null
     *
     * @internal
     */
    public static function syncedKeys(Model $model, string $relationName, Relation $relation): array|false|null
    {
        foreach (self::registry()->syncers as $index => $syncer) {
            $reader = self::registry()->syncedReaders[$index] ?? null;
            if (is_null($reader)) {
                return null;
            }
            $keys = $reader($model, $relationName, $relation);
            if (is_array($keys)) {
                return $keys;
            }
        }

        return false;
    }

    /**
     * Forgets every key and hook of the current application, the models added with
     * `JsonReferencesRewriteCommand::discoverUsing()` included, and turns `enforceMap()`
     * off. A new application starts without them: a test that boots one needs no flush.
     */
    public static function flush(): void
    {
        $container = Container::getInstance();
        $container->instance(JsonDataRegistry::class, new JsonDataRegistry);
        self::$registries = null;
    }

    /**
     * The keys and hooks of the current application (`Container::getInstance()`), bound in
     * its container the first time they are needed. A new application starts with its own.
     *
     * @internal
     */
    public static function registry(): JsonDataRegistry
    {
        $container = Container::getInstance();
        self::$registries ??= new WeakMap;
        $registry = self::$registries[$container] ?? null;
        if (! is_null($registry)) {
            return $registry;
        }

        if (! $container->bound(JsonDataRegistry::class)) {
            $container->instance(JsonDataRegistry::class, new JsonDataRegistry);
        }

        return self::$registries[$container] = $container->make(JsonDataRegistry::class);
    }
}
