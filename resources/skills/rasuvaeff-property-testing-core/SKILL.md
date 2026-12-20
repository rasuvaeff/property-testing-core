---
name: rasuvaeff-property-testing-core
description: >-
  Write property-based tests in PHP with rasuvaeff/property-testing-core —
  Gen generators with integrated shrinking, Classify coverage gates,
  Assume discards, Gen::commands / #[Rule] machines + StateMachine
  model-based testing, regression corpus, explicit Examples, exhaustive
  mode, Target search, deadline/budget guards. Use when
  writing or reviewing tests for code that has algebraic laws, round-trip
  invariants, state machines, or format validators, and when an AI coding
  assistant in a rasuvaeff/* package needs to know WHICH generator and
  WHICH phase mechanism to reach for (Examples vs corpus vs Assume vs
  Classify::cover vs StateMachine).
---

# rasuvaeff/property-testing-core

Framework-agnostic property-based testing engine for PHP 8.2+. Namespace
`Rasuvaeff\PropertyTesting\`. Installed via the `rasuvaeff/property-testing-testo`
adapter in Testo projects (drops a `#[Property]` attribute); the core is the
engine under that attribute.

The full syntax reference is `vendor/rasuvaeff/property-testing-core/llms.txt`
(resolved from the consumer project root after `llm/skills` syncs this file
into `.agents/skills/`). This skill is **decision-oriented**: which knob to
reach for, and the safety rules that break tests silently when ignored.

## Safety rules — verify on every change

1. **The engine is env-free.** `PropertyRunner` reads no env; adapters resolve
   `PROPERTY_RUNS` / `PROPERTY_SEED` / `PROPERTY_VERBOSE` / `PROPERTY_DB` into
   a `PropertyConfig` + `Corpus`. Core parses, never reads:
   `EnvironmentOverrides::*` for the scalars and `CorpusFactory::fromDsn()`
   for the corpus. No helper in core calls `getenv()`.
2. **Construct, don't filter.** Build dependent values with `Gen::flatMap()` /
   `Gen::draw()` or by composing ($max = $n + $slack), not by
   `Gen::filter($arb, fn => rare condition)`. `filter()` retries 100 times
   then throws `GenerationExhaustedException`; >90% discard also warns.
3. **`Assume::that(false)` discards, does not pass.** Discards are capped by
   `maxDiscards` (default `runs * 10`); exhausting it ends with `GaveUp`, not
   `Passed`. Use `Assume` only when construction is impossible — which is rare
   (see rule 2).
4. **Generators and Examples methods are `public static`.** Their only call
   site is reflection; Rector's `RemoveUnusedPrivateMethodRector` deletes
   `private` ones. `public` without `static` is allowed only when the body
   needs `$this`.
5. **`#[Property]` is on the method, `#[Test]` is on the class.** Generators
   method name: `<testMethod>Generators()`. Examples method name:
   `<testMethod>Examples()`. Both are discovered by name; no attribute needed.
6. **`#[Covers]` is required on every Testo test class.** `#[CoversNothing]`
   on integration tests that drive multiple classes (corpus, model-based).
7. **A listener exception aborts the run.** It is an infrastructure failure,
   not a property outcome. A listener can NEVER change a property's verdict.
8. **Corpus files are sensitive.** Values entries store the failing input
   verbatim as JSON. For personal/credential-shaped data, synthesise inside
   the body so only a seed is recorded; never put `PROPERTY_DB` in a
   world-readable path or publish it as a build artifact.

## When to write a property (and when not to)

| Code shape | Property? | Why |
|---|---|---|
| Algebraic law (commutativity, associativity, de Morgan, monad laws) | **Yes** | Equality of two expressions, large input space |
| Round-trip: `decode(encode(x)) == x`, `fromArray(toArray(x))` | **Yes** | Counterexamples shrink to the smallest breaking input |
| Idempotence: `normalize(normalize(x)) == normalize(x)` | **Yes** | Same |
| Regex accept/reject for a static format | **Yes** | Use `Gen::regex()` / `stringMatching()` (PCRE subset); generator builds valid AND invalid strings from the same alphabet |
| Serialization consistency (no `fromArray` exists) | **Yes** | `json_decode(toJson(x), true) ≡ toArray(x)`, deterministic, required fields present |
| Stateful / model-based (lifecycle, retries, state machine) | **Yes** | `Gen::commands()` + `StateMachine::check()` |
| Adapter over a third-party library | **Yes, but only "adapter preserves result"** | Don't re-test the library's laws; test that your wrapper doesn't lose or invent output |
| Glue / DI / config wiring | **No** | No meaningful input space; use `ConfigWiringTest` |
| Pure pass-through mapper | **No** | Trivial; one example test is enough |
| Random/UUID generation (no `fromString`) | **No round-trip** | Use determinism + format checks instead |

If you cannot state the property as an invariant that holds "for any X", do
not write a property — write a unit test.

## Canonical Testo usage (the `#[Property]` attribute)

```php
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(MyClass::class)]
final class MyClassTest
{
    #[Property(runs: 100)]
    public function normalizeIsIdempotent(string $input): void
    {
        $once = MyClass::normalize($input);
        $twice = MyClass::normalize($once);

        Assert::same($twice, $once);
    }

    /** @return array<string, \Rasuvaeff\PropertyTesting\ArbitraryInterface> */
    public static function normalizeIsIdempotentGenerators(): array
    {
        return ['input' => Gen::stringAscii()];
    }
}
```

The Testo attribute takes all of them: `runs` (≥1, default 100), `seed`
(reproducible), `maxShrinks` (0 = off), `maxDiscards`, `timeoutMs` (per-run
deadline), `budgetMs` (whole random phase), `shrink` (`ShrinkMode::Off` reports
the counterexample as generated), `shrinkBudgetMs` (wall-clock budget of the
descent, implies `ShrinkMode::Bounded`), `phases`, `derandomize`, `path`,
`generators` / `examples` (override the default method names), `auto` (derive
from the signature, below), `edgeCases` (boundary bias, below), `throws` (expected exception class),
`exhaustive`/`exhaustiveBudget`, `flakyReplays` (default 2), `searchRuns`
(default 0), `failOn`. The PHPUnit
adapter's fluent chain has one method per knob.

**`auto: true`: the generators method can be omitted** when the
parameters are fully described by `@param` psalm types and native types — a
generator is derived per parameter from the property's own signature
(`Gen::forParameters` rules). A provider (explicit or conventional) becomes
PARTIAL overrides: name only what the type cannot express (a float range, a
`flatMap` pair), the rest derives. With auto, a provider key that is not a
parameter is an error. Strictly opt-in — bare `int`/`float` derive their full
native domain. PHPUnit adapter parity:
`$this->forAll()->auto()->check(/** @param int<0, 9> $n */ function (int $n): void {…})`.

`PropertyConfig` (engine level, for callers that build a `PropertyDefinition`
themselves) is where those knobs are defined; the adapters pass them straight
through. Their sharp edges: `shrinkBudgetMs` trades determinism for a bounded
descent, and `phases` takes `Phase::Examples`/`Corpus`/`Random`/`Shrink` (`[]` throws, a set
without `Shrink` IS `ShrinkMode::Off`, a set with neither `Random` nor `Examples` throws, a set without `Random` on a property with no examples throws from the runner when the property pinned it but passes with zero checks plus a `PropertyNotExercised` event when `PROPERTY_PHASES` chose it (`PropertyConfig::$phasesFromEnvironment`; adapters aggregate one summary line),
a set without `Random` reports zero
statistics and passes unless an enabled example or corpus replay failed first,
and `Phase::Corpus` gates replay only). Every element must be a `Phase`: a
stray value is rejected, not silently skipped. `derandomize` makes an unset
seed a pure function of the property id, so a locally found bug reproduces in
CI before any corpus entry exists and a passing property keeps a stable input
distribution. An explicit seed still wins.

The distribution is also available as data, not only as the line an adapter
prints: `PropertyFinished::$distribution` carries a `DistributionReport` with a
`LabelShare` per label (count, share, and the `cover()` threshold it was
registered with), `discardPercent()`, `unmetRequirements()` and `toArray()`.
Label shares are over the successful checks and the discard share is over the
attempts — two denominators, named apart. `coverageAssessed` is false when the
run ended before the check loop completed, and a falsified run carries no
report at all.

Finally `path`: the accepted steps of an earlier descent, reported on
`CounterExample::$path` as `value:1/draw#1:0/value:3` and passed back with the
seed to follow them instead of searching for them again — one body execution per
step instead of one per candidate tried. It does not skip the random phase. A
path indexes into shrink candidates, so a generator edit orphans it: that is a
debugging aid, not a fixture, and the corpus is what survives a refactor. A
stale path is its own outcome (`PathFailed`) naming the step that broke, never a
silent fresh search, and any configuration that would make the path a no-op is
rejected at construction.

## Choosing a generator

| You want | Use | Notes |
|---|---|---|
| Any int | `Gen::int()` | Shrinks to 0 |
| Bounded int | `Gen::intBetween($min, $max)` | |
| Positive int (IDs, counts) | `Gen::intPositive()` | 1..PHP_INT_MAX |
| Float with edges (NaN, INF) | `Gen::float()` + combine with `Gen::floatSpecial()` | |
| ASCII string | `Gen::stringAscii()` | 0..100 chars |
| Unicode string | `Gen::string()` | |
| Bounded length | `Gen::stringOf($min, $max)` | |
| From alphabet | `Gen::stringFrom($alphabet, $min, $max)` | **Preferred for parser inputs** — the alphabet is the caller's responsibility: pick one that excludes the parser's delimiter chars (`,`, `=`, `&`, ...) so the value cannot break out of its field, but DOES include the chars you want the parser to handle |
| Bytes (HMAC, raw) | `Gen::bytes($min, $max)` | |
| Adversarial string values (validators, sanitizers, parsers, storage) | `Gen::naughtyString()` | Whole values a random draw almost never meets: `"a\n"` (passes a `$`-anchored regex), `"\0"`, `"1e309"`, `"null"`, injection shapes, `../`, Unicode traps, invalid UTF-8. Finite — pair with `exhaustive: true` to check every entry. `Gen::string()` already mixes in `''`, `' '`, `'0'`, `"\n"`, `"a\n"` about one draw in ten |
| Untrusted `mixed` input (decoders, validators, `fromArray()`) | `Gen::mixed()` | Any PHP type, nested up to `$maxDepth` (default 2), objects included. The property is "accepted, or rejected with the documented exception — never a `TypeError`/`ValueError`/warning". Shrinks to `null` first. Derivation still refuses a `mixed` parameter: pass `Gen::mixed()` as an override or `#[Generate]` |
| Array | `Gen::arrayOf($element, $min, $max)` | |
| Unique array (ids, keys) | `Gen::uniqueArrayOf($element, $min, $max)` | Distinct by `===`; for VOs unique by one field add `by: fn ($u) => $u->id` (key must be `int\|string`) |
| Map / dictionary | `Gen::dictOf($keyArb, $valueArb, $min, $max)` | |
| Fixed-arity tuple | `Gen::tuple($a, $b, $c)` | One value per element, arity fixed; each position shrinks via its own generator |
| Typed pair / triple | `Gen::pair($a, $b)`, `Gen::triple($a, $b, $c)` | The two/three-element tuple typed `array{A, B}` for psalm — use it under `Gen::map()` instead of nested `flatMap` when the parts are independent |
| Ordered pair / interval `[lo, hi]` | `Gen::intRange($min, $max)` | `lo <= hi` always holds, both bounds shrink — no `Assume` discard |
| Subset of a fixed set (feature flags, permissions) | `Gen::subset($values, $minSize, $maxSize)` | Distinct members in source order; duplicates in `$values` throw; shrinks toward a short prefix |
| Fixed-shape object/VO | `Gen::record(['id' => Gen::uuid(), 'age' => Gen::intBetween(0, 120)])` | |
| One of N | `Gen::oneOf($a, $b, $c)` or `Gen::elements([$a, $b, $c])` | **VALUES, not generators.** Passing an `ArbitraryInterface` is rejected since core 0.9 — it used to make the generator object itself the generated value. To pick between generators use `Gen::frequency()` |
| Enum cases | `Gen::enum(MyEnum::class)` | |
| Weighted choice | `Gen::frequency([[7, $common], [3, $rare]])` | Takes generators, unlike `oneOf`/`elements` |
| Equal choice between generators | `Gen::anyOf($a, $b, $c)` | `frequency` with weight 1 each, same sequence — the short form of `[[1, $a], [1, $b]]` |
| Case that must LACK an operation | `Gen::swarm(Gen::oneOf(...))` / `Gen::swarm(Gen::commands(...))` / `Gen::swarm(Gen::rules(...))` | Swarm testing: each case uses a random non-empty subset of the variants; shrinking stays inside that subset |
| Swarm a machine whose lifecycle is one `transition(Enum $t)` rule | `#[Rule(perCase: true)]` + `Gen::swarm(Gen::rules(...))` | Each enum case becomes its own swarm variant; plain (unswarmed) generation is seed-for-seed unchanged |
| UUID v4 | `Gen::uuid()` | |
| Date/time | `Gen::datetime($min, $max)` | UTC `DateTimeImmutable` |
| URL / email / IP | `Gen::url()`, `Gen::email()`, `Gen::ipv4()`, `Gen::ipv6()` | Domain-shaped, shrink meaningfully; `ipv6()` is canonical RFC 5952 text and shrinks to `::` |
| JSON value | `Gen::json($maxDepth)` / `Gen::jsonString($maxDepth)` | |
| String matching a regex | `Gen::regex($pattern)` / `Gen::stringMatching($pattern)` | **NO DELIMITERS**: `[a-z]+`, not `/[a-z]+/` — a delimited pattern is refused since core 0.9. PCRE subset: literals, `.`, classes `[...]` (ranges, negation, `\d\w\s` and negations, POSIX `[:alpha:]`/`[:^digit:]` inside a class), escapes `\d\w\s\D\W\S\t\n\r` and `\`-escaped punctuation, quantifiers `* + ? {n} {n,} {n,m}`, alternation `\|`, groups `(...)`/`(?:...)`, a leading `^` and trailing `$` as no-ops. Anchors elsewhere, backreferences, lookaround, flags, lazy/possessive quantifiers throw |
| Recursive structure (tree) | `Gen::recursive($leaf, $wrap, $maxDepth)` | |
| Nullable | `Gen::nullable($inner)` | Typed `T\|null` |
| Dependent on previous value | `Gen::flatMap($inner, fn($x) => $dependent)` | Integrated shrinking preserved |
| Several dependent values, reusable | `Gen::composite(fn (Draw $d) => new Interval($min = $d->draw(...), $d->draw(Gen::datetime(min: $min))))` | An ordinary generator (composes with `map`/`arrayOf`/providers); shrinks the draws, earliest first; a body that throws for a shrunk draw refuses the candidate |
| In-body draw (rare, multiple deps) | `Gen::draw($arb)` | ONLY inside a running property body; replay tape recorded |
| Known dangerous values must be tried | `Gen::withEdgeCases($inner, $v1, $v2, ...)` | 1 draw in 5 is one of them, shrinks through them first (preferred minimum first); stays on under `EdgeCases::None` |
| SUT takes a `Random\Randomizer` (jitter, shuffle) | `Gen::randomizer()` / `Gen::randomEngine()` — or just type the parameter `\Random\Randomizer` under `auto` | The SUT's random decisions ride the draw tape and SHRINK toward `"\0"` (`getInt` → `$min`); a fixed seed only reproduces |
| Constant (for commands) | `Gen::constant($value)` | |
| Stateful without a class per command | `Gen::rules(Machine::class, maxLength: 50)` | See Stateful below |
| VO/config from its constructor | `Gen::forClass(Money::class, $overrides)` | Per parameter: override → `#[Generate]` → `@param` psalm type (`int<0, 100>` beats `int`; also `numeric-string`, `lowercase-string`, `non-falsy-string`, `array{a: T, b?: U}` with optional keys sometimes absent) → native type; unreadable types THROW naming the parameter, never a widened guess; `skipInvalid: true` discards constructor-rejected values, nested class-typed parameters included |
| Generators from any signature | `Gen::forParameters($reflectionFn, $overrides)` | The forClass rules for a method/closure's parameters, returned as `array<string, ArbitraryInterface>` in signature order; overrides may be PARTIAL — named params taken as given, rest derived |
| A parameter whose generator a type cannot say | `#[Generate(new IntArbitrary(0, 100))]` on the parameter, or `#[Generate([Generators::class, 'email'])]` for anything built with a closure | Read by `forParameters`/`forClass` after an override, before the docblock; exact (no extra nullable); `derive: false` makes override-or-attribute mandatory per parameter. Test code only |

Numeric generators are **boundary-biased**: ~1 in 5 draws returns an in-range
edge value. Sized generators never go below their minimum. If the body
discards edges (`0`, range ends) through `Assume::that()`, that's one run in
five producing a value the property throws away — the discard budget pays for
it. Turn the bias off per property: `#[Property(edgeCases: EdgeCases::None)]`
(-testo; default `EdgeCases::Mixin`) / `->edgeCases(EdgeCases::None)`
(-phpunit). The edge roll still happens under `None`, so the sequence stays
aligned on the same seed — only which values appear changes, not everything
after the first draw.

## Choosing the phase mechanism

| Symptom | Mechanism |
|---|---|
| Known regression must fail deterministically, before random phase | `<testMethod>Examples(): iterable` — yields positional arg tuples; auto-discovered by name |
| Failing input found in CI must persist across runs | `PROPERTY_DB` on the runner — a directory path or `redis://host[:port][/db][?prefix=]` (`PROPERTY_DB_PASSWORD` for AUTH); the adapter reads it and calls `CorpusFactory::fromDsn()` |
| Body inputs are sometimes invalid | `Gen::flatMap` / `Gen::draw` to **construct** valid ones; `Assume::that($valid)` only when construction is impossible |
| Need "every branch hit at least N%" | `Classify::cover($condition, $label, $minPercent)` — fails with `CoverageFailed` even if every run passed |
| Just want distribution in the report | `Classify::when($condition, $label)` / `Classify::label($label)` — tags only, no gate |
| A run belongs to several categories at once, want the cross-table | `Classify::tabulate('features', ['compressed', 'retried'])` — per-table tallies + pairwise intersections (`'compressed & retried'`) on `DistributionReport::$tables`/`$intersections`; no gate |
| Writing a custom `ArbitraryInterface`, unsure what it shrinks to | `Gen::sampleShrinks($arbitrary, seed: 0, limit: 10)` — one generated value and its first direct shrink candidates, to eyeball before wiring it into a property; a debugging aid, not an assertion |
| Counterexample lacks the value the body computed | `Gen::note('encoded', $encoded)` — rendered as a `Notes:` line for the shrunk run, on `CounterExample::$shrunkNotes`; NOT a label |
| Small domain, want a PROOF over the parameters, not a sample | `#[Property(exhaustive: true)]` (`exhaustiveBudget: 10_000`) — walks the whole product when every parameter's generator is `Enumerable` (`constant`/`bool`/`intBetween`/`elements`/`enum`/`nullable`/`tuple`/`record`/`map`/`filter`/`withEdgeCases` over those); otherwise samples and `DistributionReport::$exhaustiveDeclined` says why. In-body draws stay random. `runs` is ignored when it walks; a walk with zero checks (all discarded, or filtered away) is `GenerationFailed`, not a pass; `withEdgeCases` values outside the source are walked first |
| Suite oscillates red/green on the same counterexample | Already on by default: `flakyReplays: 2` re-executes the minimised input; a replay that passes gives `CounterExample::isFlaky()` and a `Flaky:` line → suspect nondeterminism (clock, `mt_rand`, unordered map), not the input. `flakyReplays: 0` to disable |
| Bug lives at an extreme (longest delay, deepest recursion, fullest queue) | `Target::maximize('delay', $delay)` (or `minimize`) in the body + `#[Property(searchRuns: 100)]` — hill climbing over the best inputs, one parameter regenerated at a time, after the random phase; `TargetImproved` events, `SearchReport` on `PropertyFinished`. Finds corners/extremes (corner bug: 52% → 98% of seeds at equal budget); does NOT find a needle needing one parameter tuned to another within a few units. With `PROPERTY_DB` the pool persists in a separate search document |
| Body has wall-clock risk (catastrophic regex, deep recursion) | `#[Property(timeoutMs: 1000)]` — single run over deadline = `DeadlineExceeded`. Measured when the run returns — it reports an overrun, it cannot interrupt a body that never returns; a truly hanging body needs a timeout inside the body |
| Whole random phase has SLA | `#[Property(budgetMs: 5000)]` — `TimeBudgetExceeded` |

### `<method>Examples()` — the underused one

Examples are **fixed argument tuples run before the random phase**, no
shrinking. Auto-discovered by method name. Pin the shapes mutation proofs
already found — random search hits them stochastically at best.

```php
#[Property(runs: 150)]
public function andIsCommutative(Specification $a, Specification $b): void
{
    // body unchanged
}

/** @return iterable<array{0: Specification, 1: Specification}> */
public static function andIsCommutativeExamples(): iterable
{
    // Examples methods are `public static` (their only call site is reflection),
    // so fixtures must be built statically too — `$this->active` would not compile.
    // The pattern is a private static catalog (see specification/tests/Integration/
    // CompositionLawsPropertyTest.php for the live version).
    $active = ComparisonSpecification::equal(column: 'status', value: 'active');
    $inactive = ComparisonSpecification::equal(column: 'status', value: 'inactive');
    $notActive = NotSpecification::create(specification: $active);

    yield 'identity (same leaf twice)' => [$active, $active];
    yield 'disjoint (empty intersection)' => [$active, $inactive];
    yield 'NOT-wrapped left' => [$notActive, $inactive];
}
```

Coverage gained per example = one assertion. Do NOT put `path` in
`tests/fixtures/` — it is debug-only and a generator edit orphans it; the
corpus is the stable regression mechanism.

## Stateful / model-based testing

For state machines, retries, lifecycles. Four files in `tests/Support/`:

1. **Model** — immutable value threaded through the sequence.
   ```php
   final readonly class DeliveryState {
       public function __construct(
           public Status $status,
           public int $attempts,
           public ?string $lastError,
       ) {}
   }
   ```
2. **Command** — implements `Rasuvaeff\PropertyTesting\StateMachine\Command`:
   `preCondition($model)`, `nextState($model)` (pure, returns NEW model),
   `run($model, $system)` (mutates SUT), `postCondition($model, $result)`.
3. **Harness** (optional) — holds the SUT instance; reassigned by each `run()`.
4. **Test** — drives it via `Gen::commands()` + `StateMachine::check()`:
   ```php
   #[Property(runs: 100)]
   public function lifecycleTracksModel(CommandSequence $sequence): void
   {
       $harness = null;
       StateMachine::check($sequence, static function () use (&$harness) {
           // The factory receives a fresh SUT per sequence replay; the harness
           // stores it so Command::run() can reassign it as the SUT evolves.
           return $harness = new Harness(MyClass::create());
       });
       \assert($harness instanceof Harness);

       // Coverage gate: every terminal state reached across the batch
       Classify::cover($harness->status === Status::Done, 'done', 5.0);
       Classify::cover($harness->status === Status::Failed, 'failed', 5.0);
   }

   public static function lifecycleTracksModelGenerators(): array
   {
       return [
           'sequence' => Gen::commands(
               new Model(initialState),
               [Gen::constant(new MyCommand('a')), Gen::constant(new MyCommand('b'))],
               minLength: 0, maxLength: 30,
           ),
       ];
   }
   ```

`StateMachine::check()` throws `PostconditionViolationException` naming the failing
step. Shrinking drops command blocks then simplifies each command's params;
replay skips commands whose precondition a dropped step invalidated.

### Rule-based façade — the default for a model that is a few fields

One class, no `Command` implementations: `#[Rule]` methods are the steps
(parameters drawn like a property's; overrides via `public static
<rule>Generators(): array` or `#[Rule(generators: 'method')]`),
`#[Precondition('guard')]` names a bool method that skips the step when
false, `#[Invariant]` methods run before the first step and after every
executed one. An exception is the failed postcondition.

```php
final class QueueMachine
{
    private array $model = [];
    public function __construct(private readonly Queue $sut) {}

    #[Rule]
    public function enqueue(int $value): void { $this->sut->push($value); $this->model[] = $value; }

    #[Rule] #[Precondition('notEmpty')]
    public function dequeue(): void { Assert::same($this->sut->pop(), array_shift($this->model)); }

    public function notEmpty(): bool { return $this->model !== []; }

    #[Invariant]
    public function sizeMatches(): void { Assert::same($this->sut->size(), count($this->model)); }
}

#[Property(runs: 200)]
public function queueBehavesLikeAList(RuleSequence $sequence): void
{
    $sequence->run(static fn (): QueueMachine => new QueueMachine(new Queue())); // fresh machine per run
}

public static function queueBehavesLikeAListGenerators(): array
{
    return ['sequence' => Gen::rules(QueueMachine::class, maxLength: 50)];
}
```

Same generation and shrinking as `Gen::commands()` (steps dropped, arguments
simplified); the factory stays in the body so the sequence is a plain value
that renders as its trace. Reach for `Command` when the model is a separate
immutable value you thread explicitly.

**Test your own state machine, not the library's.** If the SUT is a wrapper
around `symfony/workflow` or similar, the property is "the wrapper's marking
tracks the model" — not "symfony/workflow obeys Petri-net rules".

## Deterministic time

`PropertyRunner::__construct(?Clock $clock = null)`. The default is
`MonotonicClock`; inject a fake `Clock` for deterministic deadline/budget
tests. **Adapters** take this same `Runner\Clock`
(`PropertyInterceptor::__construct(?Clock)`, `PropertyCheck::clock()`), never
PSR-20: `ClockInterface` answers "what time is it" as a `DateTimeImmutable`,
which is the wall clock a deadline must not be measured against. The engine
itself never reads `time()`.

`#[Property(timeoutMs: 1000)]` and `budgetMs` use this clock. A fake clock in
tests makes a wall-clock deadline deterministic; the production clock makes it
a true SLA.

## Regression corpus (`PROPERTY_DB`)

Enabled by adapter env: `PROPERTY_DB=/path/to/dir`. Behaviour:

- On **falsification**: counterexample is minimised and stored.
- On **next run**: stored entries replay BEFORE the random phase. A values
  entry (data-representable) runs once; a seed entry (objects/closures/draws)
  re-runs the whole random phase.
- On **green replay**: entry is auto-pruned — the regression is fixed.
- An **attribute `seed`** disables replay for that property; an **env
  `PROPERTY_SEED`** does not. Asymmetry is pinned by adapter tests.

CI pipeline for property packages (the recipe consumer packages follow, not
the core engine — core has no `#[Property]` tests of its own):

1. `actions/cache/restore` for `build/property-db` with a unique save key
   `property-db-${{ github.run_id }}-${{ github.run_attempt }}` AND a stable
   prefix `restore-keys: property-db-` — without the prefix, every run misses
   the corpus from earlier runs (the unique key alone never collides).
2. `env: PROPERTY_DB: ${{ github.workspace }}/build/property-db` on the
   coverage step (`composer test:coverage:ci`).
3. `actions/cache/save` with `if: ${{ !cancelled() }}` and the same unique
   key. Separate restore/save — the combined `actions/cache` declares
   `post-if: success()` and would skip the save on red runs, where new
   counterexamples appear.

The exact YAML lives in the consumer package's `.github/workflows/build.yml`
— see root `AGENTS.md` (monorepo) for the canonical block.

**Sensitivity of the cache.** A values entry stores the failing input as plain
JSON. The CI cache therefore inherits whatever the generators produced. This
is fine for synthetic test inputs (the rasuvaeff/* default — properties run
on generated ASCII, not on production-shaped data); for suites that feed the
property real or credential-shaped inputs, either synthesise inside the body
so only a seed is recorded, or skip step 3 (no cache save) and accept that
regressions live in one CI run only.

## Adapters

- **`rasuvaeff/property-testing-testo`** — `#[Property]` attribute on a Testo
  test method. Drop-in replacement for the frozen `rasuvaeff/property-testing`
  2.x (same FQCN). This is what rasuvaeff/* packages use.
- **`rasuvaeff/property-testing-phpunit`** — fluent trait for PHPUnit.
  `$this->forAll([...])->runs(100)->check(fn(...))`. Same engine under.

Both adapters resolve env (`PROPERTY_RUNS`, `PROPERTY_SEED`,
`PROPERTY_VERBOSE`, `PROPERTY_DB`) into a `PropertyConfig` + `Corpus` and feed
the engine. The engine's contract (returns `PropertyResult`, never throws for
an outcome) is the same regardless of adapter.

## Domain generators

- **`rasuvaeff/property-testing-names`** — person names for `en` and `ru`:
  `Names::first()`, `last()`, `middle()` (patronymic), `full()` and
  `person()` (a `PersonName` value object with `full()`/`initialLast()`/
  `lastInitials()`, gender-consistent across the parts). Plain
  `ArbitraryInterface` values — usable from any adapter or a custom harness.
  Reach for it instead of `Gen::string()` when the property is about people:
  forms, profiles, auth, validators, reports. Data sets are versioned by
  release policy — changing an entry is a release, not a silent edit.

## What to read next

- `vendor/rasuvaeff/property-testing-core/llms.txt` — full syntax reference
  (every generator, every result class, every event).
- `vendor/rasuvaeff/property-testing-core/README.md` — narrative documentation
  with rendered examples.
- https://rasuvaeff.github.io/property-testing-core/cookbook/ (not shipped in
  `vendor/`: `docs/` is export-ignored) — real bugs reconstructed and pinned to
  seeds; `make docs-cookbook` (in the package
  checkout, not the consumer) re-runs them and diffs stdout against the page.
