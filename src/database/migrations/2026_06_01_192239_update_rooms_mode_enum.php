<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            Schema::table('rooms', function (Blueprint $table) {
                $table->enum('mode', ['duel', 'race', 'grand_prix'])->default('duel')->change();
            });
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE rooms DROP CONSTRAINT IF EXISTS rooms_mode_check');
            DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_mode_check CHECK (mode IN ('duel', 'race', 'grand_prix'))");
        } else {
            DB::statement("ALTER TABLE rooms MODIFY COLUMN mode ENUM('duel', 'race', 'grand_prix') DEFAULT 'duel'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'sqlite') {
            Schema::table('rooms', function (Blueprint $table) {
                $table->enum('mode', ['duel', 'race'])->default('duel')->change();
            });
        } elseif ($driver === 'pgsql') {
            DB::statement('ALTER TABLE rooms DROP CONSTRAINT IF EXISTS rooms_mode_check');
            DB::statement("ALTER TABLE rooms ADD CONSTRAINT rooms_mode_check CHECK (mode IN ('duel', 'race'))");
        } else {
            DB::statement("ALTER TABLE rooms MODIFY COLUMN mode ENUM('duel', 'race') DEFAULT 'duel'");
        }
    }
};
