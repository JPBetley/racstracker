<?php

use App\Enums\GameBindingStatus;
use App\Enums\TeamRole;
use App\Jobs\GameAccounts\RedeemBindCode;
use App\Jobs\GameAccounts\SendBindCode;
use App\Jobs\GameAccounts\TestGameAccount;
use App\LastWar\Game\DeviceBinding;
use App\LastWar\Game\Exceptions\CommandFailedException;
use App\LastWar\Game\Exceptions\GateServerException;
use App\LastWar\Game\GameClient;
use App\LastWar\Game\GuestDevice;
use App\Models\GameAccount;
use App\Models\GameAccountBinding;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Mockery\MockInterface;
use Tests\Support\FakeGameTransport;
use Tests\Support\GameFixtures;

beforeEach(function () {
    $this->owner = User::factory()->create();
    $this->team = $this->owner->currentTeam;
    RateLimiter::clear('game-bind-code:'.$this->team->id);
});

function wizard(User $user)
{
    return Livewire::actingAs($user)->test('pages::teams.game-account');
}

test('guests are redirected from the game account page', function () {
    $this->get(route('team-settings.game-account', ['current_team' => $this->team]))->assertRedirect(route('login'));
});

test('members without the update permission cannot open the wizard', function () {
    $member = User::factory()->create();
    $this->team->members()->attach($member, ['role' => TeamRole::Member->value]);
    $member->switchTeam($this->team);

    $this->actingAs($member)
        ->get(route('team-settings.game-account', ['current_team' => $this->team]))
        ->assertForbidden();
});

test('an owner sees the empty state and can open the wizard', function () {
    $this->actingAs($this->owner)
        ->get(route('team-settings.game-account', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee('No game account connected');

    wizard($this->owner)
        ->call('start')
        ->assertSet('step', 1)
        ->call('prepared')
        ->assertHasErrors('acknowledged')
        ->set('acknowledged', true)
        ->call('prepared')
        ->assertHasNoErrors()
        ->assertSet('step', 2);
});

test('sending a code records the bind and queues the request', function () {
    Queue::fake();

    $component = wizard($this->owner)
        ->call('start')
        ->set('acknowledged', true)
        ->call('prepared')
        ->set('email', ' farm@example.com ')
        ->call('sendCode')
        ->assertHasNoErrors();

    $binding = GameAccountBinding::sole();

    expect($binding->team_id)->toBe($this->team->id)
        ->and($binding->user_id)->toBe($this->owner->id)
        ->and($binding->email)->toBe('farm@example.com')
        ->and($binding->status)->toBe(GameBindingStatus::SendingCode);

    $component->assertSet('bindingId', $binding->id)
        ->assertSet('step', 2)
        ->assertSee('Asking the game to send a code');

    Queue::assertPushed(SendBindCode::class, fn (SendBindCode $job) => $job->binding->is($binding));
});

test('code requests are rate limited per team', function () {
    Queue::fake();

    $component = wizard($this->owner)->set('phase', 'email')->set('email', 'farm@example.com');

    foreach (range(1, 5) as $_) {
        $component->call('sendCode')->assertHasNoErrors();
    }

    $component->call('sendCode')->assertHasErrors('email');

    expect(GameAccountBinding::count())->toBe(5);
});

test('the send job stores the guest device and moves to the code step', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->create(['email' => 'farm@example.com']);

    $this->mock(DeviceBinding::class, fn (MockInterface $mock) => $mock->shouldReceive('requestCode')
        ->once()->with('farm@example.com')->andReturn(new GuestDevice('device_n3d', '2002', 'guest-token', 'APS12')));

    SendBindCode::dispatchSync($binding);

    $binding->refresh();

    expect($binding->status)->toBe(GameBindingStatus::CodeSent)
        ->and($binding->device_id)->toBe('device_n3d')
        ->and($binding->guest_uid)->toBe('2002')
        ->and($binding->guest_token)->toBe('guest-token')
        ->and($binding->guest_zone)->toBe('APS12')
        ->and($binding->code_sent_at)->not->toBeNull();

    wizard($this->owner)->set('bindingId', $binding->id)
        ->assertSet('step', 3)
        ->assertSee('farm@example.com')
        ->assertSee('Any earlier code sent to this address still works');
});

test('a failed send returns to the email step with the error', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->create();

    $this->mock(DeviceBinding::class, fn (MockInterface $mock) => $mock->shouldReceive('requestCode')
        ->andThrow(new GateServerException('Every gate host failed check-version.')));

    SendBindCode::dispatchSync($binding);

    expect($binding->fresh()->status)->toBe(GameBindingStatus::Failed);

    wizard($this->owner)->set('bindingId', $binding->id)
        ->assertSet('step', 2)
        ->assertSee('Every gate host failed check-version.');
});

test('a job ignores a bind the wizard has moved past', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->codeSent()->create();

    $this->mock(DeviceBinding::class, fn (MockInterface $mock) => $mock->shouldNotReceive('requestCode'));

    SendBindCode::dispatchSync($binding);

    expect($binding->fresh()->status)->toBe(GameBindingStatus::CodeSent);
});

test('entering the code queues its redemption', function () {
    Queue::fake();
    $binding = GameAccountBinding::factory()->for($this->team)->codeSent()->create();

    wizard($this->owner)->set('bindingId', $binding->id)
        ->set('code', ' 123 456 ')
        ->call('redeemCode')
        ->assertHasNoErrors()
        ->assertSee('Checking the code');

    expect($binding->fresh()->status)->toBe(GameBindingStatus::Verifying);

    Queue::assertPushed(RedeemBindCode::class, fn (RedeemBindCode $job) => $job->code === '123456' && $job->binding->is($binding));
});

test('the redeem job binds the account to the team', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->codeSent()->create([
        'email' => 'farm@example.com',
        'status' => GameBindingStatus::Verifying,
    ]);

    $this->mock(DeviceBinding::class, fn (MockInterface $mock) => $mock->shouldReceive('redeemCode')->once()
        ->withArgs(fn (GuestDevice $guest, $email, $code, $team) => $guest->deviceId === $binding->device_id
            && $guest->gameUid === $binding->guest_uid && $guest->accessToken === $binding->guest_token
            && $email === 'farm@example.com' && $code === '123456' && $team->is($this->team))
        ->andReturn(GameAccount::factory()->for($this->team)->create(['game_uid' => '1001', 'zone' => 'APS783'])));

    RedeemBindCode::dispatchSync($binding, '123456');

    $binding->refresh();

    expect($binding->status)->toBe(GameBindingStatus::Bound)
        ->and($binding->game_uid)->toBe('1001')
        ->and($binding->zone)->toBe('APS783');

    wizard($this->owner)->set('bindingId', $binding->id)->assertSet('step', 4)->assertSee('Player 1001 on server APS783');
});

test('a rejected code goes back to the code step with an explanation', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->codeSent()->create(['status' => GameBindingStatus::Verifying]);

    $this->mock(DeviceBinding::class, fn (MockInterface $mock) => $mock->shouldReceive('redeemCode')
        ->andThrow(new CommandFailedException('account.login.new', 'E200')));

    RedeemBindCode::dispatchSync($binding, '000000');

    $binding->refresh();

    expect($binding->status)->toBe(GameBindingStatus::CodeSent)
        ->and($binding->error)->toContain('did not accept that code (error E200)');
});

test('the redeem job is encrypted on the queue because it carries the code', function () {
    expect(new RedeemBindCode(GameAccountBinding::factory()->make(), '123456'))
        ->toBeInstanceOf(ShouldBeEncrypted::class);
});

test('the connection test records the account alliance and offers to use it', function () {
    GameAccount::factory()->for($this->team)->create();
    $binding = GameAccountBinding::factory()->for($this->team)->bound()->create(['status' => GameBindingStatus::Testing]);
    $allianceId = str_repeat('ab', 16);

    $this->mock(GameClient::class, fn (MockInterface $client) => $client->shouldReceive('connect')->once()
        ->andReturn(GameFixtures::session(new FakeGameTransport, GameFixtures::init($allianceId))));

    TestGameAccount::dispatchSync($binding);

    expect($binding->fresh()->status)->toBe(GameBindingStatus::Ready)
        ->and($binding->fresh()->alliance_id)->toBe($allianceId);

    wizard($this->owner)->set('bindingId', $binding->id)
        ->assertSee('This team has no alliance ID yet')
        ->call('useAllianceId')
        ->assertSee('member of this team');

    expect($this->team->fresh()->alliance_id)->toBe($allianceId);
});

test('the connection test warns when the account is in another alliance', function () {
    $this->team->update(['alliance_id' => str_repeat('cd', 16)]);
    $binding = GameAccountBinding::factory()->for($this->team)->bound()->create([
        'status' => GameBindingStatus::Ready,
        'alliance_id' => str_repeat('ab', 16),
    ]);

    wizard($this->owner)->set('bindingId', $binding->id)->assertSee('This account is in a different alliance');
});

test('a failed connection test stays on the test step so it can be retried', function () {
    GameAccount::factory()->for($this->team)->create();
    $binding = GameAccountBinding::factory()->for($this->team)->bound()->create(['status' => GameBindingStatus::Testing]);

    $this->mock(GameClient::class, fn (MockInterface $client) => $client->shouldReceive('connect')
        ->andThrow(new GateServerException('The gate server rejected the token.')));

    TestGameAccount::dispatchSync($binding);

    expect($binding->fresh()->status)->toBe(GameBindingStatus::Bound);

    Queue::fake();

    wizard($this->owner)->set('bindingId', $binding->id)
        ->assertSee('The gate server rejected the token.')
        ->call('testConnection');

    expect($binding->fresh()->status)->toBe(GameBindingStatus::Testing);
    Queue::assertPushed(TestGameAccount::class);
});

test('a job that goes quiet is given up on so the admin can retry', function () {
    $binding = GameAccountBinding::factory()->for($this->team)->codeSent()->create(['status' => GameBindingStatus::Verifying]);
    GameAccountBinding::whereKey($binding->id)->update(['updated_at' => now()->subMinutes(5)]);

    wizard($this->owner)->set('bindingId', $binding->id)->call('checkProgress')->assertSet('step', 3);

    expect($binding->fresh()->status)->toBe(GameBindingStatus::CodeSent)
        ->and($binding->fresh()->error)->toContain('took too long');
});

test('another team\'s bind cannot be opened from the url', function () {
    $other = GameAccountBinding::factory()->codeSent()->create();

    wizard($this->owner)->set('bindingId', $other->id)->assertSet('step', 0);

    Livewire::actingAs($this->owner)->withQueryParams(['setup' => $other->id])
        ->test('pages::teams.game-account')
        ->assertSet('bindingId', null);
});

test('a connected account is summarized and can be disconnected', function () {
    GameAccount::factory()->for($this->team)->create(['game_uid' => '1001', 'last_error' => 'The game server rejected the login (ec=28, E005).']);

    wizard($this->owner)
        ->assertSee('1001')
        ->assertSee('The last login failed')
        ->call('disconnect')
        ->assertSee('No game account connected');

    expect($this->team->gameAccount()->exists())->toBeFalse();
});

test('the team settings page links admins to the wizard', function () {
    $this->actingAs($this->owner)
        ->get(route('team-settings.edit', ['current_team' => $this->team]))
        ->assertOk()
        ->assertSee(route('team-settings.game-account', ['current_team' => $this->team]));
});
