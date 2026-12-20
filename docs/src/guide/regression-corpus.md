---
title: "Regression corpus"
description: "PROPERTY_DB replays every past falsifying input before the random phase, so a fixed bug can never silently come back."
---

# Regression corpus

Set `PROPERTY_DB` to a directory and every falsified property records its failure
there. On the next run the recorded failures are replayed **first** (unless the
attribute pins its own `seed`): one that still fails is reported immediately for
fast feedback, one that no longer fails — or that the property now discards via
`Assume::that()` — is pruned. A property accumulates several past failures, so
fixing the newest one does not lose the older ones.

A seed replay that can neither reproduce the failure nor pass — it gave up on
discards, ran out of its time budget, missed a `Classify::cover()` gate, timed
out on an input — is inconclusive. The entry is kept, the property goes on to
its random phase, and a `CorpusReplayInconclusive` event is emitted (the
adapters print it as a `replay inconclusive` warning). Failing the property
there used to turn one machine's flake into a red that every machine sharing
the corpus saw on every run.

`FilesystemCorpus` checks its directory once per instance, on the first
recall: a missing directory is created (nothing else is left behind), and a
path that is a regular file, cannot be created or is not writable raises a
`CorpusFailed` (operation `recall`) for that first property only. A passing
property never writes, so such a corpus used to stay silent until the first
falsification. The property's outcome does not change.

A failure is recorded in one of two ways:

| Entry | When | Replay | Reported as |
|---|---|---|---|
| Values | Every minimised argument is representable as data: `null`, scalars, arrays, enum cases, byte strings | One run with the exact recorded input | `RegressionViolationException` |
| Seed | Anything else — objects, closures, or in-body `Gen::draw()` values in the counterexample | The whole random phase, re-run with that seed | `PropertyViolationException` |

Values entries are preferred: they cost a single run, and they keep working when
the generation sequence shifts, because they carry the input rather than a
recipe for regenerating it. Seed entries are the fallback and are dropped when
the package's generation sequence changes (they would otherwise replay a
different input under the guise of a regression). A seed entry also records how
many runs the recorded failure survived, and its replay extends a lowered run
count up to that attempt — otherwise the replay would pass early and prune a
regression that is still alive. A values entry is also dropped
when the property's signature no longer matches the recorded argument names — a
renamed or added parameter makes the stored input a different input.

Storage is one small JSON file per property (`<sha1(id)>.json`, at most 8 values
entries and 2 seed entries, oldest evicted first); add the directory to
`.gitignore`.

## The corpus as a CI artifact

A corpus is the only memory a property has between runs, and CI is where most
falsifications happen — on a machine that is destroyed when the job ends. Left
alone, the counterexample CI just found dies with the runner, and the property
starts from nothing on the next push.

On GitHub Actions, three steps fix that. They look redundant and are not: each
one exists because of a specific way this silently fails.

```yaml
- name: Restore property regression corpus
  uses: actions/cache/restore@<sha> # vN
  with:
    path: build/property-db
    key: property-db-${{ github.run_id }}-${{ github.run_attempt }}
    restore-keys: property-db-

- name: Test
  env:
    PROPERTY_DB: ${{ github.workspace }}/build/property-db
  run: composer test

- name: Save property regression corpus
  if: ${{ !cancelled() }}
  uses: actions/cache/save@<sha> # vN
  with:
    path: build/property-db
    key: property-db-${{ github.run_id }}-${{ github.run_attempt }}
```

**`restore` and `save` are split, not combined.** The combined `actions/cache`
action declares `post-if: success()`, so its save step does not run on a red
job — and a red job is exactly when the corpus was written. The failing run
records the counterexample, the job fails, the save never happens, and the one
scenario the corpus exists for is the one it misses. (`save-always: true` was
the upstream workaround and is deprecated, with splitting the actions as the
recommended replacement.)

**`run_attempt` belongs in the key.** On a re-run, `github.run_id` is
unchanged; without the attempt the key already exists, `save` reports
`Cache already exists` and writes nothing.

**`restore-keys` is what carries the corpus forward.** The exact key is unique
per attempt, so it never hits; the prefix falls back to the most recent
previous cache. Without the restore step the corpus only survives *within* one
job, not across pushes.

## Sharing a corpus between CI and a developer

A cache is per-repository and one-directional in practice: CI writes it, and
nobody's laptop reads it. Two patterns go further, and they answer different
questions.

| Pattern | Who reads it | What it is good for |
|---|---|---|
| Cache (above) | the next CI run | a falsification found in CI keeps being replayed there |
| Committed fixture | everyone, forever | a specific counterexample worth keeping under review, copied into `tests/fixtures/` |
| Shared store (Redis) | CI and developers | one corpus for a team, so a failure found anywhere is replayed everywhere |

### The shared store is Redis

Point `PROPERTY_DB` at a DSN instead of a directory and the same corpus lives
on a Redis instance both CI and a laptop can reach:

```bash
PROPERTY_DB=redis://redis.internal:6379/2?prefix=checkout-suite: vendor/bin/testo
PROPERTY_DB_PASSWORD=… PROPERTY_DB=rediss://redis.internal:6380 vendor/bin/testo
```

`rediss://` is TLS, the path is the database index, and `prefix` and `timeout`
are query parameters — the shape predis, Symfony and the IANA registration all
agree on. A path that is not a database index, or any scheme that is neither
`redis` nor `rediss`, is refused rather than reinterpreted as a directory.
Credentials in the userinfo of a DSN are refused too: `PROPERTY_DB` is echoed in
diagnostics and lands in CI logs, so the password goes in
`PROPERTY_DB_PASSWORD` (see
[Environment overrides](/guide/controlling-runs/env-overrides)).

The engine writes the byte-identical document to either store, so moving a
corpus between the two is a copy. Redis writes are optimistic rather than
locked: a write that loses a race re-reads and retries a handful of times, then
throws. A corpus is memory, not a ledger — losing one entry to a storm of
concurrent writers costs a replay — but it is no longer lost in silence.

Neither store can fail the property, and neither fails in silence: a write it
cannot complete (Redis losing every compare-and-set; on disk the lock file
replaced by a symlink, the temp path occupied, a full disk, a failed rename;
in either store a document held by another format version) throws, and the runner reports it as a `CorpusFailed` event.
`CorpusStored` is emitted only once the document is stored, and `CorpusPruned`
only once the prune went through — a prune that fails is a `CorpusFailed` and
recording carries on. Every `CorpusFailed` is printed as one `corpus
unavailable (<operation>): <reason>` warning without `PROPERTY_VERBOSE`
([`DiagnosticListener`](/api/classes/Runner/DiagnosticListener)); a DSN in an
error message never carries its query string.

[`RedisCorpus`](/api/classes/Runner/RedisCorpus) is also usable directly, with
your own client behind its `CorpusClient` seam;
[`CorpusFactory::fromDsn()`](/api/classes/Runner/CorpusFactory) is what turns a
`PROPERTY_DB` value into one, and it picks `ext-redis` over predis when the
extension is loaded.

The committed fixture is the honest way to keep one important counterexample:
copy the JSON document out of the corpus directory into the repository, and it
becomes a reviewable file that a code review can see. It is also the only one
of the three that survives a cache eviction.

::: warning What not to commit
The same rule as above, sharpened by review: a values entry *is* generator
output. A corpus from a property whose generators touch a real value space
does not belong in a repository, a cache that other jobs can read, or a store
shared beyond the people who may see that data.
:::

::: warning Corpus inherits your inputs' sensitivity
`PROPERTY_DB` writes falsifying arguments to disk verbatim — a values entry
*is* generator output, not synthetic noise. If a property's generators can
produce credential-shaped or personal data (fed real fixtures, wrapping a
production value space), the corpus directory can too. Don't make it
world-readable, and don't commit it alongside a property like that. See
[Security](/guide/security).
:::

## The search document

Both backends also implement [`SearchCorpus`](/api/classes/Runner/SearchCorpus),
the adaptive example database of [targeted search](/guide/targeted-search): a
separate document per property (`<sha1(id)>.search.json`, the `:search` key)
holding the best-scoring inputs per `Target` label, replaced whole after each
search phase. It never mixes with the regression entries above, and none of
their recall and prune rules apply to it.

