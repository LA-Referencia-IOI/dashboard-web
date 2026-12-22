<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreatePidTransferBatchesTable extends Migration
{
    public function up(): void
    {
        Schema::create('pid_transfer_batches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->uuid('source_authority_id');
            $table->uuid('target_authority_id');
            $table->text('reason');
            $table->json('arks');
            $table->json('receipts');
            $table->string('warning')->nullable();
            $table->uuid('token');
            $table->dateTime('busy_until')->nullable();
            $table->timestamps();

            // NULL releases the slot without discarding the receipts of closed batches.
            $table->boolean('open')->nullable()->default(true);
            $table->unique(['user_id', 'source_authority_id', 'open'], 'pid_transfer_open_batch');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pid_transfer_batches');
    }
}
