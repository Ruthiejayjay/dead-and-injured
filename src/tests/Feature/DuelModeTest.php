<?php

namespace Tests\Feature;

use App\Events\GameFinished;
use App\Events\GameStarted;
use App\Events\GuessMade;
use App\Events\PlayerJoined;
use App\Events\PlayerReady;
use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class DuelModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_player_can_create_a_duel_room(): void
    {
        $response = $this->post(route('duel.create'), [
            'player_name' => 'Alice',
        ]);

        $room = Room::firstOrFail();
        $player = RoomPlayer::firstOrFail();

        $this->assertSame('duel', $room->mode);
        $this->assertSame('waiting', $room->status);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $room->code);
        $this->assertTrue($player->is_host);
        $this->assertSame('Alice', $player->player_name);

        $response->assertRedirect(route('duel.room', $room->code));
        $response->assertSessionHas('player_id', $player->id);
        $response->assertSessionHas('room_code', $room->code);
    }

    public function test_create_validates_player_name_max_length(): void
    {
        $this->post(route('duel.create'), [
            'player_name' => str_repeat('a', 21),
        ])->assertSessionHasErrors('player_name');
    }

    public function test_join_returns_validation_error_for_unknown_code(): void
    {
        $this->post(route('duel.join'), [
            'player_name' => 'Bob',
            'code' => '9999',
        ])->assertSessionHasErrors(['code' => 'Room not found.']);
    }

    public function test_second_player_joining_transitions_room_to_setting_codes_and_broadcasts(): void
    {
        Event::fake();

        $room = Room::create(['code' => '1234', 'mode' => 'duel', 'status' => 'waiting']);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Alice',
            'session_id' => 'alice-session',
            'is_host' => true,
        ]);

        $response = $this->post(route('duel.join'), [
            'player_name' => 'Bob',
            'code' => '1234',
        ]);

        $response->assertRedirect(route('duel.room', '1234'));
        $room->refresh();
        $this->assertSame('setting_codes', $room->status);
        $this->assertSame(2, $room->players()->count());

        Event::assertDispatched(PlayerJoined::class, function (PlayerJoined $event) {
            return $event->broadcastWith()['room_status'] === 'setting_codes'
                && $event->broadcastWith()['player']['name'] === 'Bob';
        });
    }

    public function test_joining_full_duel_room_is_rejected_and_same_session_rejoins(): void
    {
        Event::fake();

        $this->post(route('duel.create'), ['player_name' => 'Alice']);
        $room = Room::firstOrFail();

        // Same session trying to join its own room reuses the existing slot
        $this->post(route('duel.join'), [
            'player_name' => 'Alice',
            'code' => $room->code,
        ])->assertRedirect(route('duel.room', $room->code));

        $this->assertSame(1, $room->players()->count());

        // Add second player with a different session
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Bob',
            'session_id' => 'bob-session',
            'is_host' => false,
        ]);
        $room->update(['status' => 'setting_codes']);

        // Third player from a fresh session is rejected
        $this->flushSession();
        $this->post(route('duel.join'), [
            'player_name' => 'Charlie',
            'code' => $room->code,
        ])->assertSessionHasErrors(['code' => 'This room is already full.']);

        $this->assertSame(2, $room->players()->count());
    }

    public function test_duel_routes_reject_non_duel_rooms_and_non_members(): void
    {
        $raceRoom = Room::create(['code' => '5678', 'mode' => 'race', 'status' => 'waiting']);

        $this->get(route('duel.room', $raceRoom->code))->assertNotFound();
        $this->get(route('duel.status', $raceRoom->code))->assertNotFound();

        $duelRoom = Room::create(['code' => '4321', 'mode' => 'duel', 'status' => 'waiting']);
        $this->get(route('duel.room', $duelRoom->code))
            ->assertRedirect(route('duel.index'));
    }

    public function test_setting_codes_starts_game_and_blocks_later_code_changes(): void
    {
        Event::fake();

        $room = Room::create(['code' => '1234', 'mode' => 'duel', 'status' => 'setting_codes']);
        $alice = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Alice',
            'session_id' => 'alice-session',
            'is_host' => true,
        ]);
        $bob = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Bob',
            'session_id' => 'bob-session',
            'is_host' => false,
        ]);

        // Duplicate digits are rejected
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.set-code', $room->code), ['secret_code' => '1123'])
            ->assertUnprocessable();

        // Alice sets valid code
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.set-code', $room->code), ['secret_code' => '1234'])
            ->assertOk()
            ->assertJson(['ready' => true]);

        Event::assertDispatched(PlayerReady::class);
        Event::assertNotDispatched(GameStarted::class);

        // Alice cannot overwrite her code once ready
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.set-code', $room->code), ['secret_code' => '5678'])
            ->assertUnprocessable();

        // Bob sets valid code -> game starts
        $this->withSession(['player_id' => $bob->id])
            ->postJson(route('duel.set-code', $room->code), ['secret_code' => '5678'])
            ->assertOk();

        $room->refresh();
        $this->assertSame('playing', $room->status);
        $this->assertNotNull($room->started_at);
        Event::assertDispatched(GameStarted::class);

        // Neither player can change code mid-game
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.set-code', $room->code), ['secret_code' => '9012'])
            ->assertUnprocessable();
        $this->assertSame('1234', $alice->fresh()->secret_code);
    }

    public function test_guessing_evaluates_dead_and_injured_and_finishes_game_on_win(): void
    {
        Event::fake();

        $room = Room::create([
            'code' => '1234',
            'mode' => 'duel',
            'status' => 'playing',
            'started_at' => now(),
        ]);
        $alice = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Alice',
            'session_id' => 'alice-session',
            'secret_code' => '9876',
            'is_host' => true,
            'ready' => true,
        ]);
        $bob = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Bob',
            'session_id' => 'bob-session',
            'secret_code' => '1234',
            'is_host' => false,
            'ready' => true,
        ]);

        // 1 Dead (1), 1 Injured (3)
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.guess', $room->code), ['guess' => '1356'])
            ->assertOk()
            ->assertJson([
                'dead' => 1,
                'injured' => 1,
                'won' => false,
                'guesses_count' => 1,
            ]);

        Event::assertDispatched(GuessMade::class);
        Event::assertNotDispatched(GameFinished::class);

        // Winning guess (4 Dead)
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('duel.guess', $room->code), ['guess' => '1234'])
            ->assertOk()
            ->assertJson([
                'dead' => 4,
                'injured' => 0,
                'won' => true,
                'guesses_count' => 2,
            ]);

        $room->refresh();
        $this->assertSame('finished', $room->status);
        $this->assertNotNull($room->finished_at);
        $this->assertNotNull($alice->fresh()->won_at);

        Event::assertDispatched(GameFinished::class, function (GameFinished $event) use ($alice) {
            $payload = $event->broadcastWith();
            return $payload['winner_id'] === $alice->id
                && $payload['winner_guesses'] === 2
                && $payload['guesses_count'] === 2;
        });

        // Bob cannot submit guesses after the game finished
        $this->withSession(['player_id' => $bob->id])
            ->postJson(route('duel.guess', $room->code), ['guess' => '9876'])
            ->assertUnprocessable();

        // Refreshing a finished Duel room hydrates the result prop
        $this->withSession(['player_id' => $bob->id])
            ->get(route('duel.room', $room->code))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Duel/Room')
                ->where('room.status', 'finished')
                ->where('result.won', false)
                ->where('result.winner_name', 'Alice')
                ->where('result.winner_guesses', 2)
            );
    }
}
