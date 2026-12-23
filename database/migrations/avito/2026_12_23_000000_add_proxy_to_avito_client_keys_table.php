<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $schema = Schema::connection('avito');
        if (! $schema->hasTable('avito_client_keys')) {
            return;
        }

        if (! $schema->hasColumn('avito_client_keys', 'proxy')) {
            $schema->table('avito_client_keys', function (Blueprint $table) {
                $table->string('proxy', 255)->default('');
            });
        }

        $schema->table('avito_client_keys', function (Blueprint $table) {
            $table->dropUnique(['key']);
            $table->unique(['proxy', 'key']);
            $table->index(['proxy', 'status', 'last_ok_at'], 'avito_client_keys_proxy_status_idx');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('avito');
        if (! $schema->hasTable('avito_client_keys') || ! $schema->hasColumn('avito_client_keys', 'proxy')) {
            return;
        }

        $schema->table('avito_client_keys', function (Blueprint $table) {
            $table->dropUnique(['proxy', 'key']);
            $table->dropIndex('avito_client_keys_proxy_status_idx');
            $table->dropColumn('proxy');
            $table->unique(['key']);
        });
    }
};
