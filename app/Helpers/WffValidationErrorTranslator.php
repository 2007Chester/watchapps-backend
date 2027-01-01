<?php

namespace App\Helpers;

class WffValidationErrorTranslator
{
    private const TRANSLATIONS = [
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

    public static function translate(array $errors): array
    {
        $translated = [];
        foreach ($errors as $error) {
            if (is_string($error)) {
                if (isset(self::TRANSLATIONS[$error])) {
                    $translated[] = self::TRANSLATIONS[$error];
                } elseif (str_starts_with($error, 'repackage_')) {
                    $translated[] = 'Ошибка repackaging: '.$error;
                } elseif (str_starts_with($error, 'validator_')) {
                    $translated[] = 'Ошибка валидации: '.$error;
                } elseif (str_contains($error, 'package name must start with')) {
                    $translated[] = 'Имя пакета циферблата должно начинаться с имени пакета клиентского приложения, за которым следует "watchfacepush", и заканчиваться уникальным идентификатором. Для установки через Push API требуется repackaging — проверьте WFF_REPACKAGE_ENABLED и настройки в .env.';
                } elseif (str_contains($error, 'The package name')) {
                    $translated[] = 'Неверное имя пакета. Для Push API требуется repackaging — проверьте настройки WFF_REPACKAGE_* в .env.';
                } else {
                    $translated[] = $error;
                }
            } else {
                $translated[] = $error;
            }
        }

        return $translated;
    }
}
