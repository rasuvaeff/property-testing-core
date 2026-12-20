<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Arbitrary;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Enumerable;
use Rasuvaeff\PropertyTesting\Internal\Domain;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * A delegate arbitrary with author-supplied boundary values: one draw in
 * {@see self::BIAS_DENOMINATOR} is one of the edge values instead of what the
 * delegate generates, and every value the delegate does generate shrinks
 * through the edge values first, in the order they were listed, before its
 * own tree.
 *
 * The bias is scoped to this generator and explicit, so it ignores the
 * run-wide {@see \Rasuvaeff\PropertyTesting\Runner\EdgeCases} mode: an
 * opt-in beats a global opt-out. The roll consumes the run's randomness like
 * the built-in boundary bias does, so the delegate's own sequence is
 * unchanged for a seed — only what this wrapper selects is new.
 *
 * An edge value drawn outright shrinks to the edge values listed before it,
 * so the first one is the most-preferred minimum. A candidate equal (`===`)
 * to the value it would replace is skipped: no candidate equals its parent.
 *
 * @template T
 * @implements Enumerable<T>
 * @api
 */
final readonly class EdgeCasedArbitrary implements Enumerable
{
    private const BIAS_DENOMINATOR = 5;

    /**
     * The largest delegate domain {@see domainSize()} enumerates to count the
     * edge values it lacks; above it the count is an upper bound.
     */
    private const EXACT_COUNT_LIMIT = 100_000;

    /** @var non-empty-list<T> */
    private array $edgeCases;

    /**
     * @param ArbitraryInterface<T> $inner The delegate that generates everything but the edge draws.
     * @param list<T> $edgeCases The boundary values, most-preferred minimum first; at least one.
     */
    public function __construct(
        private ArbitraryInterface $inner,
        array $edgeCases,
    ) {
        if ($edgeCases === []) {
            throw new \InvalidArgumentException('Gen::withEdgeCases() requires at least one edge value');
        }

        $this->edgeCases = $edgeCases;
    }

    /**
     * @param Random $random The run's stream: one roll for edge-versus-delegate, then the delegate's draws.
     *
     * @return Shrinkable<T>
     */
    #[\Override]
    public function generate(Random $random): Shrinkable
    {
        if ($random->int(1, self::BIAS_DENOMINATOR) === 1) {
            $count = count($this->edgeCases);

            return $this->edge($count === 1 ? 0 : max(0, $random->int(0, $count - 1)));
        }

        return $this->wrap($this->inner->generate($random));
    }

    /**
     * The delegate's domain plus every edge value it does not already hold
     * (compared with `===`). Counting them means enumerating the delegate, so
     * above {@see EXACT_COUNT_LIMIT} the answer is an upper bound — every
     * distinct edge value counted as new — which only a domain far above any
     * exhaustive budget ever needs.
     */
    #[\Override]
    public function domainSize(): ?int
    {
        $inner = Domain::sizeOf($this->inner);

        if ($inner === null) {
            return null;
        }

        $extra = $inner <= self::EXACT_COUNT_LIMIT ? count($this->extraEdges()) : count($this->distinctEdges());

        return Domain::plus($inner, $extra);
    }

    /**
     * The edge values the delegate does not hold first, in declaration order
     * and each once, then the delegate's own domain: an exhaustive walk meets
     * the boundary first, as a sampled run is biased to.
     *
     * @throws \LogicException When the delegate has no finite domain ({@see domainSize()} is null).
     */
    #[\Override]
    public function enumerate(): iterable
    {
        if (!$this->inner instanceof Enumerable) {
            throw new \LogicException('Gen::withEdgeCases(): the inner generator has no finite domain to enumerate');
        }

        foreach ($this->extraEdges() as $index) {
            yield $this->edge($index);
        }

        foreach ($this->inner->enumerate() as $node) {
            yield $this->wrap($node);
        }
    }

    /**
     * The index of the first occurrence of every distinct edge value.
     *
     * @return array<int<0, max>, T>
     */
    private function distinctEdges(): array
    {
        $distinct = [];

        foreach ($this->edgeCases as $index => $edge) {
            if (!in_array($edge, $distinct, strict: true)) {
                $distinct[$index] = $edge;
            }
        }

        return $distinct;
    }

    /**
     * The indexes of the distinct edge values the delegate's domain lacks.
     *
     * @return list<int<0, max>>
     */
    private function extraEdges(): array
    {
        $members = [];

        if ($this->inner instanceof Enumerable) {
            /** @var Shrinkable<T> $node */
            foreach ($this->inner->enumerate() as $node) {
                $members[] = $node->value;
            }
        }

        $extra = [];

        foreach ($this->distinctEdges() as $index => $edge) {
            if (!in_array($edge, $members, strict: true)) {
                $extra[] = $index;
            }
        }

        return $extra;
    }

    /**
     * The edge value at $index, shrinking to the edge values listed before it.
     *
     * @param int<0, max> $index
     *
     * @return Shrinkable<T>
     */
    private function edge(int $index): Shrinkable
    {
        $value = $this->edgeCases[$index];

        return Shrinkable::of($value, function () use ($index, $value): \Generator {
            for ($earlier = 0; $earlier < $index; ++$earlier) {
                if ($this->edgeCases[$earlier] === $value) {
                    continue;
                }

                yield $this->edge($earlier);
            }
        });
    }

    /**
     * A delegate-generated node whose candidates start with every edge value.
     *
     * @param Shrinkable<T> $inner
     *
     * @return Shrinkable<T>
     */
    private function wrap(Shrinkable $inner): Shrinkable
    {
        /** @var Shrinkable<T> $result */
        $result = Shrinkable::of($inner->value, fn(): \Generator => $this->shrinksFor($inner));

        return $result;
    }

    /**
     * @param Shrinkable<T> $inner
     *
     * @return \Generator<int, Shrinkable<T>>
     */
    private function shrinksFor(Shrinkable $inner): \Generator
    {
        foreach ($this->edgeCases as $index => $edge) {
            if ($edge === $inner->value) {
                continue;
            }

            yield $this->edge($index);
        }

        foreach ($inner->shrinks() as $smaller) {
            yield $this->wrap($smaller);
        }
    }
}
