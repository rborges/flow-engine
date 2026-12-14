<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Analysis\ComplexityAnalyzer;
use FlowEngine\Domain\Flow\Flow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The classes split out of TypeScriptParser (#37) keep every method at cyclomatic complexity 15 or less,
 * measured the way the engine measures PHP.
 */
final class TypeScriptScannerClassesComplexityTest extends TestCase
{
    private const MAX_COMPLEXITY = 15;

    /** @return iterable<string, array{0: string}> */
    public static function classes(): iterable
    {
        foreach ([
            'TypeScriptLexicalScanner',
            'TypeScriptExpressionContext',
            'TypeScriptJsxTracker',
            'TypeScriptJsxEdgeMask',
            'TypeScriptNamespaceScope',
            'TypeScriptArrowDetector',
        ] as $class) {
            yield $class => [$class];
        }
    }

    #[DataProvider('classes')]
    public function test_no_method_exceeds_complexity_15(string $class): void
    {
        $file = dirname(__DIR__, 3) . '/src/Infrastructure/Analyzer/' . $class . '.php';
        self::assertFileExists($file);

        preg_match_all('/function\s+(\w+)\s*\(/', (string) file_get_contents($file), $methods);
        self::assertNotEmpty($methods[1]);

        $analyzer = new ComplexityAnalyzer(new Flow([], []));
        $over = [];
        foreach (array_unique($methods[1]) as $method) {
            $complexity = $analyzer->calculateMethodComplexity($file, $class, $method);
            if ($complexity > self::MAX_COMPLEXITY) {
                $over[] = $method . ' (' . $complexity . ')';
            }
        }

        self::assertSame([], $over);
    }
}
