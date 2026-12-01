<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // Внешний ключ записи: g_number + odid (см. WbRecordMapper)
            $table->string('order_id', 191);
            $table->string('g_number', 100)->nullable();
            $table->string('odid', 100)->nullable();
            $table->date('date');
            $table->date('last_change_date')->nullable();
            $table->unsignedBigInteger('nm_id')->nullable();
            $table->string('barcode', 100)->nullable();
            $table->string('warehouse_name', 191)->nullable();
            $table->decimal('total', 15, 2)->nullable();
            $table->boolean('is_cancel')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'order_id']);
            $table->index(['account_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orders');
    }
};
