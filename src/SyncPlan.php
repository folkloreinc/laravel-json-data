<?php

namespace Folklore\JsonData;

/**
 * What syncing a relation of a model does, as `JsonDataCast::syncRelations()` gives it by
 * relation name (docs/json-data.md, "Planning a sync"). The keys to attach, detach and
 * delete, whether the sync changes the relation and the references that don't resolve are
 * read from the database when the sync is planned (`pretend`); otherwise they are empty,
 * and `changed` is null.
 */
final class SyncPlan
{
    /**
     * @param  list<mixed>  $ids  As the sync gives them to the relation: ints or strings, or
     *                            the values of a cast of the related model's key.
     * @param  list<int|string>  $attach
     * @param  list<int|string>  $detach
     * @param  list<int|string>  $delete
     * @param  list<JsonReferenceEntry>  $unresolved
     *
     * @internal Built by the cast: its arguments may grow.
     */
    public function __construct(
        /** The name of the relation. */
        public readonly string $relation,
        /** The keys of the referenced models, which the relation is synced to. */
        public readonly array $ids,
        /** False when the relation's `sync` option is a callable that syncs it itself. */
        public readonly bool $sync = true,
        /** Whether the sync changes the relation; null when it can't tell, or isn't planned. */
        public readonly ?bool $changed = null,
        /** The keys the sync would attach. */
        public readonly array $attach = [],
        /** The keys the sync would detach. */
        public readonly array $detach = [],
        /** The keys of the related rows the `delete` option would delete. */
        public readonly array $delete = [],
        /** The references of the relation that don't resolve. */
        public readonly array $unresolved = [],
    ) {}
}
