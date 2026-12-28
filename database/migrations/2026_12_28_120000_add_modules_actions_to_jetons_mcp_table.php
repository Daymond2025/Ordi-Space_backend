<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Connecteur Claude : modules dans lesquels Claude peut agir (vide = lecture seule).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jetons_mcp', function (Blueprint $table) {
            $table->json('modules_actions')->nullable()->after('nom');
        });
    }

    public function down(): void
    {
        Schema::table('jetons_mcp', function (Blueprint $table) {
            $table->dropColumn('modules_actions');
        });
    }
};
