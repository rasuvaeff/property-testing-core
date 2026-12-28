<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Arbitrary\ArrayArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\ConstantArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\FrequencyArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\MappedArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\OneOfArbitrary;
use Rasuvaeff\PropertyTesting\Arbitrary\TupleArbitrary;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;

/**
 * Compiles a regular-expression subset into ordinary combinators so generated
 * strings shrink through the existing arbitrary trees (no bespoke shrink logic).
 *
 * Grammar (recursive descent): alternation `|` -> {@see FrequencyArbitrary};
 * concatenation -> `tuple(...)` mapped through `implode`; quantifier
 * (`* + ? {n} {n,} {n,m}`) -> `arrayOf(atom, lo, hi)` mapped through `implode`;
 * atom -> group `(...)`/`(?:...)`, class `[...]`, an escape, `.`, or a literal.
 * Unsupported constructs (anchors other than a single leading `^`/trailing `$`,
 * backreferences, lookaround, named/inline groups, flags, lazy/possessive
 * quantifiers, and any alphanumeric escape outside the supported shorthands)
 * throw, naming the construct — a generator that silently ignored them would
 * emit non-matching strings.
 *
 * @internal
 */
final class RegexCompiler
{
    /**
     * Hard ceiling on an explicit `{n}`/`{n,m}` bound. Generous enough for any
     * realistic pattern, low enough that the fixed-size array it builds cannot
     * exhaust memory.
     */
    private const MAX_BOUNDED_REPEAT = 10_000;

    /**
     * Hard ceiling on the longest string a whole pattern can generate. The
     * per-quantifier bound above caps one repetition; nested quantifiers
     * multiply (`(a{10000}){10000}` is 10^8 characters), and so does a
     * `maxRepeat` above the bound, so the product is what memory sees.
     */
    private const MAX_GENERATED_LENGTH = 10_000;

    /**
     * Common PCRE delimiters, minus the bracket pairs: `[`, `(` and `{` open
     * real constructs, so a pattern starting with one says nothing about
     * delimiting.
     */
    private const DELIMITERS = '/#~%!@';

    /** Pattern modifiers PCRE allows after the closing delimiter. */
    private const MODIFIERS = 'imsxuADSUXJn';

    /** The class names PCRE accepts inside `[: :]`. */
    private const POSIX_CLASSES = ['alnum', 'alpha', 'ascii', 'blank', 'cntrl', 'digit', 'graph', 'lower', 'print', 'punct', 'space', 'upper', 'word', 'xdigit'];

    /** @var list<string> */
    private array $chars;

    private int $pos = 0;

    private function __construct(
        string $pattern,
        private readonly int $maxRepeat,
    ) {
        $this->chars = mb_str_split($pattern, 1, 'UTF-8');
    }

    public static function compile(string $pattern, int $maxRepeat = 8): ArbitraryInterface
    {
        if ($maxRepeat < 1) {
            throw new \InvalidArgumentException('Regex maxRepeat must be greater than or equal to 1');
        }
        if ($maxRepeat > self::MAX_BOUNDED_REPEAT) {
            throw new \InvalidArgumentException(sprintf(
                'Regex maxRepeat %d exceeds the maximum bounded repeat of %d',
                $maxRepeat,
                self::MAX_BOUNDED_REPEAT,
            ));
        }

        self::rejectDelimiters($pattern);

        // A single leading ^ / trailing $ is redundant when the whole string is
        // generated, so accept them as no-ops. An escaped \$ stays literal —
        // and what makes it escaped is an odd run of backslashes before it, so
        // `foo\\$` ends in a literal backslash and a real anchor.
        $body = $pattern;
        if (str_starts_with($body, '^')) {
            $body = substr($body, 1);
        }
        if (str_ends_with($body, '$') && self::backslashRunBefore($body, strlen($body) - 1) % 2 === 0) {
            $body = substr($body, 0, -1);
        }

        $compiler = new self($body, $maxRepeat);
        [$arbitrary] = $compiler->alternation();

        if (!$compiler->atEnd()) {
            throw new \InvalidArgumentException(sprintf(
                'Unexpected "%s" in regex pattern at position %d',
                $compiler->peek(),
                $compiler->pos,
            ));
        }

        return $arbitrary;
    }

    /**
     * Rejects a delimited pattern — the shape `preg_match()` takes, and the one
     * a PHP developer arrives with.
     *
     * Nothing here parses delimiters: `Gen::regex()` compiles the pattern
     * itself, so a leading `/` is a literal slash and the trailing one another,
     * and every generated string would carry both. Worse, such values still
     * pass an unanchored `preg_match($pattern, $value)`, so the property that
     * checks the generator against the same regex stays green while every value
     * is wrong. Anchored patterns do not even reach that point: the `^` after
     * the delimiter is not leading any more, and the parser blames the anchor.
     *
     * @throws \InvalidArgumentException When the pattern opens and closes with
     *         the same common delimiter.
     */
    private static function rejectDelimiters(string $pattern): void
    {
        if ($pattern === '' || !str_contains(self::DELIMITERS, $pattern[0])) {
            return;
        }

        $body = rtrim($pattern, self::MODIFIERS);

        // An escaped closer is a literal the user meant, not a delimiter.
        if (
            strlen($body) < 2
            || $body[-1] !== $pattern[0]
            || self::backslashRunBefore($body, strlen($body) - 1) % 2 === 1
        ) {
            return;
        }

        throw new \InvalidArgumentException(sprintf(
            'Regex pattern must be written without delimiters: pass %s, not %s. '
            . 'Escape the character (\\%s) to match it literally',
            var_export(substr($body, 1, -1), return: true),
            var_export($pattern, return: true),
            $pattern[0],
        ));
    }

    /**
     * Every parser below returns the arbitrary together with the longest
     * string it can generate, so the total is bounded where it is built
     * ({@see self::MAX_GENERATED_LENGTH}) rather than discovered at
     * generation time as an exhausted memory limit.
     *
     * @return array{0: ArbitraryInterface, 1: int}
     */
    private function alternation(): array
    {
        [$first, $width] = $this->concatenation();
        $branches = [$first];

        while (!$this->atEnd() && $this->peek() === '|') {
            ++$this->pos;
            [$branch, $branchWidth] = $this->concatenation();
            $branches[] = $branch;
            $width = max($width, $branchWidth);
        }

        if (count($branches) === 1) {
            return [$branches[0], $width];
        }

        return [new FrequencyArbitrary(array_map(
            static fn(ArbitraryInterface $branch): array => [1, $branch],
            $branches,
        )), $width];
    }

    /**
     * @return array{0: ArbitraryInterface, 1: int}
     */
    private function concatenation(): array
    {
        $parts = [];
        $width = 0;

        while (!$this->atEnd() && $this->peek() !== '|' && $this->peek() !== ')') {
            [$part, $partWidth] = $this->quantified();
            $parts[] = $part;
            $width = $this->guardGeneratedLength($width + $partWidth);
        }

        if ($parts === []) {
            return [new ConstantArbitrary(''), 0];
        }

        if (count($parts) === 1) {
            return [$parts[0], $width];
        }

        return [new MappedArbitrary(new TupleArbitrary(...$parts), $this->joiner()), $width];
    }

    /**
     * @return array{0: ArbitraryInterface, 1: int}
     */
    private function quantified(): array
    {
        [$atom, $atomWidth] = $this->atom();
        $bounds = $this->quantifier();

        if ($bounds === null) {
            return [$atom, $atomWidth];
        }

        // `?` / `+` right after a quantifier is PCRE's laziness / possessiveness
        // modifier, not a second quantifier — name it instead of failing later
        // with a puzzling "nothing to repeat".
        $modifier = $this->atEnd() ? '' : $this->peek();

        if ($modifier === '?' || $modifier === '+') {
            throw new \InvalidArgumentException(sprintf(
                'Regex %s quantifiers are not supported',
                $modifier === '?' ? 'lazy' : 'possessive',
            ));
        }

        [$min, $max] = $bounds;

        // A `{0}` / `{0,0}` quantifier means the atom never appears — an empty
        // string, not a zero-length repetition ArrayArbitrary would reject.
        if ($max === 0) {
            return [new ConstantArbitrary(''), 0];
        }

        // Both factors are already within MAX_BOUNDED_REPEAT, so the product
        // cannot overflow before it is checked.
        $width = $this->guardGeneratedLength($atomWidth * $max);

        return [new MappedArbitrary(new ArrayArbitrary($atom, $min, $max), $this->joiner()), $width];
    }

    /**
     * The width unchanged when it is within the ceiling, otherwise a named
     * error: the pattern as a whole would generate more than memory should
     * hold, however each quantifier looks on its own.
     */
    private function guardGeneratedLength(int $width): int
    {
        if ($width > self::MAX_GENERATED_LENGTH) {
            throw new \InvalidArgumentException(sprintf(
                'Regex pattern can generate up to %d characters, above the maximum of %d',
                $width,
                self::MAX_GENERATED_LENGTH,
            ));
        }

        return $width;
    }

    /**
     * @return array{0: int, 1: int}|null
     */
    private function quantifier(): ?array
    {
        if ($this->atEnd()) {
            return null;
        }

        $bounds = match ($this->peek()) {
            '*' => [0, $this->maxRepeat],
            '+' => [1, $this->maxRepeat],
            '?' => [0, 1],
            default => null,
        };

        if ($bounds !== null) {
            ++$this->pos;

            return $bounds;
        }

        if ($this->peek() === '{') {
            return $this->braceQuantifier();
        }

        return null;
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function braceQuantifier(): array
    {
        ++$this->pos; // consume '{'
        $min = $this->readInt();
        $this->guardBoundedRepeat($min);

        if (!$this->atEnd() && $this->peek() === '}') {
            ++$this->pos;

            return [$min, $min];
        }

        if ($this->atEnd() || $this->peek() !== ',') {
            throw new \InvalidArgumentException('Malformed regex quantifier: expected "," or "}"');
        }

        ++$this->pos; // consume ','

        if (!$this->atEnd() && $this->peek() === '}') {
            ++$this->pos;

            return [$min, max($min, $this->maxRepeat)];
        }

        $max = $this->readInt();
        $this->guardBoundedRepeat($max);

        if ($this->atEnd() || $this->peek() !== '}') {
            throw new \InvalidArgumentException('Malformed regex quantifier: expected "}"');
        }
        ++$this->pos;

        if ($max < $min) {
            throw new \InvalidArgumentException(sprintf('Regex quantifier {%d,%d} has max < min', $min, $max));
        }

        return [$min, $max];
    }

    /**
     * An explicit `{n}`/`{n,m}` bound is honoured verbatim (unlike `*`/`+`,
     * which `maxRepeat` caps), so an outsized count would build a fixed-size
     * array that exhausts memory during generation. Reject it with a named
     * error rather than silently truncating — a truncated count would generate
     * strings that do not match the pattern.
     */
    private function guardBoundedRepeat(int $count): void
    {
        if ($count > self::MAX_BOUNDED_REPEAT) {
            throw new \InvalidArgumentException(sprintf(
                'Regex quantifier repeat %d exceeds the maximum bounded repeat of %d',
                $count,
                self::MAX_BOUNDED_REPEAT,
            ));
        }
    }

    /**
     * @return array{0: ArbitraryInterface, 1: int}
     */
    private function atom(): array
    {
        $char = $this->peek();

        return match (true) {
            $char === '(' => $this->group(),
            $char === '[' => [$this->characterClass(), 1],
            $char === '\\' => [$this->escape(), 1],
            $char === '.' => [$this->consumeAndReturn($this->oneOf($this->printable())), 1],
            $char === '^', $char === '$' => throw new \InvalidArgumentException(
                'Regex anchors are only supported as a single leading "^" or trailing "$"',
            ),
            $char === '*', $char === '+', $char === '?', $char === '{' => throw new \InvalidArgumentException(
                sprintf('Regex quantifier "%s" has nothing to repeat', $char),
            ),
            default => [$this->consumeAndReturn(new ConstantArbitrary($char)), 1],
        };
    }

    /**
     * @return array{0: ArbitraryInterface, 1: int}
     */
    private function group(): array
    {
        ++$this->pos; // consume '('

        if (!$this->atEnd() && $this->peek() === '?') {
            if ($this->pos + 1 < count($this->chars) && $this->chars[$this->pos + 1] === ':') {
                $this->pos += 2; // non-capturing (?:...) — same as a capturing group for generation
            } else {
                throw new \InvalidArgumentException(
                    'Regex group modifiers (lookaround, named/inline groups, flags) are not supported',
                );
            }
        }

        $inner = $this->alternation();

        if ($this->atEnd() || $this->peek() !== ')') {
            throw new \InvalidArgumentException('Unterminated regex group: expected ")"');
        }
        ++$this->pos;

        return $inner;
    }

    private function characterClass(): ArbitraryInterface
    {
        ++$this->pos; // consume '['
        $negated = false;

        if (!$this->atEnd() && $this->peek() === '^') {
            $negated = true;
            ++$this->pos;
        }

        /** @var list<string> $members */
        $members = [];
        // PCRE: a `]` right after `[` or `[^` is a literal member, not the end
        // of the class — so `[]a]` is "] or a" and `[]`/`[^]` are unterminated.
        $first = true;

        while (!$this->atEnd() && ($first || $this->peek() !== ']')) {
            $first = false;

            if ($this->peek() === '\\') {
                ++$this->pos;
                $members = [...$members, ...$this->classEscape($this->consume())];

                continue;
            }

            $posix = $this->posixClass();

            if ($posix !== null) {
                $members = [...$members, ...$posix];

                continue;
            }

            $char = $this->consume();

            // A range a-z: '-' not first/last in the class.
            if (!$this->atEnd() && $this->peek() === '-' && $this->pos + 1 < count($this->chars) && $this->chars[$this->pos + 1] !== ']') {
                ++$this->pos; // consume '-'
                $members = [...$members, ...$this->range($char, $this->consume())];

                continue;
            }

            $members[] = $char;
        }

        if ($this->atEnd()) {
            throw new \InvalidArgumentException('Unterminated regex character class: expected "]"');
        }
        ++$this->pos; // consume ']'

        $set = $negated ? $this->complement($members) : $this->unique($members);

        if ($set === []) {
            throw new \InvalidArgumentException('Regex character class matches no characters');
        }

        return $this->oneOf($set);
    }

    private function escape(): ArbitraryInterface
    {
        ++$this->pos; // consume '\'

        if ($this->atEnd()) {
            throw new \InvalidArgumentException('Trailing backslash in regex pattern');
        }

        $char = $this->consume();

        return match ($char) {
            'd', 'w', 's', 'D', 'W', 'S' => $this->oneOf($this->classEscape($char)),
            't' => new ConstantArbitrary("\t"),
            'n' => new ConstantArbitrary("\n"),
            'r' => new ConstantArbitrary("\r"),
            'b', 'B', 'A', 'Z', 'z', 'G' => throw new \InvalidArgumentException(
                sprintf('Regex assertion "\\%s" is not supported', $char),
            ),
            '1', '2', '3', '4', '5', '6', '7', '8', '9' => throw new \InvalidArgumentException(
                sprintf('Regex backreference "\\%s" is not supported', $char),
            ),
            default => new ConstantArbitrary($this->literalEscape($char)),
        };
    }

    /**
     * A POSIX class inside a bracket expression (`[[:alpha:]]`, `[[:^digit:]]`)
     * at the cursor, consumed, as the ASCII characters PCRE matches for it; a
     * negated name draws from printable ASCII, like a negated class. Null when
     * the cursor is not on one: PCRE reads `[:` without a `name:]` after it as
     * literal characters, and so does this compiler.
     *
     * @return ?list<string>
     */
    private function posixClass(): ?array
    {
        $rest = implode('', array_slice($this->chars, $this->pos));

        if (preg_match('/\A\[:(\^?)([a-z]+):\]/', $rest, $matches) !== 1) {
            return null;
        }

        [$whole, $negated, $name] = $matches;

        if (!in_array($name, self::POSIX_CLASSES, strict: true)) {
            throw new \InvalidArgumentException(sprintf('Unknown POSIX class "[:%s:]" in regex character class', $name));
        }

        $this->pos += strlen($whole);
        $pattern = sprintf('/\A[[:%s:]]\z/', $name);
        $members = [];

        foreach ($this->range("\0", "\x7F") as $char) {
            if (preg_match($pattern, $char) === 1) {
                $members[] = $char;
            }
        }

        return $negated === '^' ? $this->without($this->printable(), $members) : $members;
    }

    /**
     * The concrete character set of a class shorthand (`\d \w \s` and negations;
     * inside a class `\b` is a backspace, not an assertion).
     *
     * @return list<string>
     */
    private function classEscape(string $char): array
    {
        return match ($char) {
            'd' => $this->digits(),
            'w' => $this->word(),
            's' => $this->whitespace(),
            'D' => $this->without($this->printable(), $this->digits()),
            'W' => $this->without($this->printable(), $this->word()),
            'S' => $this->without($this->printable(), $this->whitespace()),
            't' => ["\t"],
            'n' => ["\n"],
            'r' => ["\r"],
            'b' => ["\x08"],
            default => [$this->literalEscape($char)],
        };
    }

    /**
     * The literal character behind an escape with no shorthand of its own.
     * PCRE's rule: `\` before a non-alphanumeric character is that character.
     * An alphanumeric escape this subset does not implement (`\h`, `\Q`, `\0`,
     * `\x`, ...) carries PCRE semantics of its own — compiled as a literal it
     * would generate non-matching strings, so it throws instead.
     */
    private function literalEscape(string $char): string
    {
        if (preg_match('/\A[A-Za-z0-9]\z/', $char) === 1) {
            throw new \InvalidArgumentException(sprintf('Regex escape "\\%s" is not supported', $char));
        }

        return $char;
    }

    private function readInt(): int
    {
        $digits = '';

        while (!$this->atEnd() && $this->peek() >= '0' && $this->peek() <= '9') {
            $digits .= $this->consume();
        }

        if ($digits === '') {
            throw new \InvalidArgumentException('Malformed regex quantifier: expected a number');
        }

        return (int) $digits;
    }

    private function consumeAndReturn(ArbitraryInterface $arbitrary): ArbitraryInterface
    {
        ++$this->pos;

        return $arbitrary;
    }

    private function consume(): string
    {
        $char = $this->peek();
        ++$this->pos;

        return $char;
    }

    private function peek(): string
    {
        if ($this->atEnd()) {
            throw new \InvalidArgumentException('Unexpected end of regex pattern');
        }

        return $this->chars[$this->pos];
    }

    private function atEnd(): bool
    {
        return $this->pos >= count($this->chars);
    }

    /**
     * @param list<string> $set
     *
     * @return OneOfArbitrary<string>
     */
    private function oneOf(array $set): OneOfArbitrary
    {
        // Simplest-first (ascending codepoint) so shrinking heads toward the
        // lowest character (e.g. '0' or 'a' rather than a random one).
        $sorted = $this->unique($set);
        usort($sorted, static fn(string $a, string $b): int => self::ord($a) <=> self::ord($b));

        return new OneOfArbitrary(...$sorted);
    }

    /**
     * @return \Closure(mixed): string
     */
    private function joiner(): \Closure
    {
        return static function (mixed $parts): string {
            \assert(is_array($parts));

            return implode('', array_map(static fn(mixed $p): string => is_string($p) ? $p : '', $parts));
        };
    }

    /**
     * @return list<string>
     */
    private function range(string $from, string $to): array
    {
        $lo = self::ord($from);
        $hi = self::ord($to);

        if ($hi < $lo) {
            throw new \InvalidArgumentException(sprintf('Regex character range "%s-%s" is out of order', $from, $to));
        }

        $chars = [];
        for ($code = $lo; $code <= $hi; ++$code) {
            $chars[] = $this->chr($code);
        }

        return $chars;
    }

    /**
     * @param list<string> $members
     * @return list<string>
     */
    private function complement(array $members): array
    {
        return $this->without($this->printable(), $members);
    }

    /**
     * @param list<string> $base
     * @param list<string> $remove
     * @return list<string>
     */
    private function without(array $base, array $remove): array
    {
        $drop = array_fill_keys($remove, value: true);

        return array_values(array_filter($base, static fn(string $char): bool => !isset($drop[$char])));
    }

    /**
     * @param list<string> $members
     * @return list<string>
     */
    private function unique(array $members): array
    {
        return array_values(array_unique($members));
    }

    /**
     * @return list<string>
     */
    private function digits(): array
    {
        return $this->range('0', '9');
    }

    /**
     * @return list<string>
     */
    private function word(): array
    {
        return [...$this->range('a', 'z'), ...$this->range('A', 'Z'), ...$this->digits(), '_'];
    }

    /**
     * How many backslashes immediately precede the character at $position. An
     * odd run escapes that character; an even one leaves it a metacharacter,
     * the last backslash pair being a literal backslash of its own.
     */
    private static function backslashRunBefore(string $subject, int $position): int
    {
        $run = 0;

        while ($position - $run - 1 >= 0 && $subject[$position - $run - 1] === '\\') {
            ++$run;
        }

        return $run;
    }

    /**
     * @return list<string>
     */
    private function whitespace(): array
    {
        return [' ', "\t", "\n", "\r"];
    }

    /**
     * Printable ASCII (space..tilde) — the universe for `.` and negated classes.
     *
     * @return list<string>
     */
    private function printable(): array
    {
        return $this->range(' ', '~');
    }

    private static function ord(string $char): int
    {
        $code = mb_ord($char, 'UTF-8');

        return $code === false ? 0 : $code;
    }

    private function chr(int $code): string
    {
        $char = mb_chr($code, 'UTF-8');

        return $char === false ? '' : $char;
    }
}
