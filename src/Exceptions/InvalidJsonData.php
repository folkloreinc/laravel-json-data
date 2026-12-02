<?php

namespace Folklore\JsonData\Exceptions;

use InvalidArgumentException;

/**
 * Data that the schema of a JSON column refuses, or a schema that can't be compiled.
 */
class InvalidJsonData extends InvalidArgumentException
{
    /**
     * @param  list<string>  $keys
     */
    public static function unknownKeys(string $model, array $keys): self
    {
        $list = implode(', ', $keys);

        return new self("The keys [{$list}] are neither fillable on [{$model}] nor in the schema of its JSON attributes.");
    }

    public static function unknownKey(string $path): self
    {
        return new self("The key [{$path}] is not in the schema, whose object doesn't allow additional keys.");
    }

    public static function unknownLocale(string $path, string $locale): self
    {
        return new self("[{$locale}] at [{$path}] is not one of the locales of translatable values.");
    }

    public static function unknownVariant(string $path, string $discriminator, mixed $value): self
    {
        $given = is_scalar($value) ? (string) $value : get_debug_type($value);

        return new self("[{$given}] at [{$path}.{$discriminator}] is not one of the variants of its union.");
    }

    public static function unpreparedModel(string $path, mixed $value): self
    {
        $given = get_debug_type($value);

        return new self("A model [{$given}] at [{$path}] is at no reference path of its attribute: nothing prepares it, and it would be stored as its whole array.");
    }

    /**
     * @param  list<int|string>  $keys
     */
    public static function unaddressableKey(array $keys): self
    {
        $path = implode('.', $keys);
        $key = '';
        foreach ($keys as $segment) {
            if (is_string($segment) && (str_contains($segment, '.') || str_contains($segment, '*'))) {
                $key = $segment;

                break;
            }
        }

        return new self("The value at [{$path}] is at a reference path, under the key [{$key}], which has a dot or a star: a reference path can't address it. Use a key without them.");
    }

    public static function invalidPattern(string $path, string $reason): self
    {
        return new self("Invalid path pattern [{$path}]: {$reason}.");
    }

    public static function invalidSchema(string $message): self
    {
        return new self("Invalid JSON data schema: {$message}");
    }
}
