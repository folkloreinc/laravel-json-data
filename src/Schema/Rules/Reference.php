<?php

namespace Folklore\JsonData\Schema\Rules;

use Closure;
use Folklore\JsonData\Contracts\ReferenceHandler;
use Folklore\JsonData\Exceptions\InvalidJsonReference;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\JsonDataCast;
use Folklore\JsonData\JsonReference;
use Folklore\JsonData\ReferenceContext;
use Folklore\JsonData\ReferenceOperation;
use Folklore\JsonData\Schema\ReferenceType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\InvokableValidationRule;
use Illuminate\Validation\Validator;

/**
 * The validation rule of a reference node (`Json::rules()`): a model, a reference or an
 * identifier given to it must be a model of the key's model that its handler finds and
 * allows the owner to refer to. Other values, such as files, are left to the handler,
 * which prepares them when the model is saved; a list or a boolean is refused. A node named by its relation
 * (`Json::relation()`) checks the key it writes for the related model: for an unmapped
 * one, a model of the related class or one of its ids, and its own references.
 *
 * The identifiers of every value that the rule checks in a validator are resolved together,
 * on the first value: one `resolveMany()` per key, not one per value (#65).
 */
class Reference implements ValidationRule, ValidatorAwareRule
{
    protected ?Validator $validator = null;

    /**
     * The data of the validator whose values were resolved together, and what they resolved
     * to, by key and identifier: null for an identifier that doesn't resolve.
     *
     * @var array{data: array<array-key, mixed>, found: array<string, array<string, Model|null>>}|null
     */
    protected ?array $batch = null;

    /**
     * @param  string  $attribute  The JSON attribute of the node.
     * @param  string  $path  The node's path in the attribute (`gallery.*`).
     * @param  bool  $stored  Whether it checks a stored value (`validatesOnSave()`): its form
     *                        only, since the handler prepares and checks new values afterwards.
     */
    public function __construct(
        protected ReferenceType $node,
        protected Model $owner,
        protected string $attribute,
        protected string $path,
        protected bool $stored = false,
    ) {}

    public function setValidator(Validator $validator): static
    {
        if ($validator !== $this->validator) {
            $this->validator = $validator;
            $this->batch = null;
        }

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $check = $this->check($value);
        if (isset($check['fail'])) {
            $fail($check['fail']);
        } elseif (isset($check['allow']) && ! $this->allows($check['allow'], $check['key'], $check['target'])) {
            $fail('The :attribute is not something it can refer to.');
        } elseif (isset($check['resolve']) && ! $this->resolves($check['resolve'], $check['key'], $check['target'])) {
            $fail('The :attribute refers to something that doesn\'t exist.');
        }
    }

    /**
     * What a value needs to pass: an error, a model that the handler must allow, an
     * identifier of a key that the handler must resolve, or nothing.
     *
     * @return array{fail: string}|array{allow: Model, key: string, target: JsonReference}|array{resolve: string, key: string, target: JsonReference}|array{}
     */
    protected function check(mixed $value): array
    {
        $key = $this->node->getKey();
        $relation = $this->node->getRelation();
        if (is_null($key) && ! is_null($relation)) {
            try {
                [$key, $target] = JsonDataCast::writeTargetFor($this->owner, $relation);
            } catch (InvalidJsonReference $exception) {
                return ['fail' => "The :attribute can't be checked: {$exception->getMessage()}"];
            }
        } else {
            $key = (string) $key;
            $target = JsonData::target($key);
        }
        if (is_null($target)) {
            return ['fail' => "The :attribute can't be checked: [{$key}] is not a mapped key."];
        }

        // A reference with properties may be an object: its `id` is the reference, and the
        // properties have their own rules
        if (count($this->node->getProperties()) > 0 && is_array($value) && ! array_is_list($value)) {
            $value = $value['id'] ?? null;
            if (is_null($value)) {
                return ['fail' => 'The :attribute has no reference in its id.'];
            }
        }

        // A list is stored as it is, and a boolean is no identifier: neither is a reference
        if (is_bool($value) || (is_array($value) && array_is_list($value))) {
            return ['fail' => 'The :attribute is not a reference, a model or an identifier.'];
        }

        $value = JsonData::unwrap($value, $target);
        if ($value instanceof Model) {
            if (! $target->accepts($value)) {
                return ['fail' => 'The :attribute is not something it can refer to.'];
            }

            return $this->stored ? [] : ['allow' => $value, 'key' => $key, 'target' => $target];
        }

        if (is_string($value) && ! is_null($entry = JsonData::parse($value))) {
            // A reference of another key of the same model is kept, as the cast keeps it,
            // and so is one of the unmapped key that a node named by its relation writes
            $entryTarget = $entry->target ?? ($entry->key === $key ? $target : null);
            if (is_null($entryTarget) || ! $entryTarget->accepts($target->model)) {
                return ['fail' => "The :attribute is not a reference of [{$key}]."];
            }

            return $this->stored ? [] : ['resolve' => $entry->identifier, 'key' => $entry->key, 'target' => $entryTarget];
        }

        if (! $this->stored && (is_int($value) || (is_string($value) && $value !== ''))) {
            return ['resolve' => (string) $value, 'key' => $key, 'target' => $target];
        }

        return [];
    }

    /**
     * Whether an identifier of a key resolves through its handler to a model that the
     * owner may refer to. It is looked up with the other values of the validator, or on its
     * own outside one.
     */
    protected function resolves(string $identifier, string $key, JsonReference $target): bool
    {
        $found = $this->resolvedTogether();
        if (array_key_exists($identifier, $found[$key] ?? [])) {
            $model = $found[$key][$identifier];
        } else {
            $model = $this->handler($target)->resolveMany([$identifier], $this->context($key, $target))[$identifier] ?? null;
        }

        return ! is_null($model) && $this->allows($model, $key, $target);
    }

    /**
     * What the identifiers of every value that this rule checks in the validator resolve to,
     * by key and identifier, with one `resolveMany()` per key, memoized for the validator's
     * data. The values are those of the attributes whose rules hold this rule, the
     * expansions of a wildcard (`gallery.*`) included.
     *
     * @return array<string, array<string, Model|null>>
     */
    protected function resolvedTogether(): array
    {
        if (is_null($this->validator)) {
            return [];
        }
        $data = $this->validator->getData();
        // The validator gives the same array while its data doesn't change: PHP compares
        // two copies of one array without walking it, so this costs nothing per value
        if (! is_null($this->batch) && $this->batch['data'] === $data) {
            return $this->batch['found'];
        }

        /** @var array<string, array{target: JsonReference, identifiers: array<string, true>}> $groups */
        $groups = [];
        foreach ($this->validator->getRules() as $attribute => $rules) {
            if (! $this->isAmong($rules)) {
                continue;
            }
            $check = $this->check($this->validator->getValue((string) $attribute));
            if (isset($check['resolve'])) {
                $groups[$check['key']] ??= ['target' => $check['target'], 'identifiers' => []];
                $groups[$check['key']]['identifiers'][$check['resolve']] = true;
            }
        }

        $found = [];
        foreach ($groups as $key => $group) {
            $identifiers = array_map('strval', array_keys($group['identifiers']));
            $models = $this->handler($group['target'])->resolveMany($identifiers, $this->context($key, $group['target']));
            foreach ($identifiers as $identifier) {
                $found[$key][$identifier] = $models[$identifier] ?? null;
            }
        }
        $this->batch = ['data' => $data, 'found' => $found];

        return $found;
    }

    /**
     * Whether this rule is one of an attribute's rules, as the validator holds them.
     *
     * @param  mixed  $rules
     */
    protected function isAmong($rules): bool
    {
        foreach (is_array($rules) ? $rules : [] as $rule) {
            if ($rule === $this || ($rule instanceof InvokableValidationRule && $rule->invokable() === $this)) {
                return true;
            }
        }

        return false;
    }

    protected function allows(Model $model, string $key, JsonReference $target): bool
    {
        return $this->handler($target)->allows($model, $this->context($key, $target));
    }

    protected function handler(JsonReference $target): ReferenceHandler
    {
        return JsonDataCast::handlerFor($target, $this->node->getUsing());
    }

    protected function context(string $key, JsonReference $target): ReferenceContext
    {
        return new ReferenceContext(
            operation: ReferenceOperation::Write,
            key: $key,
            target: $target,
            ownerClass: $this->owner::class,
            owner: $this->owner,
            attribute: $this->attribute,
            path: $this->path,
            relation: $this->node->getRelation(),
        );
    }
}
