<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::connection('avito')->hasTable('avito_client_keys')) {
            return;
        }

        Schema::connection('avito')->create('avito_client_keys', function (Blueprint $table) {
            $table->id();
            $table->string('key', 128)->unique();
            $table->unsignedSmallInteger('api_version')->default(1);
            $table->string('source', 32);
            // candidate | active | stale | rejected
            $table->string('status', 16)->default('candidate')->index();
            $table->unsignedSmallInteger('failures')->default(0);
            $table->jsonb('meta')->nullable();
            $table->timestampTz('checked_at', 6)->nullable();
            $table->timestampTz('last_ok_at', 6)->nullable();
            $table->timestampsTz(6);

            $table->index(['status', 'api_version', 'last_ok_at']);
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_client_keys');
    }
};
