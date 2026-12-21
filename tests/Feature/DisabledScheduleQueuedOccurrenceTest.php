<?php

use App\Events\BackupCreated;
use App\Events\ScheduledTaskDone;
use App\Jobs\DatabaseBackupJob;
use App\Jobs\ScheduledTaskJob;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\ScheduledDatabaseBackup;
use App\Models\ScheduledDatabaseBackupExecution;
use App\Models\ScheduledJobDelivery;
use App\Models\ScheduledTask;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Services\ScheduledJobDeliveryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Storage::fake('ssh-keys');
    Storage::fake('ssh-mux');
    Event::fake([BackupCreated::class, ScheduledTaskDone::class]);
    Notification::fake();
    InstanceSettings::unguarded(fn () => InstanceSettings::firstOrCreate(['id' => 0]));
    config(['app.maintenance.store' => 'array', 'constants.ssh.mux_enabled' => false]);

    $this->team = Team::factory()->create();
    $this->server = Server::factory()->create([
        'team_id' => $this->team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $this->team->id])->id,
    ]);
    $this->server->settings()->update(['is_reachable' => true, 'is_usable' => true, 'docker_version' => '28.0.0']);
    $this->destination = StandaloneDocker::where('server_id', $this->server->id)->firstOrFail();
    $this->environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);

    $this->commands = collect();
    Process::fake(function ($process) {
        $command = remoteProcessScript($process);
        $command = is_array($command) ? implode(' ', $command) : $command;
        $this->commands->push($command);
        if (str_contains($command, 'docker ps -a --filter')) {
            return Process::result(output: json_encode(['ID' => 'c1', 'Names' => $this->application->uuid.'-111111111111', 'Labels' => '', 'State' => 'running']));
        }

        return Process::result(output: str_contains($command, 'du -b') ? '128' : '');
    });
});

function disabledScheduleBackup(object $test): ScheduledDatabaseBackup
{
    $database = create_standalone_postgresql($test->environment->id, $test->destination, ['status' => 'running:healthy']);

    return ScheduledDatabaseBackup::create([
        'team_id' => $test->team->id, 'enabled' => true, 'save_s3' => false, 'frequency' => '0 3 * * *',
        'database_id' => $database->id, 'database_type' => $database->getMorphClass(),
    ]);
}

function disabledScheduleOccurrence(string $key, string $type, int $id, int $minutesAgo = 0): ScheduledJobDelivery
{
    return ScheduledJobDelivery::create([
        'schedule_key' => $key, 'scheduled_for' => now()->subMinutes($minutesAgo)->startOfMinute(), 'job_type' => $type,
        'resource_id' => $id, 'status' => 'enqueued', 'enqueued_at' => now()->subMinutes($minutesAgo),
    ]);
}

it('does not back up when the schedule was disabled while its occurrence waited in the queue', function () {
    $backup = disabledScheduleBackup($this);
    $occurrence = disabledScheduleOccurrence("scheduled-backup:{$backup->id}", 'database-backup', $backup->id);
    $job = new DatabaseBackupJob($backup, $occurrence->uuid);

    // The user turns the schedule off while the job waits in a busy queue.
    $backup->update(['enabled' => false]);
    $job->handle();

    expect($this->commands->contains(fn (string $c) => str_contains($c, 'pg_dump')))->toBeFalse()
        ->and(ScheduledDatabaseBackupExecution::count())->toBe(0)
        ->and($occurrence->fresh()->status)->toBe('skipped');
});

it('does not run a lost occurrence of a disabled backup schedule late', function () {
    $backup = disabledScheduleBackup($this);
    disabledScheduleOccurrence("scheduled-backup:{$backup->id}", 'database-backup', $backup->id, minutesAgo: 90);
    $backup->update(['enabled' => false]);

    // The scheduler publishes a lost backup occurrence again for up to 24 hours. The sync queue runs the job.
    app(ScheduledJobDeliveryService::class)->recoverStaleEnqueued();

    expect($this->commands->contains(fn (string $c) => str_contains($c, 'pg_dump')))->toBeFalse();
});

it('does not run a scheduled task that was disabled while its occurrence waited in the queue', function () {
    $this->application = Application::factory()->create([
        'environment_id' => $this->environment->id, 'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(), 'status' => 'running',
    ]);
    $task = ScheduledTask::factory()->create([
        'team_id' => $this->team->id, 'application_id' => $this->application->id, 'container' => null,
        'command' => 'rm -rf /data/old-exports', 'enabled' => true,
    ]);
    $occurrence = disabledScheduleOccurrence("scheduled-task:{$task->id}", 'scheduled-task', $task->id);
    $job = new ScheduledTaskJob($task, $occurrence->uuid);

    $task->update(['enabled' => false]);
    $job->handle();

    expect($this->commands->contains(fn (string $c) => str_contains($c, 'rm -rf /data/old-exports')))->toBeFalse();
});

it('still runs "Backup now" of a disabled schedule', function () {
    $backup = disabledScheduleBackup($this);
    $backup->update(['enabled' => false]);

    (new DatabaseBackupJob($backup))->handle();

    expect($this->commands->contains(fn (string $c) => str_contains($c, 'pg_dump')))->toBeTrue();
});
