<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_players', function (Blueprint $table) {
            $table->boolean('is_host')->default(false);
        });

        // В автоматическом режиме создатель комнаты
        // уже является участником и администратором.
        $rooms = DB::table('rooms')
            ->where('mode', 'automatic')
            ->get(['id', 'host_nickname']);

        foreach ($rooms as $room) {
            DB::table('room_players')
                ->where('room_id', $room->id)
                ->where('nickname', $room->host_nickname)
                ->update(['is_host' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('room_players', function (Blueprint $table) {
            $table->dropColumn('is_host');
        });
    }
};