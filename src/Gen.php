<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting;

use Closure;
use DateTimeImmutable;
use Rasuvaeff\PropertyTesting\Arbitrary\ArrayArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\BoolArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\BytesArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\CharsetStringArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\ClassArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\CommandSequenceArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\CompositeArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\ConstantArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\DateTimeArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\DictionaryArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\EdgeCasedArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\FilteredArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\FlatMappedArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\FloatArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\FrequencyArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\IntArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\MappedArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\NullableArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\OneOfArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\RandomEngineArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\RecordArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\StringArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\SubsetArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\SwarmArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\TupleArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\UniqueArrayArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\UuidArbitrary;
use Rasuvaeff\PropertyTesting\Internal\DrawContext;
use Rasuvaeff\PropertyTesting\Internal\Ipv6Formatter;
use Rasuvaeff\PropertyTesting\Internal\LeafFallbackArbitrary;
use Rasuvaeff\PropertyTesting\Internal\NaughtyStrings;
use Rasuvaeff\PropertyTesting\Internal\ParameterGenerators;
use Rasuvaeff\PropertyTesting\Internal\RegexCompiler;
use Rasuvaeff\PropertyTesting\Internal\RuleMachine;
use Rasuvaeff\PropertyTesting\Internal\RuleSequenceArbitrary;

/**
 * Facade with static factories for the built-in {@see ArbitraryInterface}s.
 *
 * Each factory returns a ready-to-use arbitrary; values are never generated
 * directly through Gen — that happens inside the property runner, which threads
 * the seedable {@see Random} through every generator so runs are reproducible.
 * The one exception is {@see sample()}, a debugging aid that eagerly generates
 * values from a given arbitrary.
 *
 * @api
 */
final class Gen
{
    private const ALPHA = 'abcdefghijklmnopqrstuvwxyz';
    private const ALNUM = 'abcdefghijklmnopqrstuvwxyz0123456789';

    private function __construct()
    {
        // Static facade; not instantiable.
    }

    /**
     * Integers spanning PHP_INT_MIN..PHP_INT_MAX.
     *
     * @return ArbitraryInterface<int>
     */
    public static function int(): ArbitraryInterface
    {
        return new IntArbitrary();
    }

    /**
     * @param int<min, max> $min
     * @param int<min, max> $max
     *
     * @return ArbitraryInterface<int>
     */
    public static function intBetween(int $min, int $max): ArbitraryInterface
    {
        return new IntArbitrary($min, $max);
    }

    /**
     * Positive integers (1..PHP_INT_MAX).
     *
     * @return ArbitraryInterface<int>
     */
    public static function intPositive(): ArbitraryInterface
    {
        return new IntArbitrary(1, PHP_INT_MAX);
    }

    /**
     * Floats in the half-open range [0.0, 1.0).
     *
     * @return ArbitraryInterface<float>
     */
    public static function float(): ArbitraryInterface
    {
        return new FloatArbitrary(0.0, 1.0);
    }

    /**
     * Floats in the half-open range [$min, $max) — $max itself is never drawn,
     * exactly as {@see float()} never draws 1.0. A degenerate range
     * (`$min === $max`) has that one value. Shrinks to the point of the range
     * nearest to zero, which is never $max: for a range at or below zero that
     * is the largest float under it.
     *
     * @return ArbitraryInterface<float>
     */
    public static function floatBetween(float $min, float $max): ArbitraryInterface
    {
        return new FloatArbitrary($min, $max);
    }

    /**
     * @return ArbitraryInterface<bool>
     */
    public static function bool(): ArbitraryInterface
    {
        return new BoolArbitrary();
    }

    /**
     * Unicode strings of length 0..100.
     *
     * @return ArbitraryInterface<string>
     */
    public static function string(): ArbitraryInterface
    {
        return new StringArbitrary(0, 100, unicode: true);
    }

    /**
     * Printable ASCII strings of length 0..100.
     *
     * @return ArbitraryInterface<string>
     */
    public static function stringAscii(): ArbitraryInterface
    {
        return new StringArbitrary(0, 100, unicode: false);
    }

    /**
     * Unicode strings of a bounded length: {@see string()} with the bounds
     * chosen, and the same defaults as {@see stringFrom()} and {@see bytes()}.
     *
     * @param int<0, max> $minLength
     * @param int<0, max> $maxLength
     *
     * @return ArbitraryInterface<string>
     */
    public static function stringOf(int $minLength = 0, int $maxLength = 100): ArbitraryInterface
    {
        return new StringArbitrary($minLength, $maxLength, unicode: true);
    }

    /**
     * A single printable ASCII character.
     *
     * @return ArbitraryInterface<string>
     */
    public static function char(): ArbitraryInterface
    {
        return new StringArbitrary(1, 1, unicode: false);
    }

    /**
     * Strings whose characters come from a fixed alphabet (split per Unicode
     * codepoint). Shrinks by length toward '', then each character toward the
     * first alphabet character — list simpler characters first.
     *
     * @return ArbitraryInterface<string>
     */
    public static function stringFrom(string $alphabet, int $minLength = 0, int $maxLength = 100): ArbitraryInterface
    {
        return new CharsetStringArbitrary($alphabet, $minLength, $maxLength);
    }

    /**
     * Raw byte strings (every byte 0..255). Shrinks by length toward '', then
     * each byte toward "\x00".
     *
     * @return ArbitraryInterface<string>
     */
    public static function bytes(int $minLength = 0, int $maxLength = 100): ArbitraryInterface
    {
        return new BytesArbitrary($minLength, $maxLength);
    }

    /**
     * Whole string values known to break code that handles text: empty and
     * whitespace-only strings, a trailing newline (`a` plus a line feed
     * passes `/^[a-z]+$/`), NUL and control bytes, numeric-looking text (`"0"`,
     * `"1e309"`, one past `PHP_INT_MAX`), `"null"`/`"true"`, quotes and
     * escapes, SQL/markup/template/format-string/shell/header injection
     * shapes, path traversal, Unicode normalisation, case-mapping, direction
     * and homoglyph traps, invalid UTF-8, and lengths past common limits.
     *
     * A curated list rather than a random draw: these are single values a
     * uniform generator meets once in millions of runs. A failing value shrinks
     * through the entries listed before it, simplest first. The list is finite,
     * so `exhaustive: true` walks every entry instead of sampling.
     *
     * @return ArbitraryInterface<string>
     */
    public static function naughtyString(): ArbitraryInterface
    {
        return new OneOfArbitrary(...NaughtyStrings::all());
    }

    /**
     * Lists whose elements are drawn from $element.
     *
     * @template TElement
     *
     * @param ArbitraryInterface<TElement> $element
     *
     * @return ArbitraryInterface<list<TElement>>
     */
    public static function arrayOf(ArbitraryInterface $element, int $minSize = 0, int $maxSize = 100): ArbitraryInterface
    {
        return new ArrayArbitrary($element, $minSize, $maxSize);
    }

    /**
     * Non-empty lists whose elements are drawn from $element.
     *
     * @template TElement
     *
     * @param ArbitraryInterface<TElement> $element
     *
     * @return ArbitraryInterface<list<TElement>>
     */
    public static function nonEmptyArrayOf(ArbitraryInterface $element, int $maxSize = 100): ArbitraryInterface
    {
        return new ArrayArbitrary($element, 1, $maxSize);
    }

    /**
     * Lists of pairwise-distinct elements drawn from $element. Element
     * shrinking keeps the list distinct; the result may be smaller than the
     * drawn size when the element space runs out of fresh values, but never
     * below $minSize — an unreachable minimum throws
     * {@see GenerationExhaustedException}.
     *
     * Without $by, distinct means `!==` on the values: `NAN` is never
     * identical to itself, so a list over {@see floatSpecial()} can hold
     * several of them, and objects are distinct unless they are the same
     * instance. With $by, distinct means `===` on the `int|string` key the
     * closure returns for each value — uniqueness by one field of a value
     * object, with shrinking that still never produces two elements sharing
     * a key:
     *
     *     Gen::uniqueArrayOf($userGen, 3, 10, by: static fn (User $u): string => $u->id)
     *
     * A key of any other type is refused with {@see \InvalidArgumentException}
     * at generation time; identity comparison of key objects would make every
     * element unique and void the guarantee without a failure.
     *
     * @template TElement
     *
     * @param ArbitraryInterface<TElement> $element
     * @param null|Closure(TElement): (int|string) $by The key each element is distinct by; null compares the values.
     *
     * @return ArbitraryInterface<list<TElement>>
     */
    public static function uniqueArrayOf(ArbitraryInterface $element, int $minSize = 0, int $maxSize = 100, ?Closure $by = null): ArbitraryInterface
    {
        return new UniqueArrayArbitrary($element, $minSize, $maxSize, $by);
    }

    /**
     * $inner with author-supplied boundary values: one draw in five is one of
     * $edgeCases instead of a generated value, and a generated value shrinks
     * through the edge values first — in the order listed, so put the
     * most-preferred minimum first — before its own tree:
     *
     *     Gen::withEdgeCases(Gen::intBetween(0, $n), 0, $n, $n - 1)
     *     Gen::withEdgeCases(Gen::stringOf(), '', 'a')
     *
     * The bias is explicit and scoped to this generator, so it stays on
     * under {@see \Rasuvaeff\PropertyTesting\Runner\EdgeCases::None}, which turns off only the built-in
     * boundary bias. The wrapper rolls on the run's randomness and leaves
     * $inner's own sequence for a seed untouched. Edge values are taken as
     * members of $inner's domain — nothing checks that they are.
     *
     * @template T
     *
     * @param ArbitraryInterface<T> $inner The generator to bias.
     * @param T ...$edgeCases The boundary values, most-preferred minimum first; at least one.
     *
     * @return ArbitraryInterface<T>
     */
    public static function withEdgeCases(ArbitraryInterface $inner, mixed ...$edgeCases): ArbitraryInterface
    {
        return new EdgeCasedArbitrary($inner, array_values($edgeCases));
    }

    /**
     * Subsets of a fixed ordered set: every result is a list of distinct
     * elements of $values, in the source order. Duplicates in $values are
     * rejected with an InvalidArgumentException — a set has no duplicate
     * members. The size is drawn uniformly from `[minSize, maxSize]` (null
     * $maxSize means the full source size), then the combination of that size
     * uniformly — small and large subsets appear equally often. Shrinking
     * reduces the size first, then moves the kept elements toward earlier
     * source positions; no filtering, no discards.
     *
     * @template TValue
     *
     * @param list<TValue> $values
     *
     * @return ArbitraryInterface<list<TValue>>
     */
    public static function subset(array $values, int $minSize = 0, ?int $maxSize = null): ArbitraryInterface
    {
        return new SubsetArbitrary($values, $minSize, $maxSize);
    }

    /**
     * Associative arrays (maps) with keys from $key and values from $value.
     * Keys must be int or string; only distinct keys are kept, so the result
     * may be smaller than the drawn size when the key space runs out, but never
     * below $minSize — an unreachable minimum throws {@see GenerationExhaustedException}.
     * A string key PHP would store as an integer (`"0"`, `"12"`, `"-3"`) is
     * redrawn like a collision, so the map stays the `array<string, T>` a
     * string key generator declares — a key generator producing only such
     * strings yields `[]`, or throws when $minSize is above zero.
     *
     * @template TKey of array-key
     * @template TValue
     *
     * @param ArbitraryInterface<TKey>   $key
     * @param ArbitraryInterface<TValue> $value
     *
     * @return ArbitraryInterface<array<TKey, TValue>>
     */
    public static function dictOf(ArbitraryInterface $key, ArbitraryInterface $value, int $minSize = 0, int $maxSize = 100): ArbitraryInterface
    {
        return new DictionaryArbitrary($key, $value, $minSize, $maxSize);
    }

    /**
     * Fixed-shape associative array: each field is generated from its own
     * arbitrary, keyed by field name. The property receives a single string-keyed
     * array; shrinking reduces each field through its arbitrary while keeping the
     * key set fixed.
     *
     * @param array<string, ArbitraryInterface> $shape Field name => arbitrary.
     *
     * @return ArbitraryInterface<array<string, mixed>>
     */
    public static function record(array $shape): ArbitraryInterface
    {
        return new RecordArbitrary($shape);
    }

    /**
     * Picks one of the given values at random.
     *
     * Values, not generators: `Gen::oneOf(Gen::int(), Gen::string())` is
     * rejected, because it would make the generator objects themselves the
     * data. Use {@see frequency()} to pick between generators.
     *
     * @template TValue
     *
     * @param TValue ...$values
     *
     * @throws \InvalidArgumentException When no value is given, or when one of
     *         them is an {@see ArbitraryInterface}.
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function oneOf(mixed ...$values): ArbitraryInterface
    {
        return new OneOfArbitrary(...$values);
    }

    /**
     * Instances of $class, generated from what its constructor already
     * declares — the reflection answer to jqwik's type-driven `@ForAll` and
     * Rust's `derive(Arbitrary)`, in a language that has no macros but does
     * have promoted constructor properties and psalm annotations.
     *
     * ```php
     * Gen::forClass(Money::class);
     * Gen::forClass(Money::class, ['amount' => Gen::intPositive()]);
     * ```
     *
     * An enum, `DateTimeImmutable`, `Random\Engine` and `Random\Randomizer`
     * are answered as they are for a class-typed parameter — `Gen::enum()`,
     * `Gen::datetime()`, `Gen::randomEngine()`, `Gen::randomizer()` — unless
     * overrides are given, which ask for the constructor explicitly.
     *
     * Per parameter, in order: an override, then a {@see Generate} attribute
     * on the parameter, then the docblock (psalm subset;
     * `@psalm-param`/`@phpstan-param` over `@param`, and the promoted
     * property's own `@var` when the constructor docblock is silent), then
     * the native type. The docblock wins over the native type because it says
     * more — `int` and `int<0, 100>` are the same native type and a very
     * different value space — and a type this cannot read is an exception
     * naming the parameter rather than a widened guess. See
     * {@see ClassArbitrary} for the supported subset and for what a validating
     * constructor does.
     *
     * @template TValue of object
     *
     * @param class-string<TValue> $class The class to instantiate.
     * @param array<string, ArbitraryInterface> $overrides Generators by constructor parameter name.
     * @param bool $skipInvalid Whether a constructor that rejects a generated value discards it and
     *        redraws (as {@see filter()} does) instead of failing the run.
     * @param int $maxDepth How deep to follow class-typed parameters before refusing.
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function forClass(
        string $class,
        array $overrides = [],
        bool $skipInvalid = false,
        int $maxDepth = 3,
    ): ArbitraryInterface {
        // An enum, DateTimeImmutable and the native random API are not built
        // through a constructor; answered here the same way as for a
        // class-typed parameter. With overrides the caller asks for the
        // constructor explicitly, and gets it.
        $special = $overrides === [] ? ParameterGenerators::forSpecialClass($class) : null;

        if ($special instanceof ArbitraryInterface) {
            /** @var ArbitraryInterface<TValue> $special */
            return $special;
        }

        return new ClassArbitrary($class, $overrides, $skipInvalid, $maxDepth);
    }

    /**
     * Generators for a function's parameters, from what the signature already
     * declares — {@see forClass()} applied to any function, method or closure
     * instead of a constructor. This is the engine half of an adapter's `auto`
     * mode: a property method whose parameters are fully typed needs no
     * provider at all.
     *
     * ```php
     * Gen::forParameters(new \ReflectionMethod(BackoffTest::class, 'delayStaysWithinCap'));
     * Gen::forParameters($method, ['cap' => Gen::intBetween(0, 60_000)]);   // override one parameter
     * ```
     *
     * Per parameter, in order: an override, then the docblock (psalm subset;
     * `@psalm-param`/`@phpstan-param` over `@param`), then the native type —
     * the same rules, the same supported subset and the same refusals as
     * {@see forClass()}. Overrides may be
     * partial: the parameters they name are taken as given, the rest are
     * derived from the signature. A type this cannot read is an exception
     * naming the function and the parameter, never a widened guess.
     *
     * No `skipInvalid` here: there is no constructor to reject a value —
     * this returns generators without executing anything, and a property body
     * filters untrusted input through {@see Assume}, as always.
     *
     * @param \ReflectionFunctionAbstract $function The function, method or closure whose parameters to read.
     * @param array<string, ArbitraryInterface> $overrides Generators by parameter name, winning over
     *        anything the parameter declares.
     * With `$derive: false` nothing is read from the declared types: every
     * parameter needs an override or a {@see Generate} attribute, and one
     * without either is refused. That is an adapter's mode without `auto` —
     * generators stated explicitly, some in a provider, some on the parameters.
     *
     * @param int $maxDepth How deep to follow class-typed parameters before refusing.
     * @param bool $derive Whether a parameter with neither an override nor
     *        a {@see Generate} attribute is derived from its declared type.
     *
     * @return array<string, ArbitraryInterface> By parameter name, in signature order.
     */
    public static function forParameters(
        \ReflectionFunctionAbstract $function,
        array $overrides = [],
        int $maxDepth = 3,
        bool $derive = true,
    ): array {
        $name = $function instanceof \ReflectionMethod
            ? $function->getDeclaringClass()->getName() . '::' . $function->getName()
            : $function->getName();

        return ParameterGenerators::forSignature(
            $function,
            sprintf('arguments for %s()', $name),
            $overrides,
            $maxDepth,
            [],
            $derive,
        );
    }

    /**
     * Swarm testing over a choice generator: each generated case may only use
     * some of $arbitrary's variants, drawn afresh per case and never empty.
     *
     * ```php
     * Gen::swarm(Gen::oneOf('push', 'pop', 'flush'));   // one case sees, say, only 'pop' and 'flush'
     * Gen::swarm(Gen::commands($model, $commands));   // one sequence uses a subset of the commands
     * Gen::swarm(Gen::rules(QueueMachine::class));      // one sequence uses a subset of the #[Rule] methods
     * ```
     *
     * Uniform draws from the full alphabet make every case look alike, and the
     * bugs that need an operation to be *absent* stay out of reach. Shrinking
     * stays inside the subset the case came from, so such a finding keeps
     * reproducing — see {@see SwarmArbitrary} for that and for the two
     * consequences (scope of the draw, and what the counterexample reports).
     *
     * @template TValue
     *
     * @param ArbitraryInterface<TValue> $arbitrary A choice generator: {@see oneOf()}, {@see elements()},
     *        {@see frequency()}, {@see commands()}, {@see rules()}, or any {@see \Rasuvaeff\PropertyTesting\Swarmable}.
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function swarm(ArbitraryInterface $arbitrary): ArbitraryInterface
    {
        return new SwarmArbitrary($arbitrary);
    }

    /**
     * Picks one value at random from an array (the array form of {@see oneOf()}).
     *
     * Values, not generators — see {@see oneOf()}.
     *
     * @template TValue
     *
     * @param array<array-key, TValue> $values Must be non-empty.
     *
     * @throws \InvalidArgumentException When the array is empty, or when one of
     *         its entries is an {@see ArbitraryInterface}.
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function elements(array $values): ArbitraryInterface
    {
        if ($values === []) {
            throw new \InvalidArgumentException('Gen::elements() requires at least one value in $values');
        }

        return new OneOfArbitrary(...array_values($values));
    }

    /**
     * Always produces $value; does not shrink.
     *
     * @template TValue
     *
     * @param TValue $value
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function constant(mixed $value): ArbitraryInterface
    {
        return new ConstantArbitrary($value);
    }

    /**
     * One case of a PHP enum, in declaration order. Shrinks toward
     * earlier-declared cases, so declare simpler cases first.
     *
     * @template TEnum of \UnitEnum
     *
     * @param class-string<TEnum> $enum
     *
     * @return ArbitraryInterface<TEnum>
     */
    public static function enum(string $enum): ArbitraryInterface
    {
        if (!enum_exists($enum)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an enum', $enum));
        }

        /** @var list<TEnum> $cases */
        $cases = array_map(
            static fn(\ReflectionEnumUnitCase $case): \UnitEnum => $case->getValue(),
            (new \ReflectionEnum($enum))->getCases(),
        );

        if ($cases === []) {
            throw new \InvalidArgumentException(sprintf('Enum %s has no cases to pick from', $enum));
        }

        return new OneOfArbitrary(...$cases);
    }

    /**
     * Special float values (NaN, ±INF, -0.0 and the representation edges) where
     * float bugs cluster — an opt-in complement to {@see float()}, which stays
     * inside its finite range. Shrinks toward earlier-listed specials.
     *
     * @return ArbitraryInterface<float>
     */
    public static function floatSpecial(): ArbitraryInterface
    {
        // NAN/INF are produced via fdiv(): Psalm crashes on the NAN constant
        // (Psalm\Type::getFloat(NAN)), and the values are identical.
        return new OneOfArbitrary(
            fdiv(0.0, 0.0),   // NAN
            fdiv(1.0, 0.0),   // INF
            fdiv(-1.0, 0.0),  // -INF
            -0.0,
            PHP_FLOAT_EPSILON,
            PHP_FLOAT_MIN,
            PHP_FLOAT_MAX,
        );
    }

    /**
     * Ordered integer pairs `[lo, hi]` with $min <= lo <= hi <= $max — the
     * "range/interval" input without an {@see Assume::that()} discard. Built on
     * {@see flatMap()}, so both bounds shrink while `lo <= hi` always holds.
     *
     * @return ArbitraryInterface<array{int, int}>
     */
    public static function intRange(int $min, int $max): ArbitraryInterface
    {
        // The tuple carries the pair; the map only narrows `list<mixed>` to the
        // shape callers destructure. It draws nothing, so the generated
        // sequence is the same one the bare tuple produced.
        return new MappedArbitrary(
            new FlatMappedArbitrary(
                new IntArbitrary($min, $max),
                static function (mixed $lo) use ($max): TupleArbitrary {
                    \assert(is_int($lo));

                    return new TupleArbitrary(new ConstantArbitrary($lo), new IntArbitrary($lo, $max));
                },
            ),
            /** @return array{int, int} */
            static function (mixed $pair): array {
                \assert(is_array($pair));
                $lo = $pair[0] ?? null;
                $hi = $pair[1] ?? null;
                \assert(is_int($lo) && is_int($hi));

                return [$lo, $hi];
            },
        );
    }

    /**
     * Recursive structures with a bounded depth: $wrap receives the arbitrary
     * for the previous level and returns the next one (e.g. wrap a value in an
     * array). At every level generation picks the leaf or the wrapped branch
     * with equal odds, so nesting is possible but not forced. Keep the branch
     * fan-out small (bounded array sizes) — breadth multiplies per level.
     * Every level shrinks to its leaf first, so a nested value minimises to
     * the plain value it wraps, not merely to an empty container.
     *
     * @param Closure(ArbitraryInterface): ArbitraryInterface $wrap
     *
     * @return ArbitraryInterface<mixed>
     */
    public static function recursive(ArbitraryInterface $leaf, Closure $wrap, int $maxDepth = 3): ArbitraryInterface
    {
        if ($maxDepth < 1) {
            throw new \InvalidArgumentException('Max depth must be greater than or equal to 1');
        }

        $arbitrary = $leaf;

        for ($depth = 0; $depth < $maxDepth; ++$depth) {
            /** @var mixed $wrapped */
            $wrapped = ($wrap)($arbitrary);

            if (!$wrapped instanceof ArbitraryInterface) {
                throw new \InvalidArgumentException(sprintf(
                    'recursive() wrap closure must return an ArbitraryInterface, got %s',
                    get_debug_type($wrapped),
                ));
            }

            $arbitrary = new LeafFallbackArbitrary(new FrequencyArbitrary([[1, $leaf], [1, $wrapped]]), $leaf);
        }

        return $arbitrary;
    }

    /**
     * Yields null or a value from $inner with roughly even odds.
     *
     * @template TValue
     *
     * @param ArbitraryInterface<TValue> $inner
     *
     * @return ArbitraryInterface<TValue|null>
     */
    public static function nullable(ArbitraryInterface $inner): ArbitraryInterface
    {
        return new NullableArbitrary($inner);
    }

    /**
     * Transforms each value produced by $inner through a pure function.
     * Shrinking happens in the source domain and the function is re-applied,
     * so mapped values shrink through the inner arbitrary's tree.
     *
     * @template TInner
     * @template TOutput
     *
     * @param ArbitraryInterface<TInner> $inner
     * @param Closure(TInner): TOutput $map
     *
     * @return ArbitraryInterface<TOutput>
     */
    public static function map(ArbitraryInterface $inner, Closure $map): ArbitraryInterface
    {
        return new MappedArbitrary($inner, $map);
    }

    /**
     * Dependent generators (aka `bind`): feeds each value produced by $inner
     * into $flatMap, which returns the arbitrary generating the final value.
     * Use it when one input's domain depends on another (e.g. an array plus a
     * valid index into it) instead of discarding invalid combinations with
     * {@see Assume::that()}.
     *
     * @template TInner
     * @template TOutput
     *
     * @param ArbitraryInterface<TInner> $inner
     * @param Closure(TInner): ArbitraryInterface<TOutput> $flatMap
     *
     * @return ArbitraryInterface<TOutput>
     */
    public static function flatMap(ArbitraryInterface $inner, Closure $flatMap): ArbitraryInterface
    {
        return new FlatMappedArbitrary($inner, $flatMap);
    }

    /**
     * Generates values from $inner, retrying until $predicate holds.
     *
     * @template TInner
     *
     * @param ArbitraryInterface<TInner> $inner
     * @param Closure(TInner): bool $predicate
     *
     * @return ArbitraryInterface<TInner>
     */
    public static function filter(ArbitraryInterface $inner, Closure $predicate): ArbitraryInterface
    {
        return new FilteredArbitrary($inner, $predicate);
    }

    /**
     * In-body dependent draw: generates one value from $arbitrary inside the
     * property body — for when several dependent values make nested
     * {@see flatMap()} awkward. The domain may depend on anything already in
     * scope, including previously drawn values:
     *
     * ```php
     * #[Property(runs: 200)]
     * public function sliceIsContained(array $xs): void
     * {
     *     $from = Gen::draw(Gen::intBetween(0, count($xs)));
     *     $to = Gen::draw(Gen::intBetween($from, count($xs)));
     *     // ... assertions on array_slice($xs, $from, $to - $from) ...
     * }
     * ```
     *
     * Drawn values shrink together with the parameters: the runner records
     * every draw on a replay tape, shrinks each recorded draw through its own
     * tree, and re-runs the body with the tape replayed by position. A run
     * that draws past the tape's end (control flow changed under a smaller
     * prefix) generates the extra values anew. Counterexamples report draws
     * as `draw#1`, `draw#2`, ... alongside the named parameters.
     *
     * Only valid while the property runner executes the body; anywhere else
     * it throws.
     *
     * @template TValue
     *
     * @param ArbitraryInterface<TValue> $arbitrary
     *
     * @return TValue
     */
    public static function draw(ArbitraryInterface $arbitrary): mixed
    {
        /** @var TValue $value */
        $value = DrawContext::draw($arbitrary);

        return $value;
    }

    /**
     * A generator whose body draws several dependent values through a
     * {@see Draw} and returns what it built — a reusable
     * {@see ArbitraryInterface} where nested {@see flatMap()} calls would nest
     * further right with every dependency:
     *
     *     $interval = Gen::composite(static fn (Draw $d): Interval => new Interval(
     *         $min = $d->draw(Gen::datetime()),
     *         $d->draw(Gen::datetime(min: $min)),   // sees the prior draw
     *     ));
     *
     * Shrinking works on the draws, earliest first: a candidate re-executes
     * the body with one draw replaced by a smaller one and the rest replayed,
     * so a shrunk interval is still an interval the body would have built.
     * A body that throws an `Exception` for a smaller draw refuses that
     * candidate (skipped with its subtree, like {@see map()}). The body sees
     * no other randomness — it must draw everything it needs — and the
     * result composes like any generator: with {@see map()}, {@see arrayOf()},
     * a provider. Contrast in-body {@see draw()}, which exists only inside a
     * property body and cannot be reused as a value.
     *
     * The descent through a composite's draws is bounded at the same depth
     * the runner applies to in-body draws (1000 accepted steps).
     *
     * @template T
     *
     * @param Closure(Draw): T $body Builds one value from the draws it takes through the seam.
     *
     * @return ArbitraryInterface<T>
     */
    public static function composite(Closure $body): ArbitraryInterface
    {
        return new CompositeArbitrary($body);
    }

    /**
     * Attach a computed value to the counterexample report: the parsed form
     * of a string, the delay a backoff chose, the index a search landed on —
     * whatever the body derived and the assertion message does not carry.
     *
     *     $encoded = encode($s);
     *     Gen::note('encoded', $encoded);
     *     Assert::same(decode($encoded), $s);
     *
     * Notes belong to one run and surface only when that run is reported:
     * the counterexample carries the notes of the original failing run and of
     * the shrunk one, rendered after the arguments. A passing run's notes are
     * dropped, so the cost is one array per run. Not a replacement for
     * {@see Classify::label()}, which aggregates over the whole run set.
     *
     * A later note under the same label replaces the earlier one. Outside a
     * property run this throws, like {@see draw()}.
     *
     * @param string $label The note's name in the report.
     * @param mixed $value What to show beside it, rendered like an argument.
     */
    public static function note(string $label, mixed $value): void
    {
        DrawContext::note($label, $value);
    }

    /**
     * Fixed-arity tuple: one value per element arbitrary, in order. The property
     * receives the tuple as a single array argument; shrinking reduces each
     * position through its own arbitrary while keeping the arity fixed.
     *
     * @return ArbitraryInterface<list<mixed>>
     */
    public static function tuple(ArbitraryInterface ...$elements): ArbitraryInterface
    {
        return new TupleArbitrary(...$elements);
    }

    /**
     * Two values, one from each generator, as `[$first, $second]`: {@see tuple()}
     * with the element types kept, so a property or a {@see map()} reads them
     * typed. Generates and shrinks exactly like the two-element tuple.
     *
     * ```php
     * Gen::map(Gen::pair(Gen::intPositive(), Gen::stringAscii()), static fn (array $p): Item => new Item(...$p));
     * ```
     *
     * @template TFirst
     * @template TSecond
     *
     * @param ArbitraryInterface<TFirst> $first Generates the first element.
     * @param ArbitraryInterface<TSecond> $second Generates the second element.
     *
     * @return ArbitraryInterface<array{TFirst, TSecond}>
     */
    public static function pair(ArbitraryInterface $first, ArbitraryInterface $second): ArbitraryInterface
    {
        /** @var ArbitraryInterface<array{TFirst, TSecond}> $pair */
        $pair = new TupleArbitrary($first, $second);

        return $pair;
    }

    /**
     * Three values, one from each generator, as `[$first, $second, $third]`:
     * {@see tuple()} with the element types kept. Generates and shrinks exactly
     * like the three-element tuple.
     *
     * @template TFirst
     * @template TSecond
     * @template TThird
     *
     * @param ArbitraryInterface<TFirst> $first Generates the first element.
     * @param ArbitraryInterface<TSecond> $second Generates the second element.
     * @param ArbitraryInterface<TThird> $third Generates the third element.
     *
     * @return ArbitraryInterface<array{TFirst, TSecond, TThird}>
     */
    public static function triple(ArbitraryInterface $first, ArbitraryInterface $second, ArbitraryInterface $third): ArbitraryInterface
    {
        /** @var ArbitraryInterface<array{TFirst, TSecond, TThird}> $triple */
        $triple = new TupleArbitrary($first, $second, $third);

        return $triple;
    }

    /**
     * An equal-weight choice between generators: {@see frequency()} with every
     * weight 1, and the same sequence for a given seed. The choice between
     * generators that {@see oneOf()} refuses — `oneOf` picks between values.
     *
     * ```php
     * Gen::anyOf(Gen::int(), Gen::constant(null));
     * ```
     *
     * Typed as `mixed`: the generators may produce different types, and a
     * template over a variadic would make psalm refuse exactly that mix. Use
     * {@see frequency()} where the common type matters to static analysis.
     *
     * @param ArbitraryInterface ...$generators The generators to choose between, at least one.
     *
     * @throws \InvalidArgumentException When no generator is given.
     *
     * @return ArbitraryInterface<mixed>
     */
    public static function anyOf(ArbitraryInterface ...$generators): ArbitraryInterface
    {
        if ($generators === []) {
            throw new \InvalidArgumentException('Gen::anyOf() requires at least one generator');
        }

        return self::frequency(array_map(
            static fn(ArbitraryInterface $generator): array => [1, $generator],
            array_values($generators),
        ));
    }

    /**
     * Weighted choice among `[weight, arbitrary]` pairs: a branch is picked with
     * probability proportional to its weight, then produces the value. Shrinking
     * stays within the branch that generated the value.
     *
     * @template TValue
     *
     * @param iterable<array{int, ArbitraryInterface<TValue>}> $pairs Weights must be >= 1.
     *
     * @return ArbitraryInterface<TValue>
     */
    public static function frequency(iterable $pairs): ArbitraryInterface
    {
        /** @var FrequencyArbitrary<TValue> $arbitrary */
        $arbitrary = new FrequencyArbitrary($pairs);

        return $arbitrary;
    }

    /**
     * Canonical RFC 4122 version 4 UUID strings. Does not shrink.
     *
     * @return ArbitraryInterface<non-empty-string>
     */
    public static function uuid(): ArbitraryInterface
    {
        return new UuidArbitrary();
    }

    /**
     * A {@see \Random\Engine} whose randomness comes from the property's own
     * draw tape, for code under test that takes a `Random\Randomizer` (or an
     * engine): jittered backoff, shuffles, weighted picks, replica selection.
     * A fixed seed reproduces such a failure but cannot shrink it; this engine
     * records each `generate()` as an in-body {@see draw()} of eight bytes,
     * so the failing sequence of random decisions is replayed by position and
     * shrunk through the bytes' own tree:
     *
     *     #[Property]
     *     public function backoffStaysUnderCap(int $attempt, \Random\Engine $engine): void
     *     {
     *         $delay = (new JitteredBackoff(new \Random\Randomizer($engine)))->delayMs($attempt);
     *
     *         Assert::true($delay <= 60_000);
     *     }
     *
     * The bytes shrink toward `"\0"`, which `Randomizer::getInt($min, $max)`
     * maps to `$min` and `shuffleArray()` to a near-identity permutation — the
     * natural minimum for most code. Each engine call is one tape position
     * (`draw#N` in the counterexample) and the descent is bounded like every
     * in-body draw, so a body that consumes thousands of random values per
     * run shrinks only as far as that cap allows. Valid only inside a run.
     * {@see forParameters()} derives it for a `Random\Engine` parameter, and
     * a `Random\Randomizer` parameter wraps it.
     *
     * @return ArbitraryInterface<\Random\Engine>
     */
    public static function randomEngine(): ArbitraryInterface
    {
        return new RandomEngineArbitrary();
    }

    /**
     * A {@see \Random\Randomizer} over {@see randomEngine()}: the native API
     * the code under test already accepts, with shrinkable randomness behind it.
     *
     * @return ArbitraryInterface<\Random\Randomizer>
     */
    public static function randomizer(): ArbitraryInterface
    {
        return self::map(self::randomEngine(), static fn(\Random\Engine $engine): \Random\Randomizer => new \Random\Randomizer($engine));
    }

    /**
     * UTC {@see DateTimeImmutable} values with a timestamp in the inclusive range
     * `[$min, $max]` (defaults: 1970-01-01 .. 2100-01-01). Shrinks toward the
     * Unix epoch, clamped to the range.
     *
     * @return ArbitraryInterface<DateTimeImmutable>
     */
    public static function datetime(?DateTimeImmutable $min = null, ?DateTimeImmutable $max = null): ArbitraryInterface
    {
        return new DateTimeArbitrary($min, $max);
    }

    /**
     * IPv4 dotted-quad address strings (`"0.0.0.0"`..`"255.255.255.255"`). Each
     * octet shrinks toward 0 through its own integer tree.
     *
     * @return ArbitraryInterface<string>
     */
    public static function ipv4(): ArbitraryInterface
    {
        $octet = new IntArbitrary(0, 255);

        return new MappedArbitrary(
            new TupleArbitrary($octet, $octet, $octet, $octet),
            static function (mixed $octets): string {
                \assert(is_array($octets));

                return implode('.', array_map(static fn(mixed $o): string => (string) $o, $octets));
            },
        );
    }

    /**
     * IPv6 address strings in the canonical text form of RFC 5952: lowercase
     * hex, leading zeros stripped, and the longest run of zero groups
     * compressed to `::` (leftmost on a tie, never a single group).
     *
     * Each of the eight 16-bit groups shrinks toward 0 through its own integer
     * tree, so the descent walks through the shortened forms parsers get wrong
     * — `2001:db8::1`, `fe80::`, `::1` — and terminates at `::`.
     *
     * IPv4-mapped addresses (`::ffff:1.2.3.4`), zone ids (`%eth0`) and the
     * bracketed URL form (`[::1]:8080`) are out of scope; `Gen::url()` emits
     * no IPv6 host either.
     *
     * @return ArbitraryInterface<non-empty-string>
     */
    public static function ipv6(): ArbitraryInterface
    {
        $group = new IntArbitrary(0, 65535);

        return new MappedArbitrary(
            // Spelled out rather than array_fill()ed: the arity is the contract
            // Ipv6Formatter::format() asserts, not a computed length.
            new TupleArbitrary($group, $group, $group, $group, $group, $group, $group, $group),
            static function (mixed $groups): string {
                \assert(is_array($groups));

                /** @var non-empty-list<int> $groups */
                return Ipv6Formatter::format($groups);
            },
        );
    }

    /**
     * Syntactically valid `local@label.tld` email addresses over a lowercase
     * alphanumeric alphabet and a small TLD set. Shrinks toward the shortest
     * local part / label and the first TLD.
     *
     * @return ArbitraryInterface<non-empty-string>
     */
    public static function email(): ArbitraryInterface
    {
        return new MappedArbitrary(
            new TupleArbitrary(
                new CharsetStringArbitrary(self::ALNUM, 1, 16),
                new CharsetStringArbitrary(self::ALNUM, 1, 16),
                new OneOfArbitrary('com', 'org', 'net', 'io', 'dev'),
            ),
            static function (mixed $parts): string {
                \assert(is_array($parts));
                [$local, $label, $tld] = $parts;
                \assert(is_string($local) && is_string($label) && is_string($tld));

                return sprintf('%s@%s.%s', $local, $label, $tld);
            },
        );
    }

    /**
     * HTTP/HTTPS URLs `scheme://host.tld[/segment...]` over a lowercase
     * alphanumeric alphabet. Shrinks toward `http://a.com` (no path).
     *
     * @return ArbitraryInterface<non-empty-string>
     */
    public static function url(): ArbitraryInterface
    {
        return new MappedArbitrary(
            new TupleArbitrary(
                new OneOfArbitrary('http', 'https'),
                new CharsetStringArbitrary(self::ALNUM, 1, 16),
                new OneOfArbitrary('com', 'org', 'net', 'io', 'dev'),
                new ArrayArbitrary(new CharsetStringArbitrary(self::ALNUM, 1, 8), 0, 3),
            ),
            static function (mixed $parts): string {
                \assert(is_array($parts));
                [$scheme, $host, $tld, $segments] = $parts;
                \assert(is_string($scheme) && is_string($host) && is_string($tld) && is_array($segments));

                $path = $segments === []
                    ? ''
                    : '/' . implode('/', array_map(static fn(mixed $s): string => (string) $s, $segments));

                return sprintf('%s://%s.%s%s', $scheme, $host, $tld, $path);
            },
        );
    }

    /**
     * A value of any PHP type, for properties about code that takes `mixed`
     * and must narrow it — a decoder, a validator, a `fromArray()` — without a
     * `TypeError`, a `ValueError` or a warning, whatever it is handed.
     *
     * Leaves are `null`, booleans, the whole int range, floats (finite ones
     * and {@see floatSpecial()}: `NAN`, `±INF`, `-0.0`), Unicode strings
     * with their boundary strings, and `DateTimeImmutable`. Containers nest up
     * to $maxDepth levels: lists, string-keyed and int-keyed arrays,
     * `stdClass` with mixed properties, and `ArrayObject`. A value shrinks to
     * `null`, `false`, `0`, `''` and `[]` first, then through its own tree, and
     * a nested value to the plain value it wraps.
     *
     * Left out on purpose: closures and anonymous classes (a falsified result
     * holding one no longer serializes), resources (nothing can replay one),
     * and enums (they are the caller's types — add them with
     * {@see frequency()} and {@see enum()}). A counterexample holding an
     * object is stored in the regression corpus as a seed entry, since only
     * scalars, arrays and enum cases have a stored form.
     *
     * @param int<1, max> $maxDepth How deep containers nest; at least 1.
     *
     * @throws \InvalidArgumentException When $maxDepth is below 1.
     *
     * @return ArbitraryInterface<mixed>
     */
    public static function mixed(int $maxDepth = 2): ArbitraryInterface
    {
        $leaf = self::withEdgeCases(
            new FrequencyArbitrary([
                [1, new ConstantArbitrary(null)],
                [1, new BoolArbitrary()],
                [1, new IntArbitrary()],
                [1, new FloatArbitrary(-1_000_000.0, 1_000_000.0)],
                [1, self::floatSpecial()],
                [1, new StringArbitrary(0, 20, unicode: true)],
                [1, self::datetime()],
            ]),
            ...[null, false, 0, ''],
        );

        return self::withEdgeCases(
            self::recursive(
                $leaf,
                static fn(ArbitraryInterface $inner): ArbitraryInterface => new FrequencyArbitrary([
                    [1, new ArrayArbitrary($inner, 0, 4)],
                    [1, new DictionaryArbitrary(new CharsetStringArbitrary(self::ALPHA, 1, 8), $inner, 0, 4)],
                    [1, new DictionaryArbitrary(new IntArbitrary(-10, 100), $inner, 1, 4)],
                    [1, new MappedArbitrary(
                        new DictionaryArbitrary(new CharsetStringArbitrary(self::ALPHA, 1, 8), $inner, 0, 4),
                        static function (array $properties): \stdClass {
                            $object = new \stdClass();

                            /** @var mixed $value */
                            foreach ($properties as $name => $value) {
                                $object->{$name} = $value;
                            }

                            return $object;
                        },
                    )],
                    [1, new MappedArbitrary(
                        new ArrayArbitrary($inner, 0, 4),
                        static fn(array $elements): \ArrayObject => new \ArrayObject($elements),
                    )],
                ]),
                $maxDepth,
            ),
            ...[null, false, 0, '', []],
        );
    }

    /**
     * A JSON-encodable value — null, bool, int, float, string, or nested
     * lists/objects thereof — bounded to $maxDepth levels of nesting. Produces
     * the decoded PHP value; use {@see jsonString()} for the encoded text.
     *
     * @return ArbitraryInterface<mixed>
     */
    public static function json(int $maxDepth = 3): ArbitraryInterface
    {
        $leaf = new FrequencyArbitrary([
            [1, new ConstantArbitrary(null)],
            [1, new BoolArbitrary()],
            [1, new IntArbitrary(-1000, 1000)],
            [1, new FloatArbitrary(-1000.0, 1000.0)],
            [1, new CharsetStringArbitrary(self::ALNUM . ' ', 0, 12)],
        ]);

        return self::recursive(
            $leaf,
            static fn(ArbitraryInterface $inner): ArbitraryInterface => new FrequencyArbitrary([
                [1, new ArrayArbitrary($inner, 0, 4)],
                [1, new DictionaryArbitrary(new CharsetStringArbitrary(self::ALPHA, 1, 8), $inner, 0, 4)],
            ]),
            $maxDepth,
        );
    }

    /**
     * The JSON text of {@see json()} (`json_encode` of each generated value),
     * for exercising JSON parsers and decoders.
     *
     * @return ArbitraryInterface<string>
     */
    public static function jsonString(int $maxDepth = 3): ArbitraryInterface
    {
        return new MappedArbitrary(
            self::json($maxDepth),
            static fn(mixed $value): string => (string) json_encode($value),
        );
    }

    /**
     * Strings matching a regular-expression subset. The pattern is compiled to
     * ordinary combinators, so matches shrink toward shorter/simpler strings.
     *
     * **Write the pattern without delimiters**: `[a-z]+`, not `/[a-z]+/`. A
     * delimited pattern is refused rather than compiled — the delimiters are
     * ordinary characters to this compiler, so it would have generated strings
     * beginning and ending with `/` and matching nothing the caller meant.
     * Escape the character (`\/`) to match it literally.
     *
     * Supported: literals, `.`, character classes `[...]` (ranges, negation,
     * `\d\w\s` and their negations, `[\b]` as a backspace), the escapes
     * `\d\w\s\D\W\S\t\n\r` plus `\`-escaped punctuation (the literal
     * character), quantifiers `* + ? {n} {n,} {n,m}`, alternation `|`, and
     * groups `(...)` / `(?:...)`. A single leading `^` and trailing `$` are
     * accepted as no-ops. `.` and a negated class draw from printable ASCII
     * (`0x20`..`0x7E`, so never a newline) — a subset of what the pattern
     * matches, chosen so a generated string stays readable in a counterexample.
     * Anchors elsewhere, backreferences, lookaround,
     * named/inline groups, flags, lazy/possessive quantifiers, and any other
     * alphanumeric escape (`\h`, `\Q…\E`, `\0`, ...) throw an
     * {@see \InvalidArgumentException} naming the construct — compiled as
     * literals they would generate non-matching strings.
     *
     * @param int $maxRepeat Upper bound generation uses for unbounded quantifiers (`*`, `+`, `{n,}`).
     *
     * @return ArbitraryInterface<string>
     */
    public static function regex(string $pattern, int $maxRepeat = 8): ArbitraryInterface
    {
        /** @var ArbitraryInterface<string> $arbitrary */
        $arbitrary = RegexCompiler::compile($pattern, $maxRepeat);

        return $arbitrary;
    }

    /**
     * Alias of {@see regex()} for parity with fast-check/Hypothesis naming.
     *
     * @return ArbitraryInterface<string>
     */
    public static function stringMatching(string $pattern, int $maxRepeat = 8): ArbitraryInterface
    {
        return self::regex($pattern, $maxRepeat);
    }

    /**
     * A valid {@see \Rasuvaeff\PropertyTesting\StateMachine\Command} sequence for
     * stateful / model-based testing. Starting from $initialModel, each step draws
     * a command generator and appends its command when the command's precondition
     * holds in the running model, advancing the model — so the sequence is valid
     * by construction. Shrinking drops individual steps and simplifies each command
     * through its own tree. A sequence shorter than $minLength (no applicable
     * command reached it) throws {@see GenerationExhaustedException}.
     *
     * Feed the generated {@see \Rasuvaeff\PropertyTesting\StateMachine\CommandSequence}
     * to {@see \Rasuvaeff\PropertyTesting\StateMachine\StateMachine::check()} in the
     * property body, passing a factory that builds a fresh system under test.
     *
     * @param list<ArbitraryInterface> $commandGenerators Each must produce a {@see \Rasuvaeff\PropertyTesting\StateMachine\Command}.
     *
     * @return ArbitraryInterface<\Rasuvaeff\PropertyTesting\StateMachine\CommandSequence>
     */
    public static function commands(
        mixed $initialModel,
        array $commandGenerators,
        int $minLength = 0,
        int $maxLength = 100,
    ): ArbitraryInterface {
        return new CommandSequenceArbitrary($initialModel, $commandGenerators, $minLength, $maxLength);
    }

    /**
     * A sequence of steps over a rule-based machine: one class whose
     * `#[Rule]` methods are the steps, whose `#[Invariant]` methods hold
     * after every step, and whose own fields are the model —
     * {@see commands()} without a class per command:
     *
     *     final class QueueMachine
     *     {
     *         private array $model = [];
     *
     *         public function __construct(private readonly Queue $sut) {}
     *
     *         #[Rule]
     *         public function enqueue(int $value): void          // drawn like a property's parameters
     *         {
     *             $this->sut->push($value);
     *             $this->model[] = $value;
     *         }
     *
     *         #[Rule]
     *         #[Precondition('notEmpty')]
     *         public function dequeue(): void
     *         {
     *             Assert::same($this->sut->pop(), array_shift($this->model));
     *         }
     *
     *         public function notEmpty(): bool { return $this->model !== []; }
     *
     *         #[Invariant]
     *         public function sizeMatches(): void
     *         {
     *             Assert::same($this->sut->size(), count($this->model));
     *         }
     *     }
     *
     *     Gen::rules(QueueMachine::class)
     *
     * The body calls {@see \Rasuvaeff\PropertyTesting\StateMachine\RuleSequence::run()}
     * with a factory for a fresh machine, which checks the invariants and
     * walks the steps — skipping one whose precondition is false in the
     * machine's current state, running the rule and then every invariant for
     * the others. An exception is the failed postcondition. Sequences are
     * generated and shrunk exactly as {@see commands()} sequences are: steps
     * dropped, arguments simplified. Rule parameters are drawn as
     * {@see forParameters()} draws them, with overrides from a
     * `public static function <rule>Generators(): array` or the method the
     * attribute names. A machine with no rule, a rule that is not a public
     * instance method, or a guard that does not exist is refused here, by name.
     *
     * The {@see \Rasuvaeff\PropertyTesting\StateMachine\Command} interface
     * stays the primitive for a machine whose model is a separate value;
     * this is the shape for the common case where the model is a few fields.
     *
     * The result is swarmable: `Gen::swarm(Gen::rules(Machine::class))`
     * restricts each sequence to a random, non-empty subset of the rules, one
     * variant per `#[Rule]` method in declaration order — a rule with
     * parameters is kept or dropped whole, unless it is marked
     * `#[Rule(perCase: true)]`: then it is one variant per case of its single
     * enum parameter (in `cases()` order), so a machine driving its whole
     * lifecycle through one `transition(Transition $t)` rule can be swarmed
     * too. The flag touches the swarm alone — without `swarm()` the same seed
     * draws the same sequence either way. A non-zero $minLength can starve a
     * subset into {@see GenerationExhaustedException}, as with {@see commands()}.
     *
     * @param class-string $machine The machine class: its `#[Rule]` methods are the steps.
     * @param int $minLength The fewest steps a sequence has.
     * @param int $maxLength The most steps a sequence has.
     *
     * @return ArbitraryInterface<\Rasuvaeff\PropertyTesting\StateMachine\RuleSequence>
     */
    public static function rules(string $machine, int $minLength = 0, int $maxLength = 100): ArbitraryInterface
    {
        $definition = new RuleMachine($machine);

        return new RuleSequenceArbitrary(
            new CommandSequenceArbitrary(null, $definition->stepGenerators, $minLength, $maxLength),
            new CommandSequenceArbitrary(null, $definition->swarmVariants, $minLength, $maxLength),
            $definition->invariants,
        );
    }

    /**
     * Eagerly generate $count values from $arbitrary using a fixed $seed. A
     * debugging aid for inspecting a generator's output and distribution; unlike
     * the other factories it returns values, not an arbitrary.
     *
     * @template TValue
     *
     * @param ArbitraryInterface<TValue> $arbitrary
     *
     * @return list<TValue>
     */
    public static function sample(ArbitraryInterface $arbitrary, int $count = 10, int $seed = 0): array
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('Count must be greater than or equal to 1');
        }

        $random = new Random($seed);

        /** @var list<TValue> $values */
        $values = array_map(
            static fn(int $i): mixed => $arbitrary->generate($random)->value,
            range(1, $count),
        );

        return $values;
    }

    /**
     * Eagerly generate one value from $arbitrary for a fixed $seed and collect
     * its first direct shrink candidates. A debugging aid for authors of custom
     * {@see ArbitraryInterface}s: eyeball what the shrink tree offers before
     * wiring the arbitrary into a property.
     *
     * @template TValue
     *
     * @param ArbitraryInterface<TValue> $arbitrary
     *
     * @return array{value: TValue, shrinks: list<TValue>}
     */
    public static function sampleShrinks(ArbitraryInterface $arbitrary, int $seed = 0, int $limit = 10): array
    {
        if ($limit < 1) {
            throw new \InvalidArgumentException('Limit must be greater than or equal to 1');
        }

        $shrinkable = $arbitrary->generate(new Random($seed));

        /** @var list<Shrinkable<TValue>> $candidates */
        $candidates = [];
        foreach ($shrinkable->shrinks() as $candidate) {
            $candidates[] = $candidate;

            if (count($candidates) >= $limit) {
                break;
            }
        }

        /** @var array{value: TValue, shrinks: list<TValue>} $result */
        $result = [
            'value' => $shrinkable->value,
            'shrinks' => array_map(static fn(Shrinkable $candidate): mixed => $candidate->value, $candidates),
        ];

        return $result;
    }
}
