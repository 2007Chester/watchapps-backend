<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserNotification;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceRating;
use App\Models\WatchfaceRatingComplaint;
use App\Services\SalesMaxBot;
use App\Services\TelegramBotService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReviewComplaintTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyReviewComplaint')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyDeveloperSalesMessage')->zeroOrMoreTimes();
            $mock->shouldReceive('deleteModerationMessage')->zeroOrMoreTimes();
        });
        $this->mock(SalesMaxBot::class, function ($mock) {
            $mock->shouldReceive('notifyReviewComplaint')->zeroOrMoreTimes();
            $mock->shouldReceive('notifyDeveloperSalesMessage')->zeroOrMoreTimes();
            $mock->shouldReceive('deleteModerationMessage')->zeroOrMoreTimes();
        });
    }

    private function createDeveloper(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'developer']);

        return $user;
    }

    private function createAdmin(): User
    {
        $user = User::factory()->create();
        UserRole::create(['user_id' => $user->id, 'role' => 'admin']);

        return $user;
    }

    private function createReviewSetup(): array
    {
        $developer = $this->createDeveloper();
        $reviewer = User::factory()->create();

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Test Watchface',
            'slug' => 'test-watchface-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'status' => 'published',
        ]);

        $rating = WatchfaceRating::create([
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
            'rating' => 2,
            'comment' => 'Плохой циферблат',
        ]);

        return compact('developer', 'reviewer', 'watchface', 'rating');
    }

    public function test_developer_can_submit_complaint(): void
    {
        ['developer' => $developer, 'rating' => $rating] = $this->createReviewSetup();

        Sanctum::actingAs($developer);
        $response = $this->postJson("/api/dev/reviews/{$rating->id}/complaint", [
            'reason' => 'Отзыв содержит оскорбления и не относится к продукту',
        ]);

        $response->assertStatus(201);
        $response->assertJsonPath('complaint.status', 'pending');

        $this->assertDatabaseHas('watchface_rating_complaints', [
            'rating_id' => $rating->id,
            'developer_id' => $developer->id,
            'status' => 'pending',
        ]);
    }

    public function test_developer_cannot_complain_on_others_review(): void
    {
        ['rating' => $rating] = $this->createReviewSetup();
        $otherDeveloper = $this->createDeveloper();

        Sanctum::actingAs($otherDeveloper);
        $response = $this->postJson("/api/dev/reviews/{$rating->id}/complaint", [
            'reason' => 'Попытка пожаловаться на чужой отзыв',
        ]);

        $response->assertStatus(403);
    }

    public function test_admin_can_approve_complaint_and_delete_review(): void
    {
        ['developer' => $developer, 'rating' => $rating] = $this->createReviewSetup();
        $admin = $this->createAdmin();

        Sanctum::actingAs($developer);
        $this->postJson("/api/dev/reviews/{$rating->id}/complaint", [
            'reason' => 'Отзыв нарушает правила платформы',
        ])->assertStatus(201);

        $complaint = WatchfaceRatingComplaint::first();

        Sanctum::actingAs($admin);
        $response = $this->postJson("/api/admin/review-complaints/{$complaint->id}/resolve", [
            'action' => 'approve',
            'admin_comment' => 'Отзыв удалён за нарушение правил',
        ]);

        $response->assertStatus(200);
        $response->assertJsonPath('complaint.status', 'approved');

        $this->assertDatabaseMissing('watchface_ratings', ['id' => $rating->id]);
        $this->assertDatabaseHas('watchface_rating_complaints', [
            'id' => $complaint->id,
            'status' => 'approved',
            'admin_comment' => 'Отзыв удалён за нарушение правил',
        ]);
    }

    public function test_admin_can_reject_complaint_and_developer_sees_response(): void
    {
        ['developer' => $developer, 'rating' => $rating] = $this->createReviewSetup();
        $admin = $this->createAdmin();

        Sanctum::actingAs($developer);
        $this->postJson("/api/dev/reviews/{$rating->id}/complaint", [
            'reason' => 'Отзыв кажется необоснованным',
        ])->assertStatus(201);

        $complaint = WatchfaceRatingComplaint::first();

        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/review-complaints/{$complaint->id}/resolve", [
            'action' => 'reject',
            'admin_comment' => 'Отзыв соответствует правилам, удаление не требуется',
        ])->assertStatus(200);

        Sanctum::actingAs($developer);
        $response = $this->getJson('/api/dev/reviews');

        $response->assertStatus(200);
        $response->assertJsonPath('reviews.0.complaint.status', 'rejected');
        $response->assertJsonPath(
            'reviews.0.complaint.admin_comment',
            'Отзыв соответствует правилам, удаление не требуется'
        );
        $this->assertDatabaseHas('watchface_ratings', ['id' => $rating->id]);
    }

    public function test_admin_can_delete_rating_directly(): void
    {
        ['rating' => $rating] = $this->createReviewSetup();
        $admin = $this->createAdmin();

        Sanctum::actingAs($admin);
        $response = $this->deleteJson("/api/admin/ratings/{$rating->id}");

        $response->assertStatus(200);
        $this->assertDatabaseMissing('watchface_ratings', ['id' => $rating->id]);
    }

    public function test_complaint_is_sent_to_admin_bots_and_result_to_developer(): void
    {
        ['developer' => $developer, 'rating' => $rating, 'watchface' => $watchface] = $this->createReviewSetup();

        $this->mock(TelegramBotService::class, function ($mock) {
            $mock->shouldReceive('notifyReviewComplaint')->once();
            $mock->shouldReceive('notifyDeveloperSalesMessage')->once();
            $mock->shouldReceive('deleteModerationMessage')->zeroOrMoreTimes();
        });
        $this->mock(SalesMaxBot::class, function ($mock) {
            $mock->shouldReceive('notifyReviewComplaint')->once();
            $mock->shouldReceive('notifyDeveloperSalesMessage')->once();
            $mock->shouldReceive('deleteModerationMessage')->zeroOrMoreTimes();
        });

        Sanctum::actingAs($developer);
        $this->postJson("/api/dev/reviews/{$rating->id}/complaint", [
            'reason' => 'Отзыв содержит оскорбления и не относится к продукту',
        ])->assertStatus(201);

        $complaint = WatchfaceRatingComplaint::first();
        $admin = $this->createAdmin();
        Sanctum::actingAs($admin);
        $this->postJson("/api/admin/review-complaints/{$complaint->id}/resolve", [
            'action' => 'approve',
            'admin_comment' => 'Отзыв удалён',
        ])->assertStatus(200);

        $notification = UserNotification::query()->where('user_id', $developer->id)->first();
        $this->assertNotNull($notification);
        $this->assertSame('review_complaint_approved', $notification->type);
        $this->assertStringContainsString($watchface->title, $notification->body);
        $this->assertSame('https://dev.watchapps.ru/dev/reviews', $notification->data['url'] ?? null);
    }

    public function test_developer_cannot_delete_review_anymore(): void
    {
        ['developer' => $developer, 'watchface' => $watchface, 'rating' => $rating] = $this->createReviewSetup();

        Sanctum::actingAs($developer);
        $response = $this->deleteJson("/api/watchface/{$watchface->id}/ratings/{$rating->id}");

        $response->assertStatus(403);
        $this->assertDatabaseHas('watchface_ratings', ['id' => $rating->id]);
    }
}
