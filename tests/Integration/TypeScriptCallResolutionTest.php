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
            ],
            $unresolved
        );
    }

    public function test_call_resolution_reports_typescript_and_javascript_as_tracked(): void
    {
        $container = new Container($this->root, false, false);
        $container->analyzeProject()->execute();

        $summary = (new CallResolution())->summarize($container->getFlow());

        self::assertTrue($summary['unresolvedTracked']);
        self::assertSame(3, $summary['resolved']);
        self::assertSame(2, $summary['unresolved']);
        self::assertTrue($summary['byLanguage']['typescript']['unresolvedTracked']);
        self::assertTrue($summary['byLanguage']['javascript']['unresolvedTracked']);
        self::assertSame(1.0, $summary['byLanguage']['javascript']['unresolvedRatio']);
    }
}
