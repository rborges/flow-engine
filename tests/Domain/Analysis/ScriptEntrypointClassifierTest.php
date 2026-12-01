<?php

namespace Tests\Domain\Analysis;

use FlowEngine\Domain\Analysis\ScriptEntrypointClassifier;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\TestCase;

final class ScriptEntrypointClassifierTest extends TestCase
{
    public function test_php_scripts_keep_the_directory_rule(): void
    {
        $this->assertSame('http', ScriptEntrypointClassifier::typeFor($this->file('index.php', 'php')));
        $this->assertSame('cli', ScriptEntrypointClassifier::typeFor($this->file('cron/sync.php', 'php')));
    }

    public function test_python_module_is_an_entrypoint_only_with_script_evidence_or_a_container(): void
    {
        $script = $this->file('worker.py', 'python', ['entrypoint_type' => 'script', 'evidence' => ['main_guard']]);
        $module = $this->file('config.py', 'python');

        $this->assertSame('cli', ScriptEntrypointClassifier::typeFor($script));
        $this->assertSame('custom', ScriptEntrypointClassifier::typeFor($module));
        $this->assertSame('cli', ScriptEntrypointClassifier::typeFor($module, true));
    }

    public function test_container_commands_resolve_to_one_file_preferring_an_exact_path(): void
    {
        $files = ['main.py', 'svc/main.py', 'tests/main.py', 'jobs/worker.py', 'app/worker.py', 'src/report.py'];
        $commands = [
            // Root Dockerfile `python main.py`: only the root main.py, not every */main.py.
            ['paths' => ['main.py'], 'source' => 'Dockerfile'],
            // docker/Dockerfile with context `..` and `python -m app.worker`.
            ['paths' => ['docker/app/worker.py', 'app/worker.py'], 'source' => 'docker/Dockerfile'],
            ['paths' => ['/app/jobs/worker.py'], 'source' => 'Dockerfile.jobs'],
            // No exact match: a suffix counts only when it names one file.
            ['paths' => ['report.py'], 'source' => 'Dockerfile.report'],
            ['paths' => ['worker.py'], 'source' => 'Dockerfile.ambiguous'],
        ];

        $this->assertSame([
            'main.py' => ['Dockerfile'],
            'app/worker.py' => ['docker/Dockerfile'],
            'jobs/worker.py' => ['Dockerfile.jobs'],
            'src/report.py' => ['Dockerfile.report'],
        ], ScriptEntrypointClassifier::resolveStarts($commands, $files));
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private function file(string $path, string $language, ?array $metadata = null): Node
    {
        return new Node($path, '__file', __FILE__, null, $language, $metadata, Node::TYPE_FILE);
    }
}
