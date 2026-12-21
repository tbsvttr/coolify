<?php

use App\Jobs\ServerStorageSaveJob;
use App\Livewire\Project\CloneMe;
use App\Livewire\Project\Shared\ResourceOperations;
use App\Models\Application;
use App\Models\Environment;
use App\Models\LocalFileVolume;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandalonePostgresql;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    Server::flushIdentityMap();
    Queue::fake([ServerStorageSaveJob::class]);
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create();
    $this->user->teams()->attach($this->team, ['role' => 'owner']);
    $this->server = Server::factory()->create(['team_id' => $this->team->id]);
    $this->destination = $this->server->standaloneDockers()->firstOrFail();
    $this->environment = Environment::factory()->create(['project_id' => Project::factory()->create(['team_id' => $this->team->id])->id]);
    $this->actingAs($this->user);
    session(['currentTeam' => $this->team]);
});

it('gives a cloned application file mount a path in the directory of the clone', function () {
    $source = Application::factory()->create([
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    LocalFileVolume::create([
        'fs_path' => $source->workdir().'/etc/nginx/nginx.conf',
        'mount_path' => '/etc/nginx/nginx.conf',
        'content' => 'source config',
        'resource_id' => $source->id,
        'resource_type' => $source->getMorphClass(),
    ]);

    Livewire::test(ResourceOperations::class, ['resource' => $source])
        ->call('cloneTo', $this->destination->uuid);

    $clone = Application::query()->whereKeyNot($source->id)->sole();
    $cloneFile = $clone->fileStorages()->sole();

    expect($cloneFile->fs_path)->toBe($clone->workdir().'/etc/nginx/nginx.conf');
});

it('gives a cloned database file mount a path in the directory of the clone', function () {
    $source = StandalonePostgresql::create([
        'name' => 'pg',
        'image' => 'postgres:16-alpine',
        'postgres_user' => 'postgres',
        'postgres_password' => 'password',
        'postgres_db' => 'postgres',
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    LocalFileVolume::create([
        'fs_path' => $source->workdir().'/conf/extra.conf',
        'mount_path' => '/etc/postgresql/extra.conf',
        'content' => 'source config',
        'resource_id' => $source->id,
        'resource_type' => $source->getMorphClass(),
    ]);

    Livewire::test(ResourceOperations::class, ['resource' => $source])
        ->call('cloneTo', $this->destination->uuid);

    $clone = StandalonePostgresql::query()->whereKeyNot($source->id)->sole();

    expect($clone->fileStorages()->sole()->fs_path)->toBe($clone->workdir().'/conf/extra.conf');
});

it('gives a database file mount a path in the directory of the clone when the environment is cloned', function () {
    $source = StandalonePostgresql::create([
        'name' => 'pg',
        'image' => 'postgres:16-alpine',
        'postgres_user' => 'postgres',
        'postgres_password' => 'password',
        'postgres_db' => 'postgres',
        'environment_id' => $this->environment->id,
        'destination_id' => $this->destination->id,
        'destination_type' => $this->destination->getMorphClass(),
    ]);
    LocalFileVolume::create([
        'fs_path' => $source->workdir().'/conf/extra.conf',
        'mount_path' => '/etc/postgresql/extra.conf',
        'content' => 'source config',
        'resource_id' => $source->id,
        'resource_type' => $source->getMorphClass(),
    ]);

    Livewire::test(CloneMe::class, [
        'project_uuid' => $this->environment->project->uuid,
        'environment_uuid' => $this->environment->uuid,
    ])
        ->set('selectedDestination', $this->destination->uuid)
        ->set('newName', 'cloned-env')
        ->call('clone', 'environment')
        ->assertHasNoErrors();

    $clone = StandalonePostgresql::query()->whereKeyNot($source->id)->sole();

    expect($clone->fileStorages()->sole()->fs_path)->toBe($clone->workdir().'/conf/extra.conf');
});
