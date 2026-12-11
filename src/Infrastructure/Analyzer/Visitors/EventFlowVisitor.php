<?php

namespace FlowEngine\Infrastructure\Analyzer\Visitors;

use PhpParser\Node;

/**
 * Collects Laravel event wiring: where listeners are registered and where events are dispatched.
 *
 * Registrations:
 *   Event::listen(E::class, L::class)          Event::listen(E::class, [L::class, 'method'])
 *   protected $listen = [E::class => [L::class, ...]]   (class named *EventServiceProvider)
 *   handle(E $event) / __invoke(E $event) of a class under a `Listeners` namespace (auto-discovery)
 *
 * Dispatch sites:
 *   event(new E)          E::dispatch(...)          Event::dispatch(new E)
 *   $dispatcher->dispatch(new E)   with $dispatcher typed as an event dispatcher
 *
 * The visitor emits no edge: registration and dispatch are usually in different files. It leaves
 * `EventFacts` per file, which AstParser returns as `events` and
 * `EventListenerEdgeResolver` joins after the whole project was parsed.
 *
 * @internal
 */
final class EventFlowVisitor implements NodeVisitor
{
    private const EVENT_FACADES = ['Illuminate\\Support\\Facades\\Event', 'Event'];

    private const DISPATCHER_TYPES = [
        'illuminate\\contracts\\events\\dispatcher',
        'illuminate\\events\\dispatcher',
        'psr\\eventdispatcher\\eventdispatcherinterface',
        'symfony\\contracts\\eventdispatcher\\eventdispatcherinterface',
        'symfony\\component\\eventdispatcher\\eventdispatcherinterface',
    ];

    private const STATIC_DISPATCH_METHODS = ['dispatch', 'dispatchif', 'dispatchunless'];

    /** @var \WeakMap<VisitorContext, EventFacts> */
    private \WeakMap $facts;

    public function __construct()
    {
        $this->facts = new \WeakMap();
    }

    /**
     * Facts of the file behind `$context`, or an empty array. Hands them over once.
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function collect(VisitorContext $context): array
    {
        $facts = $this->facts[$context] ?? null;
        unset($this->facts[$context]);

        return $facts?->toArray() ?? [];
    }

    public function supports(Node $node): bool
    {
        return $node instanceof Node\Stmt\Class_
            || $node instanceof Node\Stmt\ClassMethod
            || $node instanceof Node\Expr\FuncCall
            || $node instanceof Node\Expr\StaticCall
            || $node instanceof Node\Expr\MethodCall;
    }

    public function enter(Node $node, VisitorContext $context): void
    {
        if ($node instanceof Node\Stmt\Class_) {
            $this->enterClass($node, $context);
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $this->enterMethod($node, $context);
        } elseif ($node instanceof Node\Expr\FuncCall) {
            $this->enterFunctionCall($node, $context);
        } elseif ($node instanceof Node\Expr\StaticCall) {
            $this->enterStaticCall($node, $context);
        } elseif ($node instanceof Node\Expr\MethodCall) {
            $this->enterMethodCall($node, $context);
        }
    }

    public function leave(Node $node, VisitorContext $context): void
    {
        if ($node instanceof Node\Stmt\ClassMethod) {
            $this->facts($context)->parameterTypes = [];
        }
    }

    private function facts(VisitorContext $context): EventFacts
    {
        if (!isset($this->facts[$context])) {
            $this->facts[$context] = new EventFacts();
        }

        return $this->facts[$context];
    }

    // ==========================================
    // Registrations
    // ==========================================

    private function enterClass(Node\Stmt\Class_ $class, VisitorContext $context): void
    {
        $name = $class->name?->toString();
        if ($name === null) {
            return;
        }

        $facts = $this->facts($context);
        $classFqn = $context->resolveFQN($name);

        foreach ($class->getProperties() as $property) {
            if ($property->type !== null) {
                foreach ($property->props as $prop) {
                    $this->rememberPropertyType($facts, $classFqn, $prop->name->toString(), $property->type, $context);
                }
            }
        }
        foreach ($class->getMethods() as $method) {
            if ($method->name->toString() !== '__construct') {
                continue;
            }
            foreach ($method->params as $param) {
                if ($param->flags !== 0 && $param->type !== null && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                    $this->rememberPropertyType($facts, $classFqn, $param->var->name, $param->type, $context);
                }
            }
        }

        if (!$this->isEventServiceProvider($class, $name)) {
            return;
        }

        foreach ($class->getProperties() as $property) {
            foreach ($property->props as $prop) {
                if ($prop->name->toString() === 'listen' && $prop->default instanceof Node\Expr\Array_) {
                    $this->registerListenProperty($prop->default, $facts, $context);
                }
            }
        }
    }

    private function isEventServiceProvider(Node\Stmt\Class_ $class, string $name): bool
    {
        if (str_ends_with($name, 'EventServiceProvider')) {
            return true;
        }

        return $class->extends !== null && str_ends_with($class->extends->toString(), 'EventServiceProvider');
    }

    private function registerListenProperty(Node\Expr\Array_ $listen, EventFacts $facts, VisitorContext $context): void
    {
        foreach ($listen->items as $item) {
            if ($item->key === null) {
                continue;
            }
            $event = $this->eventName($item->key, $context);
            if ($event === null) {
                continue;
            }

            foreach ($this->listenerSpecs($item->value, $context) as [$listener, $method]) {
                $facts->registrations[] = [
                    'event' => $event,
                    'listener' => $listener,
                    'method' => $method,
                    'kind' => 'property',
                    'seq' => $facts->sequence++,
                ];
            }
        }
    }

    /**
     * Listener specs of an array value (`[L1::class, L2::class]`), of a single listener
     * (`L::class`, `'L@method'`) or of a `[L::class, 'method']` pair.
     *
     * @return array<int, array{0: string, 1: ?string}>
     */
    private function listenerSpecs(Node\Expr $value, VisitorContext $context): array
    {
        if ($value instanceof Node\Expr\Array_) {
            $pair = $this->listenerPair($value, $context);
            if ($pair !== null) {
                return [$pair];
            }

            $specs = [];
            foreach ($value->items as $item) {
                array_push($specs, ...$this->listenerSpecs($item->value, $context));
            }

            return $specs;
        }

        $single = $this->singleListener($value, $context);

        return $single === null ? [] : [$single];
    }

    /**
     * @return array{0: string, 1: ?string}|null
     */
    private function listenerPair(Node\Expr\Array_ $array, VisitorContext $context): ?array
    {
        if (count($array->items) !== 2) {
            return null;
        }

        $method = $array->items[1]->value;
        if (
            !$method instanceof Node\Scalar\String_
            || str_contains($method->value, '\\')
            || str_contains($method->value, '@')
        ) {
            return null;
        }

        $class = $this->className($array->items[0]->value, $context);

        return $class === null ? null : [$class, $method->value];
    }

    /**
     * @return array{0: string, 1: ?string}|null
     */
    private function singleListener(Node\Expr $expr, VisitorContext $context): ?array
    {
        if ($expr instanceof Node\Scalar\String_ && str_contains($expr->value, '@')) {
            [$class, $method] = explode('@', $expr->value, 2);
            $class = ltrim($class, '\\');

            return $class !== '' && $method !== '' ? [$class, $method] : null;
        }

        $class = $this->className($expr, $context);

        return $class === null ? null : [$class, null];
    }

    // ==========================================
    // Auto-discovered handlers
    // ==========================================

    private function enterMethod(Node\Stmt\ClassMethod $method, VisitorContext $context): void
    {
        $facts = $this->facts($context);
        foreach ($method->params as $param) {
            if ($param->type !== null && $param->var instanceof Node\Expr\Variable && is_string($param->var->name)) {
                $types = $this->typeNames($param->type, $context);
                if (count($types) === 1) {
                    $facts->parameterTypes[$param->var->name] = $types[0];
                }
            }
        }

        $class = $context->currentClass();
        $name = $method->name->toString();
        if (
            $class === null
            || !$this->isListenerNamespace($context->currentNamespace())
            || !($name === '__invoke' || str_starts_with($name, 'handle'))
            || !$method->isPublic()
            || $method->params === []
            || $method->params[0]->type === null
        ) {
            return;
        }

        foreach ($this->typeNames($method->params[0]->type, $context) as $event) {
            $facts->handlers[] = [
                'event' => $event,
                'listener' => $class,
                'method' => $name,
                'seq' => $facts->sequence++,
            ];
        }
    }

    private function isListenerNamespace(?string $namespace): bool
    {
        return $namespace !== null && in_array('Listeners', explode('\\', $namespace), true);
    }

    // ==========================================
    // Dispatch sites and Event::listen
    // ==========================================

    private function enterFunctionCall(Node\Expr\FuncCall $call, VisitorContext $context): void
    {
        if (!$call->name instanceof Node\Name || strtolower($call->name->getLast()) !== 'event') {
            return;
        }

        $this->recordDispatch($call->args[0] ?? null, $call, $context);
    }

    private function enterStaticCall(Node\Expr\StaticCall $call, VisitorContext $context): void
    {
        if (!$call->class instanceof Node\Name || !$call->name instanceof Node\Identifier) {
            return;
        }

        $class = $context->resolveClass($call->class->toString());
        $method = strtolower($call->name->toString());

        if (in_array($class, self::EVENT_FACADES, true)) {
            if ($method === 'listen') {
                $this->registerListenCall($call, $context);
            } elseif (in_array($method, ['dispatch', 'until', 'fire'], true)) {
                $this->recordDispatch($call->args[0] ?? null, $call, $context);
            }

            return;
        }

        if (in_array($method, self::STATIC_DISPATCH_METHODS, true) && !in_array(strtolower($call->class->toString()), ['self', 'static', 'parent'], true)) {
            $this->recordDispatchOf($class, $call, $context);
        }
    }

    private function enterMethodCall(Node\Expr\MethodCall $call, VisitorContext $context): void
    {
        if (!$call->name instanceof Node\Identifier || !in_array(strtolower($call->name->toString()), ['dispatch', 'fire'], true)) {
            return;
        }

        if (!$this->isEventDispatcher($call->var, $context)) {
            return;
        }

        $this->recordDispatch($call->args[0] ?? null, $call, $context);
    }

    private function registerListenCall(Node\Expr\StaticCall $call, VisitorContext $context): void
    {
        $eventArg = $call->args[0] ?? null;
        $listenerArg = $call->args[1] ?? null;
        if (!$eventArg instanceof Node\Arg || !$listenerArg instanceof Node\Arg) {
            return;
        }

        $event = $this->eventName($eventArg->value, $context);
        if ($event === null) {
            return;
        }

        $facts = $this->facts($context);
        foreach ($this->listenerSpecs($listenerArg->value, $context) as [$listener, $method]) {
            $facts->registrations[] = [
                'event' => $event,
                'listener' => $listener,
                'method' => $method,
                'kind' => 'listen',
                'seq' => $facts->sequence++,
            ];
        }
    }

    private function recordDispatch(mixed $arg, Node $call, VisitorContext $context): void
    {
        if (!$arg instanceof Node\Arg) {
            return;
        }

        $event = $this->dispatchedEvent($arg->value, $context);
        if ($event !== null) {
            $this->recordDispatchOf($event, $call, $context);
        }
    }

    private function recordDispatchOf(string $event, Node $call, VisitorContext $context): void
    {
        $from = $context->currentNodeId();
        if ($from === null) {
            return;
        }

        $this->facts($context)->dispatches[] = [
            'from' => $from,
            'event' => $event,
            'line' => $call->getStartLine(),
        ];
    }

    /**
     * The event a dispatch argument stands for: `new E`, a typed variable or a literal event name.
     */
    private function dispatchedEvent(Node\Expr $expr, VisitorContext $context): ?string
    {
        if ($expr instanceof Node\Expr\New_ && $expr->class instanceof Node\Name) {
            $name = strtolower($expr->class->toString());

            return in_array($name, ['self', 'static', 'parent'], true)
                ? null
                : $context->resolveClass($expr->class->toString());
        }

        if ($expr instanceof Node\Expr\Variable && is_string($expr->name)) {
            return $this->facts($context)->parameterTypes[$expr->name]
                ?? $context->getLocalVariableType($expr->name);
        }

        if ($expr instanceof Node\Scalar\String_) {
            return $this->eventName($expr, $context);
        }

        return null;
    }

    private function isEventDispatcher(Node\Expr $receiver, VisitorContext $context): bool
    {
        $type = null;
        if ($receiver instanceof Node\Expr\Variable && is_string($receiver->name)) {
            $type = $this->facts($context)->parameterTypes[$receiver->name]
                ?? $context->getLocalVariableType($receiver->name);
        } elseif (
            $receiver instanceof Node\Expr\PropertyFetch
            && $receiver->var instanceof Node\Expr\Variable
            && $receiver->var->name === 'this'
            && $receiver->name instanceof Node\Identifier
        ) {
            $class = $context->currentClass();
            $type = ($class !== null ? ($this->facts($context)->propertyTypes[$class][$receiver->name->toString()] ?? null) : null)
                ?? $context->getPropertyType($receiver->name->toString());
        }

        return $type !== null && in_array(strtolower($type), self::DISPATCHER_TYPES, true);
    }

    // ==========================================
    // Name helpers
    // ==========================================

    private function rememberPropertyType(
        EventFacts $facts,
        string $classFqn,
        string $property,
        Node $type,
        VisitorContext $context
    ): void {
        $types = $this->typeNames($type, $context);
        if (count($types) === 1) {
            $facts->propertyTypes[$classFqn][$property] = $types[0];
        }
    }

    /**
     * Class names of a declared type; builtin types and `self`/`static` give none.
     *
     * @return string[]
     */
    private function typeNames(Node $type, VisitorContext $context): array
    {
        if ($type instanceof Node\NullableType) {
            return $this->typeNames($type->type, $context);
        }

        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            $names = [];
            foreach ($type->types as $inner) {
                array_push($names, ...$this->typeNames($inner, $context));
            }

            return $names;
        }

        if ($type instanceof Node\Name) {
            $lower = strtolower($type->toString());

            return in_array($lower, ['self', 'static', 'parent'], true)
                ? []
                : [$context->resolveClass($type->toString())];
        }

        return [];
    }

    /** An event key: `E::class`, a class-name string or a plain event name (`'user.created'`). */
    private function eventName(Node\Expr $expr, VisitorContext $context): ?string
    {
        $class = $this->className($expr, $context);
        if ($class !== null) {
            return $class;
        }

        return $expr instanceof Node\Scalar\String_ && $expr->value !== '' ? ltrim($expr->value, '\\') : null;
    }

    /** `X::class` or a fully-qualified class-name string. */
    private function className(Node\Expr $expr, VisitorContext $context): ?string
    {
        if (
            $expr instanceof Node\Expr\ClassConstFetch
            && $expr->class instanceof Node\Name
            && $expr->name instanceof Node\Identifier
            && strtolower($expr->name->toString()) === 'class'
        ) {
            $name = $expr->class->toString();
            if (in_array(strtolower($name), ['self', 'static', 'parent'], true)) {
                return null;
            }

            return $context->resolveClass($name);
        }

        if ($expr instanceof Node\Scalar\String_ && preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)+$/', $expr->value) === 1) {
            return ltrim($expr->value, '\\');
        }

        return null;
    }
}
