<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Runner;

use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\Internal\CorpusDocument;
use Rasuvaeff\PropertyTesting\Runner\CorpusEntry;
use Rasuvaeff\PropertyTesting\Runner\FilesystemCorpus;
use Rasuvaeff\PropertyTesting\Runner\RedisCorpus;
use Rasuvaeff\PropertyTesting\Runner\TargetDirection;
use Rasuvaeff\PropertyTesting\Tests\Support\InMemoryCorpusClient;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The Redis backend against an in-memory client.
 *
 * Two things are pinned here that a live-server test would pin worse: the
 * document is the SAME one the filesystem backend writes (so a corpus is
 * portable between the two, which is the whole reason the codec was extracted),
 * and the optimistic write really re-reads and retries — a live Redis will not
 * lose a compare-and-set on demand, an in-memory double will.
 */
#[Test]
#[Covers(RedisCorpus::class)]
#[Covers(CorpusDocument::class)]
final class RedisCorpusTest
{
    private const ID = 'X::y';

    public function recallIsEmptyWithoutARecord(): void
    {
        Assert::same($this->corpus(new InMemoryCorpusClient())->recall(self::ID, ['x']), []);
    }

    public function remembersTheMinimisedInputAsAValuesEntry(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);

        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 4242), ['x']);

        $entries = $corpus->recall(self::ID, ['x']);
        Assert::same(count($entries), 1);
        Assert::true($entries[0]->isValues());
        Assert::same($entries[0]->arguments, ['x' => 51]);
        Assert::same($entries[0]->seed, 4242);
    }

    public function theStoredDocumentIsTheOneTheFilesystemBackendWrites(): void
    {
        // The portability claim, asserted rather than described: same bytes,
        // same key (the sha1 of the property id, under the prefix).
        $client = new InMemoryCorpusClient();
        $this->corpus($client)->remember(self::ID, $this->counterExample(['x' => 51], 4242), ['x']);

        $directory = sys_get_temp_dir() . '/prop-corpus-' . bin2hex(random_bytes(6));
        (new FilesystemCorpus($directory))->remember(self::ID, $this->counterExample(['x' => 51], 4242), ['x']);

        $file = $directory . '/' . sha1(self::ID) . '.json';
        $onDisk = (string) file_get_contents($file);
        @unlink($file);
        @unlink($file . '.lock');
        @rmdir($directory);

        Assert::same($client->documents['property-testing:corpus:' . sha1(self::ID)], $onDisk);
    }

    public function aDocumentOfAnotherFormatVersionIsLeftAsItIs(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $foreign = '{"format": 99, "property": "P::p", "entries": [{"kind": "future"}]}';
        Assert::true($client->compareAndSet('property-testing:corpus:' . sha1('P::p'), null, $foreign));

        foreach ([
            fn() => $corpus->remember('P::p', $this->counterExample(['x' => 1], 1), ['x']),
            static fn() => $corpus->prune('P::p', CorpusEntry::values(['x' => 1], 1)),
        ] as $write) {
            try {
                $write();
                Assert::fail('Expected a write over a foreign document to throw');
            } catch (\RuntimeException $e) {
                Assert::same($e->getMessage(), 'The corpus document of property "P::p" was written by another format version and is left as it is');
            }
        }

        Assert::same($client->get('property-testing:corpus:' . sha1('P::p')), $foreign);
        Assert::same($corpus->recall('P::p', ['x']), []);
    }

    public function targetsLiveUnderTheirOwnKeyAndReadLikeTheFilesystemDocument(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $targets = ['sum' => ['direction' => TargetDirection::Maximize, 'entries' => [['score' => 9.5, 'arguments' => ['x' => 9]]]]];

        Assert::same($corpus->recallTargets(self::ID, ['x']), []);

        $corpus->rememberTargets(self::ID, $targets, ['x']);

        Assert::same(array_keys($client->documents), ['property-testing:corpus:' . sha1(self::ID) . ':search']);
        Assert::same($corpus->recallTargets(self::ID, ['x']), $targets);
        Assert::same($corpus->recall(self::ID, ['x']), []);

        $dir = sys_get_temp_dir() . '/property-testing-search-' . bin2hex(random_bytes(4));
        mkdir($dir);
        (new FilesystemCorpus($dir))->rememberTargets(self::ID, $targets, ['x']);
        Assert::same($client->documents['property-testing:corpus:' . sha1(self::ID) . ':search'], file_get_contents($dir . '/' . sha1(self::ID) . '.search.json'));
        // The filesystem backend leaves its lock file beside the document. Not
        // glob() with GLOB_BRACE: musl builds of PHP do not define it.
        foreach (scandir($dir) ?: [] as $entry) {
            if (is_file($dir . '/' . $entry)) {
                unlink($dir . '/' . $entry);
            }
        }
        rmdir($dir);
    }

    public function rememberingTargetsReplacesTheDocumentAndAnEmptyPoolRemovesTheKey(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $corpus->rememberTargets(self::ID, ['sum' => ['direction' => TargetDirection::Minimize, 'entries' => [['score' => 1.0, 'arguments' => ['x' => 1]]]]], ['x']);
        $corpus->rememberTargets(self::ID, ['sum' => ['direction' => TargetDirection::Minimize, 'entries' => [['score' => 0.5, 'arguments' => ['x' => 0]]]]], ['x']);

        Assert::same($corpus->recallTargets(self::ID, ['x'])['sum']['entries'], [['score' => 0.5, 'arguments' => ['x' => 0]]]);

        $corpus->rememberTargets(self::ID, [], ['x']);

        Assert::same($client->documents, []);
    }

    public function rememberingTargetsRetriesALostRace(): void
    {
        $client = new InMemoryCorpusClient(failNextWrites: 2);
        $corpus = $this->corpus($client);
        $corpus->rememberTargets(self::ID, ['sum' => ['direction' => TargetDirection::Maximize, 'entries' => [['score' => 1.0, 'arguments' => ['x' => 1]]]]], ['x']);

        Assert::same($client->writes, 3);
        Assert::same(count($corpus->recallTargets(self::ID, ['x'])), 1);

        $exhausted = new InMemoryCorpusClient(failNextWrites: RedisCorpus::MAX_ATTEMPTS);

        try {
            $this->corpus($exhausted)->rememberTargets(self::ID, ['sum' => ['direction' => TargetDirection::Maximize, 'entries' => [['score' => 1.0, 'arguments' => ['x' => 1]]]]], ['x']);
            Assert::fail('Expected an exhausted write to throw');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), sprintf('The search document of property "%s" could not be written: %d compare-and-set attempts lost the race', self::ID, RedisCorpus::MAX_ATTEMPTS));
        }

        Assert::same($exhausted->writes, RedisCorpus::MAX_ATTEMPTS);
        Assert::same($exhausted->documents, []);
    }

    public function anEmptyCorpusIsAnAbsentKey(): void
    {
        // Pruning the last entry deletes the key rather than storing an empty
        // document — the same shape the filesystem backend has, where an empty
        // corpus is a missing file.
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        $entries = $corpus->recall(self::ID, ['x']);
        Assert::same(count($entries), 1);

        $corpus->prune(self::ID, $entries[0]);

        Assert::same($client->documents, []);
        Assert::same($corpus->recall(self::ID, ['x']), []);
    }

    public function accumulatesSeveralDistinctFailuresAndDedupesTheSameOne(): void
    {
        $corpus = $this->corpus(new InMemoryCorpusClient());

        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);
        $corpus->remember(self::ID, $this->counterExample(['x' => 77], 2), ['x']);
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 3), ['x']);

        $entries = $corpus->recall(self::ID, ['x']);

        Assert::same(count($entries), 2);
        // Newest first, and the re-recorded input is one entry carrying the
        // newest seed rather than two.
        Assert::same(array_map(static fn(CorpusEntry $e): mixed => $e->arguments['x'], $entries), [51, 77]);
        Assert::same($entries[0]->seed, 3);
    }

    public function capsEntriesAtTheConfiguredSize(): void
    {
        $corpus = new RedisCorpus(new InMemoryCorpusClient(), maxValues: 2, maxSeeds: 1);

        foreach ([1, 2, 3] as $x) {
            $corpus->remember(self::ID, $this->counterExample(['x' => $x], $x), ['x']);
        }

        $entries = $corpus->recall(self::ID, ['x']);

        Assert::same(count($entries), 2);
        Assert::same(array_map(static fn(CorpusEntry $e): mixed => $e->arguments['x'], $entries), [3, 2]);
    }

    public function aValuesEntryWhoseSignatureChangedIsSkipped(): void
    {
        $corpus = $this->corpus(new InMemoryCorpusClient());
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        // The property gained a parameter: the stored input is a different
        // input now, and replaying it would feed the body something else.
        Assert::same($corpus->recall(self::ID, ['x', 'y']), []);
    }

    public function anUnreadableDocumentIsAnEmptyCorpus(): void
    {
        $client = new InMemoryCorpusClient();
        $client->documents['property-testing:corpus:' . sha1(self::ID)] = 'not json at all';

        // A corrupt corpus must not fail a run that would otherwise pass.
        Assert::same($this->corpus($client)->recall(self::ID, ['x']), []);
    }

    public function aWriteThatLosesTheRaceIsRetried(): void
    {
        // Two attempts lost, the third wins: the entry is stored, and the
        // client saw three writes.
        $client = new InMemoryCorpusClient(failNextWrites: 2);
        $corpus = $this->corpus($client);

        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        Assert::same($client->writes, 3);
        Assert::same(count($corpus->recall(self::ID, ['x'])), 1);
    }

    public function aWriteThatKeepsLosingThrows(): void
    {
        // The runner turns the throw into CorpusFailed: a CorpusStored for a
        // document that never reached the server would be a lie.
        $client = new InMemoryCorpusClient(failNextWrites: RedisCorpus::MAX_ATTEMPTS + 1);
        $corpus = $this->corpus($client);

        try {
            $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);
            Assert::fail('Expected an exhausted write to throw');
        } catch (\RuntimeException $e) {
            Assert::same($e->getMessage(), sprintf('The corpus document of property "%s" could not be written: %d compare-and-set attempts lost the race', self::ID, RedisCorpus::MAX_ATTEMPTS));
        }

        Assert::same($client->writes, RedisCorpus::MAX_ATTEMPTS);
        Assert::same($corpus->recall(self::ID, ['x']), []);
    }

    public function pruningAnEntryThatIsNotStoredLeavesTheRest(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        $corpus->prune(self::ID, CorpusEntry::values(['x' => 999], 7));

        Assert::same(count($corpus->recall(self::ID, ['x'])), 1);
    }

    public function pruneSaysSoWhenTheEntryCannotBeReEncoded(): void
    {
        // Same contract as the filesystem backend: no key means no way to name
        // the stored bytes, and keyOf() never returns null, so a null key would
        // keep every entry and replay the record forever.
        $corpus = $this->corpus(new InMemoryCorpusClient());
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        try {
            $corpus->prune(self::ID, CorpusEntry::values(['x' => new \stdClass()], 1));

            Assert::fail('expected the unencodable entry to be reported');
        } catch (\RuntimeException $e) {
            Assert::string($e->getMessage())->contains('Could not re-encode the corpus entry');
        }

        Assert::same(count($corpus->recall(self::ID, ['x'])), 1);
    }

    public function seedEntriesFallBackAndPruneBySeed(): void
    {
        $corpus = $this->corpus(new InMemoryCorpusClient());
        // An object argument cannot be stored as values, so the entry is a seed.
        $corpus->remember(self::ID, $this->counterExample(['x' => new \stdClass()], 99), ['x']);

        $entries = $corpus->recall(self::ID, ['x']);
        Assert::same(count($entries), 1);
        Assert::false($entries[0]->isValues());
        Assert::same($entries[0]->seed, 99);

        $corpus->prune(self::ID, $entries[0]);

        Assert::same($corpus->recall(self::ID, ['x']), []);
    }

    public function theKeyPrefixIsConfigurable(): void
    {
        $client = new InMemoryCorpusClient();
        $corpus = new RedisCorpus($client, prefix: 'suite-42:');

        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        Assert::same(array_keys($client->documents), ['suite-42:' . sha1(self::ID)]);
    }

    public function anUnusableEntryDoesNotHideTheOnesBehindIt(): void
    {
        // A corrupt entry in the middle of a document must be skipped, not
        // treated as the end of the corpus — the entries after it are the
        // regressions that would silently stop replaying.
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 1), ['x']);

        $key = 'property-testing:corpus:' . sha1(self::ID);
        /** @var array{format: int, property: string, entries: list<array<string, mixed>>} $document */
        $document = json_decode($client->documents[$key], associative: true, flags: JSON_THROW_ON_ERROR);
        array_unshift($document['entries'], ['kind' => 'values', 'seed' => 'not an int']);
        $client->documents[$key] = json_encode($document, JSON_THROW_ON_ERROR);

        $entries = $corpus->recall(self::ID, ['x']);

        Assert::same(count($entries), 1);
        Assert::same($entries[0]->arguments, ['x' => 51]);
    }

    public function valuesEntriesComeBackBeforeSeedEntries(): void
    {
        // Cheapest first: a values entry costs one run, a seed entry costs the
        // whole random phase.
        $corpus = $this->corpus(new InMemoryCorpusClient());
        $corpus->remember(self::ID, $this->counterExample(['x' => new \stdClass()], 1), ['x']);
        $corpus->remember(self::ID, $this->counterExample(['x' => 51], 2), ['x']);

        $entries = $corpus->recall(self::ID, ['x']);

        Assert::same(count($entries), 2);
        Assert::true($entries[0]->isValues());
        Assert::false($entries[1]->isValues());
    }

    public function pruningFromTheMiddleLeavesAList(): void
    {
        // The kept entries must stay a list: a gapped array encodes as a JSON
        // object, which is no longer the document the filesystem backend writes.
        $client = new InMemoryCorpusClient();
        $corpus = $this->corpus($client);

        foreach ([1, 2, 3] as $x) {
            $corpus->remember(self::ID, $this->counterExample(['x' => $x], $x), ['x']);
        }

        $entries = $corpus->recall(self::ID, ['x']);
        Assert::same(count($entries), 3);

        $corpus->prune(self::ID, $entries[1]);

        Assert::same(
            array_map(static fn(CorpusEntry $e): mixed => $e->arguments['x'], $corpus->recall(self::ID, ['x'])),
            [3, 1],
        );

        // And the document still holds a JSON array. Dropping the middle entry
        // without reindexing leaves gaps, which json_encode renders as an
        // object — readable by this decoder, and no longer the document the
        // filesystem backend writes.
        /** @var array{entries: mixed} $document */
        $document = json_decode(
            $client->documents['property-testing:corpus:' . sha1(self::ID)],
            associative: true,
            flags: JSON_THROW_ON_ERROR,
        );
        Assert::true(is_array($document['entries']) && array_is_list($document['entries']));
    }

    private function corpus(InMemoryCorpusClient $client): RedisCorpus
    {
        return new RedisCorpus($client);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function counterExample(array $arguments, int $seed): CounterExample
    {
        return new CounterExample(
            seed: $seed,
            runsBeforeFailure: 0,
            originalArguments: $arguments,
            shrunkArguments: $arguments,
        );
    }

    /**
     * The caps are counts, and a negative one is not a smaller cap: it makes
     * `CorpusDocument::cap()` drop every entry, so the corpus records nothing
     * and says nothing about it. Zero is a real answer — "keep no entries of
     * this kind" — and stays accepted.
     */
    public function aNegativeCapIsRefusedWhileZeroIsAValidCap(): void
    {
        $client = new InMemoryCorpusClient();

        try {
            new RedisCorpus($client, maxValues: -1);

            Assert::fail('expected a negative maxValues to be refused');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'Redis corpus maxValues must not be negative, got -1');
        }

        try {
            new RedisCorpus($client, maxSeeds: -1);

            Assert::fail('expected a negative maxSeeds to be refused');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'Redis corpus maxSeeds must not be negative, got -1');
        }

        $zero = new RedisCorpus($client, maxValues: 0, maxSeeds: 0);
        $zero->remember(self::ID, $this->counterExample(['x' => 1], 1), ['x']);

        Assert::same($zero->recall(self::ID, ['x']), []);
    }

    /**
     * An empty prefix writes bare sha1 keys into whatever else lives on the
     * instance. `RedisDsn` promises a non-empty prefix; the direct constructor
     * is the other way in.
     */
    public function anEmptyPrefixIsRefused(): void
    {
        try {
            new RedisCorpus(new InMemoryCorpusClient(), prefix: '');

            Assert::fail('expected an empty prefix to be refused');
        } catch (\InvalidArgumentException $e) {
            Assert::same($e->getMessage(), 'Redis corpus prefix must not be empty');
        }
    }
}
