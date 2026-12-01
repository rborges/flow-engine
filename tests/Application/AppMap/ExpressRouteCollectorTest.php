<?php

namespace Tests\Application\AppMap;

use FlowEngine\Application\AppMap\ExpressRouteCollector;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use PHPUnit\Framework\TestCase;

final class ExpressRouteCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flow-engine-express-' . uniqid('', true);
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/flow-engine.json', (string) json_encode([
            'version' => '1.0',
            'context' => ['type' => 'typescript'],
            'scan' => ['include' => ['src'], 'extensions' => ['ts', 'js']],
        ]));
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

    public function test_esm_app_mounts_imported_routers_and_resolves_named_handlers(): void
    {
        $this->write('src/server.ts', <<<'TS'
            import express from 'express';
            import orders from './routes/orders.routes.js';
            import { adminRouter } from './routes/admin';
            import { health } from './handlers';
            import status from './status';

            const app = express();
            app.get('/health', health);
            app.get('/status', status);
            app.use('/api/orders', orders);
            app.use('/admin', authenticate, adminRouter);
            app.listen(3000);
            TS);
        $this->write('src/handlers.ts', <<<'TS'
            export function health(req: Request, res: Response) {
              res.send('ok');
            }
            TS);
        $this->write('src/status.ts', <<<'TS'
            export default function status(req, res) {
              res.send('up');
            }
            TS);
        $this->write('src/routes/orders.routes.ts', <<<'TS'
            import { Router } from 'express';
            import * as orders from '../controllers/orders';
            import { OrdersController } from '../controllers/OrdersController';

            const router = Router();

            router.get('/', orders.list);
            router.post('/', OrdersController.create);
            router.route('/:id/items/:itemId?')
              .get(orders.items)
              .all(orders.fallback);

            export default router;
            TS);
        $this->write('src/routes/admin.ts', <<<'TS'
            import express from 'express';
            export const adminRouter = express.Router();
            adminRouter.delete('/cache', clearCache);

            function clearCache(req, res) {
              res.sendStatus(204);
            }
            TS);
        $this->write('src/controllers/orders.ts', <<<'TS'
            export const list = async (req, res) => {
              res.json([]);
            };

            export function items(req, res) {
              res.json([]);
            }

            export function fallback(req, res) {
              res.sendStatus(405);
            }
            TS);
        $this->write('src/controllers/OrdersController.ts', <<<'TS'
            export class OrdersController {
              static create(req, res) {
                res.sendStatus(201);
              }
            }
            TS);

        self::assertSame([
            ['method' => 'GET', 'path' => '/health', 'handler' => 'typescript:src.handlers::health'],
            ['method' => 'GET', 'path' => '/status', 'handler' => 'typescript:src.status::status'],
            ['method' => 'GET', 'path' => '/api/orders', 'handler' => 'typescript:src.controllers.orders::list'],
            ['method' => 'POST', 'path' => '/api/orders', 'handler' => 'typescript:src.controllers.OrdersController.OrdersController::create'],
            ['method' => 'GET', 'path' => '/api/orders/{id}/items/{itemId?}', 'handler' => 'typescript:src.controllers.orders::items'],
            ['method' => 'ANY', 'path' => '/api/orders/{id}/items/{itemId?}', 'handler' => 'typescript:src.controllers.orders::fallback'],
            ['method' => 'DELETE', 'path' => '/admin/cache', 'handler' => 'typescript:src.routes.admin::clearCache'],
        ], $this->collect());
    }

    public function test_commonjs_same_file_router_and_what_is_left_out(): void
    {
        $this->write('src/app.js', <<<'JS'
            const app = require('express')();
            const router = require('express').Router();
            const axios = require('axios');
            const { list } = require('./users');

            router.get('/users', list);
            router.get('/users/:id', (req, res) => res.json({}));
            router.post('/users', asyncHandler(list));
            router.get('/files/*', list);
            router.get(`/tpl/${version}`, list);
            // router.get('/commented', list);
            /* router.get('/block', list); */
            const label = "router.get('/in-string', list)";
            axios.get('/not-a-route', list);
            app.use(router);
            app.use('/v1', require('./v1'));
            app.use('/teams/:teamId', require('./members'));
            app.use(['/a', '/b'], require('./v1'));
            app.get('setting');
            JS);
        $this->write('src/users.js', <<<'JS'
            function list(req, res) {
              res.json([]);
            }
            module.exports = { list };
            JS);
        $this->write('src/v1.js', <<<'JS'
            const express = require('express');
            const v1 = express.Router();
            v1.put('/users/:id', update);
            function update(req, res) {}
            module.exports = v1;
            JS);
        $this->write('src/members.js', <<<'JS'
            const { Router } = require('express');
            const members = Router();
            members.get('/members', index);
            function index(req, res) {}
            module.exports = members;
            JS);
        $this->write('src/orphan.js', <<<'JS'
            const express = require('express');
            const lonely = express.Router();
            lonely.get('/never-mounted', handler);
            function handler(req, res) {}
            module.exports = lonely;
            JS);

        self::assertSame([
            ['method' => 'GET', 'path' => '/users', 'handler' => 'javascript:src.users::list'],
            ['method' => 'PUT', 'path' => '/v1/users/{id}', 'handler' => 'javascript:src.v1::update'],
            ['method' => 'GET', 'path' => '/teams/{teamId}/members', 'handler' => 'javascript:src.members::index'],
        ], $this->collect());
    }

    public function test_sub_apps_inherit_the_mount_prefix_and_commented_default_export_is_ignored(): void
    {
        $this->write('src/main.js', <<<'JS'
            const express = require('express');
            const billing = require('./billing');
            const current = require('./current');

            const app = express();
            const admin = express();
            admin.get('/users', listUsers);
            app.use('/admin', admin);
            app.use('/billing', billing);
            app.get('/current', current);
            app.use(app);

            function listUsers(req, res) {}
            JS);
        $this->write('src/billing.js', <<<'JS'
            const express = require('express');
            const billing = express();
            billing.post('/invoices', create);
            function create(req, res) {}
            module.exports = billing;
            JS);
        $this->write('src/current.js', <<<'JS'
            // export default legacy
            function legacy(req, res) {}
            function current(req, res) {}
            export default current;
            JS);

        self::assertSame([
            ['method' => 'GET', 'path' => '/current', 'handler' => 'javascript:src.current::current'],
            ['method' => 'GET', 'path' => '/admin/users', 'handler' => 'javascript:src.main::listUsers'],
            ['method' => 'POST', 'path' => '/billing/invoices', 'handler' => 'javascript:src.billing::create'],
        ], $this->collect());
    }

    /**
     * @return array<int, array{method: string, path: string, handler: string}>
     */
    private function collect(): array
    {
        $service = (new CatalogServiceBuilder())->buildFromEntries([
            ['path' => $this->root, 'name' => 'express', 'hostnames' => [], 'contractEndpoints' => null],
        ])[0];
        self::assertNull($service->error);

        return (new ExpressRouteCollector())->collect($service->root, $service->files, $service->flow);
    }

    private function write(string $path, string $code): void
    {
        $file = $this->root . '/' . $path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0777, true);
        }
        file_put_contents($file, $code . "\n");
    }
}
