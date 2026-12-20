<?php

namespace Tests\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class TestTenantQueueJob implements ShouldQueue
{
    use Queueable;

    public function handle(): void
    {
        //
    }
}
