from accounts import Accounts


class Billing:
    def __init__(self, accounts: Accounts):
        self.accounts = accounts

    def finish(self, key):
        account = self.accounts.find(key)
        return account.close()

    def finish_untyped(self, key):
        account = self.accounts.search(key)
        return account.close()
