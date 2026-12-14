from django.views import View


def index(request):
    return None


def detail(request, question_id):
    return None


class ResultsView(View):
    def get(self, request, pk):
        return None

    def post(self, request, pk):
        return None
