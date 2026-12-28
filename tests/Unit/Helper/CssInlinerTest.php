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

use PhpMjml\Helper\CssInliner;
use PhpMjml\Security\InlineCssBudget;
use PhpMjml\Security\LimitExceededException;
use PhpMjml\Security\UrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The expected HTML is what Juice 11 returns for the same input with the options MJML 5 passes to it
 * (applyStyleTags: false, extraCss, insertPreservedExtraCss: false, removeStyleTags: false).
 */
final class CssInlinerTest extends TestCase
{
    #[DataProvider('juiceProvider')]
    public function testInlinesLikeJuice(string $html, string $css, string $expected): void
    {
        $errors = [];

        $this->assertSame($expected, CssInliner::inline($html, [$css], $errors));
        $this->assertSame([], $errors);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function juiceProvider(): array
    {
        return [
            'important declaration overrides the style attribute' => [
                '<p style="color: red;">x</p>',
                'p { color: blue !important; }',
                '<p style="color: blue;">x</p>',
            ],
            'style attribute wins over a plain declaration' => [
                '<p style="color: red;">x</p>',
                'p { color: blue; font-size: 12px; }',
                '<p style="font-size: 12px; color: red;">x</p>',
            ],
            'higher specificity wins over a later rule' => [
                '<p class="a">x</p>',
                '.a { color: red; } p { color: blue; }',
                '<p class="a" style="color: red;">x</p>',
            ],
            'later rule wins on equal specificity' => [
                '<p class="a b">x</p>',
                '.a { color: red; } .b { color: blue; }',
                '<p class="a b" style="color: blue;">x</p>',
            ],
            'dimensions and alignment become attributes' => [
                '<table><tbody><tr><td class="c">x</td></tr></tbody></table><img class="i" src="x.png">',
                '.c { text-align: right; background-color: #eeeeee; vertical-align: top; width: 50%; } .i { width: 120px; height: auto; }',
                '<table><tbody><tr><td class="c" style="text-align: right; background-color: #eeeeee; vertical-align: top; width: 50%;" width="50%" align="right" bgcolor="#eeeeee" valign="top">x</td></tr></tbody></table><img class="i" src="x.png" style="width: 120px; height: auto;" width="120" height="auto">',
            ],
            'background image becomes the background attribute' => [
                '<table class="t"><tbody><tr><td>x</td></tr></tbody></table>',
                '.t { background-image: url("bg.png"); }',
                '<table class="t" style="background-image: url(\'bg.png\');" background="bg.png"><tbody><tr><td>x</td></tr></tbody></table>',
            ],
            'at-rules, ignored pseudo-classes and pseudo-elements are skipped' => [
                '<p>x</p>',
                '@media (max-width: 480px) { p { color: red; } } p:hover { color: green; } p::before { content: "x"; } p { margin: 0; }',
                '<p style="margin: 0;">x</p>',
            ],
            'double quotes become single quotes' => [
                '<p>x</p>',
                'p { font-family: "Open Sans", Arial; }',
                '<p style="font-family: \'Open Sans\', Arial;">x</p>',
            ],
            'custom properties resolve var() from an ancestor or the fallback' => [
                '<div class="w"><p>x</p></div>',
                '.w { --brand: #123456; } p { color: var(--brand); border: 1px solid var(--missing, #000); }',
                '<div class="w"><p style="color: #123456; border: 1px solid #000;">x</p></div>',
            ],
            'one selector keeps every value of a repeated property' => [
                '<p>x</p>',
                'p { color: red; color: blue; }',
                '<p style="color: red; color: blue;">x</p>',
            ],
            ':not() counts the specificity of its argument' => [
                '<p class="a">x</p>',
                'p:not(.b) { color: red; } .a { color: blue; }',
                '<p class="a" style="color: red;">x</p>',
            ],
        ];
    }

    public function testSelectorMatchesTheBodyAttributes(): void
    {
        $errors = [];

        $html = CssInliner::inline('<p>x</p>', ['.dark p { color: white; }'], $errors, null, ['lang' => 'en'], ['class' => 'dark']);

        $this->assertSame('<p style="color: white;">x</p>', $html);
    }

    public function testInvalidSelectorIsReportedAndSkipped(): void
    {
        $errors = [];

        $html = CssInliner::inline('<p>x</p>', ['p:unknown-pseudo { color: red; } p { margin: 0; }'], $errors);

        $this->assertSame('<p style="margin: 0;">x</p>', $html);
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('mj-style inline: Invalid CSS selector "p:unknown-pseudo"', $errors[0]);
    }

    public function testStyleSheetsAreJoinedBeforeParsing(): void
    {
        $errors = [];

        $html = CssInliner::inline('<p class="a">x</p>', ['.a { color: red; }', 'p { color: blue; }'], $errors);

        $this->assertSame('<p class="a" style="color: red;">x</p>', $html);
    }

    public function testVariableExpansionIsLimited(): void
    {
        $css = 'p { --a: '.str_repeat('x', 1000).'; color: '.str_repeat('var(--a) ', 100).'; }';
        $errors = [];

        $this->expectException(LimitExceededException::class);
        $this->expectExceptionMessage('var() expansion');

        CssInliner::inline('<p>x</p>', [$css], $errors, budget: new InlineCssBudget(maxVariableBytes: 100_000));
    }

    #[DataProvider('tooManyDeclarationsProvider')]
    public function testDeclarationsAreLimited(string $html, string $css): void
    {
        $errors = [];

        $this->expectException(LimitExceededException::class);
        $this->expectExceptionMessage('declaration count');

        CssInliner::inline($html, [$css], $errors, budget: new InlineCssBudget(maxDeclarations: 50));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function tooManyDeclarationsProvider(): array
    {
        return [
            'in the stylesheet' => ['<p>x</p>', 'b { '.str_repeat('color: red;', 51).' }'],
            'in a style attribute' => ['<p style="'.str_repeat('color: red;', 50).'">x</p>', 'p { margin: 0; }'],
            'applied to many elements' => [str_repeat('<p>x</p>', 50), 'p { margin: 0; }'],
        ];
    }

    public function testDeeplyNestedNotIsReportedAndSkipped(): void
    {
        $errors = [];

        $html = CssInliner::inline('<p>x</p>', [str_repeat(':not(', 20_000).'p'.str_repeat(')', 20_000).' { color: red; } p { margin: 0; }'], $errors);

        $this->assertSame('<p style="margin: 0;">x</p>', $html);
        $this->assertCount(1, $errors);
        $this->assertStringContainsString(':not() is nested more than', $errors[0]);
    }

    #[DataProvider('dangerousBackgroundProvider')]
    public function testDangerousUrlIsNotCopiedToTheBackgroundAttribute(string $value): void
    {
        $errors = [];

        $html = CssInliner::inline('<table><tbody><tr><td>x</td></tr></tbody></table>', ['td { background-image: '.$value.'; }'], $errors, urlValidator: new UrlValidator());

        $this->assertStringNotContainsString('background="', $html);
        $this->assertCount(1, $errors);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dangerousBackgroundProvider(): array
    {
        return [
            'url()' => ['url(javascript:alert)'],
            'quoted url()' => ['url("javascript:alert(1)")'],
            'leading space' => ['url( javascript:alert(1))'],
            'upper case scheme' => ['url(JavaScript:alert(1))'],
            'bare value' => ['javascript:alert(1)'],
        ];
    }
}
