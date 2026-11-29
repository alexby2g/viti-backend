<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_creator_profiles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('anchor_proposal_id')->unique();
            $table->string('name',80);
            $table->string('specialty',16);
            $table->text('bio')->nullable();
            $table->unsignedBigInteger('avatar_asset_id')->nullable();
            $table->unsignedBigInteger('cover_asset_id')->nullable();
            $table->boolean('published')->default(false)->index();
            $table->unsignedBigInteger('authorized_by');
            $table->timestamp('authorized_at');
            $table->timestamps();
        });
        Schema::create('nexora_creator_works', function (Blueprint $table) {
            $table->unsignedBigInteger('proposal_id')->primary();
            $table->unsignedBigInteger('profile_id')->index();
            $table->timestamps();
        });
    }

    public function down(): void {
        Schema::dropIfExists('nexora_creator_works');
        Schema::dropIfExists('nexora_creator_profiles');
    }
};
