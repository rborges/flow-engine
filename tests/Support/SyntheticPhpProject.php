<?php

namespace Tests\Support;

/**
 * Gera um projeto PHP sintético e determinístico no formato de um monorepo Laravel em camadas
 * (Domain, Application, Infrastructure, Http): injeção por construtor, interfaces, cadeias longas,
 * ciclos, query builder fluente, SQL concatenado e arrays grandes. Usado pelo golden de #47 e
 * pelo benchmark de projetos grandes.
 */
final class SyntheticPhpProject
{
    private const LAYERS = ['Domain', 'Application', 'Infrastructure', 'Http'];

    /**
     * @param int $classes total de classes (dividido entre as camadas)
     * @return int arquivos escritos
     */
    public static function write(string $root, int $classes): int
    {
        $perLayer = max(1, intdiv($classes, count(self::LAYERS)));
        $written = 0;

        file_put_contents($root . '/flow-engine.json', json_encode([
            'version' => '1.0',
            'context' => ['type' => 'composer', 'autoload' => 'vendor/autoload.php'],
            'scan' => ['include' => ['src'], 'exclude' => ['vendor'], 'extensions' => ['php']],
            'architecture' => ['layers' => [
                'Domain' => ['App\\Domain\\'],
                'Application' => ['App\\Application\\'],
                'Infrastructure' => ['App\\Infrastructure\\'],
                'Http' => ['App\\Http\\'],
            ]],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        foreach (self::LAYERS as $layerIndex => $layer) {
            $dir = $root . '/src/' . $layer;
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }

            for ($i = 0; $i < $perLayer; $i++) {
                $module = 'M' . ($i % 40);
                $moduleDir = $dir . '/' . $module;
                if (!is_dir($moduleDir)) {
                    mkdir($moduleDir, 0777, true);
                }

                $code = self::classSource($layerIndex, $i, $perLayer);
                file_put_contents($moduleDir . '/' . self::className($layerIndex, $i) . '.php', $code);
                $written++;

                if ($layer === 'Domain' && $i % 5 === 0) {
                    file_put_contents($moduleDir . '/' . self::className($layerIndex, $i) . 'Contract.php', self::interfaceSource($i));
                    $written++;
                }
            }
        }

        return $written;
    }

    private static function className(int $layer, int $i): string
    {
        return ['Entity', 'Handler', 'Repository', 'Controller'][$layer] . $i;
    }

    private static function fqcn(int $layer, int $i): string
    {
        return 'App\\' . self::LAYERS[$layer] . '\\M' . ($i % 40) . '\\' . self::className($layer, $i);
    }

    private static function interfaceSource(int $i): string
    {
        $ns = 'App\\Domain\\M' . ($i % 40);

        return "<?php\n\nnamespace {$ns};\n\ninterface Entity{$i}Contract\n{\n    public function apply(array \$input): array;\n}\n";
    }

    /** Dependências da classe: a camada de baixo e vizinhas da mesma camada (cadeias e ciclos). */
    private static function dependencies(int $layer, int $i, int $perLayer): array
    {
        $deps = [];
        if ($layer > 0) {
            $deps[] = [$layer - 1, ($i * 7) % $perLayer];
            $deps[] = [$layer - 1, ($i * 13 + 3) % $perLayer];
        }
        // Cadeia longa na mesma camada; a cada 50 classes ela fecha um ciclo de volta.
        $deps[] = [$layer, $i % 50 === 49 ? $i - 49 : ($i + 1) % $perLayer];
        if ($i % 3 === 0) {
            $deps[] = [$layer, ($i * 31 + 11) % $perLayer];
        }

        $unique = [];
        foreach ($deps as $dep) {
            if ($dep !== [$layer, $i]) {
                $unique[$dep[0] . ':' . $dep[1]] = $dep;
            }
        }

        return array_values($unique);
    }

    private static function classSource(int $layer, int $i, int $perLayer): string
    {
        $ns = 'App\\' . self::LAYERS[$layer] . '\\M' . ($i % 40);
        $class = self::className($layer, $i);
        $deps = self::dependencies($layer, $i, $perLayer);

        $uses = [];
        $params = [];
        $calls = [];
        foreach ($deps as $n => $dep) {
            $uses[] = 'use ' . self::fqcn($dep[0], $dep[1]) . ' as Dep' . $n . ';';
            $params[] = "        private Dep{$n} \$dep{$n},";
            $calls[] = "        \$out = \$this->dep{$n}->" . self::entryMethod($dep[0]) . "(\$out);";
        }

        $implements = $layer === 0 && $i % 5 === 0 ? " implements {$class}Contract" : '';
        $entry = self::entryMethod($layer);
        $body = implode("\n", $calls);

        $extra = match ($layer) {
            0 => self::domainMethods($i),
            1 => self::applicationMethods($i),
            2 => self::infrastructureMethods($i),
            default => self::httpMethods($i),
        };

        $usesBlock = implode("\n", $uses);
        $paramsBlock = implode("\n", $params);

        return <<<PHP
<?php

namespace {$ns};

{$usesBlock}

final class {$class}{$implements}
{
    public function __construct(
{$paramsBlock}
    ) {
    }

    public function {$entry}(array \$out): array
    {
        if (\$out === []) {
            return \$this->guard(\$out);
        }
{$body}
        foreach (\$out as \$key => \$value) {
            if (\$value === null) {
                unset(\$out[\$key]);
            } elseif (is_array(\$value) && count(\$value) > 3) {
                \$out[\$key] = \$this->guard(\$value);
            }
        }

        return \$out;
    }

    private function guard(array \$out): array
    {
        return \$out + ['checked' => true];
    }
{$extra}
}

PHP;
    }

    private static function entryMethod(int $layer): string
    {
        return ['apply', 'handle', 'persist', 'index'][$layer];
    }

    private static function domainMethods(int $i): string
    {
        $methods = '';
        for ($m = 0; $m < 4; $m++) {
            $methods .= "\n    public function rule{$m}(int \$value): bool\n    {\n        return \$value > {$m} && \$this->guard(['v' => \$value]) !== [];\n    }\n";
        }

        return $methods;
    }

    private static function applicationMethods(int $i): string
    {
        return "\n    public function retry(array \$out): array\n    {\n        for (\$attempt = 0; \$attempt < 3; \$attempt++) {\n            try {\n                return \$this->handle(\$out);\n            } catch (\\RuntimeException \$e) {\n                \$out['attempt'] = \$attempt;\n            }\n        }\n\n        return \$out;\n    }\n";
    }

    /** Query builder fluente, SQL concatenado e mapa grande: formas típicas de repositório. */
    private static function infrastructureMethods(int $i): string
    {
        $chain = '';
        for ($w = 0; $w < 30; $w++) {
            $chain .= "\n            ->where('col{$w}', '=', \$criteria['col{$w}'] ?? null)";
        }

        $sql = '';
        for ($s = 0; $s < 40; $s++) {
            $sql .= "\n            . ' AND t.field{$s} = :p{$s}'";
        }

        $map = '';
        for ($k = 0; $k < 80; $k++) {
            $map .= "\n            'key{$k}' => \$row['col{$k}'] ?? null,";
        }

        $methods = "\n    public function search(object \$db, array \$criteria): array\n    {\n        return \$db->table('t{$i}'){$chain}\n            ->orderBy('id')\n            ->limit(50)\n            ->get()\n            ->toArray();\n    }\n";
        $methods .= "\n    public function rawSql(): string\n    {\n        return 'SELECT * FROM t{$i} WHERE 1 = 1'{$sql};\n    }\n";
        $methods .= "\n    public function hydrate(array \$row): array\n    {\n        return [{$map}\n        ];\n    }\n";

        for ($m = 0; $m < 12; $m++) {
            $methods .= "\n    public function find{$m}(int \$id): array\n    {\n        return \$this->hydrate(['id' => \$id, 'm' => {$m}]);\n    }\n";
        }

        return $methods;
    }

    private static function httpMethods(int $i): string
    {
        return "\n    public function show(int \$id): array\n    {\n        \$data = \$this->index(['id' => \$id]);\n        return match (true) {\n            \$data === [] => ['status' => 404],\n            isset(\$data['error']) => ['status' => 422],\n            default => ['status' => 200, 'data' => \$data],\n        };\n    }\n";
    }
}
