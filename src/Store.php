<?php

namespace FirstlightUI\Chat;

use FirstlightUI\ChatProtocol\Attachment;
use FirstlightUI\ChatProtocol\Conversation;
use FirstlightUI\ChatProtocol\Enums\ConversationKind;
use FirstlightUI\ChatProtocol\Enums\MemberRole;
use FirstlightUI\ChatProtocol\Http\Cursors;
use FirstlightUI\ChatProtocol\Member;
use FirstlightUI\ChatProtocol\Message;
use FirstlightUI\ChatProtocol\Support\Field;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** The on-device cache. Screens read it; only the background sync writes what the server says. */
class Store
{
    private bool $waits = false;

    public function db(): ConnectionInterface
    {
        $db = DB::connection(config('firstlight-chat.connection'));
        // Screens and the background sync write the same SQLite file from separate PHP threads.
        // Without a busy timeout, whichever comes second fails at once with "database is locked".
        if (! $this->waits && $db->getDriverName() === 'sqlite') {
            $db->statement('PRAGMA busy_timeout = 5000');
            $this->waits = true;
        }

        return $db;
    }

    private function table(string $name): Builder
    {
        return $this->db()->table("chat_local_{$name}");
    }

    // ── Key-value state ─────────────────────────────

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->table('state')->where('key', $key)->value('value');

        return $value === null ? $default : json_decode($value, true);
    }

    public function set(string $key, mixed $value): void
    {
        $this->table('state')->updateOrInsert(['key' => $key], ['value' => json_encode($value)]);
    }

    public function forget(string $key): void
    {
        $this->table('state')->where('key', $key)->delete();
    }

    /** Takes a lock unless another holder took it less than $seconds ago. */
    public function claim(string $key, int $seconds): bool
    {
        return $this->db()->transaction(function () use ($key, $seconds) {
            $held = $this->get($key);
            if ($held !== null && $held > time() - $seconds) {
                return false;
            }
            $this->set($key, time());

            return true;
        });
    }

    /** Adds values to a set kept under $key. */
    public function push(string $key, array $values): void
    {
        $this->db()->transaction(fn () => $this->set($key, array_values(array_unique([...$this->get($key, []), ...$values]))));
    }

    /** Returns and empties the set kept under $key. */
    public function pull(string $key): array
    {
        return $this->db()->transaction(function () use ($key) {
            $values = $this->get($key, []);
            $this->forget($key);

            return $values;
        });
    }

    // ── Conversations ───────────────────────────────

    public function putConversation(Conversation $c): void
    {
        $this->db()->transaction(function () use ($c) {
            $this->table('conversations')->updateOrInsert(['id' => $c->id], [
                'kind' => $c->kind->value,
                'title' => $c->title,
                'avatar_url' => $c->avatarUrl,
                'last_seq' => $c->lastSeq,
                'unread' => $c->unread,
                'muted_until' => Field::formatTime($c->mutedUntil),
                'updated_at' => Field::formatTime($c->updatedAt),
            ]);
            $this->table('members')->where('conversation_id', $c->id)->delete();
            $this->table('members')->insert(array_map(fn (Member $m, int $i) => [
                'conversation_id' => $c->id,
                'position' => $i,
                'user' => $m->user,
                'name' => $m->name,
                'avatar_url' => $m->avatarUrl,
                'role' => $m->role->value,
                'delivered_seq' => $m->deliveredSeq,
                'read_seq' => $m->readSeq,
            ], $c->members, array_keys($c->members)));
            if ($c->lastMessage !== null) {
                $this->putMessages([$c->lastMessage]);
            }
        });
    }

    public function removeConversation(string $id): void
    {
        $this->db()->transaction(function () use ($id) {
            $messages = $this->table('messages')->where('conversation_id', $id)->pluck('id');
            $this->table('attachments')->whereIn('message_id', $messages)->delete();
            $this->table('messages')->where('conversation_id', $id)->delete();
            $this->table('members')->where('conversation_id', $id)->delete();
            $this->table('conversations')->where('id', $id)->delete();
        });
    }

    public function conversationRow(string $id): ?object
    {
        return $this->table('conversations')->where('id', $id)->first();
    }

    /** @return list<object> newest activity first */
    public function conversationRows(): array
    {
        return $this->table('conversations')->orderByDesc('updated_at')->orderByDesc('id')->get()->all();
    }

    /** @return list<object> in member order */
    public function members(string $conversation): array
    {
        return $this->table('members')->where('conversation_id', $conversation)->orderBy('position')->get()->all();
    }

    /** The conversation as a protocol object, for {@see \FirstlightUI\ChatProtocol\Receipts}. */
    public function conversation(string $id): ?Conversation
    {
        $row = $this->conversationRow($id);
        if ($row === null) {
            return null;
        }

        return new Conversation(
            $row->id,
            ConversationKind::from($row->kind),
            $row->title,
            $row->avatar_url,
            array_map(fn ($m) => new Member($m->user, $m->name, $m->avatar_url, MemberRole::from($m->role), (int) $m->delivered_seq, (int) $m->read_seq), $this->members($id)),
            (int) $row->last_seq,
            null,
            (int) $row->unread,
            $row->muted_until ? new \DateTimeImmutable($row->muted_until) : null,
            new \DateTimeImmutable($row->updated_at),
        );
    }

    public function setSynced(string $conversation, int $synced, ?int $oldest = null): void
    {
        $this->table('conversations')->where('id', $conversation)->update(array_filter([
            'synced_seq' => $synced,
            'oldest_seq' => $oldest,
        ], fn ($v) => $v !== null));
    }

    /** Applies the server's answer to a cursor move by $user. */
    public function putCursors(string $conversation, string $user, Cursors $cursors): void
    {
        $this->table('members')->where('conversation_id', $conversation)->where('user', $user)
            ->update(['delivered_seq' => $cursors->deliveredSeq, 'read_seq' => $cursors->readSeq]);
        $this->table('conversations')->where('id', $conversation)->update(['unread' => $cursors->unread]);
        $this->set('total_unread', $cursors->totalUnread);
    }

    /** Moves $user's read cursor locally, ahead of the server, and recounts unread. */
    public function readLocally(string $conversation, string $user, int $seq): void
    {
        $this->table('members')->where('conversation_id', $conversation)->where('user', $user)
            ->where('read_seq', '<', $seq)->update(['read_seq' => $seq]);
        $row = $this->conversationRow($conversation);
        if ($row !== null) {
            $this->table('conversations')->where('id', $conversation)->update(['unread' => max(0, (int) $row->last_seq - $this->readSeq($conversation, $user))]);
        }
    }

    public function readSeq(string $conversation, string $user): int
    {
        return (int) $this->table('members')->where('conversation_id', $conversation)->where('user', $user)->value('read_seq');
    }

    public function deliveredSeq(string $conversation, string $user): int
    {
        return (int) $this->table('members')->where('conversation_id', $conversation)->where('user', $user)->value('delivered_seq');
    }

    // ── Messages ────────────────────────────────────

    /** @param  list<Message>  $messages */
    public function putMessages(array $messages): void
    {
        $this->db()->transaction(function () use ($messages) {
            foreach ($messages as $m) {
                $this->table('messages')->updateOrInsert(['id' => $m->id], [
                    'conversation_id' => $m->conversation,
                    'seq' => $m->seq,
                    'author' => $m->author,
                    'body' => $m->body,
                    'sent_at' => Field::formatTime($m->sentAt),
                    'stored_at' => Field::formatTime($m->storedAt),
                    'state' => 'stored',
                    'error' => null,
                    'queued_order' => null,
                ]);
                foreach ($m->attachments as $i => $a) {
                    $this->putAttachment($m->id, $i, $a);
                }
            }
        });
    }

    private function putAttachment(string $message, int $position, Attachment $a): void
    {
        $this->table('attachments')->updateOrInsert(['message_id' => $message, 'position' => $position], [
            'remote_id' => $a->id,
            'kind' => $a->kind->value,
            'name' => $a->name,
            'mime' => $a->mime,
            'size' => $a->size,
            'width' => $a->width,
            'height' => $a->height,
        ]);
    }

    /**
     * The newest $limit stored messages, then the unsent ones in queue order.
     *
     * @return list<object>
     */
    public function messageRows(string $conversation, int $limit): array
    {
        $stored = $this->table('messages')->where('conversation_id', $conversation)->whereNotNull('seq')
            ->orderByDesc('seq')->limit($limit)->get()->reverse()->values();
        $unsent = $this->table('messages')->where('conversation_id', $conversation)->whereNull('seq')
            ->orderBy('queued_order')->get();

        return [...$stored, ...$unsent];
    }

    public function messageRow(string $id): ?object
    {
        return $this->table('messages')->where('id', $id)->first();
    }

    public function storedCount(string $conversation): int
    {
        return $this->table('messages')->where('conversation_id', $conversation)->whereNotNull('seq')->count();
    }

    /** @return array<string, list<object>> attachment rows by message id, in order */
    public function attachmentRows(array $messages): array
    {
        return $this->table('attachments')->whereIn('message_id', $messages)->orderBy('position')->get()
            ->groupBy('message_id')->map(fn ($rows) => $rows->values()->all())->all();
    }

    public function attachmentRow(int $id): ?object
    {
        return $this->table('attachments')->where('id', $id)->first();
    }

    public function setAttachmentRemote(int $id, Attachment $a): void
    {
        $this->table('attachments')->where('id', $id)->update(['remote_id' => $a->id, 'width' => $a->width, 'height' => $a->height]);
    }

    public function setAttachmentPath(int $id, string $path): void
    {
        $this->table('attachments')->where('id', $id)->update(['local_path' => $path]);
    }

    /**
     * The attachment's file on this device now, or null when it isn't here.
     *
     * Files on the attachments disk are kept relative to it, because iOS moves the
     * app's container on every install and update. Older rows hold the absolute
     * path from then; they are found again under the same attachments directory.
     */
    public function localFile(object $attachment): ?string
    {
        $path = $attachment->local_path;
        if ($path === null || $path === '') {
            return null;
        }
        $disk = Storage::disk(config('firstlight-chat.attachments.disk', 'local'));
        if (! str_starts_with($path, '/')) {
            $path = $disk->path($path);
        } elseif (! is_file($path)) {
            $directory = '/'.trim(config('firstlight-chat.attachments.directory', 'chat-attachments'), '/').'/';
            $at = strrpos($path, $directory);
            $path = $at === false ? $path : $disk->path(substr($path, $at + 1));
        }

        return is_file($path) ? $path : null;
    }

    /**
     * Images in these conversations not yet on the device, newest first.
     *
     * @return list<int>
     */
    public function missingImages(array $conversations, int $limit): array
    {
        return $this->table('attachments')
            ->join('chat_local_messages as m', 'm.id', '=', 'chat_local_attachments.message_id')
            ->whereIn('m.conversation_id', $conversations)
            ->where('chat_local_attachments.kind', 'image')
            ->whereNull('chat_local_attachments.local_path')->whereNotNull('chat_local_attachments.remote_id')
            ->orderByDesc('m.seq')->limit($limit)->pluck('chat_local_attachments.id')->map(fn ($id) => (int) $id)->all();
    }

    // ── Outbox ──────────────────────────────────────

    /** @param  list<array{kind: string, name: ?string, mime: string, size: int, width: ?int, height: ?int, path: string}>  $attachments */
    public function queue(string $conversation, string $id, string $author, ?string $body, \DateTimeImmutable $sentAt, array $attachments): void
    {
        $this->db()->transaction(function () use ($conversation, $id, $author, $body, $sentAt, $attachments) {
            $this->table('messages')->insert([
                'id' => $id,
                'conversation_id' => $conversation,
                'author' => $author,
                'body' => $body,
                'sent_at' => Field::formatTime($sentAt),
                'state' => 'sending',
                'queued_order' => $this->nextOrder(),
            ]);
            foreach ($attachments as $i => $a) {
                $this->table('attachments')->insert([
                    'message_id' => $id,
                    'position' => $i,
                    'kind' => $a['kind'],
                    'name' => $a['name'],
                    'mime' => $a['mime'],
                    'size' => $a['size'],
                    'width' => $a['width'],
                    'height' => $a['height'],
                    'local_path' => $a['path'],
                ]);
            }
        });
    }

    /** Puts a failed message back at the end of the queue. */
    public function requeue(string $id): bool
    {
        return $this->table('messages')->where('id', $id)->where('state', 'failed')
            ->update(['state' => 'sending', 'error' => null, 'queued_order' => $this->nextOrder()]) > 0;
    }

    public function fail(string $id, string $error): void
    {
        $this->table('messages')->where('id', $id)->whereNull('seq')->update(['state' => 'failed', 'error' => $error]);
    }

    /** @return list<object> */
    public function sending(): array
    {
        return $this->table('messages')->where('state', 'sending')->orderBy('queued_order')->get()->all();
    }

    public function countState(string $state): int
    {
        return $this->table('messages')->where('state', $state)->count();
    }

    private function nextOrder(): int
    {
        return (int) $this->table('messages')->max('queued_order') + 1;
    }
}
