<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\ORM\Entity;
use Bitrix\Main\ORM\Fields\ScalarField;
use Bitrix\Main\ORM\Fields\Relations\Reference;

use Awz\Allxls\Logger;

/**
 * Сервис-источник экспорта: записи произвольной ORM-сущности.
 *
 * DEST_TYPE=orm: класс ORM (Data DataManager) задается файлом в
 * SETTINGS['ORM_FILE'] (относительный путь от корня сайта, выбирается
 * на шаге 2). entityId сервиса — путь к этому файлу (строка).
 * Получается через ServiceLocator:
 *  \Bitrix\Main\DI\ServiceLocator::getInstance()->get('awz.allxls.ormexport')
 *
 * Наследует iblockexport ради общих механизмов (ротация выгрузок,
 * getRecordId, extractFieldValue), выборка данных — через D7 ORM.
 * Поля ссылок — вложенность Reference без ограничений по глубине
 * ('A.B.C.FIELD'), но не более 100 полей на каждую ветку ссылок.
 */
class ormexport extends iblockexport
{
    /** @var int максимум полей связей в одной ветке ссылок */
    protected const REF_BRANCH_LIMIT = 100;

    /** @var array кеш DataClass ORM-сущностей (файл => класс|null) */
    private static array $dataClasses = [];

    /**
     * Кеш карты полей сущности (файл => карта):
     * ['data_class' => класс, 'primary' => 'ID', 'scalars' => [имя],
     *  'refs' => [['path' => 'A.B.FIELD', 'title' => 'A → B → FIELD']]]
     */
    private static array $fieldMaps = [];

    /**
     * Является ли класс ORM-таблицей: учитываются оба пространства
     * имен DataManager — современное Bitrix\Main\ORM и старое
     * Bitrix\Main\Entity (старые ядра).
     */
    protected static function isDataManagerClass(string $fqcn): bool
    {
        foreach (['Bitrix\\Main\\ORM\\DataManager', 'Bitrix\\Main\\Entity\\DataManager'] as $parent) {
            if (is_subclass_of($fqcn, $parent)) return true;
            try {
                if (array_key_exists($parent, class_parents($fqcn) ?: [])) return true;
            } catch (\Throwable $e) {
            }
        }
        return false;
    }

    /**
     * @inheritDoc
     */
    public function getFields(string $entityId): array
    {
        // список полей экспорта — поля ORM-сущности
        return $this->getEntityFieldGroups($entityId);
    }

    /**
     * Группы полей ORM-сущности (из метаданных сущности).
     *
     * @param string $ormFile путь к файлу ORM-класса (от корня сайта)
     * @return array
     */
    public function getEntityFieldGroups(string $ormFile): array
    {
        $map = $this->getFieldMap($ormFile);
        if (!$map) {
            return [];
        }

        // первый уровень: собственные скалярные поля сущности
        $items = [];
        foreach ($map['scalarItems'] as $item) {
            $items[] = $item;
        }
        if (!$items) {
            Logger::warning('ormexport.getFields: entity has no exportable fields', [
                'orm_file' => $ormFile, 'data_class' => $map['data_class'],
            ]);
            return [];
        }
        $groups[] = [
            'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_ORMEXPORT_FIELDS_BASE') ?: 'Поля ORM-сущности',
            'ITEMS' => $items,
        ];

        // второй уровень: поля ссылочных сущностей (Reference), вложенность
        // без ограничений, максимум REF_BRANCH_LIMIT полей на ветку;
        // код поля 'REF.SUB.FIELD', выгрузка — select с алиасом 'REF_SUB_FIELD'
        if ($map['refs']) {
            $refItems = [];
            foreach ($map['refs'] as $ref) {
                $refItems[] = [
                    'ID' => $ref['path'],
                    'NAME' => $ref['title'] . ' [' . $ref['path'] . ']',
                ];
            }
            $groups[] = [
                'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_ORMEXPORT_FIELDS_REF')
                    ?: 'Поля ссылок (до ' . self::REF_BRANCH_LIMIT . ' на ветку)',
                'ITEMS' => $refItems,
            ];
        }
        return $groups;
    }

    /**
     * Карта полей сущности (с кешем на процесс): скалярные поля +
     * пути полей ссылок (вложенность Reference без ограничений,
     * максимум REF_BRANCH_LIMIT полей в каждой ветке первой ссылки).
     *
     * @param string $ormFile путь к файлу ORM-класса
     * @return array|null null — сущность не резолвится
     */
    protected function getFieldMap(string $ormFile): ?array
    {
        if (array_key_exists($ormFile, self::$fieldMaps)) {
            return self::$fieldMaps[$ormFile];
        }
        $dataClass = $this->getDataClass($ormFile);
        if (!$dataClass) {
            Logger::warning('ormexport.getFieldMap: no data class, fields are empty', [
                'orm_file' => $ormFile,
            ]);
            return self::$fieldMaps[$ormFile] = null;
        }
        try {
            $entity = $dataClass::getEntity();
        } catch (\Throwable $e) {
            Logger::error('ormexport.getFieldMap: entity failed', [
                'orm_file' => $ormFile, 'error' => $e->getMessage(),
            ]);
            return self::$fieldMaps[$ormFile] = null;
        }

        // первый уровень — все собственные скалярные поля
        $scalarItems = [];
        foreach ($entity->getFields() as $field) {
            if (!$field instanceof ScalarField) continue;
            $name = (string)$field->getName();
            if ($name === '') continue;
            $title = trim((string)$field->getTitle());
            if ($title === '') $title = $name;
            $scalarItems[] = ['name' => $name, 'title' => $title];
        }

        // ветки ссылок: вторая и далее вложенность — по бюджету на ветку
        $refs = [];
        $entityKey = (string)$entity->getName();
        foreach ($entity->getFields() as $field) {
            if (!$field instanceof Reference) continue;
            $refName = (string)$field->getName();
            if ($refName === '') continue;
            $title = trim((string)$field->getTitle());
            if ($title === '') $title = $refName;
            try {
                $refEntity = $field->getRefEntity();
            } catch (\Throwable $e) {
                continue;
            }
            if (!$refEntity) continue;
            $this->walkReference(
                $refEntity,
                $refName,
                $title,
                self::REF_BRANCH_LIMIT,
                [$entityKey, $refEntity->getName()],
                $refs
            );
        }

        self::$fieldMaps[$ormFile] = [
            'data_class' => $dataClass,
            'primary' => $this->getPrimaryField($dataClass),
            'scalars' => array_map(fn(array $i) => $i['name'], $scalarItems),
            'scalarItems' => array_map(
                fn(array $i) => ['ID' => $i['name'], 'NAME' => $i['title'] . ' [' . $i['name'] . ']'],
                $scalarItems
            ),
            'refs' => $refs,
        ];
        return self::$fieldMaps[$ormFile];
    }

    /**
     * Обход ссылочной ветки (рекурсивный, глубина не ограничена):
     * каждый скалярный метод ссылочной сущности добавляет путь
     * '<текущий путь>.<имя>' и уменьшает бюджет ветки; вложенные
     * Reference обходятся с тем же бюджетом (в ветке всего —
     * максимум REF_BRANCH_LIMIT полей связей). Циклы отсекаются
     * списком посещенных сущностей текущего пути.
     *
     * @param Entity  $entity  ссылочная сущность
     * @param string  $path    текущий путь ссылки ('A' или 'A.B')
     * @param string  $title   накопленный заголовок ('A' или 'A → B')
     * @param int     $budget  остаток полей в ветке
     * @param string[] $visited имена сущностей текущего пути (защита от циклов)
     * @param array   $refs    накапливаемый список [['path','title']]
     */
    protected function walkReference(Entity $entity, string $path, string $title, int $budget, array $visited, array &$refs): void
    {
        if ($budget <= 0) return;
        foreach ($entity->getFields() as $field) {
            if ($budget <= 0) return;
            if ($field instanceof ScalarField) {
                $name = (string)$field->getName();
                if ($name === '') continue;
                $subTitle = trim((string)$field->getTitle());
                if ($subTitle === '') $subTitle = $name;
                $refs[] = [
                    'path' => $path . '.' . $name,
                    'title' => $title . ' → ' . $subTitle,
                ];
                $budget--;
                continue;
            }
            if ($field instanceof Reference) {
                $refName = (string)$field->getName();
                if ($refName === '') continue;
                try {
                    $refEntity = $field->getRefEntity();
                } catch (\Throwable $e) {
                    continue;
                }
                if (!$refEntity) continue;
                $entityKey = (string)$refEntity->getName();
                if (in_array($entityKey, $visited, true)) continue;
                $subTitle = trim((string)$field->getTitle());
                if ($subTitle === '') $subTitle = $refName;
                $this->walkReference(
                    $refEntity,
                    $path . '.' . $refName,
                    $title . ' → ' . $subTitle,
                    $budget,
                    array_merge($visited, [$entityKey]),
                    $refs
                );
            }
        }
    }

    /**
     * Имя первичного поля сущности (обычно ID).
     *
     * @param string $dataClass класс таблицы
     * @return string
     */
    protected function getPrimaryField(string $dataClass): string
    {
        try {
            $primary = (array)$dataClass::getEntity()->getPrimary();
            $first = trim((string)reset($primary));
            if ($first !== '') return $first;
        } catch (\Throwable $e) {
        }
        return 'ID';
    }

    /**
     * Класс DataClass ORM-сущности из файла (с кешем на процесс).
     *
     * Имя класса достается из исходника PHP-файла: если класс не
     * объявлен — require_once файла (дальше подхватывает
     * битриксовый автозагрузчик).
     *
     * @param string $ormFile путь к файлу класса (от корня сайта)
     * @return string|null имя класса или null (файл не найден / класса нет)
     */
    protected function getDataClass(string $ormFile): ?string
    {
        $ormFile = trim(str_replace('\\', '/', (string)$ormFile));
        if ($ormFile === '' || strpos($ormFile, '..') !== false) {
            return null;
        }
        if (array_key_exists($ormFile, self::$dataClasses)) {
            return self::$dataClasses[$ormFile];
        }
        self::$dataClasses[$ormFile] = null;
        if (strtolower(pathinfo($ormFile, PATHINFO_EXTENSION)) !== 'php') {
            return null;
        }
        $absPath = $ormFile;
        $docRoot = rtrim(\Bitrix\Main\Application::getDocumentRoot(), '/\\');
        if (preg_match('#^[a-zA-Z]:[/\\\\]#', $absPath)) {
            // абсолютный путь Windows
        } else {
            // '/...' в настройках — путь от корня сайта (как хранится в
            // SETTINGS), а не файловый абсолютный путь: /bitrix/... это
            // <docroot>/bitrix/...
            $absPath = $docRoot . '/' . ltrim($absPath, '/');
        }
        if (!file_exists($absPath) || !is_file($absPath)) {
            Logger::warning('ormexport.getDataClass: file not found', [
                'orm_file' => $ormFile, 'abs_path' => $absPath,
            ]);
            return null;
        }
        // путь ограничивается доверенными каталогами модулей:
        // realpath + проверка префикса (защита от LFI произвольного .php)
        $real = realpath($absPath);
        if ($real !== false) {
            $real = str_replace('\\', '/', $real);
        }
        $allowedRoots = [];
        foreach (['/local/modules', '/bitrix/modules'] as $rel) {
            $rp = realpath($docRoot . $rel);
            if ($rp !== false) {
                $allowedRoots[] = str_replace('\\', '/', $rp) . '/';
            }
        }
        $allowed = false;
        foreach ($allowedRoots as $root) {
            if ($real !== false && str_starts_with($real, $root)) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed || strtolower(pathinfo((string)$real, PATHINFO_EXTENSION)) !== 'php') {
            Logger::warning('ormexport.getDataClass: path outside trusted module dirs', [
                'orm_file' => $ormFile, 'abs_path' => $absPath,
            ]);
            return null;
        }
        $absPath = $real;
        try {
            // класс достается из исходника PHP-файла: имя берется из кода,
            // если класс еще не объявлен — require_once файла
            // (дальше его подхватывает битриксовый автозагрузчик)
            $source = file_get_contents($absPath);
            if ($source === false || trim($source) === '') {
                Logger::error('ormexport.getDataClass: empty source', [
                    'orm_file' => $ormFile, 'abs_path' => $absPath,
                ]);
                return null;
            }
            $namespace = '';
            if (preg_match('/\bnamespace\s+([\w\\\\]+)\s*;/i', $source, $m)) {
                $namespace = trim($m[1]);
            }
            if (!preg_match_all('/\bclass\s+([A-Za-z_]\w*)/i', $source, $m)) {
                Logger::error('ormexport.getDataClass: class not found in source', [
                    'orm_file' => $ormFile, 'abs_path' => $absPath,
                ]);
                return null;
            }
            $prefix = ($namespace !== '' ? $namespace . '\\' : '');
            // класс уже объявлен (автозагрузчиком или ранее)?
            $dataClass = null;
            foreach (array_reverse($m[1]) as $className) {
                $fqcn = $prefix . $className;
                if (!class_exists($fqcn, false)) continue;
                try {
                    $ref = new \ReflectionClass($fqcn);
                    if ($ref->isAbstract()) continue;
                } catch (\Throwable $e) {
                    continue;
                }
                if (!self::isDataManagerClass($fqcn)) continue;
                $dataClass = $fqcn;
                break;
            }
            if (!$dataClass) {
                // класс не объявлен — подключаем файл
                require_once $absPath;
                foreach (array_reverse($m[1]) as $className) {
                    $fqcn = $prefix . $className;
                    if (!class_exists($fqcn, false)) continue;
                    try {
                        $ref = new \ReflectionClass($fqcn);
                        if ($ref->isAbstract()) continue;
                    } catch (\Throwable $e) {
                        continue;
                    }
                    if (!self::isDataManagerClass($fqcn)) continue;
                    $dataClass = $fqcn;
                    break;
                }
            }
            if (!$dataClass) {
                Logger::error('ormexport.getDataClass: DataManager class not found', [
                    'orm_file' => $ormFile, 'abs_path' => $absPath,
                    'classes' => array_map(
                        fn(string $cn) => $prefix . $cn,
                        $m[1]
                    ),
                ]);
                return null;
            }
            self::$dataClasses[$ormFile] = $dataClass;
            Logger::info('ormexport.getDataClass: resolved', [
                'orm_file' => $ormFile,
                'data_class' => self::$dataClasses[$ormFile],
                'abs_path' => $absPath,
            ]);
        } catch (\Throwable $e) {
            Logger::error('ormexport.getDataClass: failed', [
                'orm_file' => $ormFile, 'error' => $e->getMessage(),
            ]);
            self::$dataClasses[$ormFile] = null;
        }
        return self::$dataClasses[$ormFile];
    }

    /**
     * @inheritDoc
     */
    public function countElements(string $entityId, array $filter = []): int
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) return 0;
        try {
            return (int)$dataClass::getCount($this->prepareOrmFilter($entityId, $filter));
        } catch (\Throwable $e) {
            Logger::error('ormexport.countElements: failed', [
                'orm_file' => $entityId, 'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * @inheritDoc
     */
    public function getElements(string $entityId, $lastId, int $limit, array $select, array $filter = []): array
    {
        $map = $this->getFieldMap($entityId);
        if (!$map || $limit <= 0) {
            Logger::debug('ormexport.getElements: skip (map or limit)', ['limit' => $limit]);
            return [];
        }
        $primary = $map['primary'];
        $filter = $this->prepareOrmFilter($entityId, $filter, $lastId, $primary);
        Logger::debug('ormexport.getElements: start', [
            'orm_file' => $entityId, 'lastId' => $lastId, 'limit' => $limit,
            'select' => $select, 'filter' => $filter,
        ]);

        // select: скалярные поля — как есть, пути ссылок ('A.B.FIELD')
        // — с алиасом 'A_B_FIELD'; несуществующие поля отсекаются
        $allowedPaths = array_map(fn(array $r) => $r['path'], $map['refs']);
        $selectNorm = [];
        foreach ($select as $field) {
            $field = (string)$field;
            if ($field === '') continue;
            if (strpos($field, '.') !== false) {
                if (!in_array($field, $allowedPaths, true)) {
                    Logger::debug('ormexport.getElements: skip unknown reference path', ['field' => $field]);
                    continue;
                }
                $selectNorm[str_replace('.', '_', $field)] = $field;
                continue;
            }
            if (in_array($field, $map['scalars'], true)) {
                $selectNorm[] = $field;
            }
        }
        $select = array_values($selectNorm);
        if (!in_array($primary, $select, true)) {
            array_unshift($select, $primary);
        }

        $rows = [];
        try {
            $res = $map['data_class']::getList([
                'select' => $select,
                'filter' => $filter,
                'order' => [$primary => 'ASC'],
                'limit' => $limit,
            ]);
            while ($row = $res->fetch()) {
                $rows[] = $this->prepareRecord($row);
            }
        } catch (\Throwable $e) {
            Logger::error('ormexport.getElements: getList failed', [
                'orm_file' => $entityId,
                'error' => $e->getMessage(),
                'select' => $select, 'filter' => $filter,
            ]);
            throw $e;
        }
        Logger::debug('ormexport.getElements: done', ['rows' => count($rows)]);
        return $rows;
    }

    /**
     * @inheritDoc
     */
    public function getRecordId(array $record)
    {
        return $record['ID'] ?? reset($record);
    }

    /**
     * @inheritDoc
     */
    public function getFileFields(string $entityId): array
    {
        return [];
    }

    /**
     * Значение поля записи: путь ссылки 'A.B.FIELD' читается из записи
     * по алиасу 'A_B_FIELD'; остальное — как у инфоблока.
     *
     * @inheritDoc
     */
    public function extractFieldValue(array $record, string $field, string $delimiter = ', ', array $opts = []): string
    {
        if (strpos($field, '.') !== false) {
            $alias = str_replace('.', '_', $field);
            $value = $record[$alias] ?? ($record[$field] ?? '');
            if (is_array($value)) {
                return implode($delimiter !== '' ? $delimiter : ', ', array_map('strval', $value));
            }
            return (string)$value;
        }
        return parent::extractFieldValue($record, $field, $delimiter, $opts);
    }

    /**
     * Приведение записи ORM к виду экспорта: Date/DateTime → строка,
     * остальные значения — как есть (массивы множественных полей
     * склеиваются в extractFieldValue).
     *
     * @param array $row запись выборки DataClass
     * @return array
     */
    protected function prepareRecord(array $row): array
    {
        foreach ($row as $key => $value) {
            $row[$key] = $this->formatFieldValue($value);
        }
        return $row;
    }

    /**
     * Форматирование одиночного значения.
     */
    protected function formatFieldValue($value)
    {
        if ($value instanceof \Bitrix\Main\Type\Date) {
            return (string)$value;
        }
        return $value;
    }

    /**
     * Фильтр выборки записей: курсор >первичное + JSON-фильтр профиля.
     * IBLOCK_ID/CHECK_PERMISSIONS (как у инфоблока) не применяются.
     *
     * @param string $entityId путь к файлу ORM-класса
     * @param array $filter пользовательский фильтр (JSON-фильтр профиля)
     * @param string|int $lastId курсор выборки
     * @param string $primary имя первичного поля
     * @return array
     */
    protected function prepareOrmFilter(string $entityId, array $filter, $lastId = 0, string $primary = 'ID'): array
    {
        unset($filter['IBLOCK_ID'], $filter['CHECK_PERMISSIONS']);
        $result = $filter;
        $lastId = (int)$lastId;
        if ($lastId > 0) {
            $result['>' . $primary] = $lastId;
        }
        return $result;
    }
}
