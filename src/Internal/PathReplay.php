<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Event\ShrinkAccepted;
use Rasuvaeff\PropertyTesting\Event\ShrinkTried;
use Rasuvaeff\PropertyTesting\GenerationExhaustedException;
use Rasuvaeff\PropertyTesting\PathViolationException;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * Follows a descent someone recorded instead of searching for one.
 *
 * @internal
 */
final readonly class PathReplay
{
    public function __construct(
        private ShrinkTrials $trials,
        private Listeners $listeners,
        private string $propertyId,
    ) {}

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
     * A replayed step is accepted on any other falsification, where {@see Shrinker::shrink()}
     * demands the same failure identity ({@see FailureIdentity}). The search
     * needs that identity to keep from drifting onto a second, unrelated bug
     * while it descends; a replay follows a path someone already recorded, and
     * the step it names either still falsifies or the path is reported broken.
     * Requiring the identity here would instead turn a body whose exception
     * type legitimately varies into an unreplayable path.
     *
     * The cap of {@see Shrinker} on steps with in-body draws deliberately does not apply here. That
     * cap exists because an accepted candidate can regrow the tape with fresh
     * trees, so a search has no finite bound of its own; a path is finite by
     * construction, and truncating a replay at the cap would return a
     * counterexample the path does not describe — the silent wrong answer this
     * whole design is built to avoid.
     *
     * @param array<string, Shrinkable> $trees The failing arguments' shrink trees.
     * @param list<Shrinkable> $tape The failing run's recorded in-body draws.
     * @param array<string, mixed> $notes The failing run's {@see \Rasuvaeff\PropertyTesting\Gen::note()} values.
     * @return Descent|PathViolationException What {@see Shrinker::shrink()} returns, or the reason the path
     *         could not be followed.
     */
    public function follow(
        array $trees,
        array $tape,
        array $notes,
        string $path,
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
            [$outcome, $recorded, $trialNotes] = $this->trials->run($trial, $trialTape);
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
                $this->listeners->emit(new ShrinkTried($this->propertyId, $name, $candidate->value, accepted: false));

                return $this->pathBroken($path, $descent->steps, $step, 'exhausted a generator instead of falsifying the property');
            }

            $accepted = $outcome->isFailed();
            $this->listeners->emit(new ShrinkTried($this->propertyId, $name, $candidate->value, $accepted));

            if (!$accepted) {
                return $this->pathBroken($path, $descent->steps, $step, 'no longer falsifies the property');
            }

            $this->listeners->emit(new ShrinkAccepted($this->propertyId, $descent->steps + 1, $name, $node->value, $candidate->value));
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
     * enumeration yields — the same counting {@see Shrinker::shrink()} records — or null
     * when the enumeration is now shorter than the path expects.
     *
     * @param Shrinkable<mixed> $node
     * @return ?Shrinkable<mixed>
     */
    private function candidateAt(Shrinkable $node, int $index, Descent $descent): ?Shrinkable
    {
        $position = 0;

        foreach ($this->trials->candidates($node, $descent) as $candidate) {
            if ($position === $index) {
                return $candidate;
            }

            ++$position;
        }

        return null;
    }
}
