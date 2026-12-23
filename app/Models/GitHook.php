<?php

namespace App\Models;

use App\Exceptions\AddressNotAllowed;
use App\Exceptions\FailedToDestroyGitHook;
use App\Traits\HasExclusiveOwner;
use Database\Factories\GitHookFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * @property ?int $site_id
 * @property ?string $repository
 * @property int $source_control_id
 * @property string $secret
 * @property array<string> $events
 * @property array<string, mixed> $actions
 * @property string $hook_id
 * @property array<string, mixed> $hook_response
 * @property ?Site $site
 * @property ?SourceControl $sourceControl
 */
class GitHook extends AbstractModel
{
    use HasExclusiveOwner;

    /** @use HasFactory<GitHookFactory> */
    use HasFactory;

    protected $fillable = [
        'site_id',
        'source_control_id',
        'secret',
        'events',
        'actions',
        'hook_id',
        'hook_response',
    ];

    protected $casts = [
        'site_id' => 'integer',
        'source_control_id' => 'integer',
        'events' => 'array',
        'actions' => 'array',
        'hook_response' => 'json',
    ];

    /**
     * @return list<string>
     */
    public function ownerColumns(): array
    {
        return ['site_id', 'repository'];
    }

    public function requiresOwner(): bool
    {
        return true;
    }

    /**
     * @return BelongsTo<Site, covariant $this>
     */
    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class);
    }

    /**
     * @return BelongsTo<SourceControl, covariant $this>
     */
    public function sourceControl(): BelongsTo
    {
        return $this->belongsTo(SourceControl::class);
    }

    public function repository(): string
    {
        return $this->site->repository ?? $this->repository ?? '';
    }

    public function deployHook(): void
    {
        $sourceControl = $this->sourceControl ?? throw new RuntimeException('Source control is unavailable.');
        $this->update(
            $sourceControl->provider()->deployHook($this->repository(), $this->events, $this->secret)
        );
    }

    public function destroyHook(): void
    {
        try {
            if ($this->hook_id && $this->sourceControl) {
                $this->sourceControl->provider()->destroyHook($this->repository(), $this->hook_id);
            }
        } catch (FailedToDestroyGitHook|AddressNotAllowed $e) {
            Log::warning('Failed to destroy git hook', ['error' => $e->getMessage()]);
        } finally {
            $this->delete();
        }
    }
}
