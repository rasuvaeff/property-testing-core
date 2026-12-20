<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Runner;

use Rasuvaeff\PropertyTesting\Internal\ShrinkPath;

/**
 * Resolved knobs of one property run. The engine never reads the process
 * environment: an adapter resolves its attribute/env/defaults into this value
 * and hands it over, so a direct {@see PropertyRunner} call has no hidden
 * process state.
 *
 * @api
 */
final readonly class PropertyConfig
{
    /**
     * Which stages this run performs, in run order. Never empty.
     *
     * @var non-empty-list<Phase>
     */
    public array $phases;

    /**
     * The resolved shrink mode: what `$shrink`, `$shrinkBudgetMs` and
     * `$phases` amount to together, so the runner reads one field instead of
     * re-deriving a three-way interaction.
     */
    public ShrinkMode $shrink;

    /**
     * @param int $runs Number of successful checks to complete. Discarded runs do not count.
     * @param ?int $seed Seed of the random phase. Null lets the runner draw a random one.
     * @param ?int $maxShrinks Cap on accepted shrink steps. Null means no cap, 0 disables shrinking.
     * @param ?int $maxDiscards Maximum discarded runs before giving up. Null uses ten times $runs
     *        (saturating to PHP_INT_MAX).
     * @param ?int $timeoutMs Wall-clock deadline for a single run in milliseconds; null disables it.
     * @param ?int $budgetMs Wall-clock budget for the whole random phase in milliseconds; null disables it.
     * @param ?ShrinkMode $shrink How hard to minimise a counterexample. Null means
     *        {@see ShrinkMode::Full} unless $shrinkBudgetMs or $phases say otherwise.
     * @param ?int $shrinkBudgetMs Wall-clock budget for the shrink descent in milliseconds, which
     *        implies {@see ShrinkMode::Bounded}; null disables it. Unlike every other knob this one
     *        costs determinism: the same seed can minimise to different counterexamples on a fast
     *        and a slow machine, because how far the descent gets depends on how long the body
     *        takes. It answers "the descent hung", not "reproduce this exactly" — the corpus and an
     *        explicit seed remain the reproducible paths. A budget large enough to overflow its
     *        own nanosecond deadline is a configuration error.
     * @param ?list<Phase> $phases Stages to perform; null means {@see Phase::all()}. An empty list
     *        is a configuration error — a run with no phases has nothing to report — and so is a
     *        list holding anything other than a {@see Phase}: an unrecognised stage is not run,
     *        which would report green having checked nothing. A list without
     *        {@see Phase::Random} and {@see Phase::Examples} is refused for the same reason.
     * @param bool $derandomize Whether an unset $seed is derived from the property's id instead of
     *        drawn at random, so the same property on the same code always selects the same inputs.
     *        An explicit $seed always wins. The derivation lives in {@see PropertyRunner} because
     *        only it knows the id — and because a config that called `random_int()` would stop being
     *        a plain value.
     * @param ?string $path The shrink descent of an earlier failure, as reported by
     *        {@see \Rasuvaeff\PropertyTesting\CounterExample::$path}: the runner follows those steps
     *        instead of searching for them again, executing the body once per recorded step instead
     *        of once per candidate tried. Null searches as usual. It needs an explicit $seed (the
     *        steps only mean anything against the run that produced them), and it refuses every
     *        configuration that would leave it a silent no-op: a descent switched off, capped below
     *        the path's own length, or bounded by a wall clock — the last one because a path exists
     *        to be deterministic and a budget exists not to be.
     * @param EdgeCases $edgeCases Whether the numeric and string generators keep biasing toward their boundary
     *        values ({@see EdgeCases::Mixin}, the default) or generate uniformly
     *        ({@see EdgeCases::None}). Turn them off when the edges are what the property cannot
     *        use — a body discarding `0`, a range end that violates a precondition — so the discard
     *        budget stops paying for one run in five.
     *        A parameter added anywhere before this one moves the ones after it, and every caller
     *        passing $path positionally would silently mean something else — later parameters are
     *        appended after it.
     * @param bool $exhaustive Whether the random phase enumerates the whole parameter domain instead
     *        of sampling it, when it can: every parameter's generator must implement
     *        {@see \Rasuvaeff\PropertyTesting\Enumerable} with a finite domain, and the product of
     *        the sizes must not exceed $exhaustiveBudget. When it cannot, the phase samples as usual
     *        and the {@see DistributionReport} says why. A pass over an enumerated domain is a proof
     *        over the parameters — in-body draws stay random inside each input — and the walk is
     *        seed-independent, so $runs is ignored in favour of the domain size.
     * @param int $exhaustiveBudget The largest domain $exhaustive will enumerate; above it the phase
     *        samples. At least 1.
     * @param int $flakyReplays How many times the minimised counterexample is re-executed after a
     *        falsification to tell a real counterexample from nondeterminism in the body or the code
     *        under test. A replay that passes marks the counterexample flaky
     *        ({@see \Rasuvaeff\PropertyTesting\CounterExample::$flaky}); 0 disables the check.
     *        Charged to wall clock only, never to $runs.
     * @param int $searchRuns How many bodies the targeted search may execute after the random phase
     *        when the body reports a {@see \Rasuvaeff\PropertyTesting\Target}: the best-scoring
     *        inputs are mutated one parameter at a time and kept when they score better. 0 (the
     *        default) performs no search; a property that targets nothing is unaffected either
     *        way. Search runs are checks like any other — a failing one falsifies the property —
     *        and count toward the same discard and time budgets.
     * @param bool $phasesFromEnvironment Whether $phases came from `PROPERTY_PHASES` rather than from
     *        the property's own declaration; {@see Environment::config()} sets it. It decides what a
     *        phase set without {@see Phase::Random} means for a property with no examples: pinned by
     *        the property it is a mistake, refused by {@see PropertyRunner::run()} before the run;
     *        dialled for the whole suite it is not, so the run passes with zero checks and emits
     *        {@see \Rasuvaeff\PropertyTesting\Event\PropertyNotExercised}.
     */
    public function __construct(
        public int $runs = 100,
        public ?int $seed = null,
        public ?int $maxShrinks = null,
        public ?int $maxDiscards = null,
        public ?int $timeoutMs = null,
        public ?int $budgetMs = null,
        ?ShrinkMode $shrink = null,
        public ?int $shrinkBudgetMs = null,
        ?array $phases = null,
        public bool $derandomize = false,
        public ?string $path = null,
        public EdgeCases $edgeCases = EdgeCases::Mixin,
        public bool $exhaustive = false,
        public int $exhaustiveBudget = 10_000,
        public int $flakyReplays = 2,
        public int $searchRuns = 0,
        public bool $phasesFromEnvironment = false,
    ) {
        if ($runs < 1) {
            throw new \InvalidArgumentException('Runs must be greater than or equal to 1');
        }
        if ($exhaustiveBudget < 1) {
            throw new \InvalidArgumentException('Exhaustive budget must be greater than or equal to 1');
        }
        if ($flakyReplays < 0) {
            throw new \InvalidArgumentException('Flaky replays must be greater than or equal to 0');
        }
        if ($searchRuns < 0) {
            throw new \InvalidArgumentException('Search runs must be greater than or equal to 0');
        }
        if ($maxShrinks !== null && $maxShrinks < 0) {
            throw new \InvalidArgumentException('Max shrinks must be greater than or equal to 0');
        }
        if ($maxDiscards !== null && $maxDiscards < 0) {
            throw new \InvalidArgumentException('Max discards must be greater than or equal to 0');
        }
        if ($timeoutMs !== null && $timeoutMs < 1) {
            throw new \InvalidArgumentException('Timeout must be greater than or equal to 1 millisecond');
        }
        if ($timeoutMs !== null && $timeoutMs > $this->maxMilliseconds()) {
            throw new \InvalidArgumentException(
                'Timeout must be less than or equal to ' . $this->maxMilliseconds() . ' milliseconds',
            );
        }
        if ($budgetMs !== null && $budgetMs < 1) {
            throw new \InvalidArgumentException('Budget must be greater than or equal to 1 millisecond');
        }
        if ($budgetMs !== null && $budgetMs > $this->maxMilliseconds()) {
            throw new \InvalidArgumentException(
                'Budget must be less than or equal to ' . $this->maxMilliseconds() . ' milliseconds',
            );
        }
        if ($shrinkBudgetMs !== null && $shrinkBudgetMs < 1) {
            throw new \InvalidArgumentException('Shrink budget must be greater than or equal to 1 millisecond');
        }
        if ($shrinkBudgetMs !== null && $shrinkBudgetMs > $this->maxMilliseconds()) {
            throw new \InvalidArgumentException(
                'Shrink budget must be less than or equal to ' . $this->maxMilliseconds() . ' milliseconds',
            );
        }
        if ($shrink === ShrinkMode::Bounded && $shrinkBudgetMs === null) {
            throw new \InvalidArgumentException('Bounded shrinking requires a shrink budget');
        }
        if ($phases !== null) {
            if ($phases === []) {
                throw new \InvalidArgumentException('Phases must not be empty');
            }

            $this->assertPhases($phases);
        }

        $this->phases = $phases ?? Phase::all();
        $this->shrink = $this->resolveShrinkMode($shrink, $shrinkBudgetMs, $this->phases);

        if ($path !== null) {
            $this->assertPathIsReplayable($path, $seed, $maxShrinks);
        }

        // Corpus replay and shrinking only revisit what a checking phase
        // found; on their own they check nothing and used to pass.
        if (!$this->runs(Phase::Random) && !$this->runs(Phase::Examples)) {
            throw new \InvalidArgumentException('Phases must include Phase::Random or Phase::Examples; without either nothing is checked');
        }
    }

    /**
     * True when this run performs $phase.
     *
     * @param Phase $phase The stage to test for.
     */
    public function runs(Phase $phase): bool
    {
        return in_array($phase, $this->phases, strict: true);
    }

    /**
     * The largest time limit that still behaves like one. The runner turns each
     * of them into nanoseconds by multiplying by a million, and a budget also
     * adds that product to a clock reading; past this point the arithmetic
     * leaves the integer range: the product becomes a float and the deadline
     * stops being a deadline. Half the range is reserved for the limit, which
     * leaves the other half for the clock — more than any monotonic source can
     * ever report.
     */
    private function maxMilliseconds(): int
    {
        return intdiv(PHP_INT_MAX, 2_000_000);
    }

    /**
     * Rejects a phase set that static analysis would have caught. Untyped
     * input reaches this constructor from callers that read a configuration
     * file or a command line, and a stray value there is the worst kind of
     * silent failure: an unrecognised phase is simply not run, so the property
     * reports green having checked nothing.
     *
     * @param array<array-key, mixed> $phases
     */
    private function assertPhases(array $phases): void
    {
        if (!array_is_list($phases)) {
            throw new \InvalidArgumentException('Phases must be a list of Phase cases');
        }

        foreach ($phases as $phase) {
            if (!$phase instanceof Phase) {
                throw new \InvalidArgumentException('Phases must be a list of Phase cases');
            }
        }
    }

    /**
     * Rejects a path the run could not actually follow. Every rejection here
     * is a configuration that would otherwise reach the runner and quietly
     * search instead of replaying — the one failure mode a replay tool cannot
     * have, because its answer would look exactly like a successful one.
     *
     * @throws \InvalidArgumentException
     */
    private function assertPathIsReplayable(string $path, ?int $seed, ?int $maxShrinks): void
    {
        $steps = ShrinkPath::parse($path);

        if ($seed === null) {
            // Not satisfied by derandomize either: a derived seed is stable,
            // but a path is always copied from a message that printed the seed
            // next to it, so requiring both keeps one code path and no
            // surprises for a profile that happens to set the flag.
            throw new \InvalidArgumentException('Replaying a shrink path requires an explicit seed');
        }
        if (!in_array(Phase::Random, $this->phases, strict: true)) {
            // The descent a path replays starts from a random run's
            // falsification; without that phase the run reports a pass before
            // the path is ever consulted.
            throw new \InvalidArgumentException('Replaying a shrink path requires the random phase');
        }
        if ($this->shrink === ShrinkMode::Off) {
            throw new \InvalidArgumentException('Replaying a shrink path requires the shrink phase');
        }
        if ($this->shrink === ShrinkMode::Bounded) {
            throw new \InvalidArgumentException('Replaying a shrink path cannot be combined with a shrink budget');
        }
        if ($maxShrinks !== null && count($steps) > $maxShrinks) {
            throw new \InvalidArgumentException(sprintf(
                'Shrink path has %d step(s), more than the max shrinks cap of %d',
                count($steps),
                $maxShrinks,
            ));
        }
    }

    /**
     * Folds the three inputs that can disable or bound shrinking into one
     * mode. The stricter side wins: a phase set without {@see Phase::Shrink}
     * or an explicit {@see ShrinkMode::Off} beats a budget, and a budget beats
     * the unbounded default.
     *
     * @param non-empty-list<Phase> $phases
     */
    private function resolveShrinkMode(?ShrinkMode $shrink, ?int $shrinkBudgetMs, array $phases): ShrinkMode
    {
        if ($shrink === ShrinkMode::Off || !in_array(Phase::Shrink, $phases, strict: true)) {
            return ShrinkMode::Off;
        }

        if ($shrinkBudgetMs !== null) {
            return ShrinkMode::Bounded;
        }

        return ShrinkMode::Full;
    }
}
