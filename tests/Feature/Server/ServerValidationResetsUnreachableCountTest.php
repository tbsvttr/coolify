<?php

use App\Jobs\ServerConnectionCheckJob;
use App\Models\PrivateKey;
use App\Models\Server;
use App\Models\Team;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

uses(RefreshDatabase::class);

it('needs UNREACHABLE_THRESHOLD failed checks again after a server was validated successfully', function () {
    Storage::fake('ssh-keys');
    Sleep::fake();
    $team = Team::factory()->create();
    $server = Server::factory()->create([
        'team_id' => $team->id,
        'private_key_id' => PrivateKey::factory()->create(['team_id' => $team->id])->id,
    ]);
    // The server was down for a while.
    $server->forceFill(['unreachable_count' => 5])->save();
    $server->settings->update(['is_reachable' => false, 'is_usable' => false]);

    // The user clicks "Validate Server": the connection works again.
    Process::fake();
    expect($server->refresh()->validateConnection()['uptime'])->toBeTrue()
        ->and((bool) $server->settings->refresh()->is_reachable)->toBeTrue();

    // The next scheduled check hits one short network problem.
    Process::fake(['*' => Process::result(errorOutput: 'ssh: connect to host: Connection timed out', exitCode: 255)]);
    (new ServerConnectionCheckJob($server->refresh()))->handle();

    // One failure after a successful validation is below UNREACHABLE_THRESHOLD (2 consecutive failures).
    expect((bool) $server->settings->refresh()->is_reachable)->toBeTrue();
});
