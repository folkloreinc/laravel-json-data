<?php

namespace Folklore\JsonData\Tests\Feature\Fixtures;

use Folklore\JsonData\ModelReferences;
use Folklore\JsonData\ReferenceContext;
use Illuminate\Database\Eloquent\Model;

/**
 * A handler whose `prepare()` has a side effect, as laravel-folklore's `MediaReferences`
 * ingests a file or a URL: `new:{handle}` creates that prize. It refuses the prize whose
 * handle is `secret`, and records the values it prepared, in order.
 */
class CreatingPrizes extends ModelReferences
{
    /** @var list<mixed> */
    public static array $prepared = [];

    public function prepare(mixed $value, ReferenceContext $context): ?Model
    {
        self::$prepared[] = $value;
        if (is_string($value) && str_starts_with($value, 'new:')) {
            return Prize::create(['handle' => substr($value, 4)]);
        }

        return parent::prepare($value, $context);
    }

    public function allows(Model $resolved, ReferenceContext $context): bool
    {
        return $resolved->getAttribute('handle') !== 'secret';
    }
}
