<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;
return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_delivery_quota_lock',function(Blueprint $table){$table->unsignedInteger('id')->primary();});
        DB::table('nexora_delivery_quota_lock')->insert(['id'=>1]);
        Schema::create('nexora_customer_deliveries',function(Blueprint $table){
            $table->id();$table->unsignedBigInteger('thread_id')->index();$table->unsignedBigInteger('customer_id')->index();
            $table->uuid('request_id')->unique();$table->string('title',120);$table->string('name',180);
            $table->string('mime',100);$table->string('path',255);$table->unsignedBigInteger('bytes');
            $table->string('status',20)->default('draft');$table->text('feedback')->nullable();
            $table->unsignedBigInteger('admin_id');$table->timestamp('published_at')->nullable();$table->timestamp('reviewed_at')->nullable();$table->timestamps();
        });
    }
    public function down(): void {Schema::dropIfExists('nexora_customer_deliveries');Schema::dropIfExists('nexora_delivery_quota_lock');}
};
