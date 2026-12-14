import requests


def poll_results(question_id):
    return requests.get("http://django-svc/polls/42/results/")


def archive():
    return requests.get("http://django-svc/api/v1/articles/2024/")


def user(user_id):
    return requests.get("http://express-svc/api/users/42")
