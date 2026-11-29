<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_creator_cloud_tickets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->unsignedBigInteger('proposal_id')->index();
            $table->unsignedBigInteger('profile_id')->index();
            $table->string('mime',100);
            $table->unsignedBigInteger('bytes');
            $table->timestamp('expires_at')->index();
            $table->unsignedBigInteger('upload_id')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void { Schema::dropIfExists('nexora_creator_cloud_tickets'); }
};
