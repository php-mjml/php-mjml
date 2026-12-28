<?php

declare(strict_types=1);

/*
 * This file is part of the PHP-MJML package.
 *
 * (c) David Gorges
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace PhpMjml\Helper;

/**
 * Number arithmetic and formatting as the JS MJML implementation does it.
 *
 * Widths such as 100 / 3 end up in class names, media queries and inline styles; MJML prints them with
 * JavaScript's Number#toString, which keeps every digit needed to round-trip the float (33.333333333333336),
 * while PHP's string cast cuts them at the "precision" setting (33.333333333333).
 */
final class JsNumber
{
    /** The most fractional digits a float between 1e-6 and 1e21 needs to round-trip. */
    private const MAX_FRACTION_DIGITS = 24;

    /**
     * Format like Number#toString for values JavaScript prints without an exponent (1e-6 up to 1e21).
     */
    public static function toString(float|int $value): string
    {
        if (\is_int($value)) {
            return (string) $value;
        }

        if (0.0 === $value) {
            return '0';
        }

        if (floor($value) === $value) {
            return \sprintf('%.0F', $value);
        }

        for ($digits = 1; $digits <= self::MAX_FRACTION_DIGITS; ++$digits) {
            $formatted = \sprintf('%.'.$digits.'F', $value);

            if ((float) $formatted === $value) {
                return $formatted;
            }
        }

        return \sprintf('%.17g', $value);
    }

    /**
     * Math.round: half-way values round towards positive infinity.
     */
    public static function round(float|int $value): int
    {
        return (int) floor($value + 0.5);
    }

    /**
     * Number(value.toFixed(digits)).
     */
    public static function toFixed(float|int $value, int $digits): float
    {
        return (float) \sprintf('%.'.$digits.'F', $value);
    }
}
