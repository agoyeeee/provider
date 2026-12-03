<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// "providers" berisi titik lokasi, bukan provider. Hanya ganti nama, data tetap.
return new class extends Migration {
    public function up(): void
    {
        Schema::rename('providers', 'titik');
        Schema::table('tiang', fn(Blueprint $table) => $table->renameColumn('provider_id', 'titik_id'));
    }

    public function down(): void
    {
        Schema::table('tiang', fn(Blueprint $table) => $table->renameColumn('titik_id', 'provider_id'));
        Schema::rename('titik', 'providers');
    }
};
