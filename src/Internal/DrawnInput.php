<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * The two readings of a drawn input: the values the body receives, and the
 * in-body draws as the pseudo-arguments a report names.
 *
 * @internal
 */
final class DrawnInput
{
    /**
     * @param array<string, Shrinkable> $trees
     * @return array<string, mixed>
     */
    public static function values(array $trees): array
    {
        return array_map(
            static fn(Shrinkable $tree): mixed => $tree->value,
            $trees,
        );
    }

    /**
     * Render in-body draws as pseudo-arguments (`draw#1`, `draw#2`, ...) for
     * counterexample reporting. `#` cannot occur in a PHP parameter name, so
     * the keys never collide with real parameters.
     *
     * @param list<Shrinkable> $draws
     * @return array<string, mixed>
     */
    public static function drawArguments(array $draws): array
    {
        return array_combine(
            array_map(static fn(int $index): string => 'draw#' . ($index + 1), array_keys($draws)),
            array_map(static fn(Shrinkable $draw): mixed => $draw->value, $draws),
        );
    }
}
