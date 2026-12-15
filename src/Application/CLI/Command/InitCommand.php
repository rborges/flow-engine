<?php

namespace FlowEngine\Application\CLI\Command;

use FlowEngine\Bootstrap\ProjectProfileDetector;
use FlowEngine\Domain\Contracts\BundledLibraryScanner;
use FlowEngine\Domain\Project\ComposerAutoloadRoots;

final class InitCommand implements Command
{
    private const LANGUAGE_EXCLUDES = [
        'composer' => ['vendor'],
        'typescript' => ['node_modules', 'dist', 'build', 'coverage'],
        'python' => ['venv', '.venv', '__pycache__'],
        'go' => ['vendor'],
        'dart' => ['.dart_tool', 'build'],
    ];

    // Saída de build, assets públicos e dados: arquivos .js/.py ali não são código do projeto.
    private const NON_SOURCE_DIRS = ['public', 'storage', 'bootstrap', 'database', 'docs'];

    // Pastas de framework que carregam código mesmo sem constar no autoload do composer.json
    // (`app/` do Laravel, `application/` do CodeIgniter).
    private const PHP_APPLICATION_DIRS = ['app', 'application'];

    // Pastas que só complementam uma aplicação: rotas e config sozinhas não são o projeto.
    // Só entram quando já há uma raiz (autoload do Composer ou `app`/`application`); num projeto
    // legado com `config/` e código em `lib/`, `includes/` e `index.php` elas escondem o resto.
    private const PHP_SUPPORT_DIRS = ['routes', 'config'];

    public function __construct(
        private \FlowEngine\Console\ConsoleIO $io,
        private BundledLibraryScanner $libraryScanner,
        private ProjectProfileDetector $profileDetector = new ProjectProfileDetector(),
        private ComposerAutoloadRoots $autoloadRoots = new ComposerAutoloadRoots()
    ) {
    }

    public function supports(string $command): bool
    {
        return $command === 'init';
    }

    public function handle(array $argv): void
    {
        $projectPath = $argv[2] ?? getcwd();
        $configPath = rtrim($projectPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'flow-engine.json';

        if (file_exists($configPath)) {
            $this->io->error("flow-engine.json already exists at {$configPath}");
            return;
        }

        if (file_exists($projectPath . DIRECTORY_SEPARATOR . 'pubspec.yaml')) {
            $config = $this->buildFlutterConfig($projectPath);
            file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            $this->io->json([
                'status' => 'ok',
                'message' => 'flow-engine.json created',
                'path' => $configPath,
            ]);
            return;
        }

        // Bibliotecas de terceiros copiadas para dentro do projeto dominam o grafo se
        // entrarem no scan — a maior "área" do sistema vira a lib de PDF. Detectá-las
        // aqui é o que separa uma config útil de um template em branco.
        $detected = $this->libraryScanner->detect($projectPath);

        $languages = $this->detectLanguages($projectPath, array_keys($detected));
        if (array_diff($languages, ['composer']) === []) {
            $config = $this->buildPhpConfig($projectPath, $detected);
        } else {
            // Subprojeto com marcador próprio (monorepo `frontend/`) é código, não biblioteca embutida.
            $detected = array_filter(
                $detected,
                fn(string $path): bool => $this->profileDetector->languagesAt($projectPath . DIRECTORY_SEPARATOR . $path) === [],
                ARRAY_FILTER_USE_KEY
            );
            $config = $this->buildMultiLanguageConfig($projectPath, $languages, $detected);
        }

        file_put_contents($configPath, json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $this->io->json([
            'status' => 'ok',
            'message' => 'flow-engine.json created',
            'path' => $configPath,
            // O usuário precisa poder conferir o que ficou de fora, e por quê.
            'excluded' => $detected,
        ]);
    }

    /**
     * @param array<string, string> $detected
     * @return array<string, mixed>
     */
    private function buildPhpConfig(string $projectPath, array $detected): array
    {
        $include = $this->phpIncludeRoots($projectPath);

        $exclude = array_values(array_unique(array_merge(
            ['vendor', 'tests'],
            array_keys($detected)
        )));
        sort($exclude);

        return [
            'version' => '1.0',
            'context' => [
                'type' => 'composer',
                'autoload' => $this->composerAutoload($projectPath),
            ],
            'scan' => [
                'include' => $include,
                'exclude' => $exclude,
                'extensions' => ['php'],
            ],
        ];
    }

    /**
     * Raízes do `composer.json` (`autoload.psr-4` e `classmap`) mais as pastas de aplicação
     * (`app`, `application`) e, havendo alguma raiz, as de apoio (`routes`, `config`) que têm PHP.
     * Sem raiz nenhuma, `src` se existir, senão a raiz do projeto.
     *
     * @return string[]
     */
    private function phpIncludeRoots(string $projectPath): array
    {
        $roots = $this->autoloadRoots->roots($projectPath);

        foreach (self::PHP_APPLICATION_DIRS as $dir) {
            if ($this->hasPhp($projectPath, $dir)) {
                $roots[] = $dir;
            }
        }

        if ($roots !== []) {
            foreach (self::PHP_SUPPORT_DIRS as $dir) {
                if ($this->hasPhp($projectPath, $dir)) {
                    $roots[] = $dir;
                }
            }
        }

        $roots = $this->withoutNestedRoots($roots);

        if ($roots === []) {
            return is_dir($projectPath . DIRECTORY_SEPARATOR . 'src') ? ['src'] : ['.'];
        }

        return $roots;
    }

    private function hasPhp(string $projectPath, string $dir): bool
    {
        return is_dir($projectPath . DIRECTORY_SEPARATOR . $dir)
            && in_array('php', $this->profileDetector->detectExtensions($projectPath, [$dir], ['vendor', 'node_modules']), true);
    }

    /**
     * Sem repetição e sem pasta que já está dentro de outra da lista (`.` engloba tudo).
     *
     * @param string[] $roots
     * @return string[]
     */
    private function withoutNestedRoots(array $roots): array
    {
        // Windows: `App` e `app` são a mesma pasta; fica a primeira grafia (a do disco, vinda do composer).
        $key = static fn(string $root): string => DIRECTORY_SEPARATOR === '\\' ? strtolower($root) : $root;

        $unique = [];
        foreach ($roots as $root) {
            $unique[$key($root)] ??= $root;
        }
        $roots = array_values($unique);
        if (in_array('.', $roots, true)) {
            return ['.'];
        }

        return array_values(array_filter(
            $roots,
            static function (string $root) use ($roots, $key): bool {
                foreach ($roots as $other) {
                    if ($other !== $root && str_starts_with($key($root), $key($other) . '/')) {
                        return false;
                    }
                }

                return true;
            }
        ));
    }

    /**
     * Linguagem principal define o `type` (composer > typescript > python > go > dart); extensões são a união.
     *
     * @param string[] $languages
     * @param array<string, string> $detected
     * @return array<string, mixed>
     */
    private function buildMultiLanguageConfig(string $projectPath, array $languages, array $detected): array
    {
        $exclude = ['tests'];
        foreach ($languages as $language) {
            $exclude = array_merge($exclude, self::LANGUAGE_EXCLUDES[$language]);
        }
        $exclude = array_values(array_unique(array_merge($exclude, array_keys($detected))));

        $include = in_array('composer', $languages, true)
            ? $this->buildPhpConfig($projectPath, [])['scan']['include']
            : [];
        $extensions = in_array('composer', $languages, true) ? ['php'] : [];

        foreach (array_diff($languages, ['composer']) as $language) {
            $candidates = $this->profileDetector->extensionsFor($language);
            foreach ($this->sourceDirs($projectPath, $exclude) as $dir) {
                $present = array_intersect($candidates, $this->profileDetector->detectExtensions($projectPath, [$dir], $exclude));
                if ($present !== []) {
                    $include[] = $dir;
                    $extensions = array_merge($extensions, $present);
                }
            }
            $atRoot = array_intersect($candidates, $this->rootFileExtensions($projectPath));
            if ($atRoot !== []) {
                $include[] = '.';
                $extensions = array_merge($extensions, $atRoot);
            }
        }

        $include = array_values(array_unique($include));
        if ($include === [] || in_array('.', $include, true)) {
            $include = ['.'];
        }

        sort($exclude);

        $type = $languages[0];
        $extensions = array_values(array_unique($extensions));
        if ($extensions === []) {
            $extensions = $this->profileDetector->extensionsFor($type);
        }
        $extensions = array_values(array_filter(
            array_merge(...array_map(fn(string $l): array => $this->profileDetector->extensionsFor($l), $languages)),
            static fn(string $e): bool => in_array($e, $extensions, true)
        ));

        return [
            'version' => '1.0',
            'context' => [
                'type' => $type,
                'autoload' => $type === 'composer' ? $this->composerAutoload($projectPath) : null,
            ],
            'scan' => [
                'include' => $include,
                'exclude' => $exclude,
                'extensions' => $extensions,
            ],
        ];
    }

    /**
     * Linguagens com marcador na raiz; sem nenhum, as dos subdiretórios diretos (monorepo `backend/` + `frontend/`);
     * sem marcador algum, as dos arquivos, a mais frequente primeiro.
     *
     * @param string[] $bundledLibraries
     * @return string[]
     */
    private function detectLanguages(string $projectPath, array $bundledLibraries): array
    {
        $languages = $this->profileDetector->languagesAt($projectPath);
        if ($languages !== []) {
            return $languages;
        }

        $found = [];
        foreach ($this->childDirs($projectPath) as $dir) {
            foreach ($this->profileDetector->languagesAt($projectPath . DIRECTORY_SEPARATOR . $dir) as $language) {
                $found[$language] = true;
            }
        }

        if ($found !== []) {
            return array_values(array_filter(
                ['composer', 'typescript', 'python', 'go', 'dart'],
                static fn(string $language): bool => isset($found[$language])
            ));
        }

        $ignored = array_merge(['tests'], $bundledLibraries, ...array_values(self::LANGUAGE_EXCLUDES));

        // PHP legado sem composer.json costuma ter mais `.js` de terceiros do que código próprio, e o PHP pode estar só em `public/`.
        if (in_array('composer', $this->profileDetector->languagesByFileCount($projectPath, $ignored), true)) {
            return ['composer'];
        }

        return $this->profileDetector->languagesByFileCount($projectPath, array_merge($ignored, self::NON_SOURCE_DIRS));
    }

    /**
     * Diretórios de primeiro nível candidatos a raiz de código; `resources/` do Laravel entra pelos filhos.
     *
     * @param string[] $exclude
     * @return string[]
     */
    private function sourceDirs(string $projectPath, array $exclude): array
    {
        $dirs = [];
        foreach ($this->childDirs($projectPath) as $dir) {
            if (in_array($dir, self::NON_SOURCE_DIRS, true) || $this->profileDetector->isIgnored($dir, $exclude)) {
                continue;
            }

            if ($dir === 'resources') {
                foreach ($this->childDirs($projectPath . DIRECTORY_SEPARATOR . $dir) as $child) {
                    $dirs[] = $dir . '/' . $child;
                }
                continue;
            }

            $dirs[] = $dir;
        }

        return $dirs;
    }

    /**
     * @return string[]
     */
    private function childDirs(string $path): array
    {
        $entries = @scandir($path);
        if ($entries === false) {
            return [];
        }

        return array_values(array_filter($entries, static fn(string $entry): bool => $entry[0] !== '.'
            && !in_array($entry, ['vendor', 'node_modules'], true)
            && is_dir($path . DIRECTORY_SEPARATOR . $entry)));
    }

    /**
     * @return string[]
     */
    private function rootFileExtensions(string $projectPath): array
    {
        $extensions = [];
        foreach (@scandir($projectPath) ?: [] as $entry) {
            if (is_file($projectPath . DIRECTORY_SEPARATOR . $entry)) {
                $extensions[] = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
            }
        }

        return array_values(array_unique($extensions));
    }

    private function composerAutoload(string $projectPath): ?string
    {
        return file_exists($projectPath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php')
            ? 'vendor/autoload.php'
            : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildFlutterConfig(string $projectPath): array
    {
        $include = ['lib', 'test', 'integration_test'];
        $extensions = ['dart'];
        $backendRoots = [];

        if (is_dir($projectPath . DIRECTORY_SEPARATOR . 'backend' . DIRECTORY_SEPARATOR . 'app')) {
            $include[] = 'backend/app';
            $extensions[] = 'py';
            $backendRoots[] = 'backend/app';
        }

        return [
            'version' => '1.0',
            'context' => [
                'type' => 'flutter',
                'autoload' => null,
            ],
            'scan' => [
                'include' => $include,
                'exclude' => [
                    '.dart_tool',
                    '.pub-cache',
                    'build',
                    'backend/.pytest_cache',
                    'backend/tmp',
                    'ios/Pods',
                ],
                'extensions' => $extensions,
            ],
            'flutter' => [
                'libRoot' => 'lib',
                'testRoots' => ['test', 'integration_test'],
                'platformRoots' => ['android', 'ios', 'windows'],
                'backendRoots' => $backendRoots,
                'entryFiles' => ['lib/main.dart'],
            ],
        ];
    }
}
