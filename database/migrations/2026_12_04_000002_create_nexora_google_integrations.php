<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_google_integrations', function (Blueprint $table): void {
            $table->unsignedBigInteger('usuario_id')->primary();
            $table->text('encrypted_browser_key');
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_google_integrations');
    }
};
