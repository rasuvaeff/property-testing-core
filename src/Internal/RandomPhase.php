<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\CoverageViolationException;
use Rasuvaeff\PropertyTesting\GenerationExhaustedException;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Runner\Clock;
use Rasuvaeff\PropertyTesting\Runner\CoverageFailed;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\GenerationFailed;
use Rasuvaeff\PropertyTesting\Runner\Passed;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyResult;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;
use Rasuvaeff\PropertyTesting\Shrinkable;
use Rasuvaeff\PropertyTesting\Target;

/**
 * Generated inputs, from the first draw to the verdict: sampled or walked,
 * checked one by one, searched for better targets when asked, and judged
 * against the coverage the body demanded.
 *
 * @internal
 */
final readonly class RandomPhase
{
    private CheckLoop $checks;

    private TargetSearch $search;

    public function __construct(
        private Clock $clock,
    ) {
        $this->checks = new CheckLoop($clock);
        $this->search = new TargetSearch($this->checks);
    }

    /**
     * The random-input phase: generate until the required number of successful
     * checks has completed, shrink the first falsifying run into a
     * {@see Falsified} result, otherwise assess the {@see Classify::cover()}
     * requirements. Runs once per seed, so the regression-replay phase can
     * re-run it with a recorded seed.
     *
     * @param ?string $path The descent to follow instead of searching for one; null searches.
     *        Passed in rather than read off the config because a corpus seed replay is a
     *        different run from the one the path was recorded on.
     */
    public function run(
        PropertyDefinition $property,
        TrialExecutor $executor,
        Random $random,
        int $seed,
        int $runs,
        int $maxDiscards,
        int $maxSkips,
        Listeners $listeners,
        ?string $path,
        PhaseCounters $counters,
        ?CorpusSession $session = null,
    ): PropertyResult {
        $pool = new SearchPool();

        // The implicit discard cap is a sampling allowance — ten per run — and
        // a finite walk is not sampling: a legitimately discarded input is
        // skipped, not redrawn, so the walk goes to the end of its domain. An
        // explicit maxDiscards is the caller's dial and still applies.
        if ($counters->domainSize !== null && $property->config->maxDiscards === null) {
            $maxDiscards = PHP_INT_MAX;
        }

        $phase = new PhaseContext($property, $executor, $random, $seed, $counters, $pool, $listeners, $path, $runs, $maxDiscards, $maxSkips, $this->clock->nanoseconds());

        // An enumerated domain is walked to its end regardless of $runs — a
        // discarded input is skipped, not resampled — and the walk is the
        // same for every seed; the seed still drives the in-body draws.
        $enumeration = $counters->domainSize === null ? null : ExhaustiveWalk::over($property);

        while ($enumeration instanceof \Generator ? $enumeration->valid() : $counters->checks < $runs) {
            $overrun = $this->checks->budgetExceeded($phase);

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
                throw $this->checks->generationError($phase, $error);
            }

            $verdict = $this->checks->attempt($phase, $trees);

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
            $verdict = $this->search->run($phase, $session);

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
}
