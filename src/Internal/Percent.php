<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

/**
 * The one share formula the coverage gate and the distribution report both
 * use: `count * 100 / total` with a single division. Scaling the ratio
 * instead (`count / total * 100`) rounds 57/100 to 56.99…, and the gate then
 * failed a requirement the report called met.
 *
 * @internal
 */
final class Percent
{
    private function __construct()
    {
        // Static helper; not instantiable.
    }

    /**
     * Zero for an empty denominator: no checks never meet a positive requirement.
     */
    public static function of(int $count, int $total): float
    {
        return $total === 0 ? 0.0 : fdiv($count * 100, $total);
    }
}
