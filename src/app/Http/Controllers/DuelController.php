<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateRoomRequest;
use App\Events\GameFinished;
use App\Events\GameStarted;
use App\Events\GuessMade;
use App\Events\PlayerJoined;
use App\Events\PlayerReady;
use App\Http\Requests\JoinRoomRequest;
use App\Models\Room;
use App\Models\RoomPlayer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class DuelController extends Controller
{
    public function index()
    {
        return Inertia::render('Duel/Index');
    }

    public function create(CreateRoomRequest $request)
    {
        $room = Room::create([
            'code' => Room::generateCode(),
            'mode' => 'duel',
            'status' => 'waiting',
        ]);

        $player = RoomPlayer::create([
            'room_id' => $room->id,
            'player_name' => $request->player_name,
            'session_id' => session()->getId(),
            'is_host' => true,
        ]);

        session([
            'room_code' => $room->code,
            'player_id' => $player->id,
        ]);

        return redirect()->route('duel.room', $room->code);
    }

    public function join(JoinRoomRequest $request)
    {
        $sessionId = session()->getId();
        $sessionPlayerId = session('player_id');

        $result = DB::transaction(function () use ($request, $sessionId, $sessionPlayerId) {
            $room = Room::where('code', $request->code)
                ->where('mode', 'duel')
                ->lockForUpdate()
                ->first();

            if (!$room) {
                return ['error' => 'Room not found.'];
            }

            $existing = $room->players()
                ->where(function ($query) use ($sessionId, $sessionPlayerId) {
                    $query->where('session_id', $sessionId);
                    if ($sessionPlayerId) {
                        $query->orWhere('id', $sessionPlayerId);
                    }
                })
                ->first();
            if ($existing) {
                return ['room' => $room, 'player' => $existing, 'rejoined' => true];
            }

            if ($room->isFull()) {
                return ['error' => 'This room is already full.'];
            }

            if ($room->status !== 'waiting') {
                return ['error' => 'This game has already started.'];
            }

            $player = RoomPlayer::create([
                'room_id' => $room->id,
                'player_name' => $request->player_name,
                'session_id' => $sessionId,
                'is_host' => false,
            ]);

            $room->update(['status' => 'setting_codes']);

            return ['room' => $room, 'player' => $player, 'rejoined' => false];
        });

        if (isset($result['error'])) {
            return back()->withErrors(['code' => $result['error']]);
        }

        session([
            'room_code' => $result['room']->code,
            'player_id' => $result['player']->id,
        ]);

        if (!$result['rejoined']) {
            broadcast(new PlayerJoined($result['room'], $result['player']))->toOthers();
        }

        return redirect()->route('duel.room', $result['room']->code);
    }

    public function room(string $code)
    {
        $room = Room::where('code', $code)
            ->where('mode', 'duel')
            ->with('players')
            ->firstOrFail();

        $playerId = session('player_id');
        $player = $room->players->firstWhere('id', $playerId);

        if (!$player) {
            return redirect()->route('duel.index');
        }

        $opponent = $room->players->firstWhere('id', '!=', $playerId);
        $winner = $room->players->firstWhere('won_at', '!=', null);

        return Inertia::render('Duel/Room', [
            'room' => [
                'code' => $room->code,
                'status' => $room->status,
                'started_at' => $room->started_at?->toISOString(),
                'finished_at' => $room->finished_at?->toISOString(),
            ],
            'player' => [
                'id' => $player->id,
                'name' => $player->player_name,
                'is_host' => $player->is_host,
                'ready' => $player->ready,
                'guesses_count' => $player->guesses_count,
            ],
            'opponent' => $opponent ? [
                'id' => $opponent->id,
                'name' => $opponent->player_name,
                'ready' => $opponent->ready,
                'guesses_count' => $opponent->guesses_count,
            ] : null,
            'result' => $room->status === 'finished' && $winner ? [
                'won' => $winner->id === $player->id,
                'winner_name' => $winner->player_name,
                'winner_guesses' => $winner->guesses_count,
            ] : null,
        ]);
    }

    public function setCode(Request $request, string $code)
    {
        $request->validate([
            'secret_code' => [
                'required',
                'string',
                'size:4',
                'regex:/^\d{4}$/',
                function ($attribute, $value, $fail) {
                    if (count(array_unique(str_split($value))) !== 4) {
                        $fail('All 4 digits must be different.');
                    }
                },
            ],
        ]);

        $result = DB::transaction(function () use ($request, $code) {
            $room = Room::where('code', $code)
                ->where('mode', 'duel')
                ->lockForUpdate()
                ->firstOrFail();

            if ($room->status !== 'setting_codes') {
                return ['error' => 'Codes can only be set before the game starts.', 'status' => 422];
            }

            $player = RoomPlayer::where('id', session('player_id'))
                ->where('room_id', $room->id)
                ->firstOrFail();

            if ($player->ready) {
                return ['error' => 'You have already set your code.', 'status' => 422];
            }

            $player->update([
                'secret_code' => $request->secret_code,
                'ready' => true,
            ]);

            $started = false;
            if ($room->bothReady()) {
                $room->update([
                    'status' => 'playing',
                    'started_at' => now(),
                ]);
                $started = true;
            }

            return ['room' => $room, 'player' => $player, 'started' => $started];
        });

        if (isset($result['error'])) {
            return response()->json(['error' => $result['error']], $result['status']);
        }

        broadcast(new PlayerReady($result['room'], $result['player']))->toOthers();

        if ($result['started']) {
            broadcast(new GameStarted($result['room']));
        }

        return response()->json(['ready' => true]);
    }

    public function guess(Request $request, string $code)
    {
        $request->validate([
            'guess' => [
                'required',
                'string',
                'size:4',
                'regex:/^\d{4}$/',
                function ($attribute, $value, $fail) {
                    if (count(array_unique(str_split($value))) !== 4) {
                        $fail('All 4 digits must be different.');
                    }
                },
            ],
        ]);

        $result = DB::transaction(function () use ($request, $code) {
            $room = Room::where('code', $code)
                ->where('mode', 'duel')
                ->lockForUpdate()
                ->firstOrFail();

            if ($room->status !== 'playing') {
                return ['error' => 'Game is not active.', 'status' => 422];
            }

            $player = RoomPlayer::where('id', session('player_id'))
                ->where('room_id', $room->id)
                ->firstOrFail();

            $opponent = $player->opponent();
            if (!$opponent || !$opponent->secret_code) {
                return ['error' => 'Opponent code is not set.', 'status' => 422];
            }

            $secret = $opponent->secret_code;
            $guess = $request->guess;

            $dead = 0;
            $injured = 0;
            for ($i = 0; $i < 4; $i++) {
                if ($guess[$i] === $secret[$i]) {
                    $dead++;
                } elseif (str_contains($secret, $guess[$i])) {
                    $injured++;
                }
            }

            $won = $dead === 4;

            $player->increment('guesses_count');
            $player->refresh();

            if ($won) {
                $player->update(['won_at' => now()]);
                $room->update(['status' => 'finished', 'finished_at' => now()]);
                $room->load('players');
            }

            return [
                'room' => $room,
                'player' => $player,
                'dead' => $dead,
                'injured' => $injured,
                'won' => $won,
            ];
        });

        if (isset($result['error'])) {
            return response()->json(['error' => $result['error']], $result['status']);
        }

        broadcast(new GuessMade($result['room'], $result['player'], $result['player']->guesses_count))->toOthers();

        if ($result['won']) {
            broadcast(new GameFinished($result['room'], $result['player']));
        }

        return response()->json([
            'dead' => $result['dead'],
            'injured' => $result['injured'],
            'won' => $result['won'],
            'guesses_count' => $result['player']->guesses_count,
        ]);
    }

    public function status(string $code)
    {
        $room = Room::where('code', $code)
            ->where('mode', 'duel')
            ->with('players')
            ->firstOrFail();
        $playerId = session('player_id');
        $currentPlayer = $room->players->firstWhere('id', $playerId);
        $opponent = $room->players->firstWhere('id', '!=', $playerId);
        $winner = $room->players->firstWhere('won_at', '!=', null);

        return response()->json([
            'status' => $room->status,
            'player_ready' => $currentPlayer?->ready,
            'winner_id' => $winner?->id,
            'winner_name' => $winner?->player_name,
            'winner_guesses' => $winner?->guesses_count,
            'opponent_guesses' => $opponent?->guesses_count,
            'opponent' => $opponent ? [
                'id' => $opponent->id,
                'name' => $opponent->player_name,
                'ready' => $opponent->ready,
            ] : null,
        ]);
    }
}
