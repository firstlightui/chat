<?php

namespace FirstlightUI\Chat\Concerns;

use FirstlightUI\Chat\ChatManager;
use FirstlightUI\Chat\Facades\Chat;
use FirstlightUI\Chat\Store;
use Native\Mobile\Attributes\On;
use Native\Mobile\Attributes\Poll;
use Native\Mobile\Events\App\AppForegrounded;
use NativePHP\Vibe\Facades\Vibe;

/**
 * The conversation list, newest activity first, from the device cache.
 * Call listConversations() from mount() and render $chatConversations with
 * List Item or your own rows.
 */
trait ListsConversations
{
    /** @var list<array{id: string, title: string, avatar-url: ?string, unread: int, preview: ?string, updated-at: string, muted: bool}> */
    public array $chatConversations = [];

    public int $chatTotalUnread = 0;

    public function listConversations(): void
    {
        $me = Chat::user();
        if ($me !== null && Chat::realtime()) {
            Vibe::private('chat.user.'.$me)
                ->on('chat.message', fn () => Chat::sync())
                ->on('chat.conversation', fn () => Chat::sync())
                ->onReconnect(fn () => Chat::sync());
        }
        $this->refreshConversations();
        Chat::sync();
    }

    #[On(ChatManager::CHANGED)]
    public function refreshConversations(): void
    {
        $store = app(Store::class);
        $me = Chat::user();
        $now = new \DateTimeImmutable;

        $this->chatConversations = array_map(function (object $row) use ($store, $me, $now) {
            $members = $store->members($row->id);
            $others = array_values(array_filter($members, fn ($m) => $m->user !== $me));
            $last = $store->messageRows($row->id, 1);
            $last = end($last) ?: null;

            return [
                'id' => $row->id,
                'title' => $row->title ?? implode(', ', array_map(fn ($m) => $m->name, $others)),
                'avatar-url' => $row->avatar_url ?? ($row->kind === 'direct' ? ($others[0]->avatar_url ?? null) : null),
                'unread' => (int) $row->unread,
                'preview' => $last?->body,
                'updated-at' => $row->updated_at,
                'muted' => $row->muted_until !== null && new \DateTimeImmutable($row->muted_until) > $now,
            ];
        }, $store->conversationRows());

        $this->chatTotalUnread = Chat::totalUnread();
        $push = app(\Native\Mobile\PushNotifications::class);
        if (method_exists($push, 'setBadge')) {
            $push->setBadge($this->chatTotalUnread);
        }
    }

    /** Without broadcasts, the list checks for changes every 10 seconds. */
    #[Poll(10000)]
    public function conversationsPoll(): void
    {
        if (! Chat::realtime()) {
            Chat::sync();
        }
    }

    #[On(AppForegrounded::class)]
    public function conversationsForegrounded(): void
    {
        Chat::sync();
    }
}
