<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Node;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\TestCase;

/**
 * Script repositories: complexity was always 1, module-level code had no node and docstrings,
 * plain callbacks, dotted imports and stdlib-named modules produced wrong or missing edges.
 */
final class PythonParserScriptsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-parser-scripts-' . uniqid();

        $this->write('lib/__init__.py', '');
        $this->write('lib/repo.py', <<<'PY'
"""Repository helpers.

Example: cleanup() and Repo().save(item) in the docstring are not calls.
def fake():
"""
import logging

log = logging.getLogger(__name__)


class Repo:
    def save(self, item):
        if item is None or not item.get("id"):  # if and or in a comment
            raise ValueError("if a and b or c")
        try:
            self._write(item)
        except OSError:
            return False
        except ValueError:
            return False
        return True

    def _write(self, item):
        rows = [r for r in item if r and r.ok]
        status = "big" if len(rows) > 10 else "small"
        for row in rows:
            while row.retry:
                row.retry -= 1
        return status

    def fetch(self, kind):
        query = """
select cleanup()
from t
"""
        match kind:
            case "a":
                return 1
            case _:
                return 0


def cleanup():
    return f"{helper()} done"


def helper():
    return 1
PY);
        $this->write('lib/registry.py', <<<'PY'
from lib.repo import cleanup

HANDLERS = {}
for name in ["a", "b"]:
    HANDLERS[name] = cleanup


def make():
    return {}


DEFAULT = make()
PY);
        $this->write('utils/__init__.py', '');
        $this->write('utils/logging.py', <<<'PY'
def info(*args):
    return args
PY);
        $this->write('utils/net.py', <<<'PY'
import logging
import platform


def ping(host):
    logging.info("ping")
    platform.detect()
    return host
PY);
        $this->write('platform/__init__.py', <<<'PY'
def detect():
    return "linux"
PY);
        $this->write('utils/tool.py', <<<'PY'
import logging


def main():
    logging.info("x")


if __name__ == "__main__":
    main()
PY);
        $this->write('worker.py', <<<'PY'
import threading
import lib.repo
from lib.repo import (
    Repo,
    cleanup,
)
from utils.net import ping


def work():
    lib.repo.cleanup()


def run(callback):
    return callback()


def main():
    t = threading.Thread(target=work)
    run(ping)
    handlers = {"a": cleanup}


if __name__ == "__main__":
    main()
PY);
        $this->write('poller.py', <<<'PY'
from lib.repo import Repo
from utils.net import ping

repo = Repo()

while True:
    for host in ["a", "b"]:
        ping(host)
    repo.fetch("a")
PY);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_complexity_counts_python_decision_points_outside_strings_and_comments(): void
    {
        $nodes = $this->nodes($this->parse('lib/repo.py'));

        // if + or, two except clauses
        self::assertSame(5, $nodes['python:lib.repo.Repo::save']->metadata()['complexity']);
        // comprehension if + and, ternary if, for, while
        self::assertSame(6, $nodes['python:lib.repo.Repo::_write']->metadata()['complexity']);
        // two case clauses
        self::assertSame(3, $nodes['python:lib.repo.Repo::fetch']->metadata()['complexity']);
        self::assertNull($nodes['python:lib.repo::helper']->metadata());
    }

    public function test_docstrings_and_multiline_strings_are_not_code(): void
    {
        $result = $this->parse('lib/repo.py');
        $ids = array_keys($this->nodes($result));

        self::assertNotContains('python:lib.repo::fake', $ids);
        self::assertNotContains('python:file:lib/repo.py', $ids, 'a docstring and getLogger() are not module calls');
        self::assertSame([], array_filter(
            $this->pairs($result),
            static fn(array $pair): bool => $pair[1] === 'python:lib.repo::cleanup'
        ));
        // A dedented string line does not end fetch(), whose case clauses still count.
        self::assertArrayHasKey('complexity', $this->nodes($result)['python:lib.repo.Repo::fetch']->metadata());
        // f-string expressions are code.
        self::assertContains(['python:lib.repo::cleanup', 'python:lib.repo::helper'], $this->pairs($result));
    }

    public function test_module_level_code_is_a_file_node_with_entrypoint_evidence(): void
    {
        $poller = $this->parse('poller.py');
        $file = $this->nodes($poller)['python:file:poller.py'];

        self::assertSame(Node::TYPE_FILE, $file->type());
        self::assertSame('script', $file->metadata()['entrypoint_type']);
        self::assertSame(['top_level_loop', 'top_level_call'], $file->metadata()['evidence']);
        self::assertSame(3, $file->metadata()['complexity']);
        self::assertContains(['python:file:poller.py', 'python:utils.net::ping'], $this->pairs($poller));
        self::assertContains(['python:file:poller.py', 'python:lib.repo.Repo::fetch'], $this->pairs($poller));

        $worker = $this->parse('worker.py');
        self::assertSame(['main_guard'], $this->nodes($worker)['python:file:worker.py']->metadata()['evidence']);
        self::assertContains(['python:file:worker.py', 'python:worker::main'], $this->pairs($worker));
    }

    public function test_comments_shadowed_names_and_multiline_comprehensions(): void
    {
        $this->write('lib/shapes.py', <<<'PY'
def helper():
    return 1


def user(helper):
    return helper


def other():
    helper = 2
    return helper


def collect(items):
    return [
        helper()
        for x in items
    ]


class A:
    def m(self):
        pass
# old code
    def n(self):
        self.m()
PY);
        $result = $this->parse('lib/shapes.py');
        $nodes = $this->nodes($result);
        $pairs = $this->pairs($result);

        self::assertArrayHasKey('python:lib.shapes.A::n', $nodes);
        self::assertContains(['python:lib.shapes.A::n', 'python:lib.shapes.A::m'], $pairs);
        self::assertNotContains(['python:lib.shapes::user', 'python:lib.shapes::helper'], $pairs);
        self::assertNotContains(['python:lib.shapes::other', 'python:lib.shapes::helper'], $pairs);
        self::assertNull($nodes['python:lib.shapes::collect']->metadata()['complexity'] ?? null);
    }

    public function test_import_time_setup_in_a_library_is_not_an_entrypoint(): void
    {
        $registry = $this->parse('lib/registry.py');
        $file = $this->nodes($registry)['python:file:lib/registry.py'];

        self::assertNull($file->metadata()['entrypoint_type'] ?? null);
        self::assertContains(['python:file:lib/registry.py', 'python:lib.registry::make'], $this->pairs($registry));
        self::assertContains(['python:file:lib/registry.py', 'python:lib.repo::cleanup'], $this->pairs($registry));
    }

    public function test_functions_passed_by_name_and_dotted_imports_are_edges(): void
    {
        $pairs = $this->pairs($this->parse('worker.py'));

        self::assertContains(['python:worker::main', 'python:worker::work'], $pairs);
        self::assertContains(['python:worker::main', 'python:utils.net::ping'], $pairs);
        self::assertContains(['python:worker::main', 'python:lib.repo::cleanup'], $pairs);
        self::assertContains(['python:worker::work', 'python:lib.repo::cleanup'], $pairs);
        // The parenthesized import is not module code referencing cleanup.
        self::assertNotContains(['python:file:worker.py', 'python:lib.repo::cleanup'], $pairs);
    }

    public function test_stdlib_name_resolves_to_a_project_file_only_at_the_root_or_beside_a_script(): void
    {
        $net = $this->pairs($this->parse('utils/net.py'));
        self::assertNotContains(['python:utils.net::ping', 'python:utils.logging::info'], $net);
        // A root package shadows the stdlib when scripts run from the root.
        self::assertContains(['python:utils.net::ping', 'python:platform.__init__::detect'], $net);

        // utils/tool.py runs as a script: its directory is sys.path[0] and shadows the stdlib.
        $tool = $this->pairs($this->parse('utils/tool.py'));
        self::assertContains(['python:utils.tool::main', 'python:utils.logging::info'], $tool);
    }

    /**
     * @return array{nodes: Node[], edges: array}
     */
    private function parse(string $relative): array
    {
        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($this->root . '/' . $relative);
    }

    /**
     * @param array{nodes: Node[], edges: array} $result
     * @return array<string, Node>
     */
    private function nodes(array $result): array
    {
        $nodes = [];
        foreach ($result['nodes'] as $node) {
            $nodes[$node->id()] = $node;
        }

        return $nodes;
    }

    /**
     * @param array{nodes: Node[], edges: array} $result
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairs(array $result): array
    {
        return array_map(static fn($edge): array => [$edge->from(), $edge->to()], $result['edges']);
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }

    private function remove(string $path): void
    {
        if (is_dir($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    $this->remove($path . '/' . $entry);
                }
            }
            rmdir($path);

            return;
        }

        if (is_file($path)) {
            unlink($path);
        }
    }
}
