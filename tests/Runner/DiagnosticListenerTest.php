<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Tests\Runner;

use Rasuvaeff\PropertyTesting\Event\CorpusFailed;
use Rasuvaeff\PropertyTesting\Event\RunPassed;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Runner\CallableTrialExecutor;
use Rasuvaeff\PropertyTesting\Runner\DiagnosticLevel;
use Rasuvaeff\PropertyTesting\Runner\DiagnosticLine;
use Rasuvaeff\PropertyTesting\Runner\DiagnosticListener;
use Rasuvaeff\PropertyTesting\Runner\Passed;
use Rasuvaeff\PropertyTesting\Runner\PropertyConfig;
use Rasuvaeff\PropertyTesting\Runner\PropertyDefinition;
use Rasuvaeff\PropertyTesting\Runner\PropertyRunner;
use Rasuvaeff\PropertyTesting\Tests\Support\ThrowingCorpus;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * The always-on warnings (corpus unavailable, replay inconclusive) reach the
 * sink the adapter hands over; nothing here writes to a real stream.
 */
#[Test]
#[Covers(DiagnosticListener::class)]
final class DiagnosticListenerTest
{
    public function aCorpusThatFailsReachesTheSinkAsOneWarning(): void
    {
        $lines = [];

        $result = (new PropertyRunner())->run(
            new PropertyDefinition(
                id: 'Suite::corpusDown',
                name: 'corpusDown',
                generators: ['n' => Gen::int()],
                parameterNames: ['n'],
                config: new PropertyConfig(runs: 3, seed: 1),
            ),
            new CallableTrialExecutor(static function (int $n): void {}),
            [new DiagnosticListener(static function (DiagnosticLine $line) use (&$lines): void {
                $lines[] = $line;
            })],
            new ThrowingCorpus(),
        );

        Assert::instanceOf($result, Passed::class);
        Assert::same(count($lines), 1);
        Assert::same($lines[0]->level, DiagnosticLevel::Warning);
        Assert::same($lines[0]->text, 'Property "corpusDown" corpus unavailable (recall): corpus backend is down');
    }

    public function aPropertyIdWithoutAClassIsUsedWhole(): void
    {
        $lines = [];
        $listener = new DiagnosticListener(static function (DiagnosticLine $line) use (&$lines): void {
            $lines[] = $line->text;
        });

        $listener->onEvent(new CorpusFailed('bare', 'prune', new \RuntimeException('x')));
        $listener->onEvent(new RunPassed('bare', 1, [], [], [], 0));

        Assert::same($lines, ['Property "bare" corpus unavailable (prune): x']);
    }

    public function aFailingSinkDoesNotAbortTheRun(): void
    {
        $listener = new DiagnosticListener(static function (DiagnosticLine $line): void {
            throw new \RuntimeException('sink is broken');
        });

        $listener->onEvent(new CorpusFailed('C::p', 'recall', new \RuntimeException('x')));

        Assert::true(actual: true);
    }
}
