<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Runner;

use Rasuvaeff\PropertyTesting\Event\CorpusFailed;
use Rasuvaeff\PropertyTesting\Event\CorpusReplayInconclusive;
use Rasuvaeff\PropertyTesting\Event\PropertyEvent;
use Rasuvaeff\PropertyTesting\PropertyListener;

/**
 * The always-on diagnostics of a run as a listener, worded once for every
 * adapter by {@see DiagnosticLines::ofEvent()}: one warning when the corpus
 * fails ("corpus unavailable") and one when a recorded seed replays
 * inconclusively. Unlike {@see TraceListener} it is meant to be registered
 * without `PROPERTY_VERBOSE` — these are the lines a silent corpus used to
 * swallow. The engine still never prints: each line goes to the sink the
 * adapter hands over.
 *
 * ```php
 * $listeners[] = new DiagnosticListener(static function (DiagnosticLine $line): void {
 *     fwrite(STDERR, $line->text . "\n");
 * });
 * ```
 *
 * Exception-hardened like {@see TraceListener}: a failing sink must not
 * abort the run it reports on.
 *
 * @api
 */
final readonly class DiagnosticListener implements PropertyListener
{
    /**
     * @param \Closure(DiagnosticLine): void $sink Receives each line.
     */
    public function __construct(
        private \Closure $sink,
    ) {}

    /**
     * Hands the line for an event the diagnostics cover to the sink; ignores the others.
     *
     * @param PropertyEvent $event Any engine event.
     */
    #[\Override]
    public function onEvent(PropertyEvent $event): void
    {
        if (!$event instanceof CorpusFailed && !$event instanceof CorpusReplayInconclusive) {
            return;
        }

        try {
            $separator = strrpos($event->propertyId, '::');
            $line = DiagnosticLines::ofEvent($separator === false ? $event->propertyId : substr($event->propertyId, $separator + 2), $event);

            if ($line instanceof DiagnosticLine) {
                ($this->sink)($line);
            }
        } catch (\Throwable) {
            // Deliberately swallowed — see the class docblock.
        }
    }
}
