<?php
namespace Awz\Allxls\Services;

use Bitrix\Highloadblock\HighloadBlockTable;
use Bitrix\Main\Loader;

use Awz\Allxls\Helper\ProfilesHelper;
use Awz\Allxls\Logger;

/**
 * Сервис-источник экспорта: записи highload-блока.
 *
 * Читает порции записей HL-блока для пошаговой выгрузки (Pexport).
 * Получается через ServiceLocator:
 *  \Bitrix\Main\DI\ServiceLocator::getInstance()->get('awz.allxls.hlblockexport')
 *
 * Наследует iblockexport ради общих механизмов (ротация выгрузок,
 * extractFieldValue, getRecordId), выборка данных — через D7 ORM
 * (HighloadBlockTable::compileEntity, как в импортном hlblock).
 */
class hlblockexport extends iblockexport
{
    /** @var array кеш DataClass HL-блоков (ID блока => класс) */
    private static array $dataClasses = [];

    /**
     * @inheritDoc
     */
    public function getFields(string $entityId): array
    {
        // список полей экспорта — UF_* поля highload-блока
        return ProfilesHelper::buildHlblockFieldGroups((int)$entityId);
    }

    /**
     * Класс DataClass сущности HL-блока (с кешем на процесс).
     *
     * @param int $hlId ID блока
     * @return string|null имя класса или null (блок не найден / модуль не установлен)
     */
    protected function getDataClass(int $hlId): ?string
    {
        if ($hlId <= 0) return null;
        if (array_key_exists($hlId, self::$dataClasses)) {
            return self::$dataClasses[$hlId];
        }
        self::$dataClasses[$hlId] = null;
        if (!Loader::includeModule('highloadblock')) {
            return null;
        }
        try {
            $hlblock = HighloadBlockTable::getById($hlId)->fetch();
            if (!$hlblock) return null;
            $entity = HighloadBlockTable::compileEntity($hlblock);
            self::$dataClasses[$hlId] = $entity->getDataClass();
        } catch (\Throwable $e) {
            Logger::error('Не удалось скомпилировать сущность highload-блока (экспорт)', [
                'hl_id' => $hlId,
                'error' => $e->getMessage(),
            ]);
            self::$dataClasses[$hlId] = null;
        }
        return self::$dataClasses[$hlId];
    }

    /**
     * @inheritDoc
     */
    public function countElements(string $entityId, array $filter = []): int
    {
        $dataClass = $this->getDataClass((int)$entityId);
        if (!$dataClass) return 0;
        try {
            $count = 0;
            $res = $dataClass::getList([
                'select' => ['ID'],
                'filter' => $this->prepareFilter((int)$entityId, $filter),
            ]);
            while ($res->fetch()) {
                $count++;
            }
            return $count;
        } catch (\Throwable $e) {
            Logger::error('hlblockexport.countElements: failed', [
                'hl_id' => (int)$entityId,
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * @inheritDoc
     */
    public function getElements(string $entityId, $lastId, int $limit, array $select, array $filter = []): array
    {
        $dataClass = $this->getDataClass((int)$entityId);
        if (!$dataClass || $limit <= 0) {
            Logger::debug('hlblockexport.getElements: skip (service or limit)', ['limit' => $limit]);
            return [];
        }
        $filter = $this->prepareFilter((int)$entityId, $filter, $lastId);
        Logger::debug('hlblockexport.getElements: start', [
            'hl_id' => (int)$entityId, 'lastId' => $lastId, 'limit' => $limit,
            'select' => $select, 'filter' => $filter,
        ]);

        // выборка только реально существующих полей (ID + UF_*)
        $fields = $this->getHlFieldNames((int)$entityId);
        $select = array_values(array_unique(array_filter(
            $select,
            fn(string $field) => $field === 'ID' || in_array($field, $fields, true)
        )));
        if (!in_array('ID', $select, true)) {
            array_unshift($select, 'ID');
        }

        $rows = [];
        try {
            $res = $dataClass::getList([
                'select' => $select,
                'filter' => $filter,
                'order' => ['ID' => 'ASC'],
                'limit' => $limit,
            ]);
            while ($row = $res->fetch()) {
                $rows[] = $this->prepareRecord((int)$entityId, $row);
            }
        } catch (\Throwable $e) {
            Logger::error('hlblockexport.getElements: getList failed', [
                'hl_id' => (int)$entityId,
                'error' => $e->getMessage(),
                'select' => $select, 'filter' => $filter,
            ]);
            throw $e;
        }
        Logger::debug('hlblockexport.getElements: done', ['rows' => count($rows)]);
        return $rows;
    }

    /**
     * Имена полей HL-блока (ID + UF_*) из метаданных b_user_field.
     *
     * @param int $hlId ID блока
     * @return string[]
     */
    protected function getHlFieldNames(int $hlId): array
    {
        $names = [];
        try {
            $rs = \CUserTypeEntity::GetList(
                [],
                ['ENTITY_ID' => 'HLBLOCK_'.$hlId]
            );
            while ($row = $rs->Fetch()) {
                $fieldName = (string)($row['FIELD_NAME'] ?? '');
                if ($fieldName !== '') $names[] = $fieldName;
            }
        } catch (\Throwable $e) {
            Logger::error('hlblockexport.getHlFieldNames: failed', [
                'hl_id' => $hlId, 'error' => $e->getMessage(),
            ]);
        }
        return $names;
    }

    /**
     * Приведение записи HL-блока к виду экспорта:
     * datetime → строка, file (ID файла) → путь, enum → ID значения,
     * множественные поля остаются массивами.
     *
     * @param int   $hlId ID блока
     * @param array $row запись выборки DataClass
     * @return array
     */
    protected function prepareRecord(int $hlId, array $row): array
    {
        // метаданные полей: USER_TYPE_ID (b_user_field) для форматирования
        $meta = [];
        try {
            $rs = \CUserTypeEntity::GetList([], ['ENTITY_ID' => 'HLBLOCK_'.$hlId]);
            while ($field = $rs->Fetch()) {
                $meta[(string)$field['FIELD_NAME']] = $field;
            }
        } catch (\Throwable $e) {
            // без метаданных значения возвращаются как есть
        }

        foreach ($row as $key => $value) {
            if ($key === 'ID' || !array_key_exists($key, $meta)) continue;
            $userType = (string)($meta[$key]['USER_TYPE_ID'] ?? '');
            if (is_array($value)) {
                $value = array_map(
                    fn($item) => $this->formatFieldValue($userType, $item),
                    $value
                );
            } else {
                $value = $this->formatFieldValue($userType, $value);
            }
            $row[$key] = $value;
        }
        return $row;
    }

    /**
     * Форматирование одиночного значения по типу UF-поля.
     */
    protected function formatFieldValue(string $userType, $value): string
    {
        if ($value === null) return '';
        if ($value instanceof \Bitrix\Main\Type\Date) {
            return (string)$value;
        }
        $value = (string)$value;
        if ($value === '') return '';
        if ($userType === 'file') {
            return (string)\CFile::GetPath((int)$value);
        }
        return $value;
    }

    /**
     * Фильтр выборки записей HL-блока: курсор >ID + JSON-фильтр профиля.
     * IBLOCK_ID/CHECK_PERMISSIONS (как у инфоблока) не применяются.
     *
     * @param int $hlId ID highload-блока
     * @param array $filter пользовательский фильтр (JSON-фильтр профиля)
     * @param string|int $lastId курсор выборки
     * @return array
     */
    protected function prepareFilter(int $hlId, array $filter, $lastId = 0): array
    {
        unset($filter['IBLOCK_ID'], $filter['CHECK_PERMISSIONS']);
        $result = $filter;
        if ((int)$lastId > 0) {
            $result['>ID'] = (int)$lastId;
        }
        return $result;
    }
}
