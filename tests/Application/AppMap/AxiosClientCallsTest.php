<?php

declare(strict_types=1);

namespace Tests\Application\AppMap;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\IntegrationDetector;
use FlowEngine\Application\AppMap\ServiceInfo;
use FlowEngine\Application\Service\ExternalCallers;
use FlowEngine\Domain\Flow\Flow;
use FlowEngine\Domain\Flow\Node;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `const api = axios.create({ baseURL })` followed by `api.post("orders/")` is an http integration call. */
final class AxiosClientCallsTest extends TestCase
{
    private const ENV_CLIENT = "import axios from 'axios';\nexport const api = axios.create({ baseURL: import.meta.env.VITE_API_URL });\n";

    private string $root;

    /** @var array<string, mixed> */
    private array $appmap = [];

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('flow-engine-axios-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
    }

    /** @return array<string, array{array<string, string>, string[]}> files => `METHOD target` of each client call */
    public static function clients(): array
    {
        $call = "export function load() {\n  return api.get('orders');\n}\n";

        return [
            'same file' => [['src/a.ts' => "import axios from 'axios';\nconst api = axios.create({ baseURL: 'https://shop.test/v1/' });\n" . $call], ['GET https://shop.test/v1/orders']],
            'named import' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\n" . $call], ['GET orders']],
            'import with another name' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api as http } from './lib/api';\nexport const load = () => http.delete('orders/1');\n"], ['DELETE orders/1']],
            'import by alias' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/pages/a.ts' => "import { HEADERS, api } from '@/lib/api';\n" . $call], ['GET orders']],
            'default export' => [['src/api/client.ts' => "import axios from 'axios'\nconst api = axios.create({\n  baseURL: '/api/v1',\n})\nexport default api\n", 'src/api/a.ts' => "import client from './client'\nexport const load = () => client.get('/orders')\n"], ['GET /api/v1/orders']],
            'exported again' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/lib/index.ts' => "export { api } from './api';\n", 'src/a.ts' => "import { api } from './lib';\n" . $call], ['GET orders']],
            'star export' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/lib/index.ts' => "export * from './api';\n", 'src/a.ts' => "import { api } from './lib';\n" . $call], ['GET orders']],
            'config object and constant' => [['src/a.ts' => "import axios from 'axios';\nconst BASE = 'https://shop.test';\nconst config = { baseURL: BASE, headers: { Accept: 'x' } };\nconst api = axios.create(config);\n" . $call], ['GET https://shop.test/orders']],
            'shorthand property' => [['src/a.ts' => "import axios from 'axios';\nconst baseURL = 'https://shop.test';\nconst api = axios.create({ baseURL });\n" . $call], ['GET https://shop.test/orders']],
            'axios itself' => [['src/a.ts' => "import axios from 'axios';\nexport const load = () => axios.post('/orders');\n"], ['POST /orders']],
            'imported and then exported' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/lib/index.ts' => "import { api as client } from './api';\nexport { client as api };\n", 'src/a.ts' => "import { api } from './lib';\n" . $call], ['GET orders']],
            'imported and then default export' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/lib/index.ts' => "import { api } from './api';\nexport default api;\n", 'src/a.ts' => "import api from './lib';\n" . $call], ['GET orders']],
            'required axios' => [['src/a.js' => "const axios = require('axios');\nconst api = axios.create({ baseURL: 'https://shop.test' });\n" . $call], ['GET https://shop.test/orders']],
            'created from the require' => [['src/a.js' => "const api = require('axios').create({ baseURL: 'https://shop.test' });\n" . $call], ['GET https://shop.test/orders']],
            'created from another require' => [['src/a.js' => "const api = require('other').create({ baseURL: 'https://shop.test' });\n" . $call], []],
            'imported constant' => [['src/config.ts' => "export const API_URL = 'https://shop.test';\n", 'src/a.ts' => "import axios from 'axios';\nimport { API_URL } from './config';\nconst api = axios.create({ baseURL: API_URL });\n" . $call], ['GET https://shop.test/orders']],
            'two clients of the same name' => [['src/a.ts' => "import axios from 'axios';\nfunction a() {\n  const c = axios.create({ baseURL: 'https://a.test' });\n  return c.get('x');\n}\nfunction b() {\n  const c = axios.create({ baseURL: 'https://b.test' });\n  return c.get('y');\n}\n"], []],
            'parameter with the name of the client' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\nexport const load = (api: Repository) => api.get('orders');\n"], []],
            'pair of a loop before the call' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\nfor (const [id, qty] of rows) {\n  await api.post('items', { id, qty }).catch((e) => log(e));\n}\n"], ['POST items']],
            'client as a default value' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\nexport const load = (id, client = api) => client.get('x');\nexport const all = () => api.get('orders');\n"], ['GET orders']],
            'name taken from an object' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\nexport function load() {\n  const { api } = useServer();\n  return api.get('orders');\n}\n"], []],
            'parameter beside a function type' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\nexport const load = (api: Server, done: () => void) => api.get('orders');\n"], []],
            'config name used again by an interceptor' => [['src/a.ts' => "import axios from 'axios';\nconst config = { baseURL: 'https://geo.test' };\nconst api = axios.create(config);\napi.interceptors.request.use((config) => {\n  return config;\n});\n" . $call], ['GET https://geo.test/orders']],
            'ambiguous config inside a function' => [['src/a.ts' => "import axios from 'axios';\nconst config = { baseURL: 'https://geo.test' };\nfunction make(config) {\n  const api = axios.create(config);\n  return api.get('orders');\n}\n"], []],
            'same name that is not a client' => [['src/lib/api.ts' => "export const api = { get: (path) => path };\n", 'src/a.ts' => "import { api } from './lib/api';\n" . $call], []],
            'same name without import' => [['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => $call], []],
        ];
    }

    /**
     * @param array<string, string> $files
     * @param string[] $expected
     */
    #[DataProvider('clients')]
    public function test_a_call_of_an_axios_client_is_recorded(array $files, array $expected): void
    {
        $this->assertSame($expected, $this->calls($files));
    }

    /** @return array<string, array{string, string[]}> call => `METHOD target` */
    public static function arguments(): array
    {
        return [
            'generic type' => ["api.get<{ data: Order[] }>('orders')", ['GET orders']],
            'next line' => ["api\n    .post<Order>(\n      'orders',\n      { id: 1 },\n    )", ['POST orders']],
            'template' => ['api.put(`orders/${order.id}/items`, body)', ['PUT orders/{*}/items']],
            'concatenation' => ["api.patch('orders/' + id)", ['PATCH orders/{*}']],
            'query is not kept' => ["api.get('orders?token=abc')", ['GET orders']],
            'constant' => ["api.get(PATH)", ['GET orders/all']],
            'variable at the start' => ['api.get(`${GEO_URL}/json`)', ['GET {*}/json']],
            'constant with the name of a parameter' => ["api.get(PATH);\n}\nfunction other(PATH: string) {\n  return api.get(PATH)", []],
            'parameter beside a function type' => ["api.get(PATH);\n}\nfunction other(PATH: string, done: () => void) {\n  return api.get(PATH)", []],
            'unknown variable' => ['api.get(path)', []],
            'only a variable in a template' => ['api.get(`${path}`)', []],
            'commented' => ["1; // api.get('orders')", []],
            'inside a string' => ["\"api.get('orders')\"", []],
            'absolute url is recorded by the url rule' => ["api.get('https://other.test/x')", []],
            'another method' => ["api.interceptors.request.use('orders')", []],
        ];
    }

    /** @param string[] $expected */
    #[DataProvider('arguments')]
    public function test_the_path_of_the_call(string $code, array $expected): void
    {
        $this->assertSame($expected, $this->calls([
            'src/lib/api.ts' => self::ENV_CLIENT,
            'src/a.ts' => "import { api } from './lib/api';\nconst PATH = 'orders/all';\nexport function load() {\n  return {$code};\n}\n",
        ]));
    }

    public function test_the_call_has_its_line_method_client_and_the_variable_of_the_base(): void
    {
        $this->write(['src/lib/api.ts' => self::ENV_CLIENT, 'src/a.ts' => "import { api } from './lib/api';\n\nexport function load() {\n  return api.post('orders/');\n}\n"]);
        $file = $this->root . '/src/a.ts';
        $flow = new Flow([new Node('src.a', 'load', $file, 3, 'typescript', ['endLine' => 5], Node::TYPE_FUNCTION)], []);

        $call = $this->clientCalls((new IntegrationDetector())->detect($flow, $this->root, $this->files()))[0];

        $this->assertSame([4, $flow->nodes()[0]->id()], [$call['fromLine'], $call['fromNode']]);
        $this->assertSame(
            ['scheme' => '', 'host' => '', 'port' => 0, 'path' => '/orders/', 'query' => '', 'kind' => 'http', 'httpMethod' => 'POST', 'client' => 'src/lib/api.ts#api', 'baseUrl' => 'env', 'baseUrlKeys' => ['VITE_API_URL']],
            $call['metadata']
        );
    }

    public function test_the_key_in_the_base_url_is_not_copied_to_the_call(): void
    {
        $this->write(['src/a.ts' => "import axios from 'axios';\nconst api = axios.create({ baseURL: 'https://geo.test/json/?key=abc' });\nexport const load = () => api.get('ip');\n"]);

        $call = $this->clientCalls((new IntegrationDetector())->detect(new Flow([], []), $this->root, $this->files()))[0];

        $this->assertStringNotContainsString('abc', (string) json_encode($call));
        $this->assertSame('https://geo.test/json/ip', $call['target']);
    }

    /** @return array<string, array{string, string}> base expression => variables */
    public static function environmentBases(): array
    {
        return [
            'with a fallback' => ["const client = axios.create({ baseURL: process.env.API_URL ?? '/api/' });", 'API_URL'],
            'choice of two' => ["const URL = import.meta.env.MODE === 'PROD' ? import.meta.env.URL_A : import.meta.env.URL_B;\nconst client = axios.create({ baseURL: URL });", 'MODE,URL_A,URL_B'],
            'function' => ["function base(): string {\n  if (x) { return import.meta.env.URL_A; }\n  return import.meta.env.URL_B;\n}\nconst client = axios.create({ baseURL: base() });", 'URL_A,URL_B'],
            'operator at the end of the line' => ["const URL = import.meta.env.URL_A ||\n  import.meta.env.URL_B;\nconst client = axios.create({ baseURL: URL });", 'URL_A,URL_B'],
            'imported settings' => ["import { env } from './env';\nconst client = axios.create({ baseURL: env.apiUrl });", 'API_URL'],
        ];
    }

    #[DataProvider('environmentBases')]
    public function test_the_variables_of_the_base_url(string $code, string $keys): void
    {
        $this->write([
            'src/env.ts' => "export const env = {\n  other: import.meta.env.OTHER,\n  apiUrl: import.meta.env.API_URL || '/api/v1',\n} as const;\n",
            'src/a.ts' => "import axios from 'axios';\n{$code}\nexport const load = () => client.get('orders');\n",
        ]);

        $call = $this->clientCalls((new IntegrationDetector())->detect(new Flow([], []), $this->root, $this->files()))[0];

        $this->assertSame($keys, implode(',', $call['metadata']['baseUrlKeys']));
        $this->assertSame('', $call['metadata']['host']);
    }

    public function test_a_path_that_starts_with_a_variable_has_no_host_and_no_service(): void
    {
        $edges = $this->map("VITE_API_URL=http://shop.test\n", [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /orders/', 'GET /{any}/json']), [], ['shop.test'])], "export const d = () => api.get(`\${GEO}/json`);\n");

        $this->assertSame(['{*}/json', '', 'unknown', null, null], [$edges[3]['target'], $edges[3]['metadata']['host'], $edges[3]['metadata']['baseUrl'], $edges[3]['toService'], $edges[3]['toNode']]);
        $this->assertSame('shop', $edges[0]['toService']);
    }

    public function test_the_literal_fallback_of_the_variable_gives_the_host(): void
    {
        $this->write(['src/a.ts' => "import axios from 'axios';\nconst api = axios.create({ baseURL: import.meta.env.API_URL || 'https://geo.test/v1?key=abc' });\nexport const load = () => api.get('orders');\n"]);

        $call = $this->clientCalls((new IntegrationDetector())->detect(new Flow([], []), $this->root, $this->files()))[0];

        $this->assertSame(['geo.test', 'env'], [$call['metadata']['host'], $call['metadata']['baseUrl']]);
        $this->assertStringNotContainsString('abc', (string) json_encode($call));
    }

    public function test_a_development_address_beside_the_variable_is_not_the_host(): void
    {
        $this->write(['src/a.ts' => "import axios from 'axios';\nconst api = axios.create({ baseURL: import.meta.env.API_URL || 'http://localhost:8000' });\nexport const load = () => api.get('orders');\n"]);

        $this->assertSame('', $this->clientCalls((new IntegrationDetector())->detect(new Flow([], []), $this->root, $this->files()))[0]['metadata']['host']);
    }

    public function test_an_undecided_prefix_gives_no_handler_even_for_a_route_without_prefix(): void
    {
        $edges = $this->map("VITE_API_URL=http://shop.test/api\n", [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /orders/', 'POST /api/orders/']), [], ['shop.test'])]);

        $this->assertSame(['shop', null], [$edges[0]['toService'], $edges[0]['toNode']]);
    }

    public function test_the_inference_is_visible_in_the_service_edge_and_in_the_external_callers(): void
    {
        $this->map(null, [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /api/orders/', 'GET /api/orders/{id}']), [])]);

        $this->assertSame([['from' => 'front', 'to' => 'shop', 'type' => 'http', 'count' => 3, 'inferred' => true]], $this->appmap['serviceEdges']);
        $callers = ExternalCallers::fromAppMap($this->appmap, $this->root . '/shop');
        $this->assertSame([true, true], array_column($callers, 'inferred'));
    }

    public function test_an_example_value_of_the_variable_gives_the_host(): void
    {
        $edges = $this->map("VITE_API_URL=http://shop.test:8080/api\n", [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /api/orders/']), [], ['shop.test'])]);

        $this->assertSame(['shop', 'python:shop::r0', 'shop.test'], [$edges[0]['toService'], $edges[0]['toNode'], $edges[0]['metadata']['host']]);
        $this->assertArrayNotHasKey('toServiceBy', $edges[0]['metadata']);
        $this->assertSame('routes', $edges[0]['metadata']['toNodeBy']);
        $this->assertArrayNotHasKey('inferred', $this->appmap['serviceEdges'][0]);
    }

    public function test_the_routes_give_the_service_when_the_host_is_unknown(): void
    {
        $edges = $this->map(null, [
            new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /api/orders/', 'GET /api/orders/{id}', 'GET /login']), []),
            new ServiceInfo('other', $this->root . '/none', $this->routes(['POST /orders/', 'GET /customers']), []),
        ]);

        $this->assertSame(['shop', 'shop', 'shop'], array_column($edges, 'toService'));
        $this->assertSame(['python:shop::r0', 'python:shop::r1', null], array_column($edges, 'toNode'));
        $this->assertSame(['routes', 'routes', 'routes'], array_map(static fn(array $e): string => $e['metadata']['toServiceBy'], $edges));
        $this->assertSame('', $edges[0]['metadata']['host']);
    }

    public function test_two_services_with_the_same_routes_give_no_service(): void
    {
        $routes = ['POST /api/orders/', 'GET /api/orders/{id}'];
        $edges = $this->map(null, [
            new ServiceInfo('shop', $this->root . '/none', $this->routes($routes), []),
            new ServiceInfo('copy', $this->root . '/none', $this->routes($routes), []),
        ]);

        $this->assertSame([null, null, null], array_column($edges, 'toService'));
        $this->assertSame([null, null, null], array_column($edges, 'toNode'));
    }

    public function test_the_same_route_under_two_prefixes_gives_no_handler(): void
    {
        $edges = $this->map("VITE_API_URL=http://shop.test\n", [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /v1/orders/', 'POST /v2/orders/']), [], ['shop.test'])]);

        $this->assertSame(['shop', null], [$edges[0]['toService'], $edges[0]['toNode']]);
    }

    public function test_one_matching_route_is_not_enough(): void
    {
        $edges = $this->map(null, [new ServiceInfo('shop', $this->root . '/none', $this->routes(['POST /api/orders/', 'GET /login']), [])]);

        $this->assertSame([null, null, null], array_column($edges, 'toService'));
    }

    /**
     * @param ServiceInfo[] $services
     * @return array<int, array<string, mixed>> edges of the client calls of the front service
     */
    private function map(?string $envExample, array $services, string $extraCalls = ''): array
    {
        $this->write(['front/src/lib/api.ts' => self::ENV_CLIENT, 'front/src/a.ts' => "import { api } from './lib/api';\nexport const a = () => api.post('orders/');\nexport const b = () => api.get(`orders/\${id}`);\nexport const c = () => api.get('reports/daily');\n" . $extraCalls]);
        $files = $this->files();
        if ($envExample !== null) {
            file_put_contents($this->root . '/front/.env.example', $envExample);
        }

        $this->appmap = (new ApplicationMapBuilder())->build([new ServiceInfo('front', $this->root . '/front', new Flow([], []), $files), ...$services]);

        return $this->clientCalls($this->appmap['integrationEdges']);
    }

    /** @param string[] $routes `METHOD /path` */
    private function routes(array $routes): Flow
    {
        $nodes = [];
        foreach ($routes as $i => $route) {
            [$method, $path] = explode(' ', $route);
            $nodes[] = new Node('shop', 'r' . $i, __FILE__, 1, 'python', ['http_method' => $method, 'http_path' => $path]);
        }

        return new Flow($nodes, []);
    }

    /**
     * @param array<string, string> $files
     * @return string[]
     */
    private function calls(array $files): array
    {
        $this->write($files);

        return array_map(
            static fn(array $call): string => $call['metadata']['httpMethod'] . ' ' . $call['target'],
            $this->clientCalls((new IntegrationDetector())->detect(new Flow([], []), $this->root, $this->files()))
        );
    }

    /**
     * @param array<int, mixed> $calls
     * @return array<int, array<string, mixed>>
     */
    private function clientCalls(array $calls): array
    {
        $calls = array_map(static fn($c): array => is_array($c) ? $c : $c->toArray(), $calls);

        return array_values(array_filter($calls, static fn(array $c): bool => isset($c['metadata']['client'])));
    }

    /** @param array<string, string> $files */
    private function write(array $files): void
    {
        foreach ($files as $path => $content) {
            $dir = dirname($this->root . '/' . $path);
            if (!is_dir($dir)) {
                mkdir($dir, 0777, true);
            }
            file_put_contents($this->root . '/' . $path, $content);
        }
    }

    /** @return string[] */
    private function files(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            $files[] = $file->getPathname();
        }
        sort($files);

        return $files;
    }
}
