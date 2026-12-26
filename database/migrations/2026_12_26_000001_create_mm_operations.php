<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mm_operations', function (Blueprint $table) {
            $table->id();
            $table->uuid('server');
            $table->uuid('active')->nullable()->unique();
            $table->uuid('request')->unique();
            $table->unsignedBigInteger('actor');
            $table->string('state');
            $table->json('plan');
            $table->uuid('backup')->nullable();
            $table->timestamps();
            $table->index(['server', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mm_operations');
    }
};
