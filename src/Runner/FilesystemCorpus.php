<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Runner;

use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\Internal\CorpusDocument;
use Rasuvaeff\PropertyTesting\Internal\SearchDocument;
use Rasuvaeff\PropertyTesting\Internal\ValueCodec;

/**
 * Opt-in on-disk corpus of a property's past failures, replayed before the random
 * phase so a fixed bug stays fixed (fast regression replay).
 *
 * A failure is recorded as its minimised input whenever {@see ValueCodec} can
 * represent every argument as data — such an entry replays as a single run and
 * survives changes to the generation sequence. Inputs that cannot be represented
 * (objects, closures, in-body `Gen::draw()` pseudo-arguments) fall back to storing
 * the run's seed, which reproduces the failure only while the generation sequence
 * is unchanged; {@see SEQUENCE_EPOCH} fences those entries off when it is not.
 *
 * Takes the directory to write under; it reads no environment of its own, like
 * the rest of the engine. Adapters resolve `PROPERTY_DB` into a corpus through
 * {@see CorpusFactory::fromDsn()}, which picks this class or {@see RedisCorpus}
 * by the value's scheme. One file per property (`<sha1(id)>.json`) keeps the
 * directory gitignore-friendly.
 *
 * @psalm-import-type Targets from SearchCorpus
 *
 * @api
 */
final readonly class FilesystemCorpus implements Corpus, SearchCorpus
{
    /**
     * On-disk layout version. A file written by a different version is ignored
     * wholesale rather than guessed at.
     */
    public const FORMAT_VERSION = 1;

    /**
     * Generation-sequence epoch. Seed entries reproduce a failure only while the
     * seed→values mapping holds, so bump this in any release that shifts the
     * generated sequence (new boundary bias, changed draw order, a rewritten
     * arbitrary) — older seed entries are then dropped instead of replaying a
     * different input under the guise of a regression. Values entries carry the
     * input itself and are unaffected.
     */
    public const SEQUENCE_EPOCH = 4;

    /**
     * Whether the writability probe already ran for this instance: a readonly
     * property holding a mutable object, so the probe runs once per corpus
     * rather than once per property.
     */
    private \stdClass $probe;

    /**
     * A values entry costs one run; a seed entry costs a whole random phase
     * (`runs` checks), so the two are capped separately. Oldest entries are
     * evicted first.
     */
    private const MAX_VALUE_ENTRIES = 8;

    private const MAX_SEED_ENTRIES = 2;

    /**
     * The directory's lock file; never removed (see {@see withLock()}). The
     * per-property `<sha1>.json.lock` files of 0.5 and earlier are left alone —
     * a process on that version may still hold one.
     */
    private const LOCK_FILE = '.corpus.lock';

    /**
     * @param string $directory The directory the documents live in; created by the first recall (which also checks, once per instance, that it is a writable directory) or write.
     *
     * @throws \InvalidArgumentException When $directory is empty — the paths would then be built
     *         under the filesystem root, which is never the corpus anyone meant.
     */
    public function __construct(
        private string $directory,
    ) {
        if ($directory === '') {
            throw new \InvalidArgumentException('The corpus directory must not be empty');
        }

        $this->probe = new \stdClass();
    }

    /**
     * The usable entries recorded for $id, cheapest first (values before seeds,
     * most recently recorded first within each kind).
     *
     * Unusable entries are silently skipped: a corrupt file, a foreign format
     * version, a value the codec can no longer decode (renamed enum), a seed from
     * a superseded {@see SEQUENCE_EPOCH}, or a values entry whose argument names
     * no longer match $parameterNames (the property's signature changed, so
     * replaying it would feed the body a different input).
     *
     * @param list<string> $parameterNames The property method's current parameters, in order.
     * @return list<CorpusEntry>
     *
     * @throws \RuntimeException On the first recall only, when the directory is not, or cannot
     *         become, a writable directory.
     */
    #[\Override]
    public function recall(string $id, array $parameterNames): array
    {
        $this->probeOnce();

        $values = [];
        $seeds = [];

        foreach ($this->read($id) as $raw) {
            $entry = CorpusDocument::hydrate($raw, $parameterNames, self::SEQUENCE_EPOCH);

            if (!$entry instanceof CorpusEntry) {
                continue;
            }

            if ($entry->isValues()) {
                $values[] = $entry;
            } else {
                $seeds[] = $entry;
            }
        }

        return [...$values, ...$seeds];
    }

    /**
     * Records $counterExample as the newest entry for $id, preferring its
     * minimised arguments over the bare seed.
     *
     * Either the document is on disk when this returns, or it throws: a
     * write that could not complete — the lock file replaced by a link, the
     * temp path occupied, a short write on a full disk, a failed rename, a
     * document held by another format version — is reported, never skipped
     * in silence. The runner turns the exception into a
     * {@see \Rasuvaeff\PropertyTesting\Event\CorpusFailed} event and goes on
     * without the corpus; the property's outcome is untouched, but nobody is
     * told a counterexample was recorded when it was not.
     *
     * @param list<string> $parameterNames The property method's current parameters, in order.
     *
     * @throws \RuntimeException When the document could not be written.
     */
    #[\Override]
    public function remember(string $id, CounterExample $counterExample, array $parameterNames): void
    {
        $this->withLock(
            $id,
            function () use ($id, $counterExample, $parameterNames): void {
                $this->refuseForeignFormat($id);

                $entry = CorpusDocument::encodeEntry($counterExample, $parameterNames, self::SEQUENCE_EPOCH);
                $key = CorpusDocument::keyOf($entry);

                // Newest first, without the previous copy of the same input.
                $kept = array_filter(
                    $this->read($id),
                    static fn(array $raw): bool => CorpusDocument::keyOf($raw) !== $key,
                );

                $this->write($id, CorpusDocument::cap([$entry, ...$kept], self::MAX_VALUE_ENTRIES, self::MAX_SEED_ENTRIES));
            },
        );
    }

    /**
     * Drops $entry from $id's corpus — the replay no longer fails, so the
     * regression is fixed and the entry has served its purpose.
     *
     * @throws \RuntimeException When the entry cannot be re-encoded to the key that identifies it,
     *         or when the document could not be written.
     */
    #[\Override]
    public function prune(string $id, CorpusEntry $entry): void
    {
        $this->withLock(
            $id,
            function () use ($id, $entry): void {
                $this->refuseForeignFormat($id);

                // A hydrated entry re-encodes to the very bytes it was read from,
                // so the key identifies the same stored entry.
                $encoded = $entry->isValues()
                    ? CorpusDocument::valuesEntry($entry->arguments, array_keys($entry->arguments), $entry->seed, self::SEQUENCE_EPOCH)
                    : CorpusDocument::seedEntry($entry->seed, self::SEQUENCE_EPOCH, $entry->runsBeforeFailure, $entry->edgeCases);

                if ($encoded === null) {
                    // keyOf() never returns null, so a null key would match
                    // nothing and leave the entry to be replayed forever. Say so
                    // instead: the runner turns this into a CorpusFailed event.
                    throw new \RuntimeException(sprintf(
                        'Could not re-encode the corpus entry of property "%s" to prune it',
                        $id,
                    ));
                }

                $key = CorpusDocument::keyOf($encoded);

                $kept = array_values(array_filter(
                    $this->read($id),
                    static fn(array $raw): bool => CorpusDocument::keyOf($raw) !== $key,
                ));

                $this->write($id, $kept);
            },
        );
    }

    /**
     * A passing property never writes, and a missing document reads as empty,
     * so a corpus directory that can never be written stayed silent until the
     * first falsification. The first recall checks it once — the directory is
     * created if missing, nothing else is left behind — and throws on failure,
     * which the runner reports as a `CorpusFailed` event; later recalls read
     * as usual, so one broken corpus is one warning, not one per property.
     *
     * @throws \RuntimeException When the directory is not, or cannot become, a writable directory.
     */
    private function probeOnce(): void
    {
        if (isset($this->probe->done)) {
            return;
        }

        $this->probe->done = true;

        if (!is_dir($this->directory)) {
            if (file_exists($this->directory)) {
                throw new \RuntimeException(sprintf('Corpus directory "%s" is not a directory', $this->directory));
            }

            if (!@mkdir($this->directory, 0o777, recursive: true) && !is_dir($this->directory)) {
                throw new \RuntimeException(sprintf('Corpus directory "%s" does not exist and cannot be created', $this->directory));
            }
        }

        if (!is_writable($this->directory)) {
            throw new \RuntimeException(sprintf('Corpus directory "%s" is not writable', $this->directory));
        }
    }

    /**
     * The stored entries for $id as raw (still encoded) arrays, or an empty list
     * when there is no readable corpus.
     *
     * @return list<array<string, mixed>>
     */
    private function read(string $id): array
    {
        $content = $this->readFile($this->path($id));

        return $content === null ? [] : CorpusDocument::decode($content, self::FORMAT_VERSION);
    }

    /**
     * The content of $file, or null when there is no readable file there.
     */
    private function readFile(string $file): ?string
    {
        if (!is_file($file)) {
            return null;
        }

        // Suppressed like every other filesystem call here: the file can be
        // removed or made unreadable between the is_file() above and this read,
        // and a raw E_WARNING out of best-effort memory would land in the middle
        // of the suite's output.
        $content = @file_get_contents($file);

        return $content === false ? null : $content;
    }

    /**
     * The best inputs recorded for $id's targets — the search document,
     * apart from the regression document, so neither reader mistakes the
     * other's entries for its own.
     *
     * @param string $id The property id.
     * @param list<string> $parameterNames The property method's current parameters, in order.
     *
     * @return Targets
     */
    #[\Override]
    public function recallTargets(string $id, array $parameterNames): array
    {
        $content = $this->readFile($this->searchPath($id));

        return $content === null ? [] : SearchDocument::decode($content, $parameterNames);
    }

    /**
     * Replaces the search document of $id, under the same lock and with the
     * same atomic write as the regression document; an empty pool removes it.
     *
     * @param string $id The property id.
     * @param Targets $targets The pool, by label.
     * @param list<string> $parameterNames The property method's current parameters, in order.
     *
     * @throws \RuntimeException When the document could not be written.
     */
    #[\Override]
    public function rememberTargets(string $id, array $targets, array $parameterNames): void
    {
        $this->withLock(
            $id,
            function () use ($id, $targets, $parameterNames): void {
                $this->writeFile($id, $this->searchPath($id), SearchDocument::encode($id, $targets, $parameterNames));
            },
        );
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @throws \RuntimeException When the document did not reach its path.
     */
    private function write(string $id, array $entries): void
    {
        $this->writeFile(
            $id,
            $this->path($id),
            $entries === [] ? null : CorpusDocument::encode($id, $entries, self::FORMAT_VERSION),
        );
    }

    /**
     * Put $payload at $file through a temp file and an atomic rename, or
     * remove the file when there is no payload.
     *
     * @throws \RuntimeException When the document did not reach its path.
     */
    private function writeFile(string $id, string $file, ?string $payload): void
    {
        if ($payload === null) {
            if (is_file($file)) {
                // @ suppresses the benign "no such file" warning when a
                // concurrent prune already removed it.
                @unlink($file);
            }

            return;
        }

        // Temp file + atomic rename: a reader sees either the previous or the
        // new document, never a partial one; a process killed mid-write (OOM,
        // signal, full disk) leaves the previous file intact rather than a
        // truncated JSON document that read() would silently drop.
        $pid = getmypid();

        if ($pid === false) {
            throw new \RuntimeException('Could not determine the current process id');
        }

        $tmp = dirname($file) . '/.' . basename($file) . '.' . $pid . '.tmp';

        // O_EXCL ('x'): create the temp file, or fail if the path already
        // exists. The path is derived from the property id and pid, so on a
        // shared corpus directory an attacker can predict it and pre-plant a
        // symlink; a plain write would follow it and overwrite whatever it
        // points at. Refusing the existing path turns that arbitrary write into
        // a refused corpus write — reported, and harmless to the property.
        $handle = @fopen($tmp, 'x');

        // The write runs under the property's lock, so no other writer can be
        // using this path right now: a regular file here is an orphan left by
        // a writer killed between create and rename, under a pid that has come
        // around again (pid 1 in a container, a recycled range under
        // paratest). Left alone it would refuse every later write of this
        // property for good. Reclaim it and create once more; anything else
        // at the path — a symlink, a directory — keeps the refusal.
        if ($handle === false && $this->reclaimOrphan($tmp)) {
            $handle = @fopen($tmp, 'x');
        }

        if ($handle === false) {
            throw new \RuntimeException(sprintf(
                'Could not create the corpus temp file of property "%s": the path "%s" is occupied',
                $id,
                $tmp,
            ));
        }

        // The length check keeps a full disk from shrinking the corpus: a
        // partially written temp file renamed over the previous document would
        // be the very torn write the temp file exists to prevent — only worse,
        // because the rename makes it durable. On any short or failed write the
        // previous document stays untouched.
        $written = @fwrite($handle, $payload);
        @fclose($handle);

        if ($written !== \strlen($payload)) {
            @unlink($tmp);

            throw new \RuntimeException(sprintf(
                'Could not write the corpus document of property "%s" in full; the previous document is kept',
                $id,
            ));
        }

        if (!@rename($tmp, $file)) {
            // A failed rename (e.g. Windows, when a concurrent reader holds the
            // destination open) must not leave the temp file behind; the corpus
            // simply keeps its previous state.
            @unlink($tmp);

            throw new \RuntimeException(sprintf(
                'Could not move the corpus document of property "%s" into place; the previous document is kept',
                $id,
            ));
        }
    }

    /**
     * Whether an orphaned temp file at $tmp was removed. Only a regular file
     * that is not a symlink qualifies — a link is exactly the planted path the
     * exclusive create exists to refuse.
     */
    private function reclaimOrphan(string $tmp): bool
    {
        return !is_link($tmp) && is_file($tmp) && @unlink($tmp);
    }

    /**
     * Runs $action under an exclusive cross-process lock keyed by $id, so the
     * read-modify-write in {@see remember()} and {@see prune()} stays consistent
     * under `infection --threads=max` and parallel CI jobs sharing a corpus
     * directory. The runner is sequential within a single PHP process, so the
     * lock only mediates inter-process access.
     */
    private function withLock(string $id, \Closure $action): void
    {
        if (!is_dir($this->directory)) {
            // @ suppresses the benign "file exists" warning when a concurrent
            // writer already created the directory.
            @mkdir($this->directory, 0o777, recursive: true);
        }

        // One lock for the directory rather than one per property: a lock file
        // cannot be removed safely once created (a waiter may hold the old
        // inode while a newcomer creates a fresh one, and two writers proceed),
        // so per-property locks accumulated one file per property for good.
        // Writes are rare and short; serialising them across properties costs
        // nothing measurable.
        $path = rtrim($this->directory, '/') . '/' . self::LOCK_FILE;

        if (is_link($path)) {
            // A pre-planted link would be opened for writing (nothing is ever
            // written through it, but the same threat model refuses the temp
            // path). Refuse, do not follow — and say so.
            throw new \RuntimeException(sprintf(
                'Could not lock the corpus for property "%s": "%s" is a symbolic link',
                $id,
                $path,
            ));
        }

        $lock = @fopen($path, 'c');

        if ($lock === false) {
            throw new \RuntimeException(sprintf('Could not open the corpus lock file for property "%s"', $id));
        }

        try {
            if (!flock($lock, LOCK_EX)) {
                throw new \RuntimeException(sprintf('Could not lock the corpus for property "%s"', $id));
            }

            $action();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Refuses to write over a document another format version wrote. Such a
     * document reads as empty, and a write would replace it — the newer (or
     * older) version's entries lost without a trace. It is left as it is;
     * that version keeps its memory and this one goes without, which is
     * reported rather than passed off as a recorded counterexample.
     *
     * @throws \RuntimeException
     */
    private function refuseForeignFormat(string $id): void
    {
        $file = $this->path($id);

        if (!is_file($file)) {
            return;
        }

        $content = @file_get_contents($file);

        if (is_string($content) && CorpusDocument::isForeignFormat($content, self::FORMAT_VERSION)) {
            throw new \RuntimeException(sprintf(
                'The corpus document of property "%s" was written by another format version and is left as it is',
                $id,
            ));
        }
    }

    private function path(string $id): string
    {
        return rtrim($this->directory, '/') . '/' . sha1($id) . '.json';
    }

    private function searchPath(string $id): string
    {
        return rtrim($this->directory, '/') . '/' . sha1($id) . '.search.json';
    }
}
