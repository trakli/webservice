<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

class ImportSessionUpdated implements ShouldBroadcastNow
{
    use Dispatchable;

    public function __construct(public int $sessionId, public int $revision, public array $changedIds, public string $actor)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("import-session.{$this->sessionId}")];
    }

    public function broadcastAs(): string
    {
        return 'updated';
    }

    public function broadcastWith(): array
    {
        return ['revision' => $this->revision, 'changed_ids' => $this->changedIds, 'by' => $this->actor];
    }

    public static function safely(int $sessionId, int $revision, array $changedIds, string $actor): void
    {
        try {
            self::dispatch($sessionId, $revision, $changedIds, $actor);
        } catch (\Throwable $exception) {
            report($exception);
        }
    }
}
