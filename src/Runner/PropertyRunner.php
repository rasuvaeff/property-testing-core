<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Runner;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\CoverageViolationException;
use Rasuvaeff\PropertyTesting\DeadlineExceededException;
use Rasuvaeff\PropertyTesting\Event\CorpusFailed;
use Rasuvaeff\PropertyTesting\Event\CorpusPruned;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayed;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayInconclusive;
use Rasuvaeff\PropertyTesting\Event\CorpusStored;
use Rasuvaeff\PropertyTesting\Event\ExampleFinished;
use Rasuvaeff\PropertyTesting\Event\ExampleStarted;
use Rasuvaeff\PropertyTesting\Event\PropertyEvent;
use Rasuvaeff\PropertyTesting\Event\PropertyFinished;
use Rasuvaeff\PropertyTesting\Event\PropertyNotExercised;
use Rasuvaeff\PropertyTesting\Event\PropertyStarted;
use Rasuvaeff\PropertyTesting\Event\RunDiscarded;
use Rasuvaeff\PropertyTesting\Event\RunFailed;
use Rasuvaeff\PropertyTesting\Event\RunPassed;
use Rasuvaeff\PropertyTesting\Event\RunStarted;
use Rasuvaeff\PropertyTesting\Event\ShrinkAccepted;
use Rasuvaeff\PropertyTesting\Event\ShrinkTried;
use Rasuvaeff\PropertyTesting\Event\TargetImproved;
use Rasuvaeff\PropertyTesting\ExampleViolationException;
use Rasuvaeff\PropertyTesting\GaveUpException;
use Rasuvaeff\PropertyTesting\GenerationErrorException;
use Rasuvaeff\PropertyTesting\GenerationExhaustedException;
use Rasuvaeff\PropertyTesting\Internal\Descent;
use Rasuvaeff\PropertyTesting\Internal\Domain;
use Rasuvaeff\PropertyTesting\Internal\DrawContext;
use Rasuvaeff\PropertyTesting\Internal\FailureIdentity;
use Rasuvaeff\PropertyTesting\Internal\Percent;
use Rasuvaeff\PropertyTesting\Internal\PhaseContext;
use Rasuvaeff\PropertyTesting\Internal\PhaseCounters;
use Rasuvaeff\PropertyTesting\Internal\ReplayVerdict;
use Rasuvaeff\PropertyTesting\Internal\SearchPool;
use Rasuvaeff\PropertyTesting\Internal\ShrinkPath;
use Rasuvaeff\PropertyTesting\PathViolationException;
use Rasuvaeff\PropertyTesting\PropertyListener;
use Rasuvaeff\PropertyTesting\PropertyViolationException;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\RegressionViolationException;
use Rasuvaeff\PropertyTesting\Shrinkable;
use Rasuvaeff\PropertyTesting\Target;
use Rasuvaeff\PropertyTesting\TimeBudgetExceededException;

/**
 * The framework-agnostic property engine: runs the explicit examples, replays
 * the regression corpus, generates random inputs until the required number of
 * successful checks completes, and shrinks the first falsifying run to a
 * minimal counterexample.
 *
 * The runner knows nothing about test frameworks: the body executes behind a
 * {@see TrialExecutor}, the outcome is a structured {@see PropertyResult}
 * carrying the engine's own exception types, observers listen through
 * {@see PropertyListener} events, and the regression corpus is an explicit
 * {@see Corpus} the caller resolves (no environment reads, no output, no
 * exit). Sequential-only: {@see Classify} and {@see DrawContext} are
 * process-local statics, armed and drained around every body execution.
 *
 * @api
 */
final readonly class PropertyRunner
{
    /**
     * Cap on accepted shrink steps once in-body draws are on the tape. An
     * accepted candidate can change the body's control flow and regrow the
     * tape with fresh trees, so tree depth alone no longer bounds the descent;
     * the cap guarantees termination. An explicit
     * {@see PropertyConfig::$maxShrinks} still wins.
     */
    private const MAX_DRAW_SHRINK_STEPS = 1000;

    private Clock $clock;

    public function __construct(?Clock $clock = null)
    {
        $this->clock = $clock ?? new MonotonicClock();
    }

    /**
     * @param iterable<PropertyListener> $listeners Observers of the run's
     *   lifecycle events, notified in the given order.
     *
     * @throws \InvalidArgumentException When the property pins a phase set without
     *   {@see Phase::Random} and declares no examples, so nothing would be checked.
     */
    public function run(
        PropertyDefinition $property,
        TrialExecutor $executor,
        iterable $listeners = [],
        ?Corpus $corpus = null,
    ): PropertyResult {
        $listeners = array_values(is_array($listeners) ? $listeners : iterator_to_array($listeners, preserve_keys: false));

        $config = $property->config;

        // A property that pins a phase set without the random phase and
        // declares no examples can only ever check a corpus entry, which
        // usually does not exist: it would pass having run nothing. Refused
        // up front, before any listener hears a start.
        if (!$config->phasesFromEnvironment && $property->examples === [] && !$config->runs(Phase::Random)) {
            throw new \InvalidArgumentException(sprintf(
                'Property "%s" runs without Phase::Random but declares no examples; nothing would be checked',
                $property->id,
            ));
        }

        $runs = $config->runs;
        $maxDiscards = $this->maxDiscards($config->maxDiscards, $runs);
        $maxSkips = $this->maxSkips($config->maxDiscards, $runs);
        $seed = $config->seed ?? ($config->derandomize
            ? $this->derivedSeed($property->id)
            : random_int(0, PHP_INT_MAX));

        // Discard requirements, labels, tables and a draw tape a previously
        // aborted property may have left over.
        Classify::flushRequirements();
        Classify::beginRun();
        Target::flushDirections();
        Target::beginRun();
        DrawContext::disarm();

        // Exhaustive mode decides once, before any phase: either the whole
        // parameter domain is walked (seed-independent, so the same walk
        // serves the random phase and a seed replay), or the reason it is
        // not goes into the report and the phase samples.
        [$domainSize, $exhaustiveDeclined] = $config->exhaustive
            ? $this->exhaustiveDomain($property, $config->exhaustiveBudget)
            : [null, null];

        $this->emit($listeners, new PropertyStarted($property->id, $seed, $runs));

        $discardedExamples = 0;
        $replayedCorpus = false;

        if ($config->runs(Phase::Examples)) {
            $examples = $this->runExamples($property, $executor, $seed, $listeners);

            if ($examples instanceof PropertyResult) {
                return $this->finish($listeners, $property->id, $examples, coverageAssessed: false);
            }

            $discardedExamples = $examples;
        }

        // Opt-in regression replay: re-run every recorded past failure first
        // (unless the adapter pinned the seed). A replay that fails again — in
        // any way — is reported immediately; only an entry whose replay passes
        // cleanly is pruned. An inconclusive replay must not delete the
        // recorded regression.
        // A corpus that throws (a Redis server refusing the connection, a
        // client error) is reported as a CorpusFailed event and dropped for the
        // rest of this run: the corpus is memory, not a verdict, and its
        // infrastructure failing must not fail — or abort — the property.
        if ($corpus instanceof Corpus && $property->replayRegressions && $config->runs(Phase::Corpus)) {
            try {
                $recalled = $corpus->recall($property->id, $property->parameterNames);
            } catch (\Throwable $failure) {
                $this->emit($listeners, new CorpusFailed($property->id, 'recall', $failure));
                $recalled = [];
                $corpus = null;
            }

            foreach ($recalled as $entry) {
                $replayedCorpus = true;

                if ($entry->isValues()) {
                    $this->emit($listeners, new CorpusReplayed($property->id, isValues: true, arguments: $entry->arguments, seed: $entry->seed));
                    $replay = $this->replayRegression($property, $executor, $entry->arguments, $entry->seed);

                    if ($replay instanceof PropertyResult) {
                        return $this->finish($listeners, $property->id, $replay, coverageAssessed: false);
                    }

                    if ($replay === ReplayVerdict::Inconclusive) {
                        // The environment skipped the run instead of judging
                        // the input — a dependency this machine lacks, not a
                        // regression that healed. Keep the entry: it is the
                        // memory of a failure every other environment must
                        // still see.
                        continue;
                    }
                } else {
                    $this->emit($listeners, new CorpusReplayed($property->id, isValues: false, arguments: [], seed: $entry->seed));
                    // Without the pinned path: it records ONE descent — the
                    // one the random phase below produces — and a recorded
                    // regression is a different run. Applied here it would
                    // report "path no longer applies" over the regression the
                    // corpus exists to surface.
                    //
                    // The recorded failure fell on attempt runsBeforeFailure+1,
                    // so a lowered runs count extends up to it — a replay that
                    // never reaches the failing attempt would pass and prune a
                    // live regression. Consequence: seed replay can run more
                    // attempts than the configured runs (a lowered PROPERTY_RUNS
                    // does not shorten it). Reproducing the recorded failure
                    // wins over the speed dial on this phase.
                    //
                    // The seed reproduces the recorded values only under the
                    // boundary mode it was recorded with (the modes share the
                    // roll, not the values it selects), so the replay uses the
                    // entry's mode, not the current configuration's: a suite
                    // that switched modes since must still see its regression.
                    $replayRuns = max($runs, ($entry->runsBeforeFailure ?? -1) + 1);
                    $replay = $this->runPhase($property, $executor, new Random($entry->seed, $entry->edgeCases), $entry->seed, $replayRuns, $this->maxDiscards($config->maxDiscards, $replayRuns), $this->maxSkips($config->maxDiscards, $replayRuns), $listeners, null, new PhaseCounters($domainSize, $exhaustiveDeclined, $discardedExamples));

                    if ($replay instanceof Falsified) {
                        return $this->finish($listeners, $property->id, $replay, $this->assessedCoverage($replay));
                    }

                    if (!$replay instanceof Passed) {
                        // Gave up, ran out of budget, missed a coverage gate:
                        // the replay could not say whether the recorded
                        // failure is still there. Failing the property here
                        // turned one machine's flake into a red every machine
                        // sharing the corpus saw forever; pruning would forget
                        // a regression nobody proved healed. Keep the entry
                        // and say so.
                        $this->emit($listeners, new CorpusReplayInconclusive($property->id, $entry->seed, $replay));

                        continue;
                    }
                }

                // A failed prune is reported as CorpusFailed and the entry
                // simply stays; the corpus stays in use, so a fresh
                // counterexample below is still recorded.
                if ($corpus instanceof Corpus && $this->corpusCall($listeners, $property->id, 'prune', static function () use ($corpus, $property, $entry): void {
                    $corpus->prune($property->id, $entry);
                })) {
                    $this->emit($listeners, new CorpusPruned($property->id, $entry->isValues(), $entry->seed));
                }
            }
        }

        // Without the random phase there is nothing left to check: the examples
        // and the corpus have already passed. The statistics say so honestly —
        // zero attempts, zero checks — instead of reporting the configured run
        // count as if it had happened, and coverage requirements are dropped
        // rather than assessed against an empty denominator.
        if (!$config->runs(Phase::Random)) {
            Classify::flushRequirements();

            if ($property->examples === [] && !$replayedCorpus) {
                $this->emit($listeners, new PropertyNotExercised($property->id, PropertyNotExercised::REASON_NO_EXAMPLES));
            }

            // coverageAssessed: false — the requirements were dropped a few
            // lines up, not judged, and the report must not claim otherwise.
            return $this->finish($listeners, $property->id, new Passed(new RunStatistics(
                attempts: 0,
                discards: 0,
                checks: 0,
                classifications: [],
                discardedExamples: $discardedExamples,
            )), coverageAssessed: false);
        }

        $result = $this->runPhase($property, $executor, new Random($seed, $config->edgeCases), $seed, $runs, $maxDiscards, $maxSkips, $listeners, $config->path, new PhaseCounters($domainSize, $exhaustiveDeclined, $discardedExamples), $corpus);

        if ($corpus instanceof Corpus && $result instanceof Falsified) {
            $counterExample = $result->counterExample();

            if ($this->corpusCall($listeners, $property->id, 'remember', static function () use ($corpus, $property, $counterExample): void {
                $corpus->remember($property->id, $counterExample, $property->parameterNames);
            })) {
                $this->emit($listeners, new CorpusStored($property->id, $counterExample));
            }
        }

        return $this->finish($listeners, $property->id, $result, $this->assessedCoverage($result));
    }

    /**
     * Whether the property's parameter domain can be enumerated within
     * $budget: the domain size when it can, otherwise the reason it cannot —
     * naming the first parameter without a finite domain, or the size against
     * the budget. In-body draws are not parameters and do not count.
     *
     * @return array{0: ?int, 1: ?string}
     */
    private function exhaustiveDomain(PropertyDefinition $property, int $budget): array
    {
        // One empty tuple is not a domain worth walking: it would check the
        // property once whatever runs says. Sample instead, silently — the
        // in-body draws are what varies.
        if ($property->parameterNames === []) {
            return [null, null];
        }

        foreach ($property->parameterNames as $name) {
            if (Domain::sizeOf($property->generators[$name]) === null) {
                return [null, sprintf('parameter "%s" has no finite domain to enumerate', $name)];
            }
        }

        $size = Domain::product($property->generators) ?? PHP_INT_MAX;

        if ($size > $budget) {
            return [null, sprintf('the domain has %s inputs, above the exhaustive budget of %d', $size === PHP_INT_MAX ? 'more than ' . PHP_INT_MAX : (string) $size, $budget)];
        }

        return [$size, null];
    }

    /**
     * The discard cap for a phase running $runs attempts: the configured value
     * when there is one, otherwise ten discards per run (saturating instead of
     * overflowing on huge run counts).
     */
    private function maxDiscards(?int $configured, int $runs): int
    {
        return $configured ?? ($runs > intdiv(PHP_INT_MAX, 10) ? PHP_INT_MAX : $runs * 10);
    }

    /**
     * The skip cap for the same phase. An explicit `maxDiscards` still governs
     * both budgets — it is the one dial callers have, and silently exempting
     * skips from it would make the configured number mean less than it says.
     * Left implicit the two part ways: ten discards per run is a distribution
     * allowance, and a machine that cannot run the property does not need ten
     * chances per check to say so. One per requested run is enough to tell a
     * flaky dependency from an absent one, and it costs a property skipped by
     * a `#[BeforeTest]` hook `runs + 1` executions of that hook instead of
     * `10 * runs + 1`.
     */
    private function maxSkips(?int $configured, int $runs): int
    {
        return $configured ?? $runs;
    }

    /**
     * The seed a derandomised run uses when none was pinned: a pure function of
     * the property's id, so the same property selects the same inputs on every
     * machine and every supported PHP version.
     *
     * Fifteen hex digits of a SHA-256 digest are 60 bits, which always fits an
     * int — and the mapping from a seed to the values it generates is untouched,
     * so this changes which seed a run picks, never what that seed produces.
     */
    private function derivedSeed(string $propertyId): int
    {
        return (int) hexdec(substr(hash('sha256', $propertyId), 0, 15));
    }

    /**
     * Notifies every listener, in registration order. A listener exception is
     * deliberately not caught: a listener observes the run, and its failure is
     * an infrastructure failure of the run itself, not something to hide.
     *
     * @param list<PropertyListener> $listeners
     */
    private function emit(array $listeners, PropertyEvent $event): void
    {
        foreach ($listeners as $listener) {
            $listener->onEvent($event);
        }
    }

    /**
     * Emits {@see PropertyFinished} and passes the result through — the single
     * exit point for every outcome that got past configuration.
     *
     * @param list<PropertyListener> $listeners
     */
    private function finish(
        array $listeners,
        string $propertyId,
        PropertyResult $result,
        bool $coverageAssessed,
    ): PropertyResult {
        // The target directions live for the property, like the coverage
        // requirements: drained here so nothing leaks into the next run().
        Target::flushDirections();

        $statistics = RunStatistics::of($result);

        $this->emit($listeners, new PropertyFinished(
            $propertyId,
            $result->failure(),
            $statistics instanceof \Rasuvaeff\PropertyTesting\Runner\RunStatistics ? DistributionReport::of($statistics, $coverageAssessed) : null,
            $statistics?->search,
        ));

        return $result;
    }

    /**
     * Whether an outcome came out of a completed check loop, which is the only
     * place the {@see Classify::cover()} requirements are judged. Every other
     * exit ends before the assessment — including the run that performs no
     * random phase at all.
     */
    private function assessedCoverage(PropertyResult $result): bool
    {
        return $result instanceof Passed || $result instanceof CoverageFailed;
    }

    /**
     * The random-input phase: generate until the required number of successful
     * checks has completed, shrink the first falsifying run into a
     * {@see Falsified} result, otherwise assess the {@see Classify::cover()}
     * requirements. Runs once per seed, so the regression-replay phase can
     * re-run it with a recorded seed.
     *
     * @param list<PropertyListener> $listeners
     * @param ?string $path The descent to follow instead of searching for one; null searches.
     *        Passed in rather than read off the config because a corpus seed replay is a
     *        different run from the one the path was recorded on.
     */
    private function runPhase(
        PropertyDefinition $property,
        TrialExecutor $executor,
        Random $random,
        int $seed,
        int $runs,
        int $maxDiscards,
        int $maxSkips,
        array $listeners,
        ?string $path,
        PhaseCounters $counters,
        ?Corpus $corpus = null,
    ): PropertyResult {
        $budgetMs = $property->config->budgetMs;
        $pool = new SearchPool();

        // The implicit discard cap is a sampling allowance — ten per run — and
        // a finite walk is not sampling: a legitimately discarded input is
        // skipped, not redrawn, so the walk goes to the end of its domain. An
        // explicit maxDiscards is the caller's dial and still applies.
        if ($counters->domainSize !== null && $property->config->maxDiscards === null) {
            $maxDiscards = PHP_INT_MAX;
        }

        $phase = new PhaseContext($property, $executor, $random, $seed, $counters, $pool, $listeners, $path, $runs, $maxDiscards, $maxSkips);
        $phaseStart = $this->clock->nanoseconds();

        // An enumerated domain is walked to its end regardless of $runs — a
        // discarded input is skipped, not resampled — and the walk is the
        // same for every seed; the seed still drives the in-body draws.
        $enumeration = $counters->domainSize === null ? null : Domain::cartesian($this->enumerableGenerators($property));

        while ($enumeration instanceof \Generator ? $enumeration->valid() : $counters->checks < $runs) {
            $overrun = $this->budgetExceeded($property, $budgetMs, $phaseStart, $runs, $counters);

            if ($overrun instanceof PropertyResult) {
                return $overrun;
            }

            try {
                if (!$enumeration instanceof \Generator) {
                    $trees = $this->generate($property->generators, $property->parameterNames, $random);
                } else {
                    // Keyed by parameter name already — the cartesian walk
                    // keeps the keys it was given, in their order.
                    /** @var array<string, Shrinkable> $trees */
                    $trees = $enumeration->current() ?? throw new \LogicException('The enumeration ended while still valid');
                    $enumeration->next();
                }
            } catch (GenerationExhaustedException $exhausted) {
                // A generator could not produce a valid value (e.g. Gen::filter()
                // whose predicate rejected every draw). Report it as a clean
                // failure rather than let it crash the run as an uncaught error.
                Classify::flushRun();
                Classify::flushRequirements();

                return new GenerationFailed($exhausted);
            } catch (\Throwable $error) {
                throw $this->generationError($property, $seed, $counters, $error, $listeners);
            }

            $verdict = $this->attempt($phase, $trees);

            if ($verdict instanceof PropertyResult) {
                return $verdict;
            }
        }

        if ($enumeration instanceof \Generator) {
            $counters->walked = $counters->attempts;

            // A walk that ran to its end without one check verified nothing:
            // every input discarded, or a filter that left none to walk.
            if ($counters->checks === 0) {
                Classify::flushRun();
                Classify::flushRequirements();

                return new GenerationFailed(new GenerationExhaustedException(
                    'Exhaustive enumeration',
                    $counters->attempts,
                    sprintf(
                        'the walk over property "%s" produced no check (%d discarded%s); a passing verdict would have checked nothing',
                        $property->name,
                        $counters->discards,
                        $counters->skips > 0 ? sprintf(', %d skipped', $counters->skips) : '',
                    ),
                ));
            }
        }

        // The search phase: opt-in, and only for a body that targeted
        // something. Every input it evaluates is a check like the random
        // phase's — the same accounting, the same budgets, the same exits.
        $search = null;

        if ($property->config->searchRuns > 0 && Target::directions() !== []) {
            $verdict = $this->search($phase, $budgetMs, $phaseStart, $corpus);

            if ($verdict instanceof PropertyResult) {
                return $verdict;
            }

            $search = $verdict;
        }

        $requirements = Classify::flushRequirements();

        $statistics = $counters->statistics($requirements, $search);
        $violation = $this->coverageViolation($property->name, $requirements, $counters->classifications, $counters->checks);

        if ($violation instanceof CoverageViolationException) {
            return new CoverageFailed($violation, $statistics);
        }

        return new Passed($statistics);
    }

    /**
     * The phase's wall-clock cap, checked before every attempt: once it runs
     * out, completing the remaining checks would only overrun further, so the
     * property fails instead of silently checking less.
     */
    private function budgetExceeded(PropertyDefinition $property, ?int $budgetMs, int $phaseStart, int $runs, PhaseCounters $counters): ?PropertyResult
    {
        if ($budgetMs === null) {
            return null;
        }

        $phaseElapsedNs = $this->clock->nanoseconds() - $phaseStart;

        if ($phaseElapsedNs <= $budgetMs * 1_000_000) {
            return null;
        }

        // Drained AND kept: an exit that never reached the coverage
        // assessment still reports what the body demanded, beside the
        // shares it actually got.
        $requirements = Classify::flushRequirements();

        return new TimeBudgetExceeded(
            exception: new TimeBudgetExceededException(
                propertyName: $property->name,
                budgetMs: $budgetMs,
                elapsedMs: (float) $phaseElapsedNs / 1e6,
                successfulRuns: $counters->checks,
                requiredRuns: $runs,
            ),
            statistics: $counters->statistics($requirements),
        );
    }

    /**
     * One input through the body: executed, classified, and either accounted
     * for (null) or turned into the result that ends the phase — a
     * falsification with its descent, an exhausted discard budget, an overlong
     * run. A passing run's target scores go to the pool, and a new best is
     * announced.
     *
     * @param array<string, Shrinkable> $trees
     */
    private function attempt(PhaseContext $phase, array $trees): ?PropertyResult
    {
        $property = $phase->property;
        $executor = $phase->executor;
        $random = $phase->random;
        $counters = $phase->counters;
        $listeners = $phase->listeners;
        $path = $phase->path;
        $maxDiscards = $phase->maxDiscards;
        $maxSkips = $phase->maxSkips;
        $maxShrinks = $property->config->maxShrinks;
        $shrinkMode = $property->config->shrink;
        $shrinkBudgetMs = $shrinkMode === ShrinkMode::Bounded ? $property->config->shrinkBudgetMs : null;
        $timeoutMs = $property->config->timeoutMs;

        ++$counters->attempts;
        Classify::beginRun();
        Target::beginRun();

        $arguments = $this->values($trees);

        $this->emit($listeners, new RunStarted($property->id, $counters->attempts, $arguments));

        DrawContext::arm($random);
        $runStart = $this->clock->nanoseconds();
        $outcome = $executor->execute($arguments);
        $runElapsedNs = $this->clock->nanoseconds() - $runStart;
        $notes = DrawContext::notes();
        $draws = DrawContext::disarm();
        $labels = Classify::flushRun();
        $tabulated = Classify::flushTables();
        $scores = Target::flushRun();

        // A discarded run is neither a failure nor a check. An
        // environmental skip is a discard in every way but one: it says
        // nothing about the generators, so it is counted apart and spends
        // a budget of its own. Charged to the same one, a machine missing
        // a dependency exhausted the discard budget and was told to narrow
        // generators that were never at fault.
        if ($outcome->isDiscarded()) {
            $this->emit($listeners, new RunDiscarded($property->id, $counters->attempts, $arguments, $this->drawArguments($draws), $outcome->isSkipped()));

            if ($outcome->isSkipped()) {
                ++$counters->skips;
            } else {
                ++$counters->discards;
            }

            if ($counters->discards > $maxDiscards || $counters->skips > $maxSkips) {
                $requirements = Classify::flushRequirements();

                return new GaveUp(
                    exception: new GaveUpException(
                        propertyName: $property->name,
                        requiredRuns: $phase->runs,
                        successfulRuns: $counters->checks,
                        discardedRuns: $counters->discards,
                        attempts: $counters->attempts,
                        maxDiscards: $maxDiscards,
                        skippedRuns: $counters->skips,
                        exhaustedBySkips: $counters->discards <= $maxDiscards,
                        maxSkips: $maxSkips,
                    ),
                    statistics: $counters->statistics($requirements),
                );
            }

            return null;
        }

        if ($outcome->isFailed()) {
            $this->emit($listeners, new RunFailed($property->id, $counters->attempts, $arguments, $this->drawArguments($draws), $outcome->failure, $runElapsedNs));
            $descent = $path === null
                ? $this->shrink($property->id, $executor, $trees, $draws, $notes, $random, $maxShrinks, $shrinkMode, $shrinkBudgetMs, $listeners, $outcome->failure)
                : $this->replayPath($property->id, $executor, $trees, $draws, $notes, $random, $path, $listeners);

            if ($descent instanceof PathViolationException) {
                Classify::flushRequirements();

                return new PathFailed($descent);
            }


            // Re-execute the minimised input a few times: a replay that
            // passes says the failure is nondeterminism in the body or
            // the code under test, not a counterexample — reported as
            // such rather than left to oscillate between corpus replays.
            [$replays, $passedOnReplay] = $this->replayCounterExample($executor, $descent->trees, $descent->tape, $random, $property->config->flakyReplays);

            // Drain the coverage requirements like every other exit path —
            // after the replays, which arm them again: the 2.8 interceptor
            // left them armed here and relied on the next property's
            // defensive flush, which a standalone runner caller does not
            // get between run() calls.
            Classify::flushRequirements();

            return new Falsified(new PropertyViolationException(new CounterExample(
                seed: $phase->seed,
                runsBeforeFailure: $counters->checks,
                originalArguments: array_merge($arguments, $this->drawArguments($draws)),
                shrunkArguments: array_merge($this->values($descent->trees), $this->drawArguments($descent->tape)),
                shrinkSteps: $descent->steps,
                // Report the failure of the minimised sequence, not the
                // original: for a shrunk counterexample the two can differ
                // (e.g. a different failing step), and the developer acts on
                // the minimal one. Falls back to the original when nothing shrank.
                failure: $descent->failure ?? $outcome->failure,
                discards: $counters->discards,
                shrinkTrials: $descent->trials,
                path: $path ?? $descent->path(),
                edgeCases: $random->edgeCases,
                skips: $counters->skips,
                originalNotes: $notes,
                shrunkNotes: $descent->notes,
                replays: $replays,
                passedOnReplay: $passedOnReplay,
                shrinkErrors: $descent->errors(),
            )));
        }

        // A passing but overlong run is a failure in its own right: the
        // input is pathological for the code under test. Checked after the
        // falsification branch so an assertion failure (more actionable)
        // wins when both happen, but before RunPassed — a timed-out run
        // must not be announced as successful. Reported unshrunk — shrink
        // acceptance would have to re-measure wall time, and timing noise
        // makes that descent non-deterministic.
        if ($timeoutMs !== null && $runElapsedNs > $timeoutMs * 1_000_000) {
            Classify::flushRequirements();

            return new DeadlineExceeded(new DeadlineExceededException(
                propertyName: $property->name,
                arguments: array_merge($arguments, $this->drawArguments($draws)),
                elapsedMs: (float) $runElapsedNs / 1e6,
                timeoutMs: $timeoutMs,
            ));
        }

        $this->emit($listeners, new RunPassed($property->id, $counters->attempts, $arguments, $this->drawArguments($draws), $labels, $runElapsedNs));
        $counters->passed($labels, $tabulated);

        foreach ($scores as $label => $score) {
            // A numeric label comes back from the array as an int.
            $label = (string) $label;
            $direction = Target::directions()[$label];
            $previous = $phase->pool->best($label);

            if ($phase->pool->offer($label, $direction, $score, $trees)) {
                $this->emit($listeners, new TargetImproved($property->id, $label, $direction, $score, $previous, $arguments));
            }
        }

        return null;
    }

    /**
     * Hill climbing over the pool: for as many runs as configured, take one
     * of the best inputs of a label (better ones more often), regenerate one
     * parameter, keep the rest, and let {@see attempt()} judge it — a better
     * score joins the pool, a failure ends the phase like any other. Labels
     * take turns. A {@see SearchCorpus} seeds the pool before the climb and
     * receives it after, so the next run resumes from here.
     *
     * @return PropertyResult|SearchReport The result that ended the search, or its report.
     */
    private function search(PhaseContext $phase, ?int $budgetMs, int $phaseStart, ?Corpus $corpus): PropertyResult|SearchReport
    {
        $property = $phase->property;
        $random = $phase->random;
        $counters = $phase->counters;
        $pool = $phase->pool;
        $listeners = $phase->listeners;
        if ($corpus instanceof SearchCorpus) {
            try {
                $recalled = $corpus->recallTargets($property->id, $property->parameterNames);
            } catch (\Throwable $failure) {
                $this->emit($listeners, new CorpusFailed($property->id, 'recallTargets', $failure));
                $recalled = [];
                $corpus = null;
            }

            foreach ($recalled as $label => $target) {
                // A stored numeric label decodes to an int key, whatever the
                // corpus declares.
                $label = strval($label);
                // A label the body now pushes the other way, or never
                // reported this run, has nothing to resume from.
                if ((Target::directions()[$label] ?? null) === $target['direction']) {
                    $pool->recall($label, $target['direction'], $target['entries']);
                }
            }
        }

        $evaluations = 0;
        $parameters = $property->parameterNames;

        // A property without parameters (only in-body draws) has nothing to
        // mutate: the search evaluates nothing and reports so.
        for ($run = 0; $parameters !== [] && $run < $property->config->searchRuns; ++$run) {
            $labels = $pool->labels();

            if ($labels === []) {
                break;
            }

            $overrun = $this->budgetExceeded($property, $budgetMs, $phaseStart, $phase->runs, $counters);

            if ($overrun instanceof PropertyResult) {
                return $overrun;
            }

            $label = $labels[$run % count($labels)];
            $trees = $pool->pick($label, $random);
            $name = $parameters[$random->int(0, count($parameters) - 1)];

            try {
                $trees[$name] = $property->generators[$name]->generate($random);
            } catch (GenerationExhaustedException $exhausted) {
                Classify::flushRequirements();

                return new GenerationFailed($exhausted);
            } catch (\Throwable $error) {
                throw $this->generationError($property, $phase->seed, $counters, $error, $listeners);
            }

            ++$evaluations;
            $verdict = $this->attempt($phase, $trees);

            if ($verdict instanceof PropertyResult) {
                return $verdict;
            }
        }

        if ($corpus instanceof SearchCorpus) {
            $this->corpusCall($listeners, $property->id, 'rememberTargets', static function () use ($corpus, $property, $pool): void {
                $corpus->rememberTargets($property->id, $pool->export(), $property->parameterNames);
            });
        }

        $targets = [];

        foreach (Target::directions() as $label => $direction) {
            $label = (string) $label;
            $targets[$label] = new TargetOutcome($label, $direction, $pool->best($label), $pool->improvements($label), $pool->recalledCount($label));
        }

        return new SearchReport($evaluations, $targets);
    }

    /**
     * Check the {@see Classify::cover()} requirements against the label counts
     * of the passing runs; every run passed, but an under-covered label means
     * the pass is (partially) vacuous and must fail. The successful-run loop
     * guarantees the denominator is always positive.
     *
     * @param array<array-key, float> $requirements Keyed by label — `array-key`, not `string`,
     *        because PHP stores a numeric label under an integer key (see {@see Classify::$current}).
     * @param array<array-key, int> $classifications Keyed by label, for the same reason.
     */
    private function coverageViolation(
        string $name,
        array $requirements,
        array $classifications,
        int $checks,
    ): ?CoverageViolationException {
        if ($requirements === []) {
            return null;
        }

        $unmet = [];
        foreach ($requirements as $label => $minPercent) {
            $count = $classifications[$label] ?? 0;
            $percent = Percent::of($count, $checks);

            if ($percent < $minPercent) {
                $unmet[] = sprintf(
                    '"%s" %.1f%% < required %.1f%% (%d/%d)',
                    $label,
                    $percent,
                    $minPercent,
                    $count,
                    $checks,
                );
            }
        }

        if ($unmet === []) {
            return null;
        }

        return new CoverageViolationException(sprintf(
            'Property "%s" coverage not met: %s',
            $name,
            implode('; ', $unmet),
        ));
    }

    /**
     * The generators in parameter order, as the enumerables
     * {@see exhaustiveDomain()} already found them to be.
     *
     * @return array<string, \Rasuvaeff\PropertyTesting\Enumerable>
     */
    private function enumerableGenerators(PropertyDefinition $property): array
    {
        $enumerables = [];

        foreach ($property->parameterNames as $name) {
            $generator = $property->generators[$name];

            if (!$generator instanceof \Rasuvaeff\PropertyTesting\Enumerable) {
                throw new \LogicException(sprintf('Parameter "%s" was found enumerable and no longer is', $name));
            }

            $enumerables[$name] = $generator;
        }

        return $enumerables;
    }

    /**
     * A generator that threw is a bug in the generator, not an outcome of the
     * property: the body never ran, there is nothing to shrink. The run ends
     * with an exception that names the seed and the attempt, so the failure
     * stays reproducible; the per-run statics are drained first, as on every
     * other exit.
     */
    /**
     * @param list<PropertyListener> $listeners
     */
    private function generationError(PropertyDefinition $property, int $seed, PhaseCounters $counters, \Throwable $error, array $listeners): GenerationErrorException
    {
        Classify::flushRequirements();
        Target::flushDirections();

        $exception = new GenerationErrorException(
            propertyName: $property->name,
            seed: $seed,
            attempt: $counters->attempts + 1,
            previous: $error,
        );

        // The run ends here as surely as through finish(): listeners hear it,
        // with the exception as the failure and no counters to report.
        $this->emit($listeners, new PropertyFinished($property->id, $exception));

        return $exception;
    }

    /**
     * @param array<string, ArbitraryInterface> $generators
     * @param list<string> $parameterNames
     * @return array<string, Shrinkable>
     */
    private function generate(array $generators, array $parameterNames, Random $random): array
    {
        return array_combine(
            $parameterNames,
            array_map(
                static fn(string $name): Shrinkable => $generators[$name]->generate($random),
                $parameterNames,
            ),
        );
    }

    /**
     * @param array<string, Shrinkable> $trees
     * @return array<string, mixed>
     */
    private function values(array $trees): array
    {
        return array_map(
            static fn(Shrinkable $tree): mixed => $tree->value,
            $trees,
        );
    }

    /**
     * Runs the fixed examples (if any) before the random inputs, short-circuiting
     * on the first failure — a pinned example is already minimal, so it is not
     * shrunk. Returns the failing result, or — when all pass — how many of
     * them the body discarded with {@see \Rasuvaeff\PropertyTesting\Assume::that()}:
     * such an example passes, but checked nothing, and the statistics say so.
     *
     * @param list<PropertyListener> $listeners
     */
    private function runExamples(
        PropertyDefinition $property,
        TrialExecutor $executor,
        int $seed,
        array $listeners,
    ): PropertyResult|int {
        $timeoutMs = $property->config->timeoutMs;
        $index = 0;
        $discarded = 0;
        // Examples may call Gen::draw(); their draws come from a dedicated
        // deterministic stream so the random phase's sequence is untouched.
        $random = new Random($seed, $property->config->edgeCases);

        foreach ($property->examples as $arguments) {
            $this->emit($listeners, new ExampleStarted($property->id, $index, $arguments));
            Classify::beginRun();
            DrawContext::arm($random);
            $runStart = $this->clock->nanoseconds();
            $outcome = $executor->execute($this->named($property->parameterNames, $arguments));
            $runElapsedNs = $this->clock->nanoseconds() - $runStart;
            DrawContext::disarm();
            Classify::flushRun();

            $exampleFailed = $outcome->isFailed();

            // The per-run deadline applies to examples too: a pinned input can
            // be the pathological one. Example arity matches the parameter
            // list, so positional arguments are reported under their names.
            // Evaluated before ExampleFinished so a timed-out example is not
            // announced to listeners as successful; the assertion failure
            // still wins when both happen.
            $deadlineFailure = !$exampleFailed && $timeoutMs !== null && $runElapsedNs > $timeoutMs * 1_000_000
                ? new DeadlineExceededException(
                    propertyName: $property->name,
                    arguments: $this->named($property->parameterNames, $arguments),
                    elapsedMs: (float) $runElapsedNs / 1e6,
                    timeoutMs: $timeoutMs,
                )
                : null;

            $this->emit($listeners, new ExampleFinished($property->id, $index, $arguments, $exampleFailed ? $outcome->failure : $deadlineFailure));

            if ($exampleFailed) {
                return new ExampleFailed(new ExampleViolationException($index, $arguments, $outcome->failure));
            }

            if ($deadlineFailure instanceof DeadlineExceededException) {
                return new DeadlineExceeded($deadlineFailure);
            }

            if ($outcome->isDiscarded() && !$outcome->isSkipped()) {
                ++$discarded;
            }

            ++$index;
        }

        return $discarded;
    }

    /**
     * Replays one recorded regression: the minimised input of an earlier failure,
     * run once with the very values that failed. Returns the failing result, or
     * the verdict on an entry that did not fail: {@see ReplayVerdict::Stale}
     * when the input no longer falsifies the property (the caller then prunes
     * it) — including when the run is discarded, which means the recorded input
     * has fallen out of the property's domain — and
     * {@see ReplayVerdict::Inconclusive} when the environment skipped the run
     * instead of judging the input, where pruning would erase a live regression.
     *
     * Mirrors {@see runExamples()}'s lifecycle discipline: the input is not
     * shrunk (it is already minimal) and the per-run deadline applies.
     *
     * @param array<string, mixed> $arguments The recorded input, keyed by parameter name.
     * @param int $seed Seed of the run that recorded it.
     */
    private function replayRegression(
        PropertyDefinition $property,
        TrialExecutor $executor,
        array $arguments,
        int $seed,
    ): PropertyResult|ReplayVerdict {
        $timeoutMs = $property->config->timeoutMs;

        // Recall validated the key set against the live signature; order the
        // values the way the property declares its parameters.
        $ordered = array_combine(
            $property->parameterNames,
            array_map(static fn(string $name): mixed => $arguments[$name], $property->parameterNames),
        );

        Classify::beginRun();
        // A recorded regression may call Gen::draw(); its draws come from a
        // dedicated deterministic stream keyed on the recording run's seed.
        DrawContext::arm(new Random($seed, $property->config->edgeCases));
        $runStart = $this->clock->nanoseconds();
        $outcome = $executor->execute($ordered);
        $runElapsedNs = $this->clock->nanoseconds() - $runStart;
        DrawContext::disarm();
        Classify::flushRun();

        if ($outcome->isFailed()) {
            return new RegressionFailed(new RegressionViolationException($arguments, $seed, $outcome->failure));
        }

        if ($timeoutMs !== null && $runElapsedNs > $timeoutMs * 1_000_000) {
            return new DeadlineExceeded(new DeadlineExceededException(
                propertyName: $property->name,
                arguments: $arguments,
                elapsedMs: (float) $runElapsedNs / 1e6,
                timeoutMs: $timeoutMs,
            ));
        }

        return $outcome->isSkipped() ? ReplayVerdict::Inconclusive : ReplayVerdict::Stale;
    }

    /**
     * Whether one corpus operation completed. When it threw, the failure is
     * announced as a {@see CorpusFailed} — visible without being the
     * property's — and the caller drops the corpus for the rest of the run.
     *
     * @param list<PropertyListener> $listeners
     * @param 'remember'|'prune'|'rememberTargets' $operation
     * @param \Closure(): void $call
     */
    private function corpusCall(array $listeners, string $propertyId, string $operation, \Closure $call): bool
    {
        try {
            $call();
        } catch (\Throwable $failure) {
            $this->emit($listeners, new CorpusFailed($propertyId, $operation, $failure));

            return false;
        }

        return true;
    }

    /**
     * Greedy per-parameter descent through each parameter's shrink tree: try the
     * candidates of one parameter's current node, accept the first that still
     * fails (descending into that candidate's subtree), and keep iterating until
     * a full pass produces no improvement. Termination is guaranteed by the
     * {@see ArbitraryInterface} contract: every branch of a shrink tree is finite.
     *
     * In-body draws shrink through a replay tape walked like extra parameters:
     * each trial re-runs the body with the modified tape, and the draws that
     * trial actually used (the replayed prefix plus a freshly generated suffix,
     * when control flow changed) become the tape of the next round on
     * acceptance. Because an accepted candidate can regrow the tape with fresh
     * trees, the finite-tree argument no longer bounds the descent — with a
     * non-empty tape the accepted steps are additionally capped by
     * {@see self::MAX_DRAW_SHRINK_STEPS}.
     *
     * {@see ShrinkMode::Off} skips the descent entirely — no trial, no shrink
     * event, the counterexample exactly as generated. {@see ShrinkMode::Bounded}
     * stops on wall clock instead of on accepted steps, checked at the same
     * points as the step cap (before each parameter's and each tape position's
     * candidate search), and returns the best candidate reached so far.
     *
     * @param array<string, Shrinkable> $trees The failing arguments' shrink trees.
     * @param list<Shrinkable> $tape The failing run's recorded in-body draws.
     * @param array<string, mixed> $notes The failing run's {@see \Rasuvaeff\PropertyTesting\Gen::note()} values.
     * @param ?int $maxShrinks Cap on accepted shrink steps; null means no cap, 0 disables shrinking.
     * @param ?int $budgetMs Wall-clock budget of the whole descent; non-null exactly when $mode is
     *        {@see ShrinkMode::Bounded}.
     * @param list<PropertyListener> $listeners
     * @param ?\Throwable $failure What the original run failed with. A candidate is accepted only
     *        when it fails the same way — the same exception class, raised at the same place in
     *        the property's own file ({@see FailureIdentity}) — so the descent minimises the bug
     *        that was found rather than sliding into a different one (a smaller input that trips
     *        a `TypeError` in the body's setup is not a smaller counterexample of an assertion
     *        failure, and neither is one that trips the body's *other* assertion). Null, or a
     *        run that failed without an exception, accepts any failure.
     * @return Descent Where the descent stopped: the minimised trees and tape, the number of
     *         accepted steps, the failure of the last accepted candidate (null when nothing
     *         shrank), the total number of candidates tried (accepted and rejected), the notes of
     *         the last accepted run (the original's when nothing shrank), the errors that ended a
     *         node's enumeration early, and the descent itself as a replayable path (see
     *         {@see ShrinkPath}). Every exit carries the steps actually taken — a descent cut
     *         short by the cap or the budget is still replayable up to where it stopped.
     */
    private function shrink(
        string $propertyId,
        TrialExecutor $executor,
        array $trees,
        array $tape,
        array $notes,
        Random $random,
        ?int $maxShrinks,
        ShrinkMode $mode,
        ?int $budgetMs,
        array $listeners,
        ?\Throwable $failure = null,
    ): Descent {
        $descent = new Descent($trees, $tape, $notes);

        if ($mode === ShrinkMode::Off) {
            return $descent;
        }

        // Built once: it reads the original failure's throw site, and every
        // candidate is measured against that one identity rather than against
        // the last accepted failure, so a descent cannot drift a step at a time.
        $identity = FailureIdentity::of($propertyId, $failure, __FILE__);

        $deadlineNs = $budgetMs === null ? null : $this->clock->nanoseconds() + $budgetMs * 1_000_000;

        do {
            $improved = false;

            foreach (array_keys($descent->trees) as $name) {
                // Stop before accepting any further candidate once the cap is hit.
                // Checking here (before the per-parameter search) makes maxShrinks=0
                // return the original counterexample with zero accepted steps.
                if ($this->capReached($maxShrinks, $descent->tape, $descent->steps) || $this->budgetSpent($deadlineNs)) {
                    return $descent;
                }

                // Replace one parameter in place: array_replace keeps the
                // trees' key order, so the executor still receives each value
                // under the right parameter. Array union ([$name => ...] + $trees)
                // would move $name to the front and scramble non-leading parameters.
                $improved = $this->descendAt(
                    $propertyId,
                    $executor,
                    $descent,
                    $descent->trees[$name],
                    $name,
                    static fn(Shrinkable $candidate): array => [array_replace($descent->trees, [$name => $candidate]), $descent->tape],
                    $random,
                    $listeners,
                    $identity,
                ) || $improved;
            }

            // Walk the tape positions like extra parameters. The bound is re-read
            // every iteration (a while, NOT a hoisted-count for): an accepted
            // candidate truncates the tape when the body draws fewer values under
            // the smaller prefix.
            $position = 0;

            while ($position < count($descent->tape)) {
                if ($this->capReached($maxShrinks, $descent->tape, $descent->steps) || $this->budgetSpent($deadlineNs)) {
                    return $descent;
                }

                $improved = $this->descendAt(
                    $propertyId,
                    $executor,
                    $descent,
                    $descent->tape[$position],
                    'draw#' . ($position + 1),
                    static function (Shrinkable $candidate) use ($descent, $position): array {
                        // psalm 7.38+ infers the replacement as a keyed shape;
                        // the position is an existing tape offset, so the list
                        // annotation is the truth and older psalm agrees.
                        $tape = array_replace($descent->tape, [$position => $candidate]);

                        /** @var list<Shrinkable> $tape */
                        return [$descent->trees, $tape];
                    },
                    $random,
                    $listeners,
                    $identity,
                ) || $improved;

                ++$position;
            }
        } while ($improved);

        return $descent;
    }

    /**
     * One step of the descent at one node — a parameter or a recorded draw:
     * try its candidates in order and move the descent to the first one that
     * fails the same way. A candidate whose value equals the node's (possible
     * under a non-injective map) makes no progress and is skipped with its
     * subtree; it still counts toward the index, which is what a replayed path
     * indexes back into, so both sides count the same things.
     *
     * @param Shrinkable<mixed> $node
     * @param \Closure(Shrinkable): list{array<string, Shrinkable>, list<Shrinkable>} $place
     *        The trees and tape to run with the candidate in the node's place.
     * @param list<PropertyListener> $listeners
     * @return bool Whether a candidate was accepted.
     */
    private function descendAt(
        string $propertyId,
        TrialExecutor $executor,
        Descent $descent,
        Shrinkable $node,
        string $name,
        \Closure $place,
        Random $random,
        array $listeners,
        FailureIdentity $identity,
    ): bool {
        $index = -1;

        foreach ($this->candidates($node, $descent) as $candidate) {
            ++$index;

            if ($candidate->value === $node->value) {
                continue;
            }

            [$trialTrees, $trialTape] = $place($candidate);
            [$outcome, $recorded, $trialNotes] = $this->trial($executor, $trialTrees, $trialTape, $random);
            ++$descent->trials;

            $accepted = $this->failsTheSameWay($outcome, $identity);
            $this->emit($listeners, new ShrinkTried($propertyId, $name, $candidate->value, $accepted));

            if ($accepted) {
                $this->emit($listeners, new ShrinkAccepted($propertyId, $descent->steps + 1, $name, $node->value, $candidate->value));
                $descent->accept(['name' => $name, 'index' => $index], $trialTrees, $recorded, $trialNotes, $outcome->failure);

                return true;
            }
        }

        return false;
    }

    /**
     * Execute the minimised input up to $replays more times and report how
     * many ran and which one, if any, did not fail — a discard counts as not
     * failing too: an input that judged the property once and left its domain
     * the next time is nondeterministic all the same. Stops at the first
     * replay that passes; the rest would only cost time. Emits nothing: the
     * replays are a check on the verdict, not runs of the property.
     *
     * @param array<string, Shrinkable> $trees
     * @param list<Shrinkable> $tape
     * @param int $replays At least 0, as {@see PropertyConfig} guarantees.
     * @return array{0: int, 1: ?int} Replays performed, and the one-based index of the first that
     *         passed (null when every replay failed again).
     */
    private function replayCounterExample(TrialExecutor $executor, array $trees, array $tape, Random $random, int $replays): array
    {
        for ($replay = 1; $replay <= $replays; ++$replay) {
            [$outcome] = $this->trial($executor, $trees, $tape, $random);

            if (!$outcome->isFailed()) {
                return [$replay, $replay];
            }
        }

        return [max(0, $replays), null];
    }

    /**
     * Whether a shrink trial counts as a smaller counterexample: it failed, and
     * with the same failure the original run had — the same exception class,
     * raised at the same place in the property's own file. What "the same
     * place" means, and when it is unknowable, is {@see FailureIdentity}.
     */
    private function failsTheSameWay(TrialOutcome $outcome, FailureIdentity $identity): bool
    {
        return $outcome->isFailed() && $identity->matches($outcome->failure);
    }

    /**
     * Follows a recorded descent instead of searching for one: each step names
     * a node and the candidate of it that was accepted, so the body runs once
     * per step rather than once per candidate a search would have to try.
     *
     * Every step is executed rather than merely applied, and that is the point
     * of the design: a path indexes into shrink candidates, so a generator that
     * changed turns a stale step into a *different* input that may still fail.
     * Re-running each step converts that from a silently wrong counterexample
     * into a {@see PathViolationException} naming the step that broke.
     *
     * What it does not save is the random phase — reaching the failing run
     * means executing the runs before it, because bodies consume randomness
     * through {@see \Rasuvaeff\PropertyTesting\Gen::draw()} and discards depend
     * on the body. The saving is the descent.
     *
     * One failure it does not accept is {@see GenerationExhaustedException}: see the step
     * guard below. The cost is that a property whose recorded failure *was* a
     * generator exhaustion has an unreplayable path — accepted deliberately,
     * because such a property never judged an input in the first place, and a
     * loud "path is stale" beats a counterexample attributed to the wrong
     * cause.
     *
     * A replayed step is accepted on any other falsification, where {@see shrink()}
     * demands the same failure identity ({@see failsTheSameWay()}). The search
     * needs that identity to keep from drifting onto a second, unrelated bug
     * while it descends; a replay follows a path someone already recorded, and
     * the step it names either still falsifies or the path is reported broken.
     * Requiring the identity here would instead turn a body whose exception
     * type legitimately varies into an unreplayable path.
     *
     * {@see self::MAX_DRAW_SHRINK_STEPS} deliberately does not apply here. That
     * cap exists because an accepted candidate can regrow the tape with fresh
     * trees, so a search has no finite bound of its own; a path is finite by
     * construction, and truncating a replay at the cap would return a
     * counterexample the path does not describe — the silent wrong answer this
     * whole design is built to avoid.
     *
     * @param array<string, Shrinkable> $trees The failing arguments' shrink trees.
     * @param list<Shrinkable> $tape The failing run's recorded in-body draws.
     * @param array<string, mixed> $notes The failing run's {@see \Rasuvaeff\PropertyTesting\Gen::note()} values.
     * @param list<PropertyListener> $listeners
     * @return Descent|PathViolationException What {@see shrink()} returns, or the reason the path
     *         could not be followed.
     */
    private function replayPath(
        string $propertyId,
        TrialExecutor $executor,
        array $trees,
        array $tape,
        array $notes,
        Random $random,
        string $path,
        array $listeners,
    ): Descent|PathViolationException {
        $descent = new Descent($trees, $tape, $notes);

        foreach (ShrinkPath::parse($path) as $step) {
            $name = $step['name'];
            $number = ShrinkPath::drawNumber($name);
            $position = $number === null ? null : $number - 1;
            $node = $position === null ? ($descent->trees[$name] ?? null) : ($descent->tape[$position] ?? null);

            if (!$node instanceof Shrinkable) {
                return $this->pathBroken($path, $descent->steps, $step, 'names something this run does not have');
            }

            $candidate = $this->candidateAt($node, $step['index'], $descent);

            if (!$candidate instanceof Shrinkable) {
                return $this->pathBroken($path, $descent->steps, $step, 'has no such candidate any more');
            }

            // A candidate that no longer differs from the value it replaces
            // would re-run the identical input, still fail, and report a path
            // that "applied" without minimising anything.
            if ($candidate->value === $node->value) {
                return $this->pathBroken($path, $descent->steps, $step, 'no longer changes the value');
            }

            $trial = $position === null ? array_replace($descent->trees, [$name => $candidate]) : $descent->trees;
            $trialTape = $position === null ? $descent->tape : array_replace($descent->tape, [$position => $candidate]);
            // psalm 7.38+ infers the replacement as a keyed shape; the
            // position is an existing tape offset, so the list annotation is
            // the truth and older psalm agrees.
            /** @var list<Shrinkable> $trialTape */
            [$outcome, $recorded, $trialNotes] = $this->trial($executor, $trial, $trialTape, $random);
            ++$descent->trials;

            if ($outcome->isFailed() && $outcome->failure instanceof GenerationExhaustedException) {
                // A draw past the end of the tape regenerates through the live
                // generator, and an exhaustible one (filter, uniqueArrayOf,
                // commands with a minimum) can fail to produce a value at all.
                // That is the engine giving up, not the body falsifying: accepted
                // as a step it would report the recorded bug as a generator
                // exhaustion. The search rejects it through failsTheSameWay();
                // a replay has no original class to compare against, so it names
                // the mismatch instead.
                $this->emit($listeners, new ShrinkTried($propertyId, $name, $candidate->value, accepted: false));

                return $this->pathBroken($path, $descent->steps, $step, 'exhausted a generator instead of falsifying the property');
            }

            $accepted = $outcome->isFailed();
            $this->emit($listeners, new ShrinkTried($propertyId, $name, $candidate->value, $accepted));

            if (!$accepted) {
                return $this->pathBroken($path, $descent->steps, $step, 'no longer falsifies the property');
            }

            $this->emit($listeners, new ShrinkAccepted($propertyId, $descent->steps + 1, $name, $node->value, $candidate->value));
            $descent->accept($step, $trial, $recorded, $trialNotes, $outcome->failure);
        }

        return $descent;
    }

    /**
     * @param array{name: string, index: int<0, max>} $step
     * @param int $followed Steps followed before this one, so the reported position is one-based.
     */
    private function pathBroken(string $path, int $followed, array $step, string $reason): PathViolationException
    {
        return new PathViolationException(
            path: $path,
            step: $followed + 1,
            segment: ShrinkPath::format([$step]),
            reason: $reason,
        );
    }

    /**
     * The candidate at a recorded index, counted over every candidate the
     * enumeration yields — the same counting {@see shrink()} records — or null
     * when the enumeration is now shorter than the path expects.
     *
     * @param Shrinkable<mixed> $node
     * @return ?Shrinkable<mixed>
     */
    private function candidateAt(Shrinkable $node, int $index, Descent $descent): ?Shrinkable
    {
        $position = 0;

        foreach ($this->candidates($node, $descent) as $candidate) {
            if ($position === $index) {
                return $candidate;
            }

            ++$position;
        }

        return null;
    }

    /**
     * The shrink candidates of a node, ending where their enumeration throws.
     *
     * Candidates are built lazily, so building one can fail: a `Gen::map()`
     * transformation that refuses the smaller value with an `Error`, a
     * dependent generator that cannot produce anything under the smaller
     * source, a user-written {@see Shrinkable} tree with a bug in it. An
     * exception escaping the descent would discard the counterexample the
     * random phase already found — the one outcome shrinking must never
     * produce. The enumeration that threw cannot be resumed, so it is treated
     * as exhausted: the candidates yielded before the throw count, the
     * descent continues with the next node, and a replayed path indexing past
     * that point reports the candidate as missing rather than re-throwing.
     * What threw is kept on the descent and reaches the counterexample as
     * {@see \Rasuvaeff\PropertyTesting\CounterExample::$shrinkErrors}: a bug in a
     * user-written tree must not look like "it did not shrink".
     *
     * @param Shrinkable<mixed> $node
     * @return \Generator<int, Shrinkable<mixed>>
     */
    private function candidates(Shrinkable $node, Descent $descent): \Generator
    {
        try {
            foreach ($node->shrinks() as $candidate) {
                yield $candidate;
            }
        } catch (\Throwable $error) {
            $descent->recordError($error);
        }
    }

    /**
     * One shrink trial: run the body with the candidate arguments while the
     * draw context replays $tape, and report the outcome together with the
     * draws the body actually used. Shrink trials are not timed — the per-run
     * deadline judges generated inputs, not the descent.
     *
     * @param array<string, Shrinkable> $trees
     * @param list<Shrinkable> $tape
     * @return array{0: TrialOutcome, 1: list<Shrinkable>, 2: array<string, mixed>}
     *         The outcome, the draws the body used, and the notes it attached.
     */
    private function trial(TrialExecutor $executor, array $trees, array $tape, Random $random): array
    {
        DrawContext::arm($random, $tape);
        $outcome = $executor->execute($this->values($trees));
        $notes = DrawContext::notes();

        return [$outcome, DrawContext::disarm(), $notes];
    }

    /**
     * Whether shrinking must stop before accepting another candidate. The cap
     * is re-derived from the CURRENT tape: a body that drew nothing on the
     * original run can still start drawing once a shrunk parameter changes its
     * control flow, and from that point the draw cap must engage.
     *
     * @param list<Shrinkable> $tape
     */
    private function capReached(?int $maxShrinks, array $tape, int $steps): bool
    {
        $cap = $maxShrinks ?? ($tape === [] ? null : self::MAX_DRAW_SHRINK_STEPS);

        return $cap !== null && $steps >= $cap;
    }

    /**
     * True once a bounded descent has run out of wall clock. A null deadline
     * (every mode but {@see ShrinkMode::Bounded}) never expires.
     */
    private function budgetSpent(?int $deadlineNs): bool
    {
        return $deadlineNs !== null && $this->clock->nanoseconds() >= $deadlineNs;
    }

    /**
     * Render in-body draws as pseudo-arguments (`draw#1`, `draw#2`, ...) for
     * counterexample reporting. `#` cannot occur in a PHP parameter name, so
     * the keys never collide with real parameters.
     *
     * @param list<Shrinkable> $draws
     * @return array<string, mixed>
     */
    private function drawArguments(array $draws): array
    {
        return array_combine(
            array_map(static fn(int $index): string => 'draw#' . ($index + 1), array_keys($draws)),
            array_map(static fn(Shrinkable $draw): mixed => $draw->value, $draws),
        );
    }

    /**
     * @template TValue
     *
     * @param list<string> $parameterNames
     * @param list<TValue> $arguments
     * @return array<string, TValue>
     */
    private function named(array $parameterNames, array $arguments): array
    {
        return array_combine($parameterNames, $arguments);
    }
}
