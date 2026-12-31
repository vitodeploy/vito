<?php

namespace App\Plugins;

use App\DTOs\DynamicForm;
use RuntimeException;

class RegisterMailProvider
{
    public function __construct(
        private string $name,
        private string $label = '',
        private string $handler = '',
        private ?DynamicForm $form = null,
    ) {}

    public static function make(string $name): self
    {
        return new self($name);
    }

    public function label(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function handler(string $handler): self
    {
        $this->handler = $handler;

        return $this;
    }

    public function form(DynamicForm $form): self
    {
        $this->form = $form;

        return $this;
    }

    /**
     * @throws RuntimeException
     */
    public function register(): void
    {
        $providers = config('mail-provider.providers');

        if (isset($providers[$this->name])) {
            throw new RuntimeException("Mail provider '{$this->name}' already exists");
        }

        $providers[$this->name] = [
            'label' => $this->label,
            'handler' => $this->handler,
            'form' => $this->form ? $this->form->toArray() : [],
        ];

        config(['mail-provider.providers' => $providers]);
    }
}
