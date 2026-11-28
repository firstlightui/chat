<?php

namespace FirstlightUI\Chat;

use FirstlightUI\Connectivity\PendingChanges;

/** Unsent messages, as Firstlight's connectivity status line counts them. */
class Outbox implements PendingChanges
{
    public function __construct(private readonly Store $store, private readonly ChatManager $chat) {}

    public function waitingCount(): int
    {
        return $this->store->countState('sending');
    }

    public function failedCount(): int
    {
        return $this->store->countState('failed');
    }

    public function isSyncing(): bool
    {
        return $this->store->get('sync_lock') !== null;
    }

    public function sync(): void
    {
        $this->chat->sync();
    }
}
