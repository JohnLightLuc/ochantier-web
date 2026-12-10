<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * « Dépenses par étape » de l’app Promoteur : description, dates prévues et budget main-d’œuvre d’une étape,
     * tous facultatifs (les étapes existantes restent sans valeur).
     */
    public function up(): void
    {
        Schema::table('site_steps', function (Blueprint $table) {
            $table->text('description')->nullable()->after('title');
            $table->date('planned_start_date')->nullable()->after('description');
            $table->date('planned_end_date')->nullable()->after('planned_start_date');
            $table->bigInteger('labor_budget')->nullable()->after('planned_end_date')->comment('budget main-d’œuvre prévu (FCFA)');
        });
    }

    public function down(): void
    {
        Schema::table('site_steps', function (Blueprint $table) {
            $table->dropColumn(['description', 'planned_start_date', 'planned_end_date', 'labor_budget']);
        });
    }
};
