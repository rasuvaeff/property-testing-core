<?php

declare(strict_types=1);

namespace Rasuvaeff\PropertyTesting\Internal;

use Rasuvaeff\PropertyTesting\Event\PropertyEvent;
use Rasuvaeff\PropertyTesting\PropertyListener;

/**
 * The observers of one run, notified in registration order. A listener
 * exception is deliberately not caught: a listener observes the run, and its
 * failure is an infrastructure failure of the run itself, not something to hide.
 *
 * @internal
 */
final readonly class Listeners
{
    /** @param list<PropertyListener> $listeners */
    public function __construct(
        private array $listeners,
    ) {}

    public function emit(PropertyEvent $event): void
    {
        foreach ($this->listeners as $listener) {
            $listener->onEvent($event);
        }
    }
}
