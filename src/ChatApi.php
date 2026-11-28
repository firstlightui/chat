<?php

namespace FirstlightUI\Chat;

use FirstlightUI\ChatProtocol\Attachment;
use FirstlightUI\ChatProtocol\Enums\AttachmentKind;
use FirstlightUI\ChatProtocol\Enums\ErrorCode;
use FirstlightUI\ChatProtocol\Http\ConversationPage;
use FirstlightUI\ChatProtocol\Http\Cursors;
use FirstlightUI\ChatProtocol\Http\MessagePage;
use FirstlightUI\ChatProtocol\Http\MoveCursors;
use FirstlightUI\ChatProtocol\Http\RegisterDevice;
use FirstlightUI\ChatProtocol\Http\SendMessage;
use FirstlightUI\ChatProtocol\InvalidPayload;
use FirstlightUI\ChatProtocol\Message;
use FirstlightUI\ChatProtocol\Protocol;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/** The chat server's HTTP API, speaking the protocol's DTOs. */
class ChatApi
{
    private ?\Closure $token = null;

    public function authenticateUsing(\Closure $token): void
    {
        $this->token = $token;
    }

    public function conversations(?string $cursor): ConversationPage
    {
        return $this->call(fn ($h) => $h->get('conversations', array_filter(['cursor' => $cursor])), ConversationPage::fromArray(...));
    }

    public function messagesAfter(string $conversation, int $after, int $limit): MessagePage
    {
        return $this->call(fn ($h) => $h->get("conversations/{$conversation}/messages", ['after' => $after, 'limit' => $limit]), MessagePage::fromArray(...));
    }

    public function messagesBefore(string $conversation, int $before, int $limit): MessagePage
    {
        return $this->call(fn ($h) => $h->get("conversations/{$conversation}/messages", ['before' => $before, 'limit' => $limit]), MessagePage::fromArray(...));
    }

    public function send(string $conversation, SendMessage $message): Message
    {
        return $this->call(fn ($h) => $h->post("conversations/{$conversation}/messages", $message->toArray()), Message::fromArray(...));
    }

    public function moveCursors(string $conversation, MoveCursors $cursors): Cursors
    {
        return $this->call(fn ($h) => $h->post("conversations/{$conversation}/cursors", $cursors->toArray()), Cursors::fromArray(...));
    }

    public function upload(string $path, AttachmentKind $kind, ?string $name): Attachment
    {
        $name ??= basename($path);

        return $this->call(fn ($h) => $h
            ->attach('file', fopen($path, 'r'), $name)
            ->post('attachments', ['kind' => $kind->value, 'name' => $name]), Attachment::fromArray(...));
    }

    /** Downloads an attachment's content: the server redirects to a short-lived URL that needs no token. */
    public function download(string $attachment, string $to): void
    {
        $location = $this->call(fn ($h) => $h->withoutRedirecting()->get("attachments/{$attachment}"), redirect: true);
        if (! is_string($location) || $location === '') {
            throw new ApiException(null, 'The chat server did not redirect to the attachment.');
        }
        try {
            Http::timeout(60)->sink($to)->get($location)->throw();
        } catch (ConnectionException|\Illuminate\Http\Client\RequestException $e) {
            throw new ApiException(null, $e->getMessage());
        }
    }

    public function forgetDevice(string $token): void
    {
        $this->call(fn ($h) => $h->delete('devices/'.rawurlencode($token)));
    }

    public function registerDevice(string $token, RegisterDevice $device): void
    {
        $this->call(fn ($h) => $h->put('devices/'.rawurlencode($token), $device->toArray()));
    }

    private function call(\Closure $request, ?\Closure $parse = null, bool $redirect = false): mixed
    {
        $url = config('firstlight-chat.server.url') ?? throw new ApiException(null, 'Set firstlight-chat.server.url (CHAT_SERVER_URL).');
        $token = $this->token ? ($this->token)() : config('firstlight-chat.token');

        $client = Http::baseUrl(rtrim($url, '/').'/'.trim(config('firstlight-chat.server.prefix'), '/').'/')
            ->acceptJson()
            ->timeout(config('firstlight-chat.server.timeout', 15))
            ->withHeaders([Protocol::VERSION_HEADER => (string) Protocol::VERSION])
            ->when($token, fn (PendingRequest $h) => $h->withToken($token));

        try {
            /** @var Response $response */
            $response = $request($client);
        } catch (ConnectionException $e) {
            throw new ApiException(null, $e->getMessage());
        }

        if ($redirect && $response->redirect()) {
            return $response->header('Location');
        }
        if (! $response->successful()) {
            $code = ErrorCode::tryFrom((string) $response->json('error'));
            throw new ApiException($code, (string) ($response->json('message') ?? "Chat server answered {$response->status()}."), $response->status());
        }
        if ($parse === null) {
            return null;
        }
        $json = $response->json();
        try {
            return $parse(is_array($json) ? $json : throw new InvalidPayload('The response is not a JSON object.'));
        } catch (InvalidPayload $e) {
            throw new ApiException(null, 'The chat server sent an invalid response: '.$e->getMessage(), $response->status());
        }
    }
}
