<?php

namespace Folklore\JsonData\Contracts;

use Closure;
use Folklore\JsonData\ReferenceContext;

/**
 * A reference handler that looks up the existing models named by the pending values of one
 * key together, when the owner is saved, with one query instead of one per value
 * (docs/json-data.md, "When the model is saved"). Optional: the default handler,
 * `ModelReferences`, implements it.
 *
 * Only the lookup is grouped. The cast still prepares each value with `prepare()` and checks
 * `allows()` right after it, in the order of the values, so nothing is prepared after a
 * value that `allows()` refuses.
 */
interface LooksUpReferencesTogether
{
    /**
     * Calls `$prepare` once and returns what it returns. `$prepare` prepares the values
     * one by one, through this handler's `prepare()`; while it runs, the handler knows
     * every value and may look up what they name together, on the first lookup. It must
     * have no other effect: creating models, for instance, belongs in `prepare()`.
     *
     * @template TResult
     *
     * @param  array<string, mixed>  $values  By path in the attribute (`gallery.0`).
     * @param  ReferenceContext  $context  The context of the values, without a path.
     * @param  Closure(): TResult  $prepare
     * @return TResult
     */
    public function lookingUpTogether(array $values, ReferenceContext $context, Closure $prepare): mixed;
}
