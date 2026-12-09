<?php

namespace Tests\Application\AppMap;

use FlowEngine\Application\AppMap\ApplicationMapBuilder;
use FlowEngine\Application\AppMap\GitRevisionReader;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\TestCase;

final class AppMapFrameworkEndpointsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/appmap-frameworks';

    public function test_django_and_express_endpoints_resolve_to_node_of_callers(): void
    {
        $services = (new CatalogServiceBuilder())->buildServices(self::FIXTURE . '/flow-services.json');
        $map = (new ApplicationMapBuilder(revisions: GitRevisionReader::disabled()))->build($services);

        $endpoints = [];
        foreach ($map['services'] as $service) {
            foreach ($service['endpoints'] as $endpoint) {
                $endpoints[$service['name']][] = $endpoint['method'] . ' ' . $endpoint['path'] . ' ' . $endpoint['handler'];
            }
        }
        self::assertSame([
            'django-svc' => [
                'GET /api/v1/articles/ python:api.views.ArticleViewSet::list',
                'POST /api/v1/articles/ python:api.views.ArticleViewSet::create',
                'ANY /api/v1/articles/{year}/ python:api.views::article_archive',
                'ANY /health/ python:api.views::health',
                'ANY /polls/ python:polls.views::index',
                'GET /polls/{pk}/results/ python:polls.views.ResultsView::get',
                'POST /polls/{pk}/results/ python:polls.views.ResultsView::post',
                'ANY /polls/{question_id}/ python:polls.views::detail',
            ],
            'express-svc' => [
                'GET /api/users javascript:src.controllers.users::list',
                'GET /api/users/{id} javascript:src.controllers.users::show',
                'DELETE /api/users/{id} javascript:src.controllers.users::remove',
                'GET /ping javascript:src.controllers.health::ping',
            ],
        ], $endpoints);

        $edges = [];
        foreach ($map['integrationEdges'] as $edge) {
            $edges[$edge['fromNode']] = [$edge['toService'], $edge['toNode']];
        }
        self::assertSame([
            'python:src.client::poll_results' => ['django-svc', 'python:polls.views.ResultsView::get'],
            'python:src.client::archive' => ['django-svc', 'python:api.views::article_archive'],
            'python:src.client::user' => ['express-svc', 'javascript:src.controllers.users::show'],
        ], $edges);

        $payload = json_decode((string) json_encode(['status' => 'ok', 'appmap' => $map]), false, 512, JSON_THROW_ON_ERROR);
        $schema = (string) file_get_contents(__DIR__ . '/../../../appmap-output.schema.v2.json');
        self::assertTrue((new Validator())->validate($payload, $schema)->isValid());
    }
}
