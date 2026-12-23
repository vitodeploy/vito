<?php

use App\Enums\OperatingSystem;
use App\Events\SocketEvent;
use App\Exceptions\ServerProviderError;
use App\Jobs\Server\InstallJob;
use App\Models\Server;
use App\Models\ServerProvider;
use App\ServerProviders\Proxmox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->proxmox = ServerProvider::factory()->create([
        'user_id' => $this->user->id,
        'project_id' => $this->user->current_project_id,
        'provider' => Proxmox::id(),
        'credentials' => [
            'api_url' => 'https://pve.test:8006',
            'token_id' => 'vito@pve!vito',
            'token_secret' => 'secret',
            'verify_ssl' => true,
            'storage' => null,
            'template_ubuntu_24' => 9000,
        ],
    ]);

    $this->server->update([
        'provider' => Proxmox::id(),
        'provider_id' => $this->proxmox->id,
        'provider_data' => ['region' => 'pve', 'plan' => 'medium', 'vmid' => 101],
    ]);
    $this->server->refresh();
});

test('connect proxmox', function (string $apiUrl) {
    $this->actingAs($this->user);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes/pve/qemu/9000/config' => Http::response(['data' => [
            'scsi0' => 'local-lvm:base-9000-disk-0,size=3584M',
            'ide2' => 'local-lvm:vm-9000-cloudinit,media=cdrom',
        ]]),
    ]);

    $this->post(route('server-providers.store'), [
        'provider' => Proxmox::id(),
        'name' => 'homelab',
        'api_url' => $apiUrl,
        'token_id' => 'vito@pve!vito',
        'token_secret' => 'secret',
        'verify_ssl' => false,
        'template_ubuntu_24' => '9000',
    ])->assertSessionDoesntHaveErrors();

    $provider = ServerProvider::query()->where('profile', 'homelab')->firstOrFail();

    expect($provider->credentials)->toMatchArray([
        'api_url' => 'https://pve.test:8006',
        'verify_ssl' => false,
        'template_ubuntu_22' => null,
        'template_ubuntu_24' => 9000,
        'template_ubuntu_26' => null,
    ]);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'PVEAPIToken=vito@pve!vito=secret')
        && str_starts_with($request->url(), 'https://pve.test:8006/api2/json/cluster/resources'));
})->with([
    'host' => 'https://pve.test:8006/',
    'api path' => 'https://pve.test:8006/api2/json',
    'web ui url' => 'https://pve.test:8006/#v1:0:=qemu%2F100:4:::::::',
]);

test('cannot connect proxmox when the token sees no vms', function () {
    $this->actingAs($this->user);

    Http::fake(['*/api2/json/cluster/resources*' => Http::response(['data' => []])]);

    $this->post(route('server-providers.store'), [
        'provider' => Proxmox::id(),
        'name' => 'homelab',
        'api_url' => 'https://pve.test:8006',
        'token_id' => 'root@pam!vito',
        'token_secret' => 'secret',
        'template_ubuntu_24' => '100',
    ])->assertSessionHasErrors('token_id');
});

test('cannot connect proxmox when the url is not a proxmox api', function () {
    $this->actingAs($this->user);

    Http::fake(['*' => Http::response('<html>Proxmox Virtual Environment</html>')]);

    $this->post(route('server-providers.store'), [
        'provider' => Proxmox::id(),
        'name' => 'homelab',
        'api_url' => 'https://pve.test:8006',
        'token_id' => 'root@pam!vito',
        'token_secret' => 'secret',
        'template_ubuntu_24' => '100',
    ])->assertSessionHasErrors('provider');
});

test('cannot connect proxmox with an invalid token', function () {
    $this->actingAs($this->user);

    Http::fake(['*' => Http::response(['data' => null], 401)]);

    $this->post(route('server-providers.store'), [
        'provider' => Proxmox::id(),
        'name' => 'homelab',
        'api_url' => 'https://pve.test:8006',
        'token_id' => 'vito@pve!vito',
        'token_secret' => 'wrong',
        'template_ubuntu_24' => '9000',
    ])->assertSessionHasErrors('provider');

    $this->assertDatabaseMissing('server_providers', ['profile' => 'homelab']);
});

test('cannot connect proxmox with an invalid template mapping', function (array $input, array $vm, array $config, string $error) {
    $this->actingAs($this->user);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [$vm]]),
        '*/api2/json/nodes/pve/qemu/9000/config' => Http::response(['data' => $config]),
    ]);

    $this->post(route('server-providers.store'), array_merge([
        'provider' => Proxmox::id(),
        'name' => 'homelab',
        'api_url' => 'https://pve.test:8006',
        'token_id' => 'vito@pve!vito',
        'token_secret' => 'secret',
    ], $input))->assertSessionHasErrors([array_key_first($input) ?? last(Proxmox::templateFields()) => $error]);

    $this->assertDatabaseMissing('server_providers', ['profile' => 'homelab']);
})->with([
    'no mapping' => [[], [], [], 'Map at least one operating system to a template.'],
    'missing vm' => [['template_ubuntu_24' => '9000'], ['vmid' => 100, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'], [], 'VM 9000 was not found or the API token cannot access it.'],
    'not a template' => [['template_ubuntu_24' => '9000'], ['vmid' => 9000, 'node' => 'pve', 'template' => 0, 'type' => 'qemu'], [], 'VM 9000 is not a QEMU template.'],
    'container template' => [['template_ubuntu_24' => '9000'], ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'lxc'], [], 'VM 9000 is not a QEMU template.'],
    'no cloud-init drive' => [['template_ubuntu_24' => '9000'], ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'], ['scsi0' => 'local-lvm:base-9000-disk-0,size=3584M'], 'Template 9000 has no cloud-init drive.'],
]);

test('proxmox plans larger than the node are unavailable', function () {
    $this->actingAs($this->user);

    Http::fake([
        '*/api2/json/nodes' => Http::response(['data' => [
            ['node' => 'pve', 'status' => 'online', 'maxcpu' => 4, 'maxmem' => 8 * 1024 ** 3 - 1],
        ]]),
    ]);

    $plans = $this->get(route('server-providers.plans', [
        'serverProvider' => $this->proxmox->id,
        'region' => 'pve',
    ]))
        ->assertSuccessful()
        ->json();

    expect(collect($plans)->map(fn (array $plan): bool => $plan['available'])->all())->toBe([
        'xsmall' => true,
        'small' => true,
        'medium' => true,
        'large' => false,
        'xlarge' => false,
        '2xlarge' => false,
        'custom' => true,
    ]);
});

test('proxmox sizing fields only apply to the custom plan', function () {
    $fields = collect(config('server-provider.providers.proxmox.create_form'));

    expect($fields->where('componentProps.plan', 'custom')->pluck('name')->all())->toBe(['cores', 'memory', 'disk'])
        ->and($fields->whereNull('componentProps')->pluck('name')->all())->toBe(['vmid', 'tags', 'static_ip', 'gateway']);
});

test('create proxmox server clones the mapped template', function (string $plan, array $size, array $input, int $vmid, ?string $tags) {
    $this->actingAs($this->user);

    Queue::fake();
    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/cluster/nextid' => Http::response(['data' => '102']),
        '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve', 'maxcpu' => 1], ['node' => 'pve2', 'maxcpu' => 3]]]),
        '*/api2/json/nodes/pve/qemu/9000/clone' => Http::response(['data' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:']),
    ]);

    $this->post(route('servers.store'), [
        ...$input,
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'Web 1',
        'os' => OperatingSystem::UBUNTU24->value,
        'region' => 'pve2',
        'plan' => $plan,
        'cores' => '3',
        'memory' => '32',
        'disk' => '60',
        'static_ip' => '192.168.1.50/24',
        'gateway' => '192.168.1.1',
    ])->assertSessionDoesntHaveErrors();

    $server = Server::query()->where('name', 'Web 1')->firstOrFail();

    expect($server->ip)->toBe('192.168.1.50')
        ->and($server->ssh_user)->toBe('root')
        ->and($server->provider_data)->not->toHaveKey('requested_vmid')
        ->toMatchArray([
            'region' => 'pve2',
            'plan' => $plan,
            'vmid' => $vmid,
            'tags' => $tags,
            'task' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:',
        ])
        ->and(Arr::only($server->provider_data, ['cores', 'memory', 'disk']))->toBe($size);

    if (filled($input['vmid'] ?? null)) {
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/cluster/nextid'));
    }

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/nodes/pve/qemu/9000/clone')
        && $request['newid'] == $vmid
        && ! isset($request['tags'])
        && $request['name'] === 'web-1'
        && $request['description'] === 'Managed by Vito (server #'.$server->id.')'
        && $request['full'] == 1
        && $request['target'] === 'pve2');

    Queue::assertPushed(InstallJob::class);
})->with([
    'preset ignores custom fields' => ['medium', []],
    'custom size' => ['custom', ['cores' => 3, 'memory' => 32, 'disk' => 60]],
])->with([
    'automatic id' => [[], 102, null],
    'blank fields' => [['vmid' => '', 'tags' => ''], 102, null],
    'explicit id and tags' => [['vmid' => '150', 'tags' => 'vito, web-1; region.eu'], 150, 'vito;web-1;region.eu'],
    'tags only' => [['tags' => '0'], 102, '0'],
]);

test('an occupied proxmox vm id reports the clone error without touching the existing vm', function (array $plan) {
    $this->actingAs($this->user);

    Queue::fake();
    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve', 'maxcpu' => 4]]]),
        '*/api2/json/nodes/pve/qemu/9000/clone' => Http::response(['message' => 'VM 101 already exists'], 500),
    ]);

    $this->post(route('servers.store'), [
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'duplicate',
        'os' => OperatingSystem::UBUNTU24->value,
        'region' => 'pve',
        'vmid' => 101,
        ...$plan,
    ])->assertSessionHasErrors(['provider' => 'Proxmox API error (500): VM 101 already exists']);

    Http::assertSentCount(3);
    Queue::assertNotPushed(InstallJob::class);
    $this->assertDatabaseMissing('servers', ['name' => 'duplicate']);
})->with([
    'preset' => [['plan' => 'medium']],
    'custom size' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32, 'disk' => 60]],
]);

test('proxmox does not clone a vm with more cores than the node has', function (array $plan) {
    $this->actingAs($this->user);

    Queue::fake();
    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve', 'maxcpu' => 3], ['node' => 'pve2', 'maxcpu' => 8]]]),
        '*' => Http::response(['data' => null]),
    ]);

    $this->post(route('servers.store'), [
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'oversized',
        'os' => OperatingSystem::UBUNTU24->value,
        'region' => 'pve',
        ...$plan,
    ])->assertSessionHasErrors(['provider' => 'Proxmox node pve has 3 CPU cores, but this server needs 4.']);

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    Queue::assertNotPushed(InstallJob::class);
    $this->assertDatabaseMissing('servers', ['name' => 'oversized']);
})->with([
    'preset' => [['plan' => 'large']],
    'custom size' => [['plan' => 'custom', 'cores' => 4, 'memory' => 32, 'disk' => 60]],
]);

test('create ubuntu 26 proxmox server clones its template', function () {
    $this->actingAs($this->user);

    $this->proxmox->update([
        'credentials' => array_merge($this->proxmox->credentials, ['template_ubuntu_26' => 9026]),
    ]);

    Queue::fake();
    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
            ['vmid' => 9026, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/cluster/nextid' => Http::response(['data' => '102']),
        '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve']]]),
        '*/api2/json/nodes/pve/qemu/9026/clone' => Http::response(['data' => 'UPID:pve:0001:qmclone:9026:vito@pve!vito:']),
    ]);

    $this->post(route('servers.store'), [
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'resolute',
        'os' => OperatingSystem::UBUNTU26->value,
        'region' => 'pve',
        'plan' => 'medium',
    ])->assertSessionDoesntHaveErrors();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/nodes/pve/qemu/9026/clone'));
    Queue::assertPushed(InstallJob::class);
});

test('create debian proxmox server clones its template', function () {
    $this->actingAs($this->user);

    $this->proxmox->update([
        'credentials' => array_merge($this->proxmox->credentials, ['template_debian_13' => 9013]),
    ]);

    Queue::fake();
    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
            ['vmid' => 9013, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/cluster/nextid' => Http::response(['data' => '102']),
        '*/api2/json/nodes' => Http::response(['data' => [['node' => 'pve']]]),
        '*/api2/json/nodes/pve/qemu/9013/clone' => Http::response(['data' => 'UPID:pve:0001:qmclone:9013:vito@pve!vito:']),
    ]);

    $this->post(route('servers.store'), [
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'trixie',
        'os' => OperatingSystem::DEBIAN13->value,
        'region' => 'pve',
        'plan' => 'medium',
    ])->assertSessionDoesntHaveErrors();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/nodes/pve/qemu/9013/clone'));
    Queue::assertPushed(InstallJob::class);
});

test('cannot create proxmox server with invalid input', function (array $input, string $error) {
    $this->actingAs($this->user);

    Http::fake();

    $this->post(route('servers.store'), array_merge([
        'provider' => Proxmox::id(),
        'server_provider' => $this->proxmox->id,
        'name' => 'web',
        'os' => OperatingSystem::UBUNTU24->value,
        'region' => 'pve',
        'plan' => 'medium',
    ], $input))->assertSessionHasErrors($error);

    Http::assertNothingSent();
})->with([
    'os without template' => [['os' => OperatingSystem::UBUNTU22->value], 'provider'],
    'ip without prefix' => [['static_ip' => '192.168.1.50', 'gateway' => '192.168.1.1'], 'static_ip'],
    'restricted ip' => [['static_ip' => '127.0.0.1/8', 'gateway' => '127.0.0.254'], 'static_ip'],
    'ip without gateway' => [['static_ip' => '192.168.1.50/24'], 'gateway'],
    'unknown plan' => [['plan' => 'huge'], 'plan'],
    'missing custom cores' => [['plan' => 'custom', 'memory' => 32, 'disk' => 60], 'cores'],
    'missing custom memory' => [['plan' => 'custom', 'cores' => 3, 'disk' => 60], 'memory'],
    'missing custom disk' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32], 'disk'],
    'fractional cores' => [['plan' => 'custom', 'cores' => '1.5', 'memory' => 32, 'disk' => 60], 'cores'],
    'zero memory' => [['plan' => 'custom', 'cores' => 3, 'memory' => 0, 'disk' => 60], 'memory'],
    'negative disk' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32, 'disk' => -1], 'disk'],
    'unsafe node' => [['region' => '../../access'], 'region'],
    'reserved vm id' => [['vmid' => 99], 'vmid'],
    'oversized vm id' => [['vmid' => 1000000000], 'vmid'],
    'fractional vm id' => [['vmid' => '150.5'], 'vmid'],
    'invalid tag' => [['tags' => 'vito, -web'], 'tags'],
    'empty tag' => [['tags' => 'vito;;web'], 'tags'],
    'space inside tag' => [['tags' => 'web server'], 'tags'],
    'too many tags' => [['tags' => str_repeat('vito,', 51).'v'], 'tags'],
]);

test('proxmox configures and starts the vm once the clone finishes', function (array $providerData, string $ipConfig, bool $agent, int $cores, int $memory, string $disk) {
    $this->server->update([
        'provider_data' => array_merge($this->server->provider_data, $providerData, [
            'task' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:',
        ]),
    ]);

    Http::fake([
        '*/api2/json/nodes/pve/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        '*/api2/json/nodes/pve/qemu/101/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['data' => [
                'description' => 'Managed by Vito (server #'.$this->server->id.')',
                'boot' => 'order=scsi0;ide2;net0',
                'ide2' => 'local-lvm:vm-101-cloudinit,media=cdrom',
                'scsi0' => 'local-lvm:vm-101-disk-0,size=3584M',
            ]])
            : Http::response(['data' => null]),
        '*/api2/json/nodes/pve/qemu/101/resize' => Http::response(['data' => 'UPID:pve:0002:resize:101:vito@pve!vito:']),
        '*/api2/json/nodes/pve/qemu/101/status/current' => Http::response(['data' => ['status' => 'stopped']]),
        '*/api2/json/nodes/pve/qemu/101/status/start' => Http::response(['data' => 'UPID:pve:0003:qmstart:101:vito@pve!vito:']),
    ]);

    expect($this->server->provider()->isRunning())->toBeFalse()
        ->and($this->server->refresh()->provider_data)->not->toHaveKey('task');

    $publicKey = rawurlencode(trim($this->server->sshKey()['public_key']));

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/qemu/101/config')
        && $request['cores'] == $cores
        && $request['memory'] == $memory
        && $request['ciuser'] === 'root'
        && $request['sshkeys'] === $publicKey
        && $request['ipconfig0'] === $ipConfig
        && $request['ciupgrade'] == 0
        && ($request['tags'] ?? null) === ($providerData['tags'] ?? null)
        && isset($request['agent']) === $agent);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/qemu/101/resize')
        && $request['disk'] === 'scsi0'
        && $request['size'] === $disk);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/qemu/101/status/start'));
})->with([
    'dhcp' => [[], 'ip=dhcp', true, 2, 4096, '80G'],
    'static ip' => [['static_ip' => '192.168.1.50/24', 'gateway' => '192.168.1.1'], 'ip=192.168.1.50/24,gw=192.168.1.1', false, 2, 4096, '80G'],
    'custom size' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32, 'disk' => 60], 'ip=dhcp', true, 3, 32768, '60G'],
    'tagged vm' => [['tags' => 'vito;web-1'], 'ip=dhcp', true, 2, 4096, '80G'],
    'tagged custom size' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32, 'disk' => 60, 'tags' => 'vito;web-1'], 'ip=dhcp', true, 3, 32768, '60G'],
]);

test('proxmox does not shrink the disk or restart a running vm on retry', function (array $providerData) {
    $this->server->update([
        'provider_data' => array_merge($this->server->provider_data, $providerData, [
            'task' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:',
        ]),
    ]);

    Http::fake([
        '*/api2/json/nodes/pve/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        '*/api2/json/nodes/pve/qemu/101/config' => fn (Request $request) => $request->method() === 'GET'
            ? Http::response(['data' => [
                'description' => 'Managed by Vito (server #'.$this->server->id.')',
                'scsi0' => 'local-lvm:vm-101-disk-0,size=80G',
            ]])
            : Http::response(['data' => null]),
        '*/api2/json/nodes/pve/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*' => Http::response(['data' => null]),
    ]);

    expect($this->server->provider()->isRunning())->toBeFalse()
        ->and($this->server->refresh()->provider_data)->not->toHaveKey('task');

    Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT'
        && str_ends_with($request->url(), '/qemu/101/config')
        && $request['ipconfig0'] === 'ip=dhcp');
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/status/start')
        || str_ends_with($request->url(), '/resize'));
})->with([
    'same size' => [[]],
    'larger template disk' => [['plan' => 'custom', 'cores' => 3, 'memory' => 32, 'disk' => 60]],
]);

test('proxmox does not configure a vm that reused the id of its clone', function () {
    $this->server->update([
        'provider_data' => array_merge($this->server->provider_data, [
            'task' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:',
        ]),
    ]);

    Http::fake([
        '*/api2/json/nodes/pve/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        '*/api2/json/nodes/pve/qemu/101/config' => Http::response(['data' => [
            'description' => 'Managed by Vito (server #'.($this->server->id + 1).')',
        ]]),
        '*' => Http::response(['data' => null]),
    ]);

    expect(fn () => $this->server->provider()->isRunning())
        ->toThrow(ServerProviderError::class, 'Proxmox VM 101 was not created for this server.');

    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

test('proxmox fails the install when the clone task fails', function () {
    $this->server->update([
        'provider_data' => array_merge($this->server->provider_data, [
            'task' => 'UPID:pve:0001:qmclone:9000:vito@pve!vito:',
        ]),
    ]);

    Http::fake([
        '*/api2/json/nodes/pve/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => "can't lock file"]]),
    ]);

    expect(fn () => $this->server->provider()->isRunning())
        ->toThrow(ServerProviderError::class, "Proxmox task failed: can't lock file");
});

test('proxmox reads the dhcp ip from the guest agent', function () {
    $this->server->update(['ip' => '']);

    Http::fake([
        '*/api2/json/nodes/pve/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*/api2/json/nodes/pve/qemu/101/agent/network-get-interfaces' => Http::sequence()
            ->push(['data' => null], 500)
            ->push(['data' => ['result' => [
                ['name' => 'lo', 'ip-addresses' => [['ip-address-type' => 'ipv4', 'ip-address' => '127.0.0.1']]],
                ['name' => 'eth0', 'ip-addresses' => [
                    ['ip-address-type' => 'ipv6', 'ip-address' => 'fe80::1'],
                    ['ip-address-type' => 'ipv4', 'ip-address' => '192.168.1.77'],
                ]],
            ]]]),
    ]);

    expect($this->server->provider()->isRunning())->toBeFalse()
        ->and($this->server->provider()->isRunning())->toBeTrue()
        ->and($this->server->refresh()->ip)->toBe('192.168.1.77');
});

test('proxmox ignores a restricted ip reported by the guest agent', function () {
    config()->set('core.restricted_ip_addresses', ['192.168.1.77']);
    $this->server->update(['ip' => '']);

    Http::fake([
        '*/api2/json/nodes/pve/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*/api2/json/nodes/pve/qemu/101/agent/network-get-interfaces' => Http::response(['data' => ['result' => [
            ['name' => 'eth0', 'ip-addresses' => [['ip-address-type' => 'ipv4', 'ip-address' => '192.168.1.77']]],
        ]]]),
    ]);

    expect($this->server->provider()->isRunning())->toBeFalse()
        ->and($this->server->refresh()->ip)->toBe('');
});

test('delete proxmox server stops and destroys the vm', function () {
    Http::fake([
        '*/api2/json/nodes/pve/qemu/101/config' => Http::response(['data' => [
            'description' => 'Managed by Vito (server #'.$this->server->id.')',
        ]]),
        '*/api2/json/nodes/pve/qemu/101/status/current' => Http::response(['data' => ['status' => 'running']]),
        '*/api2/json/nodes/pve/qemu/101/status/stop' => Http::response(['data' => 'UPID:pve:0004:qmstop:101:vito@pve!vito:']),
        '*/api2/json/nodes/pve/tasks/*' => Http::response(['data' => ['status' => 'stopped', 'exitstatus' => 'OK']]),
        '*/api2/json/nodes/pve/qemu/101?*' => Http::response(['data' => 'UPID:pve:0005:qmdestroy:101:vito@pve!vito:']),
    ]);

    $this->server->provider()->delete();

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && str_ends_with($request->url(), '/qemu/101/status/stop'));
    Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), '/qemu/101?')
        && $request['purge'] == 1
        && $request['destroy-unreferenced-disks'] == 1);
});

test('delete proxmox server leaves a vm it did not create untouched', function () {
    Http::fake([
        '*/api2/json/nodes/pve/qemu/101/config' => Http::response(['data' => [
            'description' => 'Managed by Vito (server #'.($this->server->id + 1).')',
        ]]),
        '*' => Http::response(['data' => null]),
    ]);

    $this->server->provider()->delete();

    Http::assertNotSent(fn (Request $request): bool => in_array($request->method(), ['POST', 'DELETE'], true));
});

test('proxmox template fields open a setup guide for their ubuntu version', function () {
    $fields = collect(config('server-provider.providers.proxmox.edit_form'))->keyBy('name');

    expect($fields->keys()->all())->toBe(Proxmox::templateFields());

    $steps = $fields['template_ubuntu_26']['componentProps']['steps'];

    expect($steps[0]['code'])->toContain('https://cloud-images.ubuntu.com/resolute/current/resolute-server-cloudimg-amd64.img')
        ->and($steps[2]['code'])->toContain('qm create 9026')
        ->and(collect(config('server-provider.providers.proxmox.form'))->firstWhere('name', 'template_ubuntu_26')['componentProps']['steps'])->toBe($steps);
});

test('proxmox template fields open a setup guide for debian', function () {
    $fields = collect(config('server-provider.providers.proxmox.edit_form'))->keyBy('name');

    $steps = $fields['template_debian_13']['componentProps']['steps'];

    expect($fields['template_debian_13']['label'])->toBe('Debian 13 Template')
        ->and($steps[0]['code'])->toContain('https://cloud.debian.org/images/cloud/trixie/latest/debian-13-genericcloud-amd64.qcow2')
        ->and($steps[2]['code'])->toContain('qm create 9013 --name debian-13-cloud');
});

test('edit proxmox connection updates its templates', function () {
    $this->actingAs($this->user);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
            ['vmid' => 9026, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes/pve/qemu/*/config' => Http::response(['data' => [
            'ide2' => 'local-lvm:vm-9026-cloudinit,media=cdrom',
        ]]),
    ]);

    $this->patch(route('server-providers.update', $this->proxmox), [
        'name' => 'homelab',
        'template_ubuntu_24' => 9000,
        'template_ubuntu_26' => '9026',
    ])->assertSessionDoesntHaveErrors();

    expect($this->proxmox->refresh())
        ->profile->toBe('homelab')
        ->credentials->toMatchArray([
            'token_secret' => 'secret',
            'template_ubuntu_24' => 9000,
            'template_ubuntu_26' => 9026,
        ]);
});

test('edit proxmox connection rejects an invalid template', function () {
    $this->actingAs($this->user);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
            ['vmid' => 9026, 'node' => 'pve', 'template' => 0, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes/pve/qemu/*/config' => Http::response(['data' => [
            'ide2' => 'local-lvm:vm-9000-cloudinit,media=cdrom',
        ]]),
    ]);

    $this->patch(route('server-providers.update', $this->proxmox), [
        'name' => 'renamed',
        'template_ubuntu_26' => '9026',
    ])->assertSessionHasErrors(['template_ubuntu_26' => 'VM 9026 is not a QEMU template.']);

    expect($this->proxmox->refresh())
        ->profile->not->toBe('renamed')
        ->credentials->not->toHaveKey('template_ubuntu_26');
});

test('edit proxmox connection reports connection errors on the provider field', function (int $status, array $body) {
    $this->actingAs($this->user);

    Http::fake(['*/api2/json/cluster/resources*' => Http::response($body, $status)]);

    $this->patch(route('server-providers.update', $this->proxmox), [
        'name' => 'homelab',
        'template_ubuntu_26' => '9026',
    ])->assertSessionHasErrors('provider');
})->with([
    'token sees no vms' => [200, ['data' => []]],
    'api unreachable' => [500, []],
]);

test('renaming a proxmox connection does not contact proxmox', function () {
    $this->actingAs($this->user);

    Http::fake();

    $this->patch(route('server-providers.update', $this->proxmox), [
        'name' => 'renamed',
        'template_ubuntu_20' => '',
        'template_ubuntu_22' => '',
        'template_ubuntu_24' => 9000,
        'template_ubuntu_26' => '',
    ])->assertSessionDoesntHaveErrors();

    Http::assertNotSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://pve.test:8006'));

    expect($this->proxmox->refresh())
        ->profile->toBe('renamed')
        ->credentials->not->toHaveKey('template_ubuntu_26');
});

test('proxmox connection shows its templates only to write tokens', function (array $abilities, array $editableData) {
    Sanctum::actingAs($this->user, $abilities);

    $this->json('GET', route('api.user.server-providers.show', ['serverProvider' => $this->proxmox->id]))
        ->assertOk()
        ->assertJsonPath('editable_data', $editableData);
})->with([
    'write token' => [['read', 'write'], ['template_ubuntu_20' => null, 'template_ubuntu_22' => null, 'template_ubuntu_24' => 9000, 'template_ubuntu_26' => null, 'template_debian_12' => null, 'template_debian_13' => null]],
    'read-only token' => [['read'], []],
]);

test('api update changes proxmox templates', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
            ['vmid' => 9026, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes/pve/qemu/*/config' => Http::response(['data' => [
            'ide2' => 'local-lvm:vm-9026-cloudinit,media=cdrom',
        ]]),
    ]);

    $this->json('PUT', route('api.user.server-providers.update', ['serverProvider' => $this->proxmox->id]), [
        'name' => 'homelab',
        'template_ubuntu_26' => 9026,
    ])
        ->assertOk()
        ->assertJsonPath('editable_data.template_ubuntu_24', 9000)
        ->assertJsonPath('editable_data.template_ubuntu_26', 9026);
});

test('api update rejects an invalid proxmox template', function () {
    Sanctum::actingAs($this->user, ['read', 'write']);

    Http::fake([
        '*/api2/json/cluster/resources*' => Http::response(['data' => [
            ['vmid' => 9000, 'node' => 'pve', 'template' => 1, 'type' => 'qemu'],
        ]]),
        '*/api2/json/nodes/pve/qemu/*/config' => Http::response(['data' => [
            'ide2' => 'local-lvm:vm-9000-cloudinit,media=cdrom',
        ]]),
    ]);

    $this->json('PUT', route('api.user.server-providers.update', ['serverProvider' => $this->proxmox->id]), [
        'name' => 'homelab',
        'template_ubuntu_26' => 9026,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['template_ubuntu_26' => 'VM 9026 was not found or the API token cannot access it.']);

    expect($this->proxmox->refresh()->credentials)->not->toHaveKey('template_ubuntu_26');
});

test('edit proxmox connection broadcasts without its templates', function () {
    Event::fake([SocketEvent::class]);
    $this->actingAs($this->user);

    $this->patch(route('server-providers.update', $this->proxmox), [
        'name' => 'renamed',
    ])->assertSessionDoesntHaveErrors();

    Event::assertDispatched(SocketEvent::class, fn (SocketEvent $event): bool => $event->data->type === 'server-provider.updated'
        && (array) $event->data->data['editable_data'] === []
        && $event->data->userId === $this->proxmox->user_id);
});
