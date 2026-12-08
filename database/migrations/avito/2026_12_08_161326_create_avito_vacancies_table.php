<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('vacancies', function (Blueprint $table) {
            $table->string('source_id')->primary();
            $table->text('url')->nullable();
            $table->text('title')->nullable();
            $table->text('description')->nullable();
            $table->text('company')->nullable();
            $table->text('location')->nullable();
            $table->timestamp('source_published_at')->nullable();
            $table->timestamp('first_seen_at');
            $table->timestamp('last_seen_at')->index();
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('vacancies');
    }
};
