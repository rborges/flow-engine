<?php

namespace Tests\Integration;

use FlowEngine\Bootstrap\Container;
use FlowEngine\Domain\Analysis\CallResolution;
use PHPUnit\Framework\TestCase;

/**
 * T64: a TypeScript/JavaScript call is attributed to the method that makes it, resolved only when
 * the target is provable, and left as an UnresolvedCall otherwise. Never an edge to an id that is
 * not a node.
 */
final class TypeScriptCallResolutionTest extends TestCase
{
    private string $root;
    private string $originalState;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/flow-engine-ts-calls-' . uniqid('', true);
        mkdir($this->root . '/src', 0777, true);
        $this->originalState = getenv('FLOW_ENGINE_STATE_DIR') ?: '';
        putenv('FLOW_ENGINE_STATE_DIR=' . $this->root . '/.state');

        file_put_contents($this->root . '/flow-engine.json', '{"version":"1.0","context":{"type":"typescript"},"scan":{"include":["src"],"exclude":["node_modules"],"extensions":["ts","js"]}}');
        file_put_contents($this->root . '/src/helpers.ts', "export function formatName(name: string): string {\n  return name.trim();\n}\n");
        file_put_contents($this->root . '/src/user.service.ts', <<<'TS'
import { formatName } from './helpers';
import { Missing } from './does-not-exist';

export class UserService {
  getUser(id: string): string {
    return this.normalize(id);
  }

  normalize(id: string): string {
    return formatName(id);
  }

  broken(): void {
    Missing();
  }
}
TS);
        file_put_contents($this->root . '/src/report.ts', <<<'TS'
import { UserService } from './user.service';

export default class ReportService {
  constructor(private readonly users: UserService) {}

  build(id: string): string {
    return this.users.getUser(id);
  }

  loose(client, id: string): string {
    return client.getUser(id);
  }
}
TS);
        file_put_contents($this->root . '/src/base.ts', <<<'TS'
export class Base {
  inherited(): void {}
}

export class Widget extends Base {
  constructor(private readonly name: string) {}
  helper(): void {}
}

export class Bare {
  first(): void {}
  second(): void {}
}
TS);
        file_put_contents($this->root . '/src/factory.ts', <<<'TS'
import { Widget, Bare } from './base';

export class Factory {
  private widget?: Widget;

  build(): void {
    const w = new Widget('a');
    const b = new Bare();
    this.widget.inherited();
  }
}
TS);
        file_put_contents($this->root . '/src/legacy.js', "export function run(client) {\n  client.send();\n}\n");
    }

    protected function tearDown(): void
    {
        putenv($this->originalState === '' ? 'FLOW_ENGINE_STATE_DIR' : 'FLOW_ENGINE_STATE_DIR=' . $this->originalState);
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    public function test_calls_are_attributed_resolved_or_left_unresolved(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        $nodeIds = array_map(fn($node) => $node->id(), $flow->nodes());
        $edges = [];
        foreach ($flow->edges() as $edge) {
            $edges[] = [$edge->from(), $edge->to(), $edge->confidence()];
            self::assertContains($edge->to(), $nodeIds, 'edge to an id that is not a node: ' . $edge->to());
        }

        self::assertEqualsCanonicalizing(
            [
                ['typescript:src.user%2Eservice.UserService::getUser', 'typescript:src.user%2Eservice.UserService::normalize', 'resolved'],
                ['typescript:src.user%2Eservice.UserService::normalize', 'typescript:src.helpers::formatName', 'resolved'],
                ['typescript:src.report.ReportService::build', 'typescript:src.user%2Eservice.UserService::getUser', 'resolved'],
                // `new Widget()` is a call to its declared constructor; `new Bare()` (no constructor) is nothing,
                // and in particular not a link to Bare's first method.
                ['typescript:src.factory.Factory::build', 'typescript:src.base.Widget::constructor', 'resolved'],
                // method Widget inherits from Base (#43): the base class method, not an unresolved call
                ['typescript:src.factory.Factory::build', 'typescript:src.base.Base::inherited', 'resolved'],
            ],
            $edges
        );

        $unresolved = array_map(
            fn($call) => [$call->fromNodeId, $call->receiver, $call->method, $call->language],
            $flow->unresolvedCalls()
        );
        self::assertEqualsCanonicalizing(
            [
                ['typescript:src.report.ReportService::loose', 'client', 'getUser', 'typescript'],
                ['javascript:src.legacy::run', 'client', 'send', 'javascript'],
                // import of a file that is not in the project
                ['typescript:src.user%2Eservice.UserService::broken', 'src.does-not-exist', 'Missing', 'typescript'],
            ],
            $unresolved
        );

        $missing = array_values(array_filter(
            $flow->unresolvedCalls(),
            fn($call) => $call->method === 'Missing'
        ));
        self::assertSame(14, $missing[0]->line);
        self::assertStringEndsWith('src' . DIRECTORY_SEPARATOR . 'user.service.ts', $missing[0]->file);
    }

    public function test_import_of_a_directory_resolves_declarations_made_in_its_index_file(): void
    {
        mkdir($this->root . '/src/sub', 0777, true);
        file_put_contents($this->root . '/src/sub/index.ts', "export class Direct {\n  constructor() {\n  }\n  hi() {\n    return 1;\n  }\n}\nexport function util() {\n  return 2;\n}\n");
        file_put_contents($this->root . '/src/usesub.ts', "import { Direct, util } from './sub';\nexport function go() {\n  const d = new Direct();\n  d.hi();\n  util();\n}\n");

        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();
        $flow = $container->getFlow();

        $targets = [];
        foreach ($flow->edges() as $edge) {
            if ($edge->from() === 'typescript:src.usesub::go') {
                $targets[] = $edge->to();
            }
        }
        self::assertEqualsCanonicalizing(
            ['typescript:src.sub.index.Direct::constructor', 'typescript:src.sub.index.Direct::hi', 'typescript:src.sub.index::util'],
            $targets
        );
        foreach ($flow->unresolvedCalls() as $call) {
            self::assertNotSame('typescript:src.usesub::go', $call->fromNodeId);
        }
    }

    public function test_call_resolution_reports_typescript_and_javascript_as_tracked(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $summary = (new CallResolution())->summarize($container->getFlow());

        self::assertTrue($summary['unresolvedTracked']);
        self::assertSame(5, $summary['resolved']);
        self::assertSame(3, $summary['unresolved']);
        self::assertTrue($summary['byLanguage']['typescript']['unresolvedTracked']);
        self::assertTrue($summary['byLanguage']['javascript']['unresolvedTracked']);
        self::assertSame(1.0, $summary['byLanguage']['javascript']['unresolvedRatio']);
    }
}
