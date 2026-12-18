<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_functional_roles', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role_key');
            $table->timestamps();
            $table->unique(['user_id', 'role_key']);
            $table->index('role_key');
        });

        DB::table('users')
            ->whereNotNull('extra_role')
            ->where('extra_role', '<>', '')
            ->orderBy('id')
            ->eachById(function (object $user): void {
                DB::table('user_functional_roles')->insert([
                    'user_id' => $user->id,
                    'role_key' => $user->extra_role,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_functional_roles');
    }
};
