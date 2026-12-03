<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\StateMachine\Support;

use Rasuvaeff\PropertyTesting\StateMachine\Rule;

/**
 * A lifecycle driven through one enum-parameter rule, marked `perCase`,
 * next to a plain rule.
 */
final class TrafficLightMachine
{
    /** @var list<string> */
    public array $log = [];

    #[Rule(perCase: true)]
    public function switchTo(bool $blink, Light $light): void
    {
        $this->log[] = $light->name . ($blink ? '*' : '');
    }

    #[Rule]
    public function wait(bool $long): void
    {
        $this->log[] = $long ? 'wait long' : 'wait';
    }
}
