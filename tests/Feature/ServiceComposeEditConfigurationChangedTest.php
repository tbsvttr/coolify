<?php

use App\Models\Environment;
use App\Models\Project;
use App\Models\Server;
use App\Models\Service;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(fn () => Server::flushIdentityMap());

it('reports a pending configuration change after the compose file of a running service is edited', function (string $before, string $after) {
    $team = Team::factory()->create();
    $server = Server::factory()->create(['team_id' => $team->id]);
    $destination = $server->standaloneDockers()->firstOrFail();
    $environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $team->id])->id]);
    $service = Service::factory()->create([
        'server_id' => $server->id,
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'docker_compose_raw' => $before,
    ]);
    $service->parse();
    // What a start stores: the configuration that now runs.
    $service->isConfigurationChanged(save: true);
    expect($service->fresh()->isConfigurationChanged())->toBeFalse();

    // What StackForm::submit() does when the user saves the edited compose file.
    $service = $service->fresh();
    $service->docker_compose_raw = $after;
    $service->save();
    $service->parse();

    expect($service->fresh()->isConfigurationChanged())->toBeTrue();
})->with([
    'published port' => ["services:\n  web:\n    image: nginx:alpine\n    ports:\n      - '8080:80'\n", "services:\n  web:\n    image: nginx:alpine\n    ports:\n      - '9090:80'\n"],
    'command' => ["services:\n  web:\n    image: nginx:alpine\n    command: ['nginx', '-g', 'daemon off;']\n", "services:\n  web:\n    image: nginx:alpine\n    command: ['nginx-debug', '-g', 'daemon off;']\n"],
    'literal environment value' => ["services:\n  web:\n    image: nginx:alpine\n    environment:\n      MODE: one\n", "services:\n  web:\n    image: nginx:alpine\n    environment:\n      MODE: two\n"],
]);
