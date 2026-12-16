<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('avito_categories', function (Blueprint $table) {
            $table->id();
            $table->bigInteger('avito_category_id')->unique();
            $table->bigInteger('parent_avito_category_id')->nullable()->index();
            $table->string('name');
            $table->string('slug')->nullable();
            $table->text('url_path')->nullable();
            $table->json('filter_params')->nullable();
            $table->unsignedTinyInteger('level')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->dropIfExists('avito_categories');
    }
};
