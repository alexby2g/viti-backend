<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_customer_attachments',function(Blueprint $table){
            $table->id();$table->unsignedBigInteger('thread_id')->index();
            $table->unsignedBigInteger('customer_id')->index();$table->uuid('request_id')->unique();
            $table->string('name',180);$table->string('mime',100);$table->string('path',255);
            $table->unsignedBigInteger('bytes');$table->timestamps();
        });
    }
    public function down(): void {Schema::dropIfExists('nexora_customer_attachments');}
};
