<?php

namespace App\Providers;

use App\Support\WorkloadTracker;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Event::listen([JobProcessed::class, JobFailed::class], fn ($event) => WorkloadTracker::record($event->job));
    }
}
