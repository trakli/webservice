<?php

namespace App\Support;

use Illuminate\Process\Factory;

class LongRunningProcesses extends Factory
{
    public const TIMEOUT = 240;

    public function newPendingProcess()
    {
        return parent::newPendingProcess()->timeout(self::TIMEOUT);
    }
}
