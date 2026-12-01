from django.urls import include, path, re_path

from api import views as api_views

urlpatterns = [
    path('polls/', include('polls.urls')),
    re_path(r'^api/v1/', include('api.urls')),
    path('health/', api_views.health),
    # path('legacy/', api_views.legacy),
]
