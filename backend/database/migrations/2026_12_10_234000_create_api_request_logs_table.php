<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('api_request_logs', function (Blueprint $table) {
            $table->id();
            $table->string('surface', 32); // chatgpt | attendees
            $table->string('action', 64)->nullable();
            $table->string('method', 16);
            $table->string('path', 500);
            $table->string('route_name')->nullable();
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->boolean('authorized')->default(false);
            $table->unsignedBigInteger('enquiry_id')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->json('query')->nullable();
            $table->json('request_body')->nullable();
            $table->json('response_meta')->nullable();
            $table->string('summary', 500)->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['created_at']);
            $table->index(['surface', 'created_at']);
            $table->index(['status_code']);
            $table->index(['enquiry_id']);
            $table->index(['authorized', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_request_logs');
    }
};
