<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Highloadblock\HighloadBlockTable;

use Awz\Allxls\Logger;

/**
 * Сервис-приемник импорта: Highload-блоки (модуль highloadblock, D7 ORM).
 *
 * В отличие от инфоблоков у HL-блока нет разделов, свойств и каталожных
 * полей — все данные лежат в пользовательских полях UF_* плоской таблицы.
 * Поиск/создание/обновление записей ведется по UF_* полям (и ID),
 * значения форматируются по типу поля (datetime/boolean/enum/file/привязки).
 *
 * Регистрация: bitrix/modules/awz.allxls/.settings.php (ключ 'awz.allxls.hlblock').
 * Подмена: событие onAwzAllxlsResolveService (Pimport::resolveService).
 */
class hlblock implements Base
{
    /** @var array кеш скомпилированных DataClass сущностей (HL_ID => класс) */
    private static array $dataClasses = [];

    /** @var array кеш метаданных UF_* полей (HL_ID => [FIELD_NAME => row]) */
    private static array $fieldsCache = [];

    /** @var array кеш значений списков (поле => [значение => ID enum]) */
    private static array $enumCache = [];

    /** @var array кеш привязок к элементам/разделам инфоблоков и HL-блокам */
    private static array $bindCache = [];

    /**
     * ID highload-блока из entityId (для HL-блоков entityId = ID блока).
     */
    public static function hlId(string $entityId): int
    {
        return (int)$entityId;
    }

    /**
     * Класс DataClass сущности HL-блока (с кешем на процесс).
     *
     * @return string|null имя класса или null (блок не найден / модуль не установлен)
     */
    protected function getDataClass(string $entityId): ?string
    {
        $hlId = self::hlId($entityId);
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
            Logger::error('Не удалось скомпилировать сущность highload-блока', [
                'entity_id' => $entityId,
                'error' => $e->getMessage(),
            ]);
            self::$dataClasses[$hlId] = null;
        }
        return self::$dataClasses[$hlId];
    }

    /**
     * Метаданные UF_* полей HL-блока (ENTITY_ID = HLBLOCK_<id>).
     *
     * @param string $entityId ID блока
     * @return array [FIELD_NAME => ['FIELD_NAME','USER_TYPE_NAME','MULTIPLE','EDIT_FORM_LABEL',...]]
     */
    public function getHlFields(string $entityId): array
    {
        $hlId = self::hlId($entityId);
        if ($hlId <= 0) return [];
        if (isset(self::$fieldsCache[$hlId])) {
            return self::$fieldsCache[$hlId];
        }
        $fields = [];
        $rs = \CUserTypeEntity::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            ['ENTITY_ID' => 'HLBLOCK_' . $hlId]
        );
        while ($row = $rs->Fetch()) {
            $fieldName = (string)($row['FIELD_NAME'] ?? '');
            if ($fieldName === '') continue;
            // b_user_field хранит тип в колонке USER_TYPE_ID ('string'/'datetime'/...)
            $row['USER_TYPE_NAME'] = (string)($row['USER_TYPE_ID'] ?? '');
            $row['MULTIPLE'] = (($row['MULTIPLE'] ?? 'N') === 'Y') ? 'Y' : 'N';
            $fields[$fieldName] = $row;
        }
        return self::$fieldsCache[$hlId] = $fields;
    }

    /**
     * Список UF_* полей для шага 3 (сопоставление колонок).
     * Используется ProfilesHelper::getFieldGroups при DEST_TYPE=hlblock.
     *
     * @param string $entityId ID блока
     * @return array [['ID' => 'UF_X', 'NAME' => 'Название [тип]', ...], ...]
     */
    public static function getProfileFieldItems(string $entityId): array
    {
        $items = [];
        try {
            $service = new self();
            $fields = $service->getHlFields($entityId);
        } catch (\Throwable $e) {
            return $items;
        }
        $typeTitles = [
            'string' => 'строка', 'text' => 'текст', 'html' => 'HTML',
            'integer' => 'число', 'double' => 'число (дробное)',
            'datetime' => 'дата/время', 'date' => 'дата',
            'boolean' => 'да/нет', 'enum' => 'список',
            'file' => 'файл', 'video' => 'видео',
            'iblock_element' => 'элемент инфоблока', 'iblock_section' => 'раздел инфоблока',
            'hlblock' => 'запись highload-блока', 'employee' => 'пользователь',
        ];
        foreach ($fields as $fieldName => $field) {
            $label = trim((string)($field['EDIT_FORM_LABEL'] ?? ''));
            if ($label === '') $label = $fieldName;
            $userType = (string)($field['USER_TYPE_NAME'] ?? '');
            $typeTitle = $typeTitles[$userType] ?? ($userType !== '' ? $userType : 'строка');
            $title = $label . ' [' . $fieldName . ', ' . $typeTitle . (($field['MULTIPLE'] ?? 'N') === 'Y' ? ', множ.' : '') . ']';
            $items[] = [
                'ID' => $fieldName,
                'NAME' => $title,
            ];
        }
        return $items;
    }

    /**
     * @inheritDoc
     */
    public function findElement(string $entityId, array $filter, array $select = ['*'])
    {
        if (empty($filter)) return null;
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) return null;
        try {
            $row = $dataClass::getList([
                'select' => $select,
                'filter' => $filter,
                'limit' => 1,
            ])->fetch();
        } catch (\Throwable $e) {
            Logger::error('Ошибка поиска записи highload-блока', [
                'entity_id' => $entityId,
                'filter' => $filter,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
        return $row ? $row : null;
    }

    /**
     * @inheritDoc
     */
    public function addElement(string $entityId, array $fields): int
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) {
            throw new \RuntimeException('Highload-блок не найден (ID='.(string)$entityId.')');
        }
        $this->loadFieldsMeta($entityId);
        $fields = $this->prepareFields($fields);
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

    /**
     * @inheritDoc
     */
    public function updateElement(string $entityId, string $id, array $fields): bool
    {
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) {
            throw new \RuntimeException('Highload-блок не найден (ID='.(string)$entityId.')');
        }
        $this->loadFieldsMeta($entityId);
        $fields = $this->prepareFields($fields);
        // обновление вхолостую не нужно: полей нет — запись не трогаем
        // (Update без полей зря дергает события ORM)
        $hasFields = false;
        foreach ($fields as $fieldValue) {
            $hasFields = true;
            break;
        }
        if (!$hasFields) return true;
        try {
            $result = $dataClass::update((int)$id, $fields);
        } catch (\Throwable $e) {
            throw new \RuntimeException($e->getMessage());
        }
        if (!$result->isSuccess()) {
            throw new \RuntimeException(implode('; ', $result->getErrorMessages()));
        }
        return true;
    }

    /**
     * @inheritDoc
     *
     * У записей HL-блока нет даты изменения (TIMESTAMP_X) — трогать нечего,
     * опция «обновлять дату у неизмененных элементов» здесь не действует.
     */
    public function touchElement(string $entityId, int $id, string $mode = 'update'): bool
    {
        return true;
    }

    /**
     * @inheritDoc
     */
    public function touchElements(string $entityId, array $ids): int
    {
        return count($ids);
    }

    /**
     * @inheritDoc
     */
    public function deleteElement(string $entityId, int $id): bool
    {
        if ($id <= 0) return false;
        $dataClass = $this->getDataClass($entityId);
        if (!$dataClass) return false;
        try {
            $result = $dataClass::delete($id);
        } catch (\Throwable $e) {
            Logger::warning('Не удалось удалить запись по правилу импорта', [
                'entity_id' => $entityId,
                'element_id' => $id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
        if (!$result->isSuccess()) {
            Logger::warning('Не удалось удалить запись по правилу импорта', [
                'entity_id' => $entityId,
                'element_id' => $id,
                'error' => implode('; ', $result->getErrorMessages()),
            ]);
            return false;
        }
        return true;
    }

    /**
     * @inheritDoc
     */
    public function buildFilter(string $entityId, array $item, array $sheetConfig, int $iblockId = 0): array
    {
        $filter = [];

        $columns = is_array($sheetConfig['COLUMNS'] ?? null) ? $sheetConfig['COLUMNS'] : [];
        foreach ($columns as $key => $col) {
            if (($col['INCLUDE'] ?? 'Y') === 'N') continue;

            $maps = is_array($col['MAPS'] ?? null) ? $col['MAPS'] : [];
            $mapSettings = is_array($col['MAP_SETTINGS'] ?? null) ? $col['MAP_SETTINGS'] : [];

            foreach ($maps as $mapIdx => $field) {
                $field = trim((string)$field);
                if ($field === '' || !array_key_exists($field, $item)) continue;

                $settings = is_array($mapSettings[$mapIdx] ?? null) ? $mapSettings[$mapIdx] : [];
                $search = $this->getColumnSearch($entityId, [
                    'SEARCH_USE' => $col['SEARCH_USE'] ?? 'N',
                    'SEARCH_MODE' => $col['SEARCH_MODE'] ?? 'eq',
                    'MAP_SETTINGS' => [$settings],
                ]);
                if ($search === null) continue;

                $value = (string)$item[$field];
                if ($value === '') continue;

                $condition = $this->getFieldCondition($field, $search['MODE']);
                if ($condition === '') continue;

                $filter[$condition] = $this->prepareValue($value, $search['MODE']);
            }
        }
        // свойство сущности в фильтр не добавляется: у каждого HL-блока
        // своя таблица, поиск идет строго внутри выбранного блока

        return $filter;
    }

    /**
     * Условие фильтра D7 для поля согласно режиму поиска.
     *
     * @param string $field поле (UF_X, ID)
     * @param string $mode режим поиска (eq/begin/end/contains)
     * @return string ключ условия фильтра ('=UF_X', '%UF_X', ...)
     */
    protected function getFieldCondition(string $field, string $mode): string
    {
        switch ($mode) {
            case 'eq':
                return '=' . $field;
            case 'begin':
            case 'end':
            case 'contains':
                // поиск по подстроке через LIKE-маску в значении
                return '%' . $field;
        }
        return '';
    }

    /**
     * Подготовка значения под режим поиска (маска %).
     */
    protected function prepareValue(string $value, string $mode): string
    {
        switch ($mode) {
            case 'begin':
                return $value . '%';
            case 'end':
                return '%' . $value;
            case 'contains':
                return '%' . $value . '%';
            default:
                return $value;
        }
    }

    /** @var array статический кеш результатов getColumnSearch */
    private static array $columnSearchCache = [];

    /**
     * @inheritDoc
     */
    public function getColumnSearch(string $entityId, array $col): ?array
    {
        $cacheKey = md5(serialize([
            $entityId,
            $col['SEARCH_USE'] ?? 'N',
            $col['SEARCH_MODE'] ?? 'eq',
            is_array($col['MAP_SETTINGS'] ?? null) ? $col['MAP_SETTINGS'] : [],
        ]));

        if (array_key_exists($cacheKey, self::$columnSearchCache)) {
            return self::$columnSearchCache[$cacheKey];
        }

        $result = null;
        if (($col['SEARCH_USE'] ?? 'N') === 'Y') {
            $result = [
                'USE' => true,
                'MODE' => $this->normalizeMode((string)($col['SEARCH_MODE'] ?? 'eq')),
            ];
        } else {
            $mapSettings = is_array($col['MAP_SETTINGS'] ?? null) ? $col['MAP_SETTINGS'] : [];
            foreach ($mapSettings as $settings) {
                if (!is_array($settings)) continue;
                if (($settings['SEARCH_USE'] ?? 'N') === 'Y') {
                    $result = [
                        'USE' => true,
                        'MODE' => $this->normalizeMode((string)($settings['SEARCH_MODE'] ?? 'eq')),
                    ];
                    break;
                }
            }
        }

        self::$columnSearchCache[$cacheKey] = $result;

        return $result;
    }

    /**
     * Допустимые режимы поиска.
     */
    protected function normalizeMode(string $mode): string
    {
        return in_array($mode, ['eq', 'begin', 'end', 'contains'], true) ? $mode : 'eq';
    }

    /**
     * @inheritDoc
     */
    public function getFoundElementMacros(array $element, array $settings = []): array
    {
        if (empty($element)) {
            return [];
        }
        $mappedField = '';
        $maps = $settings['MAPS'] ?? [];
        if (is_string($maps)) {
            $maps = $maps !== '' ? [$maps] : [];
        }
        if (is_array($maps) && isset($maps[0]) && is_string($maps[0])) {
            $mappedField = $maps[0];
        }
        $result = [];
        foreach ($element as $key => $value) {
            if (is_object($value)) continue;
            if (is_array($value)) {
                $value = implode(',', array_map(
                    static fn($v) => is_scalar($v) ? (string)$v : json_encode($v),
                    $value
                ));
            }
            $macro = '#ELEMENT_' . strtoupper(preg_replace('/[^a-z0-9]/i', '_', (string)$key)) . '#';
            $desc = 'Значение найденной записи: ' . $key;
            if ($key === $mappedField) {
                $desc .= ' (поле поиска)';
            }
            $result[$macro] = $desc;
        }
        return $result;
    }

    /**
     * @inheritDoc
     *
     * У HL-блоков нет кеша инфоблока/финишных свойств — блок опций не показывается.
     */
    public function getFinishOptionsHtml(array $settings): string
    {
        return '';
    }

    /**
     * Подготовка массива загрузки: остаются только UF_* поля, значения
     * форматируются по типу поля. Служебные ключи (SYSTEM_*, *_BIND,
     * *_MULTI, *_DELIM, *_CREATE_ENUM) и ID исключаются.
     *
     * @param array $fields массив загрузки (алиас поля => значение)
     * @return array массив для DataClass::add/update
     */
    protected function prepareFields(array $fields): array
    {
        $result = [];
        foreach ($fields as $field => $value) {
            if (!is_string($field) || $field === '') continue;
            if (str_starts_with($field, 'SYSTEM_')) continue;
            if (str_ends_with($field, '_BIND') || str_ends_with($field, '_MULTI')
                || str_ends_with($field, '_DELIM') || str_ends_with($field, '_CREATE_ENUM')) {
                continue;
            }
            if ($field === 'ID') continue;
            if (!str_starts_with($field, 'UF_')) continue;
            $result[$field] = $this->formatFieldValue($field, $value);
        }
        return $result;
    }

    /**
     * Форматирование значения UF_* поля по его типу.
     *
     * @param string $field имя поля (UF_X)
     * @param mixed $value значение из файла импорта (строка или массив)
     * @return mixed значение для DataClass::add/update
     */
    protected function formatFieldValue(string $field, $value)
    {
        $meta = $this->getFieldMeta($field);
        $userType = (string)($meta['USER_TYPE_NAME'] ?? '');
        $isMultiple = (($meta['MULTIPLE'] ?? 'N') === 'Y');

        // множественное поле: скаляр оборачивается в массив (кроме маркера
        // удаления файла); одиночное поле: массив из одного элемента —
        // первое значение
        if ($isMultiple) {
            if (is_string($value) || is_numeric($value)) {
                $value = ($value === '') ? [] : [$value];
            } elseif ($value === null) {
                $value = [];
            } elseif (is_scalar($value)) {
                $value = [$value];
            }
        } elseif (is_array($value)) {
            $first = null;
            foreach ($value as $v) {
                if ($v !== null && $v !== '') {
                    $first = $v;
                    break;
                }
            }
            $value = $first;
        }

        if (is_array($value)) {
            $formatted = [];
            foreach ($value as $v) {
                $f = $this->formatSingleValue($field, $meta, $userType, $v);
                if ($f !== null) $formatted[] = $f;
            }
            return $formatted;
        }

        $formatted = $this->formatSingleValue($field, $meta, $userType, $value);
        return $formatted;
    }

    /**
     * Метаданные одного поля (для formatFieldValue).
     */
    protected function getFieldMeta(string $field): array
    {
        static $metaCache = [];
        $key = $field;
        if (array_key_exists($key, $metaCache)) {
            return $metaCache[$key];
        }
        // entityId на момент вызова неизвестен: метаданные ищутся по всем
        // скомпилированным блокам (сервис работает с одним блоком за прогон)
        $meta = [];
        foreach (self::$fieldsCache as $fields) {
            if (isset($fields[$field])) {
                $meta = $fields[$field];
                break;
            }
        }
        return $metaCache[$key] = $meta;
    }

    /**
     * Кеш метаданных полей текущего блока (вызывается до форматирования значений).
     */
    protected function loadFieldsMeta(string $entityId): void
    {
        $this->getHlFields($entityId);
    }

    /**
     * Форматирование одиночного значения по типу поля.
     *
     * @return mixed|null null — значение пропускается
     */
    protected function formatSingleValue(string $field, array $meta, string $userType, $value)
    {
        if ($value === null) return null;
        if (is_string($value) && trim($value) === '') return null;

        switch ($userType) {
            case 'datetime':
                return $this->makeDateTime($value);
            case 'date':
                $dt = $this->makeDateTime($value);
                if ($dt instanceof DateTime) {
                    return new Date($dt->format('d.m.Y'), 'd.m.Y');
                }
                return null;
            case 'boolean':
                return $this->resolveEnumValue($meta, $this->toBool($value) ? 'Y' : 'N');
            case 'enum':
                return $this->resolveEnumValue($meta, $value);
            case 'file':
                return $this->makeFileValue($value);
            case 'iblock_element':
                return $this->resolveIblockElement($meta, $value);
            case 'iblock_section':
                return $this->resolveIblockSection($meta, $value);
            case 'hlblock':
                return $this->resolveHlRecord($meta, $value);
            case 'employee':
                return $this->resolveUser($value);
            default:
                // string/text/integer/double и неизвестные типы: скаляр как есть
                return is_scalar($value) ? (string)$value : null;
        }
    }

    /**
     * Разбор даты/времени: timestamp, d.m.Y[ H:i[:s]], Y-m-d[TH:i[:s]].
     */
    protected function makeDateTime($value): ?DateTime
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        if (preg_match('/^\d{10}$/', $value)) {
            return DateTime::createFromTimestamp((int)$value);
        }
        $formats = ['d.m.Y H:i:s', 'd.m.Y H:i', 'd.m.Y', 'Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'];
        foreach ($formats as $format) {
            try {
                $dt = new DateTime($value, $format, null);
                return $dt;
            } catch (\Throwable $e) {
                // пробуем следующий формат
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
     * Значение да/нет из строки файла: Y/1/yes/да/true -> Y, иначе N.
     */
    protected function toBool($value): bool
    {
        $v = mb_strtolower(trim((string)$value));
        return in_array($v, ['y', '1', 'yes', 'да', 'true', 'д'], true);
    }

    /**
     * Значение списка (enum): ID значения (число) или текст VALUE -> ID.
     *
     * @param array $meta метаданные поля
     * @param mixed $value значение из файла
     * @return int|null ID значения или null (не найдено)
     */
    protected function resolveEnumValue(array $meta, $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        $fieldId = (int)($meta['ID'] ?? 0);
        if ($fieldId <= 0) return is_numeric($value) ? (int)$value : null;

        if (!isset(self::$enumCache[$fieldId])) {
            $map = [];
            $rs = \CUserFieldEnum::GetList([], ['USER_FIELD_ID' => $fieldId]);
            while ($row = $rs->Fetch()) {
                $map[trim((string)$row['ID'])] = (int)$row['ID'];
                $map[mb_strtolower(trim((string)$row['VALUE']))] = (int)$row['ID'];
            }
            self::$enumCache[$fieldId] = $map;
        }
        $map = self::$enumCache[$fieldId];
        $lower = mb_strtolower($value);
        if (isset($map[$lower])) return $map[$lower];
        if (isset($map[$value])) return $map[$value];
        if (is_numeric($value)) {
            // числовое значение, которого нет в списке: передаем как есть —
            // ядро вернет ошибку валидации в данных строки
            return (int)$value;
        }
        return null;
    }

    /**
     * Файловое поле: путь/URL -> CFile::MakeFileArray; 'false' — удалить.
     *
     * Источник из фида проверяется перед MakeFileArray:
     *  - URL: только http/https, хост должен резолвиться в публичный IP
     *    (запрещены loopback/приватные/link-local — защита от SSRF);
     *  - локальный путь: только файлы внутри <docroot>/upload
     *    (защита от чтения произвольных файлов сервера в b_file);
     *  - прочие схемы (ftp://, file://, phar:// и т.п.) — запрещены.
     *
     * @return mixed|null массив для UF-файла или null (значение не трогается)
     */
    protected function makeFileValue($value)
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        if (mb_strtolower($value) === 'false' || mb_strtolower($value) === 'del') {
            return ['del' => 'Y'];
        }
        if (!$this->isAllowedFileSource($value)) {
            Logger::warning('Файловое значение пропущено: недопустимый путь/URL', [
                'value' => $value,
            ]);
            return null;
        }
        try {
            $fileArray = \CFile::MakeFileArray($value);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($fileArray) || empty($fileArray['name']) && empty($fileArray['tmp_name'])) {
            return null;
        }
        return $fileArray;
    }

    /**
     * Проверка источника файла из фида (URL или локальный путь).
     *
     * @param string $value
     * @return bool
     */
    protected function isAllowedFileSource(string $value): bool
    {
        $value = trim($value);
        if ($value === '') return false;
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $value)) {
            $p = parse_url($value);
            if (!$p || empty($p['scheme']) || empty($p['host'])) {
                return false;
            }
            if (!in_array(strtolower((string)$p['scheme']), ['http', 'https'], true)) {
                return false;
            }
            $host = (string)$p['host'];
            $ips = [];
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ips[] = $host;
            } else {
                $records = @dns_get_record($host, DNS_A | DNS_AAAA);
                if (is_array($records)) {
                    foreach ($records as $rec) {
                        if (!empty($rec['ip'])) $ips[] = (string)$rec['ip'];
                        if (!empty($rec['ipv6'])) $ips[] = (string)$rec['ipv6'];
                    }
                }
                if (!$ips) {
                    $ip = @gethostbyname($host);
                    if ($ip !== $host) {
                        $ips[] = $ip;
                    }
                }
            }
            if (!$ips) {
                return false;
            }
            foreach ($ips as $ip) {
                if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_NO_PRIV_RANGE)) {
                    return false;
                }
            }
            return true;
        }
        // локальный путь: только внутри /upload документа-корня
        $root = rtrim(str_replace('\\', '/', (string)\Bitrix\Main\Application::getDocumentRoot()), '/');
        $abs = str_replace('\\', '/', $value);
        if ($abs === '' || $abs[0] !== '/') {
            $abs = $root . '/' . ltrim($abs, '/');
        }
        $real = realpath($abs);
        if ($real === false) {
            return false;
        }
        $real = str_replace('\\', '/', $real);
        return str_starts_with($real, $root . '/upload/');
    }

    /**
     * Привязка к элементу инфоблока: ID / XML_ID / CODE / NAME -> ID.
     * IBLOCK_ID берется из настроек поля (SETTINGS['IBLOCK_ID']).
     */
    protected function resolveIblockElement(array $meta, $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '' || !Loader::includeModule('iblock')) return null;
        if (preg_match('/^\d+$/', $value)) return (int)$value;

        $settings = (array)($meta['SETTINGS'] ?? []);
        $iblockId = (int)($settings['IBLOCK_ID'] ?? 0);
        if ($iblockId <= 0) return null;

        $cacheKey = 'E' . $iblockId . '|' . $value;
        if (!array_key_exists($cacheKey, self::$bindCache)) {
            self::$bindCache[$cacheKey] = 0;
            // точный поиск по XML_ID, затем CODE, затем NAME
            foreach ([['XML_ID' => $value], ['CODE' => $value], ['NAME' => $value]] as $sub) {
                $row = \CIBlockElement::GetList(
                    [],
                    array_merge(['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'], $sub),
                    false,
                    ['nTopCount' => 1],
                    ['ID']
                )->fetch();
                if ($row) {
                    self::$bindCache[$cacheKey] = (int)$row['ID'];
                    break;
                }
            }
        }
        $id = (int)self::$bindCache[$cacheKey];
        return $id > 0 ? $id : null;
    }

    /**
     * Привязка к разделу инфоблока: ID / XML_ID / CODE / NAME -> ID.
     */
    protected function resolveIblockSection(array $meta, $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '' || !Loader::includeModule('iblock')) return null;
        if (preg_match('/^\d+$/', $value)) return (int)$value;

        $settings = (array)($meta['SETTINGS'] ?? []);
        $iblockId = (int)($settings['IBLOCK_ID'] ?? 0);
        if ($iblockId <= 0) return null;

        $cacheKey = 'S' . $iblockId . '|' . $value;
        if (!array_key_exists($cacheKey, self::$bindCache)) {
            self::$bindCache[$cacheKey] = 0;
            foreach ([['XML_ID' => $value], ['CODE' => $value], ['NAME' => $value]] as $sub) {
                $row = \CIBlockSection::GetList(
                    [],
                    array_merge(['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'], $sub),
                    false,
                    ['ID']
                )->fetch();
                if ($row) {
                    self::$bindCache[$cacheKey] = (int)$row['ID'];
                    break;
                }
            }
        }
        $id = (int)self::$bindCache[$cacheKey];
        return $id > 0 ? $id : null;
    }

    /**
     * Привязка к записи другого HL-блока: ID / UF_XML_ID / UF_NAME -> ID.
     */
    protected function resolveHlRecord(array $meta, $value): ?int
    {
        $value = trim((string)$value);
        if ($value === '' || !Loader::includeModule('highloadblock')) return null;
        if (preg_match('/^\d+$/', $value)) return (int)$value;

        $settings = (array)($meta['SETTINGS'] ?? []);
        $targetHlId = (int)($settings['HLBLOCK_ID'] ?? 0);
        if ($targetHlId <= 0) return null;

        $cacheKey = 'H' . $targetHlId . '|' . $value;
        if (!array_key_exists($cacheKey, self::$bindCache)) {
            self::$bindCache[$cacheKey] = 0;
            try {
                $hlblock = HighloadBlockTable::getById($targetHlId)->fetch();
                if ($hlblock) {
                    $dataClass = HighloadBlockTable::compileEntity($hlblock)->getDataClass();
                    foreach ([['=UF_XML_ID' => $value], ['=UF_NAME' => $value]] as $sub) {
                        $row = $dataClass::getList(['select' => ['ID'], 'filter' => $sub, 'limit' => 1])->fetch();
                        if ($row) {
                            self::$bindCache[$cacheKey] = (int)$row['ID'];
                            break;
                        }
                    }
                }
            } catch (\Throwable $e) {
                // привязка не найдена — значение не трогается
            }
        }
        $id = (int)self::$bindCache[$cacheKey];
        return $id > 0 ? $id : null;
    }

    /**
     * Привязка к пользователю (employee): ID / логин / email -> ID.
     */
    protected function resolveUser($value): ?int
    {
        $value = trim((string)$value);
        if ($value === '') return null;
        if (preg_match('/^\d+$/', $value)) return (int)$value;

        $cacheKey = 'U|' . $value;
        if (!array_key_exists($cacheKey, self::$bindCache)) {
            self::$bindCache[$cacheKey] = 0;
            $byLogin = \CUser::GetByLogin($value)->Fetch();
            if ($byLogin) {
                self::$bindCache[$cacheKey] = (int)$byLogin['ID'];
            }
        }
        $id = (int)self::$bindCache[$cacheKey];
        return $id > 0 ? $id : null;
    }
}
