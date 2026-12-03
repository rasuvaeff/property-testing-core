<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\StateMachine\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Rule;

/**
 * The ecosystem-sandbox shape: the whole lifecycle is one rule.
 */
final class LightOnlyMachine
{
    #[Rule(perCase: true)]
    public function switchTo(Light $light): void {}
}
