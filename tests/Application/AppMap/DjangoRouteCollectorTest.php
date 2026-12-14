<?php

namespace Tests\Application\AppMap;

use FlowEngine\Application\AppMap\DjangoRouteCollector;
use FlowEngine\Bootstrap\CatalogServiceBuilder;
use PHPUnit\Framework\TestCase;

final class DjangoRouteCollectorTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'flow-engine-django-' . uniqid('', true);
        mkdir($this->root, 0777, true);
        file_put_contents($this->root . '/flow-engine.json', (string) json_encode([
            'version' => '1.0',
            'context' => ['type' => 'python'],
            'scan' => ['include' => ['project'], 'extensions' => ['py']],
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

    public function test_root_urlconf_includes_compose_prefixes_and_resolve_views(): void
    {
        $this->write('project/site/settings.py', "ROOT_URLCONF = 'site.urls'\n");
        $this->write('project/tests/settings.py', "ROOT_URLCONF = 'legacy.urls'\n");
        $this->write('project/site/urls.py', <<<'PY'
            from django.contrib import admin
            from django.urls import include, path

            urlpatterns = [
                path('admin/', admin.site.urls),
                path('shop/', include('shop.urls')),
                # path('old/', include('legacy.urls')),
            ]
            PY);
        $this->write('project/shop/urls.py', <<<'PY'
            from django.urls import path

            from . import views
            from .views import OrderView, checkout as pay

            urlpatterns = [
                path('', views.home),
                path('orders/<int:order_id>/', OrderView.as_view(), name='order'),
                path('pay/<slug:token>/', pay),
                path('inline/', lambda request: None),
                path('generic/', views.Listing.as_view()),
            ]
            PY);
        $this->write('project/shop/views.py', <<<'PY'
            def home(request):
                return None


            def checkout(request, token):
                return None


            class OrderView(View):
                def get(self, request, order_id):
                    return None

                def delete(self, request, order_id):
                    return None

                def helper(self):
                    return None


            class Listing(ListView):
                model = None
            PY);
        $this->write('project/legacy/urls.py', "from . import views\nurlpatterns = [path('x/', views.x)]\n");
        $this->write('project/legacy/views.py', "def x(request):\n    return None\n");

        self::assertSame([
            ['method' => 'ANY', 'path' => '/shop/', 'handler' => 'python:project.shop.views::home'],
            ['method' => 'GET', 'path' => '/shop/orders/{order_id}/', 'handler' => 'python:project.shop.views.OrderView::get'],
            ['method' => 'DELETE', 'path' => '/shop/orders/{order_id}/', 'handler' => 'python:project.shop.views.OrderView::delete'],
            ['method' => 'ANY', 'path' => '/shop/pay/{token}/', 'handler' => 'python:project.shop.views::checkout'],
        ], $this->collect());
    }

    public function test_regex_routes_and_included_module_references_without_root_urlconf(): void
    {
        $this->write('project/urls.py', <<<'PY'
            from django.conf.urls import include, url
            from django.urls import re_path

            from api import urls as api_urls
            import api.views

            urlpatterns = [
                url(r'^api/', include(api_urls)),
                re_path(r'^v2/', include([
                    re_path(r'^ping/$', api.views.ping),
                ])),
                re_path(r'^any/(\d+)/(?P<slug>[\w-]+)/$', api.views.ping),
                re_path(r'^either/(a|b)/$', api.views.ping),
                re_path(r'^opt/(?:x)?$', api.views.ping),
            ]
            PY);
        $this->write('project/api/urls.py', <<<'PY'
            from django.conf.urls import url

            from .views import ItemViewSet, archive

            urlpatterns = [
                url(r'^archive/(?P<year>[0-9]{4})/(?P<month>[0-9]{2})/$', archive),
                url(r'^items/$', ItemViewSet.as_view(actions={'get': 'list', 'post': 'create', 'put': 'missing'})),
            ]
            PY);
        $this->write('project/api/views.py', <<<'PY'
            def ping(request):
                return None


            def archive(request, year, month):
                return None


            class ItemViewSet:
                def list(self, request):
                    return None

                def create(self, request):
                    return None
            PY);

        self::assertSame([
            ['method' => 'ANY', 'path' => '/api/archive/{year}/{month}/', 'handler' => 'python:project.api.views::archive'],
            ['method' => 'GET', 'path' => '/api/items/', 'handler' => 'python:project.api.views.ItemViewSet::list'],
            ['method' => 'POST', 'path' => '/api/items/', 'handler' => 'python:project.api.views.ItemViewSet::create'],
            ['method' => 'ANY', 'path' => '/v2/ping/', 'handler' => 'python:project.api.views::ping'],
            ['method' => 'ANY', 'path' => '/any/{param}/{slug}/', 'handler' => 'python:project.api.views::ping'],
            ['method' => 'ANY', 'path' => '/either/{param}/', 'handler' => 'python:project.api.views::ping'],
        ], $this->collect());
    }

    public function test_include_cycle_and_project_without_urls(): void
    {
        $this->write('project/views.py', "def a(request):\n    return None\n");
        self::assertSame([], $this->collect());

        $this->write('project/urls.py', "from django.urls import include, path\nfrom . import views\nurlpatterns = [path('a/', views.a), path('b/', include('project.more'))]\n");
        $this->write('project/more.py', "from django.urls import include, path\nurlpatterns = [path('again/', include('project.more'))]\n");

        self::assertSame([['method' => 'ANY', 'path' => '/a/', 'handler' => 'python:project.views::a']], $this->collect());
    }

    /**
     * @return array<int, array{method: string, path: string, handler: string}>
     */
    private function collect(): array
    {
        $service = (new CatalogServiceBuilder())->buildFromEntries([
            ['path' => $this->root, 'name' => 'django', 'hostnames' => [], 'contractEndpoints' => null],
        ])[0];
        self::assertNull($service->error);

        return (new DjangoRouteCollector())->collect($service->root, $service->files, $service->flow);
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
