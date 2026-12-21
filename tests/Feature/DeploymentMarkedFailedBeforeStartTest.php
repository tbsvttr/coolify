<?php

use App\Enums\ApplicationDeploymentStatus;
use App\Jobs\ApplicationDeploymentJob;
use App\Models\Application;
use App\Models\ApplicationDeploymentQueue;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Queue::fake();
    Notification::fake();
    Sleep::fake();
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0]);

    $team = Team::factory()->create();
    $key = PrivateKey::factory()->create(['team_id' => $team->id]);
    $this->server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id, 'ip' => '203.0.113.51']);
    $this->server->settings->forceFill([
        'is_reachable' => true,
        'is_usable' => true,
        'ssh_host_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
    ])->saveQuietly();
    $this->destination = StandaloneDocker::where('server_id', $this->server->id)->firstOrFail();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = $project->environments()->first() ?? Environment::factory()->create(['project_id' => $project->id]);
    $this->application = new Application;
    $this->application->forceFill([
        'name' => 'queued-job-app',
        'git_repository' => '',
        'git_branch' => '',
        'build_pack' => 'dockerimage',
        'docker_registry_image_name' => 'nginx',
        'docker_registry_image_tag' => 'alpine',
        'ports_exposes' => '80',
        'environment_id' => $environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ])->save();

    $this->remoteCommands = 0;
    Process::fake(function (PendingProcess $process) {
        $this->remoteCommands++;
        $text = (is_array($process->command) ? implode(' ', $process->command) : (string) $process->command)."\n".(is_string($process->input) ? $process->input : '');

        return Process::result(output: match (true) {
            str_contains($text, 'docker version --format') => '27.0.1',
            str_contains($text, 'docker buildx version') => 'available',
            str_contains($text, 'echo $HOME') => '/root',
            default => '',
        });
    });
});

function queuedJobDeployment(string $status): ApplicationDeploymentQueue
{
    return ApplicationDeploymentQueue::create([
        'application_id' => test()->application->id,
        'deployment_uuid' => 'queuedjob'.substr(md5($status), 0, 8),
        'server_id' => test()->server->id,
        'destination_id' => test()->destination->id,
        'commit' => 'HEAD',
        'pull_request_id' => 0,
        'status' => $status,
    ]);
}

test('an in-progress deployment runs to finished', function () {
    $deployment = queuedJobDeployment(ApplicationDeploymentStatus::IN_PROGRESS->value);

    (new ApplicationDeploymentJob($deployment->id))->handle();

    expect($deployment->fresh()->status)->toBe('finished');
});

test('a deployment marked failed while its job waited in the queue does not run', function () {
    // The job was pushed to Redis while the deployment was in progress.
    $deployment = queuedJobDeployment(ApplicationDeploymentStatus::IN_PROGRESS->value);
    $job = new ApplicationDeploymentJob($deployment->id);

    // At a restart, app:init marks every in-progress deployment as failed, and the job stays in Redis.
    ApplicationDeploymentQueue::whereKey($deployment->id)->update([
        'status' => ApplicationDeploymentStatus::FAILED->value,
        'finished_at' => now(),
    ]);

    // Horizon starts and runs the pending job.
    $this->remoteCommands = 0;
    $job->handle();

    expect($deployment->fresh()->status)->toBe('failed')
        ->and($this->remoteCommands)->toBe(0);
});
