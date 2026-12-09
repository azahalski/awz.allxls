<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;

/**
 * Сервис работы с инфоблоками для пошагового импорта.
 *
 * Инкапсулирует операции поиска/создания/обновления элементов инфоблока
 * и сборку фильтра отбора. Получается через ServiceLocator:
 *  \Bitrix\Main\DI\ServiceLocator::getInstance()->get('awz.allxls.IblockService')
 *
 * Регистрация: bitrix/modules/awz.allxls/.settings.php (ключ 'services').
 */
interface Base
{
    /**
     * Поиск существующего элемента инфоблока по фильтру.
     * @param array $filter фильтр
     * @param array $select список выбираемых полей
     * @return object|null _CIBElement / CIBlockElement::GetList результат или null
     */
    public function findElement(string $entityId, array $filter, array $select = ['ID']);

    /**
     * Создание нового элемента инфоблока.
     * @param array $fields поля элемента (IBLOCK_ID обязателен)
     * @return int ID нового элемента
     * @throws \RuntimeException при ошибке добавления
     */
    public function addElement(string $entityId, array $fields): int;

    /**
     * Обновление существующего элемента инфоблока.
     * @param int $id ID элемента
     * @param array $fields поля элемента
     * @return bool
     * @throws \RuntimeException при ошибке обновления
     */
    public function updateElement(string $entityId, string $id, array $fields): bool;

    /**
     * Легкое обновление даты изменения элемента (без событий/реиндексов).
     * Используется опцией SYSTEM_REPLACE_DATE для неизмененных (пропущенных
     * по хешу) элементов: ELEMENT_ID берется из хеша, без поиска по фильтру.
     * @param int $id ID элемента
     * @param string $mode способ обновления даты: 'update' — старое ядро
     *        (события), 'sql' — прямой UPDATE без событий
     * @return bool
     */
    public function touchElement(string $entityId, int $id, string $mode = 'update'): bool;

    /**
     * Батч-обновление даты изменения у списка элементов (одним запросом).
     * Используется импортом для пропусков по хешу (SYSTEM_REPLACE_DATE_MODE=sql).
     * @param array $ids список ID элементов
     * @return int количество обработанных элементов
     */
    public function touchElements(string $entityId, array $ids): int;

    /**
     * Удаление элемента (правило импорта TYPE=delete).
     * @param int $id ID элемента
     * @return bool
     */
    public function deleteElement(string $entityId, int $id): bool;

    /**
     * Сборка фильтра поиска элемента из собранного элемента и настроек листа.
     * @param array $item готовый элемент строки (алиас => значение)
     * @param array $sheetConfig настройки листа (COLUMNS с MAP_SETTINGS)
     * @param int $iblockId ID инфоблока
     * @return array фильтр для getList
     */
    public function buildFilter(string $entityId, array $item, array $sheetConfig): array;

    /**
     * Параметры поиска колонки (SEARCH_USE / SEARCH_MODE).
     * @param array $col конфиг колонки
     * @return array|null ['USE'=>bool,'MODE'=>string] или null
     */
    public function getColumnSearch(string $entityId, array $col): ?array;

    /**
     * Список дополнительных макросов для найденного элемента (для правил).
     * @param array $element массив, который вернул findElement
     * @param array $settings настройки поля сопоставления (MAP_SETTINGS колонки)
     * @return array макрос => описание
     */
    public function getFoundElementMacros(array $element, array $settings = []): array;

    /**
     * HTML блока «опции после завершения импорта» (этап 4).
     * Список опций и их разметка определяются сервисом-приемником;
     * опции применяются один раз по окончании импорта (done/finishAction).
     * @param array $settings настройки профиля
     * @return string HTML опций (пустая строка — блок не показывается)
     */
    public function getFinishOptionsHtml(array $settings): string;
}