<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Untuk hitungan dan filter status di bagian Data Perizinan
return new class extends Migration {
    public function up(): void
    {
        Schema::table('tiang', fn(Blueprint $table) => $table->index('status_izin'));
    }

    public function down(): void
    {
        Schema::table('tiang', fn(Blueprint $table) => $table->dropIndex(['status_izin']));
    }
};
