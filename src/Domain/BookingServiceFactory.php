<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Supplies the booking service to a controller at request time.
 *
 * `AvailabilityController` and `BookingController` used to take `Closure(): BookingService`, which
 * is a contract written in a docblock and checked by nobody. PHPStan could not see across the
 * call, so a factory returning the wrong service — or a route passing the wrong closure — was a
 * `TypeError` at the point of use, inside a request, rather than an error at the wiring site.
 *
 * An interface moves the same laziness into something the analyser can follow: the constructor
 * states the type, `make()` states the return type, and any implementation is checkable. The
 * laziness is kept because the booking service opens a unit of work over the shared connection,
 * and a public page that never books anything must not pay for it.
 */
interface BookingServiceFactory
{
    public function bookingService(): BookingService;
}
