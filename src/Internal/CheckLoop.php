<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\DeadlineExceededException;
use Rasuvaeff\PropertyTesting\Event\PropertyFinished;
use Rasuvaeff\PropertyTesting\Event\RunDiscarded;
use Rasuvaeff\PropertyTesting\Event\RunFailed;
use Rasuvaeff\PropertyTesting\Event\RunPassed;
use Rasuvaeff\PropertyTesting\Event\RunStarted;
use Rasuvaeff\PropertyTesting\Event\TargetImproved;
use Rasuvaeff\PropertyTesting\GaveUpException;
use Rasuvaeff\PropertyTesting\GenerationErrorException;
use Rasuvaeff\PropertyTesting\PathViolationException;
use Rasuvaeff\PropertyTesting\PropertyViolationException;
use Rasuvaeff\PropertyTesting\Runner\Clock;
use Rasuvaeff\PropertyTesting\Runner\DeadlineExceeded;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\GaveUp;
use Rasuvaeff\PropertyTesting\Runner\PathFailed;
use Rasuvaeff\PropertyTesting\Runner\PropertyResult;
use Rasuvaeff\PropertyTesting\Runner\TimeBudgetExceeded;
use Rasuvaeff\PropertyTesting\Shrinkable;
use Rasuvaeff\PropertyTesting\Target;
use Rasuvaeff\PropertyTesting\TimeBudgetExceededException;

/**
 * What every generated input goes through, whichever phase drew it: the
 * wall-clock budget before it, the body, the accounting after it, and the exits
 * that end the phase.
 *
 * @internal
 */
final readonly class CheckLoop
{
    public function __construct(
        private Clock $clock,
    ) {}

    /**
     * One input through the body: executed, classified, and either accounted
     * for (null) or turned into the result that ends the phase — a
     * falsification with its descent, an exhausted discard budget, an overlong
     * run. A passing run's target scores go to the pool, and a new best is
     * announced.
     *
     * @param array<string, Shrinkable> $trees
     */
    public function attempt(PhaseContext $phase, array $trees): ?PropertyResult
    {
        $property = $phase->property;
        $executor = $phase->executor;
        $random = $phase->random;
        $counters = $phase->counters;
        $listeners = $phase->listeners;
        $path = $phase->path;
        $maxDiscards = $phase->maxDiscards;
        $maxSkips = $phase->maxSkips;
        $timeoutMs = $property->config->timeoutMs;

        ++$counters->attempts;
        Classify::beginRun();
        Target::beginRun();

        $arguments = DrawnInput::values($trees);

        $listeners->emit(new RunStarted($property->id, $counters->attempts, $arguments));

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
            $listeners->emit(new RunDiscarded($property->id, $counters->attempts, $arguments, DrawnInput::drawArguments($draws), $outcome->isSkipped()));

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
            $listeners->emit(new RunFailed($property->id, $counters->attempts, $arguments, DrawnInput::drawArguments($draws), $outcome->failure, $runElapsedNs));
            $trials = new ShrinkTrials($executor, $random);
            $descent = $path === null
                ? (new Shrinker($trials, $this->clock, $listeners, $property->id))->shrink($trees, $draws, $notes, $property->config, $outcome->failure)
                : (new PathReplay($trials, $listeners, $property->id))->follow($trees, $draws, $notes, $path);

            if ($descent instanceof PathViolationException) {
                Classify::flushRequirements();

                return new PathFailed($descent);
            }

            // Re-execute the minimised input a few times: a replay that
            // passes says the failure is nondeterminism in the body or
            // the code under test, not a counterexample — reported as
            // such rather than left to oscillate between corpus replays.
            [$replays, $passedOnReplay] = $trials->repeat($descent->trees, $descent->tape, $property->config->flakyReplays);

            // Drain the coverage requirements like every other exit path —
            // after the replays, which arm them again: the 2.8 interceptor
            // left them armed here and relied on the next property's
            // defensive flush, which a standalone runner caller does not
            // get between run() calls.
            Classify::flushRequirements();

            return new Falsified(new PropertyViolationException(new CounterExample(
                seed: $phase->seed,
                runsBeforeFailure: $counters->checks,
                originalArguments: array_merge($arguments, DrawnInput::drawArguments($draws)),
                shrunkArguments: array_merge(DrawnInput::values($descent->trees), DrawnInput::drawArguments($descent->tape)),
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
                arguments: array_merge($arguments, DrawnInput::drawArguments($draws)),
                elapsedMs: (float) $runElapsedNs / 1e6,
                timeoutMs: $timeoutMs,
            ));
        }

        $listeners->emit(new RunPassed($property->id, $counters->attempts, $arguments, DrawnInput::drawArguments($draws), $labels, $runElapsedNs));
        $counters->passed($labels, $tabulated);

        foreach ($scores as $label => $score) {
            // A numeric label comes back from the array as an int.
            $label = (string) $label;
            $direction = Target::directions()[$label];
            $previous = $phase->pool->best($label);

            if ($phase->pool->offer($label, $direction, $score, $trees)) {
                $listeners->emit(new TargetImproved($property->id, $label, $direction, $score, $previous, $arguments));
            }
        }

        return null;
    }

    /**
     * The phase's wall-clock cap, checked before every attempt: once it runs
     * out, completing the remaining checks would only overrun further, so the
     * property fails instead of silently checking less.
     */
    public function budgetExceeded(PhaseContext $phase): ?PropertyResult
    {
        $property = $phase->property;
        $budgetMs = $property->config->budgetMs;

        if ($budgetMs === null) {
            return null;
        }

        $phaseElapsedNs = $this->clock->nanoseconds() - $phase->startedAt;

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
                successfulRuns: $phase->counters->checks,
                requiredRuns: $phase->runs,
            ),
            statistics: $phase->counters->statistics($requirements),
        );
    }

    /**
     * A generator that threw is a bug in the generator, not an outcome of the
     * property: the body never ran, there is nothing to shrink. The run ends
     * with an exception that names the seed and the attempt, so the failure
     * stays reproducible; the per-run statics are drained first, as on every
     * other exit.
     */
    public function generationError(PhaseContext $phase, \Throwable $error): GenerationErrorException
    {
        Classify::flushRequirements();
        Target::flushDirections();

        $exception = new GenerationErrorException(
            propertyName: $phase->property->name,
            seed: $phase->seed,
            attempt: $phase->counters->attempts + 1,
            previous: $error,
        );

        // The run ends here as surely as through finish(): listeners hear it,
        // with the exception as the failure and no counters to report.
        $phase->listeners->emit(new PropertyFinished($phase->property->id, $exception));

        return $exception;
    }
}
