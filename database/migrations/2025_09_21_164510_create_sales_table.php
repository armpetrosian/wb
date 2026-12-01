<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('sale_id', 100);
            $table->string('g_number', 100)->nullable();
            $table->date('date');
            $table->date('last_change_date')->nullable();
            $table->unsignedBigInteger('nm_id')->nullable();
            $table->string('barcode', 100)->nullable();
            $table->string('warehouse_name', 191)->nullable();
            $table->decimal('amount', 15, 2)->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'sale_id']);
            $table->index(['account_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sales');
    }
};
