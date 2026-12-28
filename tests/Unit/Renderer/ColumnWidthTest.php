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

namespace PhpMjml\Tests\Unit\Renderer;

use PhpMjml\Renderer\Mjml2Html;
use PHPUnit\Framework\TestCase;

/**
 * Column and group widths as MJML 5 computes them; the expected fragments are taken from its output.
 */
final class ColumnWidthTest extends TestCase
{
    private Mjml2Html $renderer;

    protected function setUp(): void
    {
        $this->renderer = Mjml2Html::create();
    }

    public function testThreeColumnsKeepTheExactShare(): void
    {
        $html = $this->render('<mj-body><mj-section>'.str_repeat('<mj-column><mj-text>A</mj-text></mj-column>', 3).'</mj-section></mj-body>');

        $this->assertSame(3, substr_count($html, 'class="mj-column-per-33-333333333333336 mj-outlook-group-fix"'));
        $this->assertStringContainsString('.mj-column-per-33-333333333333336 { width:33.333333333333336% !important; max-width: 33.333333333333336%; }', $html);
        $this->assertSame(3, substr_count($html, 'style="vertical-align:top;width:200px;"'));
    }

    public function testColumnPixelWidthIsRounded(): void
    {
        $html = $this->render('<mj-body width="550px"><mj-section>'.str_repeat('<mj-column><mj-text>A</mj-text></mj-column>', 3).'</mj-section></mj-body>');

        $this->assertSame(3, substr_count($html, 'style="vertical-align:top;width:183px;"'));
    }

    public function testGroupWidthIsNotRounded(): void
    {
        $html = $this->render('<mj-body width="550px"><mj-section>'.str_repeat('<mj-group><mj-column><mj-text>A</mj-text></mj-column></mj-group>', 3).'</mj-section></mj-body>');

        $this->assertSame(3, substr_count($html, 'style="width:183.33333333333337px;"'));
        $this->assertSame(3, substr_count($html, 'class="mj-column-per-33 mj-outlook-group-fix"'));
        $this->assertStringContainsString('.mj-column-per-33 { width:33.333333333333336% !important; max-width: 33.333333333333336%; }', $html);
    }

    public function testGroupOutlookCellsHaveNoClass(): void
    {
        $html = $this->render('<mj-body><mj-section><mj-group><mj-column css-class="first"><mj-text>A</mj-text></mj-column><mj-column><mj-text>B</mj-text></mj-column></mj-group></mj-section></mj-body>');

        $this->assertSame(2, substr_count($html, '<td style="vertical-align:top;width:300px;">'));
        $this->assertStringNotContainsString('first-outlook', $html);
        $this->assertStringContainsString('class="mj-column-per-50 mj-outlook-group-fix first"', $html);
    }

    public function testPixelColumnInGroupKeepsSixDecimalsOnMobile(): void
    {
        $html = $this->render('<mj-body><mj-section><mj-group><mj-column width="200px"><mj-text>A</mj-text></mj-column><mj-column width="400px"><mj-text>B</mj-text></mj-column></mj-group></mj-section></mj-body>');

        $this->assertStringContainsString('vertical-align:top;width:33.333333%;', $html);
        $this->assertStringContainsString('vertical-align:top;width:66.666667%;', $html);
    }

    private function render(string $body): string
    {
        return $this->renderer->render('<mjml>'.$body.'</mjml>')->html;
    }
}
