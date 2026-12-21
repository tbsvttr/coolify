<?php

use App\Enums\ServerRole;
use App\Jobs\ServerCheckJob;
use App\Models\Application;
use App\Models\Environment;
use App\Models\InstanceSettings;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;

uses(RefreshDatabase::class);

it('shows a multi-server application as degraded, not exited, when only an additional server is unreachable', function () {
    Server::flushIdentityMap();
    InstanceSettings::forceCreate(['id' => 0, 'instance_timezone' => 'UTC']);
    Process::fake();
    $team = Team::factory()->create();
    $primary = Server::factory()->create(['team_id' => $team->id]);
    $additional = Server::factory()->create(['team_id' => $team->id]);
    $primary->settings->update(['server_role' => ServerRole::BOTH, 'is_reachable' => true, 'is_usable' => true]);
    $project = Project::factory()->create(['team_id' => $team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);
    $primaryDestination = StandaloneDocker::where('server_id', $primary->id)->firstOrFail();
    $additionalDestination = StandaloneDocker::where('server_id', $additional->id)->firstOrFail();
    $application = Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $primaryDestination->id,
        'destination_type' => $primaryDestination->getMorphClass(),
        'status' => 'running:healthy',
    ]);
    $application->additional_servers()->attach($additional->id, ['standalone_docker_id' => $additionalDestination->id, 'status' => 'running:healthy']);

    // Only the additional server goes down; the primary server still runs the application.
    // The status check of the primary (ComplexStatusCheck) already recorded the additional server as exited.
    $application->additional_servers()->updateExistingPivot($additional->id, ['status' => 'exited']);
    expect($application->refresh()->status)->toBe('degraded:healthy');
    $additional->settings->update(['server_role' => ServerRole::BOTH, 'is_reachable' => false, 'is_usable' => false]);

    (new ServerCheckJob($additional->refresh()))->handle();

    // The primary server still runs the application, so it must not be reported as exited.
    expect($application->refresh()->status)->toBe('degraded:healthy')
        ->and($application->additional_servers()->sole()->pivot->status)->toBe('exited');
});
