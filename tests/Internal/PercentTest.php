<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Internal;

use Rasuvaeff\PropertyTesting\Internal\Percent;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

#[Test]
#[Covers(Percent::class)]
final class PercentTest
{
    public function oneDivisionOverTheScaledCount(): void
    {
        Assert::same(Percent::of(57, 100), 57.0);
        Assert::same(Percent::of(29, 100), 29.0);
        Assert::same(Percent::of(1, 3), fdiv(100, 3));
        Assert::same(Percent::of(3, 3), 100.0);
    }

    public function anEmptyDenominatorIsZero(): void
    {
        Assert::same(Percent::of(0, 0), 0.0);
        Assert::same(Percent::of(5, 0), 0.0);
    }
}
