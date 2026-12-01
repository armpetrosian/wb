<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Остатки — это снимок на дату: одна строка на (дата, баркод, склад)
        Schema::create('stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->string('barcode', 100)->default('');
            $table->string('warehouse_name', 191)->default('');
            $table->unsignedBigInteger('nm_id')->nullable();
            $table->string('supplier_article', 191)->nullable();
            $table->integer('quantity')->default(0);
            $table->integer('quantity_full')->nullable();
            $table->integer('in_way_to_client')->nullable();
            $table->integer('in_way_from_client')->nullable();
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->unique(['account_id', 'date', 'barcode', 'warehouse_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stocks');
    }
};
