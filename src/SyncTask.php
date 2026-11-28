<?php

namespace FirstlightUI\Chat;

use Native\Mobile\AsyncTask;

/** Runs {@see Sync} on a background PHP thread. */
class SyncTask extends AsyncTask
{
    public function handle(): bool
    {
        try {
            app(Sync::class)->run();

            return true;
        } catch (ApiException) {
            // Offline or refused; the next trigger tries again.
            return false;
        }
    }
}
