<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class JoinControllerTest extends TestCase
{
    use RefreshDatabase;

    public function test_join_validates_player_name_and_code(): void
    {
        $this->post(route('join'), [
            'player_name' => '',
            'code' => '12',
        ])->assertSessionHasErrors(['player_name', 'code']);

        $this->post(route('join'), [
            'player_name' => str_repeat('a', 21),
            'code' => '1234',
        ])->assertSessionHasErrors(['player_name']);
    }

    public function test_join_returns_error_when_room_does_not_exist(): void
    {
        $this->post(route('join'), [
            'player_name' => 'Alice',
            'code' => '9999',
        ])->assertSessionHasErrors(['code' => 'Room not found.']);
    }

    public function test_join_routes_to_duel_room(): void
    {
        Event::fake();

        $room = Room::create(['code' => '1111', 'mode' => 'duel', 'status' => 'waiting']);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Host',
            'session_id' => 'host-session',
            'is_host' => true,
        ]);

        $this->post(route('join'), [
            'player_name' => 'Guest',
            'code' => '1111',
        ])->assertRedirect(route('duel.room', '1111'));
    }

    public function test_join_routes_to_race_room(): void
    {
        Event::fake();

        $room = Room::create(['code' => '2222', 'mode' => 'race', 'status' => 'waiting']);
        RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => 'Host',
            'session_id' => 'host-session',
            'is_host' => true,
        ]);

        $this->post(route('join'), [
            'player_name' => 'Guest',
            'code' => '2222',
        ])->assertRedirect(route('race.room', '2222'));
    }

    public function test_join_routes_to_grand_prix_room(): void
    {
        Event::fake();

        $room = Room::create([
            'code' => '3333',
            'mode' => 'grand_prix',
            'status' => 'waiting',
            'max_players' => 4,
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

        $this->post(route('join'), [
            'player_name' => 'Guest',
            'code' => '3333',
        ])->assertRedirect(route('grand-prix.room', '3333'));
    }
}
