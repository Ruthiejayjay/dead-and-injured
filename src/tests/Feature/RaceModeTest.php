<?php

namespace Tests\Feature;

use App\Events\GameFinished;
use App\Events\GameStarted;
use App\Events\GuessMade;
use App\Events\PlayerJoined;
use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class RaceModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_and_joining_race_starts_game_with_unique_secret_code(): void
    {
        Event::fake();

        $this->post(route('race.create'), ['player_name' => 'Alice'])
            ->assertRedirect();

        $room = Room::firstOrFail();
        $this->assertSame('race', $room->mode);
        $this->assertSame('waiting', $room->status);

        // Fresh session for second player
        $this->flushSession();
        $this->post(route('race.join'), [
            'player_name' => 'Bob',
            'code' => $room->code,
        ])->assertRedirect(route('race.room', $room->code));

        $room->refresh();
        $this->assertSame('playing', $room->status);
        $this->assertNotNull($room->started_at);
        $this->assertMatchesRegularExpression('/^\d{4}$/', $room->secret_code);
        $this->assertCount(4, array_unique(str_split($room->secret_code)));

        Event::assertDispatched(PlayerJoined::class, function (PlayerJoined $event) {
            return $event->broadcastWith()['room_status'] === 'playing';
        });
        Event::assertDispatched(GameStarted::class);
    }

    public function test_race_join_rejects_unknown_code_and_full_room(): void
    {
        Event::fake();

        $this->post(route('race.join'), [
            'player_name' => 'Bob',
            'code' => '9999',
        ])->assertSessionHasErrors(['code' => 'Room not found.']);

        $room = Room::create([
            'code' => '2468',
            'mode' => 'race',
            'status' => 'playing',
            'secret_code' => '1234',
        ]);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Alice',
            'session_id' => 's1',
            'is_host' => true,
        ]);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Bob',
            'session_id' => 's2',
            'is_host' => false,
        ]);

        $this->post(route('race.join'), [
            'player_name' => 'Charlie',
            'code' => '2468',
        ])->assertSessionHasErrors(['code' => 'This room is already full.']);
    }

    public function test_race_guessing_and_finished_room_refresh(): void
    {
        Event::fake();

        $room = Room::create([
            'code' => '2468',
            'mode' => 'race',
            'status' => 'playing',
            'secret_code' => '4567',
            'started_at' => now(),
        ]);
        $alice = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Alice',
            'session_id' => 's1',
            'is_host' => true,
        ]);
        $bob = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Bob',
            'session_id' => 's2',
            'is_host' => false,
        ]);

        // Wrong guess: 2 Dead (4, 5), 1 Injured (6)
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('race.guess', $room->code), ['guess' => '4506'])
            ->assertOk()
            ->assertJson([
                'dead' => 2,
                'injured' => 1,
                'won' => false,
                'guesses_count' => 1,
            ]);

        Event::assertDispatched(GuessMade::class);

        // Bob cracks the shared code first
        $this->withSession(['player_id' => $bob->id])
            ->postJson(route('race.guess', $room->code), ['guess' => '4567'])
            ->assertOk()
            ->assertJson([
                'dead' => 4,
                'injured' => 0,
                'won' => true,
                'guesses_count' => 1,
            ]);

        $room->refresh();
        $this->assertSame('finished', $room->status);
        Event::assertDispatched(GameFinished::class, fn (GameFinished $e) =>
            $e->broadcastWith()['winner_id'] === $bob->id
            && $e->broadcastWith()['winner_guesses'] === 1
        );

        // Alice can no longer guess after Bob won
        $this->withSession(['player_id' => $alice->id])
            ->postJson(route('race.guess', $room->code), ['guess' => '4567'])
            ->assertUnprocessable();

        // Refreshing finished Race room renders result prop
        $this->withSession(['player_id' => $alice->id])
            ->get(route('race.room', $room->code))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Race/Room')
                ->where('room.status', 'finished')
                ->where('result.won', false)
                ->where('result.winner_name', 'Bob')
                ->where('result.winner_guesses', 1)
                ->where('player.guesses_count', 1)
            );
    }
}
