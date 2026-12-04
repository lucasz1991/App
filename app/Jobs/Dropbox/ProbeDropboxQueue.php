<?php

namespace App\Jobs\Dropbox;

use App\Services\Dropbox\SyncHealth;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProbeDropboxQueue implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $timeout = 10;

    public function __construct(public string $queueName) {}

    public function handle(): void
    {
        app(SyncHealth::class)->heartbeat($this->job);
    }
}
