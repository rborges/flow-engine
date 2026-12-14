<?php

namespace Tests\Application\AppMap;

use FlowEngine\Application\AppMap\PortableOutput;
use PHPUnit\Framework\TestCase;

final class PortableOutputTest extends TestCase
{
    public function test_paths_become_relative_to_the_service_root(): void
    {
        $map = PortableOutput::appmap([
            'services' => [
                ['name' => 'web', 'root' => '/srv/web', 'endpoints' => [['method' => 'GET', 'path' => '/srv/web/status', 'handler' => 'A::b']]],
                ['name' => 'jobs', 'root' => '/srv/web/jobs'],
            ],
            'integrationEdges' => [
                [
                    'type' => 'script',
                    'fromFile' => '/srv/web/src/Page.php',
                    'target' => '../jobs/report.py',
                    'resolvedPath' => '/srv/web/jobs/src/report.py',
                    'metadata' => ['command' => 'python3 /srv/web/jobs/src/report.py --verbose'],
                ],
            ],
            'inconsistencies' => [['type' => 'SCRIPT_NOT_FOUND', 'message' => 'Python script not found: /srv/web/gone.py']],
            'warnings' => [],
        ]);

        self::assertSame('.', $map['services'][0]['root']);
        self::assertSame('.', $map['services'][1]['root']);
        self::assertSame('/srv/web/status', $map['services'][0]['endpoints'][0]['path']);
        self::assertSame('src/Page.php', $map['integrationEdges'][0]['fromFile']);
        self::assertSame('../jobs/report.py', $map['integrationEdges'][0]['target']);
        self::assertSame('src/report.py', $map['integrationEdges'][0]['resolvedPath']);
        self::assertSame('python3 src/report.py --verbose', $map['integrationEdges'][0]['metadata']['command']);
        self::assertSame('Python script not found: gone.py', $map['inconsistencies'][0]['message']);
    }

    public function test_a_file_of_the_parent_service_under_a_nested_root_keeps_its_directory(): void
    {
        $edge = static fn (string $file, string $resolved): array => [
            'type' => 'script', 'fromService' => 'web', 'toService' => 'jobs', 'fromFile' => $file, 'fromLine' => 1,
            'target' => 'run.py', 'resolvedPath' => $resolved, 'metadata' => [],
        ];

        $map = PortableOutput::appmap([
            'services' => [['name' => 'jobs', 'root' => '/srv/web/jobs'], ['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [
                $edge('/srv/web/jobs/x.php', '/srv/web/jobs/run.py'),
                $edge('/srv/web/x.php', '/srv/web/jobs/run.py'),
            ],
        ]);

        self::assertSame(['jobs/x.php', 'x.php'], array_column($map['integrationEdges'], 'fromFile'));
        self::assertSame(['run.py', 'run.py'], array_column($map['integrationEdges'], 'resolvedPath'));
    }

    public function test_script_edges_lose_absolute_target_and_secrets_in_the_command(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [[
                'type' => 'script',
                'fromService' => 'web',
                'toService' => 'web',
                'fromFile' => '/srv/web/src/Page.php',
                'fromLine' => 3,
                'target' => '/srv/web/jobs/report.py',
                'resolvedPath' => '/srv/web/jobs/report.py',
                'metadata' => ['command' => 'python3 /srv/web/jobs/report.py --url=https://user:pw@api.example.com/x?token=abc123 --out /var/tmp/out'],
            ]],
        ]);

        $edge = $map['integrationEdges'][0];
        self::assertSame('jobs/report.py', $edge['target']);
        self::assertSame(
            'python3 jobs/report.py --url=https://api.example.com/x --out <external-path>',
            $edge['metadata']['command']
        );
    }

    public function test_windows_separators_are_normalized_and_the_node_shape_is_kept(): void
    {
        $node = [
            'id' => 'App\Handler::run', 'class' => 'App\Handler', 'method' => 'run',
            'file' => 'C:\Projects\web\src\Handler.php', 'line' => 3, 'visibility' => 'public', 'isPublic' => true,
            'language' => 'php', 'metadata' => ['source' => 'C:\Projects\web\src\Handler.php', 'route' => '/status'],
            'endLine' => 9, 'snippet' => 'secret()', 'type' => 'method', 'qualifier' => null,
        ];

        $nodes = PortableOutput::nodes([$node], 'C:/Projects/web');

        self::assertSame(array_keys($node), array_keys($nodes[0]));
        self::assertSame('src/Handler.php', $nodes[0]['file']);
        self::assertSame('src/Handler.php', $nodes[0]['metadata']['source']);
        self::assertSame('/status', $nodes[0]['metadata']['route']);
        self::assertSame('App\Handler::run', $nodes[0]['id']);
        self::assertSame('method', $nodes[0]['type']);
        self::assertNull($nodes[0]['snippet']);
    }

    public function test_a_folder_named_like_the_root_inside_a_path_is_kept(): void
    {
        $nodes = PortableOutput::nodes([['id' => 'x', 'file' => '/src/app/src/Handler.php']], '/src');

        self::assertSame('app/src/Handler.php', $nodes[0]['file']);
    }

    public function test_http_targets_lose_credentials_query_values_and_fragment(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/api']],
            'integrationEdges' => [[
                'type' => 'http',
                'fromFile' => '/api/src/sync.php',
                'target' => 'https://user:pw@partner.example.com/api/v1/sync?token=abc123&page=2#top',
                'resolvedPath' => null,
                'metadata' => ['host' => 'partner.example.com', 'path' => '/api/v1/sync', 'query' => 'token=abc123&page=2'],
            ]],
        ]);

        $edge = $map['integrationEdges'][0];
        self::assertSame('https://partner.example.com/api/v1/sync', $edge['target']);
        self::assertSame('token&page', $edge['metadata']['query']);
        self::assertSame('/api/v1/sync', $edge['metadata']['path']);
        self::assertStringNotContainsString('abc123', (string) json_encode($map));
    }

    public function test_a_password_with_hash_or_question_mark_does_not_leak(): void
    {
        self::assertSame(
            'https://partner.example.com/api',
            PortableOutput::withoutSecrets('https://admin:p#ssw0rd@partner.example.com/api')
        );
        self::assertSame(
            'https://partner.example.com/api',
            PortableOutput::withoutSecrets('https://admin:p?ss@partner.example.com/api?x=1#top')
        );
    }

    public function test_a_query_segment_without_equals_is_not_kept_as_a_name(): void
    {
        self::assertSame('', PortableOutput::queryNames('9f8a7b6c5d4e3secret'));
        self::assertSame('a&b', PortableOutput::queryNames('a=1&9f8a7b6c5d4e3secret&b='));
    }

    public function test_absolute_paths_outside_the_service_roots_are_masked(): void
    {
        $map = PortableOutput::appmap([
            'services' => [
                [
                    'name' => 'web', 'root' => '/srv/web', 'repository' => '/home/someone/repos/web.git',
                    'error' => 'RuntimeException: boom in C:\Users\Some One\tools\flow-engine\src\X.php on line 3',
                ],
                ['name' => 'api', 'root' => '/srv/api', 'repository' => 'git@bitbucket.org:team/api.git'],
                ['name' => 'old', 'root' => '/srv/old', 'repository' => 'https://bitbucket.org/team/old.git'],
            ],
            'integrationEdges' => [[
                'type' => 'script', 'fromService' => 'web', 'toService' => null, 'fromFile' => '/srv/web/a.php',
                'fromLine' => 1, 'target' => 'report.py', 'resolvedPath' => '/opt/shared/report.py', 'metadata' => [],
            ]],
            'warnings' => [[
                'type' => 'SERVICE_FAILED', 'service' => 'web',
                'message' => 'Service web failed: boom in /home/someone/tools/flow-engine/src/X.php',
            ]],
        ]);

        self::assertSame('<external>/web.git', $map['services'][0]['repository']);
        self::assertSame('git@bitbucket.org:team/api.git', $map['services'][1]['repository']);
        self::assertSame('https://bitbucket.org/team/old.git', $map['services'][2]['repository']);
        self::assertSame('RuntimeException: boom in <external-path> on line 3', $map['services'][0]['error']);
        self::assertSame('<external>/report.py', $map['integrationEdges'][0]['resolvedPath']);
        self::assertSame('Service web failed: boom in <external-path>', $map['warnings'][0]['message']);
        self::assertStringNotContainsStringIgnoringCase('someone', (string) json_encode($map));
        self::assertStringNotContainsString('Some One', (string) json_encode($map));
    }

    public function test_a_sibling_folder_that_starts_with_the_root_name_is_not_treated_as_the_root(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [[
                'type' => 'script', 'fromService' => 'web', 'toService' => null, 'fromFile' => '/srv/web/a.php',
                'fromLine' => 1, 'target' => 'report.py', 'resolvedPath' => '/srv/web~old/report.py', 'metadata' => [],
            ]],
            'inconsistencies' => [[
                'type' => 'SCRIPT_NOT_FOUND', 'message' => 'Python script not found: /srv/web~old/report.py',
                'fromService' => 'web', 'resolvedPath' => '/srv/web (copy)/x.py',
            ]],
        ]);

        self::assertSame('<external>/report.py', $map['integrationEdges'][0]['resolvedPath']);
        self::assertSame('<external>/x.py', $map['inconsistencies'][0]['resolvedPath']);
        self::assertSame('Python script not found: <external-path>', $map['inconsistencies'][0]['message']);
    }

    public function test_identity_fields_are_never_rewritten(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['id' => 'web', 'name' => 'web', 'root' => 'web', 'domain' => 'web', 'error' => 'web is missing']],
            'integrationEdges' => [],
            'inconsistencies' => [[
                'type' => 'CONTRACT_MISSING', 'message' => 'GET /web/status is not in the contract',
                'fromService' => 'web', 'fromNode' => 'web',
            ]],
            'warnings' => [['type' => 'SERVICE_FAILED', 'service' => 'web', 'message' => 'Service web failed']],
        ]);

        $service = $map['services'][0];
        self::assertSame(['web', 'web', '.', 'web'], [$service['id'], $service['name'], $service['root'], $service['domain']]);
        self::assertSame('web is missing', $service['error']);
        self::assertSame('web', $map['warnings'][0]['service']);
        self::assertSame('Service web failed', $map['warnings'][0]['message']);
        self::assertSame('web', $map['inconsistencies'][0]['fromService']);
        self::assertSame('web', $map['inconsistencies'][0]['fromNode']);
        self::assertSame('GET /web/status is not in the contract', $map['inconsistencies'][0]['message']);
    }

    public function test_order_does_not_depend_on_where_the_services_live(): void
    {
        $inconsistency = static fn (string $service, string $root): array => [
            'type' => 'SCRIPT_NOT_FOUND', 'severity' => 'high', 'message' => "Python script not found: {$root}/z.py",
            'fromService' => $service, 'fromNode' => 'file:a.php', 'target' => 'z.py', 'resolvedPath' => "{$root}/z.py",
        ];
        $edge = static fn (string $service, string $root): array => [
            'type' => 'script', 'fromService' => $service, 'toService' => null, 'fromFile' => "{$root}/a.php",
            'fromLine' => 1, 'target' => 'z.py', 'resolvedPath' => "{$root}/z.py", 'metadata' => [],
        ];

        // Ordem em que o builder entrega nesta máquina: `/x/b` antes de `/y/a`.
        $map = PortableOutput::appmap([
            'services' => [['name' => 'a', 'root' => '/y/a'], ['name' => 'b', 'root' => '/x/b']],
            'integrationEdges' => [$edge('b', '/x/b'), $edge('a', '/y/a')],
            'inconsistencies' => [$inconsistency('b', '/x/b'), $inconsistency('a', '/y/a')],
        ]);

        self::assertSame(['a', 'b'], array_column($map['integrationEdges'], 'fromService'));
        self::assertSame(['a', 'b'], array_column($map['inconsistencies'], 'fromService'));
    }

    public function test_cache_diagnostics_of_a_service_do_not_carry_paths(): void
    {
        $map = PortableOutput::appmap([
            'services' => [[
                'name' => 'web', 'root' => '/srv/web',
                'warnings' => ['Per-file cache is corrupt and will be rebuilt: /home/someone/.flow/per-file.json.gz'],
                'staleness' => ['changedFiles' => ['/srv/web/a.php']],
            ]],
        ]);

        self::assertArrayNotHasKey('staleness', $map['services'][0]);
        self::assertSame(['Per-file cache is corrupt and will be rebuilt: <external-path>'], $map['services'][0]['warnings']);
    }

    public function test_routes_are_kept_when_the_root_looks_like_a_route(): void
    {
        $message = 'Contract declares GET /app/users but no matching route found in code';
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/app']],
            'inconsistencies' => [['type' => 'CONTRACT_ENDPOINT_NOT_IN_CODE', 'message' => $message]],
        ]);
        $nodes = PortableOutput::nodes([['id' => 'x', 'file' => '/app/main.py', 'metadata' => ['http_path' => '/app/users']]], '/app');

        self::assertSame($message, $map['inconsistencies'][0]['message']);
        self::assertSame('/app/users', $nodes[0]['metadata']['http_path']);
        self::assertSame('main.py', $nodes[0]['file']);
    }

    public function test_signatures_read_from_text_are_left_out(): void
    {
        $signature = ['params' => [['name' => 'dsn', 'type' => '//admin:s3cret@db/app"']], 'returnType' => 'str'];
        $nodes = PortableOutput::nodes([
            ['id' => 'a', 'file' => '/srv/a.py', 'language' => 'python', 'metadata' => $signature + ['http_method' => 'GET']],
            ['id' => 'b', 'file' => '/srv/b.php', 'language' => 'php', 'metadata' => ['returnType' => 'string']],
        ], '/srv');

        self::assertSame(['http_method' => 'GET'], $nodes[0]['metadata']);
        self::assertSame(['returnType' => 'string'], $nodes[1]['metadata']);
    }

    public function test_a_remote_repository_loses_credentials_and_query(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web', 'repository' => 'https://u:pa#ss@host/r.git?token=abc']],
        ]);

        self::assertSame('https://host/r.git', $map['services'][0]['repository']);
    }

    public function test_paths_glued_to_a_flag_or_a_list_are_masked(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [[
                'type' => 'script', 'fromService' => 'web', 'toService' => null, 'fromFile' => '/srv/web/a.php',
                'fromLine' => 1, 'target' => 'x.py', 'resolvedPath' => null,
                'metadata' => ['command' => 'PYTHONPATH=/opt/lib:/home/someone/lib python3 -I/home/someone/inc '
                    . '-oC:\Users\someone\out //server/share/x file:///home/someone/y http://api.example.com:80/status'],
            ]],
        ]);

        self::assertSame(
            'PYTHONPATH=<external-path> python3 -I<external-path> -o<external-path> <external-path> <external-path> '
                . 'http://api.example.com:80/status',
            $map['integrationEdges'][0]['metadata']['command']
        );
    }

    public function test_a_script_target_loses_credentials_and_glued_absolute_paths(): void
    {
        $edge = static fn (int $line, string $target): array => [
            'type' => 'script', 'fromService' => 'web', 'toService' => null, 'fromFile' => '/srv/web/a.php',
            'fromLine' => $line, 'target' => $target, 'resolvedPath' => null, 'metadata' => [],
        ];

        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [
                $edge(1, 'https://admin:S3cret@repo.example.com/boot.py'),
                $edge(2, '--script=/home/someone/tools/x.py'),
                $edge(3, '/opt/shared/report.py'),
            ],
            'inconsistencies' => [[
                'type' => 'SCRIPT_NOT_FOUND', 'target' => '--script=/home/someone/tools/x.py', 'message' => 'not found',
            ]],
        ]);

        self::assertSame(
            ['https://repo.example.com/boot.py', '--script=<external-path>', '<external>/report.py'],
            array_column($map['integrationEdges'], 'target')
        );
        self::assertSame('--script=<external-path>', $map['inconsistencies'][0]['target']);
    }

    public function test_paths_after_a_redirect_or_a_colon_are_masked(): void
    {
        $map = PortableOutput::appmap([
            'services' => [['name' => 'web', 'root' => '/srv/web']],
            'integrationEdges' => [[
                'type' => 'script', 'fromService' => 'web', 'toService' => null, 'fromFile' => '/srv/web/a.php',
                'fromLine' => 1, 'target' => 'job.py', 'resolvedPath' => null,
                'metadata' => ['command' => 'PYTHONPATH=.:/home/someone/lib python3 job.py </home/someone/in '
                    . '>/home/someone/log 2>//server/share/err'],
            ]],
        ]);

        self::assertSame(
            'PYTHONPATH=.:<external-path> python3 job.py <<external-path> ><external-path> 2><external-path>',
            $map['integrationEdges'][0]['metadata']['command']
        );
    }

    public function test_file_ids_of_sources_outside_the_root_are_masked_alike_in_map_and_nodes(): void
    {
        $outside = '/home/someone/shared/x.php';
        $map = PortableOutput::appmap([
            'services' => [[
                'name' => 'web', 'root' => '/srv/web',
                'endpoints' => [['method' => 'GET', 'path' => '/x', 'handler' => "file:{$outside}"]],
            ]],
            'integrationEdges' => [[
                'type' => 'http', 'fromNode' => "file:{$outside}", 'toNode' => "file:{$outside}",
                'fromFile' => $outside, 'target' => 'https://api.example.com/x', 'resolvedPath' => null, 'metadata' => [],
            ]],
            'inconsistencies' => [['type' => 'CONTRACT_MISSING', 'message' => 'x', 'fromNode' => "file:{$outside}"]],
        ]);
        $nodes = PortableOutput::nodes([[
            'id' => "file:{$outside}", 'class' => $outside, 'file' => $outside, 'metadata' => ['relPath' => $outside],
        ]], '/srv/web');

        self::assertSame('file:<external>/x.php', $map['integrationEdges'][0]['fromNode']);
        self::assertSame('file:<external>/x.php', $nodes[0]['id']);
        self::assertSame('<external>/x.php', $nodes[0]['class']);
        self::assertSame('<external>/x.php', $nodes[0]['metadata']['relPath']);
        self::assertStringNotContainsString('someone', (string) json_encode([$map, $nodes]));
    }

    public function test_an_at_sign_in_the_query_does_not_replace_the_host(): void
    {
        self::assertSame(
            'https://api.example.com',
            PortableOutput::withoutSecrets('https://api.example.com?to=user@corp.example.com')
        );
    }

    public function test_credentials_and_ports_are_told_apart_before_a_query(): void
    {
        self::assertSame('https://host/x', PortableOutput::withoutSecrets('https://user@corp.example.com:pa#ss@host/x'));
        self::assertSame('http://localhost:8000', PortableOutput::withoutSecrets('http://localhost:8000?email=a@b.example.com'));
    }

    public function test_a_script_target_that_starts_with_a_variable_is_kept(): void
    {
        $targets = ['${APP_DIR}/jobs/run.py', '{$this->dir}/run.py', '$(pwd)/job.py', 'app/(jobs)/x.py', 'app/[id]/x.py'];
        $edges = [];
        foreach ($targets as $line => $target) {
            $edges[] = ['type' => 'script', 'fromLine' => $line + 1, 'target' => $target, 'resolvedPath' => null, 'metadata' => []];
        }

        $map = PortableOutput::appmap(['services' => [], 'integrationEdges' => $edges]);

        self::assertSame($targets, array_column($map['integrationEdges'], 'target'));
    }
}
