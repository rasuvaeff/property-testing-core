<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\CounterExample;
use Rasuvaeff\PropertyTesting\Event\CorpusFailed;
use Rasuvaeff\PropertyTesting\Event\CorpusPruned;
use Rasuvaeff\PropertyTesting\Event\CorpusStored;
use Rasuvaeff\PropertyTesting\Runner\Corpus;
use Rasuvaeff\PropertyTesting\Runner\CorpusEntry;
use Rasuvaeff\PropertyTesting\Runner\SearchCorpus;
use Rasuvaeff\PropertyTesting\Target;

/**
 * A {@see Corpus} for the length of one run, and the one place its failures
 * are handled. A corpus that throws (a Redis server refusing the connection, a
 * client error) is reported as a {@see CorpusFailed} event — visible without
 * being the property's failure: the corpus is memory, not a verdict, and its
 * infrastructure failing must not fail, or abort, the property.
 *
 * A failed {@see Corpus::recall()} drops the corpus for the rest of the run. A
 * failed write is only announced: the entry simply stays, and a fresh
 * counterexample is still recorded.
 *
 * @internal
 */
final class CorpusSession
{
    /** @param list<string> $parameterNames */
    public function __construct(
        private ?Corpus $corpus,
        private readonly Listeners $listeners,
        private readonly string $propertyId,
        private readonly array $parameterNames,
    ) {}

    /** @return list<CorpusEntry> */
    public function recall(): array
    {
        if (!$this->corpus instanceof Corpus) {
            return [];
        }

        try {
            return $this->corpus->recall($this->propertyId, $this->parameterNames);
        } catch (\Throwable $failure) {
            $this->listeners->emit(new CorpusFailed($this->propertyId, 'recall', $failure));
            $this->corpus = null;

            return [];
        }
    }

    public function prune(CorpusEntry $entry): void
    {
        $corpus = $this->corpus;

        if ($corpus instanceof Corpus && $this->completes('prune', fn() => $corpus->prune($this->propertyId, $entry))) {
            $this->listeners->emit(new CorpusPruned($this->propertyId, $entry->isValues(), $entry->seed));
        }
    }

    public function remember(CounterExample $counterExample): void
    {
        $corpus = $this->corpus;

        if ($corpus instanceof Corpus && $this->completes('remember', fn() => $corpus->remember($this->propertyId, $counterExample, $this->parameterNames))) {
            $this->listeners->emit(new CorpusStored($this->propertyId, $counterExample));
        }
    }

    /**
     * Seeds the pool of a search with the inputs an earlier one ended on, when
     * the corpus keeps them. Answers whether the pool may be stored back with
     * {@see rememberTargets()}: a recall that threw drops the corpus for the
     * search only, and the counterexample it may find is still remembered.
     */
    public function recallTargets(SearchPool $pool): bool
    {
        if (!$this->corpus instanceof SearchCorpus) {
            return false;
        }

        try {
            $recalled = $this->corpus->recallTargets($this->propertyId, $this->parameterNames);
        } catch (\Throwable $failure) {
            $this->listeners->emit(new CorpusFailed($this->propertyId, 'recallTargets', $failure));

            return false;
        }

        foreach ($recalled as $label => $target) {
            // A stored numeric label decodes to an int key, whatever the
            // corpus declares.
            $label = strval($label);
            // A label the body now pushes the other way, or never
            // reported this run, has nothing to resume from.
            if ((Target::directions()[$label] ?? null) === $target['direction']) {
                $pool->recall($label, $target['direction'], $target['entries']);
            }
        }

        return true;
    }

    public function rememberTargets(SearchPool $pool): void
    {
        $corpus = $this->corpus;

        if ($corpus instanceof SearchCorpus) {
            $this->completes('rememberTargets', fn() => $corpus->rememberTargets($this->propertyId, $pool->export(), $this->parameterNames));
        }
    }

    /**
     * Whether one write completed. When it threw, the failure is announced.
     *
     * @param 'remember'|'prune'|'rememberTargets' $operation
     * @param \Closure(): void $call
     */
    private function completes(string $operation, \Closure $call): bool
    {
        try {
            $call();
        } catch (\Throwable $failure) {
            $this->listeners->emit(new CorpusFailed($this->propertyId, $operation, $failure));

            return false;
        }

        return true;
    }
}
