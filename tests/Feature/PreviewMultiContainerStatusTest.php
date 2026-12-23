<?php

use App\Actions\Docker\GetContainersStatus;
use App\Jobs\PushServerUpdateJob;
use App\Models\Application;
use App\Models\ApplicationPreview;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    InstanceSettings::forceCreate(['id' => 0, 'fqdn' => 'https://coolify.test']);
    $team = Team::factory()->create();
    $this->server = Server::factory()->create(['team_id' => $team->id]);
    $this->server->settings->update(['is_reachable' => true, 'is_usable' => true]);
    $destination = StandaloneDocker::where('server_id', $this->server->id)->firstOrFail();
    $this->application = Application::factory()->create([
        'environment_id' => Project::factory()->create(['team_id' => $team->id])->environments()->firstOrFail()->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'build_pack' => 'dockercompose',
        'status' => 'running:healthy',
    ]);
    $this->preview = ApplicationPreview::create([
        'application_id' => $this->application->id,
        'pull_request_id' => 7,
        'pull_request_html_url' => 'https://github.com/example/repo/pull/7',
        'status' => 'running:healthy',
    ]);
    $this->previewLabels = fn (string $service) => [
        'coolify.managed' => 'true',
        'coolify.applicationUuid' => $this->application->uuid,
        'coolify.pullRequestId' => '7',
        'com.docker.compose.service' => $service,
    ];
});

it('aggregates the containers of a Compose preview reported by Sentinel', function (array $order) {
    $containers = [
        'web' => ['state' => 'running', 'health_status' => 'healthy'],
        'worker' => ['state' => 'exited', 'health_status' => null],
    ];
    $data = ['containers' => array_map(fn (string $service) => [
        'name' => "{$service}-{$this->application->uuid}-pr-7",
        ...$containers[$service],
        'labels' => ($this->previewLabels)($service),
    ], $order)];

    (new PushServerUpdateJob($this->server, $data))->handle();

    expect($this->preview->fresh()->status)->toBe('degraded:unhealthy');
})->with([
    'exited container reported last' => [['web', 'worker']],
    'exited container reported first' => [['worker', 'web']],
]);

it('aggregates the containers of a Compose preview found by the server check', function (array $order) {
    $states = [
        'web' => ['Status' => 'running', 'Health' => ['Status' => 'healthy']],
        'worker' => ['Status' => 'exited'],
    ];
    $containers = collect($order)->map(fn (string $service) => [
        'Name' => "/{$service}-{$this->application->uuid}-pr-7",
        'State' => $states[$service],
        'Config' => ['Labels' => ($this->previewLabels)($service)],
    ]);

    GetContainersStatus::run($this->server, $containers, collect());

    expect($this->preview->fresh()->status)->toBe('degraded:unhealthy');
})->with([
    'exited container found last' => [['web', 'worker']],
    'exited container found first' => [['worker', 'web']],
]);

it('keeps the status of a preview whose containers all run', function () {
    $data = ['containers' => array_map(fn (string $service) => [
        'name' => "{$service}-{$this->application->uuid}-pr-7",
        'state' => 'running',
        'health_status' => 'healthy',
        'labels' => ($this->previewLabels)($service),
    ], ['web', 'worker'])];

    (new PushServerUpdateJob($this->server, $data))->handle();

    expect($this->preview->fresh()->status)->toBe('running:healthy');
});
