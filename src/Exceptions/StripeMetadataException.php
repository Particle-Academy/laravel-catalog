<?php

declare(strict_types=1);

namespace LaravelCatalog\Exceptions;

use InvalidArgumentException;

/** Product or price metadata does not fit Stripe's limits, so it was not sent. */
final class StripeMetadataException extends InvalidArgumentException
{
}
