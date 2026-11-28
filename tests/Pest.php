<?php

use FirstlightUI\Chat\Facades\Chat;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\User;

uses(Tests\TestCase::class, RefreshDatabase::class)->in(__DIR__);

function person(string $name): User
{
    return User::create(['name' => $name]);
}

/** Signs the device in as $user. */
function onDevice(User $user): void
{
    Chat::identifyUsing(fn () => (string) $user->id);
    Chat::authenticateUsing(fn () => (string) $user->id);
}
