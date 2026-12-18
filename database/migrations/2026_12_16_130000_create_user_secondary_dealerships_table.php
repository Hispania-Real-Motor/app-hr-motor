<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_secondary_dealerships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dealership_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'dealership_id']);
            $table->index('dealership_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_secondary_dealerships');
    }
};
