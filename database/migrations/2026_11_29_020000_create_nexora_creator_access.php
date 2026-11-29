<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_creator_access', function (Blueprint $table) {
            $table->unsignedBigInteger('profile_id')->primary();
            $table->string('invite_hash',64)->nullable()->unique();
            $table->timestamp('invite_expires_at')->nullable();
            $table->string('session_hash',64)->nullable()->unique();
            $table->timestamp('session_expires_at')->nullable();
            $table->unsignedBigInteger('granted_by');
            $table->timestamps();
        });
        Schema::create('nexora_creator_submissions', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->primary();
            $table->unsignedBigInteger('profile_id')->index();
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_creator_submissions');
        Schema::dropIfExists('nexora_creator_access');
    }
};
