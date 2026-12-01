<?php

namespace Folklore\JsonData\Support;

use Closure;
use Illuminate\Contracts\Support\Arrayable;

/**
 * Path patterns over decoded JSON data, as the cast's declarations give them
 * (docs/json-data.md, "Paths"): `logo` and `share.image` match that exact path, `*` one
 * segment (`image.*` matches `image.fr`), and `**` any number of segments (`body.**`
 * matches every value under `body`). A segment may end with a condition on a key of the
 * value at that segment, `[type=card]` or `[type=card|video]`: the path matches only when
 * that key's value is one of the values. Keys and values are URL-encoded (`rawurlencode()`).
 * The schema writes one after the segment of a union, with its discriminator.
 *
 * @internal
 */
final class Paths
{
    /**
     * A condition at the end of a segment: `[key=value|value]`.
     */
    private const CONDITION = '/\\[([^\\]=.]+)=([^\\].]*)\\]$/';

    /**
     * The conditions of a pattern, at the end of its segments.
     */
    private const CONDITIONS = '/\\[[^\\]=.]+=[^\\].]*\\](?=\\.|$)/';

    /**
     * Calls the reducer for each path of the data that matches one of the patterns, in
     * turn, with the data so far, the path and its value in the data so far. The paths
     * are those of the data it is given, or the given paths (`Paths::all()` of the data
     * before an earlier reduce): a value the reducer adds isn't visited.
     *
     * @param  array<array-key, string>  $patterns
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
     * @param  array<array-key, string>  $patterns
     * @param  list<int|string>|null  $paths
     * @return list<int|string>
     */
    public static function matching(array $patterns, mixed $data, ?array $paths = null): array
    {
        $compiled = array_map(
            fn (string $pattern) => [self::expression($pattern), self::conditions($pattern)],
            array_values($patterns),
        );
        $matching = [];
        foreach ($paths ?? self::all($data) as $path) {
            foreach ($compiled as [$expression, $conditions]) {
                if (preg_match($expression, (string) $path) === 1 && self::satisfies($conditions, $data, (string) $path)) {
                    $matching[] = $path;

                    break;
                }
            }
        }

        return $matching;
    }

    /**
     * The regular expression of a pattern: `**` matches any characters, `*` one segment
     * without a dot, conditions match nothing of the path, and the rest of the pattern
     * matches literally.
     */
    public static function expression(string $pattern): string
    {
        $pattern = self::withoutConditions($pattern);
        $quoted = preg_quote(str_replace(['**', '*'], ['__full_wildcard__', '__wildcard__'], $pattern), '/');

        return '/^'.str_replace(['__full_wildcard__', '__wildcard__'], ['.*?', '[^\.]+'], $quoted).'$/';
    }

    /**
     * A pattern without its conditions: `blocks.*[type=card].media` is `blocks.*.media`.
     */
    public static function withoutConditions(string $pattern): string
    {
        return preg_replace(self::CONDITIONS, '', $pattern) ?? $pattern;
    }

    /**
     * The condition of a segment, written after it: the key and its values, encoded.
     *
     * @param  list<int|string>  $values
     */
    public static function condition(string $key, array $values): string
    {
        $values = array_map(fn (int|string $value) => self::encode((string) $value), $values);

        return '['.self::encode($key).'='.implode('|', $values).']';
    }

    /**
     * A key or a value of a condition, URL-encoded with its dots.
     */
    private static function encode(string $value): string
    {
        return str_replace('.', '%2E', rawurlencode($value));
    }

    /**
     * The conditions of a pattern, with the number of segments of the path up to the
     * value they apply to. A condition after `**` has no fixed position, and is ignored.
     *
     * @return list<array{segments: int, key: string, values: list<string>}>
     */
    private static function conditions(string $pattern): array
    {
        $conditions = [];
        $count = 0;
        foreach (explode('.', $pattern) as $segment) {
            $count++;
            if ($segment === '**') {
                break;
            }
            if (preg_match(self::CONDITION, $segment, $matches) !== 1) {
                continue;
            }
            $conditions[] = [
                'segments' => $count,
                'key' => rawurldecode($matches[1]),
                'values' => array_map(rawurldecode(...), explode('|', $matches[2])),
            ];
        }

        return $conditions;
    }

    /**
     * Whether the values at a path of the data meet the conditions of its pattern.
     *
     * @param  list<array{segments: int, key: string, values: list<string>}>  $conditions
     */
    private static function satisfies(array $conditions, mixed $data, string $path): bool
    {
        if (count($conditions) === 0) {
            return true;
        }

        $segments = explode('.', $path);
        foreach ($conditions as $condition) {
            $value = data_get($data, [...array_slice($segments, 0, $condition['segments']), $condition['key']]);
            if (! is_string($value) && ! is_int($value)) {
                return false;
            }
            if (! in_array((string) $value, $condition['values'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The values that a pattern reaches through a key containing a dot or a star, as lists
     * of keys: joined with dots, their paths would have other segments, so `matching()`
     * can't match them and `data_get()` can't read them. A pattern is followed segment by
     * segment, with its conditions; under `**`, which matches joined paths of any length,
     * the keys aren't followed, and the branch is given when a key before it has a dot or a
     * star. Null values are left out.
     *
     * @param  array<array-key, string>  $patterns
     * @return list<list<int|string>>
     */
    public static function unaddressable(array $patterns, mixed $data): array
    {
        $found = [];
        foreach ($patterns as $pattern) {
            foreach (self::unaddressableUnder(explode('.', $pattern), $data, []) as $keys) {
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
    private static function unaddressableUnder(array $segments, mixed $data, array $keys): array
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

        $condition = null;
        if (preg_match(self::CONDITION, $segment, $matches) === 1) {
            $condition = [rawurldecode($matches[1]), array_map(rawurldecode(...), explode('|', $matches[2]))];
            $segment = self::withoutConditions($segment);
        }
        $children = $segment === '*' ? array_keys($data) : (array_key_exists($segment, $data) ? [$segment] : []);

        $found = [];
        foreach ($children as $key) {
            $value = $data[$key];
            if (! is_null($condition)) {
                $given = is_array($value) || $value instanceof Arrayable ? data_get($value, [$condition[0]]) : null;
                if ((! is_string($given) && ! is_int($given)) || ! in_array((string) $given, $condition[1], true)) {
                    continue;
                }
            }
            array_push($found, ...self::unaddressableUnder($segments, $value, [...$keys, $key]));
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
