<?php

namespace App\Plugins;

use RuntimeException;

class RegisterNavigationItem
{
    public const string CONFIG_KEY = 'plugins.navigation_items';

    public function __construct(
        public string $name,
        public string $label = '',
        public string $url = '',
        public string $icon = '',
        public int $order = 950,
        private string $location = 'main',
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

    public function url(string $url): self
    {
        $this->url = $url;

        return $this;
    }

    public function icon(string $icon): self
    {
        $this->icon = $icon;

        return $this;
    }

    public function order(int $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function server(): self
    {
        $this->location = 'server';

        return $this;
    }

    public function site(): self
    {
        $this->location = 'site';

        return $this;
    }

    public function register(): void
    {
        if ($this->order < 0 || $this->order > 950) {
            throw new RuntimeException("Navigation item '{$this->name}' must have an order between 0 and 950");
        }

        $items = self::get();

        if (isset($items[$this->name])) {
            throw new RuntimeException("Navigation item '{$this->name}' already exists");
        }

        $items[$this->name] = [
            'name' => $this->name,
            'label' => $this->label,
            'url' => $this->url,
            'icon' => $this->icon,
            'order' => $this->order,
            'location' => $this->location,
        ];

        config([self::CONFIG_KEY => $items]);
    }

    /**
     * @return array<string, array{name: string, label: string, url: string, icon: string, order: int, location: string}>
     */
    public static function get(): array
    {
        return config(self::CONFIG_KEY) ?? [];
    }
}
