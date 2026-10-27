<?php

declare(strict_types=1);

namespace AiCore\Application\Ports\Commerce;

/**
 * Consumer port of commerce.reservations.* (owner: commerce). The operation id is the idempotency key: a retry
 * with the same id and body returns the same reservation.
 */
interface CommerceReservations extends CreditReservations {}
