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
 * some of the rules. A rule with parameters is one variant — kept or dropped
 * whole — unless it is `#[Rule(perCase: true)]`: then each case of its enum
 * parameter is a variant of its own, in `cases()` order. That split exists in
 * the swarm's view alone; {@see generate()} draws from one generator per rule
 * exactly as without the flag, so a seed yields the same sequence either way
 * and stored counterexamples keep replaying. Restricting delegates to the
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
     * @param CommandSequenceArbitrary $variants The same sequences over the swarm's view, where a `perCase` rule is one generator per case.
     * @param list<non-empty-string> $invariants The machine's invariant methods.
     */
    public function __construct(
        private CommandSequenceArbitrary $steps,
        private CommandSequenceArbitrary $variants,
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
        return $this->variants->variantCount();
    }

    /**
     * @param list<int> $indices Variant positions to keep: rules in `#[Rule]` declaration order, a `perCase` rule's cases in `cases()` order.
     *
     * @throws \InvalidArgumentException When an index falls outside the rules.
     */
    #[\Override]
    public function withVariants(array $indices): self
    {
        $restricted = $this->variants->withVariants($indices);

        return new self($restricted, $restricted, $this->invariants);
    }
}
