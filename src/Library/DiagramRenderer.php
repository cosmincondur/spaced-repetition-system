<?php

declare(strict_types=1);

namespace App\Library;

use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

final class DiagramRenderer implements NodeRendererInterface
{
    public const INVALID_SOURCE = 'Enter up to 20 connections, using a supported connector and labels of up to 80 characters.';

    private const RELATION = '/^(.+?)\s+(---|\.\.\.|-->>|--\|>|-->|\.\.>>|\.\.\|>|\.\.>)\s+(.+)$/u';

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): ?string
    {
        FencedCode::assertInstanceOf($node);
        if ('diagram' !== ($node->getInfoWords()[0] ?? null)) {
            return null;
        }
        return $this->renderSource($node->getLiteral());
    }

    public function renderSource(string $source): ?string
    {
        $lines = preg_split('/\R/u', trim($source), 21, PREG_SPLIT_NO_EMPTY);
        if (!$lines || count($lines) > 20) {
            return null;
        }
        $rows = [];
        foreach ($lines as $line) {
            if (!preg_match(self::RELATION, trim($line), $parts)
                || mb_strlen($parts[1]) > 80 || mb_strlen($parts[3]) > 80) {
                return null;
            }
            [, $from, $connector, $to] = $parts;
            $rows[] = '<li><span class="diagram-node">'.self::escape($from).'</span>'
                .self::connector($connector)
                .'<span class="diagram-node">'.self::escape($to).'</span></li>';
        }

        return '<figure class="diagram-figure"><figcaption>Diagram</figcaption>'
            .'<ul class="card-diagram" aria-label="Diagram connections" role="list">'.implode('', $rows).'</ul></figure>';
    }

    private static function connector(string $connector): string
    {
        $dotted = str_starts_with($connector, '..');
        $head = match (true) {
            str_ends_with($connector, '>>') => 'open',
            str_ends_with($connector, '|>') => 'hollow',
            str_ends_with($connector, '>') => 'filled',
            default => '',
        };
        $lineType = $dotted ? 'Dotted' : 'Solid';
        $description = $head ? $lineType.' line, '.$head.' arrowhead, to' : $lineType.' line, connected to';
        $tip = match ($head) {
            'open' => '<path d="M47 6 L57 13 L47 20" fill="none" stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"/>',
            'hollow' => '<path d="M45 6 L57 13 L45 20 Z" fill="none" stroke="currentColor" stroke-linejoin="round"/>',
            'filled' => '<path d="M45 6 L57 13 L45 20 Z" fill="currentColor"/>',
            default => '',
        };
        $end = in_array($head, ['filled', 'hollow'], true) ? 45 : 57;
        $dash = $dotted ? ' stroke-dasharray="0 5"' : '';

        return '<svg viewBox="0 0 60 26" role="img" aria-label="'.$description.'" width="60" height="26" stroke-width="2">'
            .'<line x1="3" x2="'.$end.'" y1="13" y2="13" stroke="currentColor" stroke-linecap="round"'.$dash.'/>'
            .$tip.'</svg>';
    }

    private static function escape(string $label): string
    {
        return htmlspecialchars($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
