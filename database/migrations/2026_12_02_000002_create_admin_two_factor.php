<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('nexora_admin_two_factor', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained('usuarios')->cascadeOnDelete();
            $table->text('secret_ciphertext');
            $table->timestamp('pending_until')->nullable();
            $table->timestamp('enabled_at')->nullable();
            $table->bigInteger('last_step')->nullable();
            $table->text('recovery_hashes')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('nexora_admin_two_factor');
    }
};
