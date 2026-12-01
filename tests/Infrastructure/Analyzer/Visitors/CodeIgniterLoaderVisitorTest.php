<?php

namespace Tests\Infrastructure\Analyzer\Visitors;

use FlowEngine\Domain\Flow\DefaultNodeFactory;
use FlowEngine\Domain\Flow\Edge;
use FlowEngine\Infrastructure\Analyzer\AstParser;
use FlowEngine\Infrastructure\Analyzer\Visitors\CodeIgniterLoaderVisitor;
use PHPUnit\Framework\TestCase;

final class CodeIgniterLoaderVisitorTest extends TestCase
{
    public function test_library_and_model_become_properties_of_the_loaded_class(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function index() {
        $this->mailer->send();
        $this->user_model->find(1);
    }
    public function __construct() {
        $this->load->library("mailer");
        $this->load->model("admin/user_model");
    }
}');

        $this->assertSame([
            'Welcome::index -> Mailer::send',
            'Welcome::index -> User_model::find',
        ], $edges);
    }

    public function test_alias_arguments_name_the_property(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function index() {
        $this->load->library("mailer", ["smtp" => true], "mail");
        $this->load->model("user_model", "users");
        $this->mail->send();
        $this->users->find(1);
        $this->mailer->send();
    }
}');

        $this->assertSame([
            'Welcome::index -> Mailer::send',
            'Welcome::index -> User_model::find',
        ], $edges);
    }

    public function test_batch_form_with_and_without_alias(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function index() {
        $this->load->library(["cart", "mailer" => "mail"]);
        $this->load->model(["user_model"]);
        $this->cart->total();
        $this->mail->send();
        $this->user_model->find(1);
    }
}');

        $this->assertSame([
            'Welcome::index -> Cart::total',
            'Welcome::index -> Mailer::send',
            'Welcome::index -> User_model::find',
        ], $edges);
    }

    public function test_follows_property_copied_into_another_property(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function notify() {
        $this->last->send();
    }
    public function __construct() {
        $this->last = $this->channel;
        $this->channel = $this->mailer;
        $this->load->library("mailer");
    }
}');

        $this->assertSame(['Welcome::notify -> Mailer::send'], $edges);
    }

    public function test_ignores_load_calls_outside_this_and_typed_properties_win(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function __construct(private Notifier $mailer) {
        $this->load->library("mailer");
        $other->load->library("cart");
        $this->loader->model("user_model");
    }
    public function index() {
        $this->mailer->send();
        $this->cart->total();
        $this->user_model->find(1);
    }
}');

        $this->assertSame([], $edges);
    }

    public function test_loaded_properties_do_not_leak_into_the_next_class(): void
    {
        $edges = $this->loadedCalls('
class Welcome extends CI_Controller {
    public function __construct() { $this->load->library("mailer"); }
}
class Other {
    public function run() { $this->mailer->send(); }
}');

        $this->assertSame([], $edges);
    }

    /**
     * @return string[]
     */
    private function loadedCalls(string $classCode): array
    {
        $base = tempnam(sys_get_temp_dir(), 'flow_ci_');
        $file = $base . '.php';
        file_put_contents($file, "<?php\n" . $classCode . "\n");

        try {
            $result = (new AstParser(new DefaultNodeFactory()))->parse($file);
        } finally {
            @unlink($file);
            @unlink($base);
        }

        return array_values(array_map(
            static fn(Edge $e): string => $e->from() . ' -> ' . $e->to(),
            array_filter(
                $result['edges'],
                static fn(Edge $e): bool => $e->type() === CodeIgniterLoaderVisitor::PENDING_EDGE_TYPE
            )
        ));
    }
}
