<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Runner;

use Rasuvaeff\PropertyTesting\Arbitrary\EdgeCasedArbitrary;
use Rasuvaeff\PropertyTesting\Assume;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\Event\CorpusFailed;
use Rasuvaeff\PropertyTesting\Event\CorpusPruned;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayInconclusive;
use Rasuvaeff\PropertyTesting\Event\CorpusStored;
use Rasuvaeff\PropertyTesting\Event\PropertyFinished;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\GenerationErrorException;
use Rasuvaeff\PropertyTesting\Internal\CheckLoop;
use Rasuvaeff\PropertyTesting\Internal\CorpusSession;
use Rasuvaeff\PropertyTesting\Internal\DrawnInput;
use Rasuvaeff\PropertyTesting\Internal\ExhaustiveWalk;
use Rasuvaeff\PropertyTesting\Internal\FixedInputs;
use Rasuvaeff\PropertyTesting\Internal\Listeners;
use Rasuvaeff\PropertyTesting\Internal\PathReplay;
use Rasuvaeff\PropertyTesting\Internal\Percent;
use Rasuvaeff\PropertyTesting\Internal\PhaseCounters;
use Rasuvaeff\PropertyTesting\Internal\RandomPhase;
use Rasuvaeff\PropertyTesting\Internal\Shrinker;
use Rasuvaeff\PropertyTesting\Internal\ShrinkTrials;
use Rasuvaeff\PropertyTesting\Internal\TargetSearch;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\Corpus;
use Rasuvaeff\PropertyTesting\Runner\CorpusEntry;
use Rasuvaeff\PropertyTesting\Runner\DistributionReport;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\GaveUp;
use Rasuvaeff\PropertyTesting\Runner\GenerationFailed;
use Rasuvaeff\PropertyTesting\Runner\Passed;
use Rasuvaeff\PropertyTesting\Runner\Phase;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyResult;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\TrialOutcome;
use Rasuvaeff\PropertyTesting\Tests\Support\CollectingListener;
use Rasuvaeff\PropertyTesting\Tests\Support\RecordingCorpus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Outcomes that used to report green (or red) without the run having earned
 * it: an exhaustive walk with no check, a phase set with nothing to check, a
 * parameterless "domain", a coverage gate tripping on float rounding, a seed
 * replay that could not judge, a prune that did not happen (#218, #219, #220).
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
#[Covers(EdgeCasedArbitrary::class)]
#[Covers(Percent::class)]
#[Covers(PropertyConfig::class)]
final class PropertyRunnerHonestOutcomeTest
{
    public function anExhaustiveWalkWhoseEveryInputIsDiscardedFails(): void
    {
        $result = $this->exhaustive(['n' => Gen::elements([1, 2, 3])], static function (int $n): void {
            Assume::that(condition: false);
        });

        Assert::instanceOf($result, GenerationFailed::class);
        Assert::string($result->exception->getMessage())->contains('produced no check (3 discarded)');
        Assert::same($result->exception->attempts, 3);
    }

    public function anExhaustiveWalkOverAWhollyFilteredDomainFails(): void
    {
        $calls = 0;

        $result = $this->exhaustive(
            ['n' => Gen::filter(Gen::intBetween(0, 9), static fn(int $n): bool => $n > 100)],
            static function (int $n) use (&$calls): void {
                ++$calls;
            },
        );

        Assert::instanceOf($result, GenerationFailed::class);
        Assert::string($result->exception->getMessage())->contains('produced no check (0 discarded)');
        Assert::same($calls, 0);
    }

    public function aCoverageGateWithZeroChecksIsNotMet(): void
    {
        $result = $this->exhaustive(['n' => Gen::elements([1, 2])], static function (int $n): void {
            Classify::cover(condition: true, label: 'any', minPercent: 10.0);
            Assume::that(condition: false);
        });

        Assert::false($result instanceof Passed);
    }

    public function theImplicitDiscardCapDoesNotEndAFiniteWalkEarly(): void
    {
        // runs: 1 makes the sampling cap ten discards; the walk has 30 to skip.
        $result = $this->exhaustive(['n' => Gen::intBetween(0, 39)], static function (int $n): void {
            Assume::that($n >= 30);
        }, runs: 1);

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->discards, 30);
        Assert::same($result->statistics->checks, 10);
    }

    public function aPartiallyFilteredWalkReportsWhatItWalkedAndWhatWasDeclared(): void
    {
        $result = $this->exhaustive(
            ['n' => Gen::filter(Gen::intBetween(0, 9), static fn(int $n): bool => $n > 6)],
            static function (int $n): void {},
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->domainSize, 3);
        Assert::same($result->statistics->declaredDomainSize, 10);
    }

    public function aWalkOfTheWholeDeclaredDomainReportsBothSizesEqual(): void
    {
        $result = $this->exhaustive(['n' => Gen::intBetween(0, 4)], static function (int $n): void {});

        Assert::instanceOf($result, Passed::class);
        Assert::same($result->statistics->domainSize, 5);
        Assert::same($result->statistics->declaredDomainSize, 5);
    }

    public function edgeCasesOutsideTheInnerDomainAreWalkedFirstAndCounted(): void
    {
        $seen = [];

        $result = $this->exhaustive(
            ['n' => Gen::withEdgeCases(Gen::intBetween(0, 2), 99, 1, -5, 99)],
            static function (int $n) use (&$seen): void {
                $seen[] = $n;
            },
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($seen, [99, -5, 0, 1, 2]);
        Assert::same($result->statistics->domainSize, 5);
        Assert::same($result->statistics->declaredDomainSize, 5);
    }

    public function anEdgeCaseIsComparedStrictlyAgainstTheInnerDomain(): void
    {
        $edge = Gen::withEdgeCases(Gen::elements([1, 2]), '1', 1.0, 2);

        Assert::true($edge instanceof \Rasuvaeff\PropertyTesting\Enumerable);
        Assert::same($edge->domainSize(), 4);
        Assert::same(array_map(static fn($node): mixed => $node->value, [...$edge->enumerate()]), ['1', 1.0, 1, 2]);
    }

    public function anEdgeCaseFindsTheBoundaryCounterexampleOnTheFirstAttempt(): void
    {
        $result = $this->exhaustive(
            ['n' => Gen::withEdgeCases(Gen::intBetween(0, 9), 1000)],
            static function (int $n): void {
                if ($n > 500) {
                    throw new \RuntimeException('too big');
                }
            },
        );

        Assert::instanceOf($result, Falsified::class);
        Assert::same($result->counterExample()->runsBeforeFailure, 0);
    }

    public function aPhaseSetWithNothingThatChecksIsRejected(): void
    {
        foreach ([[Phase::Shrink], [Phase::Corpus], [Phase::Corpus, Phase::Shrink]] as $phases) {
            try {
                new PropertyConfig(phases: $phases);
                Assert::fail('Expected the phase set to be rejected');
            } catch (\InvalidArgumentException $e) {
                Assert::same($e->getMessage(), 'Phases must include Phase::Random or Phase::Examples; without either nothing is checked');
            }
        }

        Assert::same((new PropertyConfig(phases: [Phase::Examples, Phase::Corpus]))->phases, [Phase::Examples, Phase::Corpus]);
    }

    public function exhaustiveModeOnAParameterlessPropertyRunsTheRandomPhase(): void
    {
        $calls = 0;

        $result = (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'honest::property',
                name: 'property',
                generators: [],
                parameterNames: [],
                config: new PropertyConfig(runs: 50, seed: 42, exhaustive: true),
            ),
            new CallableTrialExecutor(static function () use (&$calls): void {
                ++$calls;
            }),
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($calls, 50);
        Assert::same($result->statistics->checks, 50);
        Assert::null($result->statistics->domainSize);
        Assert::null($result->statistics->exhaustiveDeclined);
    }

    public function aCoverageRequirementMetExactlyPasses(): void
    {
        foreach ([57, 29] as $required) {
            $i = 0;
            $listener = new CollectingListener();

            $result = (new PropertyRunner())->run(
                new PropertyDefinition(
                    id: 'honest::property',
                    name: 'property',
                    generators: ['n' => Gen::int()],
                    parameterNames: ['n'],
                    config: new PropertyConfig(runs: 100, seed: 42),
                ),
                new CallableTrialExecutor(static function (int $n) use (&$i, $required): void {
                    ++$i;
                    Classify::cover($i <= $required, 'x', (float) $required);
                }),
                [$listener],
            );

            Assert::instanceOf($result, Passed::class);
            $report = $listener->ofType(PropertyFinished::class)[0]->distribution;
            Assert::instanceOf($report, DistributionReport::class);
            Assert::same($report->unmetRequirements(), []);
        }
    }

    public function aSeedReplayThatCannotJudgeKeepsTheEntryAndDoesNotFailTheProperty(): void
    {
        $entry = CorpusEntry::seed(11);
        $corpus = new RecordingCorpus([$entry]);
        $listener = new CollectingListener();
        $executor = new class implements TrialExecutor {
            public int $calls = 0;

            #[\Override]
            public function execute(array $arguments): TrialOutcome
            {
                return ++$this->calls === 1 ? TrialOutcome::discarded() : TrialOutcome::passed();
            }
        };

        $result = (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'honest::property',
                name: 'property',
                generators: ['n' => Gen::int()],
                parameterNames: ['n'],
                config: new PropertyConfig(runs: 3, seed: 42, maxDiscards: 0),
            ),
            $executor,
            [$listener],
            $corpus,
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same($corpus->pruned, []);
        Assert::same($listener->ofType(CorpusPruned::class), []);

        $inconclusive = $listener->ofType(CorpusReplayInconclusive::class);
        Assert::same(count($inconclusive), 1);
        Assert::same($inconclusive[0]->propertyId, 'honest::property');
        Assert::same($inconclusive[0]->seed, 11);
        Assert::instanceOf($inconclusive[0]->result, GaveUp::class);
    }

    public function aFailingPruneEmitsNoCorpusPrunedAndKeepsRecording(): void
    {
        $corpus = new class implements Corpus {
            public array $remembered = [];

            #[\Override]
            public function recall(string $id, array $parameterNames): array
            {
                return [CorpusEntry::values(['n' => 1], seed: 3)];
            }

            #[\Override]
            public function remember(string $id, CounterExample $counterExample, array $parameterNames): void
            {
                $this->remembered[] = $counterExample;
            }

            #[\Override]
            public function prune(string $id, CorpusEntry $entry): void
            {
                throw new \RuntimeException('prune refused');
            }
        };
        $listener = new CollectingListener();
        $calls = 0;

        $result = (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'honest::property',
                name: 'property',
                generators: ['n' => Gen::intBetween(0, 100)],
                parameterNames: ['n'],
                config: new PropertyConfig(runs: 5, seed: 42),
            ),
            new CallableTrialExecutor(static function (int $n) use (&$calls): void {
                if (++$calls > 3) {
                    throw new \RuntimeException('fails later');
                }
            }),
            [$listener],
            $corpus,
        );

        Assert::instanceOf($result, Falsified::class);
        Assert::same($listener->ofType(CorpusPruned::class), []);
        Assert::same(array_map(static fn(CorpusFailed $e): string => $e->operation, $listener->ofType(CorpusFailed::class)), ['prune']);
        Assert::same(count($corpus->remembered), 1);
        Assert::same(count($listener->ofType(CorpusStored::class)), 1);
    }

    public function aGenerationErrorIsAnnouncedByPropertyFinishedBeforeItIsThrown(): void
    {
        $listener = new CollectingListener();

        try {
            (new PropertyRunner())->run(
                new PropertyDefinition(
                    id: 'honest::property',
                    name: 'property',
                    generators: ['n' => Gen::map(Gen::int(), static fn(int $n): int => throw new \LogicException('broken map'))],
                    parameterNames: ['n'],
                    config: new PropertyConfig(runs: 5, seed: 42),
                ),
                new CallableTrialExecutor(static function (int $n): void {}),
                [$listener],
            );
            Assert::fail('Expected a GenerationErrorException');
        } catch (GenerationErrorException $error) {
            $finished = $listener->ofType(PropertyFinished::class);
            Assert::same(count($finished), 1);
            Assert::same($finished[0]->failure, $error);
            Assert::null($finished[0]->distribution);
            Assert::null($finished[0]->search);
            Assert::same($listener->shapes()[array_key_last($listener->shapes())], 'PropertyFinished');
        }
    }

    private function exhaustive(array $generators, \Closure $body, int $runs = 10): PropertyResult
    {
        return (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'honest::property',
                name: 'property',
                generators: $generators,
                parameterNames: array_keys($generators),
                config: new PropertyConfig(runs: $runs, seed: 42, exhaustive: true),
            ),
            new CallableTrialExecutor($body),
        );
    }
}
