<?php

namespace FirstlightUI\Chat\Facades;

use FirstlightUI\Chat\ChatManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void authenticateUsing(\Closure $token)
 * @method static void identifyUsing(\Closure $user)
 * @method static bool realtime()
 * @method static ?string user()
 * @method static void sync(string ...$conversations)
 * @method static string send(string $conversation, ?string $body, array $attachments = [])
 * @method static void retry(string $message)
 * @method static void read(string $conversation, int $seq)
 * @method static void loadOlder(string $conversation)
 * @method static void download(int $attachment)
 * @method static void registerDevice(string $token)
 * @method static int totalUnread()
 * @method static void forget()
 *
 * @see ChatManager
 */
class Chat extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return ChatManager::class;
    }
}
