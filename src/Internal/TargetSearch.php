<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Classify;
use Rasuvaeff\PropertyTesting\GenerationExhaustedException;
use Rasuvaeff\PropertyTesting\Runner\GenerationFailed;
use Rasuvaeff\PropertyTesting\Runner\PropertyResult;
use Rasuvaeff\PropertyTesting\Runner\SearchCorpus;
use Rasuvaeff\PropertyTesting\Runner\SearchReport;
use Rasuvaeff\PropertyTesting\Runner\TargetOutcome;
use Rasuvaeff\PropertyTesting\Target;

/**
 * The opt-in search for inputs with a better {@see Target} score.
 *
 * @internal
 */
final readonly class TargetSearch
{
    public function __construct(
        private CheckLoop $checks,
    ) {}

    /**
     * Hill climbing over the pool: for as many runs as configured, take one
     * of the best inputs of a label (better ones more often), regenerate one
     * parameter, keep the rest, and let {@see CheckLoop::attempt()} judge it — a better
     * score joins the pool, a failure ends the phase like any other. Labels
     * take turns. A {@see SearchCorpus} seeds the pool before the climb and
     * receives it after, so the next run resumes from here.
     *
     * @return PropertyResult|SearchReport The result that ended the search, or its report.
     */
    public function run(PhaseContext $phase, ?CorpusSession $session): PropertyResult|SearchReport
    {
        $property = $phase->property;
        $random = $phase->random;
        $pool = $phase->pool;
        $corpus = $session?->recallTargets($pool);
        $evaluations = 0;
        $parameters = $property->parameterNames;

        // A property without parameters (only in-body draws) has nothing to
        // mutate: the search evaluates nothing and reports so.
        for ($run = 0; $parameters !== [] && $run < $property->config->searchRuns; ++$run) {
            $labels = $pool->labels();

            if ($labels === []) {
                break;
            }

            $overrun = $this->checks->budgetExceeded($phase);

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
                throw $this->checks->generationError($phase, $error);
            }

            ++$evaluations;
            $verdict = $this->checks->attempt($phase, $trees);

            if ($verdict instanceof PropertyResult) {
                return $verdict;
            }
        }

        if ($session instanceof CorpusSession && $corpus instanceof SearchCorpus) {
            $session->rememberTargets($corpus, $pool);
        }

        $targets = [];

        foreach (Target::directions() as $label => $direction) {
            $label = (string) $label;
            $targets[$label] = new TargetOutcome($label, $direction, $pool->best($label), $pool->improvements($label), $pool->recalledCount($label));
        }

        return new SearchReport($evaluations, $targets);
    }
}
