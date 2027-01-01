<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserRole;
use App\Models\Watchface;
use App\Models\WatchfaceDownload;
use App\Models\WatchfaceRating;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RatingCommentRequirementTest extends TestCase
{
    use RefreshDatabase;

    private function createEligibleReviewer(): array
    {
        $developer = User::factory()->create();
        UserRole::create(['user_id' => $developer->id, 'role' => 'developer']);

        $reviewer = User::factory()->create();

        $watchface = Watchface::create([
            'developer_id' => $developer->id,
            'title' => 'Rating Comment Face',
            'slug' => 'rating-comment-face-'.uniqid(),
            'price' => 0,
            'is_free' => true,
            'type' => 'watchface',
            'status' => 'published',
        ]);

        WatchfaceDownload::create([
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
        ]);

        return compact('developer', 'reviewer', 'watchface');
    }

    public function test_rating_below_five_requires_comment_of_at_least_five_chars(): void
    {
        ['reviewer' => $reviewer, 'watchface' => $watchface] = $this->createEligibleReviewer();
        Sanctum::actingAs($reviewer);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 4,
            'comment' => null,
        ])->assertStatus(422)
            ->assertJsonPath('errors.comment.0', 'Для оценки ниже 5 звёзд укажите комментарий не меньше 5 символов.');

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 3,
            'comment' => 'abcd',
        ])->assertStatus(422);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 2,
            'comment' => '  hi  ',
        ])->assertStatus(422);

        $this->assertDatabaseCount('watchface_ratings', 0);
    }

    public function test_rating_below_five_accepted_with_comment_of_five_chars(): void
    {
        ['reviewer' => $reviewer, 'watchface' => $watchface] = $this->createEligibleReviewer();
        Sanctum::actingAs($reviewer);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 4,
            'comment' => 'норм!',
        ])->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('watchface_ratings', [
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
            'rating' => 4,
            'comment' => 'норм!',
        ]);
    }

    public function test_five_star_rating_allows_empty_comment(): void
    {
        ['reviewer' => $reviewer, 'watchface' => $watchface] = $this->createEligibleReviewer();
        Sanctum::actingAs($reviewer);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 5,
            'comment' => null,
        ])->assertCreated()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('watchface_ratings', [
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
            'rating' => 5,
            'comment' => null,
        ]);
    }

    public function test_updating_to_below_five_also_requires_comment(): void
    {
        ['reviewer' => $reviewer, 'watchface' => $watchface] = $this->createEligibleReviewer();
        Sanctum::actingAs($reviewer);

        WatchfaceRating::create([
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
            'rating' => 5,
            'comment' => null,
        ]);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 3,
            'comment' => '',
        ])->assertStatus(422);

        $this->postJson("/api/watchface/{$watchface->id}/ratings", [
            'rating' => 3,
            'comment' => 'стало хуже',
        ])->assertOk()
            ->assertJsonPath('message', 'Отзыв обновлен');

        $this->assertDatabaseHas('watchface_ratings', [
            'watchface_id' => $watchface->id,
            'user_id' => $reviewer->id,
            'rating' => 3,
            'comment' => 'стало хуже',
        ]);
    }
}
