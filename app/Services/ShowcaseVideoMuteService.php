<?php

namespace App\Services;

use App\Models\Upload;

/**
 * @deprecated Используйте ShowcaseMediaOptimizeService::optimizeUpload()
 * Оставлено для обратной совместимости вызовов muteUpload().
 */
class ShowcaseVideoMuteService
{
    public function __construct(private ShowcaseMediaOptimizeService $optimizer) {}

    /**
     * @return bool true если файл изменён или уже без аудио / успешно оптимизирован
     */
    public function muteUpload(Upload $upload): bool
    {
        return $this->optimizer->muteUpload($upload);
    }
}
