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

use PhpMjml\Security\InlineCssBudget;
use PhpMjml\Security\LimitExceededException;
use PhpMjml\Security\UrlValidator;

/**
 * Inlines CSS rules into matching HTML elements' style attributes.
 *
 * Mirrors Juice, the inliner of the JS MJML implementation, with the options MJML calls it with:
 * - per property, the declaration of the highest rank wins: an !important declaration first,
 *   then the element's own style attribute, then selector specificity, then source order;
 * - "!important" is removed from the inlined values;
 * - width and height are copied to the attributes of table, td, th and img, and background-color,
 *   background-image, text-align and vertical-align to bgcolor, background, align and valign on
 *   table elements;
 * - custom properties resolve var() calls and are left out of the style attribute.
 *
 * Selectors are matched by PHP's native HTML5 document (\Dom\HTMLDocument) on PHP 8.4+, so
 * matching runs in C and the document is parsed exactly once, and by Symfony DomCrawler before.
 *
 * @phpstan-type Declaration array{name: string, value: string, important: bool}
 * @phpstan-type Rule array{selector: string, declarations: list<array{name: string, value: string, important: bool, position: int}>}
 * @phpstan-type Property array{value: string, rank: list<int>, source: int}
 * @phpstan-type Edited array<int, array{element: \Dom\Element|\DOMElement, properties: array<string, non-empty-list<Property>>}>
 */
final class CssInliner
{
    /** Pseudo-classes for which Juice skips the whole rule. */
    private const IGNORED_PSEUDOS = ['hover', 'active', 'focus', 'visited', 'link'];

    /** Juice inlines pseudo-elements only with inlinePseudoElements, which MJML leaves off. */
    private const PSEUDO_ELEMENTS = ['before', 'after'];

    private const NON_VISUAL_ELEMENTS = ['head', 'title', 'base', 'link', 'style', 'meta', 'script', 'noscript'];

    private const DIMENSION_ELEMENTS = ['table', 'td', 'th', 'img'];

    private const TABLE_ELEMENTS = ['table', 'th', 'tr', 'td', 'caption', 'colgroup', 'col', 'thead', 'tbody', 'tfoot'];

    private const STYLE_TO_ATTRIBUTE = [
        'background-color' => 'bgcolor',
        'background-image' => self::BACKGROUND_ATTRIBUTE,
        'text-align' => 'align',
        'vertical-align' => 'valign',
    ];

    /** A style attribute declaration ranks above every selector and below every !important declaration. */
    private const STYLE_ATTRIBUTE_RANK = 1;

    private const IMPORTANT_RANK = 2;

    private const STYLE_ATTRIBUTE_SOURCE = -1;

    private const BACKGROUND_ATTRIBUTE = 'background';

    /** Each nested :not() is analyzed again, so deeper selectors are reported instead of matched. */
    private const MAX_NOT_DEPTH = 10;

    private const VARIABLE_CALL = '/var\s*\(/i';

    /** A CSS function call without nested calls, as Juice resolves var() in: name, first argument, fallback. */
    private const FUNCTION_CALL = '/([a-z\-]+)\s*\(\s*([^\(\)]*?)\s*(?:,\s*([^\(\)]*?)\s*)?\s*\)/i';

    /**
     * Inline CSS rules into matching HTML elements.
     *
     * MJML inlines the whole document, so a selector may name the <html> and <body> elements around the
     * HTML; their attributes are matched against, while the styles they would receive are left out.
     *
     * @param string                $html           The HTML to process
     * @param list<string>          $cssStrings     Raw CSS strings to inline
     * @param list<string>          $errors         Collects any errors encountered
     * @param int|null              $maxRules       Maximum number of rules (each is matched against the whole document)
     * @param array<string, string> $htmlAttributes Attributes of the <html> element around the HTML
     * @param array<string, string> $bodyAttributes Attributes of the <body> element around the HTML
     * @param InlineCssBudget       $budget         Limits the declarations and var() expansion of this call
     * @param UrlValidator|null     $urlValidator   Validates URLs copied to background attributes, null to copy all
     *
     * @throws LimitExceededException
     */
    public static function inline(string $html, array $cssStrings, array &$errors, ?int $maxRules = null, array $htmlAttributes = [], array $bodyAttributes = [], InlineCssBudget $budget = new InlineCssBudget(), ?UrlValidator $urlValidator = null): string
    {
        // MJML hands Juice the inline styles joined into one stylesheet.
        $rules = self::parseRules(implode('', $cssStrings), $budget);

        if (null !== $maxRules && \count($rules) > $maxRules) {
            throw LimitExceededException::create('inline CSS rule count', \count($rules), $maxRules);
        }

        if ([] === $rules) {
            return $html;
        }

        $wrappedHtml = '<html'.self::attributes($htmlAttributes).'><body'.self::attributes($bodyAttributes).'>'
            .'<mjml-root xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">'.$html.'</mjml-root>'
            .'</body></html>';

        if (class_exists(\Dom\HTMLDocument::class)) {
            return self::inlineWithNativeDom($wrappedHtml, $rules, $errors, $budget, $urlValidator);
        }

        return self::inlineWithCrawler($wrappedHtml, $rules, $errors, $budget, $urlValidator);
    }

    /**
     * Parse CSS text into an array of selector/declarations pairs.
     *
     * @deprecated since 0.4.0, unused by inline(), which parses at-rules, quotes and parentheses
     *
     * @return list<array{selector: string, declarations: string}>
     */
    public static function parseCssRules(string $css): array
    {
        // Strip CSS comments
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);

        $rules = [];

        if (!preg_match_all('/([^{]+)\{([^}]*)\}/s', $css, $matches, \PREG_SET_ORDER)) {
            return [];
        }

        foreach ($matches as $match) {
            $selectors = $match[1];
            $declarations = trim($match[2]);

            if ('' === $declarations) {
                continue;
            }

            // Handle comma-separated selectors
            foreach (explode(',', $selectors) as $selector) {
                $selector = trim($selector);
                if ('' !== $selector) {
                    $rules[] = [
                        'selector' => $selector,
                        'declarations' => $declarations,
                    ];
                }
            }
        }

        return $rules;
    }

    /**
     * Merge new CSS declarations into existing inline style.
     *
     * @deprecated since 0.4.0, unused by inline(): an existing property always wins here, while
     *             Juice lets an !important declaration override the style attribute
     */
    public static function mergeStyles(string $existing, string $new): string
    {
        $existingProps = self::parseDeclarations($existing);
        $newProps = self::parseDeclarations($new);

        // New properties are added only if not already defined inline
        $merged = array_merge($newProps, $existingProps);

        $parts = [];
        foreach ($merged as $prop => $value) {
            $parts[] = "{$prop}: {$value}";
        }

        return implode('; ', $parts).';';
    }

    /**
     * Parse CSS declarations string into an associative array.
     *
     * @return array<string, string>
     */
    public static function parseDeclarations(string $declarations): array
    {
        $result = [];

        foreach (self::parseDeclarationList($declarations) as $declaration) {
            $result[$declaration['name']] = $declaration['important'] ? $declaration['value'].' !important' : $declaration['value'];
        }

        return $result;
    }

    /**
     * Fast path for PHP 8.4+: native HTML5 document with C-level CSS selector matching.
     *
     * @param list<Rule>   $rules
     * @param list<string> $errors
     */
    private static function inlineWithNativeDom(string $wrappedHtml, array $rules, array &$errors, InlineCssBudget $budget, ?UrlValidator $urlValidator): string
    {
        $document = \Dom\HTMLDocument::createFromString($wrappedHtml, \LIBXML_COMPACT | \LIBXML_NOERROR, 'UTF-8');

        self::applyRules($rules, static function (string $selector) use ($document): iterable {
            try {
                return $document->querySelectorAll($selector);
            } catch (\DOMException $e) {
                throw new \InvalidArgumentException($e->getMessage(), 0, $e);
            }
        }, $errors, $budget, $urlValidator);

        $root = $document->querySelector('mjml-root');
        \assert($root instanceof \Dom\Element);

        return $root->innerHTML;
    }

    /**
     * @param array<string, string> $attributes
     */
    private static function attributes(array $attributes): string
    {
        $html = '';

        foreach ($attributes as $name => $value) {
            $html .= ' '.htmlspecialchars($name, \ENT_QUOTES, 'UTF-8').'="'.htmlspecialchars($value, \ENT_QUOTES, 'UTF-8').'"';
        }

        return $html;
    }

    /**
     * Fallback for PHP 8.2/8.3: Symfony DomCrawler with XPath-translated selectors.
     *
     * @param list<Rule>   $rules
     * @param list<string> $errors
     */
    private static function inlineWithCrawler(string $wrappedHtml, array $rules, array &$errors, InlineCssBudget $budget, ?UrlValidator $urlValidator): string
    {
        $crawler = new \Symfony\Component\DomCrawler\Crawler($wrappedHtml);

        self::applyRules($rules, static function (string $selector) use ($crawler): iterable {
            try {
                $elements = [];

                foreach ($crawler->filter($selector) as $node) {
                    if ($node instanceof \DOMElement) {
                        $elements[] = $node;
                    }
                }

                return $elements;
            } catch (\Symfony\Component\CssSelector\Exception\ExceptionInterface $e) {
                throw new \InvalidArgumentException($e->getMessage(), 0, $e);
            }
        }, $errors, $budget, $urlValidator);

        return $crawler->filter('mjml-root')->html();
    }

    /**
     * @param list<Rule>                                           $rules
     * @param \Closure(string): iterable<\Dom\Element|\DOMElement> $querySelectorAll throws \InvalidArgumentException for an invalid selector
     * @param list<string>                                         $errors
     */
    private static function applyRules(array $rules, \Closure $querySelectorAll, array &$errors, InlineCssBudget $budget, ?UrlValidator $urlValidator): void
    {
        /** @var Edited $edited */
        $edited = [];

        foreach ($rules as $source => $rule) {
            try {
                $selector = self::analyzeSelector($rule['selector']);

                if ($selector['skipped']) {
                    continue;
                }

                $elements = $querySelectorAll($rule['selector']);
            } catch (\InvalidArgumentException $e) {
                $errors[] = \sprintf(
                    'mj-style inline: Invalid CSS selector "%s" - %s',
                    $rule['selector'],
                    $e->getMessage()
                );
                continue;
            }

            // Built once per rule, so all matching elements share the same arrays
            $properties = [];

            foreach ($rule['declarations'] as $declaration) {
                $properties[] = [$declaration['name'], [
                    'value' => $declaration['value'],
                    'rank' => [$declaration['important'] ? self::IMPORTANT_RANK : 0, ...$selector['specificity'], $declaration['position']],
                    'source' => $source,
                ]];
            }

            foreach ($elements as $element) {
                if (\in_array(strtolower((string) $element->localName), self::NON_VISUAL_ELEMENTS, true)) {
                    continue;
                }

                $id = spl_object_id($element);
                $edited[$id] ??= ['element' => $element, 'properties' => self::styleAttributeProperties($element, $budget)];

                $budget->spendDeclarations(\count($properties));

                foreach ($properties as [$name, $property]) {
                    self::addProperty($edited[$id]['properties'], $name, $property);
                }
            }
        }

        foreach (array_keys($edited) as $id) {
            self::writeStyleAttribute($id, $edited, $budget);
        }

        foreach ($edited as $entry) {
            self::writeAttributes($entry['element'], $entry['properties'], $errors, $urlValidator);
        }
    }

    /**
     * The element's own declarations, ranked above every selector.
     *
     * @return array<string, non-empty-list<Property>>
     */
    private static function styleAttributeProperties(\Dom\Element|\DOMElement $element, InlineCssBudget $budget): array
    {
        $properties = [];

        foreach (self::parseDeclarationList((string) $element->getAttribute('style'), $budget) as $index => $declaration) {
            self::addProperty($properties, $declaration['name'], [
                'value' => $declaration['value'],
                'rank' => [self::STYLE_ATTRIBUTE_RANK + ($declaration['important'] ? self::IMPORTANT_RANK : 0), 0, 0, 0, $index],
                'source' => self::STYLE_ATTRIBUTE_SOURCE,
            ]);
        }

        return $properties;
    }

    /**
     * @param array<string, non-empty-list<Property>> $properties
     * @param Property                                $property
     */
    private static function addProperty(array &$properties, string $name, array $property): void
    {
        $current = isset($properties[$name]) ? self::winner($properties[$name]) : null;

        if (null === $current) {
            $properties[$name] = [$property];

            return;
        }

        if ($current['rank'] > $property['rank']) {
            return;
        }

        if ($current['source'] !== $property['source']) {
            // Juice replaces the property, which also moves it to the end of the element's property order.
            unset($properties[$name]);
            $properties[$name] = [$property];

            return;
        }

        // A property repeated within one block keeps every value (a fallback, such as a gradient after a colour).
        $properties[$name][] = $property;
    }

    /**
     * Values are added in ascending rank, so the last one wins.
     *
     * @param non-empty-list<Property> $values
     *
     * @return Property
     */
    private static function winner(array $values): array
    {
        return $values[array_key_last($values)];
    }

    /**
     * @param Edited $edited
     */
    private static function writeStyleAttribute(int $id, array &$edited, InlineCssBudget $budget): void
    {
        $declarations = [];

        foreach ($edited[$id]['properties'] as $name => $values) {
            foreach ($values as $property) {
                $declarations[] = ['name' => $name, 'property' => $property];
            }
        }

        usort($declarations, static fn (array $a, array $b): int => $a['property']['rank'] <=> $b['property']['rank']);

        $parts = [];
        $resolved = [];

        foreach ($declarations as ['name' => $name, 'property' => $property]) {
            if ('content' === $name || str_starts_with($name, '--')) {
                continue;
            }

            $property['value'] = self::resolveVariables($property['value'], $edited[$id]['element'], $edited, $budget);
            $resolved[$name][] = $property;
            $parts[] = $name.': '.str_replace('"', "'", $property['value']).';';
        }

        foreach ($resolved as $name => $values) {
            $edited[$id]['properties'][$name] = $values;
        }

        if ([] !== $parts) {
            $edited[$id]['element']->setAttribute('style', implode(' ', $parts));
        }
    }

    /**
     * @param array<string, non-empty-list<Property>> $properties
     * @param list<string>                            $errors
     */
    private static function writeAttributes(\Dom\Element|\DOMElement $element, array $properties, array &$errors, ?UrlValidator $urlValidator): void
    {
        $tagName = strtolower((string) $element->localName);
        $isTableElement = \in_array($tagName, self::TABLE_ELEMENTS, true);

        if (\in_array($tagName, self::DIMENSION_ELEMENTS, true)) {
            foreach (['width', 'height'] as $dimension) {
                $value = isset($properties[$dimension]) ? self::winner($properties[$dimension])['value'] : null;

                if (null === $value) {
                    continue;
                }

                if (1 === preg_match('/(px|auto)/', $value)) {
                    $element->setAttribute($dimension, self::replaceFirst('px', '', $value));
                } elseif ($isTableElement && str_contains($value, '%')) {
                    $element->setAttribute($dimension, $value);
                }
            }
        }

        if (!$isTableElement) {
            return;
        }

        foreach ($properties as $name => $values) {
            $attribute = self::STYLE_TO_ATTRIBUTE[$name] ?? null;

            if (null === $attribute) {
                continue;
            }

            $value = self::winner($values)['value'];

            if (self::BACKGROUND_ATTRIBUTE === $attribute && str_starts_with($value, 'url(')) {
                $value = (string) preg_replace('/^url\(([\'"]?)([^\'"]+)\1\)$/', '$2', $value);
            }

            if (1 === preg_match('/(linear|radial)-gradient\(/i', $value)) {
                continue;
            }

            if (self::BACKGROUND_ATTRIBUTE === $attribute && null !== $urlValidator && !$urlValidator->isValid($value)) {
                $errors[] = \sprintf('mj-style inline: URL "%s" in "%s" is not allowed and was not copied to the "%s" attribute', $value, $name, $attribute);
                continue;
            }

            $element->setAttribute($attribute, $value);
        }
    }

    /**
     * Replace var() calls with the custom property of the element or its closest edited ancestor.
     *
     * @param Edited $edited
     */
    private static function resolveVariables(string $value, \Dom\Element|\DOMElement $element, array $edited, InlineCssBudget $budget): string
    {
        if (1 !== preg_match(self::VARIABLE_CALL, $value)) {
            return $value;
        }

        // A NUL byte cannot occur in a parsed attribute value, so the placeholders cannot collide with it.
        $token = "\0";
        $placeholders = [];

        // Each pass replaces one call; the bound stops a custom property that refers to itself.
        for ($pass = 0; $pass < 1000 && 1 === preg_match(self::FUNCTION_CALL, $value, $match); ++$pass) {
            // Every pass copies the value, so its length measures both the time and the memory spent
            $budget->spendVariableBytes(\strlen($value));

            if ('var' === strtolower($match[1])) {
                $resolved = self::findVariable($match[2], $element, $edited, $budget) ?? ('' !== ($match[3] ?? '') ? $match[3] : null);

                if (null !== $resolved) {
                    $value = self::replaceFirst($match[0], $resolved, $value);
                    continue;
                }
            }

            $placeholder = $token.\count($placeholders).$token;
            $value = self::replaceFirst($match[0], $placeholder, $value);
            $placeholders[] = [$placeholder, $match[0]];
        }

        foreach (array_reverse($placeholders) as [$placeholder, $call]) {
            $value = self::replaceFirst($placeholder, $call, $value);
        }

        return $value;
    }

    /**
     * @param Edited $edited
     */
    private static function findVariable(string $name, \Dom\Element|\DOMElement $element, array $edited, InlineCssBudget $budget): ?string
    {
        for ($node = $element; $node instanceof \Dom\Element || $node instanceof \DOMElement; $node = $node->parentNode) {
            // Walking up a deeply nested document costs time as well
            $budget->spendVariableBytes(1);
            $values = $edited[spl_object_id($node)]['properties'][$name] ?? null;

            if (null !== $values) {
                return self::winner($values)['value'];
            }
        }

        return null;
    }

    /**
     * Juice's specificity (ids; classes and attributes; tags and pseudo-classes) and whether Juice skips the rule.
     *
     * @return array{specificity: array{int, int, int}, skipped: bool}
     *
     * @throws \InvalidArgumentException when :not() is nested too deeply
     */
    private static function analyzeSelector(string $selector, int $notDepth = 0): array
    {
        if ($notDepth > self::MAX_NOT_DEPTH) {
            throw new \InvalidArgumentException(\sprintf(':not() is nested more than %d levels deep', self::MAX_NOT_DEPTH));
        }

        $ids = $classes = $tags = 0;
        $skipped = false;
        $length = \strlen($selector);
        $i = 0;

        while ($i < $length) {
            $char = $selector[$i];

            if ('#' === $char) {
                ++$ids;
                $i = self::skipIdentifier($selector, $i + 1);
            } elseif ('.' === $char) {
                ++$classes;
                $i = self::skipIdentifier($selector, $i + 1);
            } elseif ('[' === $char) {
                ++$classes;
                $i = self::skipBlock($selector, $i, '[', ']');
            } elseif (':' === $char) {
                $start = ':' === ($selector[$i + 1] ?? '') ? $i + 2 : $i + 1;
                $i = self::skipIdentifier($selector, $start);
                $name = strtolower(substr($selector, $start, $i - $start));
                $argument = null;

                if ('(' === ($selector[$i] ?? '')) {
                    $end = self::skipBlock($selector, $i, '(', ')');
                    $argument = substr($selector, $i + 1, max(0, $end - $i - 2));
                    $i = $end;
                }

                $skipped = $skipped || \in_array($name, self::IGNORED_PSEUDOS, true) || \in_array($name, self::PSEUDO_ELEMENTS, true);

                if ('not' === $name && null !== $argument) {
                    $negated = self::analyzeSelector(self::splitTopLevel($argument, ',')[0], $notDepth + 1);
                    $ids += $negated['specificity'][0];
                    $classes += $negated['specificity'][1];
                    $tags += $negated['specificity'][2];
                    $skipped = $skipped || $negated['skipped'];
                } else {
                    ++$tags;
                }
            } elseif (ctype_alpha($char) || '_' === $char || '-' === $char || '\\' === $char || \ord($char) >= 0x80) {
                ++$tags;
                $i = self::skipIdentifier($selector, $i);
            } else {
                // A combinator, whitespace, "*" or a namespace separator
                ++$i;
            }
        }

        return ['specificity' => [$ids, $classes, $tags], 'skipped' => $skipped];
    }

    /**
     * Parse CSS into plain rules, one per selector, each declaration numbered in source order.
     * At-rules are left out: Juice inlines plain rules only.
     *
     * @return list<Rule>
     */
    private static function parseRules(string $css, InlineCssBudget $budget): array
    {
        $css = (string) preg_replace('/\/\*.*?\*\//s', '', $css);
        $length = \strlen($css);
        $rules = [];
        $position = 0;
        $i = 0;

        while ($i < $length) {
            $open = self::findTopLevel($css, $i, '{;}');

            if (null === $open) {
                break;
            }

            $prelude = trim(substr($css, $i, $open - $i));

            if ('{' !== $css[$open]) {
                $i = $open + 1;
                continue;
            }

            $end = self::skipBlock($css, $open, '{', '}');
            $body = substr($css, $open + 1, ('}' === $css[$end - 1] ? $end - 1 : $end) - $open - 1);
            $i = $end;

            if ('' === $prelude || str_starts_with($prelude, '@')) {
                continue;
            }

            $declarations = [];

            foreach (self::parseDeclarationList($body, $budget) as $declaration) {
                $declarations[] = $declaration + ['position' => $position++];
            }

            if ([] === $declarations) {
                continue;
            }

            foreach (self::splitTopLevel($prelude, ',') as $selector) {
                $selector = trim($selector);

                if ('' !== $selector) {
                    $rules[] = ['selector' => $selector, 'declarations' => $declarations];
                }
            }
        }

        return $rules;
    }

    /**
     * @return list<Declaration>
     */
    private static function parseDeclarationList(string $text, ?InlineCssBudget $budget = null): array
    {
        $declarations = [];

        foreach (self::splitTopLevel($text, ';') as $part) {
            $colon = strpos($part, ':');

            if (false === $colon) {
                continue;
            }

            $name = trim(substr($part, 0, $colon));
            $value = trim(substr($part, $colon + 1));

            if ('' === $name || '' === $value) {
                continue;
            }

            $budget?->spendDeclarations(1);

            $important = 1 === preg_match('/!important$/', $value);

            if ($important) {
                $value = (string) preg_replace('/\s*!important$/', '', $value);
            }

            $declarations[] = ['name' => $name, 'value' => $value, 'important' => $important];
        }

        return $declarations;
    }

    /**
     * Split on a separator outside quotes, parentheses and brackets.
     *
     * @return non-empty-list<string>
     */
    private static function splitTopLevel(string $text, string $separator): array
    {
        $parts = [];
        $length = \strlen($text);
        $depth = 0;
        $quote = null;
        $start = 0;

        for ($i = 0; $i < $length; ++$i) {
            $char = $text[$i];

            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ('"' === $char || "'" === $char) {
                $quote = $char;
            } elseif ('(' === $char || '[' === $char) {
                ++$depth;
            } elseif ((')' === $char || ']' === $char) && $depth > 0) {
                --$depth;
            } elseif ($char === $separator && 0 === $depth) {
                $parts[] = substr($text, $start, $i - $start);
                $start = $i + 1;
            }
        }

        $parts[] = substr($text, $start);

        return $parts;
    }

    /**
     * Position of the first of the given characters outside quotes, or null.
     */
    private static function findTopLevel(string $text, int $offset, string $characters): ?int
    {
        $length = \strlen($text);
        $quote = null;

        for ($i = $offset; $i < $length; ++$i) {
            $char = $text[$i];

            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ('"' === $char || "'" === $char) {
                $quote = $char;
            } elseif (str_contains($characters, $char)) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Position after the block that opens at $offset, nested blocks and quotes included; the text length when it is not closed.
     */
    private static function skipBlock(string $text, int $offset, string $open, string $close): int
    {
        $length = \strlen($text);
        $depth = 0;
        $quote = null;

        for ($i = $offset; $i < $length; ++$i) {
            $char = $text[$i];

            if (null !== $quote) {
                if ('\\' === $char) {
                    ++$i;
                } elseif ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ('"' === $char || "'" === $char) {
                $quote = $char;
            } elseif ($char === $open) {
                ++$depth;
            } elseif ($char === $close && 0 === --$depth) {
                return $i + 1;
            }
        }

        return $length;
    }

    private static function skipIdentifier(string $text, int $offset): int
    {
        $length = \strlen($text);
        $i = $offset;

        while ($i < $length) {
            $char = $text[$i];

            if ('\\' === $char) {
                $i += 2;
            } elseif (ctype_alnum($char) || '-' === $char || '_' === $char || \ord($char) >= 0x80) {
                ++$i;
            } else {
                break;
            }
        }

        return min($i, $length);
    }

    private static function replaceFirst(string $search, string $replace, string $subject): string
    {
        $position = strpos($subject, $search);

        return false === $position ? $subject : substr_replace($subject, $replace, $position, \strlen($search));
    }
}
