<?php

namespace App\Providers;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Enums\OperatingSystem;
use App\Models\Service;
use App\Plugins\RegisterServerProvider;
use App\ServerProviders\AWS;
use App\ServerProviders\Custom;
use App\ServerProviders\DigitalOcean;
use App\ServerProviders\Hetzner;
use App\ServerProviders\Lightsail;
use App\ServerProviders\Linode;
use App\ServerProviders\Proxmox;
use App\ServerProviders\Vultr;
use App\Services\Firewall\Ufw;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class ServerProviderServiceProvider extends ServiceProvider
{
    public function register(): void {}

    public function boot(): void
    {
        $this->custom();
        $this->aws();
        $this->lightsail();
        $this->hetzner();
        $this->digitalOcean();
        $this->linode();
        $this->vultr();
        $this->proxmox();
    }

    private function custom(): void
    {
        RegisterServerProvider::make(Custom::id())
            ->label('Custom')
            ->handler(Custom::class)
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function aws(): void
    {
        RegisterServerProvider::make(AWS::id())
            ->label('AWS')
            ->handler(AWS::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('key')
                        ->text()
                        ->label('Access Key'),
                    DynamicField::make('secret')
                        ->text()
                        ->label('Secret'),
                ])
            )
            ->defaultUser('ubuntu', debian: 'admin')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function lightsail(): void
    {
        Event::listen('service.installed', function (Service $service): void {
            if ($service->name === Ufw::id() && $service->server->provider === Lightsail::id()) {
                $provider = $service->server->provider();
                if ($provider instanceof Lightsail) {
                    $provider->configureFirewall();
                }
            }
        });

        RegisterServerProvider::make(Lightsail::id())
            ->label('AWS Lightsail')
            ->handler(Lightsail::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('key')
                        ->text()
                        ->label('Access Key'),
                    DynamicField::make('secret')
                        ->password()
                        ->label('Secret Access Key'),
                ])
            )
            ->defaultUser('ubuntu', debian: 'admin')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function hetzner(): void
    {
        RegisterServerProvider::make(Hetzner::id())
            ->label('Hetzner')
            ->handler(Hetzner::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('token')
                        ->text()
                        ->label('Token'),
                ])
            )
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function digitalOcean(): void
    {
        RegisterServerProvider::make(DigitalOcean::id())
            ->label('DigitalOcean')
            ->handler(DigitalOcean::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('token')
                        ->text()
                        ->label('Token'),
                ])
            )
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function linode(): void
    {
        RegisterServerProvider::make(Linode::id())
            ->label('Linode')
            ->handler(Linode::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('token')
                        ->text()
                        ->label('Token'),
                ])
            )
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function vultr(): void
    {
        RegisterServerProvider::make(Vultr::id())
            ->label('Vultr')
            ->handler(Vultr::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('token')
                        ->text()
                        ->label('Token'),
                ])
            )
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->register();
    }

    private function proxmox(): void
    {
        RegisterServerProvider::make(Proxmox::id())
            ->label('Proxmox VE')
            ->handler(Proxmox::class)
            ->form(
                DynamicForm::make([
                    DynamicField::make('proxmox_guide')
                        ->guide($this->proxmoxGuide())
                        ->label('Proxmox setup guide')
                        ->description('Requires Proxmox VE 8.1+, an API token and a cloud-init template for each operating system you want to use.'),
                    DynamicField::make('api_url')
                        ->text()
                        ->half()
                        ->label('API URL')
                        ->placeholder('https://proxmox.example.com:8006'),
                    DynamicField::make('storage')
                        ->text()
                        ->half()
                        ->label('Disk Storage')
                        ->placeholder('Same as template'),
                    DynamicField::make('token_id')
                        ->text()
                        ->half()
                        ->label('API Token ID')
                        ->placeholder('vito@pve!vito'),
                    DynamicField::make('token_secret')
                        ->password()
                        ->half()
                        ->label('API Token Secret'),
                    ...$this->proxmoxTemplateFields(),
                    DynamicField::make('verify_ssl')
                        ->checkbox()
                        ->label('Verify SSL certificate')
                        ->default(true),
                ])
            )
            ->createForm(
                DynamicForm::make([
                    DynamicField::make('cores')
                        ->third()
                        ->label('CPU Cores')
                        ->placeholder('4')
                        ->componentProps(['plan' => 'custom']),
                    DynamicField::make('memory')
                        ->third()
                        ->label('Memory (GiB)')
                        ->placeholder('32')
                        ->componentProps(['plan' => 'custom']),
                    DynamicField::make('disk')
                        ->third()
                        ->label('Boot Disk (GiB)')
                        ->placeholder('80')
                        ->description('Vito can grow the template disk but cannot shrink it.')
                        ->componentProps(['plan' => 'custom']),
                    DynamicField::make('vmid')
                        ->text()
                        ->half()
                        ->label('VM ID')
                        ->placeholder('Next free ID')
                        ->description('Leave empty to let Proxmox choose the next free ID.'),
                    DynamicField::make('tags')
                        ->text()
                        ->half()
                        ->label('Tags')
                        ->placeholder('vito, web')
                        ->description('Separate tags with commas or semicolons.'),
                    DynamicField::make('static_ip')
                        ->text()
                        ->half()
                        ->label('Static IP (CIDR)')
                        ->placeholder('192.168.1.50/24')
                        ->description('Leave empty to use DHCP. DHCP needs qemu-guest-agent in the template so Vito can find the IP.'),
                    DynamicField::make('gateway')
                        ->text()
                        ->half()
                        ->label('Gateway')
                        ->placeholder('192.168.1.1'),
                ])
            )
            ->editForm(DynamicForm::make($this->proxmoxTemplateFields()))
            ->defaultUser('root')
            ->operatingSystems(config('core.operating_systems'))
            ->provisionTimeout(600)
            ->register();
    }

    /**
     * @return array<int, DynamicField>
     */
    private function proxmoxTemplateFields(): array
    {
        return array_map(
            function (string $value): DynamicField {
                $os = OperatingSystem::from($value);

                return DynamicField::make(Proxmox::templateField($value))
                    ->text()
                    ->half()
                    ->label($os->getLabel().' Template')
                    ->placeholder('VMID')
                    ->withGuide($this->proxmoxTemplateGuide($os));
            },
            config('core.operating_systems'),
        );
    }

    /**
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    private function proxmoxGuide(): array
    {
        return [
            [
                'title' => 'Create an API token',
                'description' => 'Run this in the Proxmox host shell and use vito@pve!vito as the Token ID and the printed value as the secret. If you create the token in the web UI instead, untick Privilege Separation or grant these roles to the token itself.',
                'code' => "pveum user add vito@pve\npveum acl modify / --users vito@pve --roles PVEVMAdmin,PVEDatastoreUser,PVESDNUser,PVEAuditor\npveum user token add vito@pve vito --privsep 0",
            ],
            [
                'title' => 'Build the templates',
                'description' => 'Create a cloud-init template for each operating system you want to use. The guide button in each template field shows the commands for that system.',
            ],
            [
                'title' => 'Connect Vito',
                'description' => 'Use https://your-host:8006 as the API URL, turn off Verify SSL for a self-signed certificate, and enter the VM ID of each template you built. Vito must be able to reach the new servers over SSH.',
            ],
        ];
    }

    /**
     * @return array<int, array{title: string, description?: string, code?: string}>
     */
    private function proxmoxTemplateGuide(OperatingSystem $os): array
    {
        $version = $os->getVersion();
        $codename = $os->getCodename();
        $image = $os->isDebian() ? "debian-{$version}-genericcloud-amd64.qcow2" : "{$codename}-server-cloudimg-amd64.img";
        $imageUrl = $os->isDebian() ? "https://cloud.debian.org/images/cloud/{$codename}/latest/{$image}" : "https://cloud-images.ubuntu.com/{$codename}/current/{$image}";
        $name = strtolower($os->getDistro()).'-'.str_replace('.', '', $version).'-cloud';
        $vmid = 9000 + (int) $version;

        return [
            [
                'title' => "Download the {$os->getLabel()} cloud image",
                'description' => 'Run these commands in the Proxmox host shell. Use an official cloud image, not an ISO install.',
                'code' => "cd /root\nwget {$imageUrl}",
            ],
            [
                'title' => 'Add the QEMU guest agent',
                'description' => 'Vito reads a DHCP-assigned IP from the guest agent. Skip this step if you always give servers a static IP.',
                'code' => "apt install -y libguestfs-tools\nvirt-customize -a {$image} --install qemu-guest-agent",
            ],
            [
                'title' => 'Create the template',
                'description' => "Change vmbr0 and local-lvm if your bridge or storage is named differently, and {$vmid} if that VM ID is taken. Vito grows the disk to the plan size when it creates a server.",
                'code' => "qm create {$vmid} --name {$name} --memory 2048 --cores 2 --ostype l26 --net0 virtio,bridge=vmbr0 --scsihw virtio-scsi-pci\nqm set {$vmid} --scsi0 local-lvm:0,import-from=/root/{$image}\nqm set {$vmid} --ide2 local-lvm:cloudinit --boot order=scsi0 --serial0 socket --vga serial0 --agent 1\nqm template {$vmid}",
            ],
            [
                'title' => 'Check the template',
                'description' => "The output should include template: 1 and a cloud-init drive. Then enter {$vmid} in this field.",
                'code' => "qm config {$vmid}",
            ],
        ];
    }
}
