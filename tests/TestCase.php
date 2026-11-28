<?php

namespace Tests;

use FirstlightUI\Chat\ChatServiceProvider;
use FirstlightUI\ChatServer\ChatServiceProvider as ServerServiceProvider;
use FirstlightUI\FirstlightServiceProvider;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Orchestra\Testbench\TestCase as Orchestra;
use Tests\Fixtures\User;

/**
 * The device and the server in one app: the plugin's HTTP calls are routed
 * into chat-server's real routes, authenticated by the bearer token, which
 * is a user ID. Set $this->offline to make every call fail as a network
 * error would.
 */
abstract class TestCase extends Orchestra
{
    public bool $offline = false;

    protected function getPackageProviders($app): array
    {
        return [FirstlightServiceProvider::class, ServerServiceProvider::class, ChatServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('database.default', 'testing');
        $app['config']->set('chat.users.model', User::class);
        $app['config']->set('chat.routes.middleware', ['api', 'auth']);
        $app['config']->set('broadcasting.default', 'null');
        $app['config']->set('firstlight-chat.server.url', 'http://chat.test');
        $app['config']->set('filesystems.disks.local.root', sys_get_temp_dir().'/firstlight-chat-tests');
    }

    protected function defineDatabaseMigrations(): void
    {
        Schema::create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('password')->nullable();
            $table->timestamps();
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        \Native\Mobile\AsyncTask::fake();

        Http::fake(function (ClientRequest $request) {
            if ($this->offline) {
                throw new \Illuminate\Http\Client\ConnectionException('Offline.');
            }
            $url = parse_url($request->url());
            $uri = $url['path'].(isset($url['query']) ? '?'.$url['query'] : '');
            $token = str_replace('Bearer ', '', $request->header('Authorization')[0] ?? '');
            $this->app['auth']->forgetGuards();
            if ($token !== '') {
                $this->actingAs(User::findOrFail($token));
            }
            $server = ['HTTP_ACCEPT' => 'application/json', 'HTTP_FIRSTLIGHT_CHAT_VERSION' => $request->header('Firstlight-Chat-Version')[0] ?? ''];

            if ($request->isMultipart()) {
                $fields = [];
                $files = [];
                foreach ($request->data() as $part) {
                    if (isset($part['filename'])) {
                        $tmp = tempnam(sys_get_temp_dir(), 'up');
                        file_put_contents($tmp, is_resource($part['contents']) ? stream_get_contents($part['contents']) : (string) $part['contents']);
                        $files[$part['name']] = new UploadedFile($tmp, $part['filename'], null, null, true);
                    } else {
                        $fields[$part['name']] = $part['contents'];
                    }
                }
                $response = $this->call($request->method(), $uri, $fields, [], $files, $server);
            } else {
                $response = $this->call($request->method(), $uri, [], [], [], [...$server, 'CONTENT_TYPE' => 'application/json'], $request->body());
            }
            $body = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse
                ? file_get_contents($response->baseResponse->getFile()->getPathname())
                : ($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent());

            return Http::response($body, $response->getStatusCode(), $response->headers->all());
        });
    }
}
