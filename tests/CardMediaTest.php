<?php

declare(strict_types=1);

namespace App\Tests;

use App\Library\DiagramRenderer;
use App\Library\Markdown;
use PHPUnit\Framework\TestCase;

final class CardMediaTest extends TestCase
{
    public function testDiagramEditorOnlySeparatesTheTrailingStandaloneDiagram(): void
    {
        $markdown = new Markdown();
        $text = "First\n\n```diagram\nA --> B\n```\n\nLast\n\n```php\necho 42;\n```";
        $diagram = 'Request ..|> Controller';
        $source = $text."\n\n```diagram\n".$diagram."\n```";

        self::assertSame([$text, $diagram], $markdown->splitDiagram($source));
        self::assertSame($source, $markdown->withDiagram($text, $diagram));
        self::assertSame([$text, ''], $markdown->splitDiagram($text));
        self::assertSame("```diagram\nA --> B\nC --- D\n```", $markdown->withDiagram('', "A --> B\r\nC --- D"));

        $this->expectException(\DomainException::class);
        $markdown->withDiagram("````php\necho 42;", $diagram);
    }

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

    public function testDiagramLabelsAreBoundedInsideThePattern(): void
    {
        $renderer = new DiagramRenderer();
        $eighty = str_repeat('a', 80);
        self::assertNotNull($renderer->renderSource($eighty.' --> '.$eighty));
        self::assertNull($renderer->renderSource(str_repeat('a', 81).' --> B'));
        self::assertNull($renderer->renderSource('A --> '.str_repeat('b', 81)));
        self::assertNull($renderer->renderSource(str_repeat("A --> B\n", 3000)));
    }

    public function testDiagramSourceWithLongSpaceRunIsNotQuadratic(): void
    {
        // Regression: the unbounded pattern needed ~3.2s for this line (measured on
        // PHP 8.6) and ~52s at 200k spaces, on every render of the stored card.
        $renderer = new DiagramRenderer();
        $start = microtime(true);
        self::assertNull($renderer->renderSource('a'.str_repeat(' ', 50000).'b'));
        self::assertLessThan(1.5, microtime(true) - $start);
    }
}
