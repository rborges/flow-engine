<?php

namespace FlowEngine\Domain\Flow;

/**
 * Representa uma dependência entre nodes.
 * 
 * Imutável. Value Object.
 * 
 * Tipos de edges:
 * - method_call: Chamada de método ($this->method())
 * - property_access: Acesso a propriedade ($this->property)
 * - static_call: Chamada estática (Class::method())
 * - static_property: Propriedade estática (Class::$property)
 * - function_call: Chamada de função livre (helper())
 * - include: Inclusão de arquivo (require 'x.php')
 * - direct_instantiation: Instanciação direta (new Class())
 * - inherits / trait_usage / interface_implementation: relações estruturais
 * - http_call, model_relationship: relações de framework
 * - via_callable: Referência de método passada como callable
 * - via_interface: chamada a método de interface/abstrato -> cada implementação (sempre inferred)
 */
final class Edge
{
    /** Alvo determinado pelo código (tipo declarado, new, $this). */
    public const RESOLVED = 'resolved';

    /** Alvo deduzido por hierarquia (CHA) ou convenção de framework, sem tipo explícito. */
    public const INFERRED = 'inferred';

    /**
     * Chamada a um método de interface ou abstrato -> implementação que ela pode alcançar.
     * Só evidência de chamador: fica fora de fanIn, fanOut, ciclos e regras de camada.
     */
    public const VIA_INTERFACE = 'via_interface';

    public function __construct(
        private string $fromNodeId,
        private string $toNodeId,
        private string $method,
        private string $type = 'method_call', // Default: backward compatible
        private string $confidence = self::RESOLVED,
        private ?int $line = null
    ) {
        if ($confidence !== self::RESOLVED && $confidence !== self::INFERRED) {
            throw new \InvalidArgumentException(sprintf(
                "Invalid edge confidence '%s'; expected '%s' or '%s'.",
                $confidence,
                self::RESOLVED,
                self::INFERRED
            ));
        }
    }

    /**
     * Nova aresta com outros extremos, preservando method, type e confidence.
     */
    public function withEndpoints(string $from, string $to): self
    {
        return new self($from, $to, $this->method, $this->type, $this->confidence, $this->line);
    }

    /**
     * Linha do ponto de chamada, quando o parser a registra (hoje só nos placeholders `ts_import:`,
     * para que o descarte do placeholder vire UnresolvedCall com origem). Nulo nas demais arestas.
     */
    public function line(): ?int
    {
        return $this->line;
    }

    /**
     * 'resolved' ou 'inferred'.
     *
     * @api
     */
    public function confidence(): string
    {
        return $this->confidence;
    }

    public function isInferred(): bool
    {
        return $this->confidence === self::INFERRED;
    }
    
    /**
     * 
     * @api
     */
    public function from(): string
    {
        return $this->fromNodeId;
    }
    
    /**
     * 
     * @api
     */
    public function to(): string
    {
        return $this->toNodeId;
    }
    
    public function method(): string
    {
        return $this->method;
    }
    
    /**
     * Tipo de dependência.
     * 
     * @api
     * @return string 'method_call'|'property_access'|'static_call'|'static_property'|'trait_usage'|'interface_implementation'
     */
    public function type(): string
    {
        return $this->type;
    }
    
    /**
     * Verifica se é chamada de método.
     * 
     * @api
     */
    public function isMethodCall(): bool
    {
        return $this->type === 'method_call';
    }
    
    /**
     * Verifica se é acesso a propriedade.
     * 
     * @api
     */
    public function isPropertyAccess(): bool
    {
        return $this->type === 'property_access';
    }
    
    /**
     * Verifica se é chamada estática.
     * @api
     */
    public function isStaticCall(): bool
    {
        return $this->type === 'static_call';
    }
    
    /**
     * Verifica se é propriedade estática.
     */
    public function isStaticProperty(): bool
    {
        return $this->type === 'static_property';
    }
    
    /**
     * Verifica se é uso de trait.
     */
    public function isTraitUsage(): bool
    {
        return $this->type === 'trait_usage';
    }
    
    /**
     * Verifica se é implementação de interface.
     */
    public function isInterfaceImplementation(): bool
    {
        return $this->type === 'interface_implementation';
    }

    /**
     * Verifica se é referência de método passada como callable.
     */
    public function isViaCallable(): bool
    {
        return $this->type === 'via_callable';
    }

    /**
     * Verifica se é implementação alcançada por chamada a interface ou método abstrato.
     */
    public function isViaInterface(): bool
    {
        return $this->type === self::VIA_INTERFACE;
    }
}
