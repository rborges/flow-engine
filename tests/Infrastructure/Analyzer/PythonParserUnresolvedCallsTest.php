<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\TestCase;

/**
 * A call `x.m()` on a receiver the parser cannot type is never an edge to a homonymous method:
 * it is reported as an UnresolvedCall. Typed receivers keep resolving.
 */
final class PythonParserUnresolvedCallsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-parser-unresolved-' . uniqid('', true);

        $this->write('models.py', <<<'PY'
class Repo:
    def save(self):
        return 1

    def build(self):
        return 2
PY);
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }

    public function test_parameter_without_annotation_is_unresolved_and_never_an_edge(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

def process(client):
    return client.save()

def typed(repo: Repo):
    return repo.save()
PY);

        $result = $this->parse('svc.py');

        self::assertContains(['python:svc::typed', 'python:models.Repo::save'], $this->pairs($result));
        self::assertNotContains(['python:svc::process', 'python:models.Repo::save'], $this->pairs($result));
        self::assertSame(
            [['python:svc::process', 'client', 'save', 4, 'python']],
            $this->unresolved($result)
        );
    }

    public function test_call_result_receiver_is_unresolved(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

def get_repo():
    return Repo()

def run():
    get_repo().save()
    Repo().build()
PY);

        $result = $this->parse('svc.py');

        self::assertSame([['python:svc::run', 'get_repo()', 'save', 7, 'python']], $this->unresolved($result));
        self::assertContains(['python:svc::run', 'python:models.Repo::build'], $this->pairs($result));
        self::assertNotContains(['python:svc::run', 'python:models.Repo::save'], $this->pairs($result));
    }

    public function test_getattr_receivers_are_unresolved(): void
    {
        $this->write('svc.py', <<<'PY'
def dispatch(obj, name):
    handler = getattr(obj, name)
    handler.run()
    getattr(obj, "other").go()
PY);

        $receivers = array_column($this->unresolved($this->parse('svc.py')), 1);

        // String literals are blanked before the parser reads calls, so the receiver shows `""`.
        self::assertSame(['handler', 'getattr(obj, "")'], $receivers);
    }

    public function test_loop_variable_that_reuses_a_parameter_name_loses_its_type(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

def sweep(repo: Repo, items):
    repo.save()
    for repo in items:
        repo.build()
PY);

        $result = $this->parse('svc.py');

        self::assertContains(['python:svc::sweep', 'python:models.Repo::save'], $this->pairs($result));
        self::assertNotContains(['python:svc::sweep', 'python:models.Repo::build'], $this->pairs($result));
        self::assertSame([['python:svc::sweep', 'repo', 'build', 6, 'python']], $this->unresolved($result));
    }

    public function test_comprehension_variable_shadows_the_parameter_only_on_its_line(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

def sweep(repo: Repo, items):
    names = [repo.build() for repo in items]
    repo.save()
PY);

        $result = $this->parse('svc.py');

        self::assertNotContains(['python:svc::sweep', 'python:models.Repo::build'], $this->pairs($result));
        self::assertContains(['python:svc::sweep', 'python:models.Repo::save'], $this->pairs($result));
    }

    public function test_with_target_and_tuple_unpacking_drop_the_parameter_type(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

def a(repo: Repo, opener):
    with opener() as repo:
        repo.save()

def b(repo: Repo, pair):
    repo, other = pair
    repo.save()
PY);

        $result = $this->parse('svc.py');

        self::assertNotContains(['python:svc::a', 'python:models.Repo::save'], $this->pairs($result));
        self::assertNotContains(['python:svc::b', 'python:models.Repo::save'], $this->pairs($result));
        self::assertCount(2, $this->unresolved($result));
    }

    public function test_builtin_values_and_external_modules_are_not_unresolved(): void
    {
        $this->write('svc.py', <<<'PY'
import json
import os
from pathlib import Path

def run(path):
    items = []
    items.append(1)
    table = dict()
    table.update({})
    name = "x"
    name.upper()
    os.path.join("a", "b")
    json.dumps({})
    Path(path).read_text()
    "-".join(["a"])
PY);

        self::assertSame([], $this->unresolved($this->parse('svc.py')));
    }

    public function test_attribute_typed_by_an_injected_parameter_resolves_and_an_untyped_one_does_not(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

class Service:
    def __init__(self, repo: Repo, session):
        self.repo = repo
        self.session = session
        self.items = []

    def run(self):
        self.repo.save()
        self.session.commit()
        self.items.append(1)
PY);

        $result = $this->parse('svc.py');

        self::assertContains(['python:svc.Service::run', 'python:models.Repo::save'], $this->pairs($result));
        self::assertSame([['python:svc.Service::run', 'self.session', 'commit', 11, 'python']], $this->unresolved($result));
    }

    public function test_module_level_instance_types_the_global_used_by_functions(): void
    {
        $this->write('svc.py', <<<'PY'
from models import Repo

repo = Repo()

def run():
    repo.save()
PY);

        $result = $this->parse('svc.py');

        self::assertContains(['python:svc::run', 'python:models.Repo::save'], $this->pairs($result));
        self::assertSame([], $this->unresolved($result));
    }

    public function test_entry_block_calls_become_edges_from_the_main_node(): void
    {
        $this->write('run.py', <<<'PY'
from models import Repo

def main():
    pass

if __name__ == "__main__":
    main()
    Repo().save()
PY);

        $result = $this->parse('run.py');

        self::assertContains(['python:run::__main__', 'python:run::main'], $this->pairs($result));
        self::assertContains(['python:run::__main__', 'python:models.Repo::save'], $this->pairs($result));
    }

    public function test_class_reexported_by_package_init_resolves_to_the_real_class(): void
    {
        $this->write('pkg/__init__.py', "from .store import Catalog\n");
        $this->write('pkg/store.py', <<<'PY'
class Catalog:
    def build(self):
        return 1

    @staticmethod
    def make():
        return 2
PY);
        $this->write('use_module.py', <<<'PY'
import pkg

def a():
    pkg.Catalog().build()
    pkg.Catalog.make()
PY);
        $this->write('use_symbol.py', <<<'PY'
from pkg import Catalog

def b():
    Catalog().build()
    catalog = Catalog()
    catalog.build()
PY);

        $viaModule = $this->pairs($this->parse('use_module.py'));
        $viaSymbol = $this->pairs($this->parse('use_symbol.py'));

        self::assertContains(['python:use_module::a', 'python:pkg.store.Catalog::build'], $viaModule);
        self::assertContains(['python:use_module::a', 'python:pkg.store.Catalog::make'], $viaModule);
        self::assertContains(['python:use_symbol::b', 'python:pkg.store.Catalog::build'], $viaSymbol);
    }

    public function test_imports_resolve_only_to_files_of_the_analysis(): void
    {
        $this->write('src/use.py', <<<'PY'
from lib.repo import Remote

def run():
    Remote().fetch()
PY);
        $this->write('lib/repo.py', <<<'PY'
class Remote:
    def fetch(self):
        return 1
PY);
        $edge = ['python:src.use::run', 'python:lib.repo.Remote::fetch'];

        $unrestricted = new PythonParser(new DefaultNodeFactory(), $this->root);
        self::assertContains($edge, $this->pairs($unrestricted->parse($this->root . '/src/use.py')));

        $scoped = new PythonParser(new DefaultNodeFactory(), $this->root);
        $scoped->restrictToProjectFiles([$this->root . '/src/use.py']);
        self::assertNotContains($edge, $this->pairs($scoped->parse($this->root . '/src/use.py')));

        $scoped->restrictToProjectFiles([$this->root . '/src/use.py', $this->root . '/lib/repo.py']);
        self::assertContains($edge, $this->pairs($scoped->parse($this->root . '/src/use.py')));
    }

    public function test_script_run_by_a_container_command_gets_a_main_node_without_the_guard(): void
    {
        $this->write('worker.py', <<<'PY'
import time

from models import Repo

def tick():
    Repo().save()

while True:
    tick()
    time.sleep(1)
PY);
        $file = $this->root . '/worker.py';

        $plain = (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($file);
        self::assertNotContains('python:worker::__main__', array_map(static fn($n): string => $n->id(), $plain['nodes']));

        $entry = (new PythonParser(new DefaultNodeFactory(), $this->root, [$file]))->parse($file);
        $main = array_values(array_filter($entry['nodes'], static fn($n): bool => $n->id() === 'python:worker::__main__'));

        self::assertCount(1, $main);
        self::assertSame('script', $main[0]->metadata()['entrypoint_type'] ?? null);
        self::assertSame(8, $main[0]->line());
        self::assertContains(['python:worker::__main__', 'python:worker::tick'], $this->pairs($entry));
        self::assertSame([], $this->unresolved($entry));
    }

    public function test_module_run_by_a_container_command_without_top_level_code_gets_no_main_node(): void
    {
        $this->write('lib.py', "def helper():\n    return 1\n");
        $file = $this->root . '/lib.py';

        $result = (new PythonParser(new DefaultNodeFactory(), $this->root, [$file]))->parse($file);

        self::assertSame(['python:lib::helper'], array_map(static fn($n): string => $n->id(), $result['nodes']));
    }

    /**
     * @return array{nodes: array, edges: array, unresolved: array}
     */
    private function parse(string $relative): array
    {
        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($this->root . '/' . $relative);
    }

    /**
     * @param array{edges: array} $result
     * @return array<int, array{0: string, 1: string}>
     */
    private function pairs(array $result): array
    {
        return array_map(static fn($edge): array => [$edge->from(), $edge->to()], $result['edges']);
    }

    /**
     * @param array{unresolved: array} $result
     * @return array<int, array{0: string, 1: string, 2: ?string, 3: ?int, 4: string}>
     */
    private function unresolved(array $result): array
    {
        return array_map(
            static fn($call): array => [$call->fromNodeId, $call->receiver, $call->method, $call->line, $call->language],
            $result['unresolved']
        );
    }

    private function write(string $relative, string $content): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $content);
    }
}
