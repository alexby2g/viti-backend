<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_community_assets', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('proposal_id')->unique();
            $table->string('kind',16);
            $table->string('mime',100);
            $table->string('path',255);
            $table->boolean('visible')->default(false);
            $table->unsignedBigInteger('authorized_by');
            $table->timestamp('authorized_at');
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_community_assets');
    }
};
