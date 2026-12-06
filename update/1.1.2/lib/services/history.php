<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;
use Bitrix\Main\Config\Option;
use Bitrix\Main\Type\DateTime;

use Awz\Allxls\Logger;
use Awz\Allxls\Tables\HistoryTable;

/**
 * Журнал изменений элементов импорта + механизм отката — общий фасад.
 * Снимок/восстановление элементов (специфика приёмника) — в per-DEST_TYPE
 * сервисах Awz\Allxls\Services\HistoryBase: штатная реализация для инфоблоков —
 * Historyiblock (сервис 'awz.allxls.iblockhistory' в .settings.php), подмена —
 * событие D7 onAwzAllxlsResolveHistoryService.
 *
 * Запись журнала (log) вызывается импортом после фактического изменения:
 *  - add    — создан новый элемент (NEW_VALUES = снимок нового элемента);
 *  - update — обновлен существующий (OLD_VALUES = снимок до изменения);
 *  - delete — элемент удален (в т.ч. по правилу TYPE=delete; OLD_VALUES = снимок).
 * Пропущенные и неизмененные элементы не записываются.
 *
 * Откат (rollback) по записи журнала:
 *  - delete → элемент восстанавливается из OLD_VALUES;
 *  - add    → элемент удаляется;
 *  - update → OLD_VALUES возвращаются элементу.
 * После успешного отката запись журнала удаляется.
 */
class History
{
    /** @var int лимит времени шага агента очистки, сек */
    const CLEAN_TIME_LIMIT = 20.0;
    const AGENT_FUNCTION = '\\Awz\\Allxls\\Services\\History::cleanAgent();';
    /** @var int порог «в журнале много записей» для предупреждения в редакторе профиля */
    const MANY_RECORDS = 50000;
    /** @var int лимит времени шага очистки одного профиля, сек */
    const CLEAN_PROFILE_TIME_LIMIT = 20.0;
    /** @var int лимит времени полной очистки журнала (кнопка в списке), сек */
    const CLEAR_ALL_TIME_LIMIT = 60.0;

    /** @var bool ошибка доступности таблицы уже залогирована (один раз на процесс) */
    private static bool $tableErrorLogged = false;

    /** @var bool «журнал выключен» уже залогирован (один раз на процесс) */
    private static bool $disabledLogged = false;
    /** @var string маркер текущего запуска импорта (PROCESS.RUN_STARTED) */
    private static string $runId = '';
    /** @var int ID профиля текущего запуска импорта (для журнала из сервисов-приемников) */
    private static int $profileId = 0;

    /**
     * Журнал включен: срок хранения в днях > 0 (0 — не хранить).
     */
    public static function enabled(): bool
    {
        return (int)Option::get('awz.allxls', 'JOURNAL_DAYS', '0', '') > 0;
    }

    /**
     * Папка бэкапа файлов внутри /upload/ ('' — не хранить файлы).
     */
    public static function filesDir(): string
    {
        return trim((string)Option::get('awz.allxls', 'JOURNAL_FILES_DIR', '', ''), "/ \t\n\r");
    }

    /**
     * Маркер запуска импорта: проставляется импортом на старте прогона
     * и сохраняется в каждой записи журнала (для режима хранения «по запускам»).
     */
    public static function setRunId(string $runId): void
    {
        self::$runId = mb_substr($runId, 0, 32);
    }

    /**
     * ID профиля текущего запуска импорта: проставляется импортом на старте,
     * используется сервисами-приемниками (создание разделов/свойств из
     * сервиса не знает профиль) для записей журнала.
     */
    public static function setProfileId(int $profileId): void
    {
        self::$profileId = $profileId;
    }

    public static function currentProfileId(): int
    {
        return self::$profileId;
    }

    /**
     * Резолв сервиса журнала по типу приёмника (DEST_TYPE).
     * Код сервиса: 'awz.allxls.<dest_type>history' (по умолчанию iblockhistory).
     * Подмена/расширение — событие D7 onAwzAllxlsResolveHistoryService
     * (обработчик меняет параметр service — объект Services\HistoryBase —
     * и добавляет EventResult(SUCCESS, [])).
     */
    public static function resolveService(string $destType): HistoryBase
    {
        $destType = trim((string)$destType);
        if ($destType === '') {
            $destType = 'iblock';
        }
        $service = null;
        $code = 'awz.allxls.' . $destType . 'history';
        try {
            $locator = \Bitrix\Main\DI\ServiceLocator::getInstance();
            if ($locator->has($code)) {
                $service = $locator->get($code);
            }
        } catch (\Throwable $e) {
            $service = null;
        }
        if (!$service instanceof HistoryBase) {
            $service = new Historyiblock();
        }

        try {
            $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsResolveHistoryService', [
                'dest_type' => $destType,
                'service' => $service,
            ]);
            $event->send();
            foreach ($event->getResults() as $result) {
                if ($result->getType() !== \Bitrix\Main\EventResult::SUCCESS) continue;
                $params = $result->getParameters();
                if (isset($params['service']) && $params['service'] instanceof HistoryBase) {
                    $service = $params['service'];
                }
            }
        } catch (\Throwable $e) {
        }
        return $service;
    }

    /**
     * Тип приёмника профиля (DEST_TYPE) для резолва сервиса журнала.
     */
    protected static function profileDestType(int $profileId): string
    {
        if ($profileId <= 0) {
            return 'iblock';
        }
        try {
            $row = \Awz\Allxls\Tables\ProfilesTable::getById($profileId)->fetch();
            if ($row && is_array($row['SETTINGS'] ?? null)) {
                return (string)($row['SETTINGS']['DEST_TYPE'] ?? '');
            }
        } catch (\Throwable $e) {
        }
        return '';
    }

    /**
     * Количество записей журнала профиля.
     */
    public static function countProfile(int $profileId): int
    {
        try {
            if (!HistoryTable::ensureTable()) {
                return 0;
            }
            return HistoryTable::getCount(['=PROFILE_ID' => $profileId]);
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Снимок элемента для журнала (через сервис приёмника по DEST_TYPE).
     * Полный снимок (поля со значениями + свойства + разделы + каталог:
     * товар, цены, остатки по складам) — для удаления (rollback восстанавливает
     * элемент целиком). Пустые значения в снимок не попадают.
     * Для обновления передайте $onlyNewKeys — массив ключей
     * загрузки импорта; тогда в снимок попадут только значения полей, которые
     * реально будут изменены (формат снимка: PROPERTY_XXX -> PROPERTY_XXX_VALUE),
     * а при наличии CATALOG_/STORE_/IBLOCK_SECTION ключей — соответствующие
     * каталожные данные (_CATALOG/_PRICES/_STORES) и разделы элемента.
     * Вызывается импортом ДО фактического изменения/удаления.
     *
     * @param array|null $onlyNewKeys ключи загрузки импорта (null — полный снимок)
     * @param string $destType тип приёмника ('' — определить по профилю/iblock)
     * @return array|null
     */
    public static function captureElement(
        string $entityId,
        int $elementId,
        ?array $onlyNewKeys = null,
        string $destType = ''
    ): ?array {
        if ($destType === '') {
            $destType = 'iblock';
        }
        try {
            return self::resolveService($destType)->capture($entityId, $elementId, $onlyNewKeys);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Записать изменение в журнал.
     * Все ошибки глотаются (логируются) — импорт не должен ломаться.
     *
     * @param string $action HistoryTable::ACTION_*
     * @param int $profileId ID профиля
     * @param string $entityId ID сущности (инфоблока)
     * @param string $elementId ID элемента
     * @param array $oldValues старые значения (снимок до изменения)
     * @param array $newValues новые значения (финальные значения элемента)
     * @param string $destType тип приёмника ('' — iblock)
     */
    public static function log(
        string $action, int $profileId, string $entityId, string $elementId,
        array $oldValues = [], array $newValues = [], string $destType = ''
    ): void {
        if (!self::enabled()) {
            if (!self::$disabledLogged) {
                self::$disabledLogged = true;
                Logger::debug('Журнал изменений: запись пропущена — журнал выключен (JOURNAL_DAYS=0)');
            }
            return;
        }
        try {
            if (!HistoryTable::ensureTable()) {
                if (!self::$tableErrorLogged) {
                    self::$tableErrorLogged = true;
                    Logger::error('Журнал изменений: таблица b_awz_allxls_history недоступна (ленивая миграция не выполнена)');
                }
                return;
            }
            // служебные ключи импорта (SYSTEM_FACET, SYSTEM_META, SYSTEM_SEARCH_*,
            // SYSTEM_UPDATE_ORDER, *_BIND/_MULTI/_DELIM/_CREATE_ENUM и т.п.)
            // в снимки журнала не попадают — это опции импорта, а не данные элемента
            $oldValues = self::stripServiceKeys($oldValues);
            $newValues = self::stripServiceKeys($newValues);
            // бэкап файлов — через сервис приёмника (iblock: картинки + файловые свойства)
            $files = self::resolveService($destType)->backupFiles($action, $oldValues, $newValues);
            // update: хранятся только изменившиеся поля (полный снимок не нужен)
            if ($action === HistoryTable::ACTION_UPDATE) {
                [$oldValues, $newValues] = self::diffValues($oldValues, $newValues);
                // реальных изменений полей нет (несовпадение представлений
                // значений при проверке hasChanges в импорте) — запись не нужна
                if (empty($oldValues) && empty($newValues)) {
                    return;
                }
            }
            HistoryTable::add([
                'PROFILE_ID' => $profileId,
                'ENTITY_ID' => (string)$entityId,
                'ELEMENT_ID' => (string)$elementId,
                'ACTION' => $action,
                'OLD_VALUES' => !empty($oldValues) ? serialize($oldValues) : '',
                'NEW_VALUES' => !empty($newValues) ? serialize($newValues) : '',
                'FILES' => !empty($files) ? serialize($files) : '',
                'RUN_ID' => self::$runId,
                'DATE_CREATE' => new DateTime(),
            ]);
        } catch (\Throwable $e) {
            Logger::error('Ошибка записи в журнал изменений: ' . $e->getMessage(), [
                'profile_id' => $profileId,
                'entity_id' => $entityId,
                'element_id' => $elementId,
                'action' => $action,
            ]);
            // напрямую в журнал событий — PSR-логгер может быть не настроен
            try {
                \CEventLog::Add([
                    'SEVERITY' => 'ERROR',
                    'AUDIT_TYPE_ID' => 'AWZ_ALLXLS_HISTORY_ERROR',
                    'MODULE_ID' => 'awz.allxls',
                    'ITEM_ID' => $profileId . '/' . $entityId . '/' . $elementId,
                    'DESCRIPTION' => $action . ': ' . $e->getMessage(),
                ]);
            } catch (\Throwable $e2) {
            }
        }
    }

    /**
     * Служебные ключи импорта (SYSTEM_* и служебные суффиксы) в снимок не пишутся.
     */
    private static function stripServiceKeys(array $values): array
    {
        foreach ($values as $key => $value) {
            if (!is_string($key) || $key === '') continue;
            if (str_starts_with($key, 'SYSTEM_')
                || str_ends_with($key, '_BIND')
                || str_ends_with($key, '_MULTI')
                || str_ends_with($key, '_DELIM')
                || str_ends_with($key, '_CREATE_ENUM')) {
                unset($values[$key]);
            }
        }
        return $values;
    }

    /**
     * Для ACTION_UPDATE: оставить только изменившиеся поля.
     * Ключи NEW_VALUES — формат снимка элемента (PROPERTY_XXX_VALUE),
     * OLD_VALUES — в том же формате снимка.
     * Сравнение консервативно: неуверенное совпадение поле сохраняет.
     *
     * @return array [oldDiff, newDiff]
     */
    private static function diffValues(array $oldValues, array $newValues): array
    {
        $oldDiff = [];
        $newDiff = [];
        foreach ($newValues as $key => $value) {
            if (!is_string($key) || $key === '') continue;
            $oldVal = array_key_exists($key, $oldValues) ? $oldValues[$key] : '';
            if (self::normalizeForCompare($oldVal) === self::normalizeForCompare($value)) continue;
            // каталожные блоки диффим внутри: в журнал попадают только
            // реально изменившиеся поля (_CATALOG) и склады (_STORES, по
            // совпадению STORE_ID) — восстановление при откате работает
            // с частичными блоками (restoreCatalog обновляет по полям/складам)
            if ($key === '_CATALOG' && is_array($value)) {
                [$oldCat, $newCat] = self::diffAssoc(
                    is_array($oldVal) ? $oldVal : [],
                    $value
                );
                if (!$oldCat && !$newCat) continue;
                $oldDiff[$key] = $oldCat;
                $newDiff[$key] = $newCat;
                continue;
            }
            if ($key === '_STORES' && is_array($value)) {
                [$oldStores, $newStores] = self::diffStores(
                    is_array($oldVal) ? $oldVal : [],
                    $value
                );
                if (!$oldStores && !$newStores) continue;
                $oldDiff[$key] = $oldStores;
                $newDiff[$key] = $newStores;
                continue;
            }
            $newDiff[$key] = $value;
            $oldDiff[$key] = $oldVal;
        }
        return [$oldDiff, $newDiff];
    }

    /**
     * Построчный дифф ассоциативных массивов (блок _CATALOG).
     * @return array [oldDiff, newDiff]
     */
    private static function diffAssoc(array $old, array $new): array
    {
        $oldDiff = [];
        $newDiff = [];
        foreach ($new as $k => $v) {
            $ov = array_key_exists($k, $old) ? $old[$k] : '';
            if (self::normalizeForCompare($ov) === self::normalizeForCompare($v)) continue;
            $newDiff[$k] = $v;
            $oldDiff[$k] = $ov;
        }
        return [$oldDiff, $newDiff];
    }

    /**
     * Дифф остатков по складам (блок _STORES): строки сопоставляются
     * по STORE_ID; склад из OLD, которого нет в NEW (удален импортом),
     * попадает в OLD-дифф для восстановления при откате.
     * @return array [oldDiff, newDiff]
     */
    private static function diffStores(array $old, array $new): array
    {
        $oldDiff = [];
        $newDiff = [];
        $newByStore = [];
        foreach ($new as $row) {
            if (is_array($row) && (int)($row['STORE_ID'] ?? 0) > 0) {
                $newByStore[(int)$row['STORE_ID']] = $row;
            }
        }
        // NEW: склады, отсутствовавшие в OLD или с изменившимся AMOUNT
        foreach ($newByStore as $storeId => $row) {
            $oldRow = null;
            foreach ($old as $or) {
                if (is_array($or) && (int)($or['STORE_ID'] ?? 0) === $storeId) {
                    $oldRow = $or;
                    break;
                }
            }
            if ($oldRow === null
                || self::normalizeForCompare($oldRow['AMOUNT'] ?? '') !== self::normalizeForCompare($row['AMOUNT'] ?? '')) {
                $newDiff[] = $row;
                // склада раньше не было — старое значение «нет остатка»:
                // маркерная строка AMOUNT=0, откат вернет остаток к нулю
                $oldDiff[] = $oldRow !== null ? $oldRow : ['STORE_ID' => $storeId, 'AMOUNT' => 0];
            }
        }
        // OLD: склады, которых нет в NEW (импорт удалил строку остатков)
        foreach ($old as $or) {
            if (!is_array($or)) continue;
            $storeId = (int)($or['STORE_ID'] ?? 0);
            if ($storeId <= 0 || isset($newByStore[$storeId])) continue;
            $oldDiff[] = $or;
        }
        return [$oldDiff, $newDiff];
    }

    /**
     * Нормализация значения для сравнения.
     */
    private static function normalizeForCompare(mixed $value): string
    {
        if (is_array($value)) {
            $parts = array_map(self::normalizeForCompare(...), array_values($value));
            sort($parts, SORT_STRING);
            return '[' . implode('|', $parts) . ']';
        }
        if (is_bool($value)) return $value ? 'Y' : 'N';
        if ($value === null) return '';
        $s = trim((string)$value);
        if ($s !== '' && is_numeric($s)) {
            $f = (float)$s;
            return (string)($f == (int)$f ? (string)(int)$f : (string)$f);
        }
        return $s;
    }

    /**
     * Откат изменения по записи журнала.
     * После успешного отката запись удаляется.
     *
     * @param int $id ID записи журнала
     * @return array {success: bool, message: string}
     */
    public static function rollback(int $id): array
    {
        $record = HistoryTable::getRowById($id);
        if (!$record) {
            return ['success' => false, 'message' => 'Запись журнала не найдена'];
        }
        $action = (string)$record['ACTION'];
        $profileId = (int)$record['PROFILE_ID'];
        $entityId = (string)$record['ENTITY_ID'];
        $elementId = (int)$record['ELEMENT_ID'];
        $oldValues = $record['OLD_VALUES'] ? (array)unserialize($record['OLD_VALUES'], ['allowed_classes' => false]) : [];
        $filesMap = $record['FILES'] ? (array)unserialize($record['FILES'], ['allowed_classes' => false]) : [];

        try {
            $service = self::resolveService(self::profileDestType($profileId));
            switch ($action) {
                case HistoryTable::ACTION_DELETE:
                    if ($elementId <= 0 || empty($oldValues)) {
                        return ['success' => false, 'message' => 'Нет данных удаленного элемента'];
                    }
                    if ($service->elementExists($entityId, $elementId)) {
                        // элемент уже существует — запись журнала устарела
                        HistoryTable::delete($id);
                        return ['success' => true, 'message' => 'Элемент уже существует, запись журнала удалена'];
                    }
                    $newId = $service->restoreElement($entityId, $oldValues, $filesMap);
                    if ($newId <= 0) {
                        return ['success' => false, 'message' => 'Ошибка восстановления элемента'];
                    }
                    break;

                case HistoryTable::ACTION_ADD:
                    if ($elementId <= 0) {
                        return ['success' => false, 'message' => 'Нет ID созданного элемента'];
                    }
                    if ($service->elementExists($entityId, $elementId)) {
                        if (!$service->deleteElement($entityId, $elementId)) {
                            return ['success' => false, 'message' => 'Ошибка удаления созданного элемента'];
                        }
                    } else {
                        // элемент уже удален кем-то — считаем откатом выполненным
                        HistoryTable::delete($id);
                        return ['success' => true, 'message' => 'Элемент уже отсутствует, запись журнала удалена'];
                    }
                    self::deleteBackupFiles($filesMap);
                    break;

                case HistoryTable::ACTION_UPDATE:
                    if ($elementId <= 0 || empty($oldValues)) {
                        return ['success' => false, 'message' => 'Нет старых значений элемента'];
                    }
                    $service->restoreUpdate($entityId, $elementId, $oldValues, $filesMap);
                    break;

                case HistoryTable::ACTION_SECTION_ADD:
                    // импорт создал раздел — откат: удаление раздела (с подразделами)
                    if ($elementId <= 0 || !\Bitrix\Main\Loader::includeModule('iblock')) {
                        return ['success' => false, 'message' => 'Нет ID созданного раздела'];
                    }
                    if (!\CIBlockSection::GetByID($elementId)->Fetch()) {
                        // раздел уже удален кем-то — считаем откатом выполненным
                        HistoryTable::delete($id);
                        return ['success' => true, 'message' => 'Раздел уже отсутствует, запись журнала удалена'];
                    }
                    if (!\CIBlockSection::Delete($elementId)) {
                        return ['success' => false, 'message' => 'Ошибка удаления созданного раздела'];
                    }
                    break;

                case HistoryTable::ACTION_PROPERTY_ADD:
                    // импорт создал свойство — откат: удаление свойства (с его значениями)
                    if ($elementId <= 0 || !\Bitrix\Main\Loader::includeModule('iblock')) {
                        return ['success' => false, 'message' => 'Нет ID созданного свойства'];
                    }
                    if (!\CIBlockProperty::GetByID($elementId)->Fetch()) {
                        // свойство уже удалено кем-то — считаем откатом выполненным
                        HistoryTable::delete($id);
                        return ['success' => true, 'message' => 'Свойство уже отсутствует, запись журнала удалена'];
                    }
                    if (!\CIBlockProperty::Delete($elementId)) {
                        return ['success' => false, 'message' => 'Ошибка удаления созданного свойства'];
                    }
                    break;

                default:
                    return ['success' => false, 'message' => 'Неизвестное действие: ' . $action];
            }
            HistoryTable::delete($id);
            Logger::info('Выполнен откат изменения (журнал импорта)', [
                'history_id' => $id,
                'action' => $action,
                'entity_id' => $entityId,
                'element_id' => $elementId,
            ]);
            return ['success' => true, 'message' => 'Откат выполнен'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Ошибка отката: ' . $e->getMessage()];
        }
    }

    /**
     * Копия файла из b_file в папку бэкапа.
     * @return string относительный путь внутри папки бэкапа ('' — ошибка/выключено)
     */
    public static function copyBackupFile(int $fileId): string
    {
        $dir = self::filesDir();
        if ($dir === '' || $fileId <= 0 || !Loader::includeModule('main')) {
            return '';
        }
        $file = \CFile::GetFileArray($fileId);
        if (!$file || empty($file['SRC'])) {
            return '';
        }
        $src = $_SERVER['DOCUMENT_ROOT'] . $file['SRC'];
        if (!file_exists($src)) {
            return '';
        }
        // физическая папка внутри /upload
        $baseDir = rtrim($_SERVER['DOCUMENT_ROOT'] . '/upload', '/') . '/' . $dir;
        if (!is_dir($baseDir) && !mkdir($baseDir, 0777, true) && !is_dir($baseDir)) {
            return '';
        }
        $subDir = date('Y-m');
        $fullDir = $baseDir . '/' . $subDir;
        if (!is_dir($fullDir) && !mkdir($fullDir, 0777, true) && !is_dir($fullDir)) {
            return '';
        }
        $name = $fileId . '_' . $file['FILE_NAME'];
        $dest = $fullDir . '/' . $name;
        $i = 1;
        while (file_exists($dest)) {
            $dest = $fullDir . '/' . $fileId . '_' . $i++ . '_' . $file['FILE_NAME'];
        }
        if (!copy($src, $dest)) {
            return '';
        }
        return $dir . '/' . $subDir . '/' . basename($dest);
    }

    /**
     * Абсолютный путь к сохраненной копии файла.
     */
    public static function backupFilePath(string $relative): string
    {
        return rtrim($_SERVER['DOCUMENT_ROOT'] . '/upload', '/') . '/' . ltrim($relative, '/');
    }

    /**
     * Удалить копии файлов бэкапа записи.
     */
    public static function deleteBackupFiles(array $filesMap): void
    {
        foreach ($filesMap as $relative) {
            if (is_string($relative) && $relative !== '') {
                $path = self::backupFilePath($relative);
                if (file_exists($path)) {
                    @unlink($path);
                }
            }
        }
    }

    /**
     * Полная очистка журнала (все профили) — кнопка в списке журнала.
     * Ограничено по времени: если не успели — partial=true, кнопку
     * нужно нажать повторно (оставшиеся записи удалятся в следующем вызове).
     * @return array {removed: int, partial: bool}
     */
    public static function clearAll(float $timeLimit = self::CLEAR_ALL_TIME_LIMIT): array
    {
        $removed = 0;
        $partial = false;
        if (!HistoryTable::ensureTable()) {
            return ['removed' => 0, 'partial' => false];
        }
        $start = microtime(true);
        // 1) бэкапы файлов удаляются ДО массового удаления записей (FILES
        // заполнены у немногих записей — проход быстрый; при переполнении
        // лимита возвращаем partial — JS-цепочка на клиенте повторит вызов)
        $res = HistoryTable::getList([
            'select' => ['ID', 'FILES'],
            'filter' => ['!=FILES' => ''],
            'order' => ['ID' => 'ASC'],
        ]);
        while ($row = $res->fetch()) {
            $filesMap = $row['FILES'] ? (array)unserialize($row['FILES'], ['allowed_classes' => false]) : [];
            self::deleteBackupFiles($filesMap);
            if ((microtime(true) - $start) > $timeLimit) {
                return ['removed' => 0, 'partial' => true];
            }
        }
        // 2) массовое удаление записей одним запросом: построчный ORM-delete
        // не укладывался в лимит времени на больших журналах (10k+ записей) —
        // вызов падал по таймауту, кнопка выглядела неработающей
        $connection = \Bitrix\Main\Application::getConnection();
        $tableName = HistoryTable::getTableName();
        $removed = (int)$connection->queryScalar("SELECT COUNT(*) FROM {$tableName}");
        if ($removed > 0) {
            $connection->queryExecute("DELETE FROM {$tableName}");
            Logger::info('Журнал изменений очищен полностью (кнопка в списке журнала)', [
                'removed' => $removed,
            ]);
        }
        return ['removed' => $removed, 'partial' => false];
    }

    /**
     * Удалить все записи журнала профиля (кнопка очистки в редакторе профиля).
     * @return int количество удаленных записей
     */
    public static function clearProfile(int $profileId): int
    {
        if (!HistoryTable::ensureTable()) {
            return 0;
        }
        $removed = 0;
        $start = microtime(true);
        $res = HistoryTable::getList([
            'select' => ['ID', 'FILES'],
            'filter' => ['=PROFILE_ID' => $profileId],
            'order' => ['ID' => 'ASC'],
        ]);
        while ($row = $res->fetch()) {
            HistoryTable::delete((int)$row['ID']);
            self::deleteBackupFiles($row['FILES'] ? (array)unserialize($row['FILES'], ['allowed_classes' => false]) : []);
            $removed++;
            if ((microtime(true) - $start) > self::CLEAN_PROFILE_TIME_LIMIT) {
                break;
            }
        }
        if ($removed > 0) {
            Logger::info('Журнал изменений профиля очищен вручную', [
                'profile_id' => $profileId,
                'removed' => $removed,
            ]);
        }
        return $removed;
    }

    /**
     * Удалить просроченные записи журнала.
     * 1) глобальный срок хранения (JOURNAL_DAYS) — записи старше N дней;
     * 2) per-profile настройки (HISTORY_MODE): 'days' — свои срок хранения,
     *    'runs' — записи всех запусков, кроме последних N (RUN_ID).
     * Копии файлов удаленных записей тоже удаляются.
     */
    public static function cleanOld(): void
    {
        $days = (int)Option::get('awz.allxls', 'JOURNAL_DAYS', '0', '');
        if ($days > 0 && HistoryTable::ensureTable()) {
            $deadline = new DateTime();
            $deadline->add('-' . $days . ' days');
            $res = HistoryTable::getList([
                'select' => ['ID', 'FILES'],
                'filter' => ['<DATE_CREATE' => $deadline],
                'order' => ['ID' => 'ASC'],
            ]);
            $start = microtime(true);
            while ($row = $res->fetch()) {
                $filesMap = $row['FILES'] ? (array)unserialize($row['FILES'], ['allowed_classes' => false]) : [];
                HistoryTable::delete((int)$row['ID']);
                self::deleteBackupFiles($filesMap);
                if ((microtime(true) - $start) > self::CLEAN_TIME_LIMIT) {
                    break;
                }
            }
        }
        // пер-профильные правила хранения (независимые от настроек модуля)
        self::cleanByProfiles();
    }

    /**
     * Очистка журнала по per-profile настройкам (SETTINGS.HISTORY_MODE):
     * обход всех профилей, у которых задан собственный режим хранения.
     */
    public static function cleanByProfiles(): void
    {
        try {
            $res = \Awz\Allxls\Tables\ProfilesTable::getList([
                'select' => ['ID', 'SETTINGS'],
            ]);
            while ($row = $res->fetch()) {
                $settings = is_array($row['SETTINGS'] ?? null) ? $row['SETTINGS'] : [];
                $mode = (string)($settings['HISTORY_MODE'] ?? '');
                if ($mode === '') continue;
                try {
                    self::cleanProfileSettings((int)$row['ID'], $mode,
                        (int)($settings['HISTORY_DAYS'] ?? 0),
                        (int)($settings['HISTORY_RUNS'] ?? 0));
                } catch (\Throwable $e) {
                }
            }
        } catch (\Throwable $e) {
        }
    }

    /**
     * Очистка журнала одного профиля по его настройкам хранения.
     *
     * @param string $mode 'days' (срок хранения) | 'runs' (кол-во запусков)
     * @param int $days срок хранения в днях (режим days, 0 — не удалять)
     * @param int $runs сколько последних запусков хранить (режим runs, 0 — не удалять)
     */
    public static function cleanProfileSettings(int $profileId, string $mode, int $days = 0, int $runs = 0): void
    {
        if (!HistoryTable::ensureTable()) {
            return;
        }
        $start = microtime(true);
        if ($mode === 'days' && $days > 0) {
            $deadline = new DateTime();
            $deadline->add('-' . $days . ' days');
            $res = HistoryTable::getList([
                'select' => ['ID', 'FILES'],
                'filter' => ['=PROFILE_ID' => $profileId, '<DATE_CREATE' => $deadline],
                'order' => ['ID' => 'ASC'],
            ]);
            while ($row = $res->fetch()) {
                $filesMap = $row['FILES'] ? (array)unserialize($row['FILES'], ['allowed_classes' => false]) : [];
                HistoryTable::delete((int)$row['ID']);
                self::deleteBackupFiles($filesMap);
                if ((microtime(true) - $start) > self::CLEAN_PROFILE_TIME_LIMIT) {
                    break;
                }
            }
        } elseif ($mode === 'runs' && $runs > 0) {
            // список запусков профиля (RUN_ID), новые первыми
            $resRuns = HistoryTable::getList([
                'select' => ['RUN_ID', 'MIN_ID'],
                'filter' => ['=PROFILE_ID' => $profileId],
                'group' => ['RUN_ID'],
                'order' => ['MIN_ID' => 'DESC'],
                'runtime' => [new \Bitrix\Main\Entity\ExpressionField('MIN_ID', 'MIN(%s)', 'ID')],
            ]);
            $oldRuns = [];
            $i = 0;
            while ($run = $resRuns->fetch()) {
                $i++;
                if ($i <= $runs) continue;
                $oldRuns[] = (string)$run['RUN_ID'];
            }
            if (!$oldRuns) {
                return;
            }
            // записи устаревших запусков удаляются по частям (лимит времени)
            $res = HistoryTable::getList([
                'select' => ['ID', 'FILES', 'RUN_ID'],
                'filter' => ['=PROFILE_ID' => $profileId, '=RUN_ID' => $oldRuns],
                'order' => ['ID' => 'ASC'],
            ]);
            while ($row = $res->fetch()) {
                $filesMap = $row['FILES'] ? (array)unserialize($row['FILES'], ['allowed_classes' => false]) : [];
                HistoryTable::delete((int)$row['ID']);
                self::deleteBackupFiles($filesMap);
                if ((microtime(true) - $start) > self::CLEAN_PROFILE_TIME_LIMIT) {
                    break;
                }
            }
        }
    }

    /**
     * Агент очистки журнала (раз в сутки).
     */
    public static function cleanAgent(): string
    {
        try {
            self::cleanOld();
        } catch (\Throwable $e) {
        }
        // заодно — периодическая очистка временных копий источника
        // (/upload/tmp/awz.allxls), см. Pimport::cleanupTmpAgent
        try {
            \Awz\Allxls\Api\Pimport::cleanupTmpAgent();
        } catch (\Throwable $e) {
        }
        return self::AGENT_FUNCTION;
    }

    /**
     * Регистрация агента очистки (интервал 24 часа).
     */
    public static function registerCleanAgent(): bool
    {
        $agent = new \CAgent;
        $existing = $agent->GetList([], ['MODULE_ID' => 'awz.allxls', 'NAME' => self::AGENT_FUNCTION]);
        if ($existing && $existing->Fetch()) {
            return true;
        }
        return (bool)\CAgent::AddAgent(
            self::AGENT_FUNCTION,
            'awz.allxls',
            'N',      // периодический
            86400,    // 24 часа
            '', 'Y', '', 200, false
        );
    }

    /**
     * Снять агент очистки.
     */
    public static function unregisterCleanAgent(): bool
    {
        $agent = new \CAgent;
        $rs = $agent->GetList([], ['MODULE_ID' => 'awz.allxls', 'NAME' => self::AGENT_FUNCTION]);
        while ($row = $rs->Fetch()) {
            \CAgent::Delete((int)$row['ID']);
        }
        return true;
    }
}
