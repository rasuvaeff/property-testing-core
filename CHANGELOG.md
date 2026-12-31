# Changelog

## Unreleased

- **Fixed:** the package analyses clean under Psalm >= 7.46, which reports a generic named without type arguments in a parameter, return or property declaration as `MissingTypeArguments`. `ArbitraryInterface`, `Shrinkable` and `Enumerable` now declare `mixed` as the default type argument (`@template TValue = mixed`), so the bare names — this package's own and the ones in consumers' docblocks — stay valid where the value type is irrelevant; `RegexCompiler::oneOf()` is typed `OneOfArbitrary<string>`, and `ArrayArbitrary` restates the signature of its rebuild callable, which Psalm >= 7.47 no longer infers. No runtime change.
- **Internal:** `PropertyRunner` is split into internal classes: shrinking, path replay, the corpus, the exhaustive walk, the target search and the check loop. Seeds, events, counterexamples and shrink paths are the same.

## 1.10.0 — 2026-12-20

- A property that pins a phase set without `Phase::Random` and declares no examples is refused by `PropertyRunner::run()` with an `InvalidArgumentException` naming it, before the run; it used to pass having checked nothing (#222).
- The same situation caused by `PROPERTY_PHASES` stays `Passed` with zero checks and emits the new `Event\PropertyNotExercised(propertyId, reason)` so adapters can print one summary line per test run; `DiagnosticLines::ofEvent()` returns null for it. The source is carried by the new optional `PropertyConfig::$phasesFromEnvironment` (default `false`), set by `Environment::config()`.
- `FilesystemCorpus` probes its directory once per instance on the first recall: a regular file, an uncreatable path or a read-only directory is reported as `CorpusFailed` (operation `recall`) instead of staying silent until the first falsification. The outcome is unchanged.

## 1.9.0 — 2026-12-20

Minor, not patch: some properties that used to pass now fail or warn, because they had checked nothing (#218, #219, #220).

- **Changed:** an exhaustive walk that ends without a single check — every input discarded by `Assume`, or a `Gen::filter()` that left nothing — is `GenerationFailed` (`produced no check (N discarded)`), not `Passed`. The implicit ten-per-run discard cap no longer ends a finite walk early (an explicit `maxDiscards` still applies). A `Classify::cover()` requirement over zero checks is unmet (it used to crash with a division by zero).
- **Changed:** a partially filtered walk reports what it walked: `RunStatistics::$domainSize` is the number of inputs enumerated, the new trailing `RunStatistics::$declaredDomainSize` what the generators declared, and `DiagnosticLines` warns `enumerated K input(s) of a declared domain of N` instead of claiming the whole domain. `DistributionReport::toArray()` is unchanged.
- **Changed:** `Gen::withEdgeCases()` under exhaustive mode walks its edge values the source does not hold first (declaration order, each once, `===`) and counts them in `domainSize()`. The sampled sequence for a seed is unchanged.
- **Changed:** `PropertyConfig` refuses a phase set with neither `Phase::Random` nor `Phase::Examples` (`[Phase::Shrink]`, `[Phase::Corpus]`): nothing would be checked.
- **Changed:** exhaustive mode on a property without parameters samples `runs` times instead of checking once.
- **Changed:** a corpus seed replay that neither reproduces the failure nor passes (gave up, time budget, coverage, deadline) is inconclusive: the entry is kept, the property continues, and the new `Event\CorpusReplayInconclusive` is emitted. It used to fail the property on every machine sharing the corpus.
- **Changed:** `CorpusPruned` is emitted only after a successful prune; a failed prune is a `CorpusFailed` and no longer stops recording new counterexamples.
- **Changed:** `RedisCorpus` throws when every compare-and-set attempt loses the race and when the key holds another format version's document — the runner reports `CorpusFailed`, where it used to announce `CorpusStored` for a write that never happened.
- **Added:** `DiagnosticLines::ofEvent()` and `DiagnosticListener` — always-on warnings for `CorpusFailed` (`corpus unavailable (<operation>): <reason>`) and `CorpusReplayInconclusive`, handed to an adapter's sink; the engine still never prints. Adapters wire it in their own releases.
- **Fixed:** the coverage gate and the distribution report share one formula (`count * 100 / checks`): a requirement met exactly (57/100 against 57.0) no longer fails on float rounding.
- **Fixed:** `Gen::regex()` treats `]` right after `[` or `[^` as a literal, as PCRE does: `[^]]` generates matching strings, `[]a]` compiles, `[]` and `[^]` are unterminated.
- **Fixed:** `Gen::forClass(..., skipInvalid: true)` reaches nested class-typed constructor parameters: a nested validating value object is redrawn instead of escaping as `GenerationErrorException`.
- **Fixed:** `PropertyFinished` is emitted before a `GenerationErrorException` is thrown, with the exception as `failure` and no distribution.
- **Fixed:** `ValueRenderer` renders `NAN`, `INF` and `-INF` without the PHP 8.5 coercion warning.
- **Fixed:** Redis DSN error messages quote the DSN without its query string or fragment: `?password=…` no longer reaches the CI log.
- `Classify::cover()` refuses a `NAN` threshold.
- Psalm 7.45: `Gen` closures take the types Psalm infers (`int $lo`, `array $parts`) instead of `mixed` plus a redundant assert, and destructured tuples are padded; `EdgeCasedArbitrary` annotates its enumerated nodes for the lowest supported Psalm (no behaviour change).
- Docs: `property-testing-sim` in the family table.

## 1.8.0 — 2026-12-03

- `#[Rule(perCase: true)]`: for `Gen::swarm(Gen::rules(...))`, a rule counts as one variant per case of its single enum parameter (in `cases()` order) instead of one variant, so a machine that drives its whole lifecycle through one `transition(Enum $t)` rule can be swarmed — a sequence may leave some transitions out (#213). The rule's other parameters are still drawn. The flag touches the swarm alone: without `swarm()` the same seed draws the same sequence with or without it, so stored counterexamples keep replaying. Refused by name when `Gen::rules()` reads the machine: zero or several enum parameters, a nullable or union-typed one, an enum without cases, an override for that parameter.

## 1.7.0 — 2026-12-03

- `Gen::rules()` is swarmable: `Gen::swarm(Gen::rules(Machine::class))` restricts each sequence to a random, non-empty subset of the `#[Rule]` methods, one variant per rule in declaration order; shrinking stays inside the subset, as for `swarm(commands(...))`. The unswarmed stream is unchanged for every seed (#210).
- Docs: the Russian README's generator table had the `Gen::rules` and `Gen::swarm` rows on one line.

## 1.6.1 — 2026-11-27

- Docs: the agent skill lists all 21 `#[Property]` parameters (it said fifteen and omitted `throws`, `exhaustive`, `exhaustiveBudget`, `flakyReplays`, `searchRuns`, `failOn`) and links the cookbook on the docs site, since `docs/` is not shipped in `vendor/`.
- Psalm 7.22: the `Gen::subset()` non-list source guard moved into a helper typed `array<array-key, mixed>`, so Psalm no longer reports it as unreachable against `@param list<TValue>` (no behaviour change).

## 1.6.0 — 2026-11-22

- **Changed:** PHP 8.2 is supported: the `php` constraint is widened to
  `8.2 - 8.6`, the same lower bound as `testo/testo` (#205). `Random::float()`
  no longer calls `Randomizer::getFloat()` (PHP 8.3+); it computes the same
  value from the same engine state, so seeds, the determinism vectors and
  recorded corpora replay unchanged, and `SEQUENCE_EPOCH` stays. CI runs PHP
  8.2, and `Prefer lowest` runs on it.

## 1.5.1 — 2026-11-21

- **Changed:** PHP 8.6 is supported: the `php` constraint is widened to
  `8.3 - 8.6` (#203). CI runs PHP 8.6 as a regular matrix entry; the
  backward-compatibility job runs on PHP 8.5.
- **Docs:** a docblock union of enum case literals (`@param St::A|St::B`) is not
  read by `Gen::forClass()` / `Gen::forParameters()` — every case is drawn;
  narrow it with an override (#186).

## 1.5.0 — 2026-11-21

- **Added:** adapter building blocks in `Runner\`, so the Testo and PHPUnit
  adapters print the same bytes from one implementation (#199):
  `Environment::fromVariables()` parses every `PROPERTY_*` value an adapter read
  (`Environment::VARIABLES`, in parse order) and `->config(...)` applies the
  precedence table — the environment wins for `runs`, `phases`, `derandomize`,
  `edgeCases`, `exhaustive`, `searchRuns`, the code for `seed` and `path`;
  `RunStatistics::of(PropertyResult)`; `DiagnosticLines::of($name, $statistics)`
  with `DiagnosticLine` and `DiagnosticLevel` — the discard warning, the
  distribution, the tables, the exhaustive and search reports in their fixed
  order; `TraceListener` — the `PROPERTY_VERBOSE` trace on a
  `Closure(string): void` sink; `FailOnTrialExecutor` (and its
  `guard($levels, $call)`) — PHP diagnostics of chosen levels as failing,
  shrinkable runs, moved out of the Testo adapter.
  `PropertyResult` gains no member. A share in a diagnostic line is rounded half
  up on the exact ratio: `23/40` reads 58%, where the Testo adapter printed 57%
  under PHP 8.4+.
- **Added:** `RunStatistics::$discardedExamples` — explicit examples the body
  discarded with `Assume::that()`. Such an example still passes; the adapters warn
  about it (#188).
- **Added:** `Gen::anyOf(...$generators)`, an equal-weight choice between
  generators — `frequency()` with weight 1 each and the same sequence (#191).
- **Added:** `Gen::pair()` and `Gen::triple()`, the two- and three-element
  tuples typed `array{A, B}` / `array{A, B, C}`; `Gen::nullable()` is typed
  `ArbitraryInterface<T|null>`, `recursive()` and `json()` declare their return
  type (#190).
- **Added:** `CounterExample::$shrinkErrors` — what ended a node's shrink
  candidate enumeration early (`Class: message`, distinct, at most ten). A bug in
  a user-written `Shrinkable` no longer reads as "it did not shrink". Kept out of
  `toArray()` and the message (#194).
- **Added:** `ValueRenderer::renderArguments()`, the `name=value, …` form every
  message prints arguments in, used by the exceptions and the trace (#193).
- **Added:** type inference reads `array-key` (as `int|string`), `scalar` (as
  `int|float|string|bool`) and `float<a, b>` with decimal ends; each was refused
  before (#195).
- **Changed:** `Gen::forClass()` of an enum, `DateTimeImmutable`,
  `Random\Engine` or `Random\Randomizer` without overrides generates it as a
  class-typed parameter would (`enum()`, `datetime()`, …) instead of failing;
  another `DateTimeInterface` is refused by name. With overrides the constructor
  is used as before (#186).
- **Changed:** a size or length bound of `0` is accepted by `arrayOf`,
  `uniqueArrayOf`, `dictOf`, `stringOf`, `stringFrom`, `bytes` and `commands`
  (it generates only the empty value), so a dependent
  `flatMap(intBetween(0, 3), fn ($n) => arrayOf($g, 0, $n))` works for `0`.
  Configurations valid before and their seed sequences are unchanged (#187).
- **Changed:** a generator constructor that refuses its range names the factory
  and the values: `Gen::arrayOf(): minSize must be less than or equal to maxSize,
  got 3 and 0` instead of `Minimum size must be less than or equal to maximum
  size` (#192).
- **Internal:** `PropertyRunner`'s shrink descent is an `Internal\Descent`
  instead of a positional nine-element tuple, one descent step serves both
  parameters and recorded draws, and an `Internal\PhaseContext` replaces the
  12–14 positional parameters of `attempt()` and `search()` (#189); tuple,
  record and list shrinking share one element-wise helper (#193). Events,
  trials and shrink candidates keep their exact order; the seed determinism
  vectors are unchanged and `SEQUENCE_EPOCH` stays 4.
- **Tests:** `TargetImproved` and `TargetOutcome` are named in `#[Covers]`; the
  discarded-examples case has its regression tests (#197).

## 1.4.0 — 2026-11-20

- **Added:** `GenerationErrorException` (implements `PropertyTestingException`).
  A generator that throws while drawing an input — a bug in a `Gen::map()` or
  `flatMap()` closure, a constructor rejecting a drawn value — no longer leaves
  `PropertyRunner::run()` as the bare exception with no seed: `run()` throws
  `GenerationErrorException` with `$propertyName`, `$seed` and the 1-based
  `$attempt`, the original reachable through `getPrevious()` (#185). The class a
  caller sees for this case changes; `GenerationExhaustedException` still ends
  the run as the `GenerationFailed` result, and `PropertyResult` gains no member.
- **Fixed:** a docblock union with a collection member was read as a collection
  of the whole union: `int|string[]` generated only arrays (of ints and
  strings), never an `int`; `null|int[]` generated arrays containing `null`,
  never `null` itself; `list<int>|list<bool>` generated lists mixing both. A
  top-level `|` now binds looser than `[]` and `list<>`/`array<>` (#184).
- **Changed:** what a given seed generates for exactly those signatures —
  `Gen::forClass()`/`forParameters()`/`auto` parameters whose `@param`/`@var`
  type is a top-level union with a `T[]`, `list<T>` or `array<…>` member.
  `?int[]`, `int[]` and unions without a collection member are unchanged.
  `FilesystemCorpus::SEQUENCE_EPOCH` is now 4 (compatibility policy §2): seed
  entries recorded under epoch 3 are dropped on recall, values entries keep
  replaying.
- **Fixed:** `Gen::regex()` read a POSIX class inside a bracket expression
  (`[[:alpha:]]`) as the characters `[ : a l p h` followed by a literal `]`,
  so no generated string matched. POSIX classes (`alnum`, `alpha`, `ascii`,
  `blank`, `cntrl`, `digit`, `graph`, `lower`, `print`, `punct`, `space`,
  `upper`, `word`, `xdigit`, and `[:^name:]`) are now the ASCII characters PCRE
  matches for them; an unknown name throws `InvalidArgumentException`. `[:`
  without a `name:]` after it stays literal, as in PCRE (#183).
- **Fixed:** a property without parameters (only `Gen::draw()`) that reported a
  `Target` score with `searchRuns > 0` crashed with a `ValueError`; the search
  now evaluates nothing and reports `evaluations: 0` (#182).
- **Fixed:** a numeric `Target` label (`Target::maximize('42', …)`) crashed the
  run with a `TypeError`, with or without a search phase, and when recalled
  from a search corpus; it is reported under its name (#181).
- **Docs:** the frozen `CounterExample::toArray()` keys in `llms.txt` list
  `originalNotes`, `shrunkNotes`, `replays` and `passedOnReplay`; the agent skill
  mentions `Gen::tuple()`, `intRange()`, `subset()` and `sampleShrinks()` (#198).
- **Build:** passes Psalm 7.11, now the minimum in `require-dev` (`^7.11`: older 7.x releases reject the `WeakRandom`/`WeakHash` handlers in `psalm.xml`). The runtime check that a command generator produced a `Command` moved into a helper (behaviour unchanged); `WeakRandom` on the seeded `Random` and `WeakHash` on the sha1 corpus keys and Redis script digest are downgraded to info for those files, with the reasons in `psalm.xml`.
- **Docs:** the README sample failure output is now the real output of the sample property; the old one started from `value=54`, which passes (#179).

## 1.3.0 — 2026-11-03

- **Added:** `Gen::naughtyString()` — whole string values known to break
  text-handling code, drawn from a curated list kept in the package (#172, after
  BlackBox's `Set::strings()->unsafe()`): empty and whitespace-only strings, a
  trailing newline (`"a\n"` passes `/^[a-z]+$/`), NUL and control bytes,
  numeric-looking text, `"null"`/`"true"`, quotes and escapes, SQL, markup,
  template, format-string, shell and header injection shapes, path traversal,
  Unicode normalisation, case-mapping, direction and homoglyph traps, invalid
  UTF-8, and lengths past common limits. A failing value shrinks through the
  entries listed before it; the generator is `Enumerable`, so `exhaustive: true`
  checks every entry.
- **Added:** `Gen::mixed()` — a value of any PHP type, for properties about
  code that takes `mixed` and must narrow it without a `TypeError` (#173, after
  BlackBox's `Set::type()`): `null`, booleans, ints, floats including `NAN`,
  `±INF` and `-0.0`, Unicode strings, `DateTimeImmutable`, and lists, string-
  and int-keyed arrays, `stdClass` and `ArrayObject` nested up to `$maxDepth`.
  A value shrinks to `null`, `false`, `0`, `''` and `[]` first. Closures,
  anonymous classes, resources and enums are left out; a counterexample holding
  an object is stored in the corpus as a seed entry. `Gen::forParameters()`
  keeps refusing a `mixed` parameter.
- **Changed:** `Gen::string()`, `Gen::stringAscii()`, `Gen::stringOf()` and
  `Gen::char()` are boundary-biased like the numeric generators: about one draw
  in ten is `''`, `' '`, `'0'`, and for the Unicode generators `"\n"`, `"a\n"` or
  a decomposed `é`, whichever fit the length range. `EdgeCases::None` turns it
  off. `Gen::stringFrom()` and `Gen::bytes()` are unchanged.
- **Changed:** what a given seed generates through the string generators —
  and every generator built on them, `Gen::forClass()`/`forParameters()` string
  parameters included — has shifted (compatibility policy §2).
  `FilesystemCorpus::SEQUENCE_EPOCH` is now 3: seed entries recorded under
  epoch 2 are dropped on recall, values entries keep replaying.

## 1.2.0 — 2026-10-02

- **Added:** `#[Generate]` — a parameter attribute holding its generator, read by
  `Gen::forParameters()` and `Gen::forClass()` after an override and before the
  docblock and the native type (#160). It takes an arbitrary built with `new`, or
  a reference to a static factory returning one (`'method'`, `'Class::method'`,
  `[Class::class, 'method']`, an invokable) — the reference is how a generator
  built with a closure (`map`, `email`, `regex`) reaches a parameter on PHP 8.3
  and 8.4. A broken attribute is an exception naming the parameter.
- **Added:** `Gen::forParameters(derive: false)` reads only overrides and
  `#[Generate]` and refuses a parameter with neither — the engine half of an
  adapter's mode without `auto`.
- **Added:** the docblock reader understands `numeric-string`,
  `non-falsy-string`/`truthy-string`, `lowercase-string`,
  `non-empty-lowercase-string` and array shapes — `array{a: T, b?: U}`,
  quoted and integer keys, positional `array{T, U}` and `list{T, U}`, `array{}`,
  shapes nested in collections and unions (#156). An optional key is sometimes
  absent and shrinks towards absent. Unsealed shapes and double-quoted keys stay
  refused. A `@param` type written across several lines is now read.
- **Changed:** refusals about a parameter now end with
  `pass an override or #[Generate]`.

## 1.1.0 — 2026-09-28

- **Changed:** a shrink candidate is accepted only when it fails the same way
  the original run did — the same exception class **and** the same place in the
  property's own file. A body that can fail in more than one place (two
  assertions, or an assertion beside a call that throws the same type) used to
  offer the descent failures it could not tell apart, so the reported minimal
  counterexample could belong to a bug the run never found, with nothing in the
  output saying so. The place is the line of the property's own file in the
  failure's stack, which is not where the exception was raised: an assertion
  library raises every assertion of a body from one line of its own, while the
  line that called in is the assertion the body wrote. Where the place cannot be read —
  an id that names no loaded class, a body written in another file (a trait, an
  included fixture), a failure the engine raised rather than the body — the
  exception class stays the whole criterion. Minimised counterexamples may
  therefore differ from 1.0.0 on such a body (compatibility policy §2: what a
  descent minimises to is not under SemVer); a corpus recorded before this
  release replays unchanged. Worth knowing for stateful properties: the
  rule-based façade's `#[Rule]` methods live in the test file, so a command
  sequence whose failure moves from one rule to another now stops the descent
  rather than being minimised into the other rule's bug.

## 1.0.0 — 2026-09-20

The stability release. The `@api` surface is that of 0.12.0, unchanged: no
type, method or parameter was added, removed or renamed, and a project on
`^0.12` upgrades by widening the constraint to `^1.0`. What the number
promises from here on is written out in the compatibility policy
(`README.md`, `docs/src/guide/compatibility.md`): the `@api` surface, the
corpus format (`FilesystemCorpus::FORMAT_VERSION` does not change within
1.x), the machine-readable keys of `CounterExample::toArray()` and
`DistributionReport::toArray()`, event fields and order, append-only
constructors — while seed → values stays outside SemVer, fenced by
`FilesystemCorpus::SEQUENCE_EPOCH`. The `Gen::*` parameter names are frozen
as they stand: `$minLength`/`$maxLength` for strings, bytes and sequences,
`$minSize`/`$maxSize` for collections, `$min`/`$max` for ranges.

- The adapters (`rasuvaeff/property-testing-testo`,
  `rasuvaeff/property-testing-phpunit`) and `rasuvaeff/property-testing-names`
  release their own `1.0.0` requiring this package as `^1.0`, in that order
  (policy §8).
- **Docs:** the version gates that dated each feature (`core ≥0.12`,
  `-testo ≥0.6`, `-phpunit ≥0.5`, …) are gone from the skill, the guides and
  the migration document — every 1.0 install has all of them. The migration
  recipe requires `-testo:^1.0`.
- `composer rector` is green again: the three seed-hunting loops in
  `CompositeArbitraryTest` share one `firstGenerated()` helper instead of a
  nullable sentinel that `FlipTypeControlToUseExclusiveTypeRector` rewrote.

## 0.12.0 — 2026-09-20

- **Added:** `Gen::uniqueArrayOf(..., by:)` — uniqueness by the `int|string`
  key a closure returns per element, for value objects unique by one field;
  a key of any other type is refused at generation time rather than compared
  by identity. Value-based uniqueness is unchanged, sequence and all (#146).
- **Added:** `Gen::withEdgeCases($inner, ...$edgeCases)` — per-generator
  boundary values: one draw in five is one of them, they come first in the
  shrink order, and the bias stays on under `EdgeCases::None`. The wrapper
  rolls on the run's randomness and leaves the inner sequence untouched, so
  the sequence epoch does not move (#144).
- **Added:** `Gen::note($label, $value)` — a computed value attached to the
  run, carried on the counterexample as `$originalNotes`/`$shrunkNotes` and
  rendered as a `Notes:` line for the minimised run. `CounterExample::toArray()`
  gains the two keys, always present (#142).
- **Added:** `Classify::tabulate($table, $tags)` — per-run categories a run
  may belong to several of, tallied per table with the pairwise intersections
  of tags hit together, on `RunStatistics`/`DistributionReport::$tables` and
  `$intersections`; `toArray()` carries a `tables` key only when a run
  tabulated (#149).
- **Added:** `Gen::randomEngine()` / `Gen::randomizer()` — a `Random\Engine`
  (and the `Randomizer` over it) whose output is drawn from the property's
  tape, so code that takes a randomizer has its random decisions recorded,
  replayed and shrunk toward `"\0"`; `Gen::forParameters()` derives both from
  the native parameter types (#141).
- **Added:** `Gen::composite(Closure(Draw): T)` — several dependent draws in
  one reusable generator, shrinking the draws earliest first with later draws
  re-drawn through the new range from a stream of their own position; the
  descent is capped like in-body draws (#148).
- **Added:** exhaustive mode — `PropertyConfig::$exhaustive` /
  `$exhaustiveBudget` walk the whole parameter product instead of sampling
  when every generator implements the new `Enumerable` seam
  (`domainSize()`/`enumerate()`: constant, bool, int, oneOf/elements/enum,
  nullable, tuple, record, map, filter, withEdgeCases) and the product fits
  the budget; the walk is seed-independent, and `RunStatistics`/
  `DistributionReport` report `$domainSize` or `$exhaustiveDeclined` (#147).
- **Added:** flaky detection — `PropertyConfig::$flakyReplays` (default 2)
  re-executes the minimised counterexample; a replay that passes marks it
  flaky (`CounterExample::isFlaky()`, `$replays`, `$passedOnReplay`, a
  `Flaky:` line in the message). No new events; wall clock only (#145).
- **Added:** rule-based stateful façade — `#[Rule]`, `#[Precondition]`,
  `#[Invariant]` on one machine class, `Gen::rules($machine)` producing a
  `RuleSequence` of `RuleStep`s over the existing command-sequence generation
  and shrinking; `RuleSequence::run($factory)` builds a fresh machine per run
  and keeps the factory out of the value (#143).
- **Added:** targeted search — `Target::maximize()`/`minimize()` report a
  score, `PropertyConfig::$searchRuns` opens a hill-climbing phase after the
  random one (one parameter regenerated at a time over a pool of the best
  inputs), `TargetImproved` announces every new best, `SearchReport` on
  `PropertyFinished`/`RunStatistics` sums it up, and the new `SearchCorpus`
  seam (implemented by `FilesystemCorpus` and `RedisCorpus`, in a separate
  search document) keeps the pool between runs. Measured on a corner bug at
  equal budget: 52 → 98 of 100 seeds; no gain, no loss where the score does
  not lead to the bug (#150).
- `PropertyFinished` gains a fourth constructor parameter, `$search`;
  `RunStatistics` gains `$tables`, `$intersections`, `$domainSize`,
  `$exhaustiveDeclined`, `$search`; `DistributionReport` the matching
  fields; `CorpusFailed::$operation` may now be `recallTargets` or
  `rememberTargets`. All appended with defaults.
- **Added:** `EnvironmentOverrides::count($variable, $value)` — a
  non-negative integer for count-shaped variables such as
  `PROPERTY_SEARCH_RUNS`, where `0` is a valid "none".
- The adapter contract suite pins the path version at `0.11.0`, which both
  adapters accept; it sat at `0.10.0`.
- A refusal over a docblock type no longer calls a generic the function or
  its class declares (`@template T`) an unknown class: `list<T>` is reported
  as unreadable, and only a name nothing declares as `unknown class "…"`.
- `docs/.api-workspace` moves its path version for core to `0.11.0` and the
  adapter constraints to `-testo` `^0.11` / `-phpunit` `^0.9`, the bridged
  releases (0.11.1 / 0.9.1) that accept core 0.11.

## 0.11.0 — 2026-09-19

- **Fixed:** `RedisDsn::parse()` quoted the password when the DSN carried
  userinfo but no host (`redis://user:s3cret@`, `redis://user:s3cret@:6379`):
  `parse_url()` returns `false` there, and the userinfo check trusted its
  answer. Credentials are now looked for in the raw authority before anything
  else is read, so the "carries credentials" message is the one you get, and it
  never echoes the DSN (#128).
- **Fixed:** `floatBetween($min, $max)` shrank to `$max` when the range lay at
  or below zero — the one value the generator never produces. The shrink target
  is the point of `[$min, $max)` nearest to `0.0`: for such a range the largest
  float under `$max`. Generation is unchanged; `SEQUENCE_EPOCH` stays (#129).
- **Fixed:** `FilesystemCorpus` no longer skips a write in silence. A lock file
  replaced by a symlink, an occupied temp path, a short write, a failed rename
  or a document held by another format version now throw `RuntimeException`,
  which the runner reports as `CorpusFailed`; `CorpusStored` is emitted only
  once the document is on disk. The property's outcome is unaffected, as
  before (#136).
- **Fixed:** `PropertyRunner::run()` dropped listeners from an iterable that
  repeated keys — `iterator_to_array()` kept the keys (#134).
- `PropertyTestingException`: an empty marker interface (extends `\Throwable`)
  implemented by all ten `@api` exceptions, so `catch (PropertyTestingException)`
  catches whatever the engine reports. `AssumptionSkipped` stays outside it on
  purpose — a discard is control flow, not a failure (#130).
- `AssumptionSkipped` is `@api`: every `TrialExecutor` has to catch it to map
  `Assume::that()` to `TrialOutcome::discarded()`, and the executor seam is
  documented as such (#131).
- `Gen::forClass()` / `Gen::forParameters()` read `@psalm-param` and
  `@phpstan-param` (winning over `@param`) and the `@var` written on a promoted
  constructor property when the constructor docblock says nothing about it.
  `/** @var int<0, max> */ public int $amount` no longer generates from the
  native `int` (#132).
- `Gen::stringOf()` defaults its bounds to `0..100`, like `stringFrom()` and
  `bytes()` (#133).
- `new FilesystemCorpus('')` and a Redis DSN with a `#fragment` are refused with
  `InvalidArgumentException` instead of writing under `/` or dropping the
  fragment (#135).
- Refusal messages name what they refuse: a native union or an untyped
  parameter is reported as `typed int|string` / `untyped` rather than "with no
  usable type", an unknown class inside a docblock type is named (`unknown
  class "Nope"`), and an enum without cases or `Gen::elements([])` says which
  enum or argument is empty instead of "OneOf requires at least one value".
- Documentation: `llms.txt` and the README tables name the `Gen::*` parameters
  as the signatures do (`$minSize`/`$maxSize`, `$map`, `$flatMap`,
  `$predicate`, `$arbitrary`); the frozen keys of `CounterExample::toArray()`
  and `DistributionReport::toArray()` are listed and pinned by a test; a corpus
  seed entry replaying without `Phase::Random`, `timeoutMs` not judging
  discarded or skipped runs, the engine never warning about the discard share,
  a native `float` meaning `floatBetween(-1e6, 1e6)`, `dictOf` redrawing
  integer-like string keys, `floatBetween($x, $x)` and `NAN` under
  `uniqueArrayOf` are written down. `composer-require-checker.json` is
  export-ignored.
- `docs/.api-workspace` moves its path version for core to `0.10.0` and the
  Testo adapter constraint to `^0.10`, now that the adapter's `^0.9 || ^0.10`
  bridge is released (0.10.0). The 0.10.0 release notes explain why the path
  version had to stay at `0.9.0` for a day.

## 0.10.0 — 2026-09-12

The contract freeze ahead of 1.0. Everything here is something that could not
be changed after `1.0.0` without a major, so it is changed now. The new
[Compatibility policy](README.md#compatibility-policy) says what the numbers
will promise from then on.

- **Breaking:** `CounterExample::$skips` is now `$discards`, and `$skips` is a
  real, separate counter — the runs the environment refused. The two were one
  word for two quantities: the field held `Assume::that()` discards, while
  `RunStatistics::$skips` (0.9.0) held environmental skips, in the same `@api`.
  `toArray()`/`toJson()` gain a `discards` key beside `skips`. The corpus is
  untouched — `CorpusDocument` never wrote the full `toArray()`.
- **Breaking:** `FilesystemCorpus::fromEnv()` is removed. It read `PROPERTY_DB`
  and built `new self($directory)` unconditionally, so `PROPERTY_DB=redis://…`
  created a directory literally named `redis:/host:port/…` and emitted four
  `E_WARNING`s per call from the stream-wrapper lookup — a silent fall back to
  the filesystem, which is exactly what the family forbids. Use
  `CorpusFactory::fromDsn(EnvironmentOverrides::string(getenv('PROPERTY_DB')) ?? …)`,
  which cannot return a backend the value did not name. Nothing in `src/` calls
  `getenv()` any more.
- **Breaking:** `GenerationExhausted` is `GenerationExhaustedException` and
  `StateMachine\PostconditionViolation` is
  `StateMachine\PostconditionViolationException`, matching the seven public
  exceptions that already carried the suffix. No aliases: 0.x is where a rename
  costs a line in an upgrade note rather than a major.
- **Breaking:** every `Gen::*` factory returns `ArbitraryInterface<T>` instead
  of a concrete arbitrary. The concrete classes stay `@api` and unchanged —
  they are simply no longer part of the facade's signature, so an
  implementation can be replaced without a major. `Gen::enum()` bounds its
  template at `\UnitEnum` and `Gen::intRange()` declares the honest
  `array{int, int}` it produces.
- **Breaking:** a flag environment variable is off for `0`, `false`, `off` and
  `no` (case-insensitive, trimmed), not only `0` and `''`.
  `PROPERTY_VERBOSE=false` turning verbose output *on* was 2.8-compatible and
  indefensible.
- **Breaking:** left implicit, the skip budget is `runs` rather than the
  discard budget's `runs * 10`. A property skipped on every run gives up after
  `runs + 1` attempts instead of `10 * runs + 1` — under Testo that is a
  `#[BeforeTest]` hook executed 101 times rather than 1001 for a `runs: 100`
  property. An explicit `maxDiscards` still governs both budgets; transient
  skips still do not end a property early.
- `RunDiscarded` carries `bool $skipped`, so a listener can tell an
  environmental skip from an `Assume::that()` discard. Both adapters'
  `VerboseListener` counted them as one.
- `DistributionReport` carries `int $skips` and reports it in `toArray()`.
  `discardPercent()` keeps dividing by `attempts` — that denominator is the
  point of the name.
- `GaveUpException` carries `?int $maxSkips`, the cap the skip budget was
  measured against; the skip message names it. Null means the caller did not
  tell the two budgets apart, and the message falls back to `$maxDiscards`.
- Redis `AUTH` is reachable: `RedisDsn` and `CorpusFactory::fromDsn()` take an
  optional password, `LazyPhpRedisCorpusClient` authenticates before `SELECT`,
  and `toPredisParameters()` carries it. Adapters read `PROPERTY_DB_PASSWORD`.
  The DSN's userinfo is still refused — `PROPERTY_DB` is echoed in diagnostics
  and lands in CI logs.
- `RedisCorpus` refuses an empty prefix and a negative `maxValues`/`maxSeeds`.
  A negative cap made `CorpusDocument::cap()` drop every entry in silence.
- `composer rector` is green: `PropertyRunner` and `RegexCompiler` name two
  literal arguments. It had been red since 0.9.0, which is `composer
  release-check` red — `composer build` does not run rector.
- Documentation is part of the contract, and this release closes 37 places
  where it disagreed with the code: the split Configuration table in both
  READMEs, `forAll($generators, $id)` (the id comes from `->id()`),
  `floatBetween`'s interval (half-open, and it had no description at all), the
  four-of-eleven examples tables, the four-of-nine environment variables page,
  the eight-of-fifteen attribute table, `Command::shrinks()` and `minLen`,
  PSR-20 as the adapters' clock, `path` "when it ships in 0.2", `CorpusFromEnv`,
  `ext-tokenizer` missing from the requirements, and Redis absent from the
  regression-corpus page entirely. The site gained a **Compatibility policy**
  page, `roadmap.md` no longer promises a seed sequence that 0.6.0 changed, and
  the API reference reflects traits — so the PHPUnit adapter's single entry
  point, the `PropertyTesting` trait, has a page for the first time.
- `docs/.api-workspace` follows the adapters again (`^0.9`/`^0.7`; it sat at
  `^0.6`/`^0.5`, and a caret on `0.x` pins a minor, so the weekly docs rebuild
  had been re-reflecting the same stale release). Keeping it in step is now in
  the release checklist beside `build.yml`'s pin. At release time `build.yml`
  moves to `0.10.0` and the workspace to `^0.9`/`^0.8`, but the workspace's
  path version stays `0.9.0` for now: the published Testo adapter still
  constrains core to `^0.9` (its `^0.9 || ^0.10` bridge is merged, not
  tagged), and a `0.10.0` path version would make the workspace uninstallable.
- The Compatibility policy gains the point the 1.0 review asked for and the
  freeze first left out: **how data is reached is frozen as it stands**. The
  accessor style is not uniform — results, events and most exceptions expose
  public `readonly` properties, while `PropertyViolationException`,
  `ExampleViolationException`, `PathViolationException` and
  `RegressionViolationException` expose getters — and it stays that way. Unifying it would break every consumer for a cosmetic
  gain, and the split is at least stable: a type either has the field or the
  getter, and one never becomes the other. Written down rather than left to be
  rediscovered.
- `ValueCodec` refuses an int-flagged array key whose text is not a decimal
  integer the platform holds: a bare `(int)` cast saturated `9223372036854775808`
  to `PHP_INT_MAX` and collapsed `abc` to `0`, replaying a key the property was
  never called with. The lenient `007` → `7` reading stays (#119).
- `ValueCodec` reads a finite float back only in the shape `var_export()` writes
  it: `1e999` (cast to `INF`), `1.0E-400` (cast to `0.0`), `01.0`, `.5` and
  whitespace-padded texts were accepted by `is_numeric()` and decoded to a
  value the encoder could never have stored (#120).
- `FrequencyArbitrary` reports weights whose sum passes `PHP_INT_MAX` as an
  `InvalidArgumentException`; the float sum used to reach the typed property
  and fail with a `TypeError` (#121).
- `PropertyDefinition` rejects a repeated parameter name — the runner combined
  names and draws by name, so one draw was dropped without a word and the
  body received fewer arguments than declared (#122).
- `DateTimeArbitrary` refuses a bound outside the microsecond range of a
  64-bit integer (about 292 000 years either side of the epoch) with an
  `InvalidArgumentException`; the overflowed product used to fail the `int`
  return type with a `TypeError` (#123).

## 0.9.0 — 2026-09-05

- **Breaking:** `Gen::oneOf()` and `Gen::elements()` reject an
  `ArbitraryInterface` among their values. `oneOf(generator, generator)` is how
  fast-check, jqwik and Hypothesis spell "pick one of these generators", and
  here it made the generator objects themselves the data: the body received
  `IntArbitrary` and `StringArbitrary` instances, never a generated value, and
  the property reported green having checked nothing. Pick between generators
  with `Gen::frequency()`; `oneOf`/`elements` take values.
- **Breaking:** `Gen::regex()` / `Gen::stringMatching()` reject a delimited
  pattern. The compiler always wanted `[a-z]{3,6}`, not `/[a-z]{3,6}/`, and the
  word "delimiter" appeared nowhere in the code or the documentation. A PHP
  developer arrives with a pattern from `preg_match()`, which is always
  delimited, and got one of two things: an anchored pattern was blamed on its
  anchor (the `^` is not leading only because a `/` precedes it), and an
  unanchored one compiled with the delimiters as literals — values that still
  passed an unanchored `preg_match()`, so the property stayed green while every
  generated string carried two junk characters. The rejection names the
  undelimited pattern to paste back, and escaping the character still matches
  it literally.
- Environmental skips no longer spend the discard budget, and
  `RunStatistics::$skips` counts them apart from `$discards`. A skip says
  nothing about the input, so charging it to the discard budget made a machine
  missing a dependency give up — and be advised to narrow generators that were
  never at fault. `GaveUpException` gained `$skippedRuns` and
  `$exhaustedBySkips`, and reports the environment rather than the generators
  when it is the skip budget that ran out. Both budgets share the
  `maxDiscards` cap.

## 0.8.0 — 2026-09-04

- `TrialOutcome::skipped()` joins `discarded()` as a third "this run checked
  nothing" outcome, and adapters should report an environmental skip
  (`markTestSkipped()`, a framework skip from a lifecycle hook) as such. It
  counts as a discard everywhere but one: a recorded regression whose replay
  only skipped is kept instead of pruned. Before, one machine without the
  dependency the body guards against deleted the counterexample for every
  machine that has it.
- A shrink-path replay no longer accepts `GenerationExhausted` as the step's
  falsification. A draw past the end of the recorded tape regenerates through
  the live generator, and an exhaustible one (`filter()`, `uniqueArrayOf()`
  with a minimum, `commands()` with a minimum length) can fail to produce a
  value: the recorded bug was reported as a generator exhaustion. The step is
  now reported as a stale path.
- `prune()` says so — as a `CorpusFailed` event — when the entry cannot be
  re-encoded to the key that identifies it, on both the filesystem and the
  Redis backend. It used to compute a null key, match nothing and silently
  replay the entry forever.
- `Gen::forParameters()` / `Gen::forClass()` refuse a `DateTimeInterface` type
  that is not `DateTimeImmutable` itself — a subclass, or `DateTime` — by name.
  Reflection over the inherited constructor asked for a `string` and blew up
  with a date-parse error deep inside the recursion instead.
- A Redis DSN with an array-valued `prefix` (`?prefix[]=x`) is refused rather
  than silently falling back to the default prefix, and a database index with a
  leading zero (`/01`) is reported as the spelling mistake it is instead of as
  a number outside the integer range.
- The corpus file is read through a suppressed `file_get_contents()`, like
  every other filesystem call in that class: a file removed between the
  `is_file()` check and the read no longer prints a raw warning into the
  suite's output.

## 0.7.0 — 2026-09-04

- `PropertyConfig` rejects a `timeoutMs` or `budgetMs` past the value where the
  millisecond-to-nanosecond conversion leaves the integer range, the way it
  already rejected such a `shrinkBudgetMs`. Above that bound the deadline
  silently stopped being one.
- A corpus document whose keys collide once PHP normalises them — `0` and `"0"`
  in one encoded array, which no real PHP array can hold — is refused instead of
  losing a pair to `array_combine()`.
- `Gen::regex()` strips a trailing `$` anchor by the parity of the backslash run
  before it, so `foo\\$` compiles (literal backslash, real anchor) instead of
  failing on the anchor it mistook for an escaped `$`.
- A quoted literal in a psalm docblock type may contain the separator of the
  type it sits in: `'a|b'|'c'` and `array{k: 'x,y'}` are read as written, and
  `\'` inside a literal is unescaped.
- `Gen::oneOf()` enumerates shrink candidates for objects by identity. The
  previous `var_export()` key threw on a cyclic object graph and treated two
  distinct objects of equal state as one candidate.
- `Gen::forClass()` builds its `ReflectionClass` once instead of once per
  generated value.

## 0.6.1 — 2026-09-03

- Redis corpus DSNs accept a finite connection `timeout` (default `5.0`),
  passed to both Predis and ext-redis clients.
- Redis DSN ports and database indexes are validated strictly; invalid and
  overflowing values are rejected instead of being silently changed.

## 0.6.0 — 2026-09-03

- `Gen::string()` / `stringOf()` / `char()` draw characters with a distribution
  that keeps strings readable and adversarial at once — half ASCII printable,
  a tenth from a list of troublemakers (quotes, backslash, `<>&`, tab and
  newlines, no-break space, soft hyphen, combining marks, zero-width space
  and joiner, right-to-left mark and override, line separator, byte order
  mark, replacement character, astral emoji, tag characters), a tenth
  Latin-1/Latin Extended, a tenth the rest of the Basic Multilingual Plane,
  a fifth uniform over U+0001..U+10FFFF — instead of uniformly over 1.1
  million codepoints, which met a quote once in a million characters and
  produced strings that were never ASCII. This changes the sequence a seed
  produces: `FilesystemCorpus::SEQUENCE_EPOCH` is now 2, and seed entries
  recorded by 0.5 and earlier are dropped from the corpus (values entries
  are unaffected).
- `Gen::recursive()` — and `Gen::json()` on top of it — shrink every level to
  its leaf first, so a nested value minimises to the plain value it wraps:
  `[[[1]]]` reaches `1`, not merely `[]`. Each level draws the leaf's seed at
  generation time (the sequence shifts, covered by the epoch above).
- `Gen::datetime()` generates with microsecond precision and shrinks toward
  the epoch through an integer ladder. Bounds keep their fraction
  (`min = 12:00:00.5` no longer generates `12:00:00.0`), and "any date after
  2000 fails" now minimises to the boundary instead of stopping at the
  original because the single epoch candidate passed.
- `Gen::dictOf()` with a string key generator redraws a canonical integer
  string (`"12"`, `"-3"`, `"0"`), which PHP would store under the integer
  key — the map stays the `array<string, T>` it declares.
- A corpus that throws (a Redis server refusing the connection, a client
  error) no longer escapes `PropertyRunner::run()`: the failure is a new
  `CorpusFailed` event (property id, operation, throwable) and the corpus is
  dropped for the rest of that run. The engine's promise that it never
  throws for a property outcome now covers the corpus.
- `FilesystemCorpus` takes one lock for the directory (`.corpus.lock`)
  instead of one `.lock` per property: a per-property lock file could never
  be removed safely and accumulated one file per property for good. A
  symlink at the lock path is refused, like the temp path.
- Both backends leave a document written by another format version as it
  is: it read as empty, and a write replaced it — the other version's memory
  lost without a trace. `CorpusDocument::isForeignFormat()` tells it apart
  from corrupt content, which is still replaced.
- The Redis clients address the compare-and-set script by `EVALSHA`
  (`CorpusScript::SHA`) and fall back to `EVAL` on `NOSCRIPT`: the script
  text travels once per server, not once per write.

## 0.5.0 — 2026-09-02

- The code both adapters carried byte for byte now lives here, so a DSN
  and a `PROPERTY_*` value mean the same thing under Testo and PHPUnit:
  `Runner\CorpusFactory::fromDsn()` (directory path or Redis DSN, memoized
  per value, `ext-redis` preferred, predis otherwise, any other scheme
  refused), `Runner\Redis\RedisDsn` and `Runner\Redis\LazyPhpRedisCorpusClient`,
  and `Runner\EnvironmentOverrides` with the parsers for `PROPERTY_RUNS`,
  `PROPERTY_SEED`, `PROPERTY_PHASES`, `PROPERTY_EDGE_CASES` and the flag and
  string variables. The engine still never reads the environment: the
  adapter reads a variable and hands the value over. `PROPERTY_RUNS` and
  `PROPERTY_SEED` past the integer range are refused instead of saturating
  to `PHP_INT_MAX` under a cast.
- The Redis DSN has the shape everything else gives it (the IANA
  registration, predis, Symfony): `redis://host[:port][/db][?prefix=key-prefix]`,
  `rediss://` for TLS, an IPv6 literal in brackets. The path is the database
  index; the key prefix moved to the `prefix` query parameter. The pre-0.5
  form `redis://host/suite-a:` — the path as the prefix — is refused with the
  new spelling in the message rather than silently selecting a database. A
  refused connection or database is an error, no longer a corpus that is
  quietly empty.
- A seed entry in the regression corpus now records the `EdgeCases` mode
  the failure was found under (`edgeCases: mixin|none`, read as `mixin` by
  documents that predate the field — the only mode there was), and the
  replay runs under that mode rather than the current configuration's. The
  modes share the roll but not the values it selects, so a suite that
  switched modes replayed other values, passed, and pruned a live
  regression. `CounterExample` carries the mode as `$edgeCases`, in
  `toArray()` too; `Random` exposes it as `$edgeCases`. The document format
  policy is now written down: within a format version the document grows
  only by optional fields, which older readers ignore and newer readers
  default; the version changes only when an existing field changes.
- Shrinking accepts a candidate only when it fails with the same exception
  class as the original run. A smaller input that trips a different error
  (a `TypeError` in the body's setup below the assertion's boundary) used to
  be accepted, and the reported minimal counterexample minimised that other
  bug — the descent now stops at the boundary of the failure that was found.
- `Corpus::prune()` finds a values entry recalled under a reordered
  signature: `hydrate()` accepts the reorder and hands the arguments back in
  the current order, so the re-encoded entry no longer matched the stored
  bytes and the fixed regression replayed on every run. Entry identity keys
  the arguments by name.
- `FilesystemCorpus` reclaims an orphaned temp file: a writer killed between
  create and rename, under a pid that came around again (pid 1 in a
  container, a recycled range under paratest), left a regular file that made
  the exclusive create refuse every later write of that property for good.
  The write runs under the property's lock, so a regular file at the temp
  path can only be such an orphan; a symlink or a directory keeps the
  refusal.
- Documentation: `timeoutMs` is measured when the run returns — it reports a
  run that overran, it cannot interrupt a body that hangs — and shrink
  trials are not timed; the README, `llms.txt` and the skill said or implied
  otherwise.
- A shrink candidate that cannot be built no longer escapes the descent and
  discards the counterexample the random phase found. `Shrinkable::map()`
  skips a candidate the transformation refuses with an exception (a
  validating constructor under `Gen::forClass()` or `Gen::map()`), and
  `Gen::flatMap()` skips a source candidate under which the dependent side
  has nothing to generate — each together with its subtree, siblings still
  offered. As a safety net, `PropertyRunner` treats a candidate enumeration
  that throws (an `Error` in a transformation, a broken hand-written
  `Shrinkable` tree) as exhausted at that point: the candidates yielded before
  it count, the descent continues with the next node, and a replayed path
  indexing past the break reports the candidate as missing.
- `Gen::forClass()` / `Gen::forParameters()` no longer fall back to the native
  type when a docblock type is outside the readable subset. `float<0.0, 1.0>`
  generated from `float` — the whole line for a parameter documented as the
  unit interval — is the widened guess the reader promises never to make; it
  is now an error naming the parameter and the documented type. The one
  fallback kept is a native class type, whose docblock can only narrow
  generics (`Collection<Item>`), never the values.
- Docblock types now resolve class names: `list<LineItem>`, `Status|null`,
  `'draft'|'published'|null`, `\DateTimeImmutable` and a namespace-relative
  `Order\LineItem` are read the way the code beneath the docblock reads
  them — through the declaring file's namespace and `use` imports (aliases
  and group imports included), which reflection does not expose, so the
  file is tokenised once. `ext-tokenizer` is now required. Literal unions
  accept `null`, `true` and `false` beside quoted strings and integers.
- `Gen::forClass()` / `Gen::forParameters()` reject an override whose key
  names no parameter (`['amout' => …]`) instead of silently generating the
  parameter from its declared type.
- `Gen::regex()` / `stringMatching()` bound the longest string a whole
  pattern can generate (10,000 characters) at compile time, not only each
  quantifier on its own: `(a{10000}){10000}` and a deeply nested `(a*)*`
  chain passed the per-quantifier guard and exhausted memory on the first
  draw. `maxRepeat` above the same bound is rejected for the same reason.
- `FloatArbitrary` (`Gen::floatBetween()`) no longer emits the exclusive
  upper bound when the span is within a few ulps of `min` (`1e16 .. 1e16 + 2`
  rounded up to `max`), and rejects a `NAN`/`INF` bound instead of generating
  `NAN` forever.
- Lists, unique lists, maps, strings, charset strings and byte strings now
  shrink by removing contiguous blocks of elements from every position —
  the whole sequence, then aligned halves, quarters, …, single elements —
  before shrinking elements in place, the way QuickCheck's `shrinkList` and
  Hedgehog do. The previous length phase only halved prefixes, so a failing
  element in the middle or at the end could never be isolated: `[7, 3, 42]`
  under "no 42 allowed" stopped at `[0, 0, 42]`, and now reaches `[42]`.
  Generation is unchanged (same seed, same values); a shrink path recorded
  against a sequence generator before this release indexes different
  candidates and is reported as stale by path replay.
- `Gen::oneOf()` / `OneOfArbitrary` accept a string-keyed variadic (named
  arguments, a spread map) — the values are picked by position instead of
  reading a missing index 0.

## 0.4.2 — 2026-08-20

- `FilesystemCorpus` now creates its temp file with `O_EXCL` (`fopen(…, 'x')`)
  instead of a plain write. The temp path is derived from the property id and
  pid, so on a shared corpus directory it is predictable; a pre-planted symlink
  would otherwise be followed and let a corpus write overwrite an arbitrary
  file. The exclusive create refuses the existing path, turning that into a
  skipped write (the corpus is best-effort memory, not a ledger).
- `Gen::regex()` / `stringMatching()` now reject an explicit `{n}`/`{n,m}` bound
  above 10,000 with a named error, instead of building a fixed-size array that
  exhausts memory during generation. Unbounded `*`/`+`/`{n,}` were already
  capped by `maxRepeat`; only the explicit bounds were unguarded.
- Docs: documented that seed replay may run more attempts than the configured
  `runs` (it extends up to the recorded failing attempt so it can reproduce the
  regression), and that `ValueCodec::decodeEnum()` triggers the autoloader on a
  class name from the corpus document.
- Docs: SKILL.md now covers `EdgeCases::None` — the attribute parameter list
  and the boundary-bias rule (per-property opt-out for bodies that discard
  edge values, with the PHPUnit `edgeCases()` parity and the seed-alignment
  guarantee under `None`).

## 0.4.1 — 2026-08-16

- Fixed `CounterExample::toExamplesCode()` emitting non-runnable example code
  for a counterexample with in-body `Gen::draw()` values: `draw#N`
  pseudo-arguments are not parameters, so rendered positionally they produced
  an example of the wrong arity. It now throws a `LogicException` naming the
  draw and pointing at seed replay, following the non-exportable-object
  precedent (#55).
- Fixed `Gen::regex()` silently compiling escapes outside the supported subset
  (`\h`, `\v`, `\R`, `\Q…\E`, `\0`, `\x`, ...) to literal characters,
  generating strings that do not match the pattern. Unknown alphanumeric
  escapes now throw naming the escape (escaped punctuation stays literal, as
  before); `[\b]` inside a character class generates a backspace; lazy and
  possessive quantifiers are rejected with an honest message instead of
  `"?" has nothing to repeat` (#56).
- Fixed corpus seed-entry replay pruning a live regression when the configured
  runs count was lowered below the recorded failing attempt: seed entries now
  store `runsBeforeFailure` and the replay extends its run count up to the
  recorded attempt. Documents written before the field keep the previous
  behaviour; the on-disk format version is unchanged (#57).

## 0.4.0 — 2026-08-16

- Added `Gen::forParameters(\ReflectionFunctionAbstract $function, array
  $overrides = [], int $maxDepth = 3)`: generators for a function's parameters,
  by name in signature order — the `forClass()` resolution rules (override →
  `@param` psalm type → native type, same supported subset, refusals that name
  the function and the parameter) applied to any method or closure instead of a
  constructor. Overrides may be partial: the parameters they name are taken as
  given, the rest are derived from the signature. This is the engine half of
  the adapters' upcoming `auto` mode, where a fully-typed property needs no
  provider method at all.

## 0.3.1 — 2026-08-15

- `Gen::forClass()` names the chain that reached a class it cannot instantiate:
  `Cannot generate …\Duration: it is not instantiable (reached through
  …\BreakerConfig -> …\Ratio -> …\Duration)`. A value object with a private
  constructor and named factories is usually several levels below the class you
  asked for, and naming only that class sent the reader hunting for which
  parameter pulled it in — the cycle and depth refusals already named their
  chains. Found by using `forClass()` on a real package rather than on a
  fixture.

## 0.3.0 — 2026-08-15

- Added `EdgeCases`, the explicit switch for the numeric boundary bias:
  `PropertyConfig(edgeCases: EdgeCases::None)` generates uniformly instead of
  returning an in-range edge value roughly one draw in five. The bias is right
  until the edges are what a property cannot use — a body discarding `0`, a
  range end that violates a precondition — where it costs one run in five and
  the discard budget pays. The roll that chooses an edge is still consumed
  under `None`, so the two modes stay aligned on the same seed: switching
  changes which values are edges rather than every draw after the first, which
  is what keeps a suite comparable to itself. jqwik's `FIRST` is deliberately
  absent — explicit examples and the corpus already run before the random
  phase, with values chosen rather than guessed.
- Added `Gen::forClass()`: a generator built from what a constructor already
  declares. Per parameter, in order — an override, the `@param` psalm type, the
  native type. The docblock wins because it says more: `int` and `int<0, 100>`
  are the same native type and a very different value space, and reading the
  narrower one is what keeps a validating constructor from rejecting four
  generated values in five. The supported subset is bounded and documented
  (`int<a, b>`, `positive-int` and friends, `non-empty-string`, `list<T>`,
  `array<K, V>`, literal unions such as `'draft'|'published'`, `?T`, unions,
  enums, `DateTimeImmutable`, and other classes followed to `maxDepth` with
  cycles refused by name); anything outside it throws naming the parameter
  rather than widening to a guess, because a guessed generator fails later, in
  somebody else's test. A constructor that rejects a value throws by default —
  that is information — and `skipInvalid: true` discards and redraws through
  the same `Gen::filter()` machinery, discarding exceptions only, never
  `Error`s.
- Added `RedisCorpus`: the regression corpus in Redis instead of a directory, so
  a falsification found on a laptop replays in CI and one found in CI replays on
  the next laptop. The stored document is byte-identical to the filesystem
  backend's, so moving a corpus between the two is a copy rather than a
  migration — asserted, not assumed. It takes a two-method client seam
  (`Runner\Redis\CorpusClient`), shipped over `ext-redis`
  (`PhpRedisCorpusClient`) and predis (`PredisCorpusClient`); a consumer with a
  pool or a namespaced wrapper can supply its own. Writes are optimistic — read,
  compare-and-set through one Lua script, retry — and give up quietly after
  `RedisCorpus::MAX_ATTEMPTS`, because a corpus is memory rather than a ledger
  and failing a passing run to record a counterexample is the wrong trade.
- Documented the corpus as a CI artifact: the three GitHub Actions steps that
  carry a corpus across runs, and why each exists. The combined cache action
  declares `post-if: success()`, so it never saves on the red job that just
  recorded the counterexample; `run_attempt` has to be in the key or a re-run
  writes nothing; `restore-keys` is what actually carries the corpus forward.
  Plus the two patterns beyond a cache — a committed fixture, and a store
  shared between CI and developers — and what must not be committed or shared.

## 0.2.1 — 2026-08-14

- The falsification message now ends with the shrink path
  (`Path:     value:1/value:3`), the same value `CounterExample::$path` has
  carried since 0.2.0. Replaying a descent is now a copy of one line plus the
  seed printed above it, instead of reading the path out of the counterexample
  programmatically. A run that shrank nothing has no path and the line is
  omitted rather than printed empty. Adapters that pin the message verbatim
  (the Testo adapter's golden) see one added line.

## 0.2.0 — 2026-08-14

- Added `Gen::swarm()` — swarm testing over a choice generator. Each generated
  case may use only a random, non-empty subset of the wrapped generator's
  variants, so the cases that never perform an operation at all stop being
  astronomically rare: over 200 eight-command sequences, 4 avoided one command
  by chance against 77 when swarmed. It accepts `Gen::oneOf()`,
  `Gen::elements()`, `Gen::frequency()` and `Gen::commands()` through the new
  `Swarmable` interface, which a custom choice generator can implement too;
  surviving `frequency` branches keep their weights. Shrinking stays inside the
  subset a case was drawn from and never widens back to the full alphabet —
  without that, a counterexample found without some operation would shrink into
  one containing it, and the finding would stop reproducing. The subset is
  drawn once per generated value; swarming `Gen::commands()` with a non-zero
  `minLength` can starve the sequence and throw `GenerationExhausted`, exactly
  as an unrestricted generator starved by its model does.

- Added the machine-readable distribution report. `PropertyFinished` now carries
  a `DistributionReport`: every `Classify` label as a `LabelShare` (count, share
  and the `cover()` threshold it was registered with), the discard tally, and
  `toArray()` for telemetry — the contents of the line an adapter prints, before
  it becomes a line, so a CI job or a test can read it without parsing text.
  Label shares are over the successful checks and the discard share is over the
  attempts, named apart so the two cannot be confused; a label that was required
  and never occurred is reported with a count of zero rather than omitted; and
  `coverageAssessed` says whether the run reached the coverage assessment at
  all, so a report never implies a verdict that a run which gave up or exhausted
  its budget never reached. `RunStatistics` carries the `cover()` requirements
  alongside the counts they are compared against, at every exit that builds one.
  A falsified run carries no report — it stops at the counterexample. The report
  is a projection of counters the phase already accumulated, computed once when
  the run finishes; printing stays with the adapters.
- Added shrink-path replay. A falsified property now reports the descent that
  produced its counterexample on `CounterExample::$path` (and in `toArray()` /
  `toJson()`) as `name:index` steps, where a step names a parameter — or an
  in-body draw under its `draw#N` pseudo-name — and the shrink candidate that
  was accepted. Passing it back through `PropertyConfig::$path`, together with
  the seed it came from, follows those steps instead of searching for them
  again: one body execution per accepted step instead of one per candidate
  tried. It does not skip the random phase; reaching the failing run still
  means executing the runs before it. A path is a debugging aid rather than a
  fixture — its steps index into shrink candidates, so editing a generator
  orphans it, which is what the regression corpus is for. A path that no longer
  applies is reported as the new `PathFailed` result carrying the new
  `PathViolationException`, naming the step that broke, and is never absorbed
  into a fresh search. Configurations that would leave the path a silent no-op
  (no explicit seed, a phase set without `Random` or `Shrink`, shrinking
  switched off, a wall-clock shrink budget, a `maxShrinks` below the path's own
  length, a malformed path) are rejected at construction. The failure message is unchanged: the path travels on the
  counterexample, and printing it is the adapters' half of the 0.2 line.
- Added `PropertyConfig::$derandomize`: with it set, a run without an explicit
  seed derives one from the property's id instead of drawing it at random, so
  the same property on the same code always selects the same inputs. The
  regression corpus only helps once a failure has been recorded; this covers
  the other side of that moment — a bug found locally reproduces in CI before
  any corpus entry exists, and a property that passes (and therefore records
  nothing) keeps a stable input distribution, which is what makes distribution
  numbers comparable between commits. An explicit seed still wins, and the
  mapping from a seed to the values it produces is untouched.
- Added shrink modes and switchable run phases to `PropertyConfig`.
  `ShrinkMode::Off` reports a counterexample exactly as generated (no trial, no
  shrink event); `shrinkBudgetMs` bounds the descent by wall clock and keeps
  the best candidate it reached, which `maxShrinks` could not do because it
  counts accepted steps rather than the tried candidates a descent actually
  spends its time on. A shrink budget deliberately trades determinism for a
  bounded descent — the corpus and an explicit seed remain the reproducible
  paths. A budget too large to convert into its own nanosecond deadline is
  rejected: an overflowed deadline is not a deadline.
- Added `Phase` and `PropertyConfig::$phases`: the stages of a run (examples,
  corpus replay, random, shrink) are now a set instead of a fixed sequence, so
  a pull request can replay only the corpus and the pinned examples, and a
  property can be measured with corpus replay off without deleting the corpus
  to do it. An empty set throws; a set without `Phase::Shrink` is exactly
  `ShrinkMode::Off`; `Phase::Corpus` gates replay only, and a fresh
  falsification is still recorded; without `Phase::Random` the result carries
  honest zero statistics and no coverage assessment, and passes only once the
  enabled earlier phases have. A phase set is validated element by element: a
  value that is not a `Phase` is rejected rather than silently skipped, since
  an unrecognised stage would make a property report green having checked
  nothing.
- Added `Gen::ipv6()`: IPv6 address strings in the canonical text form of
  RFC 5952 — lowercase hex, leading zeros stripped, the longest run of zero
  groups compressed to `::` (leftmost on a tie, never a single group). Each of
  the eight 16-bit groups shrinks toward zero, so the descent walks the
  shortened forms address parsers get wrong and ends at `::`. IPv4-mapped
  addresses, zone ids and the bracketed URL form are out of scope; `Gen::url()`
  still emits no IPv6 host.
- Documented `rasuvaeff/property-testing-names` — the person-name domain
  generator built on this engine — in both READMEs, `llms.txt` and the
  bundled skill.
- Documented two things the site never covered: a cookbook comparison
  [Faker vs property](https://rasuvaeff.github.io/property-testing-core/cookbook/faker-vs-property),
  which runs one UTF-8 truncation bug past a realistic-data generator and a
  shrinkable one and quotes what each reports (both falsify; one shrinks 30
  steps to another arbitrary name, the other one step to the boundary), and a
  Pest section on the PHPUnit adapter page — the scenario that already works
  (`uses()` plus the chain inside `it()`), why `id()` is not optional there,
  and why no `it(...)->forAll(...)` chain exists or is planned.
- Added `PropertyId::unstableWarning()`: the warning text for a property id
  derived from a closure (`Suite::{closure}` on PHP 8.3,
  `Suite::{closure:file:line}` from 8.4), or null when the id is stable. Such an
  id breaks the regression corpus without breaking anything visible — on 8.3
  every closure of a class shares one key, so two properties in a file overwrite
  each other's counterexample; from 8.4 the key carries a line number that any
  edit above shifts, orphaning yesterday's entry. The engine returns the
  sentence and prints nothing; an adapter shows it through the channel it
  already warns on.
- Fixed a numeric classification label reaching listeners as an int. PHP stores
  a numeric string such as `'42'` under an integer array key, so a label
  recorded with `Classify::label('42')` came back from the per-run buffer as
  `42` and travelled on to `RunPassed::$labels` — declared `list<string>`. The
  label is now handed back as the string the body recorded, and the internal
  counters declare the `array-key` they can actually hold instead of a `string`
  they cannot.

## 0.1.1 — 2026-08-10

- Added `MIGRATION.md`: the guide from the frozen `rasuvaeff/property-testing`
  2.x to this family — one Composer command for Testo projects, plus the
  custom-harness path (including where the `@internal` classes a harness used
  to reach for now live) and the PHPUnit path.
- Documented that a corpus values entry persists the failing input verbatim as
  plain JSON, and what that implies for generators that can produce
  sensitive-looking data (both READMEs, `llms.txt`).
- CI: added the `Adapter contract suite` job — both adapter packages are
  checked out at their default branch, pointed at the core under review
  through a path repository, and their test suites run. Documentation and CI
  only; no library changes.
- Added `resources/skills/rasuvaeff-property-testing-core/SKILL.md` and wired
  `extra.skills.source` in `composer.json`. The skill is decision-oriented
  (which generator, which phase mechanism) and auto-syncs into a consumer
  project's `.agents/skills/` via [`llm/skills`](https://github.com/roxblnfk/skills).
  Both READMEs document the consumer-side `skills.json` snippet for mirroring
  into `.claude/skills` / `.cursor/skills` via OS-level junctions/symlinks.
  Documentation and distribution metadata only; no library changes.

## 0.1.0 — 2026-08-09

- Extracted the framework-agnostic engine from `rasuvaeff/property-testing`
  2.8.1 with FQCNs preserved (namespace `Rasuvaeff\PropertyTesting`) — a
  drop-in split: generators, integrated shrinking, the property runner,
  the regression corpus, lifecycle events, and stateful/model-based testing.
- Promoted the `Runner` namespace, the event model (`Event\*`,
  `PropertyListener`) and the corpus surface to `@api`.
- Moved `Internal\CorpusStorage` to `Runner\FilesystemCorpus`, and
  `CorpusEntry`, `Clock`, `MonotonicClock` into the `Runner` namespace.
- Added `Gen::subset($values, $minSize, $maxSize)` (`SubsetArbitrary`):
  subsets of a fixed ordered set — duplicates rejected, source order
  preserved, size drawn uniformly, shrinking reduces size first and then
  moves kept elements toward earlier source positions; no discards.
- Declared `conflict` with `rasuvaeff/property-testing` (both packages ship
  the `Rasuvaeff\PropertyTesting` namespace; the frozen 2.x line is
  superseded by this family).
