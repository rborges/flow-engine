from dataclasses import dataclass


class Account:
    def close(self):
        return 1


class Accounts:
    def find(self, key) -> "Account | None":
        return None

    def search(self, key):
        return None


@dataclass
class Receipt:
    total: int
