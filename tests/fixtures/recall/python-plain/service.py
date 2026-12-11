from helpers import clean
from models import Repo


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
