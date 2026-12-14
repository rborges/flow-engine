import pkg
from helpers import clean
from models import Repo
from pkg import Catalog


def register(name):
    Repo().save()
    return clean(name)


def apply(callback):
    return callback()


class Runner:
    def run(self):
        return apply(self.finish)

    def finish(self):
        return 1


def process(client):
    return client.save()


def sweep(repo: Repo, items):
    for repo in items:
        repo.save()


def make():
    return pkg.Catalog().build()


def make_direct():
    return Catalog().pack()
