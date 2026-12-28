<?php

declare(strict_types=1);

namespace App\Library;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\MarkdownConverter;
use League\CommonMark\Parser\MarkdownParser;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

final class Markdown extends AbstractExtension
{
    public function getFilters(): array
    {
        return [new TwigFilter('markdown', $this->render(...), ['is_safe' => ['html']])];
    }

    public function render(string $source): string
    {
        return (string) (new MarkdownConverter($this->environment()))->convert($source);
    }

    /** @return array{string, string} */
    public function splitDiagram(string $source): array
    {
        $lastBlock = (new MarkdownParser($this->environment()))->parse($source)->lastChild();
        if (!$lastBlock instanceof FencedCode || ['diagram'] !== $lastBlock->getInfoWords()
            || null === (new DiagramRenderer())->renderSource($lastBlock->getLiteral())) {
            return [$source, ''];
        }

        $lines = preg_split('/\r\n|\n|\r/', $source);
        $text = implode("\n", array_slice($lines, 0, $lastBlock->getStartLine() - 1));

        return [rtrim($text, "\n"), trim($lastBlock->getLiteral())];
    }

    public function withDiagram(string $text, string $diagram): string
    {
        if ('' === $diagram) {
            return $text;
        }
        $diagram = str_replace(["\r\n", "\r"], "\n", $diagram);
        if (null === (new DiagramRenderer())->renderSource($diagram)) {
            throw new \DomainException(DiagramRenderer::INVALID_SOURCE);
        }

        $source = ('' === $text ? '' : $text."\n\n")."```diagram\n".$diagram."\n```";
        if ($diagram !== $this->splitDiagram($source)[1]) {
            throw new \DomainException('Close the Markdown block before adding a diagram.');
        }

        return $source;
    }

    private function environment(): Environment
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 40,
            'max_delimiters_per_line' => 500,
        ]);

        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addRenderer(FencedCode::class, new DiagramRenderer(), 10);

        return $environment;
    }
}
