<?php

namespace Folklore\JsonData\Schema;

use Folklore\JsonData\Contracts\LocaleResolver;
use Folklore\JsonData\Exceptions\InvalidJsonData;
use Illuminate\Container\Container;
use Illuminate\Support\Arr;
use WeakMap;

/**
 * Compiles a schema into what the cast and `JsonData::fill()` read: the declarations of
 * its reference paths and extracted columns, in the shape of the declarations hook, and
 * the keys of the flat input it reads. Memoized per schema.
 *
 * @internal
 */
final class Compiler
{
    /**
     * @var WeakMap<ObjectType, array{references: list<array<string, mixed>>, columns: array<string, string>, inputs: array<string, array{list<string>, Type}>}>|null
     */
    private static ?WeakMap $compiled = null;

    /**
     * @var list<array<string, mixed>>
     */
    private array $references = [];

    /**
     * @var array<string, string>
     */
    private array $columns = [];

    /**
     * @var array<string, array{list<string>, Type}>
     */
    private array $inputs = [];

    /**
     * @return array{references: list<array<string, mixed>>, columns: array<string, string>, inputs: array<string, array{list<string>, Type}>}
     */
    public static function compile(ObjectType $schema): array
    {
        self::$compiled ??= new WeakMap;
        if (isset(self::$compiled[$schema])) {
            return self::$compiled[$schema];
        }

        $compiler = new self;
        $compiler->walk($schema, [], false);

        return self::$compiled[$schema] = [
            'references' => $compiler->references,
            'columns' => $compiler->columns,
            'inputs' => $compiler->inputs,
        ];
    }

    /**
     * @param  list<string>  $segments  The path of the node, with `*` for the items of lists and maps.
     * @param  bool  $repeated  Whether the node is under a list, a map or a union, where it has no input key or column of its own.
     * @param  list<array{at: string, key: string, in: list<string>}>  $when  The conditions of the unions the node is under.
     */
    private function walk(Type $node, array $segments, bool $repeated, array $when = []): void
    {
        if ($repeated && ! is_null($node->getInput())) {
            throw InvalidJsonData::invalidSchema('A node under a list, a map or a union can\'t be read from an input key: ['.implode('.', $segments).'].');
        }

        match (true) {
            $node instanceof ObjectType => $this->walkObject($node, $segments, $repeated, $when),
            $node instanceof ListType, $node instanceof MapType => $this->walk($node->getOf(), [...$segments, '*'], true, $when),
            $node instanceof UnionType => $this->walkUnion($node, $segments, $when),
            $node instanceof ScalarType => $this->walkScalar($node, $segments, $repeated, $when),
            $node instanceof DocumentType => $this->walkDocument($node, $segments, $when),
            default => null,
        };

        if ($node instanceof ObjectType || $node instanceof ListType || $node instanceof MapType || $node instanceof AnyType) {
            foreach ($node->getPaths() as $path => $reference) {
                $this->walkPath($reference, [...$segments, ...explode('.', $path)], $when);
            }
        }
    }

    /**
     * The variants of a union, at the union's path, with a condition on its discriminator
     * beside the paths of their references: a variant's references apply only to the
     * objects of its type (`blocks.*.media` when `blocks.*` has the `type` `card`).
     *
     * @param  list<string>  $segments
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     */
    private function walkUnion(UnionType $node, array $segments, array $when): void
    {
        // The root is an object: a union always has a segment of its own
        $at = implode('.', $segments);
        foreach ($node->getVariants() as $value => $variant) {
            $this->walk($variant, $segments, true, [...$when, ['at' => $at, 'key' => $node->getDiscriminator(), 'in' => [(string) $value]]]);
        }
    }

    /**
     * A reference node of `paths()`, at its path under the node it is chained on.
     *
     * @param  list<string>  $segments
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     */
    private function walkPath(ReferenceType $node, array $segments, array $when): void
    {
        $path = implode('.', $segments);
        if (! is_null($node->getExtract())) {
            throw InvalidJsonData::invalidSchema("A node of paths() can't be extracted into a column: [{$path}].");
        }
        if (! is_null($node->getInput())) {
            throw InvalidJsonData::invalidSchema("A node of paths() can't be read from an input key: [{$path}].");
        }

        $this->addReference($this->reference($node, $node->isTranslatable() ? $path.'.*' : $path, $when));
    }

    /**
     * @param  list<string>  $segments
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     */
    private function walkObject(ObjectType $node, array $segments, bool $repeated, array $when): void
    {
        if (count($segments) > 0 && $node->isValidatingOnSave()) {
            throw InvalidJsonData::invalidSchema('validatesOnSave() is an option of the root of a schema: ['.implode('.', $segments).'].');
        }
        foreach ($node->getProperties() as $name => $property) {
            $path = [...$segments, $name];
            // The root's properties are read by their name, others only by their input key
            $input = $property->getInput() ?? (count($segments) === 0 ? $name : null);
            if (! $repeated && ! is_null($input)) {
                if (isset($this->inputs[$input])) {
                    throw InvalidJsonData::invalidSchema("Two nodes are read from the input key [{$input}].");
                }
                $this->inputs[$input] = [$path, $property];
            }
            $this->walk($property, $path, $repeated, $when);
        }
    }

    /**
     * @param  list<string>  $segments
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     */
    private function walkScalar(ScalarType $node, array $segments, bool $repeated, array $when): void
    {
        $path = implode('.', $segments);

        if ($node instanceof ReferenceType) {
            $this->addReference($this->reference($node, $node->isTranslatable() ? $path.'.*' : $path, $when));
        }

        $column = $node->getExtract();
        if (is_null($column)) {
            return;
        }
        if ($repeated) {
            throw InvalidJsonData::invalidSchema("A node under a list, a map or a union can't be extracted into a column: [{$path}].");
        }
        if (! $node->isTranslatable()) {
            $this->column($path, $column);

            return;
        }
        if (! str_contains($column, '{locale}')) {
            throw InvalidJsonData::invalidSchema("A translatable node is extracted into a column per locale, named with a {locale} placeholder: [{$path}].");
        }
        $locales = Container::getInstance()->make(LocaleResolver::class);
        foreach ($locales->locales() as $locale) {
            $this->column($path.'.'.$locale, str_replace('{locale}', $locale, $column));
        }
    }

    /**
     * @param  list<string>  $segments
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     */
    private function walkDocument(DocumentType $node, array $segments, array $when): void
    {
        foreach ($node->getReferences() as $reference) {
            $this->addReference($this->reference($reference, implode('.', [...$segments, '**']), $when));
        }
    }

    /**
     * The declaration of a reference path, as the declarations hook gives it, with the
     * conditions of the unions it is under.
     *
     * @param  list<array{at: string, key: string, in: list<string>}>  $when
     * @return array<string, mixed>
     */
    private function reference(ReferenceType $node, string $path, array $when): array
    {
        if ($node->isDeletingUnreferenced() && is_null($node->getRelation())) {
            throw InvalidJsonData::invalidSchema("deletesUnreferenced() deletes the rows of a relation: give the node at [{$path}] one.");
        }

        // A reference with properties is at the path, or in the `id` of the object stored there
        $properties = array_keys($node->getProperties());

        return array_filter([
            'path' => count($properties) > 0 ? [$path, $path.'.id'] : $path,
            'key' => $node->getKey(),
            'relation' => $node->getRelation(),
            'using' => $node->getUsing(),
            'delete' => $node->isDeletingUnreferenced() ? true : null,
            'properties' => count($properties) > 0 ? $properties : null,
            'when' => count($when) > 0 ? $when : null,
        ], fn (mixed $option) => ! is_null($option));
    }

    /**
     * Adds a reference path once. The variants of a union that declare a property the same
     * way declare it once, with the values of each in the condition of the union
     * (`blocks.*.media` when `blocks.*` has the `type` `image` or `gallery`). Two
     * declarations of the same key at the same path, for the same variants, must be the
     * same.
     *
     * @param  array<string, mixed>  $declaration
     */
    private function addReference(array $declaration): void
    {
        $path = self::firstPath($declaration);
        foreach ($this->references as $index => $existing) {
            if ($existing === $declaration) {
                return;
            }
            $merged = self::mergeConditions($existing, $declaration);
            if (! is_null($merged)) {
                $this->references[$index] = $merged;

                return;
            }
            if (
                self::firstPath($existing) === $path &&
                ($existing['key'] ?? null) === ($declaration['key'] ?? null) &&
                ($existing['when'] ?? null) === ($declaration['when'] ?? null)
            ) {
                throw InvalidJsonData::invalidSchema("Two nodes declare [{$path}] with different options: the variants of a union that share a property declare it the same way.");
            }
        }
        $this->references[] = $declaration;
    }

    /**
     * Two declarations with the same paths and options whose conditions differ only in the
     * values of one condition, at the same segment and on the same key, as one declaration
     * with the values of both; or null.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $declaration
     * @return array<string, mixed>|null
     */
    private static function mergeConditions(array $existing, array $declaration): ?array
    {
        $when = $existing['when'] ?? null;
        $other = $declaration['when'] ?? null;
        if (! is_array($when) || ! is_array($other) || count($when) !== count($other) || Arr::except($existing, 'when') !== Arr::except($declaration, 'when')) {
            return null;
        }

        $differing = array_keys(array_filter(array_keys($when), fn (int|string $index) => $when[$index] !== ($other[$index] ?? null)));
        if (count($differing) !== 1) {
            return null;
        }
        $at = array_keys($when)[$differing[0]];
        $condition = $when[$at];
        $otherCondition = $other[$at] ?? null;
        if (
            ! is_array($condition) || ! is_array($otherCondition) ||
            ($condition['at'] ?? null) !== ($otherCondition['at'] ?? null) ||
            ($condition['key'] ?? null) !== ($otherCondition['key'] ?? null)
        ) {
            return null;
        }
        $values = array_filter([...(array) ($condition['in'] ?? []), ...(array) ($otherCondition['in'] ?? [])], 'is_string');
        $condition['in'] = array_values(array_unique($values));
        $when[$at] = $condition;

        return [...$existing, 'when' => $when];
    }

    /**
     * The path of a declaration: the first of its paths, which a reference with properties
     * also has in the `id` of an object.
     *
     * @param  array<string, mixed>  $declaration
     */
    private static function firstPath(array $declaration): string
    {
        $paths = $declaration['path'] ?? null;
        $path = is_array($paths) ? reset($paths) : $paths;

        return is_string($path) ? $path : '';
    }

    private function column(string $path, string $column): void
    {
        if (in_array($column, $this->columns, true)) {
            throw InvalidJsonData::invalidSchema("Two nodes are extracted into the column [{$column}].");
        }
        $this->columns[$path] = $column;
    }
}
