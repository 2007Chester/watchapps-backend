<?php

namespace App\Mcp;

use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

final class McpProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->routesAreCached()) {
            return;
        }
        Route::domain('api.watchapps.ru')->middleware('throttle:150,1,mcp')->group(function () {
            Route::post('/mcp', Server::class);
            Route::get('/.well-known/oauth-protected-resource/mcp', [OAuth::class, 'resource']);
            Route::get('/.well-known/oauth-protected-resource', [OAuth::class, 'resource']);
            Route::get('/.well-known/oauth-authorization-server', [OAuth::class, 'metadata']);
            Route::post('/oauth/register', [OAuth::class, 'register']);
            Route::post('/oauth/token', [OAuth::class, 'token']);
        });
        Route::domain('dev.watchapps.ru')->prefix('api/mcp')->middleware('throttle:30,1,mcpa')->group(function () {
            Route::get('authorize', [OAuth::class, 'authorize']);
            Route::get('access', [OAuth::class, 'page']);
            Route::post('decision', [OAuth::class, 'decision'])->middleware(['auth:sanctum', 'role:developer']);
        });
    }
}
