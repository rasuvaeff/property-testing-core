<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\DeadlineExceededException;
use Rasuvaeff\PropertyTesting\Event\ExampleFinished;
use Rasuvaeff\PropertyTesting\Event\ExampleStarted;
use Rasuvaeff\PropertyTesting\ExampleViolationException;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\RegressionViolationException;
use Rasuvaeff\PropertyTesting\Runner\Clock;
use Rasuvaeff\PropertyTesting\Runner\DeadlineExceeded;
use Rasuvaeff\PropertyTesting\Runner\ExampleFailed;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyResult;
use Rasuvaeff\PropertyTesting\Runner\RegressionFailed;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;

/**
 * Runs the inputs somebody already knows: the examples a property pins and the
 * recorded values of an earlier failure. Neither is shrunk.
 *
 * @internal
 */
final readonly class FixedInputs
{
    public function __construct(
        private Clock $clock,
    ) {}

    /**
     * Runs the fixed examples (if any) before the random inputs, short-circuiting
     * on the first failure — a pinned example is already minimal, so it is not
     * shrunk. Returns the failing result, or — when all pass — how many of
     * them the body discarded with {@see \Rasuvaeff\PropertyTesting\Assume::that()}:
     * such an example passes, but checked nothing, and the statistics say so.
     */
    public function examples(
        PropertyDefinition $property,
        TrialExecutor $executor,
        int $seed,
        Listeners $listeners,
    ): PropertyResult|int {
        $timeoutMs = $property->config->timeoutMs;
        $index = 0;
        $discarded = 0;
        // Examples may call Gen::draw(); their draws come from a dedicated
        // deterministic stream so the random phase's sequence is untouched.
        $random = new Random($seed, $property->config->edgeCases);

        foreach ($property->examples as $arguments) {
            $listeners->emit(new ExampleStarted($property->id, $index, $arguments));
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

            $listeners->emit(new ExampleFinished($property->id, $index, $arguments, $exampleFailed ? $outcome->failure : $deadlineFailure));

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
     * Mirrors {@see examples()}'s lifecycle discipline: the input is not
     * shrunk (it is already minimal) and the per-run deadline applies.
     *
     * @param array<string, mixed> $arguments The recorded input, keyed by parameter name.
     * @param int $seed Seed of the run that recorded it.
     */
    public function regression(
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
