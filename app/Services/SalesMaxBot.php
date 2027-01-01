<?php

namespace App\Services;

/**
 * MAX-бот отчётов (sales). Отдельный класс, чтобы контейнер и тесты
 * не путали его с рассылочным ботом.
 */
class SalesMaxBot extends MaxBotService
{
    public function __construct()
    {
        parent::__construct('', 'sales');
    }
}
