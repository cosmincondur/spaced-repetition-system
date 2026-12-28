<?php

declare(strict_types=1);

namespace App\Tests;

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
}
