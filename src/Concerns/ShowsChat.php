<?php

namespace FirstlightUI\Chat\Concerns;

use FirstlightUI\Chat\ChatManager;
use FirstlightUI\Chat\Facades\Chat;
use FirstlightUI\Chat\Store;
use FirstlightUI\ChatProtocol\Message;
use FirstlightUI\ChatProtocol\Receipts;
use FirstlightUI\Media\MediaStorage;
use FirstlightUI\Media\MediaValue;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Events\App\AppForegrounded;
use NativePHP\Vibe\Facades\Vibe;

/**
 * One conversation on screen, published for `<firstlight:chat>` and
 * `<firstlight:chat-composer>`. Call openChat() from mount(); bind the
 * controls to the props and handlers below (see the README).
 */
trait ShowsChat
{
    public string $chatConversation = '';

    public string $chatMe = '';

    public string $chatTitle = '';

    /** @var list<array<string, mixed>> */
    public array $chatMessages = [];

    public bool $chatHasOlder = false;

    /** @var list<string> */
    public array $chatTyping = [];

    public string $chatDraft = '';

    /** @var list<MediaValue> */
    public array $chatPending = [];

    /** Messages published: grows with each "load older", up to the control's 500. */
    public int $chatLimit = 0;

    /** @var array<string, int> typing name => expiry time */
    public array $chatTypingUntil = [];

    public function openChat(string $conversation): void
    {
        $this->chatConversation = $conversation;
        $this->chatMe = (string) Chat::user();
        $this->chatLimit = min(500, (int) config('firstlight-chat.page_size', 200));

        if (Chat::realtime()) {
            Vibe::private('chat.conversation.'.$conversation)
                ->listenForWhisper('typing', fn ($event) => $this->chatSomeoneTyping((string) ($event->user ?? ''), (string) ($event->name ?? '')));
            Vibe::private('chat.user.'.$this->chatMe)
                ->on('chat.message', fn ($event) => Chat::sync((string) ($event->conversation ?? $conversation)))
                ->on('chat.cursor', fn () => Chat::sync())
                ->on('chat.conversation', fn () => Chat::sync())
                ->onReconnect(fn () => Chat::sync($conversation));
        }

        $this->refreshChat();
        Chat::sync($conversation);
    }

    /** Re-reads the conversation from the device cache. Runs after every background sync. */
    #[On(ChatManager::CHANGED)]
    public function refreshChat(): void
    {
        if ($this->chatConversation === '') {
            return;
        }
        $store = app(Store::class);
        $conversation = $store->conversation($this->chatConversation);
        if ($conversation === null) {
            $this->chatMessages = [];
            $this->chatHasOlder = false;

            return;
        }

        $names = [];
        foreach ($conversation->members as $member) {
            $names[$member->user] = $member->name;
        }
        $this->chatTitle = $conversation->title
            ?? implode(', ', array_values(array_diff_key($names, [$this->chatMe => true])));

        $rows = $store->messageRows($this->chatConversation, $this->chatLimit);
        $attachments = $store->attachmentRows(array_map(fn ($r) => $r->id, $rows));
        $newestOutgoing = null;
        foreach ($rows as $row) {
            if ($row->author === $this->chatMe && $row->seq !== null) {
                $newestOutgoing = $row->id;
            }
        }

        $messages = [];
        $previous = null;
        foreach ($rows as $row) {
            // The server's time follows seq, so stored messages are in order; unsent ones follow them.
            $at = new \DateTimeImmutable($row->stored_at ?? $row->sent_at);
            $at = $previous !== null && $at < $previous ? $previous : $at;
            $previous = $at;

            $message = array_filter([
                'id' => $row->id,
                'author' => $row->author,
                'sent-at' => $at->format('Y-m-d\TH:i:s.vP'),
                'body' => $row->body,
                'author-name' => $names[$row->author] ?? null,
                'attachments' => array_map($this->chatAttachment(...), $attachments[$row->id] ?? []),
            ], fn ($v) => $v !== null && $v !== []);

            if ($row->author === $this->chatMe) {
                if ($row->state !== 'stored') {
                    $message['status'] = $row->state;
                } elseif ($row->id === $newestOutgoing) {
                    $dto = new Message($row->id, $row->conversation_id, (int) $row->seq, $row->author, $row->body, [], $at, $at);
                    $message['status'] = Receipts::status($dto, $conversation)->value;
                    $message['read-by'] = Receipts::readBy($dto, $conversation);
                }
            }
            $messages[] = $message;
        }
        $this->chatMessages = $messages;

        $stored = count(array_filter($rows, fn ($r) => $r->seq !== null));
        $row = $store->conversationRow($this->chatConversation);
        $this->chatHasOlder = $this->chatLimit < 500
            && ($store->storedCount($this->chatConversation) > $stored || (int) $row->oldest_seq > 1);
        $this->chatPruneTyping();
    }

    // ── Composer ────────────────────────────────────

    public function chatSend(): void
    {
        $body = trim($this->chatDraft);
        if ($body === '' && $this->chatPending === []) {
            return;
        }
        Chat::send($this->chatConversation, $body === '' ? null : $body, $this->chatPending);
        $this->chatDraft = '';
        $this->chatPending = [];
        $this->refreshChat();
    }

    public function chatAttach(string $tempPath): void
    {
        $this->chatPending[] = MediaStorage::commit($tempPath, config('firstlight-chat.attachments.disk', 'local'), config('firstlight-chat.attachments.directory', 'chat-attachments').'/outgoing');
    }

    public function chatRemoveAttachment(int $index): void
    {
        MediaStorage::delete($this->chatPending[$index] ?? null);
        array_splice($this->chatPending, $index, 1);
    }

    /** Tells the others in the conversation that this person is typing. */
    public function chatTyped(): void
    {
        if (Chat::realtime()) {
            Vibe::private('chat.conversation.'.$this->chatConversation)
                ->whisper('typing', ['user' => $this->chatMe, 'name' => $this->chatMeName()]);
        }
    }

    // ── Transcript ──────────────────────────────────

    public function chatRead(string $messageId): void
    {
        $row = app(Store::class)->messageRow($messageId);
        if ($row?->seq !== null) {
            Chat::read($this->chatConversation, (int) $row->seq);
            $this->chatRemoveDelivered();
        }
    }

    public function chatRetry(string $messageId): void
    {
        Chat::retry($messageId);
        $this->refreshChat();
    }

    public function chatLoadOlder(): void
    {
        $store = app(Store::class);
        $this->chatLimit = min(500, $this->chatLimit + (int) config('firstlight-chat.page_size', 200));
        $stored = count(array_filter($store->messageRows($this->chatConversation, $this->chatLimit), fn ($r) => $r->seq !== null));
        if ($stored < $this->chatLimit) {
            Chat::loadOlder($this->chatConversation);
        }
        $this->refreshChat();
    }

    /** A file or not-yet-downloaded image was opened: fetch it, then it opens from the device. */
    public function chatOpenAttachment(string $messageId, string $attachmentId): void
    {
        Chat::download((int) $attachmentId);
    }

    #[On(AppForegrounded::class)]
    public function chatForegrounded(): void
    {
        if ($this->chatConversation !== '') {
            Chat::sync($this->chatConversation);
        }
    }

    /** Without broadcasts, an open conversation checks for new messages every 5 seconds. */
    #[Poll(5000)]
    public function chatPoll(): void
    {
        if ($this->chatConversation !== '' && ! Chat::realtime()) {
            Chat::sync($this->chatConversation);
        }
    }

    /** Typing names expire 6 seconds after the last whisper. */
    #[Poll(2000)]
    public function chatPruneTyping(): void
    {
        $now = time();
        $this->chatTypingUntil = array_filter($this->chatTypingUntil, fn (int $until) => $until > $now);
        $this->chatTyping = array_keys($this->chatTypingUntil);
    }

    protected function chatSomeoneTyping(string $user, string $name): void
    {
        if ($user === '' || $user === $this->chatMe) {
            return;
        }
        $this->chatTypingUntil[$name !== '' ? $name : $user] = time() + \FirstlightUI\ChatProtocol\Protocol::TYPING_EXPIRY_SECONDS;
        $this->chatPruneTyping();
    }

    private function chatMeName(): string
    {
        foreach (app(Store::class)->members($this->chatConversation) as $member) {
            if ($member->user === $this->chatMe) {
                return $member->name;
            }
        }

        return $this->chatMe;
    }

    /** Clears this conversation's notifications, where core NativePHP can (mobile-air #781). */
    private function chatRemoveDelivered(): void
    {
        $push = app(\Native\Mobile\PushNotifications::class);
        if (method_exists($push, 'removeDelivered')) {
            $push->removeDelivered($this->chatConversation);
        }
    }

    private function chatAttachment(object $a): array
    {
        $local = $a->local_path !== null && is_file($a->local_path);
        // The control needs a source for an image, so one not downloaded yet shows as a file until it is.
        $kind = $a->kind === 'image' && ! $local ? 'file' : $a->kind;

        return array_filter([
            'id' => (string) $a->id,
            'kind' => $kind,
            'source' => $local ? $a->local_path : null,
            'name' => $a->name,
            'mime' => $a->mime,
            'size' => (int) $a->size,
            'width' => $kind === 'image' ? $a->width : null,
            'height' => $kind === 'image' ? $a->height : null,
        ], fn ($v) => $v !== null);
    }
}
