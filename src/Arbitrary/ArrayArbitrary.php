<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Arbitrary;

use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Internal\BlockRemovals;
use Rasuvaeff\PropertyTesting\Internal\Bounds;
use Rasuvaeff\PropertyTesting\Internal\ComponentShrinks;
use Rasuvaeff\PropertyTesting\Random;
use Rasuvaeff\PropertyTesting\Shrinkable;

/**
 * Generates lists whose elements come from a delegate arbitrary and shrinks
 * them by length toward the empty array (removing blocks of elements, down
 * to single ones, from every position), then element-by-element through
 * each element's own shrink tree.
 *
 * Element shrink trees are captured at generation time, so elements produced
 * by transformed arbitraries ({@see \Rasuvaeff\PropertyTesting\Gen::map()},
 * {@see \Rasuvaeff\PropertyTesting\Gen::flatMap()}) shrink correctly.
 *
 * @template TElement
 * @implements ArbitraryInterface<list<TElement>>
 * @api
 */
final readonly class ArrayArbitrary implements ArbitraryInterface
{
    /**
     * @param ArbitraryInterface<TElement> $element
     */
    public function __construct(
        private ArbitraryInterface $element,
        private int $minSize = 0,
        private int $maxSize = 100,
    ) {
        Bounds::size('Gen::arrayOf()', 'minSize', 'maxSize', $minSize, $maxSize);
    }

    /**
     * @return Shrinkable<list<TElement>>
     */
    #[\Override]
    public function generate(Random $random): Shrinkable
    {
        $size = $random->int($this->minSize, $this->maxSize);

        // Guard size 0 explicitly: range(1, 0) === [1, 0], so a naive range() would
        // yield two elements and an empty list would never be generated.
        return $this->tree($size === 0 ? [] : array_map(
            fn(int $i): Shrinkable => $this->element->generate($random),
            range(1, $size),
        ));
    }

    /**
     * @param list<Shrinkable<TElement>> $elements
     *
     * @return Shrinkable<list<TElement>>
     */
    private function tree(array $elements): Shrinkable
    {
        $value = array_map(static fn(Shrinkable $element): mixed => $element->value, $elements);

        return Shrinkable::of($value, function () use ($elements): \Generator {
            if ($elements === []) {
                return;
            }

            // 1. Length first: remove contiguous blocks — the whole list, then
            //    halves, quarters, …, single elements, from every offset. Dropping
            //    elements is the most aggressive simplification, and single
            //    removal is what isolates a failing element in the middle. Never
            //    shrink below minSize, so the candidate stays in the generated
            //    domain (e.g. a nonEmptyArrayOf never shrinks to []).
            foreach (BlockRemovals::of(count($elements), $this->minSize) as [$offset, $length]) {
                yield $this->tree([...array_slice($elements, 0, $offset), ...array_slice($elements, $offset + $length)]);
            }

            // 2. Then elements: shrink one element at a time through its own tree,
            //    keeping the array length fixed. Psalm >= 7.47 resolves the class
            //    template to `mixed` inside a first-class callable, which then no
            //    longer matches what ComponentShrinks::of() infers from $elements;
            //    the annotation restates tree()'s declared signature.
            /** @var \Closure(list<Shrinkable<TElement>>): Shrinkable<list<TElement>> $rebuild */
            $rebuild = $this->tree(...);

            foreach (ComponentShrinks::of($elements, $rebuild) as $candidate) {
                yield $candidate;
            }
        });
    }
}
