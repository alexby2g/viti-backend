<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void
    {
        Schema::create('nexora_admin_preferences', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained('usuarios')->cascadeOnDelete();
            $table->json('trusted_events')->nullable();
            $table->boolean('email_devices')->default(false);
            $table->boolean('email_permissions')->default(false);
            $table->boolean('email_failures')->default(false);
            $table->date('last_digest_date')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('nexora_admin_preferences'); }
};
