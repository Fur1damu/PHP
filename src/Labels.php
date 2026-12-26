<?php
declare(strict_types=1);

namespace Worktime;

final class Labels
{
    public static function status(string $code): string
    {
        return match ($code) {
            'employee' => 'Сотрудник', 'manager' => 'Руководитель', 'admin' => 'Администратор',
            'active' => 'Действует', 'blocked' => 'Заблокирована', 'archived' => 'В архиве',
            'assigned' => 'Назначена', 'working' => 'В работе', 'review' => 'На рассмотрении',
            'done' => 'Выполнена', 'cancelled' => 'Отменена',
            'draft' => 'Черновик', 'returned' => 'Возвращён', 'approved' => 'Согласован',
            'missed' => 'Пропущена проверка активности', 'stop' => 'Остановлен вручную',
            'finish' => 'Работа завершена', 'block' => 'Блокировка', 'archive' => 'Архивирование',
            'transfer' => 'Перевод', 'timer' => 'Таймер', 'manual' => 'Ручной ввод', 'correction' => 'Исправление',
            'create' => 'Создание', 'edit' => 'Редактирование', 'submit' => 'Отправка', 'accept' => 'Приёмка',
            'return' => 'Возврат', 'cancel' => 'Отмена', 'reassign' => 'Переназначение', 'start' => 'Первый запуск',
            'rename' => 'Изменение имени', 'reset' => 'Сброс пароля', 'unblock' => 'Разблокировка',
            'assign' => 'Назначение в отдел', 'rehire' => 'Повторный найм', 'role' => 'Смена роли',
            'emergency' => 'Экстренная блокировка', 'bootstrap_admin' => 'Первый администратор',
            'issue_password' => 'Создание учётной записи', 'cli_admin_reset' => 'Восстановление администратора',
            'transfer_planned' => 'Планирование перевода', 'transfer_applied' => 'Перевод вступил в силу',
            'transfer_cancelled' => 'Отмена перевода', 'department_create' => 'Создание отдела',
            'department_rename' => 'Переименование отдела', 'department_manager' => 'Назначение руководителя',
            'department_archive' => 'Архивирование отдела',
            default => $code,
        };
    }
}
