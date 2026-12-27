<?php

namespace MinecraftManager;

use App\Models\Server;
use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Http;

/** Wings refuses to start a server until it has read the configuration again, so this is repeated until the node confirms it. */
final class Unlock implements ShouldQueue
{
    use Queueable;

    public int $timeout = 40;
    public int $backoff = 30;

    public function __construct(public int $server) {}

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function handle(): void
    {
        if ($server = Server::find($this->server)) {
            // The method of the panel ignores error responses.
            Http::daemon($server->node)->post("/api/servers/$server->uuid/sync")->throw();
        }
    }
}
