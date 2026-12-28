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

namespace PhpMjml\Renderer;

use PhpMjml\Component\AbstractComponent;
use PhpMjml\Component\AttributeType;
use PhpMjml\Component\BodyComponent;
use PhpMjml\Component\ComponentInterface;
use PhpMjml\Component\Registry;
use PhpMjml\Components\Body\Body;
use PhpMjml\Components\Body\Raw;
use PhpMjml\Components\Head\Attributes;
use PhpMjml\Components\Head\Head;
use PhpMjml\Helper\CssHelper;
use PhpMjml\Helper\CssInliner;
use PhpMjml\Helper\OutlookConditionalHelper;
use PhpMjml\Parser\MjmlParser;
use PhpMjml\Parser\Node;
use PhpMjml\Preset\CorePreset;
use PhpMjml\Security\InlineCssBudget;
use PhpMjml\Security\LimitExceededException;
use PhpMjml\Security\UrlValidator;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;

final class Mjml2Html
{
    /**
     * Attribute types declared by registered components, indexed by attribute name.
     *
     * @var array<string, list<string>>|null
     */
    private ?array $attributeTypesByName = null;

    public function __construct(
        private readonly Registry $registry,
        private readonly MjmlParser $parser,
    ) {
    }

    /**
     * Create a renderer wired with all core MJML components.
     *
     * This is the recommended way to obtain a renderer. Use the constructor
     * directly only when you need a custom registry or parser - and make sure
     * to pass the same registry to both.
     */
    public static function create(): self
    {
        $registry = new Registry();
        $registry->registerMany(CorePreset::getComponents());

        return new self($registry, new MjmlParser(registry: $registry));
    }

    /**
     * @throws \PhpMjml\Parser\ParserException When the MJML is not well-formed
     * @throws ValidationException             In ValidationLevel::Strict mode, when attributes are invalid
     * @throws LimitExceededException          When a limit configured in RenderOptions is exceeded
     * @throws InvalidOptionsException         When an enum attribute checked by a context resolver is invalid
     */
    public function render(string $mjml, ?RenderOptions $options = null): RenderResult
    {
        $options ??= new RenderOptions();

        if (null !== $options->maxInputLength && \strlen($mjml) > $options->maxInputLength) {
            throw LimitExceededException::create('input length (bytes)', \strlen($mjml), $options->maxInputLength);
        }

        $ast = $this->parser->parse($mjml, $options->keepComments);

        // Root <mjml> attributes; empty values fall back to defaults like in MJML
        $lang = $ast->attributes['lang'] ?? '';
        $dir = $ast->attributes['dir'] ?? '';

        $context = new RenderContext(
            registry: $this->registry,
            renderOptions: $options,
            options: [
                'lang' => '' !== $lang ? $lang : 'und',
                'dir' => '' !== $dir ? $dir : 'auto',
            ],
        );

        // Root <mjml owa="desktop"> makes Outlook Web App use the desktop layout
        $context->globalData->forceOwaDesktop = 'desktop' === ($ast->attributes['owa'] ?? 'mobile');

        // Validate attributes before rendering anything (strict mode throws here)
        $this->validate($ast, $context);

        // Process head components first
        $this->processHead($ast, $context);

        // Render body
        $bodyHtml = $this->processBody($ast, $context);

        // Apply custom HTML attributes from mj-html-attributes
        $bodyHtml = $this->applyHtmlAttributes($bodyHtml, $context);

        // MJML picks the fonts to import before inlining, so a font that inline CSS overrides is still imported
        $fonts = $this->buildFonts($bodyHtml, $context);

        // Inline CSS from mj-style inline="inline"
        $bodyHtml = $this->applyInlineStyles($bodyHtml, $context);

        // Merge adjacent MSO conditionals
        $bodyHtml = OutlookConditionalHelper::mergeConditionals($bodyHtml);

        // Build final HTML
        $html = $this->buildSkeleton($bodyHtml, $context, $fonts, $this->buildBeforeDoctype($ast));

        return new RenderResult(
            html: $html,
            errors: $context->getErrors(),
        );
    }

    private function processHead(Node $ast, RenderContext $context): void
    {
        $head = $ast->findChild(Head::getComponentName());
        if (null === $head) {
            return;
        }

        foreach ($head->children as $child) {
            $componentClass = $this->registry->get($child->tagName);
            if (null === $componentClass) {
                continue;
            }

            $component = new $componentClass(
                attributes: $child->attributes,
                children: [],
                content: $child->content,
                context: $context,
            );

            // Pass raw children to components that need them (e.g., mj-attributes)
            if (method_exists($component, 'setRawChildren')) {
                $component->setRawChildren($child->children);
            }

            if (method_exists($component, 'handle')) {
                $component->handle($context);
            } elseif ($component instanceof Raw) {
                // mj-raw in mj-head is output at the end of <head>
                $context->globalData->headRaw[] = $component->render();
            }
        }
    }

    private function processBody(Node $ast, RenderContext $context): string
    {
        $body = $ast->findChild(Body::getComponentName());
        if (null === $body) {
            return '';
        }

        $componentClass = $this->registry->get($body->tagName);
        if (null === $componentClass) {
            return '';
        }

        // Create the body component
        $bodyComponent = new $componentClass(
            attributes: $body->attributes,
            children: [],
            content: $body->content,
            context: $context,
        );

        // Get the child context from body component (sets containerWidth)
        $childContext = $this->getChildContext($bodyComponent, $context);

        // Build children with the proper context
        $children = $this->buildChildrenWithContext($body->children, $childContext, $context);

        // Recreate body component with built children
        $bodyComponent = new $componentClass(
            attributes: $body->attributes,
            children: $children,
            content: $body->content,
            context: $context,
        );

        return $bodyComponent->render();
    }

    /**
     * Apply custom HTML attributes from mj-html-attributes.
     *
     * Uses CSS selectors to find elements and add custom attributes.
     */
    private function applyHtmlAttributes(string $html, RenderContext $context): string
    {
        $htmlAttributes = $context->globalData->htmlAttributes;

        if ([] === $htmlAttributes) {
            return $html;
        }

        // Use Symfony DomCrawler with XML mode to preserve structure
        // Wrap in a root element to ensure valid XML parsing
        $wrappedHtml = '<mjml-root xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office">'.$html.'</mjml-root>';

        $crawler = new Crawler($wrappedHtml);

        foreach ($htmlAttributes as $selector => $attributes) {
            try {
                $crawler->filter($selector)->each(static function (Crawler $node) use ($attributes): void {
                    $domNode = $node->getNode(0);
                    if ($domNode instanceof \DOMElement) {
                        foreach ($attributes as $attrName => $attrValue) {
                            $domNode->setAttribute($attrName, $attrValue ?? '');
                        }
                    }
                });
            } catch (\InvalidArgumentException|\Symfony\Component\CssSelector\Exception\SyntaxErrorException $e) {
                $context->globalData->addError(\sprintf(
                    'mj-html-attributes: Invalid CSS selector "%s" - %s',
                    $selector,
                    $e->getMessage()
                ));
                continue;
            }
        }

        // Extract content from the wrapper
        $result = $crawler->filter('mjml-root')->html();

        return $result;
    }

    /**
     * Inline CSS rules from mj-style inline="inline" into matching elements.
     */
    private function applyInlineStyles(string $html, RenderContext $context): string
    {
        $inlineStyles = $context->globalData->inlineStyles;

        if ([] === $inlineStyles) {
            return $html;
        }

        $errors = [];
        $html = CssInliner::inline(
            $html,
            $inlineStyles,
            $errors,
            $context->renderOptions->maxInlineCssRules,
            ['lang' => $context->getLang(), 'dir' => $context->getDir()],
            $context->globalData->bodyAttributes,
            new InlineCssBudget($context->renderOptions->maxInlineCssDeclarations, $context->renderOptions->maxInlineCssVariableBytes),
            $context->renderOptions->urlValidator,
        );

        foreach ($errors as $error) {
            $context->globalData->addError($error);
        }

        return $html;
    }

    /**
     * Build children with proper context propagation.
     *
     * @param Node[]        $nodes              Child nodes to build
     * @param RenderContext $parentChildContext The child context from parent component
     * @param RenderContext $rootContext        The root context (for media query registration)
     *
     * @return list<ComponentInterface>
     */
    private function buildChildrenWithContext(array $nodes, RenderContext $parentChildContext, RenderContext $rootContext): array
    {
        $children = [];

        // Count non-raw siblings for column width calculation
        $nonRawSiblings = 0;
        foreach ($nodes as $node) {
            $componentClass = $this->registry->get($node->tagName);
            if (null !== $componentClass && is_subclass_of($componentClass, BodyComponent::class) && !$componentClass::isRawElement()) {
                ++$nonRawSiblings;
            }
        }

        $index = 0;
        foreach ($nodes as $node) {
            $componentClass = $this->registry->get($node->tagName);
            if (null === $componentClass) {
                continue;
            }

            $props = [
                'first' => 0 === $index,
                'index' => $index,
                'last' => $index + 1 === \count($nodes),
                'sibling' => \count($nodes),
                'nonRawSiblings' => $nonRawSiblings,
            ];

            // Create temporary component to get its child context
            $tempComponent = new $componentClass(
                attributes: $node->attributes,
                children: [],
                content: $node->content,
                context: $parentChildContext,
                props: $props,
            );

            // Get child context for this component's children
            $childContext = $this->getChildContext($tempComponent, $parentChildContext);

            // Build grandchildren with the child context
            $grandchildren = $this->buildChildrenWithContext($node->children, $childContext, $rootContext);

            // Create the actual component with all children
            $component = new $componentClass(
                attributes: $node->attributes,
                children: $grandchildren,
                content: $node->content,
                context: $parentChildContext,
                props: $props,
            );

            $children[] = $component;
            ++$index;
        }

        return $children;
    }

    /**
     * Validate attributes of the whole document, in document order.
     *
     * Soft mode reports violations as errors, strict mode throws, skip mode does nothing.
     */
    private function validate(Node $ast, RenderContext $context): void
    {
        $options = $context->renderOptions;
        if (ValidationLevel::Skip === $options->validationLevel) {
            return;
        }

        // In soft mode disallowed URLs are removed (and reported) while resolving attributes;
        // in strict mode they make the whole template invalid
        $urlValidator = ValidationLevel::Strict === $options->validationLevel ? $options->urlValidator : null;
        $errors = [];

        $head = $ast->findChild(Head::getComponentName());
        foreach ($head->children ?? [] as $child) {
            $componentClass = $this->registry->get($child->tagName);
            if (null === $componentClass) {
                continue;
            }

            $this->validateNode($componentClass, $child, $urlValidator, $errors);

            if (Attributes::getComponentName() === $child->tagName) {
                $this->validateHeadAttributes($child, $urlValidator, $errors);
            }
        }

        $body = $ast->findChild(Body::getComponentName());
        $bodyClass = null !== $body ? $this->registry->get($body->tagName) : null;
        if (null !== $body && null !== $bodyClass) {
            $this->validateNode($bodyClass, $body, $urlValidator, $errors);
            $this->validateBodyNodes($body->children, $urlValidator, $errors);
        }

        if ([] === $errors) {
            return;
        }

        if (ValidationLevel::Strict === $options->validationLevel) {
            throw new ValidationException($errors);
        }

        foreach ($errors as $error) {
            $context->globalData->addError($error);
        }
    }

    /**
     * Validate body nodes recursively, skipping unknown elements like the renderer does.
     *
     * @param Node[]       $nodes
     * @param list<string> $errors
     */
    private function validateBodyNodes(array $nodes, ?UrlValidator $urlValidator, array &$errors): void
    {
        foreach ($nodes as $node) {
            $componentClass = $this->registry->get($node->tagName);
            if (null === $componentClass) {
                continue;
            }

            $this->validateNode($componentClass, $node, $urlValidator, $errors);
            $this->validateBodyNodes($node->children, $urlValidator, $errors);
        }
    }

    /**
     * Report invalid attributes on an MJML element.
     *
     * @param class-string<ComponentInterface> $componentClass
     * @param list<string>                     $errors
     */
    private function validateNode(string $componentClass, Node $node, ?UrlValidator $urlValidator, array &$errors): void
    {
        if (!is_subclass_of($componentClass, AbstractComponent::class)) {
            return;
        }

        $error = $componentClass::validateAttributes($node->attributes);
        if (null !== $error) {
            $errors[] = $error;
        }

        $urlError = null !== $urlValidator ? $componentClass::findUrlViolation($node->attributes, $urlValidator) : null;
        if (null !== $urlError) {
            $errors[] = $urlError;
        }
    }

    /**
     * Validate the defaults declared in mj-attributes.
     *
     * Their values reach the same output as element attributes, so they are type-checked too.
     * Unknown names are not reported (matching the JS validator).
     *
     * @param list<string> $errors
     */
    private function validateHeadAttributes(Node $attributesNode, ?UrlValidator $urlValidator, array &$errors): void
    {
        foreach ($attributesNode->children as $child) {
            if (Attributes::TAG_NAME_ALL === $child->tagName) {
                $this->validateSharedAttributes($child->tagName, $child->attributes, $urlValidator, $errors);
            } elseif (Attributes::TAG_NAME_CLASS === $child->tagName) {
                $classAttributes = array_diff_key($child->attributes, [Attributes::ATTRIBUTE_NAME => true]);
                $this->validateSharedAttributes($child->tagName, $classAttributes, $urlValidator, $errors);

                foreach ($child->children as $componentDefaults) {
                    $this->validateComponentDefaults($componentDefaults, $urlValidator, $errors);
                }
            } else {
                $this->validateComponentDefaults($child, $urlValidator, $errors);
            }
        }
    }

    /**
     * Validate defaults declared for one component, e.g. <mj-text color="..."> inside mj-attributes.
     *
     * @param list<string> $errors
     */
    private function validateComponentDefaults(Node $node, ?UrlValidator $urlValidator, array &$errors): void
    {
        $componentClass = $this->registry->get($node->tagName);
        if (null === $componentClass || !is_subclass_of($componentClass, AbstractComponent::class)) {
            return;
        }

        $error = $componentClass::validateAttributeTypes($node->attributes);
        if (null !== $error) {
            $errors[] = $error;
        }

        $urlError = null !== $urlValidator ? $componentClass::findUrlViolation($node->attributes, $urlValidator) : null;
        if (null !== $urlError) {
            $errors[] = $urlError;
        }
    }

    /**
     * Validate attributes that apply to any component (mj-all, mj-class).
     *
     * A value is valid when at least one component declaring that attribute accepts it.
     *
     * @param array<string, string> $attributes
     * @param list<string>          $errors
     */
    private function validateSharedAttributes(string $tagName, array $attributes, ?UrlValidator $urlValidator, array &$errors): void
    {
        $typesByName = $this->getAttributeTypesByName();

        foreach ($attributes as $name => $value) {
            if (null !== $urlValidator && !AbstractComponent::isUrlAttributeValueAllowed($name, $value, $urlValidator)) {
                $errors[] = \sprintf('%s: The option "%s" with value "%s" uses a URL scheme that is not allowed.', $tagName, $name, $value);
                continue;
            }

            $types = $typesByName[$name] ?? [];
            if ([] === $types) {
                continue;
            }

            foreach ($types as $type) {
                if (AttributeType::isValid($type, $value)) {
                    continue 2;
                }
            }

            $errors[] = \sprintf('%s: The option "%s" with value "%s" is invalid for type "%s".', $tagName, $name, $value, implode('" or "', $types));
        }
    }

    /**
     * Map every attribute name to the distinct types registered components declare for it.
     *
     * @return array<string, list<string>>
     */
    private function getAttributeTypesByName(): array
    {
        if (null !== $this->attributeTypesByName) {
            return $this->attributeTypesByName;
        }

        $typesByName = [];
        foreach ($this->registry->all() as $componentClass) {
            if (!is_subclass_of($componentClass, AbstractComponent::class)) {
                continue;
            }

            foreach ($componentClass::getAllowedAttributes() as $name => $type) {
                $typesByName[$name][$type] = $type;
            }
        }

        return $this->attributeTypesByName = array_map(array_values(...), $typesByName);
    }

    /**
     * Get child context from a component.
     */
    private function getChildContext(object $component, RenderContext $baseContext): RenderContext
    {
        if (!$component instanceof BodyComponent) {
            return $baseContext;
        }

        $childContextArray = $component->getChildContext();

        // Handle containerWidth specially - parse it if it's a string with unit
        if (isset($childContextArray['containerWidth'])) {
            $width = $childContextArray['containerWidth'];
            if (\is_string($width)) {
                $childContextArray['containerWidth'] = (int) $width;
            }
        }

        return RenderContext::fromArray($childContextArray, $baseContext);
    }

    /**
     * Collect mj-raw elements placed directly under <mjml> with position="file-start".
     */
    private function buildBeforeDoctype(Node $ast): string
    {
        $contents = [];

        foreach ($ast->children as $child) {
            if (Raw::getComponentName() === $child->tagName && 'file-start' === ($child->attributes['position'] ?? null)) {
                $contents[] = $child->content;
            }
        }

        return [] !== $contents ? implode("\n", $contents)."\n" : '';
    }

    private function buildSkeleton(string $bodyHtml, RenderContext $context, string $fonts, string $beforeDoctype = ''): string
    {
        $title = htmlspecialchars($context->getTitle(), \ENT_QUOTES, 'UTF-8');
        $preview = '' !== $context->getPreview() ? $this->buildPreview($context->getPreview()) : '';
        $styles = $this->buildStyles();
        $mediaQueries = $this->buildMediaQueries($context);
        $componentHeadStyles = $this->buildComponentHeadStyles($context);
        $styleTags = $this->buildStyleTags($context);
        $bodyAttributes = $this->buildBodyAttributes($context);

        // Build html tag attributes - lang and dir always included with defaults
        $lang = htmlspecialchars($context->getLang(), \ENT_QUOTES, 'UTF-8');
        $dir = htmlspecialchars($context->getDir(), \ENT_QUOTES, 'UTF-8');
        $htmlAttrs = \sprintf(
            'lang="%s" dir="%s" xmlns="http://www.w3.org/1999/xhtml" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"',
            $lang,
            $dir
        );

        $headRaw = [] !== $context->globalData->headRaw ? "\n".implode("\n", $context->globalData->headRaw)."\n" : '';

        return <<<HTML
{$beforeDoctype}<!doctype html>
<html {$htmlAttrs}>
<head>
<title>{$title}</title>
<!--[if !mso]><!-->
<meta http-equiv="X-UA-Compatible" content="IE=edge">
<!--<![endif]-->
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{$styles}{$fonts}{$mediaQueries}{$componentHeadStyles}{$styleTags}{$headRaw}</head>
<body{$bodyAttributes}>
{$preview}{$bodyHtml}
</body>
</html>
HTML;
    }

    private function buildBodyAttributes(RenderContext $context): string
    {
        $attributes = '';
        foreach ($context->globalData->bodyAttributes as $name => $value) {
            $attributes .= \sprintf(' %s="%s"', $name, htmlspecialchars($value, \ENT_QUOTES, 'UTF-8'));
        }

        $styles = ['word-spacing:normal'];
        $backgroundColor = $context->getBackgroundColor();

        if (null !== $backgroundColor && '' !== $backgroundColor) {
            $styles[] = "background-color:{$backgroundColor}";
        }

        return $attributes.' style="'.htmlspecialchars(implode(';', $styles).';', \ENT_COMPAT, 'UTF-8').'"';
    }

    private function buildPreview(string $preview): string
    {
        $escaped = htmlspecialchars($preview, \ENT_QUOTES, 'UTF-8');

        return '<div style="display:none;font-size:1px;color:#ffffff;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;">'.$escaped.'</div>';
    }

    /**
     * Build font tags by detecting which fonts are used in the content or in the inline CSS.
     *
     * @param string $content The rendered body HTML content, before CSS inlining
     */
    private function buildFonts(string $content, RenderContext $context): string
    {
        // Merge fonts from options and context (mj-font sets context->fonts)
        $fonts = array_merge($context->renderOptions->fonts, $context->getFonts());

        if ([] === $fonts) {
            return '';
        }

        $toImport = [];

        // Decode HTML entities so &#039; (single quotes) don't break font-family matching
        $decodedContent = html_entity_decode($content, \ENT_QUOTES, 'UTF-8');

        foreach ($fonts as $fontName => $fontUrl) {
            // Check if font is used in font-family declarations
            $pattern = '/font-family:[^;}]*'.preg_quote($fontName, '/').'/i';
            if (preg_match($pattern, $decodedContent) || $this->inlineStylesMatch($pattern, $context)) {
                $toImport[] = $fontUrl;
            }
        }

        if ([] === $toImport) {
            return '';
        }

        $links = '';
        $imports = '';
        foreach ($toImport as $url) {
            $escapedUrl = htmlspecialchars($url, \ENT_QUOTES, 'UTF-8');
            $links .= \sprintf('<link href="%s" rel="stylesheet" type="text/css">', $escapedUrl);
            $imports .= \sprintf('@import url(%s);', CssHelper::escapeUrl($url));
        }

        return <<<HTML
<!--[if !mso]><!-->
{$links}
<style type="text/css">
{$imports}
</style>
<!--<![endif]-->
HTML;
    }

    private function inlineStylesMatch(string $pattern, RenderContext $context): bool
    {
        foreach ($context->globalData->inlineStyles as $css) {
            if (1 === preg_match($pattern, $css)) {
                return true;
            }
        }

        return false;
    }

    private function buildStyles(): string
    {
        return <<<CSS
<style type="text/css">
#outlook a { padding:0; }
body { margin:0;padding:0;-webkit-text-size-adjust:100%;-ms-text-size-adjust:100%; }
table, td { border-collapse:collapse;mso-table-lspace:0pt;mso-table-rspace:0pt; }
img { border:0;height:auto;line-height:100%; outline:none;text-decoration:none;-ms-interpolation-mode:bicubic; }
p { display:block;margin:13px 0; }
</style>
<!--[if mso]>
<noscript>
<xml>
<o:OfficeDocumentSettings>
<o:AllowPNG/>
<o:PixelsPerInch>96</o:PixelsPerInch>
</o:OfficeDocumentSettings>
</xml>
</noscript>
<![endif]-->
<!--[if lte mso 11]>
<style type="text/css">
.mj-outlook-group-fix { width:100% !important; }
</style>
<![endif]-->
CSS;
    }

    private function buildComponentHeadStyles(RenderContext $context): string
    {
        // Component head styles (per instance) first, then keyed head styles
        // (deduplicated per component) - matches the JS skeleton order
        $componentStyles = $context->getComponentHeadStyles();
        $keyedStyles = array_values($context->globalData->headStyle);
        $styles = array_merge($componentStyles, $keyedStyles);

        if ([] === $styles) {
            return '';
        }

        $content = implode("\n", $styles);

        return "<style type=\"text/css\">\n{$content}\n</style>";
    }

    /**
     * Build the style tag holding CSS collected from mj-style tags.
     */
    private function buildStyleTags(RenderContext $context): string
    {
        $styles = $context->getStyles();

        if ([] === $styles) {
            return '';
        }

        $content = implode("\n", $styles);

        return "<style type=\"text/css\">\n{$content}\n</style>";
    }

    private function buildMediaQueries(RenderContext $context): string
    {
        $mediaQueries = $context->getMediaQueries();

        if ([] === $mediaQueries) {
            return '';
        }

        $breakpoint = $context->getBreakpoint();
        $queries = [];
        $thunderbirdQueries = [];
        $owaQueries = [];

        foreach ($mediaQueries as $className => $cssValue) {
            $queries[] = ".{$className} {$cssValue}";
            $thunderbirdQueries[] = ".moz-text-html .{$className} {$cssValue}";
            $owaQueries[] = "[owa] .{$className} {$cssValue}";
        }

        $baseQueries = implode("\n", $queries);
        $mozQueries = implode("\n", $thunderbirdQueries);

        $owaStyle = '';
        if ($context->globalData->forceOwaDesktop) {
            $owaStyle = "\n<style type=\"text/css\">\n".implode("\n", $owaQueries)."\n</style>";
        }

        return <<<CSS

<style type="text/css">
@media only screen and (min-width:{$breakpoint}) {
{$baseQueries}
}
</style>
<style media="screen and (min-width:{$breakpoint})">
{$mozQueries}
</style>{$owaStyle}
CSS;
    }
}
