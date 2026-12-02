<?php

namespace Folklore\JsonData\Support;

use Closure;
use Folklore\JsonData\PathPattern;
use Illuminate\Contracts\Support\Arrayable;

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
    /**
     * Calls the reducer for each path of the data that matches one of the patterns, in
     * turn, with the data so far, the path and its value in the data so far. The paths
     * are those of the data it is given, or the given paths (`Paths::all()` of the data
     * before an earlier reduce): a value the reducer adds isn't visited.
     *
     * @param  array<array-key, string|PathPattern>  $patterns
     * @param  Closure(mixed, int|string, mixed): mixed  $reducer
     * @param  list<int|string>|null  $paths
     * @return array<array-key, mixed>
     */
    public static function reduce(array $patterns, mixed $data, Closure $reducer, ?array $paths = null): array
    {
        foreach (self::matching($patterns, $data, $paths) as $path) {
            $data = $reducer($data, $path, data_get($data, $path));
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
        $compiled = array_map(PathPattern::from(...), array_values($patterns));
        $matching = [];
        foreach ($paths ?? self::all($data) as $path) {
            foreach ($compiled as $pattern) {
                if ($pattern->matches($path, $data)) {
                    $matching[] = $path;

                    break;
                }
            }
        }

        return $matching;
    }

    /**
     * The regular expression of a pattern: `**` matches any characters, `*` one segment
     * without a dot, and the rest of the pattern matches literally.
     */
    public static function expression(string $pattern): string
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
            // `**` matches the paths under the branch, not the branch itself
            if ($data instanceof Arrayable && ! is_null($segment)) {
                $data = $data->toArray();
            }
            $reached = is_null($segment) ? ! is_null($data) : is_array($data) && count($data) > 0;

            return count($ambiguous) > 0 && $reached ? [$keys] : [];
        }
        if ($data instanceof Arrayable) {
            $data = $data->toArray();
        }
        if (! is_array($data)) {
            return [];
        }

        $children = $segment === '*' ? array_keys($data) : (array_key_exists($segment, $data) ? [$segment] : []);

        $found = [];
        foreach ($children as $key) {
            $value = $data[$key];
            if (! $pattern->meetsAt(count($keys) + 1, $value instanceof Arrayable ? $value->toArray() : $value)) {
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
     * @return list<int|string>
     */
    public static function all(mixed $data): array
    {
        return array_keys(self::flatten($data));
    }

    /**
     * Every path of the data, with its value, branches included: a branch, a non-empty
     * array, maps to null, and its children follow it. An arrayable value, such as a
     * model or a collection, is walked as its array. Data that isn't iterable has no
     * paths.
     *
     * @return array<int|string, mixed>
     */
    private static function flatten(mixed $data, string $prefix = ''): array
    {
        if (! is_iterable($data)) {
            return [];
        }

        $paths = [];
        foreach ($data as $key => $value) {
            if (! is_int($key) && ! is_string($key)) {
                continue;
            }
            if ($value instanceof Arrayable) {
                $value = $value->toArray();
            }
            $path = $prefix.$key;
            if (is_array($value) && count($value) > 0) {
                $paths[$path] = null;
                // Not array_merge(), which would renumber the integer keys of an object
                foreach (self::flatten($value, $path.'.') as $child => $childValue) {
                    $paths[$child] = $childValue;
                }
            } else {
                $paths[$path] = $value;
            }
        }

        return $paths;
    }
}
