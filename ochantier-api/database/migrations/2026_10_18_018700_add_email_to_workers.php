<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * E-mail facultatif de l’ouvrier, saisi par le commercial ou le Back Office : il reçoit les détails du chantier
     * de ses missions confirmées, en plus du SMS.
     */
    public function up(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->string('email', 190)->nullable()->after('secondary_phone')->comment('facultatif : détails des missions confirmées');
        });
    }

    public function down(): void
    {
        Schema::table('workers', function (Blueprint $table) {
            $table->dropColumn('email');
        });
    }
};
