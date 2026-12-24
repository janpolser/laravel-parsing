<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('avito');
        if ($schema->hasTable('avito_proxy_states')) {
            return;
        }

        $schema->create('avito_proxy_states', function (Blueprint $table) {
            $table->string('proxy', 255)->primary();
            $table->boolean('blocked')->default(false);
            $table->timestampTz('paused_until', 6)->nullable();
            $table->timestampTz('next_allowed_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_proxy_states');
    }
};
