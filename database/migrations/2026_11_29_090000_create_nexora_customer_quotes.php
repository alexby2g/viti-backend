<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::create('nexora_customer_quotes',function(Blueprint $table){
            $table->id();
            $table->unsignedBigInteger('thread_id')->index();
            $table->string('title',120);
            $table->text('scope');
            $table->unsignedBigInteger('amount_centavos');
            $table->string('status',16)->default('issued');
            $table->unsignedBigInteger('issued_by');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['thread_id','status']);
        });
    }
    public function down(): void { Schema::dropIfExists('nexora_customer_quotes'); }
};
