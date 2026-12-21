<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setUnsupportedPhpVersionAllowed(true)
    ->setRules(['@Symfony' => true, 'yoda_style' => false, 'phpdoc_to_comment' => false])
    ->setCacheFile(__DIR__.'/var/fixer-cache')
    ->setFinder(Finder::create()->in([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/migrations']));
