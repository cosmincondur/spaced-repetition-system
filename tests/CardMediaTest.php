<?php

declare(strict_types=1);

namespace App\Tests;

use App\Library\Markdown;
use PHPUnit\Framework\TestCase;

final class CardMediaTest extends TestCase
{
    public function testDiagramRendersSolidDottedAndDistinctArrowheads(): void
    {
        $markdown = new Markdown();
        $html = $markdown->render(<<<'MARKDOWN'
            ```diagram
            <script> ---> Target
            A --- B
            A ... B
            A --> B
            A -->> B
            A ..|> B
            ```
            MARKDOWN);
        self::assertStringContainsString('class="language-diagram"', $html);
        self::assertStringNotContainsString('<script>', $html);

        $html = $markdown->render(<<<'MARKDOWN'
            ```diagram
            A --- B
            <script> ... B
            A --> B
            A -->> B
            A ..|> B
            ```

            ```php
            echo 42;
            ```
            MARKDOWN);
        self::assertStringContainsString('class="card-diagram"', $html);
        self::assertStringContainsString('Solid line, connected to', $html);
        self::assertStringContainsString('Dotted line, connected to', $html);
        self::assertStringContainsString('Solid line, filled arrowhead, to', $html);
        self::assertStringContainsString('Solid line, open arrowhead, to', $html);
        self::assertStringContainsString('Dotted line, hollow arrowhead, to', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringNotContainsString('<script>', $html);
        self::assertStringContainsString('class="language-php"', $html);
    }
}
