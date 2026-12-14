from django.conf.urls import url

from .views import ArticleViewSet, article_archive

urlpatterns = [
    url(r'^articles/(?P<year>[0-9]{4})/$', article_archive),
    url(r'^articles/$', ArticleViewSet.as_view({'get': 'list', 'post': 'create'})),
]
