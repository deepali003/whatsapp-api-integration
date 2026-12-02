<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('whatsapp_messages', function (Blueprint $table) {
            $table->id();
            $table->string('message_id', 255)->nullable()->unique();
            $table->string('recipient_phone', 32)->index();
            $table->string('sender_phone', 32)->index();
            $table->string('message_type', 50)->index();
            $table->text('message_content')->nullable();
            $table->string('template_name', 128)->nullable();
            $table->string('template_language', 20)->nullable();
            $table->enum('direction', ['incoming', 'outgoing'])->index();
            $table->string('status', 32)->default('pending')->index();
            $table->timestamp('status_updated_at')->nullable();
            $table->json('error_details')->nullable();
            $table->json('raw_payload')->nullable();
            $table->timestamps();

            $table->index(['sender_phone', 'direction', 'created_at'], 'idx_wa_sender_direction_created');
            $table->index(['recipient_phone', 'direction', 'created_at'], 'idx_wa_recipient_direction_created');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('whatsapp_messages');
    }
};
