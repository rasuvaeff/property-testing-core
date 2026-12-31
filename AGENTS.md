# AGENTS.md — property-testing-core

Guidance for AI agents working on this package. Read before changing code.

## What this is

The framework-agnostic property-based testing **engine**, extracted from
`rasuvaeff/property-testing` 2.8 with FQCNs preserved (namespace
`Rasuvaeff\PropertyTesting`). It owns: the `Gen` facade and every `Arbitrary`
(`ArbitraryInterface`, `Shrinkable` integrated-shrinking trees, `Random`),
`Assume`/`Classify`/in-body `Gen::draw()`, the `Runner` namespace
(`PropertyRunner`, `PropertyDefinition`/`PropertyConfig`, the
`TrialExecutor`/`TrialOutcome` seam with `CallableTrialExecutor`, the closed
`PropertyResult` hierarchy, `Corpus`/`CorpusEntry`/`FilesystemCorpus`,
`Clock`/`MonotonicClock`), the event model (`Event\*`, `PropertyListener`),
the public exceptions, and `StateMachine` (model-based testing).

It knows nothing about test frameworks. Adapters live in separate packages:
`rasuvaeff/property-testing-testo` (the old `#[Property]` attribute and Testo
interceptor) and `rasuvaeff/property-testing-phpunit` (fluent trait). This
package declares `conflict` with the frozen `rasuvaeff/property-testing` —
both ship the same namespace.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **Preserve seed determinism.** `tests/SeedDeterminismVectorsTest.php` is the
   observable definition of `FilesystemCorpus::SEQUENCE_EPOCH` — a diff there
   means the generated sequence for a given seed shifted: revert the change or
   bump the epoch in the same commit. Never repin silently.
4. **Preserve shrinking termination.** Every branch of a `Shrinkable` tree
   must be finite and no candidate may equal its parent value. The runner
   additionally skips candidates whose value equals the current one.
5. **Preserve the public contract.** The engine never reads env, never prints,
   never exits, and never throws for a property outcome — it returns a
   `PropertyResult` whose failing members carry the established exception
   types and message formats. Update README (both languages) + tests with any
   API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.
`composer.lock` is gitignored (library).

## Invariants & gotchas

- **Where the engine lives.** `PropertyRunner` orders the phases and owns the
  exit (`finish()`); the work is in `Internal\`: `FixedInputs` (examples and
  recorded values), `CorpusSession` (every corpus call and its failure),
  `RandomPhase` (sampling or `ExhaustiveWalk`, then the verdict), `CheckLoop`
  (one input: budget, body, accounting, exits), `TargetSearch`, `Shrinker` and
  `PathReplay` over `ShrinkTrials`. A corpus fails in two scopes: a `recall()`
  that threw drops it for the whole run, a `recallTargets()` that threw for the
  search only. The clock is read in a fixed order; an extra reading moves
  budgets and elapsed times.
- **The engine is env-free.** `PropertyRunner` reads no environment; adapters
  resolve `PROPERTY_RUNS`/`PROPERTY_SEED`/`PROPERTY_VERBOSE`/`PROPERTY_DB`
  into a `PropertyConfig` and a `Corpus`. Core parses, never reads:
  `EnvironmentOverrides::*` takes a raw `getenv()` value, `CorpusFactory::fromDsn()`
  takes a `PROPERTY_DB` value. Nothing in `src/` calls `getenv()`, and no helper
  should be added that does — `FilesystemCorpus::fromEnv()` was exactly that and
  built a directory named after whatever it was handed, so a Redis DSN became a
  directory called `redis:/host:port` (removed in 0.10).
- **This package's own property-style tests cannot use `#[Property]`** — the
  attribute lives in the `-testo` adapter, which depends on this package
  (a circular dev dependency). They drive the engine directly through
  `tests/Support/Check::property()`, which rethrows a failing outcome so the
  usual counterexample message surfaces.
- **Sequential-only.** `Classify` (labels, tables, coverage requirements),
  `Target` (scores + the per-property direction registry) and `DrawContext`
  (the `Gen::draw()` replay tape and the `Gen::note()` notes) are
  process-local statics, armed and drained around every body execution, with
  a defensive flush at the start of `run()`. The runner drains coverage
  requirements on every exit path of the random phase — **after** the flaky
  replays on the falsification path, because a replay executes the body and
  re-arms them — and drains the target directions in `finish()`. Do not add
  concurrency without redesigning them.
- **The search document is not the regression document.** `SearchCorpus`
  (`recallTargets`/`rememberTargets`) is a separate optional interface, the
  way `Enumerable` and `Swarmable` are separate from `ArbitraryInterface`:
  adding a method to the published `Corpus` would break every implementer.
  `FilesystemCorpus` writes `<sha1>.search.json` beside `<sha1>.json`,
  `RedisCorpus` the `:search` key beside the regression key, both through
  `Internal\SearchDocument` (its own `FORMAT_VERSION`). The three regression
  guards (seed-vs-values, parameter names, `SEQUENCE_EPOCH`) do not apply to
  it and must not be made to; it is replaced whole after every search phase.
- **Exhaustive mode decides once, before any phase**, in
  `Internal\ExhaustiveWalk::decide()`: either every parameter's generator
  is `Enumerable` with a finite domain and the product fits the budget, or
  the reason goes on `RunStatistics::$exhaustiveDeclined`. The walk
  (`Internal\Domain::cartesian()`) is seed-independent by construction and a
  corpus seed entry replays the same walk. `Enumerable::domainSize()` answers
  `null` for a wrapper over an unbounded source and saturates at
  `PHP_INT_MAX` otherwise — never overflow to a float. In-body draws are
  not parameters and stay random.
- **A generated value never carries a closure.** `RuleSequence` takes the
  machine factory in `run($factory)`, not in its constructor, so a
  falsified result still serializes and the corpus never sees a `Closure` —
  the split `StateMachine::check($sequence, $factory)` already makes. Found
  by review on the first cut of #143; `RuleSequenceTest` pins it.
- **`Gen::composite()` draws from per-position streams**, derived from one
  seed captured at generation time (`crc32($seed . '/' . $position)`): a
  shrink candidate replays the prefix and re-draws the suffix, so a later
  draw whose generator did not change comes back as it was, and one whose
  generator changed (a `max` over a shrunk `min`) is re-drawn through the
  new range rather than replayed as a node of the old one. Do not replay the
  suffix by position — that was the first cut, and it left `[0, 53]` where
  `[0, 5]` was the minimum. Depth is capped like in-body draws.
- **`Gen::withEdgeCases()` rolls on the run's stream but leaves the inner
  sequence untouched**, so `SeedDeterminismVectorsTest` did not move and
  the epoch stayed at 2 through 0.12. It ignores `EdgeCases::None` on
  purpose (explicit opt-in beats a global opt-out), and skips the index
  roll when there is exactly one edge value. The built-in string bias of 1.3
  (`Boundary::strings()`, one roll per `StringArbitrary` draw) is the
  opposite case: it rolls inside the generator, obeys `EdgeCases::None`,
  shifted the vectors, and took the epoch to 3. 1.4 took it to 4: a docblock
  union with a collection member (`int|string[]`, `list<int>|list<bool>`) is
  read member by member now, where `[]`/`list<>` used to swallow the whole
  union. A boundary string must stay
  inside the generator's own domain — that is why `stringFrom()`/`bytes()`
  have none and the ASCII alphabet gets only `''`, `' '`, `'0'`.
- **Event model.** Events carry engine data only — property id, seed,
  attempts, arguments, labels, elapsed time, failures, counterexamples;
  framework types never appear in an event. A listener exception aborts the
  run (deliberately not caught in `emit()`); a listener can never change the
  outcome. The exact per-outcome event sequences are pinned by the adapter
  packages' characterization suites — an extra, missing or reordered event is
  an observable engine change.
- `Random` uses an object-scoped `\Random\Randomizer` (MT19937), NOT the
  global `mt_srand`/`mt_rand` — same seed, same sequence, regardless of
  intervening random calls.
- **PHP 8.2 is the floor, kept for parity with `testo/testo`** (#205). That
  makes this package an exception to the monorepo's PHP 8.3 style rules: no
  typed class constants (`private const X`, not `private const int X`), no
  `new readonly class`, no 8.3+ built-ins (`json_validate()`, `mb_str_pad()`,
  `Randomizer::getFloat()`…). `rector.php` uses the `php82` set and
  `.php-cs-fixer.php` `@PHP82Migration` for this reason — do not "restore" them
  from `templates/`. `Random::float()` reproduces `getFloat(0.0, 1.0,
  ClosedOpen)` bit for bit with `getInt()`; `RandomTest` checks it against the
  native call on 8.3+. Changing that formula shifts every float generator —
  golden rule 3 applies. The PHP 8.2 CI job is the only place psalm sees an
  8.3-only call, since psalm checks built-ins against the PHP it runs on.
  `#[\Override]` stays: 8.2 ignores an unknown attribute.
- **A shrink candidate is accepted on failure identity, not on failure.**
  `FailureIdentity` (built once per descent, compared against the ORIGINAL
  failure and never against the last accepted one) is the exception class plus
  the place in the property's own file: the throwable's own line when the body
  threw it, otherwise the innermost frame in that file, and the scan stops at
  `PropertyRunner`'s own file so frames beyond the engine — an adapter's
  `check()` call sits in the test file too — name no place. Never compare the
  throwable's `getFile()`/`getLine()` alone: PHPUnit raises every constraint
  failure from `Constraint::fail()` and Testo every comparison from `Assert`,
  so that criterion tells two assertions of one body apart from nothing. Never
  compare traces or frame counts either: a failure reached through recursion
  arrives on a stack of a different height on every input, and a criterion that
  noticed would refuse every smaller candidate and report the input it started
  from. When the place is unknown on either side, the class is the whole
  identity, deliberately — the pre-1.1 behaviour, not a stall. The bound is the
  file of `PropertyRunner`, not of `Internal\Shrinker`: the original failure is
  raised below the check loop and a candidate's below the shrinker, and the
  entry point is the only engine frame both stacks share.
- In-body draw shrinking is replay-tape-based and intentionally does NOT
  re-validate replayed nodes (fast-check `gen()` model). A regrown tape breaks
  the finite-tree termination argument, so accepted steps are capped by
  `Internal\Shrinker::MAX_DRAW_SHRINK_STEPS` whenever the tape is non-empty. Do
  not remove the cap or add re-validation.
- **The regression corpus must never replay a different input than it
  recorded.** Three guards enforce that: (1) a counterexample carrying
  `draw#N` pseudo-arguments is stored as a SEED, never as values; (2)
  `FilesystemCorpus::recall()` drops a values entry whose argument names are
  not exactly the property's current parameters and orders values by the
  parameter list; (3) `FilesystemCorpus::SEQUENCE_EPOCH` fences seed entries
  off — bump it in any release that shifts the seed→values mapping (see
  golden rule 3). Values entries are exempt by design.
- **`FilesystemCorpus` writes are atomic and serialised by a cross-process
  flock.** `remember()`/`prune()` do read-modify-write behind the directory's
  one `.corpus.lock` file (`FilesystemCorpus::LOCK_FILE`; the per-property
  `<sha1>.json.lock` files of 0.5 and earlier are left alone); `write()` goes
  through a temp file + `rename()`. Do not remove the lock or switch back to a
  bare `file_put_contents()`. **A write that cannot complete throws** (lock
  path is a symlink, temp path occupied, short write, failed rename, foreign
  format version) — the runner turns it into `CorpusFailed`, and `CorpusStored`
  means the document is on disk. Do not reintroduce a quiet `return` in those
  branches: that was #136. The on-disk format is
  byte-compatible with `rasuvaeff/property-testing` 2.8 — `FORMAT_VERSION`
  does not change just because classes moved.
- `ValueCodec` sends EVERY float through a tagged envelope, as text —
  `json_encode()` renders an integral float as an integer literal, so an
  unenveloped float decodes back as an int. Do not "optimise" finite floats
  back to raw JSON numbers.
- Psalm 6.16 crashes on the `NAN` constant in `src/` —
  `ValueCodec::decodeFloat()` computes it with `fdiv(0.0, 0.0)` for that
  reason.
- **`ArbitraryInterface`, `Shrinkable` and `Enumerable` carry a template
  default (`@template TValue = mixed`) — keep it.** Psalm >= 7.46 reports a
  generic named without type arguments in a parameter, return or property
  declaration as `MissingTypeArguments` (an error at levels 1–2), and a bare
  `ArbitraryInterface` is how the whole family writes "any generator"
  (`array<string, ArbitraryInterface>` in every adapter and consumer
  docblock). The default keeps those valid; passing a typed
  `ArbitraryInterface<int>` where the bare name is declared stays clean. The
  templates must stay invariant: `Swarmable<TValue>` is invariant and
  `OneOfArbitrary` `@implements` it, so `@template-covariant TValue` on the
  core types is rejected (`InvalidTemplateParam`). A new generic needs type
  arguments at every declaration or a default of its own. `ArrayArbitrary`
  restates `tree()`'s signature on its first-class callable because Psalm
  >= 7.47 resolves the class template to `mixed` there; keep that annotation
  in step with `tree()`.
- `Gen::filter()` retries up to 100 times then throws `GenerationExhaustedException`;
  the runner catches it at the generation step and reports `GenerationFailed`.
  **Any other throwable at the generation step** (a buggy `map`/`flatMap`
  closure, a constructor rejecting a drawn value) ends `run()` with a thrown
  `GenerationErrorException` carrying the phase's seed and the 1-based attempt,
  the original as `previous` (#185). It is deliberately not a `PropertyResult`:
  the closed hierarchy stays closed, and the body never ran on that input.
  Both catches sit in `Internal\RandomPhase::run()` and
  `Internal\TargetSearch::run()`; a new generation site needs both. A throw
  inside a shrink candidate's map is not this case — the candidate is simply not
  accepted.
  Sized collections (`uniqueArrayOf`, `dictOf`, `commands`) guarantee their
  minimum or throw — never return a too-small value.
- `yield from` inside a generator that already `yield`ed causes integer-key
  collisions. Spread inner shrink candidates with an explicit `foreach` +
  `yield`.
- Shrink trees are built at generation time; `FlatMappedArbitrary` captures
  one extra seed at `generate()` to regenerate the dependent value
  deterministically — do not replace it with ambient randomness.
  `Shrinkable::shrinks()` re-invokes its closure on every call; children must
  be re-derivable (pure closures over immutable state).
- Stateful validity is enforced at RUN time, not shrink time:
  `CommandSequenceArbitrary` shrinks by pure list drop/element-shrink WITHOUT
  re-validating; `StateMachine::check()` skips commands whose precondition a
  dropped step invalidated. The skip-on-replay is the contract.
- Serialization contract (pinned by
  `tests/Runner/PropertyResultSerializationTest.php`): the engine adds no
  unserializable state of its own — every result survives `serialize()` under
  `zend.exception_ignore_args=1`; the portable format is
  `CounterExample::toArray()`.
- Tests obtain shrink trees only via generation: `tests/Support/Trees.php`.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **Every engine change is gated by both adapters' suites.** The
  `Adapter contract suite (testo|phpunit)` job in `build.yml` checks out
  `rasuvaeff/property-testing-{testo,phpunit}` at their default branch, points
  them at *this* checkout through a Composer path repository, and runs their
  `composer test`. That is where the event-sequence and message-format
  characterizations live — they are not duplicated here, so a change that
  reorders an event or reflows a message goes green locally and red there.
  The job asserts the path install took effect (`composer show` prints a
  `path :` line) precisely so it cannot silently pass against the released
  core from Packagist. Its path-repository `versions` override follows the
  current core release (`1.9.0`); both adapters require `^1.2`, so it is
  accepted without touching them. When core moves to a version
  they do not accept, this job is *supposed* to fail until the adapters are
  updated — do not paper over it by widening the override. Keeping it in step
  is part of a core release, not an afterthought: the pin sat at `0.7.0` while
  both adapters had moved to `^0.8`.

  **`docs/.api-workspace/composer.json` is the same class of pin and is part of
  the same checklist.** It carries a caret constraint per adapter and a path
  version for core. A caret on a `0.x` version pins a *minor*, so a stale
  constraint does not drift forward: the weekly `docs.yml` rebuild keeps
  re-reflecting the same old adapter release, and the "never more than a week
  behind" comment in that workflow describes a mechanism the constraint has
  switched off. It sat at `^0.6`/`^0.5` while the adapters were at 0.9/0.7.
  Bump all three numbers in the release PR, then `make docs-api` and commit the
  snapshot.
  Same recipe locally, from the monorepo root. **Both** adapters, not just
  `-testo` — they exercise different halves of the contract, and an engine
  change can break one while the other stays green:

  ```bash
  failed=''
  for adapter in testo phpunit; do
    docker run --rm -v "$PWD":/repo -w "/repo/property-testing-$adapter" composer:2 sh -c '
        set -e
        cleanup() { composer config --unset repositories.core; rm -f composer.lock; }
        trap cleanup EXIT
        composer config repositories.core "{\"type\":\"path\",\"url\":\"../property-testing-core\",\"options\":{\"versions\":{\"rasuvaeff/property-testing-core\":\"1.9.0\"}}}"
        composer update
        composer test
    ' || failed="$failed $adapter"
  done
  [ -z "$failed" ] || { echo "ADAPTER SUITES FAILED:$failed"; false; }
  ```

  Both halves of the status handling are load-bearing, and they fail the same
  way for different reasons:

  - inside the container, `sh -c` has no `errexit`, so a plain
    `update; test; cleanup` sequence runs the cleanup after a failing
    `composer test` and exits with *cleanup's* status. `set -e` plus a
    `trap ... EXIT` runs the cleanup while preserving `$?`;
  - outside it, `|| echo …` inside the loop would swallow the same failure one
    level up: the loop continues, the last command succeeds, and the whole
    snippet exits 0. Collect the failures and re-raise after the loop.

  A recipe that exits 0 on a red adapter suite is worse than no recipe — the
  reader is an agent whose golden rule is not to claim "done" without a green
  run.

  Never leave that `repositories` key or a `composer.lock` in the adapter.

- **The family documentation site lives in `docs/` and is checked, not
  proofread.** `npm run docs:build` (or `make docs-build`) regenerates
  `docs/src/api/**` from the reflection snapshot, runs
  `docs/scripts/check-integrity.mjs`, builds, then runs
  `check-anchors.mjs`. Three more checkers are separate on purpose:
  `make docs-cookbook` needs PHP (it re-runs `examples/case-studies/*.php`
  and diffs stdout against the block under each page's
  `<!-- case-study-output: … -->` marker), `make docs-links` needs the
  network, `make docs-vale` needs `vale` on PATH. Rules that are easy to
  trip:
  - a new page must be linked from `docs/src/.vitepress/config.ts` — an
    orphan page is an error, not an oversight;
  - `docs/src/api/**` is generated. Fix the PHP docblock, then
    `make docs-api` (which reinstalls `docs/.api-workspace`, re-reflects all
    three packages and rewrites the pages). Editing a generated page is
    silently undone by the next build;
  - `COMPLETENESS_BUDGET` in `check-integrity.mjs` only ever goes down.
    A new undocumented parameter fails the build; when the count drops, the
    checker says so and the constant is lowered in the same commit;
  - the site is EN-only, and Vale's rule set is Microsoft's minus the
    exclusions listed with their reasons in `.vale.ini`. Do not add an
    exclusion to silence a finding that is simply correct;
  - VitePress compiles markdown through Vue: a literal `{{` in prose is
    interpolated and throws at render time while the build still exits 0.
    Wrap it in `<code v-pre>`.
- **`tests/Integration/` needs a live Redis, and CI has one.** The
  `Integration (Redis)` job runs a digest-pinned `redis:7-alpine` service and
  `vendor/bin/testo --suite=Integration`. It installs `ext-redis` deliberately:
  the suite runs every scenario against every client it can build, so without
  the extension only predis would be exercised and half of what `RedisCorpus`
  ships would never meet a real server. Locally the suite skips itself unless
  `REDIS_HOST` is set:

  ```bash
  docker run -d --name property-redis -p 6379:6379 redis:7-alpine
  REDIS_HOST=127.0.0.1 vendor/bin/testo --suite=Integration
  ```

  What the live suite is for is narrow and worth keeping narrow: that the Lua
  compare-and-set really refuses a stale expectation on Redis, and that a
  document written through a client is byte-identical to the filesystem one.
  Everything else about `RedisCorpus` is unit-tested against an in-memory
  client, which is what keeps it mutation-covered — an env-gated suite
  contributes no killed mutants.
- **CI steps live in [`rasuvaeff/ci`](https://github.com/rasuvaeff/ci).** The
  workflows here keep the jobs, their names and the PHP matrix, and call
  `rasuvaeff/ci/<action>@v1`. Fix a step there, not here. Job names are
  required checks and `release.yml` looks them up: do not rename them. Any
  other `uses:` must reference a 40-char commit SHA with a `# vN` comment.
  Verify with `zizmor --persona=auditor .github/`.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit;
  and `examples/` if usage changed); update `CHANGELOG.md` when releasing.
- `MIGRATION.md` and `docs/src/guide/migrating-from-2x.md` are two renderings
  of one document — the root file for the tarball and GitHub, the docs page
  for the site (with in-site cross-links instead of relative paths). Any
  change to one goes into the other in the same commit. Deliberately a rule
  and not a generator: the site's exit criterion is that no page is assembled
  from a file that moves in the normal working cycle.
- Re-run `composer build`; if the change affects public API or release safety,
  also run `make release-check`. Paste the output.
