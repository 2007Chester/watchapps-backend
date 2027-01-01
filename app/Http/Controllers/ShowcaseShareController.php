<?php

namespace App\Http\Controllers;

use App\Models\Showcase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Короткие ссылки шаринга обзоров для Open Graph (Telegram / соцсети).
 *
 * Документация Telegram: превью строится server-side по Open Graph
 * (og:title, og:description, og:image). Картинка — абсолютный HTTPS URL,
 * доступный их crawler/media-fetchers. Прямые /storage с watchapps.ru
 * Telegram часто не скачивает → og:image через wsrv.nl (без «&» в query).
 */
class ShowcaseShareController extends Controller
{
    public function show(Request $request, int $id): Response|\Illuminate\Http\RedirectResponse
    {
        $site = rtrim((string) (config('app.frontend_url') ?: config('app.url') ?: 'https://watchapps.ru'), '/');
        $canonical = $site.'/showcases/'.$id;

        if (! $this->isLinkPreviewCrawler((string) $request->userAgent())) {
            return redirect()->away($canonical, 302);
        }

        $showcase = $this->findApproved($id);
        if (! $showcase) {
            return response('Not found', 404)->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $watchfaceTitle = $this->stripForOg((string) ($showcase->watchface?->title ?: 'Циферблат'));
        $author = $this->stripForOg((string) ($showcase->user?->name ?: 'Пользователь'));
        $caption = $this->stripForOg(trim((string) ($showcase->caption ?? '')));
        // Без «ёлочек» — меньше сюрпризов у парсеров
        $title = 'Обзор "'.$watchfaceTitle.'"';
        $description = $caption !== ''
            ? $caption
            : 'Обзор циферблата "'.$watchfaceTitle.'" от '.$author.' в Watch Apps';

        // og:url всегда канонический /showcases/{id} (так шарят пользователи)
        $localJpg = $site.'/t/'.$showcase->id.'.jpg';
        $proxyJpg = $showcase->ogImageUrlForTelegram();
        // Только wsrv: Telegram media-fetchers не скачивают файлы с watchapps.ru
        $imageUrl = $proxyJpg ?: $localJpg;

        $html = $this->renderOgHtml(
            pageUrl: $canonical,
            canonicalUrl: $canonical,
            title: $title,
            description: $description,
            imageUrl: $imageUrl,
            imageUrlAlt: null,
        );

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'public, max-age=60',
        ]);
    }

    /**
     * GET /p/{id}.jpg — JPEG 1200×630 без query-string (удобно для og:image).
     */
    public function image(int $id): BinaryFileResponse|Response
    {
        $showcase = $this->findApproved($id);
        if (! $showcase) {
            return response('Not found', 404)->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $path = $showcase->ogImageLocalPath();
        if (! $path || ! is_file($path)) {
            return response('Not found', 404)->header('Content-Type', 'text/plain; charset=utf-8');
        }

        return response()->file($path, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'public, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function findApproved(int $id): ?Showcase
    {
        return Showcase::query()
            ->approved()
            ->with(['user:id,name', 'watchface:id,title', 'upload'])
            ->find($id);
    }

    private function isLinkPreviewCrawler(string $ua): bool
    {
        return (bool) preg_match(
            '/TelegramBot|facebookexternalhit|Facebot|Twitterbot|vkShare|VKBot|Slackbot|Discordbot|WhatsApp|LinkedInBot|SkypeUriPreview|Pinterest|redditbot|Applebot|OdklBot/i',
            $ua
        );
    }

    private function stripForOg(string $value): string
    {
        $value = preg_replace('/\p{Extended_Pictographic}/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{200D}\x{FE0E}\x{FE0F}\x{20E3}]/u', '', $value) ?? $value;
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;

        return trim($value);
    }

    private function escapeHtml(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function renderOgHtml(
        string $pageUrl,
        string $canonicalUrl,
        string $title,
        string $description,
        string $imageUrl,
        ?string $imageUrlAlt = null,
    ): string {
        $t = $this->escapeHtml($title);
        $d = $this->escapeHtml($description);
        // URL: экранируем только кавычки/скобки, «&» в query не должно быть
        $img = $this->escapeHtml($imageUrl);
        $url = $this->escapeHtml($pageUrl);
        $canon = $this->escapeHtml($canonicalUrl);
        $imgAltMeta = $imageUrlAlt
            ? "\n".'<meta property="og:image" content="'.$this->escapeHtml($imageUrlAlt).'">'
            : '';

        return <<<HTML
<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>{$t} | Watch Apps</title>
<meta name="description" content="{$d}">
<link rel="canonical" href="{$canon}">
<meta property="og:site_name" content="Watch Apps">
<meta property="og:type" content="website">
<meta property="og:url" content="{$url}">
<meta property="og:title" content="{$t}">
<meta property="og:description" content="{$d}">
<meta property="og:image" content="{$img}">
<meta property="og:image:secure_url" content="{$img}">
<meta property="og:image:type" content="image/jpeg">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">{$imgAltMeta}
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{$t}">
<meta name="twitter:description" content="{$d}">
<meta name="twitter:image" content="{$img}">
</head>
<body>
<img src="{$img}" alt="{$t}" width="1200" height="630">
<p><a href="{$canon}">{$t}</a></p>
</body>
</html>
HTML;
    }
}
