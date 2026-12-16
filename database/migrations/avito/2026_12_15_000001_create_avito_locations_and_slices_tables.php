<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('avito_locations', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('avito_location_id')->nullable()->unique();
            $table->string('slug')->nullable()->unique();
            $table->bigInteger('parent_avito_location_id')->nullable()->index();
            $table->string('name');
            $table->unsignedTinyInteger('depth')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::connection('avito')->create('avito_collection_slices', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('location_id')->index();
            $table->unsignedInteger('category_id')->default(111);
            $table->string('query')->nullable();
            $table->string('slice_key', 64)->unique();
            $table->string('state', 24)->default('planned');
            $table->unsignedInteger('total_count')->default(0);
            $table->unsignedInteger('main_count')->default(0);
            $table->unsignedInteger('pages_seen')->default(0);
            $table->unsignedInteger('next_page')->default(1);
            $table->unsignedInteger('last_page')->nullable();
            $table->string('first_page_hash', 64)->nullable();
            $table->string('newest_source_id')->nullable();
            $table->timestampTz('last_checked_at', 6)->nullable();
            $table->timestampTz('last_full_scan_at', 6)->nullable();
            $table->timestamps();

            $table->index(['location_id', 'category_id']);
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_collection_slices');
        Schema::connection('avito')->dropIfExists('avito_locations');
    }
};
