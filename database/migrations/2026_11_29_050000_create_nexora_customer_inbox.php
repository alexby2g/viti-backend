<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_customers',function(Blueprint $table){
            $table->id();$table->string('full_name',120);$table->string('phone',16)->unique();
            $table->string('password_hash');$table->string('status',16)->default('pending')->index();
            $table->string('session_hash',64)->nullable()->unique();$table->timestamp('session_expires_at')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();$table->timestamp('reviewed_at')->nullable();$table->timestamps();
        });
        Schema::create('nexora_customer_threads',function(Blueprint $table){
            $table->id();$table->unsignedBigInteger('customer_id')->index();
            $table->string('kind',16);$table->string('subject',120);$table->string('status',16)->default('open')->index();
            $table->timestamps();
        });
        Schema::create('nexora_customer_messages',function(Blueprint $table){
            $table->id();$table->unsignedBigInteger('thread_id')->index();$table->string('sender',16);
            $table->unsignedBigInteger('admin_id')->nullable();$table->text('body');$table->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('nexora_customer_messages');Schema::dropIfExists('nexora_customer_threads');Schema::dropIfExists('nexora_customers');
    }
};
