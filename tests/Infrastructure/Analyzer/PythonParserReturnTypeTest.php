<?php

declare(strict_types=1);

namespace Tests\Infrastructure\Analyzer;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Domain\Flow\UnresolvedCall;
use FlowEngine\Infrastructure\Analyzer\PythonParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** `user = self.repo.find(); user.save()`: the annotated return of `find` types `user`. */
final class PythonParserReturnTypeTest extends TestCase
{
    private const MODELS = "class User:\n    def save(self):\n        return 1\n\n\nclass Other:\n    def save(self):\n        return 2\n";

    private const SAVE = 'python:models.User::save';

    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('flow-engine-return-type-', true);
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->root . '/*') ?: []);
        rmdir($this->root);
    }

    /** @return array<string, array{string, bool}> return annotation => whether `user.save()` is resolved */
    public static function annotations(): array
    {
        return [
            'class' => [' -> User', true],
            'optional' => [' -> Optional[User]', true],
            'typing optional' => [' -> typing.Optional[User]', true],
            'or none' => [' -> User | None', true],
            'none or' => [' -> None | User', true],
            'union with none' => [' -> Union[User, None]', true],
            'forward reference' => [' -> "User"', true],
            'optional forward reference' => [" -> Optional['User']", true],
            'no annotation' => ['', false],
            'none' => [' -> None', false],
            'two classes' => [' -> User | Other', false],
            'list' => [' -> list[User]', false],
            'iterator' => [' -> Iterator[User]', false],
            'unknown name' => [' -> Missing', false],
        ];
    }

    #[DataProvider('annotations')]
    public function test_the_return_annotation_types_the_variable(string $annotation, bool $resolved): void
    {
        $result = $this->analyze($annotation, "        user = self.repo.find(1)\n        user.save()\n");

        self::assertSame($resolved ? [self::SAVE] : [], $result['saves']);
        self::assertSame($resolved ? [] : ['save'], $result['unresolved']);
    }

    /** @return array<string, array{string, bool}> body of a method => whether `user.save()` is resolved */
    public static function bodies(): array
    {
        return [
            'awaited' => ["        user = await self.repo.find(1)\n        user.save()\n", true],
            'call over several lines' => ["        user = self.repo.find(\n            1,  # (id\n        )\n        user.save()\n", true],
            'method of the same class' => ["        user = self.own()\n        user.save()\n", true],
            'function of another module' => ["        user = load(1)\n        user.save()\n", true],
            'variable typed by a return' => ["        repo = make_repo()\n        user = repo.find(1)\n        user.save()\n", true],
            'the variable is its own receiver' => ["        user = self.repo.find(1)\n        user = user.save()\n", true],
            'own receiver over several lines' => ["        user = self.repo.find(1)\n        user = convert(\n            user.save(),\n        )\n", true],
            'own receiver of a constructor over several lines' => ["        user = self.repo.find(1)\n        user = Other(\n            user.save(),\n        )\n", true],
            'rebound by a walrus' => ["        user = self.repo.find(1)\n        if (user := other()):\n            user.save()\n", false],
            'rebound by a walrus on another line' => ["        user = self.repo.find(1)\n        if (\n            user := other()\n        ):\n            user.save()\n", false],
            'rebound by a chained assignment' => ["        user = self.repo.find(1)\n        first = user = other()\n        user.save()\n", false],
            'rebound after an attribute' => ["        user = self.repo.find(1)\n        self.last = user = other()\n        user.save()\n", false],
            'inherited method' => ["        user = self.child.find(1)\n        user.save()\n", true],
            'decorated function' => ["        user = cached(1)\n        user.save()\n", true],
            'awaited coroutine function' => ["        user = await connect()\n        user.save()\n", true],
            'coroutine not awaited' => ["        user = connect()\n        user.save()\n", false],
            'parameter with the name of the function' => ["        user = shadow(1)\n        user.save()\n", false],
            'overloads that disagree' => ["        user = overloaded(1)\n        user.save()\n", false],
            'defined again without annotation' => ["        user = again()\n        user.save()\n", false],
            'result of the result' => ["        user = self.repo.find(1).name\n        user.save()\n", false],
            'several lines and an attribute' => ["        user = self.repo.find(\n            1,\n        ).name\n        user.save()\n", false],
            'alternative value' => ["        user = self.repo.find(1) or other()\n        user.save()\n", false],
            'assigned again' => ["        user = self.repo.find(1)\n        user = other()\n        user.save()\n", false],
            'loop variable' => ["        user = self.repo.find(1)\n        for user in users:\n            user.save()\n", false],
        ];
    }

    #[DataProvider('bodies')]
    public function test_the_type_follows_the_assignment(string $body, bool $resolved): void
    {
        $result = $this->analyze(' -> User', $body);

        self::assertSame($resolved ? [self::SAVE] : [], $result['saves']);
    }

    /**
     * The service does not import `User` by that name: the annotation is read where `find` is declared.
     *
     * @return array{saves: string[], unresolved: string[]}
     */
    private function analyze(string $annotation, string $body): array
    {
        $files = [
            'models.py' => self::MODELS,
            'repo.py' => "from models import User, Other\n\n\nclass Repo:\n    def find(self, id){$annotation}:\n        return None\n\n\ndef load(id) -> User:\n    return None\n\n\ndef make_repo() -> Repo:\n    return Repo()\n\n\nclass Child(Repo):\n    pass\n\n\n"
                . "def convert(x) -> Other:\n    return x\n\n\n@lru_cache\ndef cached(id) -> User:\n    return None\n\n\nasync def connect() -> User:\n    return None\n\n\ndef shadow(id) -> User:\n    return None\n\n\n"
                . "@overload\ndef overloaded(id: int) -> Other: ...\n@overload\ndef overloaded(id: str) -> User: ...\ndef overloaded(id):\n    return id\n\n\ndef again() -> User:\n    return None\n\n\ndef again():\n    return None\n",
            'service.py' => "from models import Other, User as Account\nfrom repo import Child, Repo, again, cached, connect, convert, load, make_repo, overloaded, shadow\n\n\nclass Service:\n    def __init__(self, repo: Repo, child: Child):\n        self.repo = repo\n        self.child = child\n\n    def own(self) -> \"Account\":\n        return None\n\n    async def run(self, users, other, shadow):\n" . $body,
        ];
        $paths = [];
        foreach ($files as $name => $source) {
            file_put_contents($paths[] = $this->root . '/' . $name, $source);
        }
        $parser = new PythonParser(new DefaultNodeFactory(), $this->root);
        $parser->restrictToProjectFiles($paths);
        $result = $parser->parse($this->root . '/service.py');

        return [
            'saves' => array_values(array_map(static fn(Edge $e): string => $e->to(), array_filter($result['edges'], static fn(Edge $e): bool => $e->method() === 'save'))),
            'unresolved' => array_values(array_map(static fn(UnresolvedCall $c): string => $c->toArray()['method'], array_filter($result['unresolved'], static fn(UnresolvedCall $c): bool => $c->toArray()['method'] === 'save'))),
        ];
    }
}
