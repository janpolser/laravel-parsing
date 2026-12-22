<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->table('avito_companies', function (Blueprint $table) {
            $table->unsignedInteger('reviews_count')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->table('avito_companies', function (Blueprint $table) {
            $table->dropIndex(['last_seen_at']);
            $table->dropColumn(['reviews_count', 'last_seen_at']);
        });
    }
};
