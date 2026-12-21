<?php

use App\Livewire\Project\Database\Backup\ExecutionHistory;
use App\Livewire\Project\Database\BackupExecutions;
use App\Models\DatabaseBackupS3Replica;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\S3Storage;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    config()->set('app.maintenance.store', 'array');
    InstanceSettings::forceCreate(['id' => 0]);
    Process::fake();

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);

    $server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $server->settings()->update(['is_reachable' => true, 'is_usable' => true]);
    $destination = StandaloneDocker::where('server_id', $server->id)->firstOrFail();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);
    $this->database = create_standalone_postgresql($environment->id, $destination, ['status' => 'running:healthy']);

    $this->s3 = S3Storage::create([
        'name' => 'backups', 'region' => 'us-east-1', 'key' => 'key', 'secret' => 'secret',
        'bucket' => 'backups', 'endpoint' => 'https://1.1.1.1', 'team_id' => $this->team->id, 'is_usable' => true,
    ]);
    Storage::partialMock()->shouldReceive('build')->andReturnUsing(fn () => $this->bucket);
    $this->bucket = Storage::fake('database-backups-s3');

    // S3-only schedule: the job deletes the local file after every upload, so each execution has
    // local_storage_deleted = true and its only copy lives on S3.
    $this->backup = ScheduledDatabaseBackup::create([
        'team_id' => $this->team->id, 'frequency' => '0 0 * * *', 'save_s3' => true, 's3_storage_id' => $this->s3->id,
        'disable_local_backup' => true, 'database_backup_retention_amount_s3' => 1,
        'database_id' => $this->database->id, 'database_type' => $this->database->getMorphClass(),
    ]);
    $this->files = [];
    foreach ([2, 1] as $daysAgo) {
        $filename = "/data/coolify/backups/databases/team/pg/pg-dump-postgres-{$daysAgo}.dmp";
        $execution = ScheduledDatabaseBackupExecution::create([
            'scheduled_database_backup_id' => $this->backup->id, 'status' => 'success', 'database_name' => 'postgres',
            'filename' => $filename, 'local_storage_deleted' => true, 's3_uploaded' => true, 'size' => 10,
        ]);
        ScheduledDatabaseBackupExecution::whereKey($execution->id)->update(['created_at' => now()->subDays($daysAgo)]);
        DatabaseBackupS3Replica::create(['execution_id' => $execution->id, 's3_storage_id' => $this->s3->id, 's3_uploaded' => true]);
        $this->bucket->put($filename, 'dump');
        $this->files[$daysAgo] = $filename;
    }
});

it('keeps executions with a live S3 copy on "Clean deleted entries", so S3 retention still removes the old file', function (Closure $component) {
    $component($this)->call('cleanupDeleted');

    // The next run applies the S3 retention (keep 1).
    removeOldBackups($this->backup->fresh());

    expect($this->bucket->exists($this->files[2]))->toBeFalse('the expired S3 backup is no longer tracked and stays on S3 forever')
        ->and($this->bucket->exists($this->files[1]))->toBeTrue();
})->with([
    'execution history' => [fn ($test) => Livewire::test(ExecutionHistory::class, ['database' => $test->database])],
    'backup executions' => [fn ($test) => Livewire::test(BackupExecutions::class, ['backup' => $test->backup])],
]);
