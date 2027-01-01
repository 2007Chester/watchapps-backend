<?php

namespace App\Support;

use App\Models\WatchfaceRatingComplaint;

class ReviewComplaintNotice
{
    public const REVIEWS_URL = 'https://dev.watchapps.ru/dev/reviews';

    public static function adminText(WatchfaceRatingComplaint $complaint): string
    {
        $complaint->loadMissing(['watchface:id,title,slug', 'developer:id,name,email,brand_name']);

        $developer = $complaint->developer;
        $author = $developer?->brand_name
            ?: ($developer?->email ?: ($developer?->name ?: ('разработчик #'.$complaint->developer_id)));
        $watchfaceTitle = $complaint->watchface?->title ?: ('#'.$complaint->watchface_id);
        $reviewAuthor = trim((string) $complaint->review_user_name) ?: 'пользователь';
        $reviewText = self::clip($complaint->review_comment, 'без текста');
        $reason = self::clip($complaint->reason, 'не указана');

        $lines = [
            'Жалоба на отзыв #'.$complaint->id,
            'Циферблат: '.$watchfaceTitle,
            'Разработчик: '.$author,
            'Оценка: '.(int) $complaint->review_rating.'★',
            'Автор отзыва: '.$reviewAuthor,
            'Отзыв: '.$reviewText,
            'Причина: '.$reason,
        ];

        $slug = $complaint->watchface?->slug;
        if ($slug) {
            $lines[] = 'Страница: https://watchapps.ru/watchface/'.$slug;
        }

        return implode("\n", $lines);
    }

    /**
     * @return array{title: string, body: string, text: string}
     */
    public static function developerResult(WatchfaceRatingComplaint $complaint): array
    {
        $complaint->loadMissing(['watchface:id,title,slug']);
        $titleName = $complaint->watchface?->title ?: 'циферблат';
        $comment = trim((string) $complaint->admin_comment);
        $approved = $complaint->status === WatchfaceRatingComplaint::STATUS_APPROVED;

        $title = $approved ? 'Жалоба на отзыв принята' : 'Жалоба на отзыв отклонена';
        $body = $approved
            ? '«'.$titleName.'»: отзыв удалён.'
            : '«'.$titleName.'»: отзыв оставлен.';
        if ($comment !== '') {
            $body .= "\n".$comment;
        }

        return [
            'title' => $title,
            'body' => $body,
            'text' => $title."\n".$body."\n".self::REVIEWS_URL,
        ];
    }

    private static function clip(?string $value, string $empty): string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return $empty;
        }

        return mb_strlen($text) > 400 ? mb_substr($text, 0, 397).'…' : $text;
    }
}
