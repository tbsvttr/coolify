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
    $this->server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id, 'ip' => '203.0.113.52']);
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
        'name' => 'snapshot-app',
        'git_repository' => '',
        'git_branch' => '',
        'build_pack' => 'dockerimage',
        'docker_registry_image_name' => 'nginx',
        'docker_registry_image_tag' => 'alpine',
        'ports_exposes' => '80',
        'fqdn' => 'https://old.example.com',
        'environment_id' => $environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ])->save();

    $this->editDuringStart = null;
    $this->sentToServer = '';
    Process::fake(function (PendingProcess $process) {
        $text = (is_array($process->command) ? implode(' ', $process->command) : (string) $process->command)."\n".(is_string($process->input) ? $process->input : '');
        $this->sentToServer .= $text."\n";
        if (str_contains($text, 'up --build -d') && $this->editDuringStart) {
            ($this->editDuringStart)();
            $this->editDuringStart = null;
        }

        return Process::result(output: match (true) {
            str_contains($text, 'docker version --format') => '27.0.1',
            str_contains($text, 'docker buildx version') => 'available',
            str_contains($text, 'echo $HOME') => '/root',
            default => '',
        });
    });
});

test('a domain saved while the deployment starts the containers is still a pending change afterwards', function () {
    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $this->application->id,
        'deployment_uuid' => 'snapshotdeploy0000000001',
        'server_id' => $this->server->id,
        'destination_id' => $this->destination->id,
        'commit' => 'HEAD',
        'pull_request_id' => 0,
        'status' => ApplicationDeploymentStatus::IN_PROGRESS->value,
    ]);
    // The user saves a new domain while the containers of the deployment start (their labels use the old domain).
    $this->editDuringStart = fn () => Application::whereKey($this->application->id)->update(['fqdn' => 'https://new.example.com']);

    (new ApplicationDeploymentJob($deployment->id))->handle();

    $deployment->refresh();
    $snapshotFqdn = collect(data_get($deployment->configuration_snapshot, 'sections.domains.items'))->firstWhere('key', 'fqdn')['compare_value'] ?? null;
    expect($deployment->status)->toBe('finished')
        // The containers got the labels of the old domain; the new one never reached the server.
        ->and($this->sentToServer)->toContain('old.example.com')->not->toContain('new.example.com')
        // So the snapshot of this deployment must hold the old domain ...
        ->and($snapshotFqdn)->toBe('https://old.example.com')
        // ... and the new domain is still a pending change (the "redeploy needed" state).
        ->and($this->application->fresh()->hasPendingDeploymentConfigurationChanges())->toBeTrue();
});
