<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // For panels without our half: which server there belongs to which service here.
        Schema::create('ext_bxbridge_keys', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('number')->unique();
            $table->unsignedBigInteger('line')->nullable();
            $table->unsignedBigInteger('server');
            $table->string('short', 60);
            $table->unsignedBigInteger('owner');
            $table->boolean('ours')->default(false);
            $table->timestamps();
            $table->unique(['line', 'server']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_bxbridge_keys');
    }
};
