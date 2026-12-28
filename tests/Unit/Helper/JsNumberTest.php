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

namespace PhpMjml\Tests\Unit\Helper;

use PhpMjml\Helper\JsNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JsNumberTest extends TestCase
{
    #[DataProvider('toStringProvider')]
    public function testToStringMatchesJavascript(float|int $value, string $expected): void
    {
        $this->assertSame($expected, JsNumber::toString($value));
    }

    /**
     * Expected values are what Number#toString prints in Node.
     *
     * @return array<string, array{float|int, string}>
     */
    public static function toStringProvider(): array
    {
        return [
            'integer' => [50, '50'],
            'integral float' => [50.0, '50'],
            'negative zero' => [-0.0, '0'],
            'a third of 100' => [100 / 3, '33.333333333333336'],
            'a seventh of 100' => [100 / 7, '14.285714285714286'],
            'pixel share of a third' => [550 * (100 / 3) / 100, '183.33333333333337'],
            'pixel share of a seventh' => [600 / 7, '85.71428571428571'],
            'short fraction' => [0.1 + 0.2, '0.30000000000000004'],
            'exact fraction' => [12.5, '12.5'],
            'negative fraction' => [-33.25, '-33.25'],
        ];
    }

    #[DataProvider('roundProvider')]
    public function testRoundMatchesMathRound(float|int $value, int $expected): void
    {
        $this->assertSame($expected, JsNumber::round($value));
    }

    /**
     * @return array<string, array{float|int, int}>
     */
    public static function roundProvider(): array
    {
        return [
            'just above an integer' => [200.00000000000003, 200],
            'half rounds up' => [2.5, 3],
            'negative half rounds up' => [-2.5, -2],
            'just below a half' => [200.49999999999997, 200],
            'integer' => [7, 7],
        ];
    }

    public function testToFixedRoundsToTheGivenDigits(): void
    {
        $this->assertSame(33.333333, JsNumber::toFixed(200 / 600 * 100, 6));
        $this->assertSame(25.0, JsNumber::toFixed(150 / 600 * 100, 6));
    }
}
