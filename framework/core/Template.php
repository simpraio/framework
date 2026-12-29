<?php

declare(strict_types=1);

namespace core;

use core\template\Block;
use core\tools\Format;

final class Template
{
    public function __construct(private string $content = '')
    {
    }

    /** @param array<string, string> $tokens */
    public function tokens(array $tokens): Template
    {
        if ($tokens === []) {
            return $this;
        }
        $pairs = [];
        foreach ($tokens as $key => $value) {
            // Escapes template markers as well as HTML, so a value cannot form a block or a token.
            $pairs['{' . $key . '}'] = Format::escape($value, trim: false);
        }
        // One pass however many tokens, where str_replace() scans the page once per token; a filled value
        // is never searched again, so it cannot complete a marker with the braces around it either.
        $this->content = strtr($this->content, $pairs);
        return $this;
    }

    /** @param array<array-key, string> $tokens */
    public function rawTokens(array $tokens): Template
    {
        if ($tokens === []) {
            return $this;
        }
        $pairs = [];
        foreach ($tokens as $key => $value) {
            $pairs['{' . $key . '}'] = $value;
        }
        // As tokens(): one pass, and a value is not searched for the call's other keys, so the result does
        // not depend on key order. A marker a value carries is still filled by a later call.
        $this->content = strtr($this->content, $pairs);
        return $this;
    }

    /**
     * @param array<string, bool|string> $blocks true, 'show' or 'true' shows; false, 'hide', 'false' or '' hides
     * @throws \InvalidArgumentException for any other value: read as false, a database '1' would hide the block unnoticed
     */
    public function blocks(array $blocks): Template
    {
        /** @var mixed $visible */
        foreach ($blocks as $name => $visible) {
            $this->content = Block::apply($this->content, strval($name), Block::visible(strval($name), $visible));
        }
        return $this;
    }

    /**
     * Parallel token and block arrays use the same row index.
     *
     * @param list<array<string, string>> $rows
     * @param list<array<string, string>> $rawRows
     * @param list<array<string, bool|string>> $blockRows
     */
    public function renderRows(array $rows, array $rawRows = [], array $blockRows = []): string
    {
        if (!$rows) {
            return '';
        }

        $source = $this->content;
        $result = '';

        foreach ($rows as $key => $tokens) {
            $tpl = new self($source);

            $tpl->tokens($tokens);
            if (is_array($rawRows[$key] ?? null)) {
                $tpl->rawTokens($rawRows[$key]);
            }
            if (is_array($blockRows[$key] ?? null)) {
                $tpl->blocks($blockRows[$key]);
            }

            $result .= $tpl->render();
        }

        return $result;
    }

    public function render(): string
    {
        return $this->content;
    }
}
