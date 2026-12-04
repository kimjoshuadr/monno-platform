<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ganap_payments', static function (Blueprint $table) {
            $table->increments('id');
            $table->foreignId('order_id')->constrained('orders')->onDelete('cascade');
            $table->foreignId('organizer_id')->constrained('organizers')->onDelete('cascade');

            $table->string('reference_number')->unique()->comment('Ganap referenceNumber - the idempotency key for this payment');
            $table->decimal('amount', 14, 2)->comment('Amount requested in PHP pesos');
            $table->string('status', 20)->default('PENDING')->comment('PENDING | PAID | AMOUNT_MISMATCH');
            $table->string('redirect_kind', 20)->nullable()->comment('url | qr_payload | qr_image');
            $table->text('redirect_value')->nullable();

            $table->timestamp('paid_at')->nullable();
            $table->jsonb('last_webhook_payload')->nullable();

            $table->timestamps();

            $table->index('order_id');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ganap_payments');
    }
};
