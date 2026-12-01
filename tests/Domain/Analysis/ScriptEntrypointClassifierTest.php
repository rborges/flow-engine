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

    public function test_started_by_matches_container_paths_to_the_project_file(): void
    {
        $scripts = [
            '/app/jobs/worker.py' => ['Dockerfile'],
            './poller.py' => ['docker-compose.yml#poller'],
            'jobs/report.py' => ['Dockerfile.report'],
        ];

        $this->assertSame(['Dockerfile'], ScriptEntrypointClassifier::startedBy($this->file('jobs/worker.py', 'python'), $scripts));
        $this->assertSame(
            ['docker-compose.yml#poller'],
            ScriptEntrypointClassifier::startedBy($this->file('poller.py', 'python'), $scripts)
        );
        // WORKDIR may be a subfolder of the project, never the other way around.
        $this->assertSame(
            ['Dockerfile.report'],
            ScriptEntrypointClassifier::startedBy($this->file('src/jobs/report.py', 'python'), $scripts)
        );
        $this->assertSame([], ScriptEntrypointClassifier::startedBy($this->file('report.py', 'python'), $scripts));
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    private function file(string $path, string $language, ?array $metadata = null): Node
    {
        return new Node($path, '__file', __FILE__, null, $language, $metadata, Node::TYPE_FILE);
    }
}
