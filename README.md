# Dead & Injured

**Dead & Injured** is a real-time multiplayer (and solo) 4-digit code-breaking game built with **Laravel**, **Inertia.js**, **Vue 3**, **Tailwind CSS**, and **Laravel Reverb**.

## How to Play

Crack the secret **4-digit number** where all 4 digits (`0–9`) are unique. After each guess, you receive two clues:

- **Dead:** A digit is in the secret code **and** in the exact right position.
- **Injured:** A digit is in the secret code, **but** in the wrong position.

**Example:** If the secret code is `1234` and you guess `1356`, the result is **1 Dead** (`1` is in the right spot) and **1 Injured** (`3` is in the code, wrong spot). Get **4 Dead** to crack the code.

## Game Modes

- **Solo (`/game/solo`)** — Practice against a randomly generated 4-digit code with a live stopwatch, pause/resume support, and guess history.
- **Duel (`/duel`)** — 2-player head-to-head. Each player sets their own secret 4-digit code, then both race to crack their opponent's code first while seeing live opponent guess counts.
- **Race (`/race`)** — 2-player speed competition. Both players try to crack the same server-generated secret code; the first to solve it wins.
- **Grand Prix (`/grand-prix`)** — Multi-round tournament for **2–10 players** with configurable rounds (`1–10`), max guesses per round (`5–20`), and per-round time limits (`30–300s`).
  - **Scoring per round (if solved):**
    - Base: `100` pts
    - Guess bonus: `(max_guesses - guesses_used) × 5` pts
    - Time bonus: `floor(((time_limit - seconds_taken) / time_limit) × 50)` pts
  - Displays a round-by-round leaderboard revealing the secret code and a final podium/standings screen when the tournament finishes.
- **Quick Join (`/play` → `POST /join`)** — Enter a 4-digit room code and player name to jump directly into any Duel, Race, or Grand Prix room regardless of mode.

## Tech Stack

| Layer | Technology |
| --- | --- |
| Backend | PHP 8.3, Laravel 13, Inertia.js (`inertiajs/inertia-laravel` v3), Ziggy |
| Real-Time | Laravel Reverb (WebSockets), Laravel Echo, `pusher-js` |
| Frontend | Vue 3, `@inertiajs/vue3`, Tailwind CSS 3, Vite 8, Axios |
| Database | MySQL 8.0 (Docker) / SQLite (testing) |
| Infrastructure | Docker Compose (PHP-FPM, Nginx, MySQL, Node/Vite, Reverb) |

## Project Structure

```text
.
├── docker/
│   ├── app/                # PHP 8.3-FPM Dockerfile & php.ini
│   └── nginx/              # Nginx reverse proxy config
├── docker-compose.yml      # app, nginx, db, node, reverb services
└── src/                    # Laravel + Vue application
    ├── app/
    │   ├── Events/         # Broadcast events (PlayerJoined, GameStarted, RoundStarted, etc.)
    │   ├── Http/
    │   │   ├── Controllers/# DuelController, RaceController, GrandPrixController, JoinController
    │   │   └── Requests/   # CreateRoomRequest, JoinRoomRequest
    │   └── Models/         # Room, RoomPlayer, GrandPrixRound, GrandPrixRoundPlayer
    ├── database/migrations/# Schema for rooms, players, and Grand Prix rounds
    ├── resources/js/
    │   ├── Components/     # Reusable UI, Duel, and Grand Prix components
    │   ├── Pages/          # Home, Play, Multiplayer, Solo, Duel, Race, Grand Prix views
    │   ├── app.js          # Inertia + Vue + Axios (X-Socket-ID) bootstrap
    │   └── echo.js         # Laravel Echo / Reverb client setup
    └── routes/web.php      # Application routes
```

## Getting Started (Docker)

### 1. Configure Environment

Copy the example environment file inside `src/` if you don't already have a `.env`:

```bash
cp src/.env.example src/.env
```

Ensure the database, queue, and Reverb settings in `src/.env` match `docker-compose.yml`:

```env
APP_URL=http://localhost:8080
APP_TIMEZONE=UTC

DB_CONNECTION=mysql
DB_HOST=db
DB_PORT=3306
DB_DATABASE=dead_injured
DB_USERNAME=laravel
DB_PASSWORD=secret

BROADCAST_CONNECTION=reverb
QUEUE_CONNECTION=sync

REVERB_APP_ID=895269
REVERB_APP_KEY=your-reverb-key
REVERB_APP_SECRET=your-reverb-secret
REVERB_HOST=dai_reverb
REVERB_PORT=8080
REVERB_SCHEME=http

VITE_REVERB_APP_KEY="${REVERB_APP_KEY}"
VITE_REVERB_HOST="localhost"
VITE_REVERB_PORT="8081"
VITE_REVERB_SCHEME="http"
```

### 2. Start Containers & Install Dependencies

```bash
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
```

The `node` service automatically runs `npm install && npm run dev` for Vite HMR.

### 3. Access the App

| Service | URL / Port |
| --- | --- |
| Web App (Nginx) | `http://localhost:8080` |
| Vite Dev Server | `http://localhost:5173` |
| Reverb WebSockets | `ws://localhost:8081` |
| MySQL | `127.0.0.1:3307` |

## Real-Time Architecture

Multiplayer rooms subscribe to a Reverb channel named `room.{code}` and broadcast the following events (with a 2-second HTTP status polling fallback):

- **Shared:** `PlayerJoined`, `GameStarted`, `GuessMade`, `GameFinished`
- **Duel:** `PlayerReady`
- **Grand Prix:** `RoundStarted`, `RoundFinished`, `TournamentFinished`

Players are identified per room via Laravel sessions (`player_id` and `session_id`) without requiring user accounts.

## Database Schema

- **`rooms`** — Stores room code, `mode` (`duel`, `race`, `grand_prix`), `status` (`waiting`, `setting_codes`, `playing`, `finished`), shared `secret_code` (Race), and Grand Prix settings (`max_players`, `total_rounds`, `max_guesses`, `time_limit`, `current_round`).
- **`room_players`** — Players in a room (`player_name`, `session_id`, `secret_code` for Duel, `is_host`, `ready`, `guesses_count`, `total_score`, `won_at`).
- **`grand_prix_rounds`** — Individual Grand Prix rounds (`round_number`, `secret_code`, `status`, `started_at`, `finished_at`).
- **`grand_prix_round_players`** — Per-player round results (`guesses_used`, `solved`, `seconds_taken`, `score`, `solved_at`).

## Running Tests

```bash
docker compose exec app php artisan test
```

Or locally inside `src/`:

```bash
cd src && php artisan test
```
