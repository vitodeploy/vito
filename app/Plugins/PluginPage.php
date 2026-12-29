<?php

namespace App\Plugins;

use App\Models\Server;
use App\Models\Site;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class PluginPage implements Responsable
{
    private const string HEAD = <<<'HTML'
        <base target="_top">
        <style>:where(html.dark){color-scheme:dark}</style>
        <script>(() => {
          const vito = parent.document.documentElement;
          const sync = () => document.documentElement.classList.toggle('dark', vito.classList.contains('dark'));
          sync();
          new MutationObserver(sync).observe(vito, { attributeFilter: ['class'] });
          addEventListener('submit', (e) => {
            e.target.getAttribute('action') || e.target.setAttribute('action', document.baseURI);
          }, true);
        })()</script>
        HTML;

    /**
     * @param  array<string, mixed>  $data
     */
    public function __construct(
        private string $view,
        private array $data = [],
        private string $title = 'Plugin',
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public static function make(string $view, array $data = []): self
    {
        return new self($view, $data);
    }

    public function title(string $title): self
    {
        $this->title = $title;

        return $this;
    }

    public function toResponse($request): Response
    {
        /** @var ?Server $server */
        $server = $request->route('server');

        /** @var ?Site $site */
        $site = $request->route('site');

        if ($server !== null) {
            Gate::authorize('view', $server);
        }

        if ($site !== null) {
            Gate::authorize('view', [$site, $server ?? $site->server]);
        }

        return Inertia::render('plugins/page', [
            'title' => $this->title,
            'html' => $this->html(),
        ])->toResponse($request);
    }

    private function html(): string
    {
        $html = mb_scrub(view($this->view, $this->data)->render(), 'UTF-8');
        $page = preg_replace('/<head(?:\s[^>]*)?>/i', '$0'.self::HEAD, $html, 1, $count);

        return $count ? $page : self::HEAD.$html;
    }
}
