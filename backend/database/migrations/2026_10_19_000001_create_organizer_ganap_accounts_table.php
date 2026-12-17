<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('organizer_ganap_accounts', static function (Blueprint $table) {
            $table->increments('id');
            $table->foreignId('organizer_id')->constrained('organizers')->onDelete('cascade')->unique();

            $table->string('checkout_project_uuid')->nullable()->comment('Ganap project UUID used for checkout requests');
            $table->text('checkout_secret')->nullable()->comment('Checkout signing secret, encrypted at rest');
            $table->text('webhook_secret')->nullable()->comment('Webhook signing secret, encrypted at rest');

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('organizer_ganap_accounts');
    }
};
