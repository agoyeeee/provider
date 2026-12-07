<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Satu titik bisa punya 2+ tiang dari provider yang sama (mis. "Telkom, Telkom" di data survei).
return new class extends Migration {
    public function up(): void
    {
        Schema::table('tiang', function (Blueprint $table) {
            // index pengganti dulu: MySQL memakai unique lama untuk foreign key titik_id
            $table->index('titik_id');
            $table->dropUnique('tiang_provider_id_n_provider_unique');
        });
    }

    public function down(): void
    {
        Schema::table('tiang', function (Blueprint $table) {
            $table->unique(['titik_id', 'n_provider'], 'tiang_provider_id_n_provider_unique');
            $table->dropIndex(['titik_id']);
        });
    }
};
