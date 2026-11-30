<?php

namespace Tests\Feature;

use App\Events\PlayerJoined;
use App\Events\RoundFinished;
use App\Events\RoundStarted;
use App\Events\TournamentFinished;
use App\Models\GrandPrixRound;
use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class GrandPrixModeTest extends TestCase
{
    use RefreshDatabase;

    private function createTwoPlayerTournament(array $overrides = []): array
    {
        $room = Room::create(array_merge([
            'code' => '7777',
            'mode' => 'grand_prix',
            'status' => 'waiting',
            'max_players' => 4,
            'total_rounds' => 2,
            'max_guesses' => 5,
            'time_limit' => 60,
            'current_round' => 0,
        ], $overrides));

        $host = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Host',
            'session_id' => 'host-session',
            'is_host' => true,
        ]);

        $guest = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Guest',
            'session_id' => 'guest-session',
            'is_host' => false,
        ]);

        return [$room, $host, $guest];
    }

    public function test_grand_prix_events_implement_should_broadcast(): void
    {
        $this->assertTrue(is_subclass_of(RoundStarted::class, ShouldBroadcast::class));
        $this->assertTrue(is_subclass_of(RoundFinished::class, ShouldBroadcast::class));
        $this->assertTrue(is_subclass_of(TournamentFinished::class, ShouldBroadcast::class));
    }

    public function test_create_validates_tournament_settings(): void
    {
        $this->post(route('grand-prix.create'), [
            'player_name' => 'Host',
            'max_players' => 11,
            'total_rounds' => 11,
            'max_guesses' => 3,
            'time_limit' => 10,
        ])->assertSessionHasErrors([
            'max_players',
            'total_rounds',
            'max_guesses',
            'time_limit',
        ]);

        $this->post(route('grand-prix.create'), [
            'player_name' => 'Host',
            'max_players' => 4,
            'total_rounds' => 3,
            'max_guesses' => 10,
            'time_limit' => 120,
        ])->assertRedirect();

        $room = Room::firstOrFail();
        $this->assertSame('grand_prix', $room->mode);
        $this->assertSame(4, $room->max_players);
        $this->assertSame(3, $room->total_rounds);
    }

    public function test_direct_join_validates_request_and_enforces_capacity(): void
    {
        Event::fake();

        // Missing fields fail validation
        $this->post(route('grand-prix.join'), [])
            ->assertSessionHasErrors(['player_name', 'code']);

        // Unknown room code returns validation error instead of 404
        $this->post(route('grand-prix.join'), [
            'player_name' => 'Guest',
            'code' => '9999',
        ])->assertSessionHasErrors(['code' => 'Room not found.']);

        $room = Room::create([
            'code' => '8888',
            'mode' => 'grand_prix',
            'status' => 'waiting',
            'max_players' => 2,
            'total_rounds' => 3,
            'max_guesses' => 10,
            'time_limit' => 120,
        ]);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Host',
            'session_id' => 'host-session',
            'is_host' => true,
        ]);

        // Second player joins successfully
        $this->post(route('grand-prix.join'), [
            'player_name' => 'Guest',
            'code' => '8888',
        ])->assertRedirect(route('grand-prix.room', '8888'));

        Event::assertDispatched(PlayerJoined::class, fn (PlayerJoined $e) =>
            $e->broadcastWith()['room_status'] === 'waiting'
        );

        // Same session rejoining reuses existing player
        $this->post(route('grand-prix.join'), [
            'player_name' => 'Guest',
            'code' => '8888',
        ])->assertRedirect(route('grand-prix.room', '8888'));
        $this->assertSame(2, $room->players()->count());

        // Third player from new session is rejected
        $this->flushSession();
        $this->post(route('grand-prix.join'), [
            'player_name' => 'Third',
            'code' => '8888',
        ])->assertSessionHasErrors(['code' => 'This room is already full.']);
    }

    public function test_start_enforces_host_minimum_players_and_active_round_guards(): void
    {
        Event::fake();

        $room = Room::create([
            'code' => '7001',
            'mode' => 'grand_prix',
            'status' => 'waiting',
            'max_players' => 4,
            'total_rounds' => 2,
            'max_guesses' => 5,
            'time_limit' => 60,
        ]);
        $host = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Host',
            'session_id' => 'host-session',
            'is_host' => true,
        ]);

        // Cannot start with only 1 player
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertUnprocessable();

        $guest = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Guest',
            'session_id' => 'guest-session',
            'is_host' => false,
        ]);

        // Non-host cannot start
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertForbidden();

        // Host starts Round 1
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk()
            ->assertJson(['started' => true]);

        Event::assertDispatched(RoundStarted::class, fn (RoundStarted $e) =>
            $e->broadcastWith()['round_number'] === 1
        );

        // Cannot start Round 2 while Round 1 is still playing
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertUnprocessable();
        $this->assertSame(1, $room->fresh()->current_round);
    }

    public function test_round_ends_when_last_player_hits_max_guesses_and_status_returns_leaderboard(): void
    {
        Event::fake();

        [$room, $host, $guest] = $this->createTwoPlayerTournament([
            'total_rounds' => 2,
            'max_guesses' => 2,
        ]);

        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk();

        $round = $room->fresh()->currentRound();
        $round->update(['secret_code' => '1234']);

        // Host solves in 1 guess
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '1234'])
            ->assertOk()
            ->assertJson(['solved' => true, 'guesses_used' => 1]);

        Event::assertNotDispatched(RoundFinished::class);

        // Guest makes 2 wrong guesses -> hits max_guesses -> round ends automatically!
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '5678'])
            ->assertOk()
            ->assertJson(['solved' => false, 'max_guesses_reached' => false]);

        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '5679'])
            ->assertOk()
            ->assertJson(['solved' => false, 'max_guesses_reached' => true]);

        $this->assertSame('finished', $round->fresh()->status);
        Event::assertDispatched(RoundFinished::class);

        // Status endpoint returns last_finished_round and leaderboard
        $this->withSession(['player_id' => $host->id])
            ->getJson(route('grand-prix.status', $room->code))
            ->assertOk()
            ->assertJsonPath('round_status', 'finished')
            ->assertJsonPath('last_finished_round', 1)
            ->assertJsonPath('leaderboard.round_number', 1)
            ->assertJsonPath('leaderboard.secret_code', '1234');
    }

    public function test_server_enforces_time_limit_on_guess_finish_round_and_status_polling(): void
    {
        Event::fake();

        [$room, $host, $guest] = $this->createTwoPlayerTournament([
            'total_rounds' => 2,
            'time_limit' => 60,
        ]);

        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk();

        $round = $room->fresh()->currentRound();
        $round->update(['secret_code' => '1234']);

        // Non-host cannot finish round early before timer expires
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.finish-round', $room->code))
            ->assertForbidden();

        // Advance server time past time_limit
        $this->travel(65)->seconds();

        // Late guess is rejected and ends the round
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '1234'])
            ->assertUnprocessable();

        $this->assertSame('finished', $round->fresh()->status);
        Event::assertDispatchedTimes(RoundFinished::class, 1);

        // Start Round 2 and test status() auto-finishing expired round
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk();

        $round2 = $room->fresh()->currentRound();
        $this->assertSame(2, $round2->round_number);

        $this->travel(65)->seconds();

        // Polling status auto-finishes the expired final round & tournament
        $this->withSession(['player_id' => $guest->id])
            ->getJson(route('grand-prix.status', $room->code))
            ->assertOk()
            ->assertJsonPath('status', 'finished')
            ->assertJsonPath('round_status', 'finished')
            ->assertJsonPath('last_finished_round', 2);

        Event::assertDispatched(TournamentFinished::class);

        // Cannot start another round after tournament is finished
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertUnprocessable();
    }

    public function test_non_host_can_finish_round_once_time_limit_expires(): void
    {
        Event::fake();

        [$room, $host, $guest] = $this->createTwoPlayerTournament([
            'total_rounds' => 2,
            'time_limit' => 60,
        ]);

        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk();

        $this->travel(61)->seconds();

        // Guest can trigger finish-round after expiration (e.g. if host already solved or disconnected)
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.finish-round', $room->code))
            ->assertOk()
            ->assertJson(['finished' => true]);

        Event::assertDispatchedTimes(RoundFinished::class, 1);

        // Second finish-round call returns 422 and does not broadcast again
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.finish-round', $room->code))
            ->assertUnprocessable();

        Event::assertDispatchedTimes(RoundFinished::class, 1);
    }

    public function test_room_refresh_hydrates_mid_round_and_finished_tournament_state(): void
    {
        Event::fake();

        [$room, $host, $guest] = $this->createTwoPlayerTournament([
            'total_rounds' => 1,
            'max_guesses' => 5,
            'time_limit' => 60,
        ]);

        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.start', $room->code))
            ->assertOk();

        $round = $room->fresh()->currentRound();
        $round->update(['secret_code' => '1234']);

        // Host solves while guest is still playing
        $this->withSession(['player_id' => $host->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '1234'])
            ->assertOk();

        // Refreshing mid-round hydrates roundState and player is_host
        $this->withSession(['player_id' => $host->id])
            ->get(route('grand-prix.room', $room->code))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GrandPrix/Room')
                ->where('roundState.round_number', 1)
                ->where('roundState.solved', true)
                ->where('roundState.guesses_used', 1)
                ->where('players.0.is_host', true)
            );

        // Guest solves -> final round finishes tournament
        $this->withSession(['player_id' => $guest->id])
            ->postJson(route('grand-prix.guess', $room->code), ['guess' => '1234'])
            ->assertOk();

        // Refreshing finished tournament hydrates finalStandings
        $this->withSession(['player_id' => $host->id])
            ->get(route('grand-prix.room', $room->code))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GrandPrix/Room')
                ->where('room.status', 'finished')
                ->has('finalStandings', 2)
            );
    }
}
