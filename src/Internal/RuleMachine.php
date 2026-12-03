<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\StateMachine\Invariant;
use Rasuvaeff\PropertyTesting\StateMachine\Precondition;
use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\PropertyTesting\StateMachine\RuleStep;

/**
 * Reads a rule-based machine class: which public methods are rules, their
 * guards and argument generators, and which are invariants. Every refusal
 * names the class and the method, at construction rather than mid-run.
 *
 * @internal Driven by {@see Gen::rules()}.
 */
final readonly class RuleMachine
{
    /** @var non-empty-list<ArbitraryInterface<RuleStep>> */
    public array $stepGenerators;

    /**
     * The swarm's view: {@see $stepGenerators}, except that a `perCase` rule
     * stands as one generator per case of its enum parameter, in `cases()` order.
     *
     * @var non-empty-list<ArbitraryInterface<RuleStep>>
     */
    public array $swarmVariants;

    /** @var list<non-empty-string> */
    public array $invariants;

    /**
     * @param class-string $class The machine class to read.
     */
    public function __construct(string $class)
    {
        if (!class_exists($class)) {
            throw new \InvalidArgumentException(sprintf('Gen::rules(): "%s" is not a class', $class));
        }

        $reflection = new \ReflectionClass($class);
        $invariants = [];
        $rules = [];

        foreach ($reflection->getMethods() as $method) {
            $isRule = $method->getAttributes(Rule::class) !== [];
            $isInvariant = $method->getAttributes(Invariant::class) !== [];

            if (!$isRule && !$isInvariant) {
                continue;
            }

            if (!$method->isPublic() || $method->isStatic()) {
                throw new \InvalidArgumentException(sprintf(
                    'Gen::rules(): %s::%s() must be a public instance method to be a %s',
                    $class,
                    $method->getName(),
                    $isRule ? 'rule' : 'invariant',
                ));
            }

            if ($isInvariant) {
                if ($method->getNumberOfParameters() > 0) {
                    throw new \InvalidArgumentException(sprintf('Gen::rules(): invariant %s::%s() must not take parameters', $class, $method->getName()));
                }

                /** @var non-empty-string $name */
                $name = $method->getName();
                $invariants[] = $name;
            }

            if ($isRule) {
                $rules[] = $method;
            }
        }

        if ($rules === []) {
            throw new \InvalidArgumentException(sprintf('Gen::rules(): %s declares no #[Rule] method', $class));
        }

        $this->invariants = $invariants;

        $generators = [];
        $variants = [];

        foreach ($rules as $method) {
            $overrides = $this->overrides($reflection, $method);
            // Checked before the plain generator is built: its refusal of a
            // union or a caseless enum would hide the one that names the flag.
            $split = $method->getAttributes(Rule::class)[0]->newInstance()->perCase
                ? $this->enumParameter($reflection, $method, $overrides)
                : null;
            $generators[] = $this->stepGenerator($reflection, $method, $invariants, $overrides);

            if ($split === null) {
                $variants[] = $generators[array_key_last($generators)];

                continue;
            }

            [$parameter, $cases] = $split;

            foreach ($cases as $case) {
                $variants[] = $this->stepGenerator($reflection, $method, $invariants, [$parameter => Gen::constant($case)] + $overrides);
            }
        }

        // One generator per rule and at least one variant per rule: both are as
        // non-empty as $rules, which older Psalm loses across the loop.
        /** @var non-empty-list<ArbitraryInterface<RuleStep>> $generators */
        $this->stepGenerators = $generators;
        /** @var non-empty-list<ArbitraryInterface<RuleStep>> $variants */
        $this->swarmVariants = $variants;
    }

    /**
     * @param \ReflectionClass<object> $class
     * @param list<non-empty-string> $invariants
     * @param array<string, ArbitraryInterface> $overrides
     *
     * @return ArbitraryInterface<RuleStep>
     */
    private function stepGenerator(\ReflectionClass $class, \ReflectionMethod $method, array $invariants, array $overrides): ArbitraryInterface
    {
        /** @var non-empty-string $rule */
        $rule = $method->getName();
        $precondition = $this->precondition($class, $method);
        $parameters = Gen::forParameters($method, $overrides);

        /** @var ArbitraryInterface<array<string, mixed>> $arguments */
        $arguments = $parameters === [] ? Gen::constant([]) : Gen::record($parameters);

        return Gen::map(
            $arguments,
            /** @param array<string, mixed> $drawn */
            static fn(array $drawn): RuleStep => new RuleStep($rule, $drawn, $precondition, $invariants),
        );
    }

    /**
     * The one enum parameter a `perCase` rule splits on, and its cases.
     *
     * @param \ReflectionClass<object> $class
     * @param array<string, ArbitraryInterface> $overrides
     *
     * @return array{non-empty-string, non-empty-list<\UnitEnum>}
     */
    private function enumParameter(\ReflectionClass $class, \ReflectionMethod $method, array $overrides): array
    {
        $where = sprintf('Gen::rules(): rule %s::%s() is perCase', $class->getName(), $method->getName());
        $found = [];

        foreach ($method->getParameters() as $parameter) {
            $type = $parameter->getType();
            $members = $type instanceof \ReflectionUnionType || $type instanceof \ReflectionIntersectionType ? $type->getTypes() : [$type];
            $enums = array_filter(
                $members,
                static fn(?\ReflectionType $member): bool => $member instanceof \ReflectionNamedType && enum_exists($member->getName()),
            );

            if ($enums === []) {
                continue;
            }

            if (!$type instanceof \ReflectionNamedType || $type->allowsNull()) {
                throw new \InvalidArgumentException(sprintf('%s, but its enum parameter $%s is nullable or part of a union', $where, $parameter->getName()));
            }

            $found[] = [$parameter->getName(), $type->getName()];
        }

        if (\count($found) !== 1) {
            throw new \InvalidArgumentException(sprintf('%s, so it must take exactly one enum parameter, found %d', $where, \count($found)));
        }

        [[$name, $enum]] = $found;

        if (\array_key_exists($name, $overrides)) {
            throw new \InvalidArgumentException(sprintf('%s, so its generators must not override $%s', $where, $name));
        }

        /** @var class-string<\UnitEnum> $enum */
        $cases = $enum::cases();

        if ($cases === []) {
            throw new \InvalidArgumentException(sprintf('%s, but %s has no cases', $where, $enum));
        }

        /** @var non-empty-string $name */
        return [$name, $cases];
    }

    /**
     * @param \ReflectionClass<object> $class
     *
     * @return ?non-empty-string
     */
    private function precondition(\ReflectionClass $class, \ReflectionMethod $method): ?string
    {
        $attributes = $method->getAttributes(Precondition::class);

        if ($attributes === []) {
            return null;
        }

        $guard = $attributes[0]->newInstance()->method;

        if (!$class->hasMethod($guard) || !$class->getMethod($guard)->isPublic() || $class->getMethod($guard)->isStatic()) {
            throw new \InvalidArgumentException(sprintf(
                'Gen::rules(): rule %s::%s() names precondition "%s", which is not a public instance method',
                $class->getName(),
                $method->getName(),
                $guard,
            ));
        }

        return $guard;
    }

    /**
     * The generator overrides for a rule: the method its attribute names, or
     * `<rule>Generators()` when the class has one.
     *
     * @param \ReflectionClass<object> $class
     *
     * @return array<string, ArbitraryInterface>
     */
    private function overrides(\ReflectionClass $class, \ReflectionMethod $method): array
    {
        $named = $method->getAttributes(Rule::class)[0]->newInstance()->generators;
        $provider = $named ?? $method->getName() . 'Generators';

        if (!$class->hasMethod($provider)) {
            if ($named !== null) {
                throw new \InvalidArgumentException(sprintf('Gen::rules(): rule %s::%s() names generators "%s", which does not exist', $class->getName(), $method->getName(), $named));
            }

            return [];
        }

        $source = $class->getMethod($provider);

        if (!$source->isPublic() || !$source->isStatic()) {
            throw new \InvalidArgumentException(sprintf('Gen::rules(): generators %s::%s() must be a public static method', $class->getName(), $provider));
        }

        $overrides = $source->invoke(null);

        if (!is_array($overrides)) {
            throw new \InvalidArgumentException(sprintf('Gen::rules(): generators %s::%s() must return an array, got %s', $class->getName(), $provider, get_debug_type($overrides)));
        }

        $generators = [];

        /** @var mixed $generator */
        foreach ($overrides as $name => $generator) {
            if (!is_string($name) || !$generator instanceof ArbitraryInterface) {
                throw new \InvalidArgumentException(sprintf('Gen::rules(): generators %s::%s() must map parameter names to generators', $class->getName(), $provider));
            }

            $generators[$name] = $generator;
        }

        return $generators;
    }
}
