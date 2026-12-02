<?php

namespace Folklore\JsonData\Contracts;

use Folklore\JsonData\ReferenceContext;
use Illuminate\Database\Eloquent\Model;

/**
 * A reference handler that prepares the pending values of one key together, when the owner
 * is saved, so that it looks up the existing models they name in one query instead of one
 * per value (docs/json-data.md, "When the model is saved"). Optional: the cast calls
 * `prepare()` for each value of a handler that doesn't implement it. The default handler,
 * `ModelReferences`, implements it.
 */
interface PreparesManyReferences
{
    /**
     * Turns values of the context's key into models, as `prepare()` does for each one.
     * The cast then checks `allows()` for each model, in the order of the values.
     *
     * @param  array<string, mixed>  $values  By path in the attribute (`gallery.0`).
     * @param  ReferenceContext  $context  The context of the values, without a path: each
     *                                     value's path is the key of `$values`.
     * @return array<string, Model|null> By path; null, or left out, when the value is not
     *                                   something this handler takes.
     */
    public function prepareMany(array $values, ReferenceContext $context): array;
}
