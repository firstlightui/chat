<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The on-device cache. Screens read only from these tables. */
return new class extends Migration
{
    public function getConnection(): ?string
    {
        return config('firstlight-chat.connection');
    }

    public function up(): void
    {
        Schema::create('chat_local_conversations', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->string('kind', 16);
            $table->string('title')->nullable();
            $table->string('avatar_url')->nullable();
            $table->unsignedBigInteger('last_seq')->default(0);
            $table->unsignedInteger('unread')->default(0);
            $table->string('muted_until')->nullable();
            $table->string('updated_at');
            // The highest seq stored with nothing missing below it, down to oldest_seq.
            $table->unsignedBigInteger('synced_seq')->default(0);
            // The lowest seq stored; 0 before the first load.
            $table->unsignedBigInteger('oldest_seq')->default(0);
        });

        Schema::create('chat_local_members', function (Blueprint $table) {
            $table->id();
            $table->string('conversation_id')->index();
            $table->unsignedInteger('position');
            $table->string('user');
            $table->string('name');
            $table->string('avatar_url')->nullable();
            $table->string('role', 16);
            $table->unsignedBigInteger('delivered_seq');
            $table->unsignedBigInteger('read_seq');
            $table->unique(['conversation_id', 'user']);
        });

        Schema::create('chat_local_messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('conversation_id');
            // null until the server stores it.
            $table->unsignedBigInteger('seq')->nullable();
            $table->string('author');
            $table->text('body')->nullable();
            $table->string('sent_at');
            // The server's time, which follows seq; null until stored.
            $table->string('stored_at')->nullable();
            // stored, sending or failed.
            $table->string('state', 16);
            $table->string('error')->nullable();
            $table->unsignedBigInteger('queued_order')->nullable();
            $table->index(['conversation_id', 'seq']);
            $table->index(['state', 'queued_order']);
        });

        Schema::create('chat_local_attachments', function (Blueprint $table) {
            $table->id();
            $table->uuid('message_id')->index();
            $table->unsignedSmallInteger('position');
            $table->string('remote_id')->nullable();
            $table->string('kind', 16);
            $table->string('name')->nullable();
            $table->string('mime');
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->string('local_path')->nullable();
        });

        Schema::create('chat_local_state', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->text('value')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['chat_local_state', 'chat_local_attachments', 'chat_local_messages', 'chat_local_members', 'chat_local_conversations'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
