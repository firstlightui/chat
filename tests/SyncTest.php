<?php

use FirstlightUI\Chat\Concerns\ShowsChat;
use FirstlightUI\Chat\Facades\Chat;
use FirstlightUI\Chat\Outbox;
use FirstlightUI\Chat\Store;
use FirstlightUI\ChatServer\Facades\Chat as Server;
use FirstlightUI\ChatServer\Models\Member;
use FirstlightUI\ChatServer\Models\Message;
use FirstlightUI\ChatProtocol\Http\SendMessage;
use FirstlightUI\Elements\Chat as ChatElement;
use FirstlightUI\NativeComponent;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Native\Mobile\Edge\CallbackRegistry;
use Native\Mobile\Edge\ElementRegistry;
use Native\Mobile\Edge\NativeElementCollector;

beforeEach(function () {
    $this->jo = person('Jo Park');
    $this->sam = person('Sam Lee');
    $this->alex = person('Alex Kim');
    $this->group = Server::group('Dinner', [$this->jo, $this->sam, $this->alex]);
    onDevice($this->jo);
});

function screen(string $conversation): NativeComponent
{
    $screen = new class extends NativeComponent
    {
        use ShowsChat;

        public function render(): \Native\Mobile\Edge\Element
        {
            return \Native\Mobile\Edge\Components\Layout\Column::make();
        }
    };
    $screen->openChat($conversation);
    // On a device the finished sync refreshes the screen; the fake runs it inline without that event.
    $screen->refreshChat();

    return $screen;
}

function serverSend($group, $author, string $body, ?string $at = null): void
{
    Server::send($group, $author, new SendMessage((string) Str::uuid7(), $body, [], new DateTimeImmutable($at ?? 'now')));
}

/** Validates the screen's props the way <firstlight:chat> does before publishing. */
function publishable(NativeComponent $screen): array
{
    NativeElementCollector::reset();
    ElementRegistry::register('firstlight.chat', ChatElement::class);
    NativeElementCollector::leaf('firstlight.chat', ['me' => $screen->chatMe, 'label' => 'Chat', 'messages' => $screen->chatMessages, 'typing' => $screen->chatTyping, 'has-older' => $screen->chatHasOlder]);

    return NativeElementCollector::collect()->toArray(new CallbackRegistry);
}

it('queues messages offline in order and sends each once when back online', function () {
    $screen = screen($this->group->id);
    $this->offline = true;
    foreach (['one', 'two', 'three'] as $body) {
        $screen->chatDraft = $body;
        $screen->chatSend();
    }

    expect(array_column($screen->chatMessages, 'status'))->toBe(['sending', 'sending', 'sending'])
        ->and($screen->chatDraft)->toBe('')
        ->and(app(Outbox::class)->waitingCount())->toBe(3)
        ->and(Message::count())->toBe(0);

    $this->offline = false;
    app(Outbox::class)->sync();
    Chat::sync();
    $screen->refreshChat();

    expect(Message::orderBy('seq')->pluck('body')->all())->toBe(['one', 'two', 'three'])
        ->and(app(Outbox::class)->waitingCount())->toBe(0)
        ->and(array_column($screen->chatMessages, 'body'))->toBe(['one', 'two', 'three'])
        // Only the newest outgoing message carries a status.
        ->and(array_column($screen->chatMessages, 'status'))->toBe(['sent']);
});

it('marks a refused message failed, and sends it on retry', function () {
    $screen = screen($this->group->id);
    config(['chat.limits.body_max_length' => 5]);
    $screen->chatDraft = 'Anyone?';
    $screen->chatSend();

    $id = $screen->chatMessages[0]['id'];
    expect($screen->chatMessages[0]['status'])->toBe('failed')
        ->and(app(Outbox::class)->failedCount())->toBe(1);

    config(['chat.limits.body_max_length' => 100]);
    $screen->chatRetry($id);
    $screen->refreshChat();

    expect(Message::pluck('body')->all())->toBe(['Anyone?'])
        ->and($screen->chatMessages[0]['id'])->toBe($id)
        ->and($screen->chatMessages[0]['status'])->toBe('sent')
        ->and(app(Outbox::class)->failedCount())->toBe(0);
});

it('fetches new messages, reports delivery, and shows receipts from the other members cursors', function () {
    serverSend($this->group, $this->sam, 'See you at 6');
    $screen = screen($this->group->id);
    $screen->chatDraft = 'On my way';
    $screen->chatSend();

    expect(array_column($screen->chatMessages, 'body'))->toBe(['See you at 6', 'On my way'])
        ->and($screen->chatMessages[0]['author-name'])->toBe('Sam Lee')
        ->and(Member::where('user_id', $this->jo->id)->value('delivered_seq'))->toBe(2);

    // Sam reads it; Alex has it delivered but unread.
    Server::moveCursors($this->group, $this->sam, 2, 2);
    Server::moveCursors($this->group, $this->alex, 2, null);
    Chat::sync($this->group->id);
    $screen->refreshChat();

    expect($screen->chatMessages[1]['status'])->toBe('delivered')
        ->and($screen->chatMessages[1]['read-by'])->toBe(['Sam Lee']);
    publishable($screen);
});

it('reads up to a message on the device at once and moves the server cursor', function () {
    serverSend($this->group, $this->sam, 'a');
    serverSend($this->group, $this->alex, 'b');
    serverSend($this->group, $this->sam, 'c');
    $screen = screen($this->group->id);

    expect(app(Store::class)->conversationRow($this->group->id)->unread)->toBe(3);

    $screen->chatRead($screen->chatMessages[1]['id']);

    expect(Member::where('user_id', $this->jo->id)->value('read_seq'))->toBe(2)
        ->and(app(Store::class)->conversationRow($this->group->id)->unread)->toBe(1)
        ->and(Chat::totalUnread())->toBe(1);
});

it('keeps a read made offline and sends it once online', function () {
    serverSend($this->group, $this->sam, 'a');
    $screen = screen($this->group->id);
    $this->offline = true;
    $screen->chatRead($screen->chatMessages[0]['id']);

    expect(app(Store::class)->conversationRow($this->group->id)->unread)->toBe(0)
        ->and(Member::where('user_id', $this->jo->id)->value('read_seq'))->toBe(0);

    $this->offline = false;
    Chat::sync();

    expect(Member::where('user_id', $this->jo->id)->value('read_seq'))->toBe(1);
});

it('publishes in seq order even when a sender\'s clock was behind', function () {
    serverSend($this->group, $this->sam, 'first', '2026-11-28T10:00:00Z');
    serverSend($this->group, $this->alex, 'second, from a slow clock', '2026-11-28T09:00:00Z');
    $screen = screen($this->group->id);

    expect(array_column($screen->chatMessages, 'body'))->toBe(['first', 'second, from a slow clock']);
    publishable($screen);
});

it('opens a long conversation at its newest page and loads older history on scroll', function () {
    config(['firstlight-chat.page_size' => 3]);
    foreach (range(1, 7) as $n) {
        serverSend($this->group, $this->sam, "m{$n}");
    }
    $screen = screen($this->group->id);

    expect(array_column($screen->chatMessages, 'body'))->toBe(['m5', 'm6', 'm7'])
        ->and($screen->chatHasOlder)->toBeTrue();

    $screen->chatLoadOlder();
    $screen->refreshChat();
    expect(array_column($screen->chatMessages, 'body'))->toBe(['m2', 'm3', 'm4', 'm5', 'm6', 'm7']);

    $screen->chatLoadOlder();
    $screen->refreshChat();
    expect(array_column($screen->chatMessages, 'body'))->toBe(['m1', 'm2', 'm3', 'm4', 'm5', 'm6', 'm7'])
        ->and($screen->chatHasOlder)->toBeFalse();
});

it('drops a conversation the user was removed from', function () {
    screen($this->group->id);
    Server::remove($this->group, $this->jo);
    Chat::sync();

    expect(app(Store::class)->conversationRow($this->group->id))->toBeNull();
});

it('shows typing names until they expire', function () {
    $screen = screen($this->group->id);
    (fn () => $this->chatSomeoneTyping((string) test()->sam->id, 'Sam Lee'))->call($screen);
    (fn () => $this->chatSomeoneTyping((string) test()->jo->id, 'Jo Park'))->call($screen);

    expect($screen->chatTyping)->toBe(['Sam Lee']);

    $screen->chatTypingUntil['Sam Lee'] = time() - 1;
    $screen->chatPruneTyping();
    expect($screen->chatTyping)->toBe([]);
});

it('uploads a photo with its message, and downloads one sent by someone else', function () {
    $screen = screen($this->group->id);
    $tmp = sys_get_temp_dir().'/chat-photo-'.uniqid().'.png';
    imagepng(imagecreatetruecolor(40, 30), $tmp);
    $screen->chatAttach($tmp);
    $screen->chatSend();

    $stored = \FirstlightUI\ChatServer\Models\Attachment::sole();
    expect($stored->kind->value)->toBe('image')->and($stored->width)->toBe(40)
        ->and($screen->chatMessages[0]['attachments'][0]['kind'])->toBe('image')
        ->and($screen->chatPending)->toBe([]);
    publishable($screen);

    // Sam's device sees the photo arrive and downloads it in the same sync.
    // A fresh device: nothing cached, so the photo must come from the server.
    Chat::forget();
    onDevice($this->sam);
    $sams = screen($this->group->id);
    $photo = $sams->chatMessages[0]['attachments'][0];
    expect($photo['kind'])->toBe('image')
        ->and($photo['source'])->not->toBe($tmp)
        ->and(is_file($photo['source']))->toBeTrue()
        ->and(getimagesize($photo['source'])[0])->toBe(40);
    publishable($sams);
});

it('keeps showing sent photos after iOS moves the app container', function () {
    $screen = screen($this->group->id);
    foreach ([1, 2] as $n) {
        $tmp = sys_get_temp_dir().'/chat-photo-'.uniqid().'.png';
        imagepng(imagecreatetruecolor(40, 30), $tmp);
        $screen->chatAttach($tmp);
    }
    $screen->chatSend();
    // A row saved before paths were relative holds the absolute path of that install.
    $rows = app(Store::class)->db()->table('chat_local_attachments')->orderBy('position');
    $legacy = $rows->clone()->where('position', 1)->first();
    $rows->clone()->where('id', $legacy->id)->update(['local_path' => Storage::disk('local')->path($legacy->local_path)]);

    // An install or update gives the app a new container path, with the same files inside.
    $old = config('filesystems.disks.local.root');
    $new = $old.'-moved-'.uniqid();
    rename($old, $new);
    config(['filesystems.disks.local.root' => $new]);
    Storage::forgetDisk('local');

    $screen->refreshChat();
    $photos = $screen->chatMessages[0]['attachments'];
    expect(array_column($photos, 'kind'))->toBe(['image', 'image']);
    foreach ($photos as $photo) {
        expect($photo['source'])->toStartWith($new.'/')->and(is_file($photo['source']))->toBeTrue();
    }
});
