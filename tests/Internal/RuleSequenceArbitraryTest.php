<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Internal;

use Rasuvaeff\PropertyTesting\Arbitrary\CommandSequenceArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\MappedArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\SwarmArbitrary;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Internal\RuleMachine;
use Rasuvaeff\PropertyTesting\Internal\RuleSequenceArbitrary;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\StateMachine\Command;
use Rasuvaeff\PropertyTesting\StateMachine\CommandSequence;
use Rasuvaeff\PropertyTesting\StateMachine\RuleSequence;
use Rasuvaeff\PropertyTesting\StateMachine\RuleStep;
use Rasuvaeff\PropertyTesting\Swarmable;
use Rasuvaeff\PropertyTesting\Tests\StateMachine\Support\StackMachine;
use Rasuvaeff\PropertyTesting\Tests\Support\Trees;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * `Gen::rules()` as a swarmable generator: one variant per `#[Rule]` method,
 * restriction delegated to the sequence generator, and the unswarmed stream
 * unchanged from the `Gen::map()` it replaced.
 */
#[Test]
#[Covers(RuleSequenceArbitrary::class)]
#[Covers(Gen::class)]
final class RuleSequenceArbitraryTest
{
    public function rulesIsSwarmableWithOneVariantPerRule(): void
    {
        $rules = Gen::rules(StackMachine::class);

        Assert::instanceOf($rules, Swarmable::class);
        Assert::same($rules->variantCount(), 2);
        Assert::instanceOf(Gen::swarm($rules), SwarmArbitrary::class);
    }

    public function variantsFollowRuleDeclarationOrder(): void
    {
        $rules = Gen::rules(StackMachine::class, minLength: 5, maxLength: 5);
        \assert($rules instanceof RuleSequenceArbitrary);

        Assert::same($this->rulesUsed($rules->withVariants([0]), seeds: 20), ['push']);
        // Guards are checked when the sequence runs, not when it is drawn.
        Assert::same($this->rulesUsed($rules->withVariants([1]), seeds: 20), ['pop']);
        Assert::same($this->rulesUsed($rules->withVariants([0, 1]), seeds: 20), ['pop', 'push']);
    }

    public function aRestrictedCopyKeepsTheInvariantsAndTheLengthBounds(): void
    {
        $restricted = Gen::rules(StackMachine::class, minLength: 3, maxLength: 3)->withVariants([0]);
        $random = new Random(4);

        for ($case = 0; $case < 20; ++$case) {
            $sequence = $restricted->generate($random)->value;

            Assert::same($sequence->invariants, ['sizeMatches']);
            Assert::same(count($sequence->steps), 3);
        }
    }

    public function anIndexOutsideTheRulesIsRefused(): void
    {
        try {
            Gen::rules(StackMachine::class)->withVariants([2]);

            Assert::fail('expected an InvalidArgumentException');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'Variant 2 is outside the 2 command generators of this generator');
        }
    }

    public function theUnswarmedStreamIsTheOneTheMapProduced(): void
    {
        // Golden rule 3: replacing Gen::map() with a dedicated class must not
        // move a single seed. The reference below is the 1.6.1 implementation.
        $definition = new RuleMachine(StackMachine::class);
        $reference = new MappedArbitrary(
            new CommandSequenceArbitrary(null, $definition->stepGenerators, 0, 12),
            static fn(CommandSequence $sequence): RuleSequence => new RuleSequence(
                array_values(array_filter($sequence->commands, static fn(Command $command): bool => $command instanceof RuleStep)),
                $definition->invariants,
            ),
        );
        $rules = Gen::rules(StackMachine::class, maxLength: 12);

        for ($seed = 0; $seed < 50; ++$seed) {
            $actual = $rules->generate(new Random($seed));
            $expected = $reference->generate(new Random($seed));

            Assert::same((string) $actual->value, (string) $expected->value);
            Assert::same(
                array_map(strval(...), Trees::childValues($actual)),
                array_map(strval(...), Trees::childValues($expected)),
            );
        }
    }

    public function aSwarmedSequenceSometimesLacksARuleAndShrinksInsideItsSubset(): void
    {
        // The point of the feature: a long sequence that never pops — without
        // a swarm both rules almost always appear — and a descent from it that
        // never brings pop back.
        $swarm = Gen::swarm(Gen::rules(StackMachine::class, maxLength: 12));
        $pushOnly = 0;

        for ($seed = 0; $seed < 200; ++$seed) {
            $node = $swarm->generate(new Random($seed));
            $rules = $this->rulesOf($node->value);

            if (count($node->value->steps) < 6 || $rules !== ['push']) {
                continue;
            }

            ++$pushOnly;

            foreach (Trees::valuesToDepth($node, 2) as $candidate) {
                Assert::instanceOf($candidate, RuleSequence::class);
                Assert::true(!in_array('pop', $this->rulesOf($candidate), strict: true));
            }
        }

        Assert::true($pushOnly > 0);
    }

    /**
     * @return list<string>
     */
    private function rulesUsed(RuleSequenceArbitrary $arbitrary, int $seeds): array
    {
        $used = [];

        for ($seed = 0; $seed < $seeds; ++$seed) {
            $used = [...$used, ...$this->rulesOf($arbitrary->generate(new Random($seed))->value)];
        }

        $used = array_values(array_unique($used));
        sort($used);

        return $used;
    }

    /**
     * @return list<string>
     */
    private function rulesOf(mixed $sequence): array
    {
        \assert($sequence instanceof RuleSequence);

        $rules = array_values(array_unique(array_map(static fn(RuleStep $step): string => $step->rule, $sequence->steps)));
        sort($rules);

        return $rules;
    }
}
