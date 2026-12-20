<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Event;

/**
 * The property finished green without checking anything: a phase set taken
 * from `PROPERTY_PHASES` left out {@see \Rasuvaeff\PropertyTesting\Runner\Phase::Random},
 * the property declares no examples, and no corpus entry was replayed. The
 * result stays `Passed` with zero checks — a suite-wide dial must not fail
 * properties it was never aimed at — and this event is emitted right before
 * {@see PropertyFinished} so an adapter can count such properties and print
 * one summary line per test run.
 *
 * The engine prints nothing for it:
 * {@see \Rasuvaeff\PropertyTesting\Runner\DiagnosticLines::ofEvent()} returns
 * null, because a line per property would repeat the same advice hundreds of
 * times. A phase set the property pins itself is refused before the run
 * instead, so this event only ever describes the environment's choice.
 *
 * @api
 */
final readonly class PropertyNotExercised implements PropertyEvent
{
    /**
     * The phase set excludes the random phase and the property has no examples.
     */
    public const REASON_NO_EXAMPLES = 'no-examples';

    /**
     * @param string $propertyId The property that checked nothing.
     * @param string $reason Why; currently always {@see REASON_NO_EXAMPLES}.
     */
    public function __construct(
        public string $propertyId,
        public string $reason,
    ) {}
}
