<?php

namespace Folklore\JsonData;

use Closure;
use Folklore\JsonData\Schema\ObjectType;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * The state behind `JsonData`'s static methods: the keys of the registry and the hooks.
 * One instance per application, bound in its container, so that a new application, such
 * as the one each test boots, starts with no keys and no hooks (docs/json-data.md,
 * "Hooks", #56).
 *
 * @internal
 */
final class JsonDataRegistry
{
    /**
     * @var array<string, JsonReference>
     */
    public array $map = [];

    public bool $enforced = false;

    /**
     * @var list<Closure(Model, string, mixed, array<array-key, mixed>): (array{references?: iterable<mixed>, columns?: array<string, string>}|null)>
     */
    public array $declarers = [];

    /**
     * The callback of `unwrapUsing()`, asked last.
     *
     * @var (Closure(object, JsonReference|null): mixed)|null
     */
    public ?Closure $unwrapper = null;

    /**
     * The callbacks of `unwrapFirstUsing()`, the last added first.
     *
     * @var list<Closure(object, JsonReference|null): mixed>
     */
    public array $firstUnwrappers = [];

    /**
     * @var list<Closure(Model, string, Relation<Model, Model, mixed>, list<mixed>): bool>
     */
    public array $syncers = [];

    /**
     * The readers of the keys each callback of `syncUsing()` has synced, by the callback's
     * index in `$syncers`, null for a callback given without one.
     *
     * @var list<(Closure(Model, string, Relation<Model, Model, mixed>): (list<mixed>|null))|null>
     */
    public array $syncedReaders = [];

    /**
     * The callbacks of `JsonReferencesRewriteCommand::discoverUsing()`.
     *
     * @var list<Closure(): iterable<class-string>>
     */
    public array $discoverers = [];

    /**
     * The model classes that have no attribute cast with `JsonDataCast`, which the service
     * provider's `saving` listener skips without looking at their casts again (#37).
     *
     * @var array<class-string<Model>, true>
     */
    public array $uncast = [];

    /**
     * The schemas shared by the models that give a key (`CachesJsonDataSchema`), by class,
     * attribute, key and locales, in the order they were built (`Schemas::SHARED` at most).
     *
     * @var array<string, ObjectType|null>
     */
    public array $schemas = [];
}
