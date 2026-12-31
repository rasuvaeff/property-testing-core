<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Runner;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Assume;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\ExampleViolationException;
use Rasuvaeff\PropertyTesting\GaveUpException;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\GenerationErrorException;
use Rasuvaeff\PropertyTesting\Internal\CheckLoop;
use Rasuvaeff\PropertyTesting\Internal\CorpusSession;
use Rasuvaeff\PropertyTesting\Internal\Descent;
use Rasuvaeff\PropertyTesting\Internal\DrawnInput;
use Rasuvaeff\PropertyTesting\Internal\ExhaustiveWalk;
use Rasuvaeff\PropertyTesting\Internal\FixedInputs;
use Rasuvaeff\PropertyTesting\Internal\Listeners;
use Rasuvaeff\PropertyTesting\Internal\PathReplay;
use Rasuvaeff\PropertyTesting\Internal\PhaseContext;
use Rasuvaeff\PropertyTesting\Internal\PhaseCounters;
use Rasuvaeff\PropertyTesting\Internal\RandomPhase;
use Rasuvaeff\PropertyTesting\Internal\Shrinker;
use Rasuvaeff\PropertyTesting\Internal\ShrinkTrials;
use Rasuvaeff\PropertyTesting\Internal\TargetSearch;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\CorpusEntry;
use Rasuvaeff\PropertyTesting\Runner\CoverageFailed;
use Rasuvaeff\PropertyTesting\Runner\ExampleFailed;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\GaveUp;
use Rasuvaeff\PropertyTesting\Runner\GenerationFailed;
use Rasuvaeff\PropertyTesting\Runner\Passed;
use Rasuvaeff\PropertyTesting\Runner\Phase;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Runner\RunStatistics;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\TrialOutcome;
use Rasuvaeff\PropertyTesting\Tests\Support\RecordingCorpus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The engine driven directly, without the Testo adapter: a hand-built
 * definition, the callable executor and structured results. The deep loop
 * semantics (events, corpus, deadline, budget, draws) stay characterised
 * through the interceptor suites; this pins the standalone surface the split
 * extracts into property-testing-core.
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
#[Covers(Passed::class)]
#[Covers(Falsified::class)]
#[Covers(GaveUp::class)]
#[Covers(CoverageFailed::class)]
#[Covers(GenerationFailed::class)]
#[Covers(ExampleFailed::class)]
#[Covers(RunStatistics::class)]
#[Covers(PhaseCounters::class)]
#[Covers(PhaseContext::class)]
#[Covers(Descent::class)]
final class PropertyRunnerTest
{
    public function passedCarriesTheRunStatistics(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 25),
            new CallableTrialExecutor(static function (int $value): void {
                Classify::when($value >= 0, 'non-negative');
            }),
        );

        Assert::instanceOf($result, Passed::class);
        Assert::null($result->failure());
        Assert::same($result->statistics->checks, 25);
        Assert::same($result->statistics->attempts, 25);
        Assert::same($result->statistics->discards, 0);
        Assert::same($result->statistics->skips, 0);
        Assert::same($result->statistics->classifications, ['non-negative' => 25]);
    }

    public function falsificationShrinksToTheMinimalCounterexample(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 200),
            new CallableTrialExecutor(static function (int $value): void {
                if ($value >= 100) {
                    throw new \RuntimeException(sprintf('%d is not below 100', $value));
                }
            }),
        );

        Assert::instanceOf($result, Falsified::class);

        $example = $result->counterExample();
        Assert::same($example->seed, 42);
        Assert::same($example->shrunkArguments, ['value' => 100]);
        Assert::instanceOf($example->failure, \RuntimeException::class);
        Assert::same($result->failure(), $result->exception);
        Assert::same($result->exception->getCounterExample(), $example);
    }

    public function exhaustedDiscardBudgetGivesUp(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 5, maxDiscards: 3),
            new CallableTrialExecutor(static fn() => Assume::that(condition: false)),
        );

        Assert::instanceOf($result, GaveUp::class);
        Assert::instanceOf($result->failure(), GaveUpException::class);
        Assert::same($result->exception->discardedRuns, 4);
        Assert::same($result->exception->maxDiscards, 3);
        Assert::same($result->statistics->checks, 0);
        Assert::same($result->statistics->discards, 4);
    }

    /**
     * A skip says nothing about the input, so it must not spend the discard
     * budget: a machine missing a dependency used to exhaust it and be told to
     * narrow generators that were never at fault.
     */
    public function environmentalSkipsAreCountedApartFromDiscards(): void
    {
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                // Two skips and one discard per successful run: 10 skips and
                // 5 discards by the fifth check. Each budget holds on its own;
                // the 15 of them charged to one, as they used to be, would have
                // exhausted it.
                return match (++$this->calls % 4) {
                    0 => TrialOutcome::passed(),
                    3 => TrialOutcome::discarded(),
                    default => TrialOutcome::skipped(),
                };
            }
        };

        $result = (new PropertyRunner())->run($this->definition(runs: 5, maxDiscards: 11), $executor);

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->checks, 5);
        Assert::same($result->statistics->discards, 5);
        Assert::same($result->statistics->skips, 10);
        Assert::same($result->statistics->attempts, 20);
    }

    public function exhaustedSkipBudgetGivesUpAndBlamesTheEnvironment(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 5, maxDiscards: 3),
            new class implements TrialExecutor {
                #[\Override]
                public function execute(array $arguments): TrialOutcome
                {
                    return TrialOutcome::skipped();
                }
            },
        );

        Assert::instanceOf($result, GaveUp::class);
        Assert::same($result->exception->skippedRuns, 4);
        Assert::same($result->exception->discardedRuns, 0);
        Assert::true($result->exception->exhaustedBySkips);
        Assert::same($result->statistics->skips, 4);
        Assert::same($result->statistics->discards, 0);
        Assert::same(
            $result->exception->getMessage(),
            'Property "property" gave up after 4 attempt(s): 0/5 successful run(s), 4 skipped (maximum 3). '
            . 'The environment refused those runs, so the generators are not the cause: '
            . 'a missing dependency or a lifecycle hook skipped this property more often than it checked it.',
        );
    }

    /**
     * The discard budget filled to the brim, and the skip budget the one that
     * overflowed: the message must still name the environment. Anything that
     * compared the two counters more strictly would blame the generators here.
     */
    public function skipExhaustionIsReportedEvenWithTheDiscardBudgetFull(): void
    {
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                // Exactly maxDiscards discards, then nothing but skips.
                return ++$this->calls <= 2 ? TrialOutcome::discarded() : TrialOutcome::skipped();
            }
        };

        $result = (new PropertyRunner())->run($this->definition(runs: 5, maxDiscards: 2), $executor);

        Assert::instanceOf($result, GaveUp::class);
        Assert::same($result->exception->discardedRuns, 2);
        Assert::same($result->exception->skippedRuns, 3);
        Assert::true($result->exception->exhaustedBySkips);
        Assert::string($result->exception->getMessage())->contains('3 skipped (maximum 2)');
    }

    /**
     * Left implicit, the two budgets part ways: ten discards per run is a
     * distribution allowance, while a machine that cannot run the property does
     * not need ten chances per check to say so. A property skipped by a
     * `#[BeforeTest]` hook used to execute that hook `10 * runs + 1` times
     * before anything reported it as skipped.
     */
    public function anAllSkippedPropertyGivesUpAfterOneAttemptPerRequestedRun(): void
    {
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                ++$this->calls;

                return TrialOutcome::skipped();
            }
        };

        $result = (new PropertyRunner())->run($this->definition(runs: 20), $executor);

        Assert::instanceOf($result, GaveUp::class);
        Assert::same($executor->calls, 21);
        Assert::same($result->exception->skippedRuns, 21);
        Assert::same($result->exception->maxSkips, 20);
        Assert::same($result->exception->maxDiscards, 200);
        Assert::true($result->exception->exhaustedBySkips);
    }

    /**
     * The narrower skip budget must not cut short a property whose skips are
     * transient. After the second attempt the runner cannot yet know the skip
     * was permanent, so a run count of successful checks is the only thing it
     * may stop on.
     */
    public function skipsThatStopComingDoNotEndTheProperty(): void
    {
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                // Skipped as often as the budget allows, then never again: the
                // last skip lands on the boundary the phase gives up past.
                return ++$this->calls <= 2 ? TrialOutcome::skipped() : TrialOutcome::passed();
            }
        };

        $result = (new PropertyRunner())->run($this->definition(runs: 2), $executor);

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->checks, 2);
        Assert::same($result->statistics->skips, 2);
        Assert::same($result->statistics->attempts, 4);
    }

    /**
     * Implicit budgets are independent: skips at the skip budget's brim and
     * discards well past it still complete, because neither counter is charged
     * to the other's cap.
     */
    public function implicitBudgetsAreSpentIndependently(): void
    {
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                // Per successful run: three discards and one skip. Over five
                // checks that is 15 discards (cap 50) and 5 skips (cap 5) —
                // the second would have overflowed a shared cap of 5.
                return match (++$this->calls % 5) {
                    0 => TrialOutcome::passed(),
                    4 => TrialOutcome::skipped(),
                    default => TrialOutcome::discarded(),
                };
            }
        };

        $result = (new PropertyRunner())->run($this->definition(runs: 5), $executor);

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->checks, 5);
        Assert::same($result->statistics->discards, 15);
        Assert::same($result->statistics->skips, 5);
    }

    /**
     * An explicit `maxDiscards` keeps governing both budgets. It is the one
     * dial callers have, and exempting skips from it would make the configured
     * number mean less than it says.
     */
    public function anExplicitCapGovernsBothBudgets(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 100, maxDiscards: 3),
            new class implements TrialExecutor {
                #[\Override]
                public function execute(array $arguments): TrialOutcome
                {
                    return TrialOutcome::skipped();
                }
            },
        );

        Assert::instanceOf($result, GaveUp::class);
        Assert::same($result->exception->skippedRuns, 4);
        Assert::same($result->exception->maxSkips, 3);
        Assert::same($result->exception->maxDiscards, 3);
    }

    public function metCoverageLeavesThePropertyPassed(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 50),
            new CallableTrialExecutor(static function (int $value): void {
                Classify::cover($value >= 0, 'non-negative', 50.0);
            }),
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->requirements, ['non-negative' => 50.0]);
    }

    public function unmetCoverageFailsThePassingProperty(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 10),
            new CallableTrialExecutor(static function (int $value): void {
                Classify::cover($value < 0, 'negative', 99.0);
            }),
        );

        Assert::instanceOf($result, CoverageFailed::class);
        Assert::string($result->exception->getMessage())->contains('coverage not met');
        Assert::same($result->failure(), $result->exception);
        Assert::same($result->statistics->checks, 10);
    }

    public function aThrowingGeneratorEndsTheRunWithItsSeedAndAttempt(): void
    {
        // A bug in a map closure is not a property outcome: the body never
        // ran on the input. The run ends with an exception that names what
        // reproduces it, the original kept as previous (#185).
        $failure = new \LogicException('map bug');
        $draws = 0;
        $error = $this->generationError(
            new PropertyConfig(runs: 10, seed: 4242),
            Gen::map(Gen::intBetween(0, 100), static function (int $value) use ($failure, &$draws): int {
                return ++$draws === 4 ? throw $failure : $value;
            }),
            static function (int $value): void {
                Classify::cover(condition: true, label: 'any', minPercent: 1.0);
            },
        );

        Assert::same($error->seed, 4242);
        Assert::same($error->attempt, 4);
        Assert::same($error->propertyName, 'throwingGenerator');
        Assert::same($error->getPrevious(), $failure);
        Assert::same(
            $error->getMessage(),
            "Property \"throwingGenerator\": a generator threw while drawing the input of attempt 4; seed=4242\n  Error:    LogicException: map bug",
        );
        // The per-run statics are drained, as on every other exit.
        Assert::same(Classify::flushRequirements(), []);
    }

    public function aThrowingGeneratorInAnExhaustiveWalkIsReportedTheSameWay(): void
    {
        $error = $this->generationError(
            new PropertyConfig(runs: 10, seed: 9, exhaustive: true),
            Gen::map(Gen::elements([1, 2, 3]), static fn(int $value): int => $value === 2 ? throw new \DomainException('two') : $value),
            static function (int $value): void {},
        );

        // The walk materialises a parameter's whole axis before the first
        // input, so the error surfaces on the first attempt.
        Assert::same($error->attempt, 1);
        Assert::same($error->seed, 9);
        Assert::instanceOf($error->getPrevious(), \DomainException::class);
    }

    public function aThrowingGeneratorInASeedReplayNamesTheRecordedSeed(): void
    {
        $definition = new PropertyDefinition(
            id: 'standalone::throwingReplay',
            name: 'throwingReplay',
            generators: ['value' => Gen::map(Gen::intBetween(0, 100), static fn(int $value): int => throw new \LogicException('always'))],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 3, seed: 1),
            replayRegressions: true,
        );

        try {
            (new PropertyRunner())->run($definition, new CallableTrialExecutor(static function (int $value): void {}), [], new RecordingCorpus([CorpusEntry::seed(555)]));
        } catch (GenerationErrorException $error) {
            Assert::same($error->seed, 555);
            Assert::same($error->attempt, 1);

            return;
        }

        Assert::fail('the generator error escaped unwrapped or not at all');
    }

    public function exhaustedGeneratorReportsGenerationFailed(): void
    {
        $definition = new PropertyDefinition(
            id: 'standalone::neverGenerates',
            name: 'neverGenerates',
            generators: ['value' => Gen::filter(Gen::int(), static fn(): bool => false)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 5, seed: 42),
        );

        $result = (new PropertyRunner())->run(
            $definition,
            new CallableTrialExecutor(static function (): void {}),
        );

        Assert::instanceOf($result, GenerationFailed::class);
        Assert::same($result->failure(), $result->exception);
    }

    public function failingExampleShortCircuitsTheRandomPhase(): void
    {
        $bodies = 0;
        $definition = new PropertyDefinition(
            id: 'standalone::examplesFirst',
            name: 'examplesFirst',
            generators: ['value' => Gen::intBetween(0, 10)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 50, seed: 42),
            examples: [[999]],
        );

        $result = (new PropertyRunner())->run(
            $definition,
            new CallableTrialExecutor(static function (int $value) use (&$bodies): void {
                ++$bodies;

                if ($value > 10) {
                    throw new \RuntimeException('example input escaped the domain');
                }
            }),
        );

        Assert::instanceOf($result, ExampleFailed::class);
        Assert::instanceOf($result->failure(), ExampleViolationException::class);
        Assert::same($result->exception->getIndex(), 0);
        Assert::same($result->exception->getArguments(), [999]);
        Assert::same($bodies, 1);
    }

    /**
     * An example the body discards checked nothing: it still passes, and the
     * statistics count it — a skipped one is the environment's verdict and is
     * not counted.
     */
    public function examplesDiscardedByAssumeAreCountedNotFailed(): void
    {
        $definition = new PropertyDefinition(
            id: 'standalone::discardedExamples',
            name: 'discardedExamples',
            generators: ['value' => Gen::intBetween(0, 10)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 5, seed: 42),
            examples: [[-1], [3], [-2], [100]],
        );

        $result = (new PropertyRunner())->run(
            $definition,
            new class implements TrialExecutor {
                #[\Override]
                public function execute(array $arguments): TrialOutcome
                {
                    return match (true) {
                        $arguments['value'] < 0 => TrialOutcome::discarded(),
                        $arguments['value'] > 10 => TrialOutcome::skipped(),
                        default => TrialOutcome::passed(),
                    };
                }
            },
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->discardedExamples, 2);
        Assert::same($result->statistics->discards, 0);
    }

    public function discardedExamplesReachTheStatisticsWithoutARandomPhase(): void
    {
        $definition = new PropertyDefinition(
            id: 'standalone::examplesOnly',
            name: 'examplesOnly',
            generators: ['value' => Gen::intBetween(0, 10)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 5, seed: 42, phases: [Phase::Examples]),
            examples: [[-1]],
        );

        $result = (new PropertyRunner())->run($definition, new CallableTrialExecutor(static function (int $value): void {
            Assume::that($value >= 0);
        }));

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->discardedExamples, 1);
    }

    public function discardedExamplesReachTheStatisticsOfAnExhaustedPhase(): void
    {
        $definition = new PropertyDefinition(
            id: 'standalone::examplesThenGaveUp',
            name: 'examplesThenGaveUp',
            generators: ['value' => Gen::intBetween(0, 10)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: 5, seed: 42, maxDiscards: 3),
            examples: [[1]],
        );

        $result = (new PropertyRunner())->run($definition, new CallableTrialExecutor(static function (int $value): void {
            Assume::that(condition: false);
        }));

        Assert::instanceOf($result, GaveUp::class);
        Assert::same($result->statistics->discardedExamples, 1);
    }

    public function falsificationDrainsTheCoverageRequirements(): void
    {
        $result = (new PropertyRunner())->run(
            $this->definition(runs: 10),
            new CallableTrialExecutor(static function (int $value): void {
                Classify::cover($value < 0, 'negative', 99.0);

                throw new \RuntimeException('always fails');
            }),
        );

        Assert::instanceOf($result, Falsified::class);
        // Uniform with every other exit path: no armed requirements survive
        // the run for a standalone caller to trip over.
        Assert::same(Classify::flushRequirements(), []);
    }

    public function fixedSeedReproducesTheSameCounterexample(): void
    {
        $body = static function (int $value): void {
            if ($value > 5_000) {
                throw new \RuntimeException('too big');
            }
        };

        $first = (new PropertyRunner())->run($this->definition(runs: 100), new CallableTrialExecutor($body));
        $second = (new PropertyRunner())->run($this->definition(runs: 100), new CallableTrialExecutor($body));

        Assert::instanceOf($first, Falsified::class);
        Assert::instanceOf($second, Falsified::class);
        \assert($first instanceof Falsified && $second instanceof Falsified);
        Assert::same($first->counterExample()->originalArguments, $second->counterExample()->originalArguments);
        Assert::same($first->counterExample()->shrunkArguments, $second->counterExample()->shrunkArguments);
    }

    private function definition(int $runs, ?int $maxDiscards = null): PropertyDefinition
    {
        return new PropertyDefinition(
            id: 'standalone::property',
            name: 'property',
            generators: ['value' => Gen::intBetween(0, 10_000)],
            parameterNames: ['value'],
            config: new PropertyConfig(runs: $runs, seed: 42, maxDiscards: $maxDiscards),
        );
    }

    /**
     * @param \Closure(int): void $body
     */
    private function generationError(PropertyConfig $config, ArbitraryInterface $generator, \Closure $body): GenerationErrorException
    {
        $definition = new PropertyDefinition(
            id: 'standalone::throwingGenerator',
            name: 'throwingGenerator',
            generators: ['value' => $generator],
            parameterNames: ['value'],
            config: $config,
        );

        try {
            (new PropertyRunner())->run($definition, new CallableTrialExecutor($body));
        } catch (GenerationErrorException $error) {
            return $error;
        }

        Assert::fail('the generator error escaped unwrapped or not at all');
    }
}
