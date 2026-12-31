<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Runner;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Event\RunFailed;
use Rasuvaeff\PropertyTesting\Event\ShrinkAccepted;
use Rasuvaeff\PropertyTesting\Event\ShrinkTried;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Internal\CheckLoop;
use Rasuvaeff\PropertyTesting\Internal\CorpusSession;
use Rasuvaeff\PropertyTesting\Internal\DrawnInput;
use Rasuvaeff\PropertyTesting\Internal\ExhaustiveWalk;
use Rasuvaeff\PropertyTesting\Internal\FixedInputs;
use Rasuvaeff\PropertyTesting\Internal\Listeners;
use Rasuvaeff\PropertyTesting\Internal\PathReplay;
use Rasuvaeff\PropertyTesting\Internal\PhaseCounters;
use Rasuvaeff\PropertyTesting\Internal\RandomPhase;
use Rasuvaeff\PropertyTesting\Internal\Shrinker;
use Rasuvaeff\PropertyTesting\Internal\ShrinkTrials;
use Rasuvaeff\PropertyTesting\Internal\TargetSearch;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Runner\ShrinkMode;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\TrialOutcome;
use Rasuvaeff\PropertyTesting\Tests\Support\ChainArbitrary;
use Rasuvaeff\PropertyTesting\Tests\Support\CollectingListener;
use Rasuvaeff\PropertyTesting\Tests\Support\FailingHelper;
use Rasuvaeff\PropertyTesting\Tests\Support\ThrowingShrinkArbitrary;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Pins the shrink descent in exact numbers: the per-parameter in-place
 * replacement, the accepted-step and trial accounting mirrored in the shrink
 * events, the maxShrinks cap semantics, and the in-body draw tape walk. All
 * inputs are seed-pinned, so every expectation is a concrete value.
 */
#[Test]
#[Covers(PropertyRunner::class)]
#[Covers(CheckLoop::class)]
#[Covers(CorpusSession::class)]
#[Covers(DrawnInput::class)]
#[Covers(ExhaustiveWalk::class)]
#[Covers(FixedInputs::class)]
#[Covers(Listeners::class)]
#[Covers(PathReplay::class)]
#[Covers(RandomPhase::class)]
#[Covers(ShrinkTrials::class)]
#[Covers(Shrinker::class)]
#[Covers(TargetSearch::class)]
#[Covers(PhaseCounters::class)]
final class PropertyRunnerShrinkTest
{
    public function shrinkLifecycleIsFullyReported(): void
    {
        $listener = new CollectingListener();

        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value']),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException(sprintf('%d is not below 100', $value));
                }
            }),
            [$listener],
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['value' => 3989]);
        Assert::same($example->shrunkArguments, ['value' => 100]);
        Assert::same($example->shrinkSteps, 9);
        Assert::same($example->shrinkTrials, 39);
        Assert::same($example->runsBeforeFailure, 0);
        // The reported failure comes from the minimised run, not the original.
        Assert::same($example->failure?->getMessage(), '100 is not below 100');

        $failed = $listener->ofType(RunFailed::class);
        Assert::same(count($failed), 1);
        Assert::same($failed[0]->attempt, 1);
        Assert::same($failed[0]->arguments, ['value' => 3989]);
        Assert::instanceOf($failed[0]->failure, \RuntimeException::class);

        Assert::same(count($listener->ofType(ShrinkTried::class)), 39);

        $accepted = $listener->ofType(ShrinkAccepted::class);
        Assert::same(count($accepted), 9);
        Assert::same(
            array_map(static fn(ShrinkAccepted $event): int => $event->step, $accepted),
            [1, 2, 3, 4, 5, 6, 7, 8, 9],
        );
    }

    public function shrinkingReplacesOneParameterInPlace(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(
                ['a' => Gen::intBetween(0, 10_000), 'b' => Gen::intBetween(0, 10_000)],
                ['a', 'b'],
            ),
            new CallableTrialExecutor(static function (int $a, int $b): void {
                if ($a + $b >= 1000) {
                    throw new \RuntimeException('sum too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['a' => 3989, 'b' => 7638]);
        Assert::same($example->shrunkArguments, ['a' => 0, 'b' => 1000]);
        Assert::same($example->shrinkSteps, 8);
        Assert::same($example->shrinkTrials, 44);
    }

    public function maxShrinksZeroDisablesShrinking(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value'], maxShrinks: 0),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException('too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['value' => 3989]);
        Assert::same($example->shrunkArguments, $example->originalArguments);
        Assert::same($example->shrinkSteps, 0);
        Assert::same($example->shrinkTrials, 0);
    }

    public function maxShrinksCapsAcceptedSteps(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value'], maxShrinks: 2),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException('too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrinkSteps, 2);
        Assert::same($example->shrunkArguments, ['value' => 998]);
        Assert::same($example->shrinkTrials, 4);
    }

    public function unboundedShrinkIsNotCappedByTheDrawLimit(): void
    {
        // Without in-body draws there is no implicit step cap: a 2000-node
        // chain descends all the way to its leaf.
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => new ChainArbitrary(2000)], ['value'], runs: 1),
            new CallableTrialExecutor(static function (int $value): void {
                throw new \RuntimeException('always fails');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['value' => 0]);
        Assert::same($example->shrinkSteps, 2000);
        Assert::same($example->shrinkTrials, 2000);
    }

    public function inBodyDrawsShrinkThroughTheTape(): void
    {
        $listener = new CollectingListener();

        $result = (new PropertyRunner())->run(
            $this->definition([], [], runs: 50),
            new CallableTrialExecutor(static function (): void {
                $draw = Gen::draw(Gen::intBetween(0, 1000));

                if ($draw >= 10) {
                    throw new \RuntimeException(sprintf('draw %d too big', $draw));
                }
            }),
            [$listener],
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['draw#1' => 359]);
        Assert::same($example->shrunkArguments, ['draw#1' => 10]);
        Assert::same($example->shrinkSteps, 7);
        Assert::same($example->shrinkTrials, 22);

        // Tape shrink trials report the single position as `draw#1` throughout.
        $tried = $listener->ofType(ShrinkTried::class);
        Assert::same(count($tried), 22);
        Assert::same(
            array_values(array_unique(array_map(static fn(ShrinkTried $event): string => $event->parameter, $tried))),
            ['draw#1'],
        );

        $accepted = $listener->ofType(ShrinkAccepted::class);
        Assert::same(
            array_map(static fn(ShrinkAccepted $event): int => $event->step, $accepted),
            [1, 2, 3, 4, 5, 6, 7],
        );
        Assert::same(
            array_values(array_unique(array_map(static fn(ShrinkAccepted $event): string => $event->parameter, $accepted))),
            ['draw#1'],
        );
    }

    public function notesFollowTheOriginalAndTheShrunkRun(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(['n' => Gen::intBetween(0, 1000)], ['n'], runs: 50),
            new CallableTrialExecutor(static function (int $n): void {
                Gen::note('double', $n * 2);
                Gen::note('seen', 'yes');

                if ($n >= 10) {
                    throw new \RuntimeException('too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['n' => 10]);
        Assert::same($example->originalNotes, ['double' => $example->originalArguments['n'] * 2, 'seen' => 'yes']);
        Assert::same($example->shrunkNotes, ['double' => 20, 'seen' => 'yes']);
        Assert::string($result->failure()->getMessage())->contains('Notes:    double=20, seen="yes"');
    }

    public function notesOfARejectedShrinkCandidateAreNotAdopted(): void
    {
        // A candidate that passes leaves a note too; only the notes of a
        // candidate that still fails may replace the current ones.
        $result = (new PropertyRunner())->run(
            $this->definition(['n' => Gen::intBetween(0, 1000)], ['n'], runs: 50),
            new CallableTrialExecutor(static function (int $n): void {
                Gen::note('n', $n);

                if ($n >= 10) {
                    throw new \RuntimeException('too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        Assert::same($result->counterExample()->shrunkNotes, ['n' => 10]);
    }

    public function notesAreTheOriginalOnesWhenShrinkingIsOff(): void
    {
        $result = (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'shrink::property',
                name: 'property',
                generators: ['n' => Gen::intBetween(10, 1000)],
                parameterNames: ['n'],
                config: new PropertyConfig(runs: 5, seed: 42, shrink: ShrinkMode::Off),
            ),
            new CallableTrialExecutor(static function (int $n): void {
                Gen::note('n', $n);

                throw new \RuntimeException('always');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkNotes, $example->originalNotes);
        Assert::same($example->originalNotes, ['n' => $example->originalArguments['n']]);
    }

    public function aRandomizerOverTheDrawnEngineShrinksItsDecisions(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(['randomizer' => Gen::randomizer()], ['randomizer'], runs: 50),
            new CallableTrialExecutor(static function (\Random\Randomizer $randomizer): void {
                $shuffled = $randomizer->shuffleArray([1, 2, 3, 4]);

                if ($shuffled !== [1, 2, 3, 4]) {
                    throw new \RuntimeException('not the identity: ' . implode(',', $shuffled));
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        // The randomizer itself is a leaf; the decisions are the tape.
        Assert::true(array_key_exists('draw#1', $example->originalArguments));
        Assert::true($example->shrinkSteps > 0);
        Assert::true(strlen($example->shrunkArguments['draw#1']) === 8);

        // The shrunk tape still falsifies — and is byte-wise smaller than the original.
        Assert::true($example->shrunkArguments['draw#1'] <= $example->originalArguments['draw#1']);
        Assert::string($result->failure()->getMessage())->contains('not the identity');
    }

    public function eachTapePositionShrinksInPlace(): void
    {
        $listener = new CollectingListener();

        $result = (new PropertyRunner())->run(
            $this->definition([], [], runs: 50),
            new CallableTrialExecutor(static function (): void {
                $first = Gen::draw(Gen::intBetween(0, 1000));
                $second = Gen::draw(Gen::intBetween(0, 1000));

                if ($first + $second >= 100) {
                    throw new \RuntimeException('sum too big');
                }
            }),
            [$listener],
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['draw#1' => 359, 'draw#2' => 355]);
        Assert::same($example->shrunkArguments, ['draw#1' => 0, 'draw#2' => 100]);
        Assert::same($example->shrinkSteps, 5);
        Assert::same($example->shrinkTrials, 23);

        $accepted = $listener->ofType(ShrinkAccepted::class);
        Assert::same(
            array_map(static fn(ShrinkAccepted $event): string => $event->parameter, $accepted),
            ['draw#1', 'draw#2', 'draw#2', 'draw#2', 'draw#2'],
        );
        Assert::same(
            array_map(static fn(ShrinkAccepted $event): int => $event->step, $accepted),
            [1, 2, 3, 4, 5],
        );
    }

    public function shrinkingKeepsToTheKindOfFailureThatWasFound(): void
    {
        // Small inputs trip the body's setup with a different exception. A
        // candidate that fails differently is not a smaller counterexample of
        // the assertion that was found: the descent stops at the assertion's
        // own boundary instead of sliding into the setup failure at 0.
        $listener = new CollectingListener();

        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value']),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value < 50) {
                    throw new \LogicException('setup cannot handle a small value');
                }

                if ($value >= 100) {
                    throw new \RuntimeException(sprintf('%d is not below 100', $value));
                }
            }),
            [$listener],
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['value' => 3989]);
        Assert::same($example->shrunkArguments, ['value' => 100]);
        Assert::instanceOf($example->failure, \RuntimeException::class);

        // 0 is tried (and refused) on every pass; nothing below 100 is ever accepted.
        $tried = $listener->ofType(ShrinkTried::class);
        Assert::true(array_filter($tried, static fn(ShrinkTried $event): bool => !$event->accepted && $event->candidate === 0) !== []);

        foreach ($listener->ofType(ShrinkAccepted::class) as $event) {
            Assert::true(is_int($event->after) && $event->after >= 100);
        }
    }

    public function aCandidateThatFailsWithoutAnExceptionIsAcceptedWhateverTheOriginalWas(): void
    {
        // A trial executor may report a failure without a throwable (an
        // adapter's non-exception failure status). There is nothing to compare
        // the original's exception class against, so the candidate counts.
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value']),
            new class implements TrialExecutor {
                #[\Override]
                public function execute(array $arguments): TrialOutcome
                {
                    $value = $arguments['value'];

                    if (!is_int($value) || $value < 100) {
                        return TrialOutcome::passed();
                    }

                    return $value >= 1_000
                        ? TrialOutcome::failed(new \RuntimeException(sprintf('%d is not below 1000', $value)))
                        : TrialOutcome::failed();
                }
            },
        );

        Assert::instanceOf($result, Falsified::class);
        Assert::same($result->counterExample()->originalArguments, ['value' => 3989]);
        Assert::same($result->counterExample()->shrunkArguments, ['value' => 100]);
    }

    public function aCandidateEnumerationThatThrowsEndsWithoutLosingTheCounterexample(): void
    {
        // The tree yields one passing candidate (0) and then breaks. The throw
        // ends that node's enumeration; the counterexample the random phase
        // found is reported as is, with the one trial that was made.
        $listener = new CollectingListener();

        $result = (new PropertyRunner())->run(
            $this->definition(['value' => new ThrowingShrinkArbitrary()], ['value']),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 5) {
                    throw new \RuntimeException(sprintf('%d is not below 5', $value));
                }
            }),
            [$listener],
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['value' => 10]);
        Assert::same($example->shrunkArguments, ['value' => 10]);
        Assert::same($example->shrinkSteps, 0);
        Assert::same($example->shrinkTrials, 1);
        Assert::same(count($listener->ofType(ShrinkTried::class)), 1);
        Assert::same(count($listener->ofType(ShrinkAccepted::class)), 0);
        // Not "it did not shrink": what ended the enumeration is on the record.
        Assert::same($example->shrinkErrors, ['LogicException: shrink tree broke']);
    }

    public function aDrawWhoseEnumerationThrowsEndsWithoutLosingTheCounterexample(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition([], [], runs: 50),
            new CallableTrialExecutor(static function (): void {
                $draw = Gen::draw(new ThrowingShrinkArbitrary());

                if ($draw >= 5) {
                    throw new \RuntimeException(sprintf('draw %d too big', $draw));
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['draw#1' => 10]);
        Assert::same($example->shrunkArguments, ['draw#1' => 10]);
        Assert::same($example->shrinkSteps, 0);
        Assert::same($example->shrinkTrials, 1);
    }

    public function counterexampleMergesParametersAndDraws(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value']),
            new CallableTrialExecutor(static function (int $value): void {
                Gen::draw(Gen::intBetween(0, 1000));

                if ($value >= 100) {
                    throw new \RuntimeException('value too big');
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['value' => 3989, 'draw#1' => 355]);
        Assert::same($example->shrunkArguments, ['value' => 100, 'draw#1' => 0]);
        Assert::same($example->shrinkSteps, 10);
        Assert::same($example->shrinkTrials, 40);
    }

    /**
     * @param array<string, ArbitraryInterface> $generators
     * @param list<string> $parameterNames
     */
    public function shrinkingKeepsToTheLineThatFailed(): void
    {
        // Both throws are RuntimeExceptions, so the class alone cannot tell
        // them apart: a candidate below 100 fails at the second line, which is
        // a different bug. The descent stops at 100 instead of reporting 0 as
        // the minimal counterexample of a failure 0 never produced.
        $result = (new PropertyRunner())->run(
            $this->ownDefinition('shrinkingKeepsToTheLineThatFailed', ['value' => Gen::intBetween(0, 10_000)]),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException('at or above 100');
                }

                throw new \RuntimeException('below 100');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->originalArguments, ['value' => 3989]);
        Assert::same($example->shrunkArguments, ['value' => 100]);
        Assert::same($example->failure?->getMessage(), 'at or above 100');
    }

    public function shrinkingKeepsToTheCallThatFailed(): void
    {
        // Both failures are raised from the same line of another file — what an
        // assertion library does to every assertion in a body. The line that
        // tells them apart is the one in the property's own file that called in.
        $result = (new PropertyRunner())->run(
            $this->ownDefinition('shrinkingKeepsToTheCallThatFailed', ['value' => Gen::intBetween(0, 10_000)]),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    FailingHelper::raise('at or above 100');
                }

                FailingHelper::raise('below 100');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['value' => 100]);
        Assert::same($example->failure?->getMessage(), 'at or above 100');
    }

    public function anIdThatNamesNoClassLeavesTheClassAsTheWholeIdentity(): void
    {
        // The place a failure came from is only readable when the id names a
        // loaded class. Without it the criterion is what it always was, and the
        // descent slides into the second line: that is the cost of an
        // adapter-supplied id string, not a silent stall.
        $result = (new PropertyRunner())->run(
            $this->definition(['value' => Gen::intBetween(0, 10_000)], ['value']),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException('at or above 100');
                }

                throw new \RuntimeException('below 100');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['value' => 0]);
        Assert::same($example->failure?->getMessage(), 'below 100');
    }

    public function aFailureReachedThroughStacksOfDifferentHeightStillShrinks(): void
    {
        // The identity is one place, not a stack: the helper recurses as deep as
        // the input is large, and every trial arrives at the same body line. A
        // criterion that compared traces would refuse every smaller candidate
        // and report the input it started from.
        $result = (new PropertyRunner())->run(
            $this->ownDefinition('aFailureReachedThroughStacksOfDifferentHeightStillShrinks', ['value' => Gen::intBetween(0, 10_000)]),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    FailingHelper::raiseFromDepth('at or above 100', intdiv($value, 250));
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        $example = $result->counterExample();
        Assert::same($example->shrunkArguments, ['value' => 100]);
    }

    /**
     * A definition whose id names this very class, so the engine can read the
     * file the property bodies above are written in.
     *
     * @param array<string, ArbitraryInterface> $generators
     */
    private function ownDefinition(string $method, array $generators): PropertyDefinition
    {
        return new PropertyDefinition(
            id: self::class . '::' . $method,
            name: $method,
            generators: $generators,
            parameterNames: array_keys($generators),
            config: new PropertyConfig(runs: 200, seed: 42),
        );
    }

    private function definition(
        array $generators,
        array $parameterNames,
        int $runs = 200,
        ?int $maxShrinks = null,
    ): PropertyDefinition {
        return new PropertyDefinition(
            id: 'shrink::property',
            name: 'property',
            generators: $generators,
            parameterNames: $parameterNames,
            config: new PropertyConfig(runs: $runs, seed: 42, maxShrinks: $maxShrinks),
        );
    }
}
