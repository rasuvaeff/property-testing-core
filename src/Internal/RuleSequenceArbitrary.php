<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Arbitrary\CommandSequenceArbitrary;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Shrinkable;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Rasuvaeff\PropertyTesting\StateMachine\RuleStep;
use Rasuvaeff\PropertyTesting\Swarmable;

/**
 * What {@see \Rasuvaeff\PropertyTesting\Gen::rules()} returns: a
 * {@see CommandSequenceArbitrary} over the machine's step generators whose
 * sequences are handed out as {@see RuleSequence}s.
 *
 * It is a {@see Swarmable} with one variant per `#[Rule]` method, in
 * declaration order, so `Gen::swarm(Gen::rules(...))` restricts a sequence to
 * some of the rules. A rule with parameters is one variant: it is kept or
 * dropped whole, never split by its arguments. Restricting delegates to the
 * underlying sequence generator, so the length bounds and the
 * {@see \Rasuvaeff\PropertyTesting\GenerationExhaustedException} edge they
 * carry behave exactly as for `swarm(commands(...))`, and the invariants are
 * carried over untouched.
 *
 * @implements Swarmable<RuleSequence>
 * @internal Built by {@see \Rasuvaeff\PropertyTesting\Gen::rules()}.
 */
final readonly class RuleSequenceArbitrary implements Swarmable
{
    /**
     * @param CommandSequenceArbitrary $steps Generates sequences of {@see RuleStep}s, one generator per rule.
     * @param list<non-empty-string> $invariants The machine's invariant methods.
     */
    public function __construct(
        private CommandSequenceArbitrary $steps,
        private array $invariants,
    ) {}

    /**
     * @return Shrinkable<RuleSequence>
     */
    #[\Override]
    public function generate(Random $random): Shrinkable
    {
        $invariants = $this->invariants;

        return $this->steps->generate($random)->map(
            static function (CommandSequence $sequence) use ($invariants): RuleSequence {
                // Every step generator RuleMachine builds maps to a RuleStep.
                /** @var list<RuleStep> $steps */
                $steps = $sequence->commands;

                return new RuleSequence($steps, $invariants);
            },
        );
    }

    #[\Override]
    public function variantCount(): int
    {
        return $this->steps->variantCount();
    }

    /**
     * @param list<int> $indices Rule positions to keep, in `#[Rule]` declaration order.
     *
     * @throws \InvalidArgumentException When an index falls outside the rules.
     */
    #[\Override]
    public function withVariants(array $indices): self
    {
        return new self($this->steps->withVariants($indices), $this->invariants);
    }
}
