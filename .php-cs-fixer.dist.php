<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;

return (new Config())
    ->setRiskyAllowed(false)
    ->setUsingCache(false)
    ->setIndent('    ')
    ->setLineEnding("\n")
    ->setRules([
        '@PSR12' => true,
        'method_argument_space' => ['on_multiline' => 'ensure_fully_multiline'],
        'array_indentation' => true,
        'method_chaining_indentation' => true,
        'blank_line_before_statement' => ['statements' => ['return', 'throw', 'try', 'if', 'foreach']],
        'class_attributes_separation' => ['elements' => ['method' => 'one']],
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
    ])
    ->setFinder(
        Finder::create()
            ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/examples'])
            ->append([__FILE__]),
    );
