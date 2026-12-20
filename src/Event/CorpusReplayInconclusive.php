<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Event;

use Rasuvaeff\PropertyTesting\Runner\PropertyResult;

/**
 * A recorded seed was replayed and the replay could neither reproduce the
 * failure nor pass: it gave up on discards, ran out of its time budget,
 * missed a coverage requirement, timed out on an input. The entry stays in
 * the corpus and the property goes on to its random phase — one machine's
 * inconclusive replay must not fail every machine sharing the corpus, nor
 * forget a regression nobody proved healed.
 * {@see \Rasuvaeff\PropertyTesting\Runner\DiagnosticListener} turns it into a warning.
 *
 * @api
 */
final readonly class CorpusReplayInconclusive implements PropertyEvent
{
    /**
     * @param string $propertyId The property whose corpus entry was replayed.
     * @param int $seed The recorded seed.
     * @param PropertyResult $result What the replay ended with — never `Passed` or `Falsified`.
     */
    public function __construct(
        public string $propertyId,
        public int $seed,
        public PropertyResult $result,
    ) {}
}
