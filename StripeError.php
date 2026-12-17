<?php

declare(strict_types=1);

namespace estuaries_modules\Stripe;

use RuntimeException;

/**
 * A Stripe call that did not succeed (moved here from core in 2.109.0, the
 * Stripe connector package; built in core 2.99.4). The message is Stripe's
 * own (or "Could not reach Stripe: …"), never the secret key; $status is the
 * HTTP status, 0 when nothing came back.
 */
final class StripeError extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 0)
    {
        parent::__construct($message, $status);
    }
}
