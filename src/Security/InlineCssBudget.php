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

namespace PhpMjml\Security;

use PhpMjml\Renderer\RenderOptions;

/**
 * Counts the work of inlining CSS into one document and stops it at the configured limits.
 *
 * @internal
 */
final class InlineCssBudget
{
    private int $declarations = 0;

    private int $variableBytes = 0;

    /**
     * @param int|null $maxDeclarations  See RenderOptions::$maxInlineCssDeclarations
     * @param int|null $maxVariableBytes See RenderOptions::$maxInlineCssVariableBytes
     */
    public function __construct(
        private readonly ?int $maxDeclarations = RenderOptions::DEFAULT_MAX_INLINE_CSS_DECLARATIONS,
        private readonly ?int $maxVariableBytes = RenderOptions::DEFAULT_MAX_INLINE_CSS_VARIABLE_BYTES,
    ) {
    }

    /**
     * @throws LimitExceededException
     */
    public function spendDeclarations(int $count): void
    {
        $this->declarations += $count;

        if (null !== $this->maxDeclarations && $this->declarations > $this->maxDeclarations) {
            throw LimitExceededException::create('inline CSS declaration count', $this->declarations, $this->maxDeclarations);
        }
    }

    /**
     * @throws LimitExceededException
     */
    public function spendVariableBytes(int $bytes): void
    {
        $this->variableBytes += $bytes;

        if (null !== $this->maxVariableBytes && $this->variableBytes > $this->maxVariableBytes) {
            throw LimitExceededException::create('inline CSS var() expansion (bytes)', $this->variableBytes, $this->maxVariableBytes);
        }
    }
}
