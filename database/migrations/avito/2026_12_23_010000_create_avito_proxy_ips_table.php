<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('avito');
        if ($schema->hasTable('avito_proxy_ips')) {
            return;
        }

        $schema->create('avito_proxy_ips', function (Blueprint $table) {
            $table->string('proxy', 255)->primary();
            $table->string('ip', 45)->nullable();
            $table->timestampTz('checked_at', 6)->nullable();
            $table->timestampsTz(6);
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_proxy_ips');
    }
};
