<?php

declare(strict_types=1);

use PhpCsFixer\Config;
use PhpCsFixer\Finder;
use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$config = (new Config())
    ->setFinder(
        Finder::create()
            ->in(__DIR__ . '/src')
            ->in(__DIR__ . '/tests')
            ->append(
                [
                    __FILE__,
                ],
            ),
    )
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setCacheFile(__DIR__ . '/runtime/' . basename(__FILE__) . '.cache')
    ->setUsingCache(true)
    ->setRiskyAllowed(true)
    ->setRules(
        [
            // ========== 1. Базовые наборы ==========
            '@PSR12' => true,
            // база, как в phpcs.xml.dist
            //'@PhpCsFixer' => true,
            // '@PhpCsFixer:risky' => true,
            '@PER-CS3x0' => true,
            '@PER-CS3x0:risky' => true,

            // ========== 2. Файл: declare ==========
            'declare_strict_types' => true,
            // [risky] Slevomat DeclareStrictTypes

            // ========== 3. Импорты (use) ==========
            'single_import_per_statement' => true,
            // отличается от @PSR12 (там group_to_single_imports=false)
            'no_unused_imports' => true,
            // Slevomat UnusedUses (учитывает phpdoc)
            'ordered_imports' => [
                'sort_algorithm' => 'alpha',                   // в @PSR12 стоит none
                'imports_order' => ['class', 'function', 'const'],
            ],
            'global_namespace_import' => [
                'import_classes' => true,                      // \Closure, \Override -> use ...
                'import_functions' => true,                    // \count() -> use function count;
                'import_constants' => true,                    // \PHP_EOL -> use const PHP_EOL;
            ],

            // ========== 4. Классы: структура и видимость ==========
            'final_class' => true,
            'single_line_empty_body' => false,
            // [risky] Slevomat RequireAbstractOrFinal
            'final_public_method_for_abstract_class' => true,
            // [risky]
            'visibility_required' => [                         // Slevomat ClassConstantVisibility
                'elements' => ['property', 'method', 'const'],
            ],
            'class_definition' => [
                'inline_constructor_arguments' => false,       // как в @PSR12
                'space_before_parenthesis' => true,            // как в @PSR12
                'multi_line_extends_each_single_line' => true, // EXTENDS_LIST_WRAP
            ],
            'class_attributes_separation' => [
                'elements' => [
                    'case' => 'only_if_meta',
                    'const' => 'only_if_meta',
                    'method' => 'one',
                    'property' => 'one',
                    'trait_import' => 'only_if_meta',
                ],
            ],

            // ========== 5. Синтаксис и современный PHP ==========
            'array_syntax' => ['syntax' => 'short'],
            'list_syntax' => ['syntax' => 'short'],
            // Slevomat ShortList
            'no_empty_statement' => true,
            // Slevomat UselessSemicolon
            'lowercase_keywords' => true,
            'constant_case' => ['case' => 'lower'],
            // true/false/null в нижнем регистре
            'elseif' => true,
            // ELSE_IF_STYLE = COMBINE
            'control_structure_braces' => true,
            // *_BRACE_FORCE = always
            'yoda_style' => [
                'equal' => false,
                'identical' => false,
                'less_and_greater' => false,
            ],
            'get_class_to_class_keyword' => true,
            // [risky] Slevomat ModernClassNameReference, PHP 8.0+
            'date_time_immutable' => true,
            // [risky]
            'static_lambda' => true,
            // [risky]
            'nullable_type_declaration_for_default_null_value' => true,
            // PHP 8.4: Foo $x = null -> ?Foo $x = null

            // ========== 6. Пробелы, переносы, пустые строки ==========
            'cast_spaces' => ['space' => 'none'],
            'concat_space' => ['spacing' => 'one'],
            // CONCAT_SPACES = true
            'binary_operator_spaces' => ['default' => 'single_space'],
            // в @PSR12 at_least_single_space
            'array_indentation' => true,
            'trim_array_spaces' => true,
            'trailing_comma_in_multiline' => [
                'after_heredoc' => true,
                'elements' => ['arguments', 'array_destructuring', 'arrays', 'match', 'parameters'],
            ],
            'blank_line_before_statement' => [
                'statements' => ['continue', 'declare', 'default', 'return', 'throw', 'try', 'while'],
            ],
            'no_extra_blank_lines' => [
                'tokens' => [
                    'curly_brace_block',
                    'extra',
                    'parenthesis_brace_block',
                    'square_brace_block',
                    'throw',
                    'use',
                ],
            ],

            // ========== 7. PHPDoc (отключено) ==========
            'phpdoc_add_missing_param_annotation' => false,
            'phpdoc_align' => false,
            'phpdoc_separation' => false,
            'phpdoc_to_comment' => false,
            'phpdoc_types_order' => false,

            // ========== 8. Прочее (отключено) ==========
            'return_assignment' => false,
        ],
    );

return $config;
