<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('raw_responses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            $table->string('endpoint', 50);
            $table->text('request_payload')->nullable();
            $table->longText('response_body')->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->boolean('processed')->default(false);
            $table->timestamp('fetched_at')->useCurrent();
            $table->timestamps();

            $table->index(['account_id', 'endpoint', 'fetched_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('raw_responses');
    }
};
