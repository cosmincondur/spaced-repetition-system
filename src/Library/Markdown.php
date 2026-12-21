<?php

declare(strict_types=1);

namespace App\Library;

use League\CommonMark\CommonMarkConverter;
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
        $converter = new CommonMarkConverter([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level' => 40,
            'max_delimiters_per_line' => 500,
        ]);

        return (string) $converter->convert($source);
    }
}
