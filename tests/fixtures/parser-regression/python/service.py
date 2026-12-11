from helpers import clean_name


def build_user(raw_name: str) -> dict:
    name = clean_name(raw_name)
    return {"name": name}


class UserView:
    def get(self, request):
        return build_user(request.name)

    def helper(self):
        return "ok"


if __name__ == "__main__":
    build_user("demo")

