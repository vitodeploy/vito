<?php

namespace App\Models;

use App\Actions\Service\Manage;
use App\Enums\ServiceStatus;
use App\Exceptions\ServiceInstallationFailed;
use App\Models\Database as DatabaseModel;
use App\Services\Database\Database;
use App\Services\Firewall\Firewall;
use App\Services\PHP\PHP;
use App\Services\ProcessManager\ProcessManager;
use App\Services\ServiceInterface;
use App\Services\Webserver\Webserver;
use Database\Factories\ServiceFactory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * @property int $server_id
 * @property ?int $log_id
 * @property string $type
 * @property ?array<string, mixed> $type_data
 * @property ?string $secret
 * @property string $name
 * @property string $version
 * @property string $installed_version
 * @property string $unit
 * @property string $logs
 * @property ServiceStatus $status
 * @property bool $is_default
 * @property Server $server
 * @property ?ServerLog $log
 * @property Collection<int, DatabaseModel> $databases
 * @property Collection<int, DatabaseUser> $databaseUsers
 */
class Service extends AbstractModel
{
    /** @use HasFactory<ServiceFactory> */
    use HasFactory;

    protected $fillable = [
        'server_id',
        'log_id',
        'type',
        'type_data',
        'name',
        'version',
        'installed_version',
        'unit',
        'logs',
        'status',
        'is_default',
    ];

    protected $casts = [
        'server_id' => 'integer',
        'log_id' => 'integer',
        'type_data' => 'json',
        'secret' => 'encrypted',
        'is_default' => 'boolean',
        'status' => ServiceStatus::class,
    ];

    protected $hidden = [
        'secret',
    ];

    /**
     * @return BelongsTo<Server, covariant $this>
     */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /**
     * @return BelongsTo<ServerLog, covariant $this>
     */
    public function log(): BelongsTo
    {
        return $this->belongsTo(ServerLog::class, 'log_id');
    }

    /**
     * @return HasMany<DatabaseModel, covariant $this>
     */
    public function databases(): HasMany
    {
        return $this->hasMany(DatabaseModel::class);
    }

    /**
     * @return HasMany<DatabaseUser, covariant $this>
     */
    public function databaseUsers(): HasMany
    {
        return $this->hasMany(DatabaseUser::class);
    }

    public function hasHandler(): bool
    {
        return (bool) config("service.services.{$this->name}.handler");
    }

    public function handler(): ServiceInterface|Webserver|PHP|Firewall|Database|ProcessManager
    {
        $name = $this->name;
        $handler = config("service.services.$name.handler");

        if (! $handler) {
            throw new InvalidArgumentException("Service handler for $name is not defined.");
        }

        /** @var ServiceInterface $service */
        $service = new $handler($this);

        return $service;
    }

    /**
     * @throws ServiceInstallationFailed
     */
    public function validateInstall(string $result): void
    {
        if (! Str::contains($result, 'Active: active')) {
            throw new ServiceInstallationFailed;
        }
    }

    public function start(): void
    {
        $this->handler()->unit() && app(Manage::class)->start($this);
    }

    public function stop(): void
    {
        $this->handler()->unit() && app(Manage::class)->stop($this);
    }

    public function restart(): void
    {
        $this->handler()->unit() && app(Manage::class)->restart($this);
    }

    public function reload(): void
    {
        $this->handler()->unit() && app(Manage::class)->reload($this);
    }

    public function enable(): void
    {
        $this->handler()->unit() && app(Manage::class)->enable($this);
    }

    public function disable(): void
    {
        $this->handler()->unit() && app(Manage::class)->disable($this);
    }

    public function newLog(): ServerLog
    {

        $serverLog = ServerLog::newLog(
            $this->server,
            'install-'.$this->name.'-'.$this->version
        );
        $serverLog->save();
        $this->log_id = $serverLog->id;
        $this->save();

        return $serverLog;
    }
}
