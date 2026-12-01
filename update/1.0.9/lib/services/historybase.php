<?php
namespace Awz\Allxls\Services;

/**
 * Сервис журнала изменений (снимок/откат) для конкретного типа приёмника
 * (DEST_TYPE). Регистрируется в .settings.php как 'awz.allxls.<dest_type>history'
 * (штатная реализация для инфоблоков — Awz\Allxls\Services\Historyiblock),
 * подмена/расширение — событие D7 onAwzAllxlsResolveHistoryService.
 *
 * Общая оркестрация (запись записи журнала, откат, очистка) — в фасаде
 * Awz\Allxls\Services\History.
 */
interface HistoryBase
{
    /**
     * Снимок элемента для журнала (до изменения или после записи).
     *
     * @param string $entityId ID сущности (инфоблока)
     * @param int $elementId ID элемента
     * @param array|null $onlyNewKeys ключи загрузки импорта (null — полный снимок)
     * @return array|null
     */
    public function capture(string $entityId, int $elementId, ?array $onlyNewKeys = null): ?array;

    /**
     * Копии удаляемых/заменяемых файлов для записи журнала.
     *
     * @param string $action HistoryTable::ACTION_*
     * @param array $oldValues старые значения (снимок)
     * @param array $newValues новые значения
     * @return array карта [поле#ID => относительный путь]
     */
    public function backupFiles(string $action, array $oldValues, array $newValues): array;

    /**
     * Существует ли элемент сущности.
     */
    public function elementExists(string $entityId, int $elementId): bool;

    /**
     * Удалить элемент сущности (откат добавления).
     */
    public function deleteElement(string $entityId, int $elementId): bool;

    /**
     * Восстановить удаленный элемент из снимка.
     * @return int ID нового элемента (0 — ошибка)
     */
    public function restoreElement(string $entityId, array $oldValues, array $filesMap): int;

    /**
     * Откат обновления: применить OLD_VALUES к существующему элементу.
     */
    public function restoreUpdate(string $entityId, int $elementId, array $oldValues, array $filesMap): bool;
}
