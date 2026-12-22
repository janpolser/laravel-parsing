<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('avito')->create('avito_companies', function (Blueprint $table) {
            $table->id();
            $table->string('avito_user_id', 64)->unique();
            $table->text('name')->nullable();
            $table->text('url')->nullable();
            $table->string('employer_type', 100)->nullable();
            $table->timestamps();
        });

        Schema::connection('avito')->table('vacancies', function (Blueprint $table) {
            $table->unsignedBigInteger('company_id')->nullable();
            $table->index('company_id');
        });
    }

    public function down(): void
    {
        Schema::connection('avito')->table('vacancies', function (Blueprint $table) {
            $table->dropIndex(['company_id']);
            $table->dropColumn('company_id');
        });

        Schema::connection('avito')->dropIfExists('avito_companies');
    }
};
