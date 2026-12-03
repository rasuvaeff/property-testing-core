<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\StateMachine\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Rule;

/**
 * {@see TrafficLightMachine} without the `perCase` flag: plain generation
 * must draw the very same sequences from both.
 */
final class PlainTrafficLightMachine
{
    #[Rule]
    public function switchTo(bool $blink, Light $light): void {}

    #[Rule]
    public function wait(bool $long): void {}
}
