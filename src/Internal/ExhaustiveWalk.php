<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Enumerable;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * The exhaustive mode: whether a property's parameter domain can be walked,
 * and the walk itself.
 *
 * @internal
 */
final class ExhaustiveWalk
{
    /**
     * Whether the property's parameter domain can be enumerated within
     * $budget: the domain size when it can, otherwise the reason it cannot —
     * naming the first parameter without a finite domain, or the size against
     * the budget. In-body draws are not parameters and do not count.
     *
     * @return array{0: ?int, 1: ?string}
     */
    public static function decide(PropertyDefinition $property, int $budget): array
    {
        // One empty tuple is not a domain worth walking: it would check the
        // property once whatever runs says. Sample instead, silently — the
        // in-body draws are what varies.
        if ($property->parameterNames === []) {
            return [null, null];
        }

        foreach ($property->parameterNames as $name) {
            if (Domain::sizeOf($property->generators[$name]) === null) {
                return [null, sprintf('parameter "%s" has no finite domain to enumerate', $name)];
            }
        }

        $size = Domain::product($property->generators) ?? PHP_INT_MAX;

        if ($size > $budget) {
            return [null, sprintf('the domain has %s inputs, above the exhaustive budget of %d', $size === PHP_INT_MAX ? 'more than ' . PHP_INT_MAX : (string) $size, $budget)];
        }

        return [$size, null];
    }

    /**
     * Every input of the domain {@see decide()} accepted, keyed by parameter name.
     *
     * @return \Generator<int, array<array-key, Shrinkable>>
     */
    public static function over(PropertyDefinition $property): \Generator
    {
        return Domain::cartesian(self::generators($property));
    }

    /**
     * The generators in parameter order, as the enumerables
     * {@see decide()} already found them to be.
     *
     * @return array<string, Enumerable>
     */
    private static function generators(PropertyDefinition $property): array
    {
        $enumerables = [];

        foreach ($property->parameterNames as $name) {
            $generator = $property->generators[$name];

            if (!$generator instanceof Enumerable) {
                throw new \LogicException(sprintf('Parameter "%s" was found enumerable and no longer is', $name));
            }

            $enumerables[$name] = $generator;
        }

        return $enumerables;
    }
}
