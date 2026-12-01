<?php

namespace Folklore\JsonData\Schema\Rules;

use Closure;
use Folklore\JsonData\JsonData;
use Folklore\JsonData\Schema\RuleBuilder;
use Folklore\JsonData\Schema\UnionType;
use Illuminate\Container\Container;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Contracts\Validation\ValidatorAwareRule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Validator;

/**
 * The validation rule of a union (`Json::rules()`): its discriminator is one of the union's
 * values, and the object is checked with the rules of that variant, whose errors are added
 * at their own keys (`blocks.0.body`). On a stored model, an object without its
 * discriminator is of the stored object's variant, unless the union is under a list or a
 * map, as `JsonData::fill()` puts it (#62). Laravel's rules can't depend on a sibling value at
 * every depth, so the variant's rules are checked here, against the whole input.
 */
class Union implements ValidationRule, ValidatorAwareRule
{
    protected ?Validator $validator = null;

    /**
     * @param  string  $attribute  The JSON attribute of the union.
     * @param  list<string>  $segments  The union's path in the attribute (`blocks.*`).
     * @param  bool  $repeated  Whether the union is under a list or a map, whose items are given in full.
     * @param  bool  $stored  Whether it checks a stored value rather than an input (`validatesOnSave()`).
     */
    public function __construct(
        protected UnionType $node,
        protected Model $owner,
        protected string $attribute,
        protected array $segments,
        protected bool $repeated,
        protected bool $stored = false,
    ) {}

    public function setValidator(Validator $validator): static
    {
        $this->validator = $validator;

        return $this;
    }

    /**
     * The discriminator of the stored object, which an input without one keeps, as
     * `JsonData::fill()` does: only for an input on a stored model, and for a union that
     * isn't under a list or a map, whose items are given in full.
     */
    protected function storedType(): mixed
    {
        if ($this->stored || $this->repeated || ! $this->owner->exists) {
            return null;
        }
        $current = data_get(JsonData::stored($this->owner, $this->attribute), $this->segments);

        return is_array($current) ? ($current[$this->node->getDiscriminator()] ?? null) : null;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value)) {
            // The node's `array` rule refuses it
            return;
        }

        $discriminator = $this->node->getDiscriminator();
        $variant = $this->node->getVariant(array_key_exists($discriminator, $value) ? $value[$discriminator] : $this->storedType());
        if (is_null($variant)) {
            $fail("The :attribute.{$discriminator} must be one of: ".implode(', ', array_keys($this->node->getVariants())).'.');

            return;
        }

        $rules = RuleBuilder::forVariant($this->owner, $this->attribute, $this->node, $variant, $attribute, $this->segments, $this->repeated, $this->stored);
        $validator = Container::getInstance()->make(Factory::class)->make(
            $this->validator?->getData() ?? [],
            $rules,
            $this->validator->customMessages ?? [],
            $this->validator->customAttributes ?? [],
        );
        if (! $validator->fails()) {
            return;
        }

        foreach ($validator->errors()->messages() as $key => $messages) {
            foreach ($messages as $message) {
                if ($key === $attribute || is_null($this->validator)) {
                    $fail($message);
                } else {
                    $this->validator->errors()->add($key, $message);
                }
            }
        }
    }
}
