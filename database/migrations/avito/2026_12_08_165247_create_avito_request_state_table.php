<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('request_state', function (Blueprint $table) {
            $table->unsignedSmallInteger('id')->primary();
            $table->boolean('blocked')->default(false);
            $table->timestampTz('paused_until', 6)->nullable();
            $table->timestampTz('next_allowed_at', 6)->nullable();
        });
        DB::connection('avito')->table('request_state')->insert(['id' => 1, 'blocked' => false]);
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('request_state');
    }
};
