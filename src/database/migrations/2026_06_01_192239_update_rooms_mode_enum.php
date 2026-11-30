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
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('rooms', function (Blueprint $table) {
                $table->enum('mode', ['duel', 'race', 'grand_prix'])->default('duel')->change();
            });
        } else {
            DB::statement("ALTER TABLE rooms MODIFY COLUMN mode ENUM('duel', 'race', 'grand_prix') DEFAULT 'duel'");
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            Schema::table('rooms', function (Blueprint $table) {
                $table->enum('mode', ['duel', 'race'])->default('duel')->change();
            });
        } else {
            DB::statement("ALTER TABLE rooms MODIFY COLUMN mode ENUM('duel', 'race') DEFAULT 'duel'");
        }
    }
};
