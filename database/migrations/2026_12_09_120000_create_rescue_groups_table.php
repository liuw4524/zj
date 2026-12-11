<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rescue_groups', function (Blueprint $table) {
            $table->id();
            $table->string('name', 40);
            $table->string('city', 40)->unique();
            $table->text('webhook_url');
            $table->boolean('is_enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rescue_groups');
    }
};
