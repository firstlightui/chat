<?php

namespace FirstlightUI\Chat;

use FirstlightUI\ChatProtocol\Enums\Platform;
use FirstlightUI\ChatProtocol\Http\MoveCursors;
use FirstlightUI\ChatProtocol\Http\RegisterDevice;
use FirstlightUI\ChatProtocol\Http\SendMessage;
use FirstlightUI\ChatProtocol\Message;
use Illuminate\Support\Facades\Storage;
use Native\Mobile\Facades\System;

/**
 * The background work: sends the outbox, then brings the cache up to date
 * with the server. Runs in {@see SyncTask}, off the UI thread. Requests made
 * while it runs are queued in the store and picked up before it stops, so
 * repeated triggers collapse into one pass.
 */
class Sync
{
    /** Images downloaded per pass. */
    private const IMAGES_PER_PASS = 30;

    public function __construct(private readonly Store $store, private readonly ChatApi $api, private readonly ChatManager $chat) {}

    public function run(): void
    {
        if (! $this->store->claim('sync_lock', 120)) {
            return;
        }
        try {
            // A pass that changes nothing ends the loop; requests made meanwhile get one more.
            do {
                $this->store->forget('sync_again');
                $this->pass();
            } while ($this->store->get('sync_again'));
        } finally {
            $this->store->forget('sync_lock');
        }
    }

    private function pass(): void
    {
        $me = $this->chat->user();
        if ($me === null) {
            return;
        }
        $this->registerDevice();
        $sent = $this->drainOutbox();
        $changed = $this->syncConversations();
        $requested = $this->store->pull('sync_conversations');
        $conversations = array_values(array_unique([...$requested, ...$sent, ...$changed]));

        foreach ($conversations as $conversation) {
            $this->syncMessages($conversation, $me);
        }
        foreach ($this->store->pull('sync_older') as $conversation) {
            $this->loadOlder($conversation);
        }
        $this->sendReads($me);
        $this->download([...$this->store->pull('sync_downloads'), ...$this->store->missingImages($conversations, self::IMAGES_PER_PASS)]);
    }

    /** @return list<string> conversations that got a message */
    private function drainOutbox(): array
    {
        $sent = [];
        foreach ($this->store->sending() as $row) {
            try {
                $ids = [];
                foreach ($this->store->attachmentRows([$row->id])[$row->id] ?? [] as $a) {
                    if ($a->remote_id === null) {
                        $file = $this->store->localFile($a);
                        if ($file === null) {
                            // The file left the device before it was sent; retrying can't bring it back.
                            $this->store->fail($row->id, \FirstlightUI\ChatProtocol\Enums\ErrorCode::AttachmentNotFound->value);

                            continue 2;
                        }
                        $uploaded = $this->api->upload($file, \FirstlightUI\ChatProtocol\Enums\AttachmentKind::from($a->kind), $a->name);
                        $this->store->setAttachmentRemote($a->id, $uploaded);
                        $a->remote_id = $uploaded->id;
                    }
                    $ids[] = $a->remote_id;
                }
                $message = $this->api->send($row->conversation_id, new SendMessage($row->id, $row->body, $ids, new \DateTimeImmutable($row->sent_at)));
                $this->store->putMessages([$message]);
                $sent[] = $row->conversation_id;
            } catch (ApiException $e) {
                if (! $e->failsMessage()) {
                    // Offline, signed out or the server is down: keep the rest in order and try later.
                    break;
                }
                $this->store->fail($row->id, $e->error->value);
            }
        }

        return $sent;
    }

    /** @return list<string> conversations that changed */
    private function syncConversations(): array
    {
        $changed = [];
        $cursor = $this->store->get('conversations_cursor');
        do {
            $page = $this->api->conversations($cursor);
            foreach ($page->conversations as $conversation) {
                $row = $this->store->conversationRow($conversation->id);
                $this->store->putConversation($conversation);
                if ($row === null || (int) $row->synced_seq < $conversation->lastSeq) {
                    $changed[] = $conversation->id;
                }
            }
            foreach ($page->removed as $id) {
                $this->store->removeConversation($id);
            }
            $cursor = $page->cursor;
            $this->store->set('conversations_cursor', $cursor);
            $this->store->set('total_unread', $page->totalUnread);
        } while ($page->hasMore);

        return $changed;
    }

    private function syncMessages(string $conversation, string $me): void
    {
        $row = $this->store->conversationRow($conversation);
        if ($row === null) {
            return;
        }
        $limit = (int) config('firstlight-chat.page_size', 200);
        $synced = (int) $row->synced_seq;
        $oldest = (int) $row->oldest_seq;

        try {
            if ($synced === 0 && (int) $row->last_seq > 0) {
                // First open: the newest page only; older history loads on scroll.
                $page = $this->api->messagesBefore($conversation, (int) $row->last_seq + 1, $limit);
                $this->store->putMessages($page->messages);
                if ($page->messages !== []) {
                    $synced = $page->messages[array_key_last($page->messages)]->seq;
                    $oldest = $page->messages[0]->seq;
                    $this->store->setSynced($conversation, $synced, $oldest);
                }
            }
            do {
                $page = $this->api->messagesAfter($conversation, $synced, $limit);
                $this->store->putMessages($page->messages);
                if ($page->messages !== []) {
                    $synced = $page->messages[array_key_last($page->messages)]->seq;
                    $oldest = $oldest ?: $page->messages[0]->seq;
                    $this->store->setSynced($conversation, $synced, $oldest);
                }
            } while ($page->hasMore);

            if ($synced > $this->store->deliveredSeq($conversation, $me)) {
                $this->store->putCursors($conversation, $me, $this->api->moveCursors($conversation, new MoveCursors($synced, null)));
            }
        } catch (ApiException $e) {
            if ($e->error === \FirstlightUI\ChatProtocol\Enums\ErrorCode::ConversationNotFound) {
                $this->store->removeConversation($conversation);

                return;
            }
            throw $e;
        }
    }

    private function loadOlder(string $conversation): void
    {
        $row = $this->store->conversationRow($conversation);
        if ($row === null || (int) $row->oldest_seq <= 1) {
            return;
        }
        $page = $this->api->messagesBefore($conversation, (int) $row->oldest_seq, (int) config('firstlight-chat.page_size', 200));
        $this->store->putMessages($page->messages);
        $this->store->setSynced($conversation, (int) $row->synced_seq, $page->messages === [] ? 1 : $page->messages[0]->seq);
    }

    private function sendReads(string $me): void
    {
        $reads = $this->store->pull('sync_reads');
        foreach ($reads as $i => [$conversation, $seq]) {
            if ($this->store->conversationRow($conversation) === null) {
                continue;
            }
            try {
                $this->store->putCursors($conversation, $me, $this->api->moveCursors($conversation, new MoveCursors(null, $seq)));
            } catch (ApiException $e) {
                // Keep unsent reads: the screen moved them locally and will not report them again.
                $this->store->push('sync_reads', array_slice($reads, $i));
                throw $e;
            }
        }
    }

    /** @param  list<int>  $attachments */
    private function download(array $attachments): void
    {
        $disk = Storage::disk(config('firstlight-chat.attachments.disk', 'local'));
        foreach (array_unique($attachments) as $id) {
            $a = $this->store->attachmentRow($id);
            if ($a === null || $a->remote_id === null || $this->store->localFile($a) !== null) {
                continue;
            }
            $relative = trim(config('firstlight-chat.attachments.directory', 'chat-attachments'), '/').'/'.$a->remote_id.'-'.preg_replace('/[^A-Za-z0-9._-]/', '_', $a->name ?? 'file');
            $path = $disk->path($relative);
            is_dir(dirname($path)) || mkdir(dirname($path), 0755, true);
            $this->api->download($a->remote_id, $path);
            $this->store->setAttachmentPath($id, $relative);
        }
    }

    private function registerDevice(): void
    {
        $token = $this->store->get('device_token');
        if ($token === null || $this->store->get('device_token_registered') === $token) {
            return;
        }
        $platform = System::isAndroid() ? Platform::Android : Platform::Ios;
        $this->api->registerDevice($token, new RegisterDevice($platform, (string) config('nativephp.version', '0'), app()->getLocale()));
        $this->store->set('device_token_registered', $token);
    }
}
