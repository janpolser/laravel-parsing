<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('avito_probe_results', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('location_id')->index();
            $table->unsignedInteger('category_id')->default(111);
            $table->unsignedInteger('count')->default(0);
            $table->unsignedInteger('total_count')->default(0);
            $table->unsignedInteger('items_count')->default(0);
            $table->unsignedInteger('estimated_pages')->default(0);
            $table->json('sample_ids')->nullable();
            $table->string('sample_hash', 64)->nullable();
            $table->timestampTz('probed_at', 6)->nullable();
            $table->timestamps();

            $table->unique(['location_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_probe_results');
    }
};
