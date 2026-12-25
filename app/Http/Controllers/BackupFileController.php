<?php

namespace App\Http\Controllers;

use App\Actions\Backup\DownloadBackupFile;
use App\Actions\Backup\ManageBackupFile;
use App\Actions\Backup\RestoreBackup;
use App\Http\Resources\BackupFileResource;
use App\Http\Resources\BackupResource;
use App\Models\Backup;
use App\Models\BackupFile;
use App\Models\Server;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\RouteAttributes\Attributes\Delete;
use Spatie\RouteAttributes\Attributes\Get;
use Spatie\RouteAttributes\Attributes\Middleware;
use Spatie\RouteAttributes\Attributes\Post;
use Spatie\RouteAttributes\Attributes\Prefix;
use Symfony\Component\HttpFoundation\StreamedResponse;

#[Prefix('servers/{server}/backups/{backup}/files')]
#[Middleware(['auth', 'has-project'])]
class BackupFileController extends Controller
{
    #[Get('/', name: 'backup-files')]
    public function index(Server $server, Backup $backup): Response
    {
        abort_unless($backup->server_id === $server->id, 404);

        $this->authorize('viewAny', [BackupFile::class, $backup]);

        return Inertia::render('backups/files', [
            'backup' => BackupResource::make($backup),
            'can_download' => user()->can('create', [BackupFile::class, $backup]),
            'files' => BackupFileResource::collection(
                $backup->files()->with('backup')->latest()->simplePaginate(config('web.pagination_size'))
            ),
        ]);
    }

    #[Get('/{backupFile}/download', name: 'backup-files.download')]
    public function download(Server $server, Backup $backup, BackupFile $backupFile): StreamedResponse
    {
        abort_unless($backup->server_id === $server->id && $backupFile->backup_id === $backup->id, 404);

        $this->authorize('download', $backupFile);

        return app(DownloadBackupFile::class)->run($backupFile);
    }

    #[Post('/{backupFile}/restore', name: 'backup-files.restore')]
    public function restore(Request $request, Server $server, Backup $backup, BackupFile $backupFile): RedirectResponse
    {
        abort_unless($backup->server_id === $server->id && $backupFile->backup_id === $backup->id, 404);

        $this->authorize('update', $backupFile);

        app(RestoreBackup::class)->restore($backupFile, $request->input());

        return back()
            ->with('info', 'Backup is being restored...');
    }

    #[Delete('/{backupFile}', name: 'backup-files.destroy')]
    public function destroy(Server $server, Backup $backup, BackupFile $backupFile): RedirectResponse
    {
        abort_unless($backup->server_id === $server->id && $backupFile->backup_id === $backup->id, 404);

        $this->authorize('delete', $backupFile);

        app(ManageBackupFile::class)->deleteNow($backupFile);

        return back()
            ->with('success', 'File deleted successfully.');
    }
}
