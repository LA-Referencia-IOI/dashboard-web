<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallet_funding_requests', function (Blueprint $table) {
            $table->uuid('request_id')->primary();
            $table->unsignedBigInteger('user_id');
            $table->uuid('authority_id');
            // Match the exact numeric value sent to Admin, before ledger rounding.
            $table->string('amount', 32);
            $table->timestamp('created_at');
            $table->unsignedBigInteger('transfer_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallet_funding_requests');
    }
};
