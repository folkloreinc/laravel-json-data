<?php

namespace Folklore\JsonData;

use Folklore\JsonData\Exceptions\InvalidJsonData;
use Folklore\JsonData\Support\Paths;

/**
 * A declared reference path, with the conditions it applies under (docs/json-data.md,
 * "Paths"). The path is plain: `logo` and `share.image` match that exact path, `*` one
 * segment (`image.*` matches `image.fr`), and `**` any number of segments (`body.**`
 * matches every value under `body`). Every other character matches itself.
 *
 * A condition is data beside the path, as a union's discriminator gives it: the path
 * matches only when the value at `at`, a pattern of the first segments of the path, has
 * `key` with one of the values `in`. `blocks.*.media` when
 * `['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]` matches `blocks.0.media` when
 * `blocks.0.type` is `image` (docs/decisions/0024).
 *
 *     PathPattern::matching(
 *         array_merge(...array_column(JsonData::referencePaths($page, 'data'), 'patterns')),
 *         JsonData::stored($page, 'data'),
 *     );
 *     // ['hero.media', 'blocks.0.media', 'blocks.2.blocks.0.media']
 */
final class PathPattern
{
    /**
     * The conditions, all of which must be met: the pattern of the first segments of the
     * path the value is at, the key of the value and the values it may have.
     *
     * @var list<array{at: string, key: string, in: list<string>}>
     */
    public readonly array $when;

    /**
     * The conditions, with the number of segments of `at`.
     *
     * @var list<array{segments: int, key: string, in: list<string>}>
     */
    private array $conditions = [];

    private ?string $expression = null;

    /**
     * @param  string  $path  The path pattern.
     * @param  array<array-key, mixed>  $when  The conditions, as `['at' => 'blocks.*', 'key' => 'type', 'in' => ['image']]`.
     *
     * @throws InvalidJsonData When a condition isn't at a fixed segment of the path, before any `**`, or has no key or no value.
     */
    public function __construct(
        public readonly string $path,
        array $when = [],
    ) {
        $segments = explode('.', $path);
        $normalized = [];
        foreach ($when as $condition) {
            $at = is_array($condition) ? ($condition['at'] ?? null) : null;
            $key = is_array($condition) ? ($condition['key'] ?? null) : null;
            $values = is_array($condition) ? ($condition['in'] ?? null) : null;
            if (! is_string($at) || ! is_string($key) || ! is_array($values)) {
                throw InvalidJsonData::invalidPattern($path, 'a condition has an `at` pattern, a `key` and the values it is `in`');
            }
            $atSegments = explode('.', $at);
            if ($at === '' || array_slice($segments, 0, count($atSegments)) !== $atSegments) {
                throw InvalidJsonData::invalidPattern($path, "the condition at [{$at}] is not at the first segments of the path");
            }
            // `**` matches any characters, dots included, in whatever segment it is (`x**`)
            if (str_contains($at, '**')) {
                throw InvalidJsonData::invalidPattern($path, "the condition at [{$at}] is under `**`, which matches any number of segments: it has no fixed position");
            }
            if ($key === '') {
                throw InvalidJsonData::invalidPattern($path, "the condition at [{$at}] has no key");
            }
            $in = [];
            foreach ($values as $value) {
                if (! is_string($value) && ! is_int($value)) {
                    throw InvalidJsonData::invalidPattern($path, "the condition at [{$at}] has a value that is not a string or an integer");
                }
                $in[] = (string) $value;
            }
            if (count($in) === 0) {
                throw InvalidJsonData::invalidPattern($path, "the condition at [{$at}] has no value");
            }
            $normalized[] = ['at' => $at, 'key' => $key, 'in' => $in];
            $this->conditions[] = ['segments' => count($atSegments), 'key' => $key, 'in' => $in];
        }
        $this->when = $normalized;
    }

    /**
     * A pattern from a path, or from its array (`toArray()`, an entry of the `patterns` of
     * `JsonData::referencePaths()`).
     *
     * @param  self|string|array{path: string, when?: array<array-key, mixed>}  $pattern
     */
    public static function from(self|string|array $pattern): self
    {
        return match (true) {
            $pattern instanceof self => $pattern,
            is_string($pattern) => new self($pattern),
            default => new self($pattern['path'], $pattern['when'] ?? []),
        };
    }

    /**
     * The paths of the data that match one of the patterns, in the order of the data, each
     * once. A path is a key at the top level, which may be an integer, or keys joined with
     * dots. Branches are paths too: `body.**` matches `body.content` and `body.content.0`.
     * A model or a collection in the data is walked as its array.
     *
     * @param  iterable<self|string|array{path: string, when?: array<array-key, mixed>}>  $patterns
     * @return list<int|string>
     */
    public static function matching(iterable $patterns, mixed $data): array
    {
        $compiled = [];
        foreach ($patterns as $pattern) {
            $compiled[] = self::from($pattern);
        }

        return Paths::matching($compiled, $data);
    }

    /**
     * Whether a path of the data matches the pattern, and the values at its conditions meet
     * them.
     */
    public function matches(int|string $path, mixed $data): bool
    {
        $path = (string) $path;

        return preg_match($this->expression(), $path) === 1 && $this->meets($path, $data);
    }

    /**
     * The paths of the data that match the pattern, and whose values at its conditions meet
     * them, with their keys in the given list: one regular expression filters the whole list
     * (`preg_grep()`), instead of a call to `matches()` per path.
     *
     * @param  array<int, int|string>  $paths
     * @return array<int, int|string>
     *
     * @internal
     */
    public function filter(array $paths, mixed $data): array
    {
        // A path on which the expression fails (a backtrack limit) isn't given, as `matches()`
        $matching = array_intersect_key($paths, preg_grep($this->expression(), $paths) ?: []);
        if (count($this->conditions) === 0) {
            return $matching;
        }

        return array_filter($matching, fn (int|string $path) => $this->meets((string) $path, $data));
    }

    /**
     * Whether the values at the conditions of a path that matches the pattern meet them.
     */
    private function meets(string $path, mixed $data): bool
    {
        if (count($this->conditions) === 0) {
            return true;
        }

        $segments = explode('.', $path);
        foreach ($this->conditions as $condition) {
            if (! in_array(self::discriminator(data_get($data, array_slice($segments, 0, $condition['segments'])), $condition['key']), $condition['in'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the value at the given segments of a path meets the condition at that segment:
     * true when there is none.
     *
     * @internal
     */
    public function meetsAt(int $segments, mixed $value): bool
    {
        foreach ($this->conditions as $condition) {
            if ($condition['segments'] === $segments && ! in_array(self::discriminator($value, $condition['key']), $condition['in'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the pattern matches values at any depth (`body.**`).
     */
    public function isRecursive(): bool
    {
        return str_contains($this->path, '**');
    }

    /**
     * @return array{path: string, when: list<array{at: string, key: string, in: list<string>}>}
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'when' => $this->when];
    }

    /**
     * The regular expression of the path: `**` matches any characters, `*` one segment
     * without a dot, and the rest matches literally.
     */
    private function expression(): string
    {
        return $this->expression ??= Paths::expression($this->path);
    }

    /**
     * The value of a key of an object of the data as a string, or null when it isn't a
     * string or an integer.
     */
    private static function discriminator(mixed $value, string $key): ?string
    {
        $given = is_array($value) || is_object($value) ? data_get($value, [$key]) : null;

        return is_string($given) || is_int($given) ? (string) $given : null;
    }
}
