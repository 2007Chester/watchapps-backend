<?php

namespace Tests\Feature;

use App\Jobs\NotifyNewWatchfaceJob;
use App\Models\User;
use App\Models\Watchface;
use App\Services\NotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class NotifyNewWatchfaceJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_job_is_queued_on_watchapps(): void
    {
        Queue::fake();

        NotifyNewWatchfaceJob::dispatch(42);

        Queue::assertPushedOn('watchapps', NotifyNewWatchfaceJob::class);
    }

    public function test_job_calls_notification_service_for_published_watchface(): void
    {
        $developer = User::factory()->create();
        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Queued Face',
            'slug' => 'queued-face-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'status' => 'published',
            'first_published_at' => now(),
        ]);

        $mock = Mockery::mock(NotificationService::class);
        $mock->shouldReceive('notifyNewWatchface')
            ->once()
            ->with(Mockery::on(fn ($wf) => (int) $wf->id === (int) $watchface->id));

        (new NotifyNewWatchfaceJob($watchface->id))->handle($mock);
    }
}
