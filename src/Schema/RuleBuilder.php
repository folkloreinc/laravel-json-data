<?php

namespace Folklore\JsonData\Schema;

use Folklore\JsonData\Contracts\LocaleResolver;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\Schema\Rules\Reference;
use Folklore\JsonData\Schema\Rules\Translatable;
use Folklore\JsonData\Schema\Rules\Union;
use Illuminate\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Compiles the schemas of a model's JSON attributes into Laravel validation rules on the
 * keys of the flat input that `JsonData::fill()` reads (`Json::rules()`, docs/json-data.md,
 * "Validation rules"), or, in the stored mode, on the paths of the stored value, which
 * `validatesOnSave()` checks (decisions/0023).
 *
 * @internal
 */
final class RuleBuilder
{
    /**
     * @var array<string, list<mixed>>
     */
    private array $rules = [];

    private ?LocaleResolver $locales = null;

    private function __construct(
        private Model $model,
        private string $attribute,
        private bool $stored = false,
    ) {}

    /**
     * The rules of a JSON attribute, or of every attribute that has a schema.
     *
     * @return array<string, list<mixed>>
     */
    public static function for(Model $model, ?string $attribute = null): array
    {
        $rules = [];
        $attributes = is_null($attribute) ? JsonDataCast::castAttributesOf($model) : [$attribute];
        foreach ($attributes as $name) {
            $schema = Schemas::for($model, $name);
            if (is_null($schema)) {
                continue;
            }
            // Compiling checks the schema: inputs and columns under lists, conflicts
            Compiler::compile($schema);
            $builder = new self($model, $name);
            foreach ($schema->getProperties() as $property => $node) {
                $input = $node->getInput();
                $builder->walk($node, $input ?? $property, [$property], parent: null, repeated: false, alias: false);
            }
            foreach ($builder->rules as $key => $keyRules) {
                $rules[$key] = array_merge($rules[$key] ?? [], $keyRules);
            }
        }

        return $rules;
    }

    /**
     * The rules of a JSON attribute's stored value, keyed by the attribute and the paths
     * (`data.blocks.*.body`), to validate `[$attribute => $value]`; null when the attribute
     * has no schema. `required()` is required, translatable values are objects keyed by
     * locales, and references are checked for their form, not resolved.
     *
     * @return array<string, list<mixed>>|null
     */
    public static function forStored(Model $model, string $attribute): ?array
    {
        $schema = Schemas::for($model, $attribute);
        if (is_null($schema)) {
            return null;
        }
        Compiler::compile($schema);
        $builder = new self($model, $attribute, stored: true);
        $builder->add($attribute, $builder->type($schema, $attribute, []));
        foreach ($schema->getProperties() as $property => $node) {
            // Not required with the attribute: an empty attribute must still have them
            $builder->walk($node, $attribute.'.'.$property, [$property], parent: null, repeated: false, alias: false);
        }

        return $builder->rules;
    }

    /**
     * The rules of the variant of a union at a key of the input (`blocks.0`): the object's
     * keys, with the discriminator, and its properties, as under the union's path. The
     * `Union` rule asks for them with the object it is given.
     *
     * @param  list<string>  $segments  The union's path in the attribute.
     * @return array<string, list<mixed>>
     */
    public static function forVariant(Model $model, string $attribute, UnionType $union, ObjectType $variant, string $key, array $segments, bool $repeated, bool $stored = false): array
    {
        $builder = new self($model, $attribute, $stored);
        $keys = [$union->getDiscriminator(), ...array_keys($variant->getProperties())];
        $builder->add($key, [$variant->allowsAdditional() ? 'array' : 'array:'.implode(',', $keys)]);
        foreach ($variant->getProperties() as $name => $property) {
            $builder->walk($property, $key.'.'.$name, [...$segments, $name], $key, $repeated, alias: false);
        }

        return $builder->rules;
    }

    /**
     * Adds the rules of a node at an input key, then those of its children.
     *
     * @param  list<string>  $segments  The node's path in the attribute, with `*` for the items of lists and maps.
     * @param  string|null  $parent  The input key of the object the node is a property of, if any.
     * @param  bool  $alias  Whether the key is a nested node's `input()` name, beside its path, or under one.
     * @param  string|null  $other  The other key of a nested node with an `input()` name: its path for the name, or the reverse.
     */
    private function walk(Type $node, string $key, array $segments, ?string $parent, bool $repeated, bool $alias, ?string $other = null): void
    {
        $this->add($key, [...$this->presence($node, $parent, $repeated, $alias, $other), ...$this->type($node, $key, $segments)]);

        if ($node instanceof ObjectType) {
            foreach ($node->getProperties() as $name => $property) {
                $childKey = $key.'.'.$name;
                $input = $property->getInput();
                $hasAlias = ! $this->stored && ! $repeated && ! $alias && ! is_null($input);
                $this->walk($property, $childKey, [...$segments, $name], $key, $repeated, $alias, $hasAlias ? $input : null);
                if ($hasAlias) {
                    $this->walk($property, $input, [...$segments, $name], null, false, true, $childKey);
                }
            }
        } elseif ($node instanceof ListType || $node instanceof MapType) {
            $this->walk($node->getOf(), $key.'.*', [...$segments, '*'], null, true, $alias);
        } elseif ($node instanceof ReferenceType) {
            // The properties of a reference given as an object, which are optional
            $objectKey = $node->isTranslatable() ? $key.'.*' : $key;
            foreach ($node->getProperties() as $name => $property) {
                $this->walk($property, $objectKey.'.'.$name, [...$segments, ...($node->isTranslatable() ? ['*'] : []), $name], $objectKey, true, $alias);
            }
        }
    }

    /**
     * Whether the key must be given. A stored model keeps the paths that the input doesn't
     * give, and `fill()` writes defaults, so `required()` only refuses an empty value there;
     * a list or a map replaces the stored one, so its items are checked in full. A nested
     * node with an `input()` name is required at one of its two keys. A stored value has
     * neither the stored paths nor the defaults to fall back on.
     *
     * @return list<mixed>
     */
    private function presence(Type $node, ?string $parent, bool $repeated, bool $alias, ?string $other): array
    {
        $rules = [];
        if ($node->isRequired() && $this->stored) {
            $rules = is_null($parent) ? ['required'] : ['required_with:'.$parent];
        } elseif ($node->isRequired()) {
            $rules = match (true) {
                $repeated && ! is_null($parent) => $node->hasDefault() ? ['sometimes', 'required'] : ['required_with:'.$parent],
                $repeated => ['required'],
                $this->model->exists || $node->hasDefault() => ['sometimes', 'required'],
                $alias && ! is_null($other) => ['required_without:'.$other],
                ! is_null($other) => [],
                ! is_null($parent) => ['required_with:'.$parent],
                default => ['required'],
            };
        }
        if ($node->isNullable()) {
            $rules[] = 'nullable';
        }

        return $rules;
    }

    /**
     * The rules of a node's value, and the rules of the locales of a translatable one.
     *
     * @param  list<string>  $segments
     * @return list<mixed>
     */
    private function type(Type $node, string $key, array $segments): array
    {
        if ($node instanceof ScalarType) {
            $rules = $this->scalar($node, $segments);
            if (! $node->isTranslatable()) {
                return $rules;
            }
            $this->add($key.'.*', ['nullable', ...$rules]);

            return [new Translatable($this->locales()->locales(), $rules, $this->stored)];
        }

        return match (true) {
            $node instanceof ObjectType => [$node->allowsAdditional() ? 'array' : 'array:'.implode(',', array_keys($node->getProperties()))],
            $node instanceof UnionType => ['array', new Union($node, $this->model, $this->attribute, $segments, $this->repeatedUnder($segments), $this->stored)],
            $node instanceof ListType => ['array', 'list', ...$this->bounds($node->getMin(), $node->getMax())],
            $node instanceof MapType => ['array', ...$this->bounds($node->getMin(), $node->getMax())],
            $node instanceof DocumentType => ['array'],
            default => [],
        };
    }

    /**
     * @param  list<string>  $segments
     * @return list<mixed>
     */
    private function scalar(ScalarType $node, array $segments): array
    {
        return match (true) {
            $node instanceof StringType => [
                'string',
                ...$this->bounds($node->getMin(), $node->getMax()),
                ...(is_null($node->getPattern()) ? [] : ['regex:'.$node->getPattern()]),
            ],
            $node instanceof IntegerType => ['integer', ...$this->bounds($node->getMin(), $node->getMax())],
            $node instanceof NumberType => ['numeric', ...$this->bounds($node->getMin(), $node->getMax())],
            $node instanceof BooleanType => ['boolean'],
            $node instanceof DateType => [$node->hasTime() ? 'date_format:Y-m-d\TH:i:sP,Y-m-d\TH:i:sp,Y-m-d\TH:i:s.vP,Y-m-d\TH:i:s.vp' : 'date_format:Y-m-d'],
            $node instanceof EnumType => [is_null($node->getEnum()) ? Rule::in($node->getValues()) : Rule::enum($node->getEnum())],
            $node instanceof ReferenceType => [new Reference(
                $node,
                $this->model,
                $this->attribute,
                implode('.', $node->isTranslatable() ? [...$segments, '*'] : $segments),
                $this->stored,
            )],
            default => [],
        };
    }

    /**
     * Whether a node at this path is under a list or a map, whose items are given in full.
     *
     * @param  list<string>  $segments
     */
    private function repeatedUnder(array $segments): bool
    {
        return in_array('*', $segments, true);
    }

    /**
     * @return list<string>
     */
    private function bounds(int|float|null $min, int|float|null $max): array
    {
        return [
            ...(is_null($min) ? [] : ['min:'.$min]),
            ...(is_null($max) ? [] : ['max:'.$max]),
        ];
    }

    /**
     * @param  list<mixed>  $rules
     */
    private function add(string $key, array $rules): void
    {
        $this->rules[$key] = array_merge($this->rules[$key] ?? [], $rules);
    }

    private function locales(): LocaleResolver
    {
        return $this->locales ??= Container::getInstance()->make(LocaleResolver::class);
    }
}
