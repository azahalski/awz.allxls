<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Type\Date;
use Bitrix\Highloadblock\HighloadBlockTable;

use Awz\Allxls\Logger;
use Awz\Allxls\Tables\HistoryTable;

/**
 * Сервис журнала изменений для Highload-блоков (DEST_TYPE=hlblock).
 * Снимок записи (UF_* поля) и восстановление из снимка (откат):
 *  - delete → запись создается заново из снимка (OLD_VALUES);
 *  - add    → запись удаляется;
 *  - update → OLD_VALUES возвращаются записи.
 * Разделов/свойств/каталога у HL-блока нет — все данные в UF_*.
 * Файловые UF-поля бэкапятся в папку JOURNAL_FILES_DIR.
 * Регистрация: .settings.php (ключ 'awz.allxls.hlblockhistory').
 */
class Historyhlblock implements HistoryBase
{
    /** @var array кеш скомпилированных DataClass сущностей (HL_ID => класс) */
    private static array $dataClasses = [];

    public function capture(string $entityId, int $elementId, ?array $onlyNewKeys = null): ?array
    {
        return $this->captureElement($entityId, $elementId, $onlyNewKeys);
    }

    /**
     * Снимок записи HL-блока: UF_* поля (только со значениями).
     * Значения приводятся к сериализуемому виду: datetime → строка
     * 'd.m.Y H:i:s', file → ID файла (массив для множественного поля).
     * $onlyNewKeys — ключи загрузки импорта: в снимок попадают только
     * значения полей, которые реально будут изменены.
     */
    public function captureElement(string $entityId, int $elementId, ?array $onlyNewKeys = null): ?array
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass || $elementId <= 0) {
            return null;
        }
        try {
            $row = $dataClass::getList([
                'select' => ['*'],
                'filter' => ['=ID' => $elementId],
                'limit' => 1,
            ])->fetch();
        } catch (\Throwable $e) {
            Logger::error('Журнал: не удалось прочитать запись highload-блока', [
                'entity_id' => $entityId,
                'element_id' => $elementId,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
        if (!$row) {
            return null;
        }
        $fields = $this->getHlFields($entityId);
        $snapshot = [];
        foreach ($row as $key => $value) {
            if ($key === 'ID') continue;
            if (!str_starts_with($key, 'UF_')) continue;
            $value = $this->normalizeSnapshotValue($fields[$key] ?? [], $value);
            if ($this->isEmptyValue($value)) continue;
            $snapshot[$key] = $value;
        }
        if ($onlyNewKeys !== null) {
            $wanted = [];
            foreach ($onlyNewKeys as $key) {
                if (!is_string($key) || $key === '' || !str_starts_with($key, 'UF_')) continue;
                $wanted[] = $key;
            }
            if (!$wanted) {
                return $snapshot;
            }
            $result = array_intersect_key($snapshot, array_flip($wanted));
            return $result ?: $snapshot;
        }
        return $snapshot;
    }

    /**
     * Приведение значения записи к сериализуемому виду для снимка.
     */
    private function normalizeSnapshotValue(array $meta, $value)
    {
        if ($value instanceof DateTime) {
            return $value->format('d.m.Y H:i:s');
        }
        if ($value instanceof Date) {
            return $value->format('d.m.Y');
        }
        if (is_array($value)) {
            $result = [];
            foreach ($value as $k => $v) {
                $result[$k] = $this->normalizeSnapshotValue($meta, $v);
            }
            return $result;
        }
        return $value;
    }

    private function isEmptyValue(mixed $value): bool
    {
        if ($value === null || $value === '') return true;
        if (is_array($value)) {
            foreach ($value as $v) {
                if (!$this->isEmptyValue($v)) return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Типы UF-полей, являющиеся файловыми.
     */
    private static function isFileUserType(string $userType): bool
    {
        return $userType === 'file' || $userType === 'disk_file' || $userType === 'disk_version';
    }

    public function backupFiles(string $action, array $oldValues, array $newValues): array
    {
        if ($action === HistoryTable::ACTION_DELETE && !empty($oldValues)) {
            return $this->backupElementFiles($oldValues, []);
        }
        if ($action === HistoryTable::ACTION_UPDATE) {
            return $this->backupElementFiles($oldValues, $newValues);
        }
        return [];
    }

    /**
     * Копии файловых UF-полей записи: при удалении — все файлы снимка,
     * при обновлении — только старые файлы заменяемых полей (поле есть
     * в новых значениях и отличается).
     */
    private function backupElementFiles(array $oldValues, array $newValues): array
    {
        $result = [];
        foreach ($oldValues as $field => $value) {
            if (!is_string($field) || !str_starts_with($field, 'UF_')) continue;
            if ($newValues) {
                if (!array_key_exists($field, $newValues)) continue;
                if ($this->sameFileValue($newValues[$field], $value)) continue;
            }
            foreach ((array)$value as $fileId) {
                if (!is_numeric($fileId) || (int)$fileId <= 0) continue;
                $path = History::copyBackupFile((int)$fileId);
                if ($path !== '') {
                    $result[$field . '#' . (int)$fileId] = $path;
                }
            }
        }
        return $result;
    }

    /**
     * Файловое поле не меняется: новое значение — те же ID файлов
     * (числа/массив чисел, совпадающие со старыми).
     */
    private function sameFileValue($newValue, $oldValue): bool
    {
        if (is_string($newValue) && mb_strtolower(trim($newValue)) === 'false') {
            return false;
        }
        $newIds = [];
        foreach ((array)$newValue as $v) {
            if (is_scalar($v) && is_numeric($v)) $newIds[] = (int)$v;
        }
        $oldIds = [];
        foreach ((array)$oldValue as $v) {
            if (is_scalar($v) && is_numeric($v)) $oldIds[] = (int)$v;
        }
        if (!$newIds || !$oldIds) return false;
        sort($newIds);
        sort($oldIds);
        return $newIds === $oldIds;
    }

    public function elementExists(string $entityId, int $elementId): bool
    {
        if ($elementId <= 0) return false;
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) return false;
        try {
            return (bool)$dataClass::getList([
                'select' => ['ID'],
                'filter' => ['=ID' => $elementId],
                'limit' => 1,
            ])->fetch();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function deleteElement(string $entityId, int $elementId): bool
    {
        if ($elementId <= 0) return false;
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) return false;
        try {
            $result = $dataClass::delete($elementId);
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage());
        }
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return true;
    }

    public function restoreElement(string $entityId, array $oldValues, array $filesMap): int
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) {
            throw new \RuntimeException('Highload-блок не найден (ID=' . (string)$entityId . ')');
        }
        $fields = $this->buildRestoreFields($entityId, $oldValues, $filesMap);
        try {
            $result = $dataClass::add($fields);
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage());
        }
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return (int)$result->getId();
    }

    public function restoreUpdate(string $entityId, int $elementId, array $oldValues, array $filesMap): bool
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) {
            throw new \RuntimeException('Highload-блок не найден (ID=' . (string)$entityId . ')');
        }
        $fields = $this->buildRestoreFields($entityId, $oldValues, $filesMap);
        if (!$fields) {
            return true;
        }
        try {
            $result = $dataClass::update($elementId, $fields);
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage());
        }
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return true;
    }

    /**
     * Массив UF_* полей для add/update из снимка: значения приводятся
     * к виду ORM (datetime → DateTime, файлы — из бэкапа или по ID).
     */
    private function buildRestoreFields(string $entityId, array $oldValues, array $filesMap): array
    {
        $fields = $this->getHlFields($entityId);
        $result = [];
        foreach ($oldValues as $key => $value) {
            if (!is_string($key) || !str_starts_with($key, 'UF_')) continue;
            $meta = $fields[$key] ?? [];
            $userType = (string)($meta['USER_TYPE_NAME'] ?? '');
            $isMultiple = (($meta['MULTIPLE'] ?? 'N') === 'Y');
            if (self::isFileUserType($userType)) {
                $fileValues = [];
                foreach ((array)$value as $i => $fileId) {
                    if (!is_numeric($fileId) || (int)$fileId <= 0) continue;
                    $restored = $this->restoreFileArray($filesMap, $key . '#' . (int)$fileId);
                    $fileValues[$i] = ($restored !== false) ? $restored : (int)$fileId;
                }
                if ($fileValues) {
                    $result[$key] = $isMultiple ? array_values($fileValues) : $fileValues[0];
                }
                continue;
            }
            if ($userType === 'datetime') {
                $dt = $this->makeDateTime((string)$value);
                if ($dt === null) continue;
                $result[$key] = $dt;
                continue;
            }
            if ($userType === 'date') {
                $dt = $this->makeDateTime((string)$value);
                if ($dt === null) continue;
                $result[$key] = new Date($dt->format('d.m.Y'), 'd.m.Y');
                continue;
            }
            $result[$key] = $value;
        }
        return $result;
    }

    /**
     * Восстановить файл из бэкапа: MakeFileArray из сохраненной копии.
     * @return array|false массив для ORM или false
     */
    private function restoreFileArray(array $filesMap, string $key)
    {
        $relative = $filesMap[$key] ?? '';
        if ($relative === '') {
            return false;
        }
        $path = History::backupFilePath($relative);
        if (!file_exists($path)) {
            return false;
        }
        return \CFile::MakeFileArray($path);
    }

    /**
     * Разбор даты/времени из снимка ('d.m.Y H:i:s').
     */
    private function makeDateTime(string $value): ?DateTime
    {
        $value = trim($value);
        if ($value === '') return null;
        if (preg_match('/^\d{10}$/', $value)) {
            return DateTime::createFromTimestamp((int)$value);
        }
        foreach (['d.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
            try {
                return new DateTime($value, $format, null);
            } catch (\Throwable $e) {
            }
        }
        try {
            $ts = strtotime($value);
            if ($ts !== false) {
                return DateTime::createFromTimestamp($ts);
            }
        } catch (\Throwable $e) {
        }
        return null;
    }

    /**
     * Класс DataClass сущности HL-блока (с кешем на процесс).
     */
    private function getDataClass(string $entityId): ?string
    {
        $hlId = (int)$entityId;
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
            self::$dataClasses[$hlId] = HighloadBlockTable::compileEntity($hlblock)->getDataClass();
        } catch (\Throwable $e) {
            Logger::error('Журнал: не удалось скомпилировать сущность highload-блока', [
                'entity_id' => $entityId,
                'error' => $e->getMessage(),
            ]);
            self::$dataClasses[$hlId] = null;
        }
        return self::$dataClasses[$hlId];
    }

    /**
     * Метаданные UF_* полей блока (через штатный сервис hlblock).
     */
    private function getHlFields(string $entityId): array
    {
        try {
            return (new hlblock())->getHlFields($entityId);
        } catch (\Throwable $e) {
            return [];
        }
    }
}
