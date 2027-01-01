<?php

namespace App\Support;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\Watchface;

class WatchfaceInstallAccess
{
    public static function isBlogger(?User $user): bool
    {
        return $user !== null && $user->hasAnyRole(['blogger']);
    }

    private static function settingKey(User $admin): string
    {
        return 'admin_install_all:'.$admin->id;
    }

    public static function installAllEnabled(User $user): bool
    {
        return $user->hasAnyRole(['admin'])
            && AppSetting::getValue(self::settingKey($user)) === '1';
    }

    public static function setInstallAll(User $admin, bool $enabled): void
    {
        abort_unless($admin->hasAnyRole(['admin']), 403);
        AppSetting::setValue(self::settingKey($admin), $enabled ? '1' : null);
    }

    /** Доступ к пакету без оплаты и записи в «Мои покупки». */
    public static function hasComplimentaryAccess(User $user, Watchface $watchface): bool
    {
        if ($user->hasAnyRole(['admin'])) {
            return (int) $watchface->developer_id === (int) $user->id
                || self::installAllEnabled($user);
        }

        return self::isBlogger($user);
    }

    /** При установке на часы автор также может тестировать собственные сборки. */
    public static function skipsPurchaseRequirement(?User $user, Watchface $watchface): bool
    {
        return $user !== null && (
            (int) $watchface->developer_id === (int) $user->id
            || self::hasComplimentaryAccess($user, $watchface)
        );
    }
}
