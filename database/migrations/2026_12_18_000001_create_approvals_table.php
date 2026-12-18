<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drafts waiting for a person to approve before anything reaches a client.
 * Production gets the same table from public/migrate-approvals.php.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approvals', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 30);
            $table->string('status', 20)->default('pending');
            $table->foreignId('task_id')->nullable()->constrained('tasks')->nullOnDelete();
            $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
            $table->json('channel_ref')->nullable();
            $table->string('title');
            $table->text('context')->nullable();
            $table->text('draft_body');
            $table->text('final_body')->nullable();
            $table->json('attachments')->nullable();
            $table->string('created_by', 100)->default('claude-triage');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->text('error')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approvals');
    }
};
