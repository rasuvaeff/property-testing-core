<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Runner\TrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\TrialOutcome;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * What a searched descent ({@see Shrinker}) and a followed one
 * ({@see PathReplay}) do alike: enumerate the candidates of a node and run the
 * body on one of them.
 *
 * @internal
 */
final readonly class ShrinkTrials
{
    public function __construct(
        private TrialExecutor $executor,
        private Random $random,
    ) {}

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
    public function run(array $trees, array $tape): array
    {
        DrawContext::arm($this->random, $tape);
        $outcome = $this->executor->execute(DrawnInput::values($trees));
        $notes = DrawContext::notes();

        return [$outcome, DrawContext::disarm(), $notes];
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
    public function candidates(Shrinkable $node, Descent $descent): \Generator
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
     * Execute the minimised input up to $replays more times and report how
     * many ran and which one, if any, did not fail — a discard counts as not
     * failing too: an input that judged the property once and left its domain
     * the next time is nondeterministic all the same. Stops at the first
     * replay that passes; the rest would only cost time. Emits nothing: the
     * replays are a check on the verdict, not runs of the property.
     *
     * @param array<string, Shrinkable> $trees
     * @param list<Shrinkable> $tape
     * @param int $replays At least 0, as {@see \Rasuvaeff\PropertyTesting\Runner\PropertyConfig} guarantees.
     * @return array{0: int, 1: ?int} Replays performed, and the one-based index of the first that
     *         passed (null when every replay failed again).
     */
    public function repeat(array $trees, array $tape, int $replays): array
    {
        for ($replay = 1; $replay <= $replays; ++$replay) {
            [$outcome] = $this->run($trees, $tape);

            if (!$outcome->isFailed()) {
                return [$replay, $replay];
            }
        }

        return [max(0, $replays), null];
    }
}
