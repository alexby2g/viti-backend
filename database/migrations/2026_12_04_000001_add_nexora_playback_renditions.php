<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('sensaciones_media', function (Blueprint $table): void {
            $table->text('playback_renditions')->nullable();
        });
    }
    public function down(): void {
        Schema::table('sensaciones_media', function (Blueprint $table): void {
            $table->dropColumn('playback_renditions');
        });
    }
};
