# rasuvaeff/property-testing-core

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/property-testing-core/v)](https://packagist.org/packages/rasuvaeff/property-testing-core)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/property-testing-core/downloads)](https://packagist.org/packages/rasuvaeff/property-testing-core)
[![Build](https://github.com/rasuvaeff/property-testing-core/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-core/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/property-testing-core/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/property-testing-core/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/property-testing-core/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/property-testing-core/php)](https://packagist.org/packages/rasuvaeff/property-testing-core)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

[Русская версия](README.ru.md)

Framework-agnostic property-based testing **engine** for PHP 8.2+: generators
with integrated shrinking, a structured property runner, a regression corpus,
lifecycle events, and stateful/model-based testing — with no dependency on any
test framework. Generate hundreds of random inputs, find the failing one, and
shrink it to a minimal counterexample you can actually read.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model. If the project uses [`llm/skills`](https://github.com/roxblnfk/skills), the [`rasuvaeff-property-testing-core` skill](resources/skills/rasuvaeff-property-testing-core/SKILL.md) is auto-synced to `.agents/skills/` on `composer require` — it is decision-oriented (which generator, which phase mechanism) and points back here for the full syntax. To mirror the skill into `.claude/skills/` or `.cursor/skills/` (a single set of files, OS-level junctions/symlinks), add a `skills.json` at the project root: `{"target": ".agents/skills", "aliases": [".claude/skills", ".cursor/skills"]}` — or run `composer skills:init` for the interactive wizard.

## Part of the property-testing family

| Package | Use it when |
|---|---|
| **`rasuvaeff/property-testing-core`** (this package) | You drive the engine yourself: a custom harness, CI guard, CLI checker, or another framework adapter |
| [`rasuvaeff/property-testing-testo`](https://github.com/rasuvaeff/property-testing-testo) | You test with [Testo](https://github.com/php-testo/testo) — drop-in replacement for the frozen `rasuvaeff/property-testing` with the same `#[Property]` attribute |
| [`rasuvaeff/property-testing-phpunit`](https://github.com/rasuvaeff/property-testing-phpunit) | You test with PHPUnit — a `PropertyTesting` trait with a fluent `forAll()->check()` API |
| [`rasuvaeff/property-testing-openapi`](https://github.com/rasuvaeff/property-testing-openapi) | You have an OpenAPI document and want property-based contract tests for the API behind it: generated valid and negative requests, an operation suite, and pre-transport validity oracles over [`rasuvaeff/openapi-contract`](https://github.com/rasuvaeff/openapi-contract) |
| [`rasuvaeff/property-testing-names`](https://github.com/rasuvaeff/property-testing-names) | Your inputs are people: forms, profiles, auth, validators, reports — `Names::first()`/`last()`/`middle()` draw single parts independently, `full()`/`person()` keep every part consistent with one gender; bundled `en` and `ru` datasets, shrinking to the shortest entry |
| [`rasuvaeff/property-testing-sim`](https://github.com/rasuvaeff/property-testing-sim) | You test code that talks to an unreliable world — retries, outboxes, idempotency keys, leases: deterministic simulation of lost replies, write-then-fail faults and duplicate effects, driven by the same seeds and shrinking |

> **Note:** this package `conflict`s with the frozen `rasuvaeff/property-testing`
> (2.x) — both ship classes in the `Rasuvaeff\PropertyTesting` namespace, so
> Composer refuses to install them together. Migrating from 2.x? Swap the dev
> dependency for the adapter matching your framework; your imports stay as they
> are. [MIGRATION.md](MIGRATION.md) is the full guide: two Composer commands
> and no PHP edits for Testo projects, plus the custom-harness and PHPUnit
> paths.

## Requirements

- PHP 8.2 – 8.6
- `ext-mbstring`
- `ext-random`
- `ext-tokenizer`

## Installation

```bash
composer require --dev rasuvaeff/property-testing-core
```

The engine has no test-framework dependency: you hand it a property definition
and an executor, it hands you back a structured result. It never reads
environment variables, never prints, never exits, and never throws to report a
property outcome.

## Usage

Build a `PropertyDefinition` (generators keyed by parameter name plus a
`PropertyConfig`), execute the body through a `TrialExecutor`
(`CallableTrialExecutor` adapts a plain closure), and inspect the
`PropertyResult` the `PropertyRunner` returns:

```php
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\Falsified;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;

$definition = new PropertyDefinition(
    id: 'demo::everyIntStaysBelowHundred',
    name: 'everyIntStaysBelowHundred',
    generators: ['value' => Gen::intBetween(0, 10_000)],
    parameterNames: ['value'],
    config: new PropertyConfig(runs: 200, seed: 42),
);

$result = (new PropertyRunner())->run($definition, new CallableTrialExecutor(
    static function (int $value): void {
        if ($value >= 100) {
            throw new RuntimeException(sprintf('%d is not below 100', $value));
        }
    },
));

if ($result instanceof Falsified) {
    $example = $result->counterExample();
    // $example->seed, $example->originalArguments, $example->shrunkArguments, ...
    fwrite(STDERR, $result->failure()->getMessage());
}
```

The failure message renders the counterexample:

```text
Property falsified after 0 successful run(s); seed=42
  Original: value=3989
  Shrunk:   value=100 (9 shrink step(s), 39 trial(s))
  Changed:  value=3989 -> 100
  Failure:  100 is not below 100
  Path:     value:1/value:1/value:1/value:1/value:1/value:3/value:4/value:5/value:6
```

The `Changed:` line diffs the original against the shrunk counterexample —
arguments the shrinker left untouched are omitted. `trial(s)` counts every
candidate the shrinker ran (accepted and rejected); `shrink step(s)` counts
only the accepted ones. A candidate is accepted only when it fails the same way
the original run did — the same exception class, raised at the same place in the
property's own file — so the descent minimises the bug that was found instead of
sliding into a different one (a smaller input that trips a `TypeError` in the
body's setup is not a smaller counterexample of an assertion failure, and neither
is one that trips the body's *other* assertion). The place is the line of the
property's own file in the failure's stack, which is not where the exception was
raised: an assertion library raises every assertion of a body from one line of
its own, so that line would tell two assertions apart from nothing, while the
line that called in is the assertion the body wrote. Where the place cannot be read —
a property id that names no loaded class, a body written in another file (a
trait, an included fixture), a failure the engine raised rather than the body —
the exception class is the whole criterion, as it was before. Reproduce the exact
run by pinning the reported seed in `PropertyConfig`.

See [`examples/standalone_runner.php`](examples/standalone_runner.php) for the
full runnable script.

### The executor seam

`TrialExecutor` is the boundary between the engine and whatever executes the
property body. Each `execute($arguments)` call returns a `TrialOutcome` —
`passed()`, `failed($throwable)`, `discarded()`, or `skipped()`:

- `CallableTrialExecutor` — the standalone executor: a normal return passes,
  `Assume::that()` discards, any other throwable fails the trial.
- Framework adapters implement their own (Testo maps a `TestResult`, PHPUnit
  maps assertion exceptions) — the run/shrink loop never learns about
  framework types.

`Assume::that()` signals a discard by throwing `AssumptionSkipped`, which is
part of this seam: an executor catches it and returns
`TrialOutcome::discarded()` — exactly what `CallableTrialExecutor` and both
adapters do. Nothing else in the engine raises it, and it is not a
`PropertyTestingException` (see below): a body catching the marker must not
swallow its own discards.

`discarded()` and `skipped()` both mean "this run checked nothing", and they
count the same everywhere but one place. A discard is a statement about the
**input**: it left the property's domain, so a recorded regression that
discards on replay can never fail again and is pruned. A skip is a statement
about the **environment** — `markTestSkipped()` guarding a missing dependency,
a framework skip raised from a lifecycle hook — and says nothing about the
input, so a recorded regression that only skipped is kept. The two also spend
separate budgets and are counted apart on `RunStatistics`: skips charged to the
discard budget made a machine missing a dependency give up with advice to
narrow generators that were never at fault. Report an environmental skip as
`skipped()`, or one machine without the dependency deletes the counterexample
for every machine that has it.

`FailOnTrialExecutor` decorates any executor so that PHP diagnostics of the
given levels raised by the body become an `\ErrorException` at the place they
were raised — a failing run that shrinks like any other:
`new FailOnTrialExecutor($executor, E_WARNING | E_DEPRECATED)`. A level it does
not claim goes on to the previously installed handler, a diagnostic silenced
with `@` stays silent, and `FailOnTrialExecutor::guard($levels, $call)` runs a
single call under the same handler. Both adapters expose it (`failOn`).

### Adapter building blocks

The engine never reads the environment and never prints. What an adapter does
around it — the same in every adapter, so two adapters writing into one log
agree — is in the core:

| Piece | Does |
|---|---|
| `Environment::fromVariables($variables)` | Parses the `PROPERTY_*` values an adapter read with `getenv()` (`Environment::VARIABLES` lists them, in parse order) and refuses an invalid one naming the variable. `->config(...)` takes the property's own settings, with `PropertyConfig`'s parameters and defaults, and applies the precedence: the environment dials the suite (`runs`, `phases`, `derandomize`, `edgeCases`, `exhaustive`, `searchRuns`), the code pins the property (`seed`, `path`). `->verbose` and `->db` are the trace switch and the corpus DSN |
| `RunStatistics::of($result)` | The statistics a result carries (`Passed`, `GaveUp`, `CoverageFailed`, `TimeBudgetExceeded`), or null |
| `DiagnosticLines::of($name, $statistics)` | The lines to print after a run, in a fixed order, each with a `DiagnosticLevel` (`Info` or `Warning`): the excessive-discard warning, the discarded-examples warning, the distribution, one line per `tabulate()` table, what exhaustive mode did (a warning when a filter left fewer inputs than the domain declared), the search report |
| `DiagnosticLines::ofEvent($name, $event)` / `DiagnosticListener($sink)` | The always-on warnings, one line per event: `corpus unavailable (<operation>): <reason>` for `CorpusFailed`, `replay inconclusive for corpus seed N` for `CorpusReplayInconclusive`. Register `DiagnosticListener` with a `Closure(DiagnosticLine): void` sink **without** `PROPERTY_VERBOSE` — a corpus that fails used to be silent; it swallows its own errors and the sink's |
| `TraceListener($sink)` | The `PROPERTY_VERBOSE` trace as a listener: one line per attempt's arguments, per attempt's draws, per target improvement and per accepted shrink step, handed to a `Closure(string): void`; it swallows its own errors and the sink's |
| `FailOnTrialExecutor` | PHP diagnostics as failing runs (see above) |
| `ValueRenderer::renderArguments($arguments)` | `name=value, name=value`, the form every message prints arguments in |

```php
$variables = [];

foreach (Environment::VARIABLES as $name) {
    $variables[$name] = getenv($name);
}

$environment = Environment::fromVariables($variables);
$result = $runner->run(
    new PropertyDefinition('Suite::prop', 'prop', $generators, ['x'], $environment->config(runs: 200)),
    new FailOnTrialExecutor($executor, E_WARNING),
    $environment->verbose ? [new TraceListener(static fn (string $line) => fwrite(STDERR, $line . "\n"))] : [],
);

$statistics = RunStatistics::of($result);

foreach ($statistics === null ? [] : DiagnosticLines::of('prop', $statistics) as $line) {
    fwrite($line->level === DiagnosticLevel::Warning ? STDERR : STDOUT, $line->text . "\n");
}
```

A share in those lines is rounded half up on the exact ratio (`23/40` reads
58%).

### Structured results

`PropertyRunner::run()` returns one of a closed `PropertyResult` hierarchy —
impossible data combinations are not representable, and every failing outcome
carries the engine's own exception type with the established message format:

| Result | Meaning | Carries |
|---|---|---|
| `Passed` | Every check completed, every coverage requirement held | `RunStatistics` |
| `Falsified` | A random run failed; the counterexample is shrunk | `PropertyViolationException` → `CounterExample` |
| `GaveUp` | The discard budget — or the skip budget — was exhausted before `runs` checks; `GaveUpException::$exhaustedBySkips` says which, and the message advises accordingly | `GaveUpException`, `RunStatistics` |
| `CoverageFailed` | Every run passed but a `Classify::cover()` requirement was missed | `CoverageViolationException`, `RunStatistics` |
| `DeadlineExceeded` | A single run overran `timeoutMs` | `DeadlineExceededException` |
| `TimeBudgetExceeded` | The random phase overran `budgetMs` | `TimeBudgetExceededException`, `RunStatistics` |
| `GenerationFailed` | A generator could not produce a valid value | `GenerationExhaustedException` |
| `ExampleFailed` | An explicit example failed (examples run first, unshrunk) | `ExampleViolationException` |
| `RegressionFailed` | A recorded corpus entry still fails | `RegressionViolationException` |
| `PathFailed` | The run falsified the property but could not follow the pinned shrink `path` | `PathViolationException` |

Configuration errors (`runs < 1`, a missing generator, mismatched parameter
names) remain exceptions — they are programmer errors, not verdicts about the
property.

A generator that throws while drawing an input (a bug in a `Gen::map()` or
`flatMap()` closure, a constructor rejecting a drawn value) is not a verdict
either: the body never ran on that input. `run()` throws
`GenerationErrorException` — `$propertyName`, `$seed` and the 1-based
`$attempt` that reproduce it, the generator's own exception as
`getPrevious()`. Running again with that seed draws the same inputs.
`GenerationExhaustedException` keeps its `GenerationFailed` result.

Every exception the engine reports — the ten carried by the results above,
plus `GenerationExhaustedException` and
`StateMachine\PostconditionViolationException` when they surface from a body,
and `GenerationErrorException` —
implements the empty marker `PropertyTestingException` (a `\Throwable`), so a
harness can `catch (PropertyTestingException $e)` for "anything this package
said" without enumerating the types. Each still extends `\RuntimeException`.

`RunStatistics` exposes the raw phase counters (attempts, discards, skips,
checks, per-label classification counts, `tabulate()` tables, the enumerated
domain size or why enumeration declined, the `SearchReport`, the explicit
examples `Assume` discarded) so a reporter can
print a distribution table or a discard warning — the engine itself never
formats framework output.

Serialization: every result survives native `serialize()` when captured stack
traces carry no argument values (`zend.exception_ignore_args=1`); the portable
machine format is `CounterExample::toArray()` / `toJson()`. Its keys are
frozen (compatibility policy, point 4): `seed`, `runsBeforeFailure`,
`originalArguments`, `shrunkArguments`, `shrinkSteps`, `shrinkTrials`, `path`,
`failure` (`{type, message}` or null), `discards`, `skips`, `edgeCases`,
`originalNotes`, `shrunkNotes`, `replays`, `passedOnReplay`.
`CounterExample::$shrinkErrors` — why some node's shrink candidates ran out
early, as `Class: message`, each distinct one once, at most ten — is a property
only, outside the frozen array and the message: a user-written `Shrinkable` (or
a `Gen::map()` refusing a smaller value) that throws while listing candidates is
treated as having no more of them, and this is where "it did not shrink" gets
its reason. So
are those of `DistributionReport::toArray()`: `attempts`, `discards`,
`discardPercent`, `skips`, `checks`, `coverageAssessed`, `labels` (each
`{label, count, percent, required, met}`), plus `tables` when the run
tabulated and `exhaustive` when it asked to enumerate. A key may be added at
the end in a minor; none is renamed or removed short of a major.

### Generators

All factories live on the `Gen` facade; each returns an implementation of
`ArbitraryInterface` whose `generate(Random)` yields a `Shrinkable` — the value
plus a lazy tree of smaller candidates, so transformed generators shrink
through their source domain.

| Factory | Produces | Shrinks |
|---|---|---|
| `Gen::int()` | `IntArbitrary`, `PHP_INT_MIN..PHP_INT_MAX` | toward `0` |
| `Gen::intBetween($min, $max)` | `IntArbitrary`, `[$min, $max]` | toward `0`, clamped to range |
| `Gen::intPositive()` | `IntArbitrary`, `1..PHP_INT_MAX` | toward `1` |
| `Gen::float()` | `FloatArbitrary`, `[0.0, 1.0)` | toward `0.0` |
| `Gen::floatBetween($min, $max)` | `FloatArbitrary`, `[$min, $max)` — `$max` itself is never drawn; `floatBetween($x, $x)` is the one value `$x` | toward the point of `[$min, $max)` nearest to `0.0`: `0.0` when the range holds it, `$min` above zero, the largest float under `$max` at or below zero — never `$max` |
| `Gen::bool()` | `BoolArbitrary`, `true` / `false` | `true` -> `false` |
| `Gen::string()` | `StringArbitrary`, Unicode, length 0..100 — half the characters ASCII printable, a tenth troublemakers (quotes, backslash, combining marks, zero-width joiner, right-to-left override, byte order mark, astral emoji, …), a tenth Latin-1/Latin Extended, a tenth the rest of the BMP, a fifth uniform over U+0001..U+10FFFF | toward `''`, then by removing blocks of characters from any position (down to single ones), then each character toward `a` |
| `Gen::stringAscii()` | `StringArbitrary`, printable ASCII, length 0..100 | toward `''`, then by length, then each character toward `a` |
| `Gen::stringOf($minLength, $maxLength)` | `StringArbitrary`, Unicode, bounded length (`0..100` by default, like `stringFrom` and `bytes`) | toward `''`, then by removing blocks of characters from any position (down to single ones), then each character toward `a` |
| `Gen::stringFrom($alphabet, $minLength, $maxLength)` | `CharsetStringArbitrary`, characters from a fixed alphabet (multibyte OK) | toward `''`, then by length, then each character toward the first alphabet character |
| `Gen::bytes($minLength, $maxLength)` | `BytesArbitrary`, raw byte strings (bytes 0..255) | toward `''`, then by length, then each byte toward `"\x00"` |
| `Gen::naughtyString()` | `OneOfArbitrary` over a curated list of whole string values that break text-handling code: empty and whitespace-only, a trailing newline (`"a\n"` passes `/^[a-z]+$/`), NUL and control bytes, numeric-looking text (`"0"`, `"1e309"`, one past `PHP_INT_MAX`), `"null"`/`"true"`, quotes and escapes, SQL/markup/template/format-string/shell/header injection shapes, path traversal, Unicode normalisation/case/direction/homoglyph traps, invalid UTF-8, lengths past 256/1024/65535. Finite, so `exhaustive: true` walks every entry | through the entries listed before it, simplest first |
| `Gen::mixed($maxDepth = 2)` | a value of any PHP type, for code that takes `mixed` and must narrow it: `null`, booleans, the whole int range, floats (finite and `NAN`/`±INF`/`-0.0`), Unicode strings, `DateTimeImmutable`, and nested lists, string- and int-keyed arrays, `stdClass` and `ArrayObject` up to `$maxDepth`. No closures, anonymous classes, resources or enums (add enums with `frequency()` + `enum()`). A counterexample holding an object is stored in the corpus as a seed entry | to `null`, `false`, `0`, `''`, `[]` first, then through its own tree; a nested value to the plain value it wraps |
| `Gen::arrayOf($element, $minSize, $maxSize)` | `ArrayArbitrary`, lists of `$element`, size 0..100 by default | toward `[]`, then by removing blocks of elements from any position (down to single ones), then each element |
| `Gen::nonEmptyArrayOf($element, $maxSize)` | `ArrayArbitrary`, non-empty lists | by length (never below 1), then each element |
| `Gen::uniqueArrayOf($element, $minSize, $maxSize, $by)` | `UniqueArrayArbitrary`, lists of pairwise-distinct elements — strict `===` on the values (so `NAN` is never equal to itself and may appear more than once, and objects are distinct unless the same instance), or, with `by: fn ($v) => $v->id`, on the `int\|string` key the closure returns; a key of any other type is refused at generation time | like `arrayOf`, but element candidates colliding with another element (or key) are skipped |
| `Gen::subset($values, $minSize, $maxSize)` | `SubsetArbitrary`, subsets of a fixed ordered set — distinct members of `$values` in source order; duplicates in the source are rejected | size first (toward the empty set), then each kept element toward earlier source positions — the minimal subset is a short prefix |
| `Gen::dictOf($key, $value, $minSize, $maxSize)` | `DictionaryArbitrary`, maps with distinct keys from `$key` (int/string) and values from `$value`, size 0..100 by default; a string key that PHP would store as an integer (`"0"`, `"12"`, `"-3"`) is redrawn like a collision, so the map stays `array<string, T>` — a key generator producing only such strings yields `[]` (or throws for `$minSize > 0`) | toward `[]`, then by size, then each value (keys fixed) |
| `Gen::record($shape)` | `RecordArbitrary`, fixed-shape map `['field' => $arb, ...]` | each field via its arbitrary, key set fixed |
| `Gen::elements($array)` | `OneOfArbitrary`, one value from an array (array form of `oneOf`, and it rejects arbitraries the same way) | toward earlier-listed distinct values |
| `Gen::enum(SomeEnum::class)` | `OneOfArbitrary` over the enum's cases | toward earlier-declared cases (declare simpler cases first) |
| `Gen::constant($value)` | `ConstantArbitrary`, always `$value` | does not shrink |
| `Gen::withEdgeCases($inner, ...$edgeCases)` | `EdgeCasedArbitrary`, `$inner` with author-supplied boundary values: one draw in five is one of them; stays on under `EdgeCases::None`, and leaves `$inner`'s sequence for a seed untouched | through the edge values first, in the listed order (put the preferred minimum first), then the inner tree; an edge value shrinks to the ones listed before it |
| `Gen::composite($body)` | `CompositeArbitrary`, a value built by a body that draws dependent values through a `Draw` — see [Composite generators](#composite-generators-gencomposite) | the draws, earliest first: one draw replaced by a candidate of its own tree, later draws re-drawn through the new range |
| `Gen::randomEngine()` / `Gen::randomizer()` | `RandomEngineArbitrary`, a `Random\Engine` (or a `Random\Randomizer` over one) whose randomness rides the draw tape — see [Shrinkable randomness](#shrinkable-randomness-genrandomengine) | the tape: each engine call is a `draw#N` of eight bytes shrinking toward `"\0"` |
| `Gen::char()` | `StringArbitrary`, a single printable ASCII character | toward `a` |
| `Gen::uuid()` | `UuidArbitrary`, RFC 4122 v4 UUID strings | does not shrink |
| `Gen::datetime($min, $max)` | `DateTimeArbitrary`, UTC `DateTimeImmutable` with microsecond precision, in `[$min, $max]` (fractions kept) | toward the Unix epoch through an integer ladder, clamped |
| `Gen::floatSpecial()` | `OneOfArbitrary` over `NAN`, `±INF`, `-0.0` and the float representation edges | toward earlier-listed specials |
| `Gen::intRange($min, $max)` | `FlatMappedArbitrary`, ordered pairs `[lo, hi]` with `lo <= hi` | both bounds shrink, order always holds |
| `Gen::recursive($leaf, $wrap, $maxDepth)` | bounded recursive structures: `$wrap` lifts the previous level's arbitrary | within the branch that generated the value |
| `Gen::oneOf(...$values)` | `OneOfArbitrary`, one of the given values — values, not generators: an arbitrary among them is rejected (use `frequency()` to pick between generators) | toward earlier-listed distinct values (put simpler values first) |
| `Gen::nullable($inner)` | `NullableArbitrary`, `null` or an `$inner` value (typed `T\|null` for psalm) | prefers `null`, then the inner tree |
| `Gen::map($inner, $map)` | `MappedArbitrary`, `$inner` transformed by `$map` | through the inner tree, re-applying `$map` |
| `Gen::flatMap($inner, $flatMap)` | `FlatMappedArbitrary`, dependent generator returned by `$flatMap($innerValue)` | source value first (dependent value regenerated), then the dependent tree |
| `Gen::filter($inner, $predicate)` | `FilteredArbitrary`, `$inner` values satisfying `$predicate` (throws `GenerationExhaustedException` after 100 rejected draws — never yields an out-of-domain value) | inner tree, pruning candidates that fail the predicate |
| `Gen::tuple(...$elements)` | `TupleArbitrary`, fixed-arity tuple, one value per element | each position via its element, arity fixed |
| `Gen::pair($first, $second)` / `Gen::triple($first, $second, $third)` | `TupleArbitrary` of two / three elements, typed for psalm as `array{A, B}` / `array{A, B, C}` — the same values and shrinks as the tuple | each position via its element |
| `Gen::frequency($pairs)` | `FrequencyArbitrary`, weighted choice over `[weight, arbitrary]` pairs | within the branch that generated the value |
| `Gen::anyOf(...$generators)` | `FrequencyArbitrary` with every weight 1: an equal-weight choice between **generators** (where `oneOf` picks between values) — the same sequence as the equivalent `frequency` | within the branch that generated the value |
| `Gen::ipv4()` | IPv4 dotted-quad strings | each octet toward `0` |
| `Gen::ipv6()` | IPv6 addresses in the canonical RFC 5952 text form (lowercase, no leading zeros, longest zero run compressed to `::`) | each group toward `0`, ending at `::` |
| `Gen::email()` | `local@label.tld` addresses | toward the shortest local/label and first TLD |
| `Gen::url()` | `http(s)://host.tld[/path]` URLs | toward `http://a.com` |
| `Gen::json($maxDepth)` | a JSON-encodable value (null/bool/int/float/string/list/object) | within the generated structure |
| `Gen::jsonString($maxDepth)` | the `json_encode` text of `Gen::json()` | through the value's tree |
| `Gen::regex($pattern)` / `Gen::stringMatching($pattern)` | strings matching a regex subset (compiled to combinators), written **without delimiters** — `Gen::regex('[a-z]{3,6}')`, not `'/[a-z]{3,6}/'`; `.` and a negated class draw from printable ASCII (`0x20`..`0x7E`, never a newline); POSIX classes inside a class (`[[:alpha:]_]`, `[[:^digit:]]`) are the ASCII characters PCRE matches for them, an unknown name throws | shorter/simpler matches (via the compiled trees) |
| `Gen::commands($initialModel, $commandGenerators, $minLength, $maxLength)` | `CommandSequenceArbitrary`, valid command sequences for stateful testing | drops command blocks, then simplifies each command |
| `Gen::rules($machine, $minLength, $maxLength)` | `RuleSequence` over a rule-based machine class (`#[Rule]`/`#[Precondition]`/`#[Invariant]` methods) — see [Rule-based machines](#rule-based-machines-genrules) | like `commands`: drops steps, then simplifies each step's arguments |
| `Gen::swarm($arbitrary)` | `SwarmArbitrary`, swarm testing: each case may use only a non-empty subset of the wrapped choice generator's variants (`oneOf`, `elements`, `frequency`, `commands`, `rules`) | inside the subset the case came from — never widening back to the full alphabet |
| `Gen::forClass($class, $overrides)` | `ClassArbitrary`, instances built from what the constructor declares (an enum, `DateTimeImmutable`, `Random\Engine` and `Random\Randomizer` without overrides are `enum()`, `datetime()`, `randomEngine()`, `randomizer()`, as they are for a parameter) — a [`#[Generate]`](#generators-on-the-parameter-generate) attribute on the parameter, then the docblock psalm type when there is one (`int<0, 100>`, `float<0.0, 1.0>`, `array-key`, `scalar`, `non-empty-string`, `numeric-string`, `lowercase-string`, `non-falsy-string`, `list<LineItem>`, `array{id: int, name?: string}`, `Status\|null`, `'a'\|'b'`; class names resolve through the file's namespace and `use` imports), the native type otherwise. Three spellings are read: `@psalm-param`/`@phpstan-param` win over `@param`, and a `@var` (`@psalm-var`) on the promoted property itself is read when the constructor docblock says nothing about it. A native `float` means `floatBetween(-1e6, 1e6)`. Anything unreadable — a bare `array`, `mixed`, a native union, a docblock type outside the subset, an unknown class name (named in the message) — throws instead of guessing, an override naming no parameter too. A union of enum case literals (`@param Status::A\|Status::B`) is not in the subset: it falls back to the native enum type and draws every case, so narrow it with an override (`'status' => Gen::elements([Status::A, Status::B])`). `Gen::forClass($class, skipInvalid: true)` discards and redraws an argument set a constructor refuses — the outer one and every nested class-typed parameter's — instead of failing the run (`GenerationExhaustedException` after 100 refusals in a row) | through the generated arguments, rebuilding the instance |
| `Gen::forParameters($function, $overrides, derive: true)` | not an arbitrary but a map: `array<string, ArbitraryInterface>` for the parameters of a `ReflectionFunctionAbstract` (method or closure), by name in signature order — the `forClass` rules applied to any signature; overrides may be partial, the rest is derived; anything unreadable throws naming the function and the parameter. `derive: false` reads only overrides and `#[Generate]` and refuses a parameter with neither | each entry shrinks through its own generator |

A size or length bound may be `0` (`arrayOf($g, 0, 0)` is always `[]`), so a
dependent `flatMap(intBetween(0, 3), fn ($n) => arrayOf($g, 0, $n))` works for
`$n = 0`. A refused range names the factory and the values it got:
`Gen::arrayOf(): minSize must be less than or equal to maxSize, got 3 and 0`.

### Generators on the parameter: `#[Generate]`

A parameter can carry its generator itself. `Gen::forParameters()` and
`Gen::forClass()` read it after an override and before the docblock and the
native type, so it reaches every adapter's signature-driven mode:

```php
use Rasuvaeff\PropertyTesting\Arbitrary\IntArbitrary;
use Rasuvaeff\PropertyTesting\Generate;

public function delayStaysWithinCap(
    #[Generate(new IntArbitrary(0, 10_000))]
    int $base,
    #[Generate([Generators::class, 'email'])]
    string $to,
): void {}
```

The argument is either an arbitrary built with `new` or a reference to a static
factory that returns one: a method name of the declaring class,
`'Class::method'`, `[Class::class, 'method']`, or an invokable object. An
attribute argument is a constant expression, so `Gen::*` calls cannot appear in
it, and on PHP 8.2–8.4 neither can a closure:

| Expressible with `new` | Needs a factory reference |
|---|---|
| `IntArbitrary`, `FloatArbitrary`, `BoolArbitrary`, `StringArbitrary`, `CharsetStringArbitrary`, `BytesArbitrary`, `UuidArbitrary`, `DateTimeArbitrary` | `Gen::map()`, `filter()`, `flatMap()`, `composite()` — they take a closure |
| `ArrayArbitrary`, `DictionaryArbitrary`, `TupleArbitrary`, `RecordArbitrary`, `SubsetArbitrary`, `NullableArbitrary`, nested: `new ArrayArbitrary(new IntArbitrary(0, 9), 1, 10)` | `Gen::email()`, `url()`, `json()`, `jsonString()`, `intRange()`, `randomizer()` — built on `map()` |
| `OneOfArbitrary` (`Gen::elements()`, `oneOf()`, `enum()` — `new OneOfArbitrary(Status::A, Status::B)`), `ConstantArbitrary`, `FrequencyArbitrary` | `Gen::regex()`, `stringMatching()`, `recursive()` |
| `ClassArbitrary` (`Gen::forClass()`) | dependent parameters — one attribute sees one parameter |

The attribute is exact: it wins over a docblock it disagrees with (and stands in
for one this cannot read), and a nullable parameter is not made nullable on top
of it. On a variadic it counts as the override. Everything that can be wrong
with it — constructor arguments the arbitrary rejects, a reference that is not
a static factory, a factory returning something else — is an exception naming
the parameter.

`Generate` belongs to test code. `Gen::forClass()` reads it on any constructor,
but a production class carrying it would depend on this package at runtime.

Numeric generators (`int*`, `float*`) are **boundary-biased**: roughly one draw in
five returns an in-range edge value (`0`, `±1`, `min`, `max` for ints; `0.0` or
`min` for floats), where bugs cluster, instead of a uniform one. The string
generators (`string`, `stringAscii`, `stringOf`, `char`) do the same about one
draw in ten: `''`, `' '`, `'0'`, and for the Unicode ones `"\n"`, `"a\n"` and a
decomposed `é` — only those that fit the length range. `stringFrom` and `bytes`
are not biased: their alphabet is the caller's. Shrinking is
unaffected. When the edges are exactly what a property cannot use — a body that
discards `0`, a range end that violates a precondition — `edgeCases:
EdgeCases::None` generates uniformly instead of spending one run in five on a
value the property throws away.

Sized generators guarantee their **minimum**: `uniqueArrayOf`/`dictOf` (distinct
elements/keys) and `commands` (applicable steps) may fall short of the *drawn*
size when the value space runs out, but never fall below `$min` — an unreachable
minimum throws `GenerationExhaustedException` rather than hand the property a too-small
value.

`Random` wraps an object-scoped MT19937 engine: two instances with the same
seed produce identical sequences regardless of other random calls in the
process — that is what makes reported seeds reproducible. Do not use generated
values for cryptography.

### Swarm testing (`Gen::swarm`)

Uniform draws from the full alphabet make every case look like every other one:
a hundred draws from `oneOf('push', 'pop', 'flush')` almost surely contain all
three, so the bugs that need an operation to be *absent* are practically
unreachable. `Gen::swarm()` restricts a choice generator to a random, non-empty
subset of its variants for each generated case — Groce et al., *Swarm Testing*
(ISSTA 2012):

```php
Gen::swarm(Gen::oneOf('push', 'pop', 'flush'));   // one case sees, say, only 'pop' and 'flush'
Gen::swarm(Gen::commands($model, $commands));   // one sequence uses a subset of the commands
Gen::swarm(Gen::rules(QueueMachine::class));    // one sequence uses a subset of the #[Rule] methods
```

It accepts the choice generators — `Gen::oneOf()`, `Gen::elements()`,
`Gen::frequency()`, `Gen::commands()`, `Gen::rules()` — and any `Swarmable` of
your own;
anything else throws. Surviving `frequency` branches keep their weights, so a
branch that was twice as likely as its neighbour still is.

Shrinking stays inside the subset the case came from: a counterexample found
without `flush` never shrinks into one containing it, which is what keeps such a
finding reproducible at all. Two consequences worth knowing:

- the subset is drawn once per generated value, so wrap the generator whose
  scope you mean. `swarm(commands(...))` restricts a whole sequence;
  `arrayOf(swarm(oneOf(...)))` redraws per element, which is noise rather than
  swarm testing;
- the counterexample reports the value, not the subset it was drawn from. Seed
  replay reproduces both.

For `Gen::rules()` a variant is a `#[Rule]` method, in declaration order: a rule
with parameters is kept or dropped whole. Preconditions are checked when the
sequence runs, not when it is drawn, so a subset of guarded rules alone yields
steps that the run then skips.

A machine that drives its whole lifecycle through one rule with an enum
parameter gains nothing from that — one rule is one variant, kept every time.
Mark the rule `#[Rule(perCase: true)]` and the swarm counts it as one variant
per case of that enum, in `cases()` order, so a sequence can leave transitions
out ("an order that is never cancelled"). Its other parameters are still drawn.
The flag changes the swarm alone: without `swarm()` the same seed draws the same
sequence with or without it, so stored counterexamples keep replaying. The rule
must take exactly one enum parameter (not nullable, not in a union, with at
least one case) and no override for it; anything else is refused when
`Gen::rules()` reads the machine.

```php
#[Rule(perCase: true)]
public function transition(OrderTransition $to): void { /* ... */ }

Gen::swarm(Gen::rules(OrderMachine::class)); // some sequences never Cancel, some never Ship
```

A swarm over `Gen::commands()` or `Gen::rules()` with a non-zero `$minLength` can leave a case
with no applicable command; that throws `GenerationExhaustedException`, exactly as an
unrestricted generator starved by its model does.

### Dependent generators (`flatMap`)

When one input's domain depends on another — a list plus a valid index into it,
a size plus a payload of that size — `Gen::flatMap()` feeds each generated value
into a closure that returns the arbitrary for the final value. Unlike an
`Assume::that()` guard, no runs are discarded, and both levels shrink:

```php
Gen::flatMap(
    Gen::nonEmptyArrayOf(Gen::int()),
    static fn(array $items): ArbitraryInterface => Gen::tuple(
        Gen::constant($items),
        Gen::intBetween(0, count($items) - 1), // always a valid index
    ),
);
```

### Composite generators (`Gen::composite`)

A reusable generator for several dependent values, without nesting `flatMap`
one level to the right per dependency: the body draws everything it needs
through a `Draw` and returns what it built, and the result is an ordinary
`ArbitraryInterface` — it composes with `map`, `arrayOf`, a provider:

```php
$interval = Gen::composite(static fn (Draw $d): Interval => new Interval(
    $min = $d->draw(Gen::datetime()),
    $d->draw(Gen::datetime(min: $min)),   // sees the prior draw
));
```

Shrinking works on the draws, earliest first: a candidate re-executes the body
with one draw replaced by a smaller one; a draw that follows it is re-drawn
from a stream of its own position — the same value as before when its
generator did not change, a fresh one through the new range when it did (a
`max` above a shrunk `min`). A body that throws an `Exception` for a smaller
draw refuses that candidate, the way a validating constructor refuses a value
under `map`; an `Error` propagates. The body sees no randomness other than
what it draws, so every candidate is a pure function of the tape. The descent
is capped at the same depth in-body draws are (1000 accepted steps).

### In-body draws (`Gen::draw`)

When several dependent values make nested `flatMap` awkward, draw them inside
the property body with `Gen::draw()` — valid only while the runner executes a
body (anywhere else it throws). Drawn values are recorded on a replay tape,
shrunk like extra parameters, and reported as `draw#1`, `draw#2`, ... in the
counterexample. With draws present, accepted shrink steps are capped (1000 by
default; an explicit `maxShrinks` wins) to guarantee termination.

### Notes on the counterexample (`Gen::note`)

A value the body computed — the parsed form of a string, the delay a backoff
chose, the index a search landed on — is invisible in a counterexample unless
the assertion message carries it. `Gen::note('encoded', $encoded)` attaches it
to the current run; the counterexample carries the notes of the original
failing run and of the minimised one (`CounterExample::$originalNotes` /
`$shrunkNotes`), and the failure message renders the minimised run's after the
arguments:

```
  Shrunk:   s="a" (2 shrink step(s), 5 trial(s))
  Notes:    encoded="YQ=="
```

A passing run's notes are dropped, so the cost is one array per run. Notes
are not labels: `Classify` aggregates over the run set, a note belongs to one
run. Outside a run `Gen::note()` throws, like `Gen::draw()`.

### Shrinkable randomness (`Gen::randomEngine`)

Code that takes a `Random\Randomizer` — jittered backoff, shuffles, weighted
picks — can be property-tested with a drawn seed, but a seed reproduces a
failure without shrinking it. `Gen::randomEngine()` yields a `Random\Engine`
whose every `generate()` is one in-body draw of eight bytes: the random
decisions behind a failure are recorded on the tape, replayed by position, and
shrunk toward `"\0"` — which `getInt($min, $max)` maps to `$min` and
`shuffleArray()` to a near-identity permutation. `Gen::randomizer()` wraps it
in the native `Randomizer`, and `Gen::forParameters()` derives both from a
`Random\Engine` / `Random\Randomizer` parameter type:

```php
static function (int $attempt, \Random\Randomizer $randomizer): void {
    $delay = (new JitteredBackoff($randomizer))->delayMs($attempt);

    Assert::true($delay <= 60_000);
}
```

Each engine call is a tape position, so the descent is bounded like every
in-body draw; a body consuming thousands of random values per run shrinks
only as far as that cap allows. Valid only inside a run.

### Discarding runs (`Assume`)

`Assume::that($condition)` discards the current attempt when a precondition
does not hold — the attempt is neither a failure nor a successful check, and
`runs` still means successful checks. Retries stop at `maxDiscards` (default
`runs * 10`), failing with a structured `GaveUpException`. Construct valid
inputs (`flatMap`/`draw`) instead of discarding broadly.

An explicit example the body discards still passes, but it checked nothing:
`RunStatistics::$discardedExamples` counts them and both adapters warn —
after a precondition moves, a pinned case can silently stop pinning anything.

Environmental skips — a skipped body or lifecycle hook — are counted and
budgeted separately: they say nothing about the input, so exhausting their
budget reports the environment rather than the generators. Their implicit
budget is `runs`, not `runs * 10`; an explicit `maxDiscards` governs both.

### Distribution (`Classify`)

`Classify::label()` / `Classify::when()` tally labels per run;
`Classify::cover($condition, $label, $minPercent)` turns the tally into a hard
requirement — a passing property whose label coverage falls short fails with
`CoverageFailed`. The threshold belongs to the label: covering the same label
twice in one run with different percentages leaves the last one standing. The counts come back on `RunStatistics::$classifications`;
printing a distribution report is the adapter's job.

The same contents are available as data, without parsing the printed line:
`PropertyFinished::$distribution` carries a `DistributionReport` — every label
as a `LabelShare` (count, share, and the `cover()` threshold it was registered
with), `discardPercent()`, `unmetRequirements()` and `toArray()` for telemetry.
Two denominators, named apart: label shares are over the successful checks (a
discard never dilutes them), the discard share is over the attempts. A label
that was required and never occurred is reported with a count of zero rather
than omitted, and `coverageAssessed` is false when the run ended before the
check loop completed, so a report never implies a coverage verdict the run
never reached. A
falsified run carries no distribution — it stops at the counterexample.

`Classify::tabulate($table, $tags)` is the observability half of the split:
per-run *categories* a run may belong to several of at once — `'payload'` ×
`'small'`/`'large'`, `'features'` × `['compressed', 'retried']` — aggregated
per table on the same report (`DistributionReport::$tables`, one `LabelShare`
per tag) together with the pairwise intersections of tags hit together
(`$intersections`, keyed `tagA & tagB`). No gate: `cover()` stays the one
enforcement tool. `toArray()` adds a `tables` key only when a run tabulated.

### Configuration

`PropertyConfig` carries every knob the engine understands — the runner reads
no environment:

| Field | Default | Meaning |
|---|---|---|
| `runs` | 100 | Successful checks to complete (discards do not count) |
| `seed` | `null` | Random-phase seed; null draws one (reported in failures) |
| `maxShrinks` | `null` | Cap on accepted shrink steps; 0 disables shrinking |
| `maxDiscards` | `null` | Cap for the discard budget **and** the skip budget when set. Left null the two differ: `runs * 10` for discards, `runs` for skips — a machine that cannot run the property does not need ten chances per check to say so |
| `timeoutMs` | `null` | Wall-clock deadline per single run → `DeadlineExceeded`. Measured when the run returns: it reports a run that overran, it does not interrupt a body that hangs. Shrink trials are not timed, and neither are discarded or skipped runs — a body that leaves through `Assume::that()` or a framework skip checked nothing, so it is not judged against the deadline |
| `budgetMs` | `null` | Wall-clock budget for the whole random phase → `TimeBudgetExceeded` |
| `shrink` | `null` | `ShrinkMode::Off` reports the counterexample as generated; null resolves to `Full` |
| `shrinkBudgetMs` | `null` | Wall-clock budget for the shrink descent; implies `ShrinkMode::Bounded` |
| `phases` | `null` | Stages to perform (`Phase::Examples`/`Corpus`/`Random`/`Shrink`); null runs all of them |
| `derandomize` | `false` | Derive an unset seed from the property id instead of drawing one |
| `edgeCases` | `EdgeCases::Mixin` | `None` turns off the numeric and string boundary bias, for properties the edges only cost runs |
| `path` | `null` | Replay a recorded shrink descent instead of searching for it; needs an explicit `seed` |
| `exhaustive` | `false` | Enumerate the whole parameter domain instead of sampling it, when every generator is `Enumerable` and the product fits `exhaustiveBudget` — see [Exhaustive mode](#exhaustive-mode) |
| `exhaustiveBudget` | `10_000` | The largest domain `exhaustive` walks; above it the phase samples and the report says why |
| `flakyReplays` | `2` | Re-executions of the minimised counterexample; one that passes marks it flaky — see [Flaky detection](#flaky-detection) |
| `phasesFromEnvironment` | `false` | Whether `phases` came from `PROPERTY_PHASES`; set by `Environment::config()`, decides how a set without `Random` treats a property with no examples (see the phase rules) |
| `searchRuns` | `0` | Bodies the targeted search may execute after the random phase, for a body that reports a `Target` — see [Targeted search](#targeted-search-target) |

All three millisecond limits share one ceiling — `intdiv(PHP_INT_MAX, 2_000_000)`,
roughly 4.6e12 ms — because the runner scales them to nanoseconds; a larger value
is rejected rather than quietly ceasing to be a deadline.

### Exhaustive mode

For a small domain a random sample is a probability statement where a
guarantee is available and cheap: four statuses × six triggers is 24 inputs.
With `exhaustive: true` the random phase walks the whole parameter product —
first parameter slowest, each generator's own order (ints ascending, `oneOf`
as listed, `null` first) — when every parameter's generator implements
`Enumerable` with a finite domain and the product fits `exhaustiveBudget`. The
walk is seed-independent, `runs` is ignored in favour of the domain size, a
discarded input is skipped rather than resampled — the implicit ten-per-run
discard cap does not apply to a finite walk, an explicit `maxDiscards` does —
and a falsified input shrinks through its tree as usual. A walk that ends
without a single check (every input discarded, or a `filter()` that left
nothing) is `GenerationFailed`, not `Passed`; a `Classify::cover()` gate over
zero checks is unmet. A property without parameters is not walked: one empty
tuple is not a domain, so it samples `runs` times. In-body draws are not parameters: they stay
random inside each input, seeded as always.

`Gen::constant()`, `bool()`, `intBetween()` (and `int()`, at a size no budget
accepts), `elements()`/`enum()`/`oneOf()`, `nullable()`, `tuple()`,
`record()`, `map()`, `filter()` (an upper bound — the predicate is applied
while walking) and `withEdgeCases()` over enumerable sources are `Enumerable`.
`withEdgeCases()` walks its edge values the source does not already hold
first, in the listed order and each once (`===`), and counts them in its
domain size;
a wrapper over an unbounded source answers `domainSize(): null` and the mode
declines. When it declines — a parameter without a finite domain, or a domain
above the budget — the phase samples and `DistributionReport::$exhaustiveDeclined`
says which; when it walks, `$domainSize` says how many inputs it walked —
`RunStatistics::$declaredDomainSize` keeps what the generators declared, and
the diagnostics warn when a filter made the two differ. `toArray()` adds an
`exhaustive` key in either case, and none when the flag was off. Implement
`Enumerable` (`domainSize()` + `enumerate()`) on a custom arbitrary to join.

### Flaky detection

A falsified property stores its counterexample; if the body or the code under
test is nondeterministic — a clock, `mt_rand`, the order of an unordered map —
the next replay of the same input passes, the entry is pruned as healed, and
the suite oscillates. After the descent the runner re-executes the minimised
input `flakyReplays` times (2 by default, 0 disables): a replay that fails
again confirms the counterexample, one that passes (or discards) marks it
flaky — `CounterExample::isFlaky()`, `$passedOnReplay` naming the replay, and
a `Flaky:` line in the message pointing at nondeterminism rather than at the
input. The counterexample is still recorded; replays emit no events and are
charged to wall clock only.

### Targeted search (`Target`)

Some bugs live at an extreme — the longest delay, the deepest recursion, the
fullest queue — and uniform sampling reaches an extreme by luck. A body that
reports a score with `Target::maximize('delay', $delay)` (or `minimize`) gets,
with `searchRuns > 0`, a search phase after the random one: the best-scoring
inputs are kept in a pool, one is taken (better ones more often), one
parameter is regenerated and the rest kept, and the result is checked like
any other run — a better score joins the pool, a failure falsifies the
property. Labels take turns; every new best is a `TargetImproved` event with
the input that scored it, and the run's `SearchReport`
(`PropertyFinished::$search`, `RunStatistics::$search`) carries the
evaluations and, per label, the direction, the best score, the number of
improvements and how many stored inputs the search started from.

```php
static function (int $a, int $b, int $c): void {
    Target::maximize('sum', $a + $b + $c);

    Assert::true($a + $b + $c <= 2_900);   // 0.17% of the space
}
```

Measured over 100 seeds at the same total of 300 executions: 300 random runs
found that corner 52 times, 200 random plus 100 search runs 98 times. The
search moves at parameter granularity, so it finds extremes and corners; a
bug that needs one parameter tuned to within a few units of another (`|a - b|
< 3` over a wide range) it does not find more often than sampling, and a
score uncorrelated with the bug neither helps nor hurts. A label's direction
is fixed for the whole property; a non-finite score is refused at the call. A
property that targets nothing pays nothing and reports no search.

Pass a `Corpus` that also implements `SearchCorpus` — `FilesystemCorpus` and
`RedisCorpus` both do — and the pool is stored in a separate search document
(`<sha1(id)>.search.json`, the `:search` key) after the phase and recalled
before the next one, so the search resumes where it got to; entries recorded
under other parameter names, or a label the body now pushes the other way,
are ignored. The regression document and its recall/prune rules are untouched.

### Derandomized runs

An unset seed is drawn at random, so a property that fails for one input in
fifty fails in CI only sometimes. The corpus fixes that — but only *after* the
first failure is recorded. `derandomize: true` covers the other side of that
moment:

```php
new PropertyConfig(derandomize: true);   // the same id always selects the same inputs
```

The seed becomes a pure function of the property's id, so a bug found locally
reproduces in CI without waiting for a corpus entry to exist, and a passing
property keeps a stable input distribution — which is what makes distribution
numbers comparable between commits. An explicit `seed` always wins over the
flag. The seed→values mapping is untouched: this changes which seed a run
picks, never what that seed produces.

### Replaying a shrink path

A descent spends most of its work on candidates it rejects: the engine's own
smallest integer property accepts nine steps after trying thirty-nine. The
accepted steps are the last line of the falsification message — and the same
value is on the counterexample — so a rerun can follow them instead of searching
for them again:

```text
  Failure:  value>50
  Path:     value:2/value:2/value:4/value:4
```

```php
$counterExample->path;                    // 'value:2/value:2/value:4/value:4'

new PropertyConfig(seed: 1, path: 'value:2/value:2/value:4/value:4');
```

A run that shrank nothing has no path, and the line is omitted rather than
printed empty.

Each step names a node — a parameter, or an in-body draw under its `draw#N`
pseudo-name — and which candidate of that node's shrink enumeration was
accepted. The replay runs the body once per step rather than once per candidate.
It does not skip the random phase: reaching the failing run means executing the
runs before it, because a body can consume randomness through `Gen::draw()` and
discards depend on the body.

A path is a debugging aid, not a fixture. Its steps are indices into shrink
candidates, so editing a generator orphans it — that is what the regression
corpus is for. A path that no longer applies is reported as its own outcome
(`PathFailed`) naming the step that broke, never absorbed into a fresh search:
searching quietly would return a counterexample that looks exactly like a
successful replay. Configurations that would leave the path a no-op — no
explicit seed, a phase set without `Random` or `Shrink`, shrinking switched off, a
wall-clock shrink budget, a `maxShrinks` below the path's length, a malformed
path — are rejected at construction.

### Shrink modes and phases

`maxShrinks` caps the *accepted* steps, but the cost of a descent is in the
candidates it *tries* — on large collections that is easily more expensive than
the random phase that found the failure. Two knobs bound it from the other side:

```php
new PropertyConfig(shrink: ShrinkMode::Off);   // report the counterexample as generated
new PropertyConfig(shrinkBudgetMs: 500);       // descend for at most 500 ms, keep the best so far
```

A shrink budget is the one knob in this package that costs determinism: how far
the descent gets depends on how long the body takes, so the same seed can
minimise differently on a fast and a slow machine. It answers "the descent
hung", not "reproduce this exactly" — for the latter, pin the seed or rely on
the corpus.

The stages of a run are a set, not a fixed sequence:

```php
new PropertyConfig(phases: [Phase::Examples, Phase::Corpus]);  // fast pull-request gate
new PropertyConfig();                                          // every phase (the default)
```

| Rule | Behaviour |
|---|---|
| Empty phase set | `InvalidArgumentException` — a run with no phases has nothing to report |
| Phase set holding anything but a `Phase` | `InvalidArgumentException` — an unrecognised stage would simply not run, and the property would report green having checked nothing |
| Phase set without `Random` and without `Examples` | `InvalidArgumentException` — corpus replay and shrinking only revisit what a checking phase found, and on their own used to pass having checked nothing |
| Phase set without `Random` on a property with no examples | Depends on who chose the set. Pinned by the property (attribute, fluent call, `PropertyConfig` built directly): `InvalidArgumentException` naming the property, raised by `PropertyRunner::run()` before the run — it would pass having checked nothing. Dialled by `PROPERTY_PHASES` (`Environment::config()` sets `PropertyConfig::$phasesFromEnvironment`): no exception — a suite-wide dial must not break properties it was not aimed at — the run is `Passed` with zero checks and emits `PropertyNotExercised`, which adapters count into one summary line per test run (core prints nothing for it). A replayed corpus entry counts as exercising the property |
| Phase set without `Shrink` | Exactly `ShrinkMode::Off`; the stricter of the two knobs always wins |
| `Phase::Corpus` | Gates corpus **replay** only, and composes with `replayRegressions` as an AND; a fresh falsification is still recorded |
| Phase set without `Random` | Nothing is generated: honest zero statistics (`attempts: 0`, `checks: 0`) and coverage requirements dropped rather than assessed against an empty denominator. The result is `Passed` once the enabled earlier phases pass — a pinned example or a corpus entry that fails still reports its own failure. One exception to "nothing": a corpus **seed** entry replays a whole random phase (at least `runsBeforeFailure + 1` attempts, as many as it takes to reach the recorded failure) even without `Random` — that replay is what the entry is — and those attempts are not the random phase, so they do not appear in the zero statistics of the `Passed` that follows |

`PropertyDefinition` adds the identity (`id` keys events and the corpus),
display `name`, `generators`, `parameterNames`, fixed `examples` (positional
tuples run before the random phase, never shrunk), and `replayRegressions`
(adapters turn it off when the property pins its own seed).

The `PROPERTY_RUNS` / `PROPERTY_SEED` / `PROPERTY_VERBOSE` / `PROPERTY_DB`
environment variables are **adapter** conventions: the adapters read them and
resolve them into a `PropertyConfig` and a `Corpus`. What the engine ships is
the *meaning* of the values, so both adapters agree on it:
`EnvironmentOverrides::runs()` / `seed()` / `phases()` / `edgeCases()` /
`flag()` / `string()` / `count($variable, …)` parse a raw `getenv()` value (unset or empty → `null`, a
malformed one → `InvalidArgumentException` naming the variable), and
`CorpusFactory::fromDsn()` turns a `PROPERTY_DB` value into a corpus — a
directory path is a `FilesystemCorpus`, `redis://host[:port][/db][?prefix=key-prefix&timeout=seconds]`
(or `rediss://` for TLS) a `RedisCorpus` over `ext-redis` or predis, any other
scheme an error, the same instance for the same value within a process.
There is no helper that reads the variable for you — `fromDsn()` is the only
way in, so a harness cannot end up with a backend the DSN did not name.

The optional `timeout` query parameter sets the Redis connection timeout in
seconds (default `5.0`) for both Predis and ext-redis clients.

### Regression corpus

Pass a `Corpus` to `PropertyRunner::run()` and every falsification is recorded;
recorded failures replay **before** the random phase — one that still fails is
reported immediately (`RegressionFailed` for a values entry), one that no
longer fails is pruned. A seed replay that can neither reproduce the failure
nor pass — it gave up on discards, ran out of budget, missed a coverage gate,
timed out — is inconclusive: the entry is kept, the property goes on, and a
`CorpusReplayInconclusive` event says so (one machine's flaky replay used to
turn every machine sharing the corpus red). A prune that fails is a
`CorpusFailed`, not a `CorpusPruned`, and recording carries on. `FilesystemCorpus` checks its directory once per instance, on the first recall: missing is created, a regular file, an uncreatable path or a read-only directory is a `CorpusFailed` (operation `recall`) on that first property only — a corpus that can never be written used to stay silent until the first falsification; the outcome is unaffected. No corpus argument means no replay and no filesystem
access at all.

`FilesystemCorpus` is the built-in implementation: one small JSON file per
property (`<sha1(id)>.json`, at most 8 values entries and 2 seed entries,
oldest evicted; atomic, lock-serialised writes). The format is byte-compatible
with the corpus written by `rasuvaeff/property-testing` 2.8 — existing corpora
keep working after the migration. A write it cannot complete — the lock file
replaced by a symlink, the temp path occupied, a full disk, a failed rename, a
document held by another format version — throws, and the runner reports it
as a `CorpusFailed` event: `CorpusStored` is emitted only after the document
is on disk, never for a write that silently did nothing. The property's own
outcome is unaffected either way. An empty directory path is refused at
construction.

| Entry (`CorpusEntry`) | When | Replay |
|---|---|---|
| Values | Every minimised argument is representable as data (null/scalars/arrays/enum cases/byte strings) | One run with the exact recorded input |
| Seed | Objects, closures, or in-body `Gen::draw()` values in the counterexample | The whole random phase, re-run with that seed under the `EdgeCases` mode the failure was recorded with; fenced off by the sequence epoch |

A corpus is the only memory a property has between runs, and most
falsifications happen in CI — on a machine that is destroyed when the job ends.
Carrying it across runs takes three steps, each of which exists because of a
specific silent failure (a combined cache action does not save on a red job,
which is exactly when the corpus was written); the recipe and the traps are in
[The corpus as a CI artifact](https://rasuvaeff.github.io/property-testing-core/guide/regression-corpus#the-corpus-as-a-ci-artifact).

`RedisCorpus` is the shared alternative: the same document, in Redis instead of
a directory, so a failure found on a laptop replays in CI and a failure found in
CI replays on the next laptop. It takes a small client seam — `CorpusClient`,
with `PhpRedisCorpusClient` for `ext-redis` and `PredisCorpusClient` for predis
— and writes optimistically (read, compare-and-set, retry) rather than under a
lock, throwing after a few lost attempts. The runner turns that into a
`CorpusFailed` warning, never a failed property: a corpus is memory, not a
ledger, and failing a passing test run to record a counterexample would be the
wrong trade — but a `CorpusStored` for a write that never landed was a lie.

```php
$corpus = new RedisCorpus(new PhpRedisCorpusClient($redis));
```

A shared corpus is a shared value space — a values entry is generator output,
readable by anyone who can read that Redis.

Both backends also implement `SearchCorpus`, the adaptive example database of
[targeted search](#targeted-search-target): a separate document per property
holding the best-scoring inputs per `Target` label, replaced whole after each
search phase. It never mixes with the regression entries.

A values entry stores the failing input **verbatim**, so a corpus directory is
as sensitive as the data your generators produce. That is normally
uninteresting — random ints and strings — but a generator seeded from a
production fixture, or one that composes realistic personal or
credential-shaped data, writes exactly that to disk in plain JSON. Keep the
directory out of world-readable locations and out of published build
artifacts, and prefer synthesising such values inside the property body over
generating them, so the counterexample records the seed rather than the data.

### Property ids and closures (`PropertyId`)

The property id keys both the events a listener aggregates and the corpus
entry that replays yesterday's counterexample, so it has to name the same
property tomorrow. An adapter that derives it from a backtrace gets that for a
test method and loses it for a closure, because PHP has never had a stable
name for one:

```text
PHP 8.2–8.3  Suite::{closure}
PHP 8.4+     Suite::{closure:/app/tests/StackTest.php:19}
```

Before 8.4 every closure of a class collapses onto one id, so two properties in one
file overwrite each other's recorded counterexample; from 8.4 the id carries a
line number, so inserting a line above the property orphans the entry it
recorded yesterday. Nothing throws either way — the corpus simply stops
replaying the failure it exists to replay.

`PropertyId::unstableWarning($id)` returns the sentence to show for such an id,
or `null` when there is nothing to say. It is a diagnosis, not a fix: the engine
returns the text and the adapter prints it, because the engine never writes
anywhere itself. Adapters that let you name a property explicitly (the PHPUnit
adapter's `forAll($generators)->id($id)`) take the id you pass verbatim, which
is the fix.

### Events and listeners

Pass `PropertyListener` implementations to `PropertyRunner::run()` and observe
the whole lifecycle — this is how a console reporter, telemetry exporter, or
IDE integration attaches without any engine change:

| Event | Fired |
|---|---|
| `PropertyStarted` / `PropertyFinished` | Around the whole property (id, seed, runs / final failure or null) |
| `ExampleStarted` / `ExampleFinished` | Around each explicit example |
| `RunStarted` / `RunPassed` / `RunDiscarded` / `RunFailed` | Around each random run (arguments, draws, labels, elapsed time) |
| `ShrinkTried` / `ShrinkAccepted` | Per shrink candidate / per accepted step |
| `TargetImproved` | A passing run scored a new best on a `Target` label (label, direction, score, previous best, the input) — in the random phase or the search phase |
| `CorpusReplayed` / `CorpusPruned` / `CorpusStored` | Corpus activity; `CorpusStored` only after a confirmed write |
| `CorpusFailed` | The corpus threw (a Redis server down, a client error, a write that could not complete — `RedisCorpus` too, when its compare-and-set keeps losing or the document is another format version's —, a search document that could not be read or written); the property went on without it (after a failed prune, with it) |
| `CorpusReplayInconclusive` | A recorded seed replayed to neither a pass nor the failure (seed, the replay's result); the entry is kept |
| `PropertyNotExercised` | The property passed having checked nothing: `PROPERTY_PHASES` left out `Random`, it has no examples, no corpus entry replayed (`propertyId`, `reason` = `PropertyNotExercised::REASON_NO_EXAMPLES`). Emitted right before `PropertyFinished`; `DiagnosticLines::ofEvent()` returns null for it — adapters count these and print one summary line per test run |

Events carry engine data only — never framework types. A listener exception
aborts the run (an observer's failure is an infrastructure failure, not
something to hide), and a listener can never change a property's outcome. See
[`examples/custom_listeners.php`](examples/custom_listeners.php) for a console
reporter and a telemetry collector built purely on events.

### Deterministic time (`Clock`)

The runner measures deadlines and budgets through the `Clock` abstraction —
`MonotonicClock` (the default, `hrtime`-based) in production, a fake clock in
tests, injected via the `PropertyRunner` constructor. That is what makes
`timeoutMs`/`budgetMs` behaviour exactly testable.

### Writing your own arbitrary

Any value space is reachable by implementing `ArbitraryInterface` directly:
`generate(Random)` returns a `Shrinkable` — the drawn value plus a lazy tree of
smaller candidates, most aggressive first, each carrying its own subtree. Draw
randomness only through the injected `Random` (`int()`, `float()`, `bytes()`)
so seeded runs stay reproducible. `Shrinkable::leaf($value)` builds a terminal
node; `Shrinkable::of($value, $closure)` attaches lazily computed candidates;
`Shrinkable::map($fn)` transforms a whole tree. Keep every branch finite and
never yield a candidate equal to its parent — that is what guarantees shrinking
terminates.

### Stateful / model-based testing

Some bugs only surface across a *sequence* of operations. Implement `Command`
(`preCondition` / `nextState` / `run` / `postCondition` plus a `__toString`
label), generate valid sequences with `Gen::commands()`, and drive them with
`StateMachine::check()` inside the property body — a failed postcondition
throws `PostconditionViolationException` naming the step, and the failing
`CommandSequence` shrinks to the shortest sequence that still breaks:

```php
$definition = new PropertyDefinition(
    id: 'demo::stackBehavesLikeItsModel',
    name: 'stackBehavesLikeItsModel',
    generators: ['sequence' => Gen::commands([], [
        Gen::map(Gen::intBetween(0, 99), static fn(int $v): Command => new Push($v)),
        Gen::constant(new Pop()),
    ])],
    parameterNames: ['sequence'],
    config: new PropertyConfig(runs: 200),
);

$result = (new PropertyRunner())->run($definition, new CallableTrialExecutor(
    static function (CommandSequence $sequence): void {
        StateMachine::check($sequence, static fn(): Stack => new Stack());
    },
));
```

### Rule-based machines (`Gen::rules`)

`Command` stays the primitive for a machine whose model is a separate value.
For the common case — the model is a few fields — one class is enough:
`#[Rule]` methods are the steps (parameters drawn as a property's are, with
overrides from a `public static function <rule>Generators(): array` or the
method the attribute names), `#[Precondition('guard')]` names a bool method
that skips the step when false, and `#[Invariant]` methods run before the
first step and after every executed one. An exception is the failed
postcondition.

```php
final class QueueMachine
{
    private array $model = [];

    public function __construct(private readonly Queue $sut) {}

    #[Rule]
    public function enqueue(int $value): void
    {
        $this->sut->push($value);
        $this->model[] = $value;
    }

    #[Rule]
    #[Precondition('notEmpty')]
    public function dequeue(): void
    {
        Assert::same($this->sut->pop(), array_shift($this->model));
    }

    public function notEmpty(): bool { return $this->model !== []; }

    #[Invariant]
    public function sizeMatches(): void
    {
        Assert::same($this->sut->size(), count($this->model));
    }
}

// generators: ['sequence' => Gen::rules(QueueMachine::class, maxLength: 50)]
static function (RuleSequence $sequence): void {
    $sequence->run(static fn (): QueueMachine => new QueueMachine(new Queue()));
}
```

`RuleSequence::run()` builds a fresh machine from the factory every time — the
factory stays in the body, so the sequence is a plain value that renders as
its trace (`[enqueue(value: 0), enqueue(value: 1), dequeue()]`) and serializes
inside a result. Sequences are generated and shrunk exactly as `commands()`
sequences are: steps dropped, arguments simplified. A machine with no rule, a
rule that is not a public instance method, or a guard that does not exist is
refused by `Gen::rules()`, by name.

### Exporting a counterexample

`CounterExample` exposes `seed`, `runsBeforeFailure`, `originalArguments`,
`shrunkArguments`, `shrinkSteps`, `shrinkTrials`, `discards`, `skips`,
`originalNotes`/`shrunkNotes`, `replays`/`passedOnReplay` and the
underlying `failure`; `toArray()`/`toJson()` return a normalized machine-readable form,
and `toExamplesCode()` emits runnable PHP pinning the shrunk case as a
permanent example. A counterexample that cannot replay as an example — one
holding an unexportable object or in-body `Gen::draw()` values — throws a
`LogicException` instead of emitting broken code; replay those through the
seed.

`ValueRenderer::render($value)` produces the single-line human form used inside
counterexample messages (strings quoted and escaped, arrays and objects
summarised, recursion and depth bounded). Adapters reuse it so their verbose
output reads exactly like the failure message.

### Debugging generators

`Gen::sample($arb, $count, $seed)` eagerly generates values;
`Gen::sampleShrinks($arb, $seed)` shows one value plus its first shrink
candidates — the fastest way to check a custom arbitrary shrinks as intended.

## Compatibility policy

What a version number promises, so a minor upgrade is a decision you can make
without reading a diff.

| # | Subject | Promise |
|---|---|---|
| 1 | **Scope** | The public API is every type marked `@api`. `@internal` types are implementation and may change in any release, including a patch. |
| 2 | **Seed → values** | *Not* under SemVer. A minor may shift what a given seed generates; when it does, `FilesystemCorpus::SEQUENCE_EPOCH` is bumped in the same release and the change is named in the changelog, so seed entries recorded by an older epoch are dropped rather than replayed as a different input. Values entries survive every release. `CounterExample::$path` is a debugging aid, not a durable identifier: it indexes into shrink candidates, so editing a generator orphans it. |
| 3 | **Corpus format** | `FilesystemCorpus::FORMAT_VERSION` does not change within 1.x. The document grows only by optional fields, and a document written by any 0.x release (or by `rasuvaeff/property-testing` 2.8) stays readable. The Redis backend writes the byte-identical document. |
| 4 | **Message texts** | Human-readable exception and warning texts may be reworded in a minor, with the change named in the changelog. They are prose for a developer reading a red run, not a parsing surface. What *is* frozen is the machine-readable form: the keys of `CounterExample::toArray()`/`toJson()` and `DistributionReport::toArray()`, and the fields of every `@api` result and event. |
| 5 | **Events** | A new event type, or a new field at the end of an existing one, is a minor. Removing an event or a field, or reordering the sequence emitted for an existing outcome, is a major. New `PropertyResult` implementations are a minor — consumers must carry a default branch. |
| 6 | **Constructors** | Constructors of `@api` `final readonly` classes are append-only: new parameters carry defaults and go at the end, so positional construction keeps working. |
| 7 | **How data is reached** | Frozen as it stands, and it is not uniform: results, events and most exceptions expose public `readonly` properties, while `PropertyViolationException`, `ExampleViolationException`, `PathViolationException` and `RegressionViolationException` expose getters. Both styles stay. Unifying them would break every consumer for a cosmetic gain, and the split is at least stable — a type either has the field or the getter, never one that later becomes the other. |
| 8 | **The family** | The adapters (`-testo`, `-phpunit`) and `-names` require the engine with a caret range on the current major. A major here is a major there, and the engine is released first. |
| 9 | **PHP** | `8.2 - 8.6`, the same lower bound as Testo. Support for a newer PHP minor is a patch that widens the constraint; dropping a PHP version is a major. |

Point 2 is the one that has already bitten: 0.6.0 changed the distribution of
`Gen::string()` and bumped `SEQUENCE_EPOCH` to 2, 0.5.0 changed the order
of list shrink candidates, and 1.3.0 gave the string generators a boundary bias
and bumped `SEQUENCE_EPOCH` to 3. All three were minors, and both were correct — a
property-based engine that could never improve a generator's distribution
would be frozen at its first mistake. The corpus is what carries a regression
across such a change, which is why values entries are exempt and seed entries
are fenced.

## Security

The engine performs no I/O, SQL, shell, or network operations itself; the only
filesystem access is the opt-in `FilesystemCorpus`, and only when you pass it
to the runner. Random values come from PHP's MT19937 engine seeded by the
reported seed — a PRNG, not a CSPRNG; never use generated values for
cryptographic purposes, and treat seeds as reproducibility handles, not
secrets.

When you do enable the corpus, remember that it persists failing inputs as
plain JSON: see [Regression corpus](#regression-corpus) for what that means
for generators that can produce sensitive-looking data.

## Examples

See [examples/](examples/) for runnable scripts.

| Script | Shows | Needs server? |
|---|---|---|
| `basic.php` | a property that holds, one that is falsified, and tree-based shrinking | No |
| `generators.php` | `sample`, boundary bias, `uuid`, `datetime`, `dictOf`, `record`, `flatMap` | No |
| `standalone_runner.php` | driving the engine directly: `PropertyDefinition`, `CallableTrialExecutor`, structured `PropertyResult` | No |
| `for_class.php` | `Gen::forClass()` with and without psalm annotations, an override narrowing one parameter, and a validating constructor both ways | No |
| `swarm.php` | swarm testing over a choice generator and over `Gen::commands()`, and a shrink descent that stays inside its subset | No |
| `targeted_search.php` | a corner bug missed by 300 random runs and found by 200 random + 100 search runs climbing `Target::maximize()` | No |
| `rule_machine.php` | the rule-based stateful façade against a correct stack and a FIFO one, shrunk to the shortest witness | No |
| `custom_listeners.php` | a console reporter and a telemetry collector as pure `PropertyListener`s | No |
| `case-studies/regex-anchor.php` | a `$`-anchored validator accepting a trailing newline | No |
| `case-studies/saturating-minus.php` | subtraction producing a negative duration instead of saturating | No |
| `case-studies/backoff-cap.php` | jitter added after the cap, pushing the delay past it | No |
| `case-studies/hash-bucketing.php` | a rollout hash salted with the percentage, breaking monotonicity | No |
| `case-studies/faker-vs-property.php` | the same bug found with realistic and with shrinkable data — both falsify, only one minimises | No |

## Development

No PHP/Composer on the host. Run commands in Docker via the `composer:2` image:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## License

[BSD-3-Clause](LICENSE.md)
