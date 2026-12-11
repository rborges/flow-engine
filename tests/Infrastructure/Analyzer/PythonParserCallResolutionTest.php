<?php

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\TestCase;

/**
 * Calls the parser used to miss in a real script repository: every one of them left a called
 * method with fanIn 0.
 */
final class PythonParserCallResolutionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/python-parser-calls-' . uniqid();

        $this->write('app/classes/base.py', <<<'PY'
class Base:
    def inherited(self):
        pass

class Store:
    def put(self, value):
        pass
PY);

        $this->write('app/classes/helpers.py', <<<'PY'
class Params:
    pass

def prepare(name, params=Params()):
    return _image(name)

def _image(
    content,
    quality=80,
):
    return content

def notify():
    pass
PY);

        $this->write('app/classes/library.py', <<<'PY'
from classes.base import Base, Store
from classes.helpers import (
    Params,
    prepare,
)

def size(content):
    return len(content)

class Library(Base):
    def __init__(self):
        self.store = Store()

    def document(self, data):
        self._check(data)
        self.store.put(data)
        self.inherited()
        return prepare(data)

    def _check(self, data):
        pass
PY);

        $this->write('app/classes/control.py', <<<'PY'
import json

import classes.helpers as helpers
from classes.base import Store
from classes.library import Library, size

def notify():
    pass

class Control:
    def run(self):
        self._cycle(lambda: Store().put(1), self._send)

    def _cycle(self, source, handler):
        handler()

    def _send(self, data, queue):
        payload = Library().document(data)
        lib = Library()
        lib.document(data)
        size(payload)
        helpers.prepare('x')
        json.loads(payload)
        queue.notify()
        # Library().unknown() and size() in a comment

    def typed(self, lib: Library):
        lib.document(None)
PY);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function test_function_with_call_in_default_argument_is_a_node(): void
    {
        $result = $this->parse('app/classes/helpers.py');

        self::assertContains('python:app.classes.helpers::prepare', $this->ids($result));
        self::assertContains(
            ['python:app.classes.helpers::prepare', 'python:app.classes.helpers::_image'],
            $this->pairs($result)
        );
    }

    public function test_multiline_signature_keeps_node_params_and_body(): void
    {
        $this->write('app/multi.py', <<<'PY'
def target():
    pass

def caller(
    first: int,
    second=(1, 2),
) -> dict:
    return target()
PY);

        $result = $this->parse('app/multi.py');
        $caller = null;
        foreach ($result['nodes'] as $node) {
            if ($node->id() === 'python:app.multi::caller') {
                $caller = $node;
            }
        }

        self::assertNotNull($caller);
        self::assertSame(['first', 'second'], array_column($caller->metadata()['params'], 'name'));
        self::assertSame('dict', $caller->metadata()['returnType']);
        self::assertContains(['python:app.multi::caller', 'python:app.multi::target'], $this->pairs($result));
    }

    public function test_self_calls_typed_attributes_and_inherited_methods(): void
    {
        $pairs = $this->pairs($this->parse('app/classes/library.py'));
        $document = 'python:app.classes.library.Library::document';

        self::assertContains([$document, 'python:app.classes.library.Library::_check'], $pairs);
        self::assertContains([$document, 'python:app.classes.base.Store::put'], $pairs);
        self::assertContains([$document, 'python:app.classes.base.Base::inherited'], $pairs);
    }

    public function test_imported_function_resolves_to_the_project_node(): void
    {
        $pairs = $this->pairs($this->parse('app/classes/library.py'));

        self::assertContains(
            ['python:app.classes.library.Library::document', 'python:app.classes.helpers::prepare'],
            $pairs
        );
    }

    public function test_calls_on_instances_classes_and_imported_modules(): void
    {
        $pairs = $this->pairs($this->parse('app/classes/control.py'));
        $send = 'python:app.classes.control.Control::_send';
        $document = 'python:app.classes.library.Library::document';

        // Library().document(data), then lib = Library(); lib.document(data)
        self::assertSame(2, count(array_filter($pairs, static fn(array $pair): bool => $pair === [$send, $document])));
        self::assertContains([$send, 'python:app.classes.library.Library::__init__'], $pairs);
        self::assertContains([$send, 'python:app.classes.library::size'], $pairs);
        self::assertContains([$send, 'python:app.classes.helpers::prepare'], $pairs);
        self::assertContains(['python:app.classes.control.Control::typed', $document], $pairs);
    }

    public function test_callbacks_and_lambdas_reach_their_targets(): void
    {
        $pairs = $this->pairs($this->parse('app/classes/control.py'));
        $run = 'python:app.classes.control.Control::run';

        self::assertContains([$run, 'python:app.classes.control.Control::_cycle'], $pairs);
        self::assertContains([$run, 'python:app.classes.control.Control::_send'], $pairs);
        self::assertContains([$run, 'python:app.classes.base.Store::put'], $pairs);
    }

    public function test_calls_inside_string_literals_create_no_edge_but_fstring_expressions_do(): void
    {
        $this->write('app/strings.py', <<<'PY'
def save(value):
    pass

def log(text):
    pass

def only_text():
    log("save(")
    log('call save(1) later')

def fstring(value):
    log(f"saved {save(value)} ok")
PY);

        $pairs = $this->pairs($this->parse('app/strings.py'));
        $save = 'python:app.strings::save';

        self::assertContains(['python:app.strings::only_text', 'python:app.strings::log'], $pairs);
        self::assertNotContains(['python:app.strings::only_text', $save], $pairs);
        self::assertContains(['python:app.strings::fstring', $save], $pairs);
    }

    public function test_unresolved_and_commented_calls_create_no_project_edge(): void
    {
        $result = $this->parse('app/classes/control.py');
        $pairs = $this->pairs($result);
        $send = 'python:app.classes.control.Control::_send';
        $targets = array_map(static fn(array $pair): string => $pair[1], $pairs);

        // queue.notify(): the receiver type is unknown, so it is not the module-level notify().
        self::assertNotContains([$send, 'python:app.classes.control::notify'], $pairs);
        self::assertNotContains('python:app.classes.library.Library::unknown', $targets);
        self::assertSame(1, count(array_filter(
            $pairs,
            static fn(array $pair): bool => $pair === [$send, 'python:app.classes.library::size']
        )));
        // Every python: target is a real node of the project.
        $known = array_merge(
            $this->ids($this->parse('app/classes/base.py')),
            $this->ids($this->parse('app/classes/helpers.py')),
            $this->ids($this->parse('app/classes/library.py')),
            $this->ids($result)
        );
        foreach ($targets as $target) {
            if (str_starts_with($target, 'python:')) {
                self::assertContains($target, $known);
            }
        }
    }

    public function test_relative_imports_resolve_inside_the_package(): void
    {
        $this->write('app/pkg/__init__.py', '');
        $this->write('app/pkg/impl.py', <<<'PY'
def work():
    pass
PY);
        $this->write('app/pkg/api.py', <<<'PY'
from . import impl
from .impl import work as do_work

def run():
    impl.work()
    do_work()
PY);

        $pairs = $this->pairs($this->parse('app/pkg/api.py'));

        self::assertSame(2, count(array_filter(
            $pairs,
            static fn(array $pair): bool => $pair === ['python:app.pkg.api::run', 'python:app.pkg.impl::work']
        )));
    }

    public function test_keyword_arguments_on_continuation_lines_do_not_type_locals(): void
    {
        $this->write('app/kwargs.py', <<<'PY'
from classes.base import Store
from classes.library import Library

def sync(repo):
    job = dict(
        repo=Store(),
    )
    repo.put(job)

def keep(lib: Library):
    dict(
        lib=None,
    )
    lib.document(None)
PY);

        $pairs = $this->pairs($this->parse('app/kwargs.py'));

        self::assertNotContains(['python:app.kwargs::sync', 'python:app.classes.base.Store::put'], $pairs);
        self::assertContains(['python:app.kwargs::keep', 'python:app.classes.library.Library::document'], $pairs);
    }

    public function test_parenthesized_import_survives_a_parenthesis_in_a_comment(): void
    {
        $this->write('app/classes/commented.py', <<<'PY'
from classes.helpers import (
    Params,  # (legacy)
    prepare,
)

def run():
    prepare('x')
PY);

        self::assertContains(
            ['python:app.classes.commented::run', 'python:app.classes.helpers::prepare'],
            $this->pairs($this->parse('app/classes/commented.py'))
        );
    }

    public function test_external_imports_keep_their_dependency_edge(): void
    {
        $this->write('app/external.py', <<<'PY'
from requests import get

def fetch():
    return get('http://example.test')
PY);

        self::assertContains(['python:app.external::fetch', 'requests::get'], $this->pairs($this->parse('app/external.py')));
    }

    public function test_self_importing_module_and_circular_inheritance_terminate(): void
    {
        // A project file named after the package it imports resolves to itself.
        $this->write('app/celery.py', <<<'PY'
from celery import Celery

def make():
    return Celery('app')
PY);
        $this->write('app/loop_a.py', <<<'PY'
from loop_b import B

class A(B):
    def run(self):
        self.missing()
        super().missing()
PY);
        $this->write('app/loop_b.py', <<<'PY'
from loop_a import A

class B(A):
    pass
PY);

        self::assertSame(
            [['python:app.celery::make', 'celery::Celery']],
            $this->pairs($this->parse('app/celery.py'))
        );
        self::assertSame([], $this->pairs($this->parse('app/loop_a.py')));
    }

    public function test_super_cls_static_reexport_and_submodule_calls(): void
    {
        $this->write('app/pkg/__init__.py', "from .impl import Repo\n");
        $this->write('app/pkg/impl.py', <<<'PY'
class Parent:
    def save(self):
        pass

class Repo(Parent):
    @classmethod
    def build(cls):
        return cls.make()

    @classmethod
    def make(cls):
        pass

    def save(self):
        super().save()
PY);
        $this->write('app/uses.py', <<<'PY'
from pkg import Repo
from pkg import impl

def run():
    Repo.build()
    impl.Repo().save()
PY);

        $impl = $this->pairs($this->parse('app/pkg/impl.py'));
        $uses = $this->pairs($this->parse('app/uses.py'));

        self::assertContains(['python:app.pkg.impl.Repo::build', 'python:app.pkg.impl.Repo::make'], $impl);
        self::assertContains(['python:app.pkg.impl.Repo::save', 'python:app.pkg.impl.Parent::save'], $impl);
        self::assertContains(['python:app.uses::run', 'python:app.pkg.impl.Repo::build'], $uses);
        self::assertContains(['python:app.uses::run', 'python:app.pkg.impl.Repo::save'], $uses);
    }

    /**
     * @return array{nodes: array, edges: array}
     */
    private function parse(string $relative): array
    {
        return (new PythonParser(new DefaultNodeFactory(), $this->root))->parse($this->root . '/' . $relative);
    }

    /**
     * @param array{nodes: array, edges: array} $result
     * @return string[]
     */
    private function ids(array $result): array
    {
        return array_map(static fn($node): string => $node->id(), $result['nodes']);
    }

    /**
     * @param array{nodes: array, edges: array} $result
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
