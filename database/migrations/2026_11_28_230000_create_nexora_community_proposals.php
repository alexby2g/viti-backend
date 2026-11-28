<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_community_proposals', function (Blueprint $table) {
            $table->id();
            $table->string('author',80);
            $table->string('title',120);
            $table->string('kind',16);
            $table->string('contact_email',254);
            $table->text('description');
            $table->string('status',16)->default('pending')->index();
            $table->timestamp('consented_at');
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_community_proposals');
    }
};
