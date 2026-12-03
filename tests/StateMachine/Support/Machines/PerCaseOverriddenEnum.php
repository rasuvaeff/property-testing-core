<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\StateMachine\Support\Machines;

use Rasuvaeff\PropertyTesting\StateMachine\Rule;
use Rasuvaeff\PropertyTesting\Tests\StateMachine\Support\Light;

/**
 * One of the ways a rule-based machine can be declared wrong, for
 * `Gen::rules()` to refuse by name.
 */
final class PerCaseOverriddenEnum
{
    #[Rule(perCase: true)]
    public function step(Light $light): void {}

    /** @return array<string, \Rasuvaeff\PropertyTesting\ArbitraryInterface> */
    public static function stepGenerators(): array
    {
        return ['light' => \Rasuvaeff\PropertyTesting\Gen::constant(Light::Red)];
    }
}
