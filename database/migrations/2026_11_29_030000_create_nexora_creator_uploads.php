<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_creator_uploads', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proposal_id')->unique();
            $table->unsignedBigInteger('profile_id')->index();
            $table->string('path',255);
            $table->string('mime',100);
            $table->string('kind',16);
            $table->unsignedBigInteger('bytes');
            $table->string('status',16)->default('pending')->index();
            $table->timestamp('consented_at');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_creator_uploads');
    }
};
