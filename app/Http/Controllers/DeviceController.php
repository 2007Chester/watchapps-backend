<?php

namespace App\Http\Controllers;

use App\Jobs\ValidateWffPackage;
use App\Models\UserDevice;
use App\Models\Watchface;
use App\Models\WatchfaceFile;
use App\Models\WatchfaceFileNormalization;
use App\Models\WatchfaceInstallation;
use App\Models\WatchfaceSale;
use App\Services\WffRepackagerService;
use App\Services\WffValidatorService;
use App\Support\AdminTestInstallation;
use App\Support\DeveloperSaleTelegramNotifier;
use App\Support\WatchfaceInstallAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class DeviceController extends Controller
{
    /**
     * Запрос установки: возвращает APK для устройства, если покупка есть
     * POST /api/device/install-request
     */
    public function installRequest(Request $request)
    {
        \Log::info('=== INSTALL REQUEST START ===', [
            'headers' => [
                'X-Client-Package' => $request->header('X-Client-Package'),
                'x-client-package' => $request->header('x-client-package'),
                'User-Agent' => $request->header('User-Agent'),
            ],
            'user_id' => $request->user()?->id,
        ]);

        $validated = $request->validate([
            'device_type' => 'required|string|in:wear,phone',
            'slug' => 'nullable|string',
            'watchface_id' => 'nullable|integer|exists:watchfaces,id',
            'device_sdk' => 'nullable|integer|min:1|max:100',
            'wear_os_version' => 'nullable|string|max:50',
        ]);

        if (empty($validated['slug']) && empty($validated['watchface_id'])) {
            return response()->json([
                'error' => 'slug_or_id_required',
                'message' => 'Нужно передать slug или watchface_id',
            ], 422);
        }

        // Находим циферблат по slug или id
        $watchface = null;
        if (! empty($validated['slug'])) {
            $watchface = Watchface::where('slug', $validated['slug'])->first();
        } elseif (! empty($validated['watchface_id'])) {
            $watchface = Watchface::find($validated['watchface_id']);
        }

        if (! $watchface) {
            return response()->json([
                'error' => 'not_found',
                'message' => 'Циферблат не найден',
            ], 404);
        }

        \Log::info('install-request watchface found', [
            'watchface_id' => $watchface->id,
            'slug' => $watchface->slug,
        ]);

        $user = $request->user();
        $isDeveloper = (int) $watchface->developer_id === (int) $user->id;
        $skipsPurchaseRequirement = WatchfaceInstallAccess::skipsPurchaseRequirement($user, $watchface);
        $isAdminTest = $skipsPurchaseRequirement && $user->hasAnyRole(['admin']);

        // Для платных циферблатов проверяем наличие покупки (покупка должна быть создана через /api/purchase)
        $hasPurchase = false;
        if (! $watchface->is_free) {
            if ($skipsPurchaseRequirement) {
                $hasPurchase = true;
                \Log::info('install-request: Complimentary install, skipping purchase check', [
                    'watchface_id' => $watchface->id,
                    'user_id' => $user->id,
                    'is_developer' => $isDeveloper,
                    'is_admin_test' => $isAdminTest,
                    'is_blogger' => WatchfaceInstallAccess::isBlogger($user),
                ]);
            } else {
                $hasPurchase = WatchfaceSale::active()
                    ->where('watchface_id', $watchface->id)
                    ->where('user_id', $user->id)
                    ->exists();

                if (! $hasPurchase) {
                    return response()->json([
                        'error' => 'not_purchased',
                        'message' => 'Нужно купить циферблат перед установкой',
                    ], 403);
                }
            }
        } else {
            // Для бесплатных циферблатов автоматически создаем покупку при запросе установки, если её еще нет
            if ($skipsPurchaseRequirement) {
                $hasPurchase = true;
                \Log::info('install-request: Complimentary free watchface install, skipping purchase creation', [
                    'watchface_id' => $watchface->id,
                    'user_id' => $user->id,
                    'is_developer' => $isDeveloper,
                    'is_admin_test' => $isAdminTest,
                    'is_blogger' => WatchfaceInstallAccess::isBlogger($user),
                ]);
            } else {
                $existingSale = WatchfaceSale::active()
                    ->where('watchface_id', $watchface->id)
                    ->where('user_id', $user->id)
                    ->first();

                if (! $existingSale) {
                    // ИСПРАВЛЕНИЕ: Используем цену со скидкой, если скидка активна
                    $finalPrice = $watchface->price ?? 0;
                    if ($watchface->hasActiveDiscount() && $watchface->discount_price > 0) {
                        $finalPrice = $watchface->discount_price;
                    }

                    [$developerRevenue, $platformRevenue, $feePercent] = WatchfaceSale::calculateRevenueParts((float) $finalPrice);
                    $sale = WatchfaceSale::create([
                        'watchface_id' => $watchface->id,
                        'user_id' => $user->id,
                        'developer_id' => $watchface->developer_id,
                        'price' => $finalPrice,
                        'currency' => 'RUB',
                        'developer_revenue' => $developerRevenue,
                        'platform_revenue' => $platformRevenue,
                        'platform_fee_percent' => $feePercent,
                        'order_id' => null,
                        'confirmed_at' => now(),
                        'refunded_at' => null,
                        'refund_reason' => null,
                    ]);

                    DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);

                    \Log::info("Auto-created purchase for free watchface_id={$watchface->id}, user_id={$user->id} on install request");
                    $hasPurchase = true;
                } else {
                    $hasPurchase = true;
                }
            }
        }

        // Разрешаем скачивать скрытые/черновые циферблаты только тем, у кого уже есть покупка
        if ($watchface->status !== 'published' && ! $hasPurchase) {
            return response()->json([
                'error' => 'not_published',
                'message' => 'Циферблат недоступен для установки',
            ], 403);
        }

        $clientPackageHeader = $request->header('X-Client-Package')
            ?: $request->header('x-client-package');
        $isLegacyInstaller = empty($clientPackageHeader);

        \Log::info('install-request client package header', [
            'X-Client-Package' => $request->header('X-Client-Package'),
            'x-client-package' => $request->header('x-client-package'),
            'resolved_header' => $clientPackageHeader,
            'is_legacy_installer' => $isLegacyInstaller,
        ]);

        // Инициализируем переменные заранее, чтобы они были доступны во всех блоках
        $normalization = null;
        $normalizedUpload = null;
        $validationStatus = null;
        $validationToken = null;
        $resolvedPackageType = null;

        // Ищем пакет для установки (WFF в приоритете, APK как фолбэк)
        $packageFile = $this->getPreferredPackageFile($watchface, $validated['device_sdk'] ?? null);
        // Дополнительно ищем APK для обратной совместимости старых клиентов
        $fallbackApk = $this->getCompatibleApkFile($watchface, $validated['device_sdk'] ?? null);

        // Для новых клиентов (не legacy): если есть только APK, автоматически создаем WFF из APK
        if (! $isLegacyInstaller && $packageFile?->type === 'apk') {
            $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('type', 'wff')
                ->first();

            if (! $wffFile) {
                // WFF файла нет - создаем его из APK
                \Log::info('install-request creating WFF from APK for new client', [
                    'watchface_id' => $watchface->id,
                    'watchface_slug' => $watchface->slug,
                    'apk_file_id' => $packageFile->id,
                    'client_package' => $clientPackageHeader,
                ]);

                // Получаем данные APK для создания WFF
                $apkData = [
                    'version' => $packageFile->version,
                    'version_code' => $packageFile->version_code,
                    'min_sdk' => $packageFile->min_sdk,
                    'target_sdk' => $packageFile->target_sdk,
                    'max_sdk' => $packageFile->max_sdk,
                    'wear_os_version' => $packageFile->wear_os_version,
                ];

                // Создаем WFF файл из APK
                $watchfaceService = app(\App\Services\WatchfaceService::class);
                $wffFile = $watchfaceService->ensureWffFromApk($watchface, $packageFile, $apkData);

                // Валидация должна быть при загрузке; для свежих файлов (в т.ч. конструктор) — прогоняем синхронно
                if ($wffFile) {
                    $needsValidation = empty($wffFile->validation_token)
                        || $wffFile->validation_status !== 'valid';
                    if ($needsValidation) {
                        try {
                            $watchfaceService->revalidateReplacedFile($watchface, $wffFile);
                            $wffFile->refresh();
                        } catch (\Throwable $e) {
                            \Log::error('install-request: sync revalidation of WFF-from-APK failed', [
                                'watchface_id' => $watchface->id,
                                'wff_file_id' => $wffFile->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    if (! empty($clientPackageHeader)) {
                        $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                            ->where('watchface_file_id', $wffFile->id)
                            ->where('client_package', $clientPackageHeader)
                            ->first();

                        if ($normalization && $normalization->normalizedUpload) {
                            $normalizedUpload = $normalization->normalizedUpload;
                            $validationStatus = $normalization->validation_status;
                            $validationToken = $normalization->validation_token;
                        } else {
                            $validationStatus = $wffFile->validation_status;
                            $validationToken = $wffFile->validation_token;
                        }
                    } else {
                        $validationStatus = $wffFile->validation_status;
                        $validationToken = $wffFile->validation_token;
                    }

                    \Log::info('install-request WFF file from APK after validation', [
                        'watchface_id' => $watchface->id,
                        'wff_file_id' => $wffFile->id,
                        'client_package' => $clientPackageHeader,
                        'validation_status' => $validationStatus,
                        'has_token' => ! empty($validationToken),
                        'has_normalization' => $normalization !== null,
                    ]);
                }

                // Обновляем packageFile на только что созданный WFF
                $packageFile = $wffFile;

                \Log::info('install-request WFF created and validated from APK', [
                    'watchface_id' => $watchface->id,
                    'wff_file_id' => $packageFile?->id,
                    'validation_status' => $packageFile?->validation_status,
                    'has_token' => ! empty($packageFile?->validation_token),
                    'normalization_id' => $normalization?->id,
                    'normalized_upload_id' => $normalizedUpload?->id,
                ]);
            } else {
                // WFF файл уже существует - используем его
                $packageFile = $wffFile;

                // ОПТИМИЗАЦИЯ: Загружаем normalization сразу с eager loading
                if (! empty($clientPackageHeader)) {
                    $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                        ->where('watchface_file_id', $packageFile->id)
                        ->where('client_package', $clientPackageHeader)
                        ->first();

                    if ($normalization && $normalization->normalizedUpload) {
                        $normalizedUpload = $normalization->normalizedUpload;
                        $validationStatus = $normalization->validation_status;
                        $validationToken = $normalization->validation_token;
                    } else {
                        $validationStatus = $packageFile->validation_status;
                        $validationToken = $packageFile->validation_token;
                    }
                }

                \Log::info('install-request using existing WFF file', [
                    'watchface_id' => $watchface->id,
                    'wff_file_id' => $packageFile->id,
                    'validation_status' => $validationStatus,
                    'has_token' => ! empty($validationToken),
                    'has_normalization' => $normalization !== null,
                ]);
            }

            // КРИТИЧНО: Обновляем resolvedPackageType после создания/использования WFF
            $resolvedPackageType = 'wff';

            // Считаем валидированным только при реальном токене — иначе дальше пойдёт sync-проверка
            $wffAlreadyValidated = ($validationStatus === 'valid' && ! empty($validationToken));
        } else {
            $wffAlreadyValidated = false;
        }

        // Для старых клиентов: если есть только WFF, используем APK fallback
        if ($isLegacyInstaller && $packageFile?->type === 'wff') {
            if ($fallbackApk) {
                $packageFile = $fallbackApk;
                \Log::info('install-request legacy installer fallback to APK', [
                    'watchface_id' => $watchface->id,
                    'watchface_slug' => $watchface->slug,
                    'watchface_file_id' => $packageFile->id,
                    'original_type' => 'wff',
                ]);
            } else {
                // У циферблата только WFF, нет APK fallback - это ошибка для старых клиентов
                \Log::warning('install-request legacy client requires APK but only WFF available', [
                    'watchface_id' => $watchface->id,
                    'watchface_slug' => $watchface->slug,
                    'user_id' => $request->user()?->id,
                ]);

                return response()->json([
                    'error' => 'legacy_apk_not_available',
                    'message' => 'APK файл недоступен для старых версий приложения. Пожалуйста, обновите приложение Watch Apps до последней версии для установки этого циферблата.',
                    'requires_update' => true,
                ], 422);
            }
        }

        // Устанавливаем resolvedPackageType если он еще не установлен
        if (! isset($resolvedPackageType)) {
            $resolvedPackageType = $packageFile?->type;
        }

        // Дополнительная проверка: если клиент старый, тип должен быть APK
        if ($isLegacyInstaller && $resolvedPackageType === 'wff') {
            $resolvedPackageType = 'apk';
        }

        // КРИТИЧНО: Убеждаемся, что resolvedPackageType всегда установлен
        if (empty($resolvedPackageType)) {
            if ($packageFile && $packageFile->type) {
                $resolvedPackageType = $packageFile->type;
            } else {
                // Fallback: если packageFile или его type пустые, используем 'apk' по умолчанию
                $resolvedPackageType = 'apk';
            }
            \Log::warning('install-request resolvedPackageType was empty, using fallback', [
                'watchface_id' => $watchface->id,
                'package_file_id' => $packageFile?->id,
                'package_file_type' => $packageFile?->type,
                'resolved_package_type' => $resolvedPackageType,
                'is_legacy_installer' => $isLegacyInstaller,
            ]);
        }

        // ФИНАЛЬНАЯ ПРОВЕРКА: убеждаемся, что resolvedPackageType не null перед использованием
        if (empty($resolvedPackageType)) {
            \Log::error('install-request CRITICAL: resolvedPackageType is still empty after all checks', [
                'watchface_id' => $watchface->id,
                'package_file_id' => $packageFile?->id,
                'package_file_type' => $packageFile?->type,
                'is_legacy_installer' => $isLegacyInstaller,
            ]);
            $resolvedPackageType = 'apk'; // Принудительно устанавливаем fallback
        }

        if (! $packageFile || ! $packageFile->upload) {
            return response()->json([
                'error' => 'package_not_found',
                'message' => 'Пакет циферблата для установки не найден',
            ], 404);
        }
        \Log::info('install-request selected file', [
            'watchface_id' => $watchface->id,
            'watchface_slug' => $watchface->slug,
            'watchface_file_id' => $packageFile->id,
            'file_type' => $packageFile->type,
        ]);

        $clientPackage = null;
        $primaryClientPackage = null;
        // Переменные normalization, validationStatus, validationToken уже инициализированы выше

        // Определяем client package для всех файлов (не только WFF), чтобы проверка WFF могла работать
        if (! $isLegacyInstaller) {
            $primaryClientPackage = (string) config('wff.client_package', '');
            $extraClientPackages = (array) config('wff.client_packages_extra', []);

            // Определяем client package из заголовка или используем primary
            $clientPackage = $clientPackageHeader ?: $primaryClientPackage;

            // Проверяем, что client package из заголовка поддерживается (primary или в extra)
            $isSupportedPackage = $clientPackage === $primaryClientPackage
                || in_array($clientPackage, $extraClientPackages, true);

            if (! $isSupportedPackage && ! empty($clientPackageHeader)) {
                \Log::warning('install-request unsupported client package', [
                    'header' => $clientPackageHeader,
                    'primary' => $primaryClientPackage,
                    'extra' => $extraClientPackages,
                ]);
                // Используем primary если заголовок не поддерживается
                $clientPackage = $primaryClientPackage;
            }

            if (! empty($clientPackageHeader) && $clientPackageHeader !== $primaryClientPackage && $isSupportedPackage) {
                config(['wff.client_package' => $clientPackageHeader]);
            }

            \Log::info('install-request client package', [
                'header' => $clientPackageHeader,
                'resolved' => $clientPackage,
                'is_supported' => $isSupportedPackage,
                'is_debug' => str_ends_with($clientPackage, '.debug'),
                'user_id' => $request->user()->id ?? null,
                'slug' => $validated['slug'] ?? null,
            ]);
        }

        // ИСПРАВЛЕНО: Инициализируем переменную до использования
        $expectedPackage = null;

        if ($packageFile->type === 'wff' && ! $isLegacyInstaller && ! $wffAlreadyValidated) {
            // КРИТИЧНО: При установке просто выбираем нужный файл по package name
            // Repackaging и валидация выполняются ОДИН РАЗ при загрузке файла и больше не повторяются
            // При установке используется готовый результат валидации (нормализованный файл и токен)
            if (empty($normalization) && ! empty($clientPackage)) {
                $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $clientPackage)
                    ->first();

                if ($normalization && $normalization->normalizedUpload) {
                    $normalizedUpload = $normalization->normalizedUpload;
                }
            }

            // КРИТИЧНО: Проверяем актуальность нормализации (для текущего upload_id)
            // Если нормализация устарела - файл должен быть перевалидирован при следующей загрузке
            if ($normalization && $normalization->normalized_from_upload_id !== $packageFile->upload_id) {
                \Log::warning('install-request normalization outdated, file needs to be re-uploaded', [
                    'normalization_id' => $normalization->id,
                    'normalized_from_upload_id' => $normalization->normalized_from_upload_id,
                    'current_upload_id' => $packageFile->upload_id,
                    'client_package' => $clientPackage,
                ]);
                $normalization = null;
                $normalizedUpload = null;
            }

            // ОПТИМИЗАЦИЯ: Проверяем соответствие package name только по данным из БД (без вызова aapt)
            // Если normalization валидна и имеет токен, считаем что package name правильный
            if ($normalization && $normalization->normalizedUpload && ! empty($clientPackage)) {
                $expectedPackage = $this->expectedWffPackage($packageFile, $clientPackage);

                // Проверяем только по данным из БД (быстро)
                if ($expectedPackage && ! empty($normalization->normalized_package) && $normalization->normalized_package !== $expectedPackage) {
                    \Log::warning('install-request package name mismatch detected in DB, file needs to be re-uploaded', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'expected_package' => $expectedPackage,
                        'normalized_package' => $normalization->normalized_package,
                        'normalization_id' => $normalization->id,
                    ]);
                    $normalization = null;
                    $normalizedUpload = null;
                }
            }
        }
        $isPrimaryClient = empty($clientPackage) || $clientPackage === $primaryClientPackage;
        // ИСПРАВЛЕНО: Проверяем, что expectedPackage определена перед использованием
        if ($expectedPackage !== null
            && $isPrimaryClient
            && ! empty($packageFile->normalized_package)
            && $packageFile->normalized_package !== $expectedPackage
        ) {
            $packageFile->forceFill([
                'normalized_upload_id' => null,
                'normalized_from_upload_id' => null,
                'normalized_package' => null,
                'validation_status' => 'pending',
                'validation_token' => null,
                'validation_errors' => null,
                'validation_warnings' => null,
                'validation_report' => null,
            ])->save();
        }

        // КРИТИЧНО: При установке просто проверяем наличие готовой нормализации
        // Repackaging и валидация должны быть выполнены заранее при загрузке файла
        // Если нормализация отсутствует или невалидна - файл должен быть перезагружен
        if ($normalization === null && ! empty($clientPackage)) {
            \Log::warning('install-request normalization not found for client package, file needs to be re-uploaded', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
            ]);
        } elseif ($normalization) {
            // Обновляем статус и токен из нормализации
            $validationStatus = $normalization->validation_status ?? $packageFile->validation_status;
            $validationToken = $normalization->validation_token ?? $packageFile->validation_token;

            \Log::info('install-request using existing normalization', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
                'has_normalized_upload' => $normalization->normalizedUpload !== null,
            ]);
        } else {
            // Для primary client package используем данные из основного файла
            $validationStatus = $packageFile->validation_status;
            $validationToken = $packageFile->validation_token;
        }

        // КРИТИЧНО: Если валидация отсутствует или невалидна - возвращаем ошибку
        // Файл должен быть перезагружен для выполнения repackaging и валидации
        // ИСПРАВЛЕНО: Для APK файлов (legacy installer) пропускаем проверку валидации
        // Валидация требуется только для WFF файлов
        if ($resolvedPackageType === 'wff' && (empty($validationToken) || ($validationStatus !== 'valid' && $validationStatus !== null))) {
            if ($normalization === null && ! empty($clientPackage)) {
                // Нормализация отсутствует - файл должен быть перезагружен
                return response()->json([
                    'error' => 'validation_not_ready',
                    'message' => 'WFF не прошёл валидацию для установки',
                    'validation_errors' => ['Файл циферблата не был нормализован для данного приложения. Пожалуйста, перезагрузите файл циферблата.'],
                    'suggestion' => 'Перезагрузите файл циферблата для выполнения нормализации и валидации.',
                ], 409);
            } elseif ($validationStatus === 'invalid' || $validationStatus === 'error') {
                // Валидация не прошла - возвращаем ошибки валидации
                $validationErrors = $normalization?->validation_errors ?? $packageFile->validation_errors ?? [];
                $validationWarnings = $normalization?->validation_warnings ?? $packageFile->validation_warnings ?? [];

                return response()->json([
                    'error' => 'validation_failed',
                    'message' => 'WFF не прошёл валидацию для установки',
                    'validation_errors' => is_array($validationErrors) ? $validationErrors : [],
                    'validation_warnings' => is_array($validationWarnings) ? $validationWarnings : [],
                    'suggestion' => 'Исправьте ошибки валидации и перезагрузите файл циферблата.',
                ], 409);
            }
        }

        // КРИТИЧНО: Старая логика валидации удалена - валидация выполняется только при загрузке файла
        // Если мы дошли сюда, значит валидация прошла успешно или это primary client package
        if (false) {
            \Log::info('install-request validation missing or invalid, revalidating', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
            ]);

            // КРИТИЧНО: Устанавливаем правильный client_package в конфиг перед валидацией
            // Это гарантирует, что repackaging будет выполнен с правильным client_package
            $originalClientPackage = config('wff.client_package', '');
            if (! empty($clientPackage) && $clientPackage !== $originalClientPackage) {
                config(['wff.client_package' => $clientPackage]);
            }

            $job = new ValidateWffPackage($packageFile->id, $clientPackage ?: null, $primaryClientPackage ?: null);
            $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));

            // Восстанавливаем оригинальный client_package
            if (! empty($clientPackage) && $clientPackage !== $originalClientPackage) {
                config(['wff.client_package' => $originalClientPackage]);
            }

            // Обновляем данные файла и нормализации после валидации
            $packageFile = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($packageFile->id);
            $normalization = null;
            $normalizedUpload = null;
            if (! empty($clientPackage)) {
                $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $clientPackage)
                    ->first();

                // Проверяем, что нормализация актуальна (для текущего upload_id)
                if ($normalization && $normalization->normalized_from_upload_id !== $packageFile->upload_id) {
                    \Log::warning('install-request normalization outdated, deleting', [
                        'normalization_id' => $normalization->id,
                        'normalized_from_upload_id' => $normalization->normalized_from_upload_id,
                        'current_upload_id' => $packageFile->upload_id,
                    ]);
                    $normalization->delete();
                    $normalization = null;
                }

                // Обновляем normalizedUpload из нормализации
                if ($normalization && $normalization->normalizedUpload) {
                    $normalizedUpload = $normalization->normalizedUpload;
                }
            }

            // Обновляем статус и токен из нормализации или основного файла
            $validationStatus = $normalization?->validation_status ?? $packageFile?->validation_status;
            $validationToken = $normalization?->validation_token ?? $packageFile?->validation_token;

            // КРИТИЧНО: Если токен все еще отсутствует или статус не valid, перевалидируем еще раз
            if (($validationStatus !== 'valid' || empty($validationToken)) && $normalizedUpload) {
                \Log::warning('install-request validation still missing after revalidation, forcing revalidation with normalized upload', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'normalized_upload_id' => $normalizedUpload->id,
                ]);

                // Перевалидируем с принудительным использованием нормализованного файла
                $job = new ValidateWffPackage($packageFile->id, $clientPackage ?: null, $primaryClientPackage ?: null);
                $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));

                // Обновляем нормализацию еще раз
                $packageFile = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($packageFile->id);
                if (! empty($clientPackage)) {
                    $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                        ->where('watchface_file_id', $packageFile->id)
                        ->where('client_package', $clientPackage)
                        ->first();

                    // Обновляем normalizedUpload из нормализации
                    if ($normalization && $normalization->normalizedUpload) {
                        $normalizedUpload = $normalization->normalizedUpload;
                    }
                }

                $validationStatus = $normalization?->validation_status ?? $packageFile?->validation_status;
                $validationToken = $normalization?->validation_token ?? $packageFile?->validation_token;
            }

            // КРИТИЧНО: Если есть нормализация с токеном, убеждаемся, что есть нормализованный файл
            if ($normalization && $normalization->validation_token && ! $normalization->normalizedUpload) {
                \Log::warning('install-request normalization has token but no normalized upload', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'normalization_id' => $normalization->id,
                ]);
                // Перевалидируем, чтобы создать нормализованный файл
                $job = new ValidateWffPackage($packageFile->id, $clientPackage ?: null, $primaryClientPackage ?: null);
                $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));

                // Обновляем нормализацию после перевалидации
                $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $clientPackage)
                    ->first();

                $validationStatus = $normalization?->validation_status ?? $packageFile?->validation_status;
                $validationToken = $normalization?->validation_token ?? $packageFile?->validation_token;
            }

            \Log::info('install-request after sync validation', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
                'has_normalization' => $normalization !== null,
                'validation_errors' => $normalization?->validation_errors ?? $packageFile?->validation_errors ?? [],
            ]);
        } else {
            \Log::info('install-request validation already exists and is valid', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
            ]);
        }

        // КРИТИЧНО: После синхронной валидации (или если она уже была выполнена) проверяем результат
        // Установка должна происходить только с валидационным токеном, если валидация не была произведена ранее
        // ИСПРАВЛЕНО: Для APK файлов (legacy installer) пропускаем проверку валидации
        // Для WFF файлов валидация обязательна
        $shouldCheckValidation = $resolvedPackageType === 'wff' && ! $isLegacyInstaller;
        if ($shouldCheckValidation && (! $packageFile || $validationStatus !== 'valid' || empty($validationToken))) {
            $validationErrors = $normalization?->validation_errors ?? $packageFile?->validation_errors ?? [];
            $isValidatorDisabled = in_array('validator_disabled', $validationErrors, true);
            $isValidatorNotFound = in_array('validator_jar_not_found', $validationErrors, true);
            $isClientPackageMissing = in_array('validator_client_package_missing', $validationErrors, true);
            $isRepackageError = ! empty(array_filter($validationErrors, fn ($e) => str_starts_with($e, 'repackage_')));
            $isPackageNameError = ! empty(array_filter($validationErrors, fn ($e) => str_contains($e, 'package') ||
                str_contains($e, 'watchfacepush') ||
                str_contains($e, 'Имя пакета')
            ));

            \Log::warning('install-request wff_not_validated after validation attempt', [
                'watchface_file_id' => $packageFile?->id,
                'client_package' => $clientPackage,
                'primary_client_package' => $primaryClientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
                'validation_errors' => $validationErrors,
                'is_validator_disabled' => $isValidatorDisabled,
                'is_validator_not_found' => $isValidatorNotFound,
                'is_client_package_missing' => $isClientPackageMissing,
                'is_repackage_error' => $isRepackageError,
                'is_package_name_error' => $isPackageNameError,
                'repackage_enabled' => config('wff.repackage.enabled', false),
            ]);

            // КРИТИЧНО: Разрешаем установку без токена ТОЛЬКО если:
            // 1. Валидатор не настроен (отключен или не найден)
            // 2. Repackaging отключен, но валидация не прошла из-за ошибки package name
            //    (в этом случае разрешаем установку без валидации, так как repackaging не включен)
            $repackageEnabled = (bool) config('wff.repackage.enabled', false);
            $allowWithoutValidation = $isValidatorDisabled
                || $isValidatorNotFound
                || $isClientPackageMissing
                || (! $repackageEnabled && $isPackageNameError);

            if ($allowWithoutValidation && $packageFile && $packageFile->upload) {
                \Log::info('install-request allowing WFF without validation token', [
                    'watchface_file_id' => $packageFile->id,
                    'reason' => $isValidatorDisabled ? 'validator_disabled'
                        : ($isValidatorNotFound ? 'validator_not_found'
                        : ($isClientPackageMissing ? 'client_package_missing'
                        : 'repackage_disabled_and_package_name_error')),
                    'validation_errors' => $validationErrors,
                    'repackage_enabled' => $repackageEnabled,
                ]);

                // Продолжаем установку без validation_token
                $validationToken = null;
                $validationStatus = 'skipped';
            } else {
                // Валидация должна была быть выполнена, но не прошла - возвращаем ошибку
                $translatedErrors = $this->translateValidationErrors($validationErrors);

                return response()->json([
                    'error' => 'wff_not_validated',
                    'message' => 'WFF не прошёл валидацию для установки',
                    'validation_status' => $validationStatus,
                    'validation_errors' => $translatedErrors,
                    'validation_warnings' => $normalization?->validation_warnings ?? $packageFile?->validation_warnings,
                    'client_package' => $clientPackage,
                    'normalized_package' => $normalization?->normalized_package ?? $packageFile?->normalized_package,
                    'suggestion' => $isRepackageError
                        ? 'Проблема с repackaging. Проверьте настройки WFF_REPACKAGE_* в .env или включите repackaging для правильного package name.'
                        : 'Проверьте настройки WFF_VALIDATOR_* в .env или убедитесь, что валидатор правильно настроен.',
                ], 409);
            }
        }

        // Генерируем install_id для отслеживания установки
        $installId = (string) Str::uuid();

        // Нормализуем version_code (нужен для определения обновлений на клиенте)
        $versionCode = $packageFile->version_code ?? $this->normalizeVersionCode($packageFile->version);

        // Подготовим hash и размер
        $upload = $packageFile->upload;
        $normalizedUpload = null;

        // Для WFF файлов используем нормализованный файл для текущего client package
        // КРИТИЧНО: Если clientPackage пустой (релиз версия без заголовка), используем primary client package
        $actualClientPackage = $clientPackage ?: $primaryClientPackage;

        \Log::info('install-request determining actual client package', [
            'client_package' => $clientPackage,
            'primary_client_package' => $primaryClientPackage,
            'actual_client_package' => $actualClientPackage,
            'resolved_package_type' => $resolvedPackageType,
        ]);

        if ($resolvedPackageType === 'wff' && ! empty($actualClientPackage)) {
            // Обновляем нормализацию, если она была создана после синхронной валидации
            if (! $normalization || $normalization->normalized_from_upload_id !== $packageFile->upload_id || $normalization->client_package !== $actualClientPackage) {
                \Log::info('install-request searching for normalization', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'package_file_upload_id' => $packageFile->upload_id,
                    'current_normalization_id' => $normalization?->id,
                    'current_normalization_upload_id' => $normalization?->normalized_from_upload_id,
                    'current_normalization_client_package' => $normalization?->client_package,
                ]);

                $normalization = WatchfaceFileNormalization::where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $actualClientPackage)
                    ->with('normalizedUpload')
                    ->first();

                \Log::info('install-request normalization search result', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'has_normalization' => $normalization !== null,
                    'normalization_id' => $normalization?->id,
                    'normalized_upload_id' => $normalization?->normalized_upload_id,
                    'normalization_validation_status' => $normalization?->validation_status,
                    'normalization_has_token' => ! empty($normalization?->validation_token),
                ]);
            }

            // КРИТИЧНО: Используем normalizedUpload ТОЛЬКО из нормализации
            // НЕ используем fallback на $packageFile->normalizedUpload, так как это может привести к несоответствию токена и файла
            if ($normalization && $normalization->normalizedUpload) {
                $normalizedUpload = $normalization->normalizedUpload;
                // Обновляем токен из нормализации
                $validationStatus = $normalization->validation_status;
                $validationToken = $normalization->validation_token;

                \Log::info('install-request found normalization for client package', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'normalized_upload_id' => $normalizedUpload->id,
                    'normalized_upload_filename' => $normalizedUpload->filename,
                    'validation_status' => $validationStatus,
                    'has_token' => ! empty($validationToken),
                    'token_length' => $validationToken ? strlen($validationToken) : 0,
                    'normalization_id' => $normalization->id,
                ]);
            } else {
                // НЕ используем fallback - если нет нормализации с normalizedUpload, значит файл не был нормализован для этого client_package
                \Log::warning('install-request no normalized upload found in normalization', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'has_normalization' => $normalization !== null,
                    'normalization_has_upload' => $normalization && $normalization->normalizedUpload !== null,
                    'has_package_normalized_upload' => $packageFile->normalizedUpload !== null,
                ]);
                // НЕ устанавливаем $normalizedUpload из $packageFile->normalizedUpload - это может привести к несоответствию токена

                // КРИТИЧНО: Нельзя отдавать primary-нормализованный файл клиенту с другим package (например debug).
                // Package name в WFF должен начинаться с package приложения: com.watchapps.app.watchfacepush.* или com.watchapps.app.debug.watchfacepush.*
                // Иначе при установке возникнет ошибка "The package name must start with..."
                if ($actualClientPackage !== $primaryClientPackage) {
                    \Log::warning('install-request WFF not normalized for client package, dispatching validation and returning 409', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $actualClientPackage,
                        'primary_client_package' => $primaryClientPackage,
                    ]);
                    // Запускаем нормализацию в фоне — пользователь может повторить попытку через 1–2 минуты
                    ValidateWffPackage::dispatch($packageFile->id, $actualClientPackage, $primaryClientPackage ?: null);

                    return response()->json([
                        'error' => 'validation_not_ready',
                        'message' => 'Файл циферблата не был нормализован для вашей версии приложения. Запущена нормализация — попробуйте установить через 1–2 минуты.',
                        'validation_errors' => ['Имя пакета циферблата должно соответствовать приложению.'],
                        'suggestion' => 'Повторите попытку установки через 1–2 минуты. Если ошибка сохранится, обратитесь к разработчику циферблата.',
                    ], 409);
                }
            }
        }

        // ОПТИМИЗАЦИЯ: НЕ перевалидируем файл при установке - если файл валиден и токен есть, используем его
        // Перевалидация должна выполняться только при загрузке файла разработчиком
        // Проверяем только что файл существует и normalization актуальна
        if ($resolvedPackageType === 'wff' && $normalizedUpload && $normalization) {
            // Проверяем только что normalization актуальна (без вычисления hash и перевалидации)
            if (empty($validationToken) ||
                $normalization->normalized_upload_id !== $normalizedUpload->id ||
                $normalization->normalized_from_upload_id !== $packageFile->upload_id) {

                \Log::warning('install-request normalization outdated or missing token, file needs to be re-uploaded', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'normalized_upload_id' => $normalizedUpload->id,
                    'has_token' => ! empty($validationToken),
                    'normalization_upload_id' => $normalization->normalized_upload_id,
                    'normalization_from_upload_id' => $normalization->normalized_from_upload_id,
                    'package_file_upload_id' => $packageFile->upload_id,
                ]);

                // Если normalization не актуальна, сбрасываем её
                $normalization = null;
                $normalizedUpload = null;
                $validationStatus = null;
                $validationToken = null;
            }
        }

        // Берём URL из аксессора; если он пустой, считаем что файла нет
        $downloadUrl = $packageFile->url ?: $fallbackApk?->url;
        if (empty($downloadUrl)) {
            return response()->json([
                'error' => 'package_not_found',
                'message' => 'Ссылка на пакет недоступна',
            ], 404);
        }

        if ($resolvedPackageType === 'wff' && $normalizedUpload) {
            $upload = $normalizedUpload;

            // КРИТИЧНО: Обновляем токен из нормализации для текущего client_package
            // Токен должен соответствовать нормализованному файлу для этого client_package
            if ($normalization && $normalization->normalized_upload_id === $normalizedUpload->id) {
                $validationStatus = $normalization->validation_status;
                $validationToken = $normalization->validation_token;
            } else {
                // Ищем нормализацию, которая соответствует этому нормализованному файлу
                $matchingNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $clientPackage)
                    ->where('normalized_upload_id', $normalizedUpload->id)
                    ->first();

                if ($matchingNormalization) {
                    $normalization = $matchingNormalization;
                    $validationStatus = $normalization->validation_status;
                    $validationToken = $normalization->validation_token;
                }
            }

            \Log::info('install-request using normalized upload', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'normalized_package' => $normalization?->normalized_package,
                'normalized_upload_id' => $normalizedUpload->id,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
            ]);
        } elseif ($resolvedPackageType === 'wff' && $packageFile->normalizedUpload
            && ($actualClientPackage === $primaryClientPackage || empty($actualClientPackage))) {
            // КРИТИЧНО: Используем packageFile->normalizedUpload ТОЛЬКО для primary client package.
            // Для debug (com.watchapps.app.debug) файл с package com.watchapps.app.watchfacepush.* не подойдёт.
            $upload = $packageFile->normalizedUpload;
            $normalizedUpload = $packageFile->normalizedUpload;

            $validationStatus = $packageFile->validation_status;
            $validationToken = $packageFile->validation_token;

            \Log::info('install-request using primary normalized upload', [
                'watchface_file_id' => $packageFile->id,
                'normalized_package' => $packageFile->normalized_package,
                'client_package' => $clientPackage,
                'validation_status' => $validationStatus,
                'has_token' => ! empty($validationToken),
            ]);
        }

        // КРИТИЧНО: Для WFF без нормализованного файла нельзя отдавать оригинал — package name не совпадает с форматом watchfacepush
        if ($resolvedPackageType === 'wff' && ! empty($actualClientPackage) && $normalizedUpload === null) {
            \Log::warning('install-request WFF has no normalized file for client package, dispatching validation', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $actualClientPackage,
            ]);
            // Запускаем нормализацию в фоне — пользователь может повторить попытку через 1–2 минуты
            ValidateWffPackage::dispatch($packageFile->id, $actualClientPackage, $primaryClientPackage ?: null);

            return response()->json([
                'error' => 'validation_not_ready',
                'message' => 'Файл циферблата не прошёл нормализацию. Запущена нормализация — попробуйте установить через 1–2 минуты.',
                'validation_errors' => ['Файл не нормализован для установки через Push API.'],
                'suggestion' => 'Повторите попытку установки через 1–2 минуты. Если ошибка сохранится, попросите разработчика перезагрузить файл в консоли разработчика.',
            ], 409);
        }

        $pathCandidates = [];
        if (! empty($upload->optimized_filename)) {
            $pathCandidates[] = Storage::disk('public')->path('uploads/'.$upload->optimized_filename);
        }
        if (! empty($upload->filename)) {
            $pathCandidates[] = Storage::disk('public')->path('uploads/'.$upload->filename);
        }
        // На случай, если filename уже содержит uploads/
        if (! empty($upload->filename)) {
            $pathCandidates[] = Storage::disk('public')->path($upload->filename);
        }

        $filePath = null;
        foreach ($pathCandidates as $candidate) {
            if ($candidate && file_exists($candidate)) {
                $filePath = $candidate;
                break;
            }
        }

        if ($filePath === null) {
            return response()->json([
                'error' => 'package_not_found',
                'message' => 'Файл пакета отсутствует на сервере',
            ], 404);
        }

        // ОПТИМИЗАЦИЯ: Используем кешированный hash из БД если есть, иначе вычисляем
        $hashSha256 = null;
        if ($normalization && ! empty($normalization->file_hash_sha256)) {
            $hashSha256 = $normalization->file_hash_sha256;
        } elseif ($normalizedUpload && ! empty($normalizedUpload->hash_sha256)) {
            // Проверяем hash в upload если есть
            $hashSha256 = $normalizedUpload->hash_sha256;
        } else {
            // Вычисляем hash только если нет в БД
            $hashSha256 = hash_file('sha256', $filePath);
        }

        $sizeBytes = $upload->size ?? filesize($filePath);

        // ОПТИМИЗАЦИЯ: Если файл помечен как APK, но на самом деле это WFF (безкодовый APK),
        // проверяем есть ли уже WFF запись с тем же upload_id - используем её без синхронной валидации
        // Проверяем ТОЛЬКО если clientPackage определен (не для legacy клиентов)
        if ($resolvedPackageType === 'apk' && ! empty($clientPackage)) {
            // ОПТИМИЗАЦИЯ: Проверяем только по БД, без открытия архива
            $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
                ->where('type', 'wff')
                ->where('upload_id', $packageFile->upload_id)
                ->first();

            if ($wffFile) {
                // Файл уже имеет WFF запись - используем её
                $resolvedPackageType = 'wff';
                $packageFile = $wffFile;

                // Загружаем normalization если есть
                $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $clientPackage)
                    ->first();

                if ($normalization && $normalization->normalizedUpload) {
                    $normalizedUpload = $normalization->normalizedUpload;
                    $upload = $normalizedUpload;
                    $validationStatus = $normalization->validation_status;
                    $validationToken = $normalization->validation_token;

                    // Обновляем путь для нормализованного файла
                    $filePath = Storage::disk('public')->path('uploads/'.$normalizedUpload->filename);
                    if (! file_exists($filePath)) {
                        $filePath = Storage::disk('public')->path($normalizedUpload->filename);
                    }

                    // Используем кешированный hash из БД
                    if (! empty($normalization->file_hash_sha256)) {
                        $hashSha256 = $normalization->file_hash_sha256;
                    } else {
                        $hashSha256 = hash_file('sha256', $filePath);
                    }
                    $sizeBytes = $normalizedUpload->size ?? filesize($filePath);
                } else {
                    $validationStatus = $packageFile->validation_status;
                    $validationToken = $packageFile->validation_token;
                }

                \Log::info('install-request using WFF file for APK upload (no sync validation)', [
                    'watchface_id' => $watchface->id,
                    'wff_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'validation_status' => $validationStatus,
                    'has_token' => ! empty($validationToken),
                    'has_normalization' => $normalization !== null,
                ]);
            }
        }

        if (empty($hashSha256) || empty($sizeBytes)) {
            return response()->json([
                'error' => 'package_not_found',
                'message' => 'Не удалось получить hash или размер пакета',
            ], 404);
        }

        if ($isAdminTest) {
            $installId = AdminTestInstallation::start($user, $installId);
        } elseif (! $isDeveloper) {
            WatchfaceInstallation::create([
                'install_id' => $installId,
                'user_id' => $user?->id,
                'watchface_id' => $watchface->id,
                'watchface_file_id' => $packageFile->id,
                'status' => 'requested',
                'error' => null,
                'device_sdk' => $validated['device_sdk'] ?? null,
                'wear_os_version' => $validated['wear_os_version'] ?? null,
            ]);
        }

        // Для WFF с нормализованным файлом НЕ используем makeSignedPackageLink,
        // так как он не учитывает client package. Используем прямой URL.
        $signedPackage = null;
        if ($resolvedPackageType !== 'wff' || ! $normalizedUpload) {
            $signedPackage = app(PurchaseController::class)->makeSignedPackageLink($packageFile);
        }

        // Для WFF убеждаемся, что validation token берется из правильной нормализации
        // КРИТИЧНО: Токен должен соответствовать файлу, который мы отправляем
        if ($resolvedPackageType === 'wff') {
            // Если используется нормализованный файл для текущего client package, токен ДОЛЖЕН быть из той же нормализации
            if ($normalizedUpload && $normalization) {
                // Проверяем, что нормализация соответствует нормализованному файлу
                if ($normalization->normalized_upload_id === $normalizedUpload->id
                    && $normalization->validation_status === 'valid'
                    && $normalization->validation_token) {
                    $validationStatus = $normalization->validation_status;
                    $validationToken = $normalization->validation_token;
                    \Log::info('install-request using normalization token (matched with normalized upload)', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'normalized_package' => $normalization->normalized_package,
                        'normalized_upload_id' => $normalizedUpload->id,
                        'normalization_upload_id' => $normalization->normalized_upload_id,
                    ]);
                } else {
                    // Нормализация не соответствует нормализованному файлу - ищем правильную нормализацию
                    \Log::warning('install-request normalization upload mismatch, searching for correct normalization', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'normalized_upload_id' => $normalizedUpload->id,
                        'normalization_upload_id' => $normalization->normalized_upload_id,
                    ]);

                    // Ищем нормализацию, которая соответствует нормализованному файлу
                    $correctNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                        ->where('watchface_file_id', $packageFile->id)
                        ->where('client_package', $clientPackage)
                        ->where('normalized_upload_id', $normalizedUpload->id)
                        ->first();

                    if ($correctNormalization && $correctNormalization->validation_status === 'valid' && $correctNormalization->validation_token) {
                        $normalization = $correctNormalization;
                        $validationStatus = $normalization->validation_status;
                        $validationToken = $normalization->validation_token;
                        \Log::info('install-request found correct normalization for normalized upload', [
                            'watchface_file_id' => $packageFile->id,
                            'normalized_upload_id' => $normalizedUpload->id,
                            'normalization_id' => $normalization->id,
                        ]);
                    } else {
                        // Не нашли правильную нормализацию - это критическая ошибка
                        \Log::error('install-request CRITICAL: normalized upload exists but no matching normalization found', [
                            'watchface_file_id' => $packageFile->id,
                            'client_package' => $clientPackage,
                            'normalized_upload_id' => $normalizedUpload->id,
                        ]);
                        // Используем токен из основной нормализации или файла как fallback
                        if ($normalization && $normalization->validation_status === 'valid' && $normalization->validation_token) {
                            $validationStatus = $normalization->validation_status;
                            $validationToken = $normalization->validation_token;
                        } else {
                            $validationStatus = $packageFile->validation_status;
                            $validationToken = $packageFile->validation_token;
                        }
                    }
                }
            } elseif ($normalization && $normalization->validation_status === 'valid' && $normalization->validation_token) {
                // Есть нормализация, но нет нормализованного файла (используем оригинальный файл)
                $validationStatus = $normalization->validation_status;
                $validationToken = $normalization->validation_token;
                \Log::info('install-request using normalization token (no normalized upload)', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'normalized_package' => $normalization->normalized_package,
                ]);
            } elseif ($validationStatus === 'valid' && $validationToken) {
                // Уже установлено из предыдущей логики
                \Log::info('install-request using pre-set token', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'has_normalization' => $normalization !== null,
                ]);
            } else {
                // Fallback на основной файл (для primary client package)
                // КРИТИЧНО: Используем токен из основного файла только если client package совпадает с primary
                // Иначе токен может не соответствовать файлу
                if ($clientPackage === $primaryClientPackage && $packageFile->validation_status === 'valid' && $packageFile->validation_token) {
                    $validationStatus = $packageFile->validation_status;
                    $validationToken = $packageFile->validation_token;
                    \Log::info('install-request using primary file token (client package matches)', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'primary_package' => $primaryClientPackage,
                    ]);
                } else {
                    // Client package не совпадает с primary - не используем токен из основного файла
                    // так как он может быть для другого client package
                    $validationStatus = $packageFile->validation_status;
                    $validationToken = null;
                    \Log::warning('install-request NOT using primary file token (client package mismatch)', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'primary_package' => $primaryClientPackage,
                        'file_validation_status' => $packageFile->validation_status,
                        'has_file_token' => ! empty($packageFile->validation_token),
                    ]);
                }
            }
        } else {
            $validationStatus = null;
            $validationToken = null;
        }

        // download_url: для WFF используем сам пакет, для APK оставляем совместимость с fallback APK
        $normalizedUrl = null;
        if ($resolvedPackageType === 'wff' && $normalizedUpload) {
            $normalizedUrl = $packageFile->buildUrlForUploadPublic($normalizedUpload, $packageFile->type, false);
            \Log::info('install-request built normalized URL', [
                'watchface_file_id' => $packageFile->id,
                'normalized_upload_id' => $normalizedUpload->id,
                'normalized_upload_filename' => $normalizedUpload->filename,
                'normalized_url' => $normalizedUrl,
            ]);
        }
        $downloadUrl = $resolvedPackageType === 'wff'
            ? ($normalizedUrl ?: $packageFile->normalized_url ?: $packageFile->url)
            : ($fallbackApk?->url ?: $packageFile->url);

        \Log::info('install-request determined download URL', [
            'resolved_package_type' => $resolvedPackageType,
            'normalized_url' => $normalizedUrl,
            'package_normalized_url' => $packageFile->normalized_url,
            'package_url' => $packageFile->url,
            'download_url' => $downloadUrl,
            'has_normalized_upload' => $normalizedUpload !== null,
        ]);

        if ($resolvedPackageType === 'wff' && $normalizedUpload) {
            $signedPackage = [
                'url' => $downloadUrl,
                'token' => '',
                'expires' => 0,
            ];
        }

        // КРИТИЧНО: ПЕРЕУСТАНОВКА ТОКЕНА после определения файла для отправки
        // Убеждаемся, что токен соответствует файлу, который будет отправлен клиенту
        if ($resolvedPackageType === 'wff' && $normalizedUpload && ! empty($actualClientPackage)) {
            // Ищем нормализацию для этого файла
            $finalNormalization = WatchfaceFileNormalization::where('watchface_file_id', $packageFile->id)
                ->where('client_package', $actualClientPackage)
                ->where('normalized_upload_id', $normalizedUpload->id)
                ->first();

            $shouldRevalidate = false;
            $revalidationReason = null;

            if (! $finalNormalization || $finalNormalization->validation_status !== 'valid' || empty($finalNormalization->validation_token)) {
                $shouldRevalidate = true;
                $revalidationReason = 'normalization_invalid_or_missing';
                \Log::info('install-request normalization invalid or missing, triggering revalidation', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'has_normalization' => $finalNormalization !== null,
                    'status' => $finalNormalization?->validation_status,
                ]);
            } else {
                // Нормализация есть и валидна - проверяем целостность файла
                $filePath = Storage::disk('public')->path('uploads/'.$normalizedUpload->filename);
                if (! file_exists($filePath)) {
                    $filePath = Storage::disk('public')->path($normalizedUpload->filename);
                }

                if (file_exists($filePath)) {
                    $currentFileHash = hash_file('sha256', $filePath);
                    $currentFileSize = filesize($filePath);

                    if ($normalizedUpload->size && $currentFileSize !== $normalizedUpload->size) {
                        $shouldRevalidate = true;
                        $revalidationReason = 'file_size_mismatch';
                    } elseif (! $finalNormalization->file_hash_sha256) {
                        $shouldRevalidate = true;
                        $revalidationReason = 'missing_hash_in_db';
                    } elseif ($currentFileHash !== $finalNormalization->file_hash_sha256) {
                        $shouldRevalidate = true;
                        $revalidationReason = 'file_hash_mismatch';
                    }
                } else {
                    $shouldRevalidate = true;
                    $revalidationReason = 'file_not_found_on_disk';
                }
            }

            if ($shouldRevalidate) {
                \Log::info('install-request revalidating file', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'reason' => $revalidationReason,
                ]);

                $job = new ValidateWffPackage($packageFile->id, $actualClientPackage, $primaryClientPackage ?: null);
                $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));

                $finalNormalization = WatchfaceFileNormalization::where('watchface_file_id', $packageFile->id)
                    ->where('client_package', $actualClientPackage)
                    ->where('validation_status', 'valid')
                    ->whereNotNull('validation_token')
                    ->orderByDesc('id')
                    ->first();

                if ($finalNormalization && $finalNormalization->normalizedUpload) {
                    $normalizedUpload = $finalNormalization->normalizedUpload;
                }
            }

            if ($finalNormalization && $finalNormalization->validation_status === 'valid' && $finalNormalization->validation_token) {
                $normalization = $finalNormalization;
                $validationStatus = $normalization->validation_status;
                $validationToken = $normalization->validation_token;
                \Log::info('install-request FINAL: token matched with file to send', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'normalization_id' => $normalization->id,
                    'was_revalidated' => $shouldRevalidate,
                ]);
            } else {
                \Log::error('install-request CRITICAL: no valid normalization after revalidation', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                ]);

                return response()->json([
                    'error' => 'wff_validation_error',
                    'message' => 'Ошибка валидации файла: не удалось получить токен',
                ], 500);
            }
        } elseif ($resolvedPackageType === 'wff' && ! $normalizedUpload && $actualClientPackage === $primaryClientPackage) {
            // Если отправляем оригинальный файл для primary client package
            // Используем токен из основного файла
            if ($packageFile->validation_status === 'valid' && $packageFile->validation_token) {
                $validationStatus = $packageFile->validation_status;
                $validationToken = $packageFile->validation_token;
                \Log::info('install-request FINAL: using primary file token for original file', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                ]);
            } else {
                \Log::error('install-request CRITICAL: primary file has no valid token', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $actualClientPackage,
                    'file_validation_status' => $packageFile->validation_status,
                    'has_token' => ! empty($packageFile->validation_token),
                ]);

                return response()->json([
                    'error' => 'wff_validation_error',
                    'message' => 'Токен валидации отсутствует для файла',
                ], 500);
            }
        }

        // КРИТИЧНО: ФИНАЛЬНАЯ ПРОВЕРКА перед отправкой ответа
        // Убеждаемся, что токен соответствует файлу, который будет отправлен клиенту
        if ($resolvedPackageType === 'wff' && ! empty($validationToken)) {
            // Определяем, какой файл будет отправлен клиенту
            $uploadToSend = $normalizedUpload ?? ($packageFile->normalizedUpload ?? $packageFile->upload);

            // Определяем фактический client package для поиска нормализации
            $searchClientPackage = $actualClientPackage ?? $clientPackage ?? $primaryClientPackage;

            if ($uploadToSend && $normalizedUpload) {
                // Если отправляем нормализованный файл, токен должен быть из нормализации для этого файла
                if (! $normalization || $normalization->normalized_upload_id !== $uploadToSend->id || $normalization->client_package !== $searchClientPackage) {
                    // Ищем правильную нормализацию для этого файла
                    // Сначала ищем по client_package и normalized_upload_id
                    $correctNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                        ->where('watchface_file_id', $packageFile->id)
                        ->where('client_package', $searchClientPackage)
                        ->where('normalized_upload_id', $uploadToSend->id)
                        ->first();

                    // Если не нашли, ищем только по normalized_upload_id (на случай, если client_package не совпадает)
                    if (! $correctNormalization) {
                        $correctNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                            ->where('watchface_file_id', $packageFile->id)
                            ->where('normalized_upload_id', $uploadToSend->id)
                            ->first();
                    }

                    if ($correctNormalization && $correctNormalization->validation_status === 'valid' && $correctNormalization->validation_token) {
                        $normalization = $correctNormalization;
                        $validationStatus = $normalization->validation_status;
                        $validationToken = $normalization->validation_token;
                        $normalizedUpload = $normalization->normalizedUpload;
                        \Log::info('install-request FIXED: found correct normalization for file to send', [
                            'watchface_file_id' => $packageFile->id,
                            'client_package' => $searchClientPackage,
                            'upload_id' => $uploadToSend->id,
                            'normalization_id' => $normalization->id,
                            'normalized_upload_id' => $normalizedUpload->id,
                        ]);
                    } else {
                        \Log::error('install-request CRITICAL: validation token does not match file to send', [
                            'watchface_file_id' => $packageFile->id,
                            'client_package' => $searchClientPackage,
                            'upload_id_to_send' => $uploadToSend->id,
                            'normalization_upload_id' => $normalization?->normalized_upload_id,
                            'normalization_client_package' => $normalization?->client_package,
                            'has_normalization' => $normalization !== null,
                            'normalization_status' => $normalization?->validation_status,
                            'has_correct_normalization' => $correctNormalization !== null,
                        ]);
                        // Перевалидируем файл синхронно перед возвратом ошибки
                        try {
                            $job = new ValidateWffPackage($packageFile->id, $searchClientPackage ?: null, $primaryClientPackage ?: null);
                            $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));
                            \Log::info('install-request: revalidated file, retrying...');
                            // После перевалидации повторяем поиск нормализации
                            $correctNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                                ->where('watchface_file_id', $packageFile->id)
                                ->where('client_package', $searchClientPackage)
                                ->where('normalized_upload_id', $uploadToSend->id)
                                ->first();
                            if ($correctNormalization && $correctNormalization->validation_status === 'valid' && $correctNormalization->validation_token) {
                                $normalization = $correctNormalization;
                                $validationStatus = $normalization->validation_status;
                                $validationToken = $normalization->validation_token;
                                $normalizedUpload = $normalization->normalizedUpload;
                                \Log::info('install-request FIXED: found correct normalization after revalidation');
                            } else {
                                return response()->json([
                                    'error' => 'wff_validation_error',
                                    'message' => 'Файл валидации не соответствует файлу. Попробуйте перезагрузить файл циферблата.',
                                ], 500);
                            }
                        } catch (\Exception $e) {
                            \Log::error('install-request: revalidation failed', ['error' => $e->getMessage()]);

                            return response()->json([
                                'error' => 'wff_validation_error',
                                'message' => 'Файл валидации не соответствует файлу. Попробуйте перезагрузить файл циферблата.',
                            ], 500);
                        }
                    }
                }
            } elseif ($uploadToSend && ! $normalizedUpload && $searchClientPackage === $primaryClientPackage) {
                // Если отправляем оригинальный файл для primary client package, токен может быть из основного файла
                if ($packageFile->validation_status !== 'valid' || empty($packageFile->validation_token)) {
                    \Log::error('install-request CRITICAL: primary file validation token missing or invalid', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $searchClientPackage,
                        'file_validation_status' => $packageFile->validation_status,
                        'has_token' => ! empty($packageFile->validation_token),
                    ]);

                    return response()->json([
                        'error' => 'wff_validation_error',
                        'message' => 'Токен валидации отсутствует для оригинального файла',
                    ], 500);
                }
            }
        }

        // КРИТИЧНО: Для WFF с токеном проверяем, что токен был сгенерирован для текущего файла
        // Проверяем соответствие по normalized_upload_id, а не по хешу, так как формат токена Google может отличаться
        // ВАЖНО: Google может возвращать один и тот же токен для разных нормализованных файлов (если они очень похожи),
        // поэтому сначала ищем правильную нормализацию для текущего файла
        if ($resolvedPackageType === 'wff' && ! empty($validationToken) && $normalizedUpload && $normalization) {
            // КРИТИЧНО: temp_ токены считаются невалидными и не могут использоваться для установки
            $isTempToken = str_starts_with($validationToken, 'temp_');
            if ($isTempToken) {
                \Log::error('install-request: temp token detected, installation not allowed', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'token_preview' => substr($validationToken, 0, 20).'...',
                ]);

                return response()->json([
                    'error' => 'wff_validation_error',
                    'message' => 'Ошибка валидации: токен валидации недействителен. Файл требует повторной валидации.',
                ], 500);
            }

            // Проверяем, что токен был сгенерирован для текущего нормализованного файла
            if ($normalization->normalized_upload_id !== $normalizedUpload->id) {
                // Ищем нормализацию для текущего файла
                $correctNormalization = WatchfaceFileNormalization::with('normalizedUpload')
                    ->where('watchface_file_id', $packageFile->id)
                    ->where('normalized_upload_id', $normalizedUpload->id)
                    ->first();

                if ($correctNormalization && $correctNormalization->validation_status === 'valid' && $correctNormalization->validation_token) {
                    // Используем токен из правильной нормализации
                    $normalization = $correctNormalization;
                    $validationStatus = $normalization->validation_status;
                    $validationToken = $normalization->validation_token;
                    \Log::info('install-request FIXED: using correct normalization for normalized upload', [
                        'watchface_file_id' => $packageFile->id,
                        'normalized_upload_id' => $normalizedUpload->id,
                        'normalization_id' => $normalization->id,
                        'client_package' => $normalization->client_package,
                    ]);
                } else {
                    \Log::warning('install-request: Token from different normalization, attempting revalidation', [
                        'watchface_file_id' => $packageFile->id,
                        'client_package' => $clientPackage,
                        'token_normalized_upload_id' => $normalization->normalized_upload_id,
                        'current_normalized_upload_id' => $normalizedUpload->id,
                        'has_correct_normalization' => $correctNormalization !== null,
                    ]);

                    // Перевалидируем файл синхронно
                    $job = new ValidateWffPackage($packageFile->id, $clientPackage ?: null, $primaryClientPackage ?: null);
                    $job->handle(app(WffValidatorService::class), app(WffRepackagerService::class));

                    // Обновляем данные после перевалидации
                    $packageFile = WatchfaceFile::with(['upload', 'normalizedUpload'])->find($packageFile->id);
                    if (! empty($clientPackage)) {
                        $normalization = WatchfaceFileNormalization::with('normalizedUpload')
                            ->where('watchface_file_id', $packageFile->id)
                            ->where('client_package', $clientPackage)
                            ->first();

                        // Обновляем normalizedUpload из нормализации
                        if ($normalization && $normalization->normalizedUpload) {
                            $normalizedUpload = $normalization->normalizedUpload;
                            $upload = $normalizedUpload;
                        }
                    }

                    // Обновляем токен после перевалидации
                    $validationStatus = $normalization?->validation_status ?? $packageFile?->validation_status;
                    $validationToken = $normalization?->validation_token ?? $packageFile?->validation_token;

                    // Обновляем хеш файла после перевалидации
                    if ($normalizedUpload) {
                        $filePath = Storage::disk('public')->path('uploads/'.$normalizedUpload->filename);
                        if (file_exists($filePath)) {
                            $hashSha256 = hash_file('sha256', $filePath);
                            $sizeBytes = $normalizedUpload->size ?? filesize($filePath);
                        }
                    } elseif ($packageFile->upload) {
                        $filePath = Storage::disk('public')->path('uploads/'.$packageFile->upload->filename);
                        if (file_exists($filePath)) {
                            $hashSha256 = hash_file('sha256', $filePath);
                            $sizeBytes = $packageFile->upload->size ?? filesize($filePath);
                        }
                    }

                    // Обновляем download_url после перевалидации
                    if ($resolvedPackageType === 'wff' && $normalizedUpload) {
                        $normalizedUrl = $packageFile->buildUrlForUploadPublic($normalizedUpload, $packageFile->type, false);
                    }
                    $downloadUrl = $resolvedPackageType === 'wff'
                        ? ($normalizedUrl ?: $packageFile->normalized_url ?: $packageFile->url)
                        : ($fallbackApk?->url ?: $packageFile->url);

                    // Проверяем еще раз после перевалидации
                    // КРИТИЧНО: temp_ токены недопустимы для установки
                    $isTempTokenAfterRevalidation = $validationToken && str_starts_with($validationToken, 'temp_');
                    if ($isTempTokenAfterRevalidation) {
                        \Log::error('install-request CRITICAL: temp token after revalidation, installation not allowed', [
                            'watchface_file_id' => $packageFile->id,
                            'client_package' => $clientPackage,
                            'token_preview' => substr($validationToken, 0, 20).'...',
                        ]);

                        return response()->json([
                            'error' => 'wff_validation_error',
                            'message' => 'Ошибка валидации: токен валидации недействителен. Файл требует повторной валидации.',
                        ], 500);
                    }

                    if ($normalization && $normalization->normalized_upload_id !== $normalizedUpload->id) {
                        \Log::error('install-request CRITICAL: Token still mismatch after revalidation', [
                            'watchface_file_id' => $packageFile->id,
                            'client_package' => $clientPackage,
                            'token_normalized_upload_id' => $normalization->normalized_upload_id,
                            'current_normalized_upload_id' => $normalizedUpload->id,
                        ]);

                        return response()->json([
                            'error' => 'wff_validation_error',
                            'message' => 'Ошибка валидации: токен не соответствует файлу',
                        ], 500);
                    }
                }
            }
        }

        $responseData = [
            'success' => true,
            'watchface' => [
                'id' => $watchface->id,
                'slug' => $watchface->slug,
                'title' => $watchface->title,
            ],
            'apk' => [
                'url' => $resolvedPackageType === 'apk' ? $packageFile->url : null,
                'version' => $resolvedPackageType === 'apk' ? $packageFile->version : null,
                'version_code' => $versionCode,
                'min_sdk' => $packageFile->min_sdk,
                'target_sdk' => $packageFile->target_sdk,
                'max_sdk' => $packageFile->max_sdk,
                'download_url' => $downloadUrl,
                'hash_sha256' => $hashSha256,
                'size' => $sizeBytes,
            ],
            'wff' => $resolvedPackageType === 'wff' ? [
                'url' => $normalizedUrl ?: $packageFile->normalized_url ?: $packageFile->url,
                'version' => $packageFile->version,
                'version_code' => $versionCode,
                'min_sdk' => $packageFile->min_sdk,
                'target_sdk' => $packageFile->target_sdk,
                'max_sdk' => $packageFile->max_sdk,
                'download_url' => $downloadUrl,
                'hash_sha256' => $hashSha256,
                'size' => $sizeBytes,
                'validation_status' => $validationStatus,
                'validation_errors' => $normalization?->validation_errors ?? $packageFile->validation_errors,
                'validation_warnings' => $normalization?->validation_warnings ?? $packageFile->validation_warnings,
            ] : null,
            // Дублируем на верхнем уровне для удобства клиентов на часах
            'download_url' => $downloadUrl,
            'hash_sha256' => $hashSha256,
            'size' => $sizeBytes,
            'version_code' => $versionCode,
            'package_type' => $resolvedPackageType ?: ($packageFile->type ?: 'apk'), // Гарантируем, что package_type не null
            'package_url' => $resolvedPackageType === 'wff' ? ($normalizedUrl ?: $packageFile->normalized_url ?: $packageFile->url) : $packageFile->url,
            'wff_url' => $resolvedPackageType === 'wff' ? ($normalizedUrl ?: $packageFile->normalized_url ?: $packageFile->url) : null,
            'apk_url' => $fallbackApk?->url ?: $packageFile->url, // старые клиенты возьмут apk_url даже если это безкодовый APK (WFF)
            'signed_package' => $signedPackage,
            'validation_token' => $resolvedPackageType === 'wff' ? $validationToken : null,
            'validation_status' => $resolvedPackageType === 'wff' ? $validationStatus : null,
            'validation_errors' => $resolvedPackageType === 'wff' ? ($normalization?->validation_errors ?? $packageFile->validation_errors) : null,
            'validation_warnings' => $resolvedPackageType === 'wff' ? ($normalization?->validation_warnings ?? $packageFile->validation_warnings) : null,
            'install_id' => $installId,
        ];

        // ФИНАЛЬНАЯ ПРОВЕРКА перед отправкой: убеждаемся, что package_type не null
        if (empty($responseData['package_type'])) {
            \Log::error('install-request CRITICAL: package_type is null in response data, forcing to apk', [
                'watchface_file_id' => $packageFile->id,
                'resolved_package_type' => $resolvedPackageType,
                'response_data_keys' => array_keys($responseData),
            ]);
            $responseData['package_type'] = $resolvedPackageType ?: 'apk';
        }

        // КРИТИЧНО: Проверяем хеш файла перед отправкой ответа
        $fileHashToSend = null;
        if ($resolvedPackageType === 'wff' && $normalizedUpload) {
            $filePathToSend = Storage::disk('public')->path('uploads/'.$normalizedUpload->filename);
            if (! file_exists($filePathToSend)) {
                $filePathToSend = Storage::disk('public')->path($normalizedUpload->filename);
            }
            if (file_exists($filePathToSend)) {
                $fileHashToSend = hash_file('sha256', $filePathToSend);
            }
        }

        // Логируем токен, который отправляется клиенту (первые и последние символы)
        $tokenPreview = null;
        if (! empty($responseData['validation_token'])) {
            $token = $responseData['validation_token'];
            $tokenLength = strlen($token);
            if ($tokenLength > 10) {
                $tokenPreview = substr($token, 0, 10).'...'.substr($token, -10);
            } else {
                $tokenPreview = $token;
            }
        }

        \Log::info('=== INSTALL REQUEST FINAL STATE ===', [
            'watchface_file_id' => $packageFile->id,
            'watchface_id' => $watchface->id,
            'resolved_package_type' => $resolvedPackageType,
            'client_package' => $clientPackage,
            'primary_client_package' => $primaryClientPackage,
            'actual_client_package' => $actualClientPackage ?? 'N/A',
            'has_validation_token' => ! empty($responseData['validation_token']),
            'validation_token_length' => $responseData['validation_token'] ? strlen($responseData['validation_token']) : 0,
            'validation_token_preview' => $tokenPreview,
            'validation_status' => $validationStatus,
            'package_type' => $responseData['package_type'],
            'wff_url' => $responseData['wff_url'] ?? null,
            'package_url' => $responseData['package_url'] ?? null,
            'download_url' => $responseData['download_url'] ?? null,
            'normalized_upload_id' => $normalizedUpload?->id,
            'normalized_upload_filename' => $normalizedUpload?->filename,
            'normalized_upload_size' => $normalizedUpload?->size,
            'file_hash_sha256' => $fileHashToSend ? substr($fileHashToSend, 0, 32).'...' : null,
            'normalization_id' => $normalization?->id,
            'normalization_upload_id' => $normalization?->normalized_upload_id,
            'normalization_client_package' => $normalization?->client_package,
            'normalization_validation_status' => $normalization?->validation_status,
            'normalization_has_token' => ! empty($normalization?->validation_token),
            'normalization_token_preview' => ! empty($normalization?->validation_token) ? (strlen($normalization->validation_token) > 10 ? substr($normalization->validation_token, 0, 10).'...'.substr($normalization->validation_token, -10) : $normalization->validation_token) : null,
            'token_matches_file' => ($normalizedUpload && $normalization && $normalization->normalized_upload_id === $normalizedUpload->id) || (! $normalizedUpload && ($actualClientPackage ?? $clientPackage) === $primaryClientPackage),
            'file_to_send_upload_id' => $normalizedUpload?->id ?? $packageFile->normalizedUpload?->id ?? $packageFile->upload_id,
            'token_from_normalization' => ($normalization && ! empty($normalization->validation_token) && $responseData['validation_token'] === $normalization->validation_token),
            'response_validation_token' => $responseData['validation_token'] ?? null,
        ]);

        // КРИТИЧНО: Логируем информацию о validation token и файле для проверки соответствия
        if ($resolvedPackageType === 'wff' && $validationToken) {
            // Вычисляем hash файла, который будет скачан
            $fileHashForDownload = null;
            $filePathForDownload = null;
            if ($normalizedUpload) {
                $filePathForDownload = Storage::disk('public')->path('uploads/'.$normalizedUpload->filename);
                if (file_exists($filePathForDownload)) {
                    $fileHashForDownload = hash_file('sha256', $filePathForDownload);
                }
            } elseif ($packageFile->upload) {
                $filePathForDownload = Storage::disk('public')->path('uploads/'.$packageFile->upload->filename);
                if (file_exists($filePathForDownload)) {
                    $fileHashForDownload = hash_file('sha256', $filePathForDownload);
                }
            }

            // Вычисляем hash файла, для которого был сгенерирован токен
            $fileHashForToken = null;
            $filePathForToken = null;
            if ($normalization && $normalization->normalizedUpload) {
                $filePathForToken = Storage::disk('public')->path('uploads/'.$normalization->normalizedUpload->filename);
                if (file_exists($filePathForToken)) {
                    $fileHashForToken = hash_file('sha256', $filePathForToken);
                }
            } elseif ($packageFile->normalizedUpload) {
                $filePathForToken = Storage::disk('public')->path('uploads/'.$packageFile->normalizedUpload->filename);
                if (file_exists($filePathForToken)) {
                    $fileHashForToken = hash_file('sha256', $filePathForToken);
                }
            } elseif ($packageFile->upload) {
                $filePathForToken = Storage::disk('public')->path('uploads/'.$packageFile->upload->filename);
                if (file_exists($filePathForToken)) {
                    $fileHashForToken = hash_file('sha256', $filePathForToken);
                }
            }

            // Проверяем соответствие файлов
            $filesMatch = ($fileHashForDownload && $fileHashForToken && $fileHashForDownload === $fileHashForToken);

            \Log::info('install-request CRITICAL: validation token and file matching check', [
                'watchface_file_id' => $packageFile->id,
                'client_package' => $clientPackage,
                'normalized_upload_id' => $normalizedUpload?->id,
                'normalized_url' => $normalizedUrl,
                'download_url' => $downloadUrl,
                'signed_package_url' => $signedPackage['url'] ?? null,
                'validation_token_length' => strlen($validationToken),
                'validation_token_preview' => substr($validationToken, 0, 20).'...',
                'normalized_package' => $normalization?->normalized_package ?? $packageFile->normalized_package,
                'file_hash_for_download' => $fileHashForDownload ? substr($fileHashForDownload, 0, 16).'...' : null,
                'file_hash_for_token' => $fileHashForToken ? substr($fileHashForToken, 0, 16).'...' : null,
                'files_match' => $filesMatch,
                'file_path_for_download' => $filePathForDownload,
                'file_path_for_token' => $filePathForToken,
            ]);

            if (! $filesMatch) {
                \Log::error('install-request CRITICAL ERROR: File hash mismatch! Token was generated for different file!', [
                    'watchface_file_id' => $packageFile->id,
                    'client_package' => $clientPackage,
                    'file_hash_for_download' => $fileHashForDownload,
                    'file_hash_for_token' => $fileHashForToken,
                    'normalized_upload_id' => $normalizedUpload?->id,
                    'normalization_upload_id' => $normalization?->normalized_upload_id,
                ]);
            }
        }

        return response()->json($responseData);
    }

    private function isCodeLessWffFile(string $filePath): bool
    {
        try {
            $zip = new \ZipArchive;
            if ($zip->open($filePath) !== true) {
                return false;
            }

            $hasManifest = false;
            $packageName = null;
            $candidates = ['metadata.json', 'manifest.json', 'watchface.json'];
            foreach ($candidates as $candidate) {
                $content = $zip->getFromName($candidate);
                if ($content) {
                    $json = json_decode($content, true);
                    if (is_array($json)) {
                        $packageName = $json['id'] ?? $json['package'] ?? $packageName;
                        $hasManifest = true;
                        break;
                    }
                }
            }

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                if (! $stat || ! isset($stat['name'])) {
                    continue;
                }
                $name = strtolower($stat['name']);
                if (str_ends_with($name, 'classes.dex')) {
                    $zip->close();

                    return false;
                }
            }

            $zip->close();

            return $hasManifest && ! empty($packageName);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Принимает статусы установки приложения/циферблата с устройства.
     * Допустимые статусы: downloading, installing, installed, failed
     *
     * install_id может приходить несколько раз с промежуточными статусами;
     * финальный статус — после успешной установки через Watch Face Push API (или ошибки на устройстве).
     */
    public function installStatus(Request $request)
    {
        $validated = $request->validate([
            'install_id' => 'required|string|max:191',
            'status' => 'required|in:downloading,installing,installed,installed_not_active,failed,uninstalled',
            'watchface_id' => 'nullable|integer|exists:watchfaces,id',
            'watchface_file_id' => 'nullable|integer|exists:watchface_files,id',
            'device_sdk' => 'nullable|integer|min:1|max:100',
            'wear_os_version' => 'nullable|string|max:50',
            'error' => 'nullable|string|max:1000',
        ]);

        if (AdminTestInstallation::matches($validated['install_id'])) {
            $status = AdminTestInstallation::update(
                $request->user(),
                $validated['install_id'],
                $validated['status'],
                $validated['error'] ?? null,
            );

            return response()->json(['success' => true, 'installation' => $status]);
        }

        // Находим запись по install_id или создаем новую
        $installation = WatchfaceInstallation::firstOrNew([
            'install_id' => $validated['install_id'],
        ]);

        // Привязываем пользователя только если не задан ранее
        if (! $installation->user_id && $request->user()) {
            $installation->user_id = $request->user()->id;
        }

        // Привязываем watchface/watchface_file если переданы (не затираем существующие, если новые не пришли)
        if (isset($validated['watchface_id'])) {
            $installation->watchface_id = $validated['watchface_id'];
        }
        if (isset($validated['watchface_file_id'])) {
            $installation->watchface_file_id = $validated['watchface_file_id'];
        }

        // Обновляем статус и метаданные
        $installation->status = $validated['status'];
        $installation->error = $validated['error'] ?? null;
        $installation->device_sdk = $validated['device_sdk'] ?? null;
        $installation->wear_os_version = $validated['wear_os_version'] ?? null;

        $installation->save();

        // Если установка завершена успешно, создаем запись о покупке (если её еще нет).
        // ВАЖНО: платные циферблаты фиксируются только после подтверждённой оплаты,
        // поэтому здесь создаём покупку только для бесплатных циферблатов, чтобы
        // избежать ложных покупок при незавершённой оплате.
        if ($validated['status'] === 'installed'
            && $installation->user_id
            && $installation->watchface_id
        ) {
            $watchface = \App\Models\Watchface::find($installation->watchface_id);

            if ($watchface && $watchface->is_free) {
                $installUser = $installation->user_id
                    ? \App\Models\User::find($installation->user_id)
                    : null;
                $skipAutoSale = WatchfaceInstallAccess::skipsPurchaseRequirement($installUser, $watchface);

                if (! $skipAutoSale) {
                    // Проверяем, есть ли уже покупка
                    $existingSale = \App\Models\WatchfaceSale::active()
                        ->where('watchface_id', $watchface->id)
                        ->where('user_id', $installation->user_id)
                        ->first();

                    // Создаем покупку только если её еще нет
                    if (! $existingSale) {
                        // ИСПРАВЛЕНИЕ: Используем цену со скидкой, если скидка активна
                        $finalPrice = $watchface->price ?? 0;
                        if ($watchface->hasActiveDiscount() && $watchface->discount_price > 0) {
                            $finalPrice = $watchface->discount_price;
                        }

                        [$developerRevenue, $platformRevenue, $feePercent] = \App\Models\WatchfaceSale::calculateRevenueParts((float) $finalPrice);
                        $sale = \App\Models\WatchfaceSale::create([
                            'watchface_id' => $watchface->id,
                            'user_id' => $installation->user_id,
                            'developer_id' => $watchface->developer_id,
                            'price' => $finalPrice,
                            'currency' => 'RUB',
                            'developer_revenue' => $developerRevenue,
                            'platform_revenue' => $platformRevenue,
                            'platform_fee_percent' => $feePercent,
                            'order_id' => null,
                            'confirmed_at' => now(),
                            'refunded_at' => null,
                            'refund_reason' => null,
                        ]);

                        DeveloperSaleTelegramNotifier::dispatchIfNeeded($sale);

                        \Log::info("Created purchase record for watchface_id={$watchface->id}, user_id={$installation->user_id} after installation");
                    }
                }
            }
        }

        return response()->json([
            'success' => true,
            'installation' => $installation,
        ]);
    }

    /**
     * Получить текущий статус установки по install_id.
     * GET /api/device/install-status/{installId}
     */
    public function getInstallStatus(Request $request, string $installId)
    {
        if (empty($installId)) {
            return response()->json([
                'success' => false,
                'message' => 'install_id обязателен',
            ], 422);
        }

        if (AdminTestInstallation::matches($installId)) {
            $status = AdminTestInstallation::status($request->user(), $installId);

            return response()->json([
                'success' => true,
                'found' => $status !== null,
                'status' => $status['status'] ?? 'pending',
                'error' => $status['error'] ?? null,
                'updated_at' => $status['updated_at'] ?? null,
            ]);
        }

        $query = WatchfaceInstallation::where('install_id', $installId);
        if ($request->user()) {
            $query->where(function ($q) use ($request) {
                $q->where('user_id', $request->user()->id)
                    ->orWhereNull('user_id');
            });
        }

        $installation = $query->first();

        if (! $installation) {
            return response()->json([
                'success' => true,
                'found' => false,
                'status' => 'pending',
                'error' => null,
                'updated_at' => null,
            ]);
        }

        if (! $installation->user_id && $request->user()) {
            $installation->user_id = $request->user()->id;
            $installation->save();
        }

        return response()->json([
            'success' => true,
            'found' => true,
            'status' => $installation->status,
            'error' => $installation->error,
            'updated_at' => optional($installation->updated_at)->toISOString(),
        ]);
    }

    /**
     * Подбор пакета (WFF приоритетно, затем APK)
     */
    private function getPreferredPackageFile(Watchface $watchface, ?int $deviceSdk)
    {
        $wffFile = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'wff')
            ->with(['upload', 'normalizedUpload'])
            ->orderByDesc('id')
            ->first();

        if ($wffFile) {
            return $wffFile;
        }

        return $this->getCompatibleApkFile($watchface, $deviceSdk);
    }

    /**
     * Подбор совместимого APK (скопировано из PurchaseController)
     */
    private function getCompatibleApkFile(Watchface $watchface, ?int $deviceSdk)
    {
        $apkFiles = WatchfaceFile::where('watchface_id', $watchface->id)
            ->where('type', 'apk')
            ->with('upload')
            ->orderByDesc('version_code') // Сначала самые новые версии по versionCode
            ->orderBy('version', 'desc')
            ->orderByDesc('id')
            ->get();

        if ($apkFiles->isEmpty()) {
            return null;
        }

        // Если SDK не указан, возвращаем самую новую версию
        if ($deviceSdk === null) {
            return $apkFiles->first();
        }

        // Ищем самый подходящий APK файл:
        // 1. min_sdk <= device_sdk
        // 2. max_sdk >= device_sdk (если указан)
        // 3. Самая новая версия среди подходящих
        $compatibleApks = $apkFiles->filter(function ($apk) use ($deviceSdk) {
            $minSdk = $apk->min_sdk;
            $maxSdk = $apk->max_sdk;

            // Если min_sdk не указан, считаем совместимым
            if ($minSdk === null) {
                return true;
            }

            // Проверяем min_sdk
            if ($minSdk > $deviceSdk) {
                return false;
            }

            // Проверяем max_sdk (если указан)
            if ($maxSdk !== null && $maxSdk < $deviceSdk) {
                return false;
            }

            return true;
        });

        // Возвращаем самую новую версию среди совместимых
        return $compatibleApks->first() ?: $apkFiles->first();
    }

    /**
     * Конвертация строковой версии в числовой versionCode для совместимости
     */
    private function normalizeVersionCode(?string $version): ?int
    {
        if ($version === null) {
            return null;
        }

        if (is_numeric($version)) {
            return (int) $version;
        }

        $digits = preg_replace('/\D/', '', $version);

        return $digits !== '' ? (int) $digits : null;
    }

    /**
     * Переводит сообщения об ошибках валидации WFF на русский язык
     */
    private function translateValidationErrors(array $errors): array
    {
        $translations = [
            'validator_failed' => 'Ошибка валидации',
            'validator_disabled' => 'Валидатор отключен',
            'validator_jar_not_found' => 'Валидатор не найден',
            'validator_client_package_missing' => 'Не указан client package',
            'validator_token_missing' => 'Токен валидации отсутствует',
            'validator_no_output' => 'Валидатор не вернул результат',
            'validator_invalid_output' => 'Неверный формат ответа валидатора',
            'repackage_disabled' => 'Repackaging отключен',
            'repackage_apktool_missing' => 'Apktool не найден',
            'repackage_zipalign_missing' => 'Zipalign не найден',
            'repackage_apksigner_missing' => 'Apksigner не найден',
            'repackage_keystore_missing' => 'Keystore не найден',
            'repackage_signing_credentials_missing' => 'Отсутствуют учетные данные для подписи',
            'repackage_client_package_missing' => 'Не указан client package для repackaging',
            'repackage_workdir_failed' => 'Не удалось создать рабочую директорию',
            'repackage_decode_failed' => 'Ошибка декодирования APK',
            'repackage_manifest_missing' => 'Манифест не найден',
            'repackage_manifest_read_failed' => 'Ошибка чтения манифеста',
            'repackage_manifest_package_not_found' => 'Package name не найден в манифесте',
            'repackage_manifest_write_failed' => 'Ошибка записи манифеста',
            'repackage_build_failed' => 'Ошибка сборки APK',
            'repackage_zipalign_failed' => 'Ошибка выравнивания APK',
            'repackage_sign_failed' => 'Ошибка подписи APK',
            'repackage_copy_failed' => 'Ошибка копирования файла',
            'repackage_required_hint' => 'Для установки через Push API требуется repackaging. Проверьте WFF_REPACKAGE_* в .env или обратитесь к администратору.',
        ];

        $translated = [];
        foreach ($errors as $error) {
            if (is_string($error)) {
                // Проверяем, есть ли перевод для этого кода ошибки
                if (isset($translations[$error])) {
                    $translated[] = $translations[$error];
                } elseif (str_starts_with($error, 'repackage_')) {
                    // Для ошибок repackaging без перевода используем общее сообщение
                    $translated[] = 'Ошибка repackaging: '.$error;
                } elseif (str_starts_with($error, 'validator_')) {
                    // Для ошибок валидатора без перевода используем общее сообщение
                    $translated[] = 'Ошибка валидации: '.$error;
                } elseif (str_contains($error, 'package name must start with')) {
                    // Специальная обработка для ошибки package name
                    $translated[] = 'Имя пакета циферблата должно начинаться с имени пакета клиентского приложения, за которым следует "watchfacepush", и заканчиваться уникальным идентификатором циферблата.';
                } elseif (str_contains($error, 'The package name')) {
                    // Общая обработка для ошибок package name
                    $translated[] = 'Неверное имя пакета: '.$error;
                } else {
                    // Оставляем оригинальное сообщение, если нет перевода
                    $translated[] = $error;
                }
            } else {
                $translated[] = $error;
            }
        }

        return $translated;
    }

    private function expectedWffPackage(WatchfaceFile $file, ?string $clientPackage = null): ?string
    {
        if (! (bool) config('wff.repackage.enabled', false)) {
            return null;
        }

        $clientPackage = $clientPackage ?: (string) config('wff.client_package', '');
        if ($clientPackage === '') {
            return null;
        }

        if ((bool) config('wff.repackage.slot_mode', false)) {
            $slotSuffix = (string) config('wff.repackage.slot_suffix', 'slot');
            $safeSlot = strtolower(preg_replace('/[^a-z0-9_]+/i', '', $slotSuffix) ?? '');
            if ($safeSlot === '') {
                $safeSlot = 'slot';
            }

            return rtrim($clientPackage, '.').'.watchfacepush.'.$safeSlot;
        }

        // КРИТИЧНО: Используем ту же логику, что и в WffRepackagerService::buildPackageName
        // Это гарантирует, что ожидаемый package name совпадает с тем, что генерируется при repackaging
        $identifier = (string) $file->id;
        $safeId = strtolower(preg_replace('/[^a-z0-9]+/i', '', $identifier) ?? '');
        if ($safeId === '') {
            $safeId = (string) $identifier;
        }
        // КРИТИЧНО: Если safeId пустой или начинается с цифры, добавляем префикс 'w'
        // Это соответствует логике в WffRepackagerService::buildPackageName
        if ($safeId === '' || preg_match('/^[0-9]/', $safeId)) {
            $safeId = 'w'.$safeId;
        }

        return rtrim($clientPackage, '.').'.watchfacepush.'.$safeId;
    }

    /**
     * Регистрация устройства в БД
     * POST /api/device/register
     *
     * Принимает заголовки:
     * - X-Device-Type (wear, phone)
     * - X-Device-Model (например, "samsung SM-R920")
     * - X-Device-Os-Version (например, "16")
     * - X-Device-Sdk (например, "36")
     *
     * Требует авторизацию (Bearer token)
     */
    public function register(Request $request)
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'success' => false,
                'message' => 'Не авторизован',
            ], 401);
        }

        // Извлекаем device_type из заголовка или body
        $deviceType = $request->header('X-Device-Type')
            ?: $request->header('x-device-type')
            ?: $request->input('device_type', 'wear');

        // Регистрируем устройство
        $this->registerDevice($user->id, $request, $deviceType);

        return response()->json([
            'success' => true,
            'message' => 'Устройство зарегистрировано',
        ]);
    }

    /**
     * Регистрирует или обновляет информацию об устройстве в БД
     * Использует ту же логику, что и в AuthController и LinkCodeController
     */
    private function registerDevice(int $userId, Request $request, string $deviceType): void
    {
        try {
            // Извлекаем информацию об устройстве из заголовков
            // Laravel автоматически нормализует заголовки (X-Device-Model -> x-device-model)
            $deviceModel = $request->header('X-Device-Model')
                ?: $request->header('x-device-model');
            $deviceOsVersion = $request->header('X-Device-Os-Version')
                ?: $request->header('x-device-os-version');
            $deviceSdk = $request->header('X-Device-Sdk')
                ?: $request->header('x-device-sdk');

            // Если данные Unknown или пустые, не сохраняем устройство - нужно получить реальные данные
            // SDK обязателен для определения совместимости циферблатов
            if (empty($deviceSdk)) {
                \Log::warning('Device registration skipped: SDK is required but not provided', [
                    'user_id' => $userId,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                    'device_os_version' => $deviceOsVersion,
                ]);

                return; // Не сохраняем устройство без SDK
            }

            // Если модель или версия ОС Unknown, логируем, но все равно сохраняем (SDK есть)
            $isModelUnknown = empty($deviceModel) || strtolower($deviceModel) === 'unknown';
            $isOsVersionUnknown = empty($deviceOsVersion) || strtolower($deviceOsVersion) === 'unknown';

            if ($isModelUnknown || $isOsVersionUnknown) {
                \Log::warning('Device registration with Unknown data - will retry later', [
                    'user_id' => $userId,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                    'device_os_version' => $deviceOsVersion,
                    'device_sdk' => $deviceSdk,
                ]);
                // Продолжаем регистрацию, но с пометкой, что данные неполные
            }

            // Используем дефолтные значения только если заголовки вообще не пришли
            $deviceModel = $deviceModel ?: 'Unknown';
            $deviceOsVersion = $deviceOsVersion ?: 'Unknown';

            // Логируем для отладки
            \Log::info('Registering device via /api/device/register', [
                'user_id' => $userId,
                'device_type' => $deviceType,
                'device_model' => $deviceModel,
                'device_os_version' => $deviceOsVersion,
                'device_sdk' => $deviceSdk,
                'all_headers' => $request->headers->all(),
            ]);

            // Ищем существующее устройство по user_id и device_type
            // Если есть device_model, используем его для более точного поиска
            $query = UserDevice::where('user_id', $userId)
                ->where('device_type', $deviceType);

            if (! empty($deviceModel)) {
                $query->where('device_model', $deviceModel);
            }

            $device = $query->first();

            $now = now();

            if ($device) {
                // Обновляем существующее устройство
                // Всегда обновляем, даже если значения дефолтные (чтобы не было NULL)
                $device->device_model = $deviceModel;
                $device->device_os_version = $deviceOsVersion;
                if (! empty($deviceSdk)) {
                    $device->device_sdk = (int) $deviceSdk;
                }
                $device->last_seen_at = $now;
                $device->save();

                \Log::info('Device updated via /api/device/register', [
                    'user_id' => $userId,
                    'device_id' => $device->id,
                    'device_type' => $deviceType,
                    'device_model' => $deviceModel,
                ]);
            } else {
                // Создаем новое устройство
                try {
                    $device = UserDevice::create([
                        'user_id' => $userId,
                        'device_type' => $deviceType,
                        'device_model' => $deviceModel, // Уже не может быть null (дефолт "Unknown")
                        'device_os_version' => $deviceOsVersion, // Уже не может быть null (дефолт "Unknown")
                        'device_sdk' => $deviceSdk ? (int) $deviceSdk : null, // SDK может быть null, если не передан
                        'first_seen_at' => $now,
                        'last_seen_at' => $now,
                    ]);

                    \Log::info('Device registered via /api/device/register', [
                        'user_id' => $userId,
                        'device_id' => $device->id,
                        'device_type' => $deviceType,
                        'device_model' => $deviceModel,
                    ]);
                } catch (\Illuminate\Database\QueryException $e) {
                    // Если устройство уже существует (нарушение уникальности), пытаемся найти и обновить
                    if ($e->getCode() == 23000) { // SQLSTATE[23000]: Integrity constraint violation
                        \Log::warning('Device already exists, trying to update', [
                            'user_id' => $userId,
                            'device_type' => $deviceType,
                            'error' => $e->getMessage(),
                        ]);

                        // Пытаемся найти устройство еще раз
                        $device = UserDevice::where('user_id', $userId)
                            ->where('device_type', $deviceType)
                            ->first();

                        if ($device) {
                            // Всегда обновляем, даже если значения дефолтные
                            $device->device_model = $deviceModel;
                            $device->device_os_version = $deviceOsVersion;
                            if (! empty($deviceSdk)) {
                                $device->device_sdk = (int) $deviceSdk;
                            }
                            $device->last_seen_at = $now;
                            $device->save();

                            \Log::info('Device updated after duplicate key error', [
                                'user_id' => $userId,
                                'device_id' => $device->id,
                            ]);
                        }
                    } else {
                        throw $e; // Пробрасываем другие ошибки
                    }
                }
            }
        } catch (\Exception $e) {
            // Логируем ошибку, но не прерываем процесс
            \Log::error('Failed to register device via /api/device/register', [
                'user_id' => $userId,
                'device_type' => $deviceType,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    /**
     * GET /api/my/devices
     * Возвращает список устройств текущего авторизованного пользователя
     */
    public function myDevices(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            \Log::warning('myDevices: unauthorized request', [
                'ip' => $request->ip(),
                'has_token' => ! empty($request->bearerToken()),
            ]);

            return response()->json(['message' => 'Не авторизован'], 401);
        }

        \Log::info('myDevices: fetching devices for user', [
            'user_id' => $user->id,
            'user_email' => $user->email,
        ]);

        $query = UserDevice::where('user_id', $user->id);

        // fallback для окружений без миграции last_seen_at
        if (Schema::hasColumn('user_devices', 'last_seen_at')) {
            $query->orderByDesc('last_seen_at');
        }
        $query->orderByDesc('created_at');

        $devices = $query->get();

        \Log::info('myDevices: found devices', [
            'user_id' => $user->id,
            'devices_count' => $devices->count(),
            'device_ids' => $devices->pluck('id')->toArray(),
        ]);

        $result = $devices->map(function (UserDevice $device) {
            return [
                'id' => $device->id,
                'device_type' => $device->device_type,
                'device_model' => $device->device_model,
                'device_os_version' => $device->device_os_version,
                'device_sdk' => $device->device_sdk,
                'first_seen_at' => optional($device->first_seen_at)->toIso8601String(),
                'last_seen_at' => optional($device->last_seen_at)->toIso8601String(),
            ];
        });

        return response()->json($result);
    }

    /**
     * DELETE /api/my/devices/{id}
     * Удаляет авторизованное устройство текущего пользователя
     */
    public function removeMyDevice(Request $request, int $id)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Не авторизован'], 401);
        }

        $device = UserDevice::where('user_id', $user->id)->where('id', $id)->first();
        if (! $device) {
            return response()->json(['message' => 'Устройство не найдено'], 404);
        }

        try {
            $deviceType = $device->device_type;
            $deviceModel = $device->device_model;
            $device->delete();

            \Log::info('Device removed by user', [
                'user_id' => $user->id,
                'device_id' => $id,
                'device_type' => $deviceType,
                'device_model' => $deviceModel,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Устройство удалено',
            ]);
        } catch (\Throwable $e) {
            \Log::error('Failed to remove user device', [
                'user_id' => $user->id,
                'device_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Не удалось удалить устройство',
            ], 500);
        }
    }

    /**
     * POST /api/device/register-push-token
     * Регистрирует FCM push токен для устройства пользователя
     */
    public function registerPushToken(Request $request)
    {
        $validated = $request->validate([
            'push_token' => 'required|string|max:500',
            'device_type' => 'nullable|string|in:phone,wear',
        ]);

        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Не авторизован'], 401);
        }

        $pushToken = $validated['push_token'];
        $deviceType = $validated['device_type'] ?? 'phone';

        try {
            // Ищем устройство пользователя по типу
            $device = UserDevice::where('user_id', $user->id)
                ->where('device_type', $deviceType)
                ->first();

            if (! $device) {
                // Создаём новое устройство если не найдено
                $device = UserDevice::create([
                    'user_id' => $user->id,
                    'device_type' => $deviceType,
                    'device_model' => $request->header('X-Device-Model') ?? 'unknown',
                    'device_os_version' => $request->header('X-Device-OS-Version'),
                    'device_sdk' => $request->header('X-Device-SDK') ? (int) $request->header('X-Device-SDK') : null,
                    'push_token' => $pushToken,
                    'first_seen_at' => now(),
                    'last_seen_at' => now(),
                ]);

                \Log::info('Device created with push token', [
                    'user_id' => $user->id,
                    'device_id' => $device->id,
                    'device_type' => $deviceType,
                ]);
            } else {
                // Обновляем токен и last_seen_at
                $device->push_token = $pushToken;
                if (Schema::hasColumn('user_devices', 'last_seen_at')) {
                    $device->last_seen_at = now();
                }
                $device->save();

                \Log::info('Push token updated for device', [
                    'user_id' => $user->id,
                    'device_id' => $device->id,
                    'device_type' => $deviceType,
                ]);
            }

            return response()->json([
                'success' => true,
                'device_id' => $device->id,
            ]);
        } catch (\Exception $e) {
            \Log::error('Failed to register push token', [
                'user_id' => $user->id,
                'device_type' => $deviceType,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Не удалось зарегистрировать push токен',
            ], 500);
        }
    }
}
