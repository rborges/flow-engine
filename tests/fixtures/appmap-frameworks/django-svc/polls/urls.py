from django.urls import path

from . import views
from .views import ResultsView

urlpatterns = [
    path('', views.index, name='index'),
    path('<int:question_id>/', views.detail, name='detail'),
    path('<int:pk>/results/', ResultsView.as_view(), name='results'),
    path('<slug>/vote/', lambda request, slug: None),
]
