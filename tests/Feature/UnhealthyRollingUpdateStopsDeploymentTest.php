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

it('stops a rolling update whose new container is unhealthy before the post-deployment command', function () {
    Server::flushIdentityMap();
    Queue::fake();
    Notification::fake();
    Sleep::fake();
    config(['constants.ssh.mux_enabled' => false]);
    InstanceSettings::forceCreate(['id' => 0]);

    $team = Team::factory()->create();
    $key = PrivateKey::factory()->create(['team_id' => $team->id]);
    $server = Server::factory()->create(['team_id' => $team->id, 'private_key_id' => $key->id, 'ip' => '203.0.113.53']);
    $server->settings->forceFill([
        'is_reachable' => true,
        'is_usable' => true,
        'ssh_host_key' => 'ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIOMqqnkVzrm0SdG6UOoqKLsabgH5C9okWi0dh2l9GKJl',
    ])->saveQuietly();
    $destination = StandaloneDocker::where('server_id', $server->id)->firstOrFail();
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = $project->environments()->first() ?? Environment::factory()->create(['project_id' => $project->id]);
    $application = new Application;
    $application->forceFill([
        'uuid' => 'unhealthyroll00000000001',
        'name' => 'unhealthy-rolling',
        'git_repository' => '',
        'git_branch' => '',
        'build_pack' => 'dockerimage',
        'docker_registry_image_name' => 'nginx',
        'docker_registry_image_tag' => 'alpine',
        'ports_exposes' => '80',
        'fqdn' => 'https://rolling.example.com',
        'health_check_enabled' => true,
        'post_deployment_command' => 'php artisan migrate --force',
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
    ])->save();

    $sent = [];
    Process::fake(function (PendingProcess $process) use (&$sent) {
        $text = (is_array($process->command) ? implode(' ', $process->command) : (string) $process->command)."\n".(is_string($process->input) ? $process->input : '');
        $sent[] = $text;

        return Process::result(output: match (true) {
            str_contains($text, 'docker version --format') => '27.0.1',
            str_contains($text, 'docker buildx version') => 'available',
            str_contains($text, 'echo $HOME') => '/root',
            // The container of the last deployment runs.
            str_contains($text, 'label=coolify.applicationUuid=unhealthyroll00000000001') => '{"ID":"0a1b2c3d4e5f","Names":"unhealthyroll00000000001-20251231T120000","State":"running","Status":"Up 12 hours","Labels":"coolify.applicationUuid=unhealthyroll00000000001,coolify.pullRequestId=0"}',
            // The new container never becomes healthy.
            str_contains($text, '.State.Health.Status') => '"unhealthy"',
            default => '',
        });
    });

    $deployment = ApplicationDeploymentQueue::create([
        'application_id' => $application->id,
        'deployment_uuid' => 'unhealthydeploy000000001',
        'server_id' => $server->id,
        'destination_id' => $destination->id,
        'commit' => 'HEAD',
        'pull_request_id' => 0,
        'status' => ApplicationDeploymentStatus::IN_PROGRESS->value,
    ]);

    $job = new ApplicationDeploymentJob($deployment->id);
    try {
        $job->handle();
    } catch (Throwable $e) {
        $job->failed($e);
    }

    $deployment->refresh();
    $postDeploymentCommandRuns = collect($sent)->filter(fn (string $text) => str_contains($text, 'php artisan migrate --force'))->count();
    expect($deployment->status)->toBe('failed')
        ->and($postDeploymentCommandRuns)->toBe(0)
        ->and($deployment->logs)->not->toContain('Rolling update completed.');
});
