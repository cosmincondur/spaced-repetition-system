<?php

declare(strict_types=1);

namespace App\Library;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Block\FencedCode;
use League\CommonMark\MarkdownConverter;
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
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 40,
            'max_delimiters_per_line' => 500,
        ]);

        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addRenderer(FencedCode::class, new DiagramRenderer(), 10);

        return (string) (new MarkdownConverter($environment))->convert($source);
    }
}
