<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_change_password')->default(false);
        });

        // The installation receipt must survive account edits and deletion.
        Schema::create('dashboard_bootstrap', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->uuid('dataset_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dashboard_bootstrap');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_change_password');
        });
    }
};
