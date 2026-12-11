<?php

namespace Folklore\JsonData\Support;

use Closure;
use Folklore\JsonData\PathPattern;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Enumerable;
use stdClass;

/**
 * Path patterns over decoded JSON data, as the cast's declarations give them
 * (docs/json-data.md, "Paths"): `logo` and `share.image` match that exact path, `*` one
 * segment (`image.*` matches `image.fr`), and `**` any number of segments (`body.**`
 * matches every value under `body`). The conditions of a pattern are data beside it, in a
 * `PathPattern`; a string is a pattern without conditions.
 *
 * @internal
 */
final class Paths
{
    private static int $walks = 0;

    /**
     * The regular expression of each pattern (`expression()`), compiled once.
     *
     * @var array<string, string>
     */
    private static array $expressions = [];

    /**
     * Calls the reducer for each path of the data that matches one of the patterns, in
     * turn, with the data so far, the path and its value in the data so far. The paths
     * are those of the data it is given, or the given paths (`Paths::all()` of the data
     * before an earlier reduce): a value the reducer adds isn't visited, and a given path
     * that the data no longer has is skipped.
     *
     * @param  array<array-key, string|PathPattern>  $patterns
     * @param  Closure(mixed, int|string, mixed): mixed  $reducer
     * @param  list<int|string>|null  $paths
     * @return array<array-key, mixed>
     */
    public static function reduce(array $patterns, mixed $data, Closure $reducer, ?array $paths = null): array
    {
        $missing = new stdClass;
        foreach (self::matching($patterns, $data, $paths) as $path) {
            $value = data_get($data, $path, $missing);
            // Given paths may be gone: an earlier reducer replaced the branch they were under
            if ($value !== $missing) {
                $data = $reducer($data, $path, $value);
            }
        }

        return (array) $data;
    }

    /**
     * The paths of the data that match one of the patterns, in the order of the data,
     * each once. A path is a key at the top level, which may be an integer, or keys
     * joined with dots. Branches are paths too: `body.**` matches `body.content` and
     * `body.content.0`.
     *
     * Given the paths of the data, it matches them instead of flattening the data again.
     *
     * @param  array<array-key, string|PathPattern>  $patterns
     * @param  list<int|string>|null  $paths
     * @return list<int|string>
     */
    public static function matching(array $patterns, mixed $data, ?array $paths = null): array
    {
        $paths ??= self::all($data);
        $matching = [];
        // Each pattern filters the whole list at once; the paths keep their index in it, so
        // that those of several patterns come back in the order of the data, each once
        foreach ($patterns as $pattern) {
            $matching += PathPattern::from($pattern)->filter($paths, $data);
        }
        if (count($patterns) > 1) {
            ksort($matching);
        }

        return array_values($matching);
    }

    /**
     * The paths whose path matches one of the patterns, whatever the values at their
     * conditions, in their order. Given to `matching()` or `reduce()` with any of these
     * patterns instead of every path of the data, they give the same paths, since a path
     * that matches a pattern is among them, but there are fewer to match. The conditions are
     * left to `matching()`: the values they read may change between two reduces.
     *
     * @param  array<array-key, string|PathPattern>  $patterns
     * @param  list<int|string>  $paths
     * @return list<int|string>
     *
     * @internal
     */
    public static function candidates(array $patterns, array $paths): array
    {
        $candidates = [];
        foreach ($patterns as $pattern) {
            $candidates += array_intersect_key($paths, preg_grep(self::expression(is_string($pattern) ? $pattern : $pattern->path), $paths) ?: []);
        }
        ksort($candidates);

        return array_values($candidates);
    }

    /**
     * The regular expression of a pattern: `**` matches any characters, `*` one segment
     * without a dot, and the rest of the pattern matches literally.
     */
    public static function expression(string $pattern): string
    {
        return self::$expressions[$pattern] ??= self::compile($pattern);
    }

    private static function compile(string $pattern): string
    {
        $quoted = preg_quote(str_replace(['**', '*'], ['__full_wildcard__', '__wildcard__'], $pattern), '/');

        return '/^'.str_replace(['__full_wildcard__', '__wildcard__'], ['.*?', '[^\.]+'], $quoted).'$/';
    }

    /**
     * The values that a pattern reaches through a key containing a dot or a star, as lists
     * of keys: joined with dots, their paths would have other segments, so `matching()`
     * can't match them and `data_get()` can't read them. A pattern is followed segment by
     * segment, with its conditions; under `**`, which matches joined paths of any length,
     * the keys aren't followed, and the branch is given when a key before it has a dot or a
     * star. Null values are left out.
     *
     * @param  array<array-key, string|PathPattern>  $patterns
     * @return list<list<int|string>>
     */
    public static function unaddressable(array $patterns, mixed $data): array
    {
        $found = [];
        foreach ($patterns as $pattern) {
            $pattern = PathPattern::from($pattern);
            foreach (self::unaddressableUnder($pattern, explode('.', $pattern->path), $data, []) as $keys) {
                if (! in_array($keys, $found, true)) {
                    $found[] = $keys;
                }
            }
        }

        return $found;
    }

    /**
     * @param  list<string>  $segments  The segments of the pattern left.
     * @param  list<int|string>  $keys  The keys of the data so far.
     * @return list<list<int|string>>
     */
    private static function unaddressableUnder(PathPattern $pattern, array $segments, mixed $data, array $keys): array
    {
        $segment = array_shift($segments);
        if (is_null($segment) || str_starts_with($segment, '**')) {
            $ambiguous = array_filter($keys, fn (int|string $key) => is_string($key) && (str_contains($key, '.') || str_contains($key, '*')));
            // A model at the end of a pattern is reached; `**` doesn't walk into its attributes
            if ($data instanceof Model && ! is_null($segment)) {
                $data = null;
            }
            // `**` matches the paths under the branch, not the branch itself
            if ($data instanceof Arrayable && ! is_null($segment)) {
                $data = $data instanceof Enumerable ? $data->all() : $data->toArray();
            }
            $reached = is_null($segment) ? ! is_null($data) : is_array($data) && count($data) > 0;

            return count($ambiguous) > 0 && $reached ? [$keys] : [];
        }
        // A model is prepared at its path: its attributes aren't data of the value
        if ($data instanceof Model) {
            return [];
        }
        if ($data instanceof Arrayable) {
            $data = $data instanceof Enumerable ? $data->all() : $data->toArray();
        }
        if (! is_array($data)) {
            return [];
        }

        $children = $segment === '*' ? array_keys($data) : (array_key_exists($segment, $data) ? [$segment] : []);

        $found = [];
        foreach ($children as $key) {
            $value = $data[$key];
            if (! $pattern->meetsAt(count($keys) + 1, $value)) {
                continue;
            }
            array_push($found, ...self::unaddressableUnder($pattern, $segments, $value, [...$keys, $key]));
        }

        return $found;
    }

    /**
     * Every path of the data, branches included, in the order of the data. Reducing the
     * data with these paths keeps visiting the data as it was: the models a reducer puts
     * in it aren't walked as their arrays by the next patterns.
     *
     * An arrayable value, such as a model or a collection, is walked as its array. Without
     * `$walkModels`, as when a value is assigned, a model is a path of its own, whose
     * attributes aren't read, and a collection is walked as its items.
     *
     * @return list<int|string>
     */
    public static function all(mixed $data, bool $walkModels = true): array
    {
        self::$walks++;
        $paths = [];
        self::collect($data, '', $walkModels, $paths);

        return array_keys($paths);
    }

    /**
     * How many times the data of a value was walked for its paths (`all()`), for the tests
     * that count them.
     *
     * @internal
     */
    public static function walks(): int
    {
        return self::$walks;
    }

    /**
     * Adds the paths of the data under a prefix: a branch, a non-empty array, is followed
     * by its children. Data that isn't iterable has no paths.
     *
     * @param  array<int|string, true>  $paths
     */
    private static function collect(mixed $data, string $prefix, bool $walkModels, array &$paths): void
    {
        if (! is_iterable($data)) {
            return;
        }

        foreach ($data as $key => $value) {
            if (! is_int($key) && ! is_string($key)) {
                continue;
            }
            $path = $prefix.$key;
            if (! $walkModels && $value instanceof Model) {
                $paths[$path] = true;

                continue;
            }
            if ($value instanceof Arrayable && ($walkModels || ! $value instanceof Enumerable)) {
                $value = $value->toArray();
            }
            $paths[$path] = true;
            if ((is_array($value) || $value instanceof Enumerable) && count($value) > 0) {
                self::collect($value, $path.'.', $walkModels, $paths);
            }
        }
    }
}
