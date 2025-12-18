<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{   
    /**                 
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('rooms', function (Blueprint $table) {
            $table->id();
            $table->string('room_number',10);
            $table->string('name',50);
            $table->datetime('checkin_at');
            $table->datetime('checkin_out');
            $table->tinyInteger('status')->default(0)->comment('0=checkout, 1=checkin');
            $table->enum('api_status', ['pending', 'success', 'failed'])->default('pending');
            $table->text('api_response')->nullable();
            $table->timestamps();  
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('room');
    }
};
