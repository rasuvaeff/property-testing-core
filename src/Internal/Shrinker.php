<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Event\ShrinkAccepted;
use Rasuvaeff\PropertyTesting\Event\ShrinkTried;
use Rasuvaeff\PropertyTesting\Runner\Clock;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Runner\ShrinkMode;
use Rasuvaeff\PropertyTesting\Runner\TrialOutcome;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * Searches for the smallest input that still fails the way the original one
 * did.
 *
 * @internal
 */
final readonly class Shrinker
{
    /**
     * Cap on accepted shrink steps once in-body draws are on the tape. An
     * accepted candidate can change the body's control flow and regrow the
     * tape with fresh trees, so tree depth alone no longer bounds the descent;
     * the cap guarantees termination. An explicit
     * {@see PropertyConfig::$maxShrinks} still wins.
     */
    private const MAX_DRAW_SHRINK_STEPS = 1000;

    public function __construct(
        private ShrinkTrials $trials,
        private Clock $clock,
        private Listeners $listeners,
        private string $propertyId,
    ) {}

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
    public function shrink(
        array $trees,
        array $tape,
        array $notes,
        PropertyConfig $config,
        ?\Throwable $failure,
    ): Descent {
        $descent = new Descent($trees, $tape, $notes);

        if ($config->shrink === ShrinkMode::Off) {
            return $descent;
        }

        // Built once: it reads the original failure's throw site, and every
        // candidate is measured against that one identity rather than against
        // the last accepted failure, so a descent cannot drift a step at a time.
        $identity = FailureIdentity::of($this->propertyId, $failure, self::engineFile());

        $budgetMs = $config->shrink === ShrinkMode::Bounded ? $config->shrinkBudgetMs : null;
        $deadlineNs = $budgetMs === null ? null : $this->clock->nanoseconds() + $budgetMs * 1_000_000;

        do {
            $improved = false;

            foreach (array_keys($descent->trees) as $name) {
                // Stop before accepting any further candidate once the cap is hit.
                // Checking here (before the per-parameter search) makes maxShrinks=0
                // return the original counterexample with zero accepted steps.
                if ($this->capReached($config->maxShrinks, $descent->tape, $descent->steps) || $this->budgetSpent($deadlineNs)) {
                    return $descent;
                }

                // Replace one parameter in place: array_replace keeps the
                // trees' key order, so the executor still receives each value
                // under the right parameter. Array union ([$name => ...] + $trees)
                // would move $name to the front and scramble non-leading parameters.
                $improved = $this->descendAt(
                    $descent,
                    $descent->trees[$name],
                    $name,
                    static fn(Shrinkable $candidate): array => [array_replace($descent->trees, [$name => $candidate]), $descent->tape],
                    $identity,
                ) || $improved;
            }

            // Walk the tape positions like extra parameters. The bound is re-read
            // every iteration (a while, NOT a hoisted-count for): an accepted
            // candidate truncates the tape when the body draws fewer values under
            // the smaller prefix.
            $position = 0;

            while ($position < count($descent->tape)) {
                if ($this->capReached($config->maxShrinks, $descent->tape, $descent->steps) || $this->budgetSpent($deadlineNs)) {
                    return $descent;
                }

                $improved = $this->descendAt(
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
     * @return bool Whether a candidate was accepted.
     */
    private function descendAt(
        Descent $descent,
        Shrinkable $node,
        string $name,
        \Closure $place,
        FailureIdentity $identity,
    ): bool {
        $index = -1;

        foreach ($this->trials->candidates($node, $descent) as $candidate) {
            ++$index;

            if ($candidate->value === $node->value) {
                continue;
            }

            [$trialTrees, $trialTape] = $place($candidate);
            [$outcome, $recorded, $trialNotes] = $this->trials->run($trialTrees, $trialTape);
            ++$descent->trials;

            $accepted = $this->failsTheSameWay($outcome, $identity);
            $this->listeners->emit(new ShrinkTried($this->propertyId, $name, $candidate->value, $accepted));

            if ($accepted) {
                $this->listeners->emit(new ShrinkAccepted($this->propertyId, $descent->steps + 1, $name, $node->value, $candidate->value));
                $descent->accept(['name' => $name, 'index' => $index], $trialTrees, $recorded, $trialNotes, $outcome->failure);

                return true;
            }
        }

        return false;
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
     * The file that bounds the engine for {@see FailureIdentity}: the entry
     * point's own, not this one. The original failure is raised below the check
     * loop and a candidate's below this class, and the entry point is the frame
     * both stacks share.
     */
    private static function engineFile(): string
    {
        return (string) (new \ReflectionClass(PropertyRunner::class))->getFileName();
    }
}
