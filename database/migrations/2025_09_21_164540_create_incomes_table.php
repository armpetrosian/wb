<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Поставка (income_id) содержит несколько позиций: одна строка на (поставка, баркод, склад)
        Schema::create('incomes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('income_id', 100);
            $table->string('barcode', 100)->default('');
            $table->string('warehouse_name', 191)->default('');
            $table->string('number', 100)->nullable();
            $table->date('date');
            $table->date('last_change_date')->nullable();
            $table->date('date_close')->nullable();
            $table->unsignedBigInteger('nm_id')->nullable();
            $table->string('supplier_article', 191)->nullable();
            $table->integer('quantity')->default(0);
            $table->decimal('amount', 15, 2)->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'income_id', 'barcode', 'warehouse_name']);
            $table->index(['account_id', 'date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('incomes');
    }
};
