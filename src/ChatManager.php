<?php

namespace FirstlightUI\Chat;

use Closure;
use FirstlightUI\ChatProtocol\Enums\AttachmentKind;
use FirstlightUI\Media\MediaValue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Behind the {@see Facades\Chat} facade. */
class ChatManager
{
    /** The shared AsyncTask event screens refresh on after a sync. */
    public const CHANGED = 'firstlight-chat.changed';

    private ?Closure $user = null;

    public function __construct(private readonly Store $store, private readonly ChatApi $api) {}

    /** The signed-in user's API token, read each time a request is made. */
    public function authenticateUsing(Closure $token): void
    {
        $this->api->authenticateUsing($token);
    }

    /** The signed-in user's ID on the chat server, as the server writes it in `author`. */
    public function identifyUsing(Closure $user): void
    {
        $this->user = $user;
    }

    /**
     * Whether broadcasts can reach this device: on a device, with Vibe's
     * websocket connection configured. Without it, open chat screens sync
     * every few seconds instead.
     */
    public function realtime(): bool
    {
        return function_exists('nativephp_call')
            && filled(config('vibe.connection.key')) && filled(config('vibe.connection.host'));
    }

    public function user(): ?string
    {
        $user = $this->user ? ($this->user)() : (config('firstlight-chat.user') ?? auth()->id());

        return $user === null ? null : (string) $user;
    }

    /**
     * Starts one background sync, which also sends the outbox. Pass
     * conversations whose messages should be fetched now, such as the one
     * on screen. Calls made while a sync runs are folded into it.
     */
    public function sync(string ...$conversations): void
    {
        if ($conversations !== []) {
            $this->store->push('sync_conversations', $conversations);
        }
        $this->store->set('sync_again', true);
        SyncTask::dispatch()->shared(self::CHANGED);
    }

    /** Queues a message and starts sending it. Returns its ID. */
    public function send(string $conversation, ?string $body, array $attachments = []): string
    {
        $id = strtolower((string) Str::uuid7());
        $this->store->queue($conversation, $id, $this->user() ?? throw new \LogicException('No chat user. Call Chat::identifyUsing().'), $body, new \DateTimeImmutable, array_map($this->attachment(...), $attachments));
        $this->sync($conversation);

        return $id;
    }

    /** Sends a failed message again. */
    public function retry(string $message): void
    {
        $row = $this->store->messageRow($message);
        if ($row !== null && $this->store->requeue($message)) {
            $this->sync($row->conversation_id);
        }
    }

    /** Marks a conversation read up to $seq, on the device at once and on the server in the background. */
    public function read(string $conversation, int $seq): void
    {
        $user = $this->user();
        if ($user === null || $seq <= $this->store->readSeq($conversation, $user)) {
            return;
        }
        $this->store->readLocally($conversation, $user, $seq);
        $this->store->push('sync_reads', [[$conversation, $seq]]);
        $this->sync();
    }

    public function loadOlder(string $conversation): void
    {
        $this->store->push('sync_older', [$conversation]);
        $this->sync();
    }

    public function download(int $attachment): void
    {
        $this->store->push('sync_downloads', [$attachment]);
        $this->sync();
    }

    /** Registers this device's push token with the chat server on the next sync. */
    public function registerDevice(string $token): void
    {
        $this->store->set('device_token', $token);
        $this->sync();
    }

    public function totalUnread(): int
    {
        return (int) $this->store->get('total_unread', 0);
    }

    /** Forgets everything cached on the device, for sign-out. */
    public function forget(): void
    {
        foreach (['attachments', 'messages', 'members', 'conversations', 'state'] as $table) {
            $this->store->db()->table("chat_local_{$table}")->delete();
        }
    }

    private function attachment(MediaValue|string $file): array
    {
        if ($file instanceof MediaValue) {
            return [
                'kind' => str_starts_with($file->mime, 'image/') ? AttachmentKind::Image->value : AttachmentKind::File->value,
                'name' => basename($file->path),
                'mime' => $file->mime,
                'size' => $file->size,
                'width' => $file->width,
                'height' => $file->height,
                // Relative on the attachments disk, which survives iOS moving the app's container.
                'path' => $file->disk === config('firstlight-chat.attachments.disk', 'local')
                    ? $file->path
                    : Storage::disk($file->disk)->path($file->path),
            ];
        }
        $mime = mime_content_type($file) ?: 'application/octet-stream';
        $image = str_starts_with($mime, 'image/') ? @getimagesize($file) : false;

        return [
            'kind' => $image ? AttachmentKind::Image->value : AttachmentKind::File->value,
            'name' => basename($file),
            'mime' => $mime,
            'size' => (int) filesize($file),
            'width' => $image ? $image[0] : null,
            'height' => $image ? $image[1] : null,
            'path' => $file,
        ];
    }
}
