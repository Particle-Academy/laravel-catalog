<?php

declare(strict_types=1);

namespace LaravelCatalog\Exceptions;

use InvalidArgumentException;

/**
 * An amount carries more precision than its currency has. Refused rather than
 * rounded: only the caller knows whether the extra digit is a rounding question
 * or a typo.
 */
final class MoneyPrecisionException extends InvalidArgumentException {}
