<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Runner;

use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayed;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayInconclusive;
use Rasuvaeff\PropertyTesting\Event\PropertyFinished;
use Rasuvaeff\PropertyTesting\Event\PropertyNotExercised;
use Rasuvaeff\PropertyTesting\Event\PropertyStarted;
use Rasuvaeff\PropertyTesting\Internal\CorpusSession;
use Rasuvaeff\PropertyTesting\Internal\DrawContext;
use Rasuvaeff\PropertyTesting\Internal\ExhaustiveWalk;
use Rasuvaeff\PropertyTesting\Internal\FixedInputs;
use Rasuvaeff\PropertyTesting\Internal\Listeners;
use Rasuvaeff\PropertyTesting\Internal\PhaseCounters;
use Rasuvaeff\PropertyTesting\Internal\RandomPhase;
use Rasuvaeff\PropertyTesting\Internal\ReplayVerdict;
use Rasuvaeff\PropertyTesting\PropertyListener;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Target;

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
    private FixedInputs $fixedInputs;

    private RandomPhase $randomPhase;

    public function __construct(?Clock $clock = null)
    {
        $clock ??= new MonotonicClock();
        $this->fixedInputs = new FixedInputs($clock);
        $this->randomPhase = new RandomPhase($clock);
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
        $listeners = new Listeners(array_values(is_array($listeners) ? $listeners : iterator_to_array($listeners, preserve_keys: false)));

        $config = $property->config;
        $session = new CorpusSession($corpus, $listeners, $property->id, $property->parameterNames);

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
            ? ExhaustiveWalk::decide($property, $config->exhaustiveBudget)
            : [null, null];

        $listeners->emit(new PropertyStarted($property->id, $seed, $runs));

        $discardedExamples = 0;
        $replayedCorpus = false;

        if ($config->runs(Phase::Examples)) {
            $examples = $this->fixedInputs->examples($property, $executor, $seed, $listeners);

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
        if ($property->replayRegressions && $config->runs(Phase::Corpus)) {
            foreach ($session->recall() as $entry) {
                $replayedCorpus = true;

                if ($entry->isValues()) {
                    $listeners->emit(new CorpusReplayed($property->id, isValues: true, arguments: $entry->arguments, seed: $entry->seed));
                    $replay = $this->fixedInputs->regression($property, $executor, $entry->arguments, $entry->seed);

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
                    $listeners->emit(new CorpusReplayed($property->id, isValues: false, arguments: [], seed: $entry->seed));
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
                    $replay = $this->randomPhase->run($property, $executor, new Random($entry->seed, $entry->edgeCases), $entry->seed, $replayRuns, $this->maxDiscards($config->maxDiscards, $replayRuns), $this->maxSkips($config->maxDiscards, $replayRuns), $listeners, null, new PhaseCounters($domainSize, $exhaustiveDeclined, $discardedExamples));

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
                        $listeners->emit(new CorpusReplayInconclusive($property->id, $entry->seed, $replay));

                        continue;
                    }
                }

                $session->prune($entry);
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
                $listeners->emit(new PropertyNotExercised($property->id, PropertyNotExercised::REASON_NO_EXAMPLES));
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

        $result = $this->randomPhase->run($property, $executor, new Random($seed, $config->edgeCases), $seed, $runs, $maxDiscards, $maxSkips, $listeners, $config->path, new PhaseCounters($domainSize, $exhaustiveDeclined, $discardedExamples), $session);

        if ($result instanceof Falsified) {
            $session->remember($result->counterExample());
        }

        return $this->finish($listeners, $property->id, $result, $this->assessedCoverage($result));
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
     * Emits {@see PropertyFinished} and passes the result through — the single
     * exit point for every outcome that got past configuration.
     */
    private function finish(
        Listeners $listeners,
        string $propertyId,
        PropertyResult $result,
        bool $coverageAssessed,
    ): PropertyResult {
        // The target directions live for the property, like the coverage
        // requirements: drained here so nothing leaks into the next run().
        Target::flushDirections();

        $statistics = RunStatistics::of($result);

        $listeners->emit(new PropertyFinished(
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
}
