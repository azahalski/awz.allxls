<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;

use Awz\Allxls\Helper\ProfilesHelper;
use Awz\Allxls\Logger;

/**
 * Сервис-источник экспорта: элементы инфоблока.
 *
 * Читает порции элементов инфоблока для пошаговой выгрузки (Pexport).
 * Получается через ServiceLocator:
 *  \Bitrix\Main\DI\ServiceLocator::getInstance()->get('awz.allxls.iblockexport')
 */
class iblockexport implements ExportBase
{
    /** @var array мета свойств инфоблока на процесс: ID => [KEY, TYPE, MULTIPLE] */
    protected array $propMeta = [];

    /** @var array значения enum свойств на процесс: ID(enum) => текст */
    protected array $enumCache = [];

    /** @var array мета свойств-привязок: код свойства => LINK_IBLOCK_ID */
    protected static array $linkedPropsMeta = [];

    /**
     * Загрузка мета-данных нужных свойств инфоблока (по колонкам выгрузки)
     * + значений enum для списков (L). «Сырые» значения свойств берутся
     * из таблицы b_iblock_element_property (только нужные свойства),
     * конвертация по типу — здесь.
     *
     * @param int $iblockId
     * @param array $select поля выборки (PROPERTY_<КОД|ID>)
     * @return array map: propId => ['KEY' => PROPERTY_<код>, 'TYPE', 'MULTIPLE']
     */
    protected function buildPropMeta(int $iblockId, array $select): array
    {
        $this->propMeta = [];
        $this->enumCache = [];
        if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
            return [];
        }
        // нужны только PROPERTY_*-поля из выборки
        $codes = [];
        foreach ($select as $fieldCode) {
            if (preg_match('/^PROPERTY_([^.]+)$/', (string)$fieldCode, $m)) {
                $codes[] = $m[1];
            }
        }
        if (!$codes) {
            return [];
        }

        // мета свойств: код/ID → тип, множественность, ключ записи
        $supported = [
            \Bitrix\Iblock\PropertyTable::TYPE_STRING, \Bitrix\Iblock\PropertyTable::TYPE_NUMBER,
            \Bitrix\Iblock\PropertyTable::TYPE_LIST, \Bitrix\Iblock\PropertyTable::CHECKBOX,
            \Bitrix\Iblock\PropertyTable::LISTBOX, \Bitrix\Iblock\PropertyTable::TYPE_ELEMENT,
            \Bitrix\Iblock\PropertyTable::TYPE_SECTION, \Bitrix\Iblock\PropertyTable::TYPE_FILE
        ];
        $res = \Bitrix\Iblock\PropertyTable::getList([
            'select' => ['ID', 'CODE', 'PROPERTY_TYPE', 'MULTIPLE'],
            'filter' => ['=IBLOCK_ID' => $iblockId, '=ACTIVE' => 'Y'],
        ]);
        $listPropIds = [];
        $linkedMeta = [];
        while ($prop = $res->fetch()) {
            $codeKey = (string)$prop['CODE'] !== '' ? (string)$prop['CODE'] : (string)$prop['ID'];
            if (!in_array($codeKey, $codes, true) && !in_array((string)$prop['ID'], $codes, true)) {
                continue;
            }
            if (!in_array($prop['PROPERTY_TYPE'], $supported, true)) {
                continue;
            }
            $this->propMeta[(int)$prop['ID']] = [
                'KEY' => 'PROPERTY_'.$codeKey,
                'TYPE' => (string)$prop['PROPERTY_TYPE'],
                'MULTIPLE' => (string)$prop['MULTIPLE'] === 'Y',
            ];
            if ($prop['PROPERTY_TYPE'] === \Bitrix\Iblock\PropertyTable::TYPE_LIST
                || $prop['PROPERTY_TYPE'] === \Bitrix\Iblock\PropertyTable::LISTBOX) {
                $listPropIds[] = (int)$prop['ID'];
            }
            if ($prop['PROPERTY_TYPE'] === \Bitrix\Iblock\PropertyTable::TYPE_ELEMENT) {
                $linkedMeta[$codeKey] = (int)($prop['LINK_IBLOCK_ID'] ?? 0);
            }
        }
        if (!$this->propMeta) {
            return [];
        }

        // значения enum списков: для L-свойств VALUE в таблице значений — ID enum,
        // в выводе (как GetProperties) — текст значения
        if ($listPropIds) {
            $conn = \Bitrix\Main\Application::getConnection();
            $in = implode(',', array_map('intval', $listPropIds));
            $rs = $conn->query(
                "SELECT ID, IBLOCK_PROPERTY_ID, VALUE FROM b_iblock_property_enum WHERE IBLOCK_PROPERTY_ID IN (".$in.")"
            );
            while ($row = $rs->fetch()) {
                $this->enumCache[(int)$row['ID']] = (string)$row['VALUE'];
            }
        }
        self::$linkedPropsMeta = array_merge(self::$linkedPropsMeta, $linkedMeta);
        return $this->propMeta;
    }

    /**
     * Значения свойств для порции элементов: ОДИН запрос
     * b_iblock_element_property по ID элементов порции (IN) — без JOIN
     * в GetList (join на каждое свойство замедлял выборку в разы).
     * Конвертация по типам: enum списков (L) → текст (как GetProperties),
     * E/S/G/F — ID, множественные — массив, одиночные — скаляр.
     *
     * @param array $rows строки порции (заполняется PROPERTY_<ключ>)
     */
    protected function loadBatchProperties(array &$rows): void
    {
        if (!$rows || !$this->propMeta) {
            return;
        }
        // инициализация значений (нет значения у элемента → пусто)
        foreach ($this->propMeta as $meta) {
            $empty = $meta['MULTIPLE'] ? [] : '';
            foreach ($rows as $i => $fields) {
                $rows[$i][$meta['KEY']] = $empty;
            }
        }
        $elementIds = [];
        foreach ($rows as $fields) {
            $elementId = (int)($fields['ID'] ?? 0);
            if ($elementId > 0) $elementIds[] = $elementId;
        }
        if (!$elementIds) {
            return;
        }
        $idsIn = implode(',', array_map('intval', array_unique($elementIds)));
        $propsIn = implode(',', array_map('intval', array_keys($this->propMeta)));
        $conn = \Bitrix\Main\Application::getConnection();
        $rs = $conn->query(
            "SELECT IBLOCK_ELEMENT_ID, IBLOCK_PROPERTY_ID, VALUE FROM b_iblock_element_property"
            ." WHERE IBLOCK_ELEMENT_ID IN (".$idsIn.") AND IBLOCK_PROPERTY_ID IN (".$propsIn.")"
        );
        // индекс строк: ID элемента → индекс в $rows
        $rowIndex = [];
        foreach ($rows as $i => $fields) {
            $rowIndex[(int)($fields['ID'] ?? 0)] = $i;
        }
        while ($row = $rs->fetch()) {
            $elementId = (int)$row['IBLOCK_ELEMENT_ID'];
            $propId = (int)$row['IBLOCK_PROPERTY_ID'];
            if (!isset($this->propMeta[$propId], $rowIndex[$elementId])) continue;
            $meta = $this->propMeta[$propId];
            $value = $this->resolveEnumValue($meta['TYPE'], (string)$row['VALUE']);
            if ($value === '') continue;
            $key = $meta['KEY'];
            if ($meta['MULTIPLE']) {
                $rows[$rowIndex[$elementId]][$key][] = $value;
            } else {
                $rows[$rowIndex[$elementId]][$key] = $value;
            }
        }
    }

    /**
     * Текстовые поля (TEXT/LONGTEXT: PREVIEW_TEXT/DETAIL_TEXT и их типы) —
     * одним запросом ElementTable по ID порции (без DISTINCT в выборке
     * элементов: DISTINCT с TEXT/BLOB вынуждает MySQL строить дисковую
     * временную таблицу — запрос на 100 строк десятки секунд).
     *
     * @param array $rows строки порции (заполняются текстовые поля)
     * @param array $fieldCodes коды текстовых полей (PREVIEW_TEXT, ...)
     */
    protected function loadBatchTexts(array &$rows, array $fieldCodes): void
    {
        if (!$rows || !$fieldCodes) {
            return;
        }
        $ids = [];
        foreach ($rows as $fields) {
            $elementId = (int)($fields['ID'] ?? 0);
            if ($elementId > 0) $ids[] = $elementId;
        }
        if (!$ids) {
            return;
        }
        foreach ($fieldCodes as $code) {
            foreach ($rows as $i => $fields) {
                $rows[$i][$code] = '';
            }
        }
        $res = \Bitrix\Iblock\ElementTable::getList([
            'select' => array_values(array_merge(['ID'], $fieldCodes)),
            'filter' => ['=ID' => array_values(array_unique($ids))],
        ]);
        $rowIndex = [];
        foreach ($rows as $i => $fields) {
            $rowIndex[(int)($fields['ID'] ?? 0)] = $i;
        }
        while ($row = $res->fetch()) {
            $elementId = (int)($row['ID'] ?? 0);
            if (!isset($rowIndex[$elementId])) continue;
            foreach ($fieldCodes as $code) {
                $rows[$rowIndex[$elementId]][$code] = (string)($row[$code] ?? '');
            }
        }
    }

    /**
     * Enum-свойства (L): ID значения enum из таблицы значений → текст
     * (как GetProperties). Остальные типы — без изменений.
     */
    protected function resolveEnumValue(string $type, string $value): string

    {
        if ($value === '') return '';
        if ($type === \Bitrix\Iblock\PropertyTable::TYPE_LIST
            || $type === \Bitrix\Iblock\PropertyTable::LISTBOX) {
            return $this->enumCache[(int)$value] ?? '';
        }
        return $value;
    }

    /**
     * @inheritDoc
     */
    public function getFields(string $entityId): array
    {
        // список полей экспорта формирует сам сервис (не общий хелпер):
        // группы полей инфоблока — поля элемента + свойства + цены/каталог
        return $this->buildFieldGroups((int)$entityId);
    }

    /**
     * Группы полей инфоблока: поля элемента (включая виртуальные поля
     * разделов), свойства инфоблока поддерживаемых типов, цены и
     * каталожные поля (модуль catalog). Используется и импортным
     * мастером (ProfilesHelper::getFieldGroups делегирует сюда).
     *
     * @param int $iblockId ID инфоблока
     * @return array
     */
    public function buildFieldGroups(int $iblockId): array
    {
        $groups = [];
        if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
            return $groups;
        }

        // базовые поля элемента
        $groups[] = [
            'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_BASE') ?: 'Поля',
            'ITEMS' => [
                ['ID' => 'ID', 'NAME' => 'Идентификатор'],
                ['ID' => 'XML_ID', 'NAME' => 'Внешний код'],
                ['ID' => 'NAME', 'NAME' => 'Название'],
                ['ID' => 'ACTIVE', 'NAME' => 'Активность'],
                ['ID' => 'CODE', 'NAME' => 'Символьный код'],
                ['ID' => 'SORT', 'NAME' => 'Сортировка'],
                ['ID' => 'PREVIEW_TEXT', 'NAME' => 'Описание для анонса'],
                ['ID' => 'PREVIEW_TEXT_TYPE', 'NAME' => 'Тип описания для анонса (text/html)'],
                ['ID' => 'DETAIL_TEXT', 'NAME' => 'Детальное описание'],
                ['ID' => 'DETAIL_TEXT_TYPE', 'NAME' => 'Тип детального описания (text/html)'],
                ['ID' => 'DETAIL_PAGE_URL', 'NAME' => 'Ссылка на детальный элемент'],
                ['ID' => 'IBLOCK_SECTION', 'NAME' => 'Раздел'],
                ['ID' => 'IBLOCK_SECTION_PARENT', 'NAME' => 'Родительский раздел'],
                ['ID' => 'CATEGORY_PATH', 'NAME' => 'Путь разделов из categoryId (category_path)'],
                ['ID' => 'PREVIEW_PICTURE', 'NAME' => 'Картинка анонса'],
                ['ID' => 'DETAIL_PICTURE', 'NAME' => 'Детальная картинка']
            ],
        ];

        $props = [];
        $linkedProps = [];

        // Получаем свойства инфоблока через ORM-класс PropertyTable (D7)
        $propertyIterator = \Bitrix\Iblock\PropertyTable::getList([
            'select' => ['*'],
            'filter' => [
                '=IBLOCK_ID' => $iblockId,
                '=ACTIVE' => 'Y',
            ],
            'order' => ['SORT' => 'ASC', 'ID' => 'ASC']
        ]);

        while ($prop = $propertyIterator->fetch()) {

            if(!in_array($prop['PROPERTY_TYPE'], [
                \Bitrix\Iblock\PropertyTable::TYPE_STRING, \Bitrix\Iblock\PropertyTable::TYPE_NUMBER,
                \Bitrix\Iblock\PropertyTable::TYPE_LIST, \Bitrix\Iblock\PropertyTable::CHECKBOX,
                \Bitrix\Iblock\PropertyTable::LISTBOX, \Bitrix\Iblock\PropertyTable::TYPE_ELEMENT,
                \Bitrix\Iblock\PropertyTable::TYPE_SECTION, \Bitrix\Iblock\PropertyTable::TYPE_FILE
            ])){
                continue;
            }

            if ($prop['CODE']) {
                $prop['ORIGINAL_ID'] = $prop['ID'];
                $prop['ID'] = 'PROPERTY_' . $prop['CODE'];
                $prop['NAME'] = $prop['PROPERTY_TYPE'].': '.$prop['NAME'] . ' [' . $prop['CODE'] . ']';
            } else {
                // символический ключ свойства без кода — ID
                $prop['ORIGINAL_ID'] = $prop['ID'];
                $prop['ID'] = 'PROPERTY_' . $prop['ID'];
                $prop['NAME'] = $prop['PROPERTY_TYPE'].': '.$prop['NAME'] . ' [' . $prop['ID'] . ']';
            }

            // поля элементов из привязки (тип «Привязка к элементам», E):
            // PROPERTY_<КОД>.<ПОЛЕ> — значения элементов по ссылке
            if ($prop['PROPERTY_TYPE'] === \Bitrix\Iblock\PropertyTable::TYPE_ELEMENT) {
                $linkedProps[] = $prop;
            }

            $props[] = $prop;
        }
        if ($props) {
            $groups[] = [
                'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_PROPS') ?: 'Свойства',
                'ITEMS' => $props,
            ];
        }
        if (!empty($linkedProps)) {
            // поля связанных элементов: PROPERTY_<КОД>.<ПОЛЕ>
            $linkedFields = [
                'NAME' => 'Название',
                'ID' => 'Идентификатор',
                'XML_ID' => 'Внешний код',
                'CODE' => 'Символьный код',
                'SORT' => 'Сортировка',
                'ACTIVE' => 'Активность',
                'PREVIEW_PICTURE' => 'Картинка анонса',
                'DETAIL_PICTURE' => 'Детальная картинка',
                'DETAIL_PAGE_URL' => 'Ссылка на детальный элемент',
            ];
            $linkedItems = [];
            foreach ($linkedProps as $prop) {
                foreach ($linkedFields as $field => $fieldTitle) {
                    $linkedItems[] = [
                        'ID' => $prop['ID'].'.'.$field,
                        'NAME' => $prop['NAME'].' → '.$fieldTitle,
                    ];
                }
            }
            $groups[] = [
                'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_LINKED') ?: 'Поля связанных элементов',
                'ITEMS' => $linkedItems,
            ];
        }

        // цены торгового каталога: типы цен берутся с системы (модуль catalog)
        if (Loader::includeModule('catalog')) {
            $priceItems = [];
            $priceIterator = \CCatalogGroup::GetList(
                ['SORT' => 'ASC', 'ID' => 'ASC'],
                [],
                false,
                false,
                ['ID', 'NAME', 'NAME_LANG', 'SORT']
            );
            while ($priceType = $priceIterator->Fetch()) {
                $priceTypeId = (int)$priceType['ID'];
                $name = (string)($priceType['NAME_LANG'] ?? '') !== ''
                    ? (string)$priceType['NAME_LANG']
                    : (string)$priceType['NAME'];
                $title = 'Цена: ' . $name . ' [' . $priceTypeId . ']';
                $priceItems[] = [
                    'ID' => 'CATALOG_PRICE_' . $priceTypeId,
                    'NAME' => $title,
                ];
                // валюта цены (обязательна для \CPrice; если не задана —
                // берется базовая валюта модуля торгового каталога)
                $priceItems[] = [
                    'ID' => 'CATALOG_PRICE_' . $priceTypeId . '_CURRENCY',
                    'NAME' => 'Валюта ' . $title,
                ];
            }
            if ($priceItems) {
                $groups[] = [
                    'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_PRICES') ?: 'Цены',
                    'ITEMS' => $priceItems,
                ];
            }

            // каталожные поля товара (b_catalog_product)
            $catalogItems = [];
            foreach ([
                'WEIGHT' => 'Вес',
                'WIDTH' => 'Ширина',
                'LENGTH' => 'Длина',
                'HEIGHT' => 'Высота',
                'QUANTITY' => 'Остаток',
                'QUANTITY_RESERVED' => 'Зарезервированный остаток',
                'MEASURE' => 'Единица измерения',
                'VAT_ID' => 'Ставка НДС',
                'VAT_INCLUDED' => 'НДС включен в цену (Y/N)',
                'CAN_BUY_ZERO' => 'Разрешить покупку при нуле (Y/N)',
                'NEGATIVE_AMOUNT_TRACE' => 'Разрешить отрицательный остаток (Y/N)',
                'QUANTITY_TRACE' => 'Включен количественный учет (Y/N)',
                'PURCHASING_PRICE' => 'Закупочная цена',
                'PURCHASING_CURRENCY' => 'Валюта закупочной цены',
            ] as $fieldCode => $fieldTitle) {
                $catalogItems[] = [
                    'ID' => 'CATALOG_' . $fieldCode,
                    'NAME' => 'Каталог: ' . $fieldTitle,
                ];
            }
            $groups[] = [
                'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_CATALOG') ?: 'Каталог',
                'ITEMS' => $catalogItems,
            ];

            // UF-поля товара (b_catalog_product), например UF_PRODUCT_GROUP
            $ufItems = [];
            $ufIterator = \CUserTypeEntity::GetList(
                [],
                ['ENTITY_ID' => 'PRODUCT']
            );
            while ($uf = $ufIterator->Fetch()) {
                if (!$uf['FIELD_NAME']) continue;
                $title = (string)($uf['EDIT_FORM_LABEL'] ?? '') !== ''
                    ? $uf['EDIT_FORM_LABEL']
                    : $uf['FIELD_NAME'];
                $ufItems[] = [
                    'ID' => 'CATALOG_' . $uf['FIELD_NAME'],
                    'NAME' => 'Каталог: ' . $title . ' [' . $uf['FIELD_NAME'] . ']',
                ];
            }
            if ($ufItems) {
                $groups[] = [
                    'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_CATALOG_UF') ?: 'Каталог (UF-поля)',
                    'ITEMS' => $ufItems,
                ];
            }

            // остатки по конкретным складам (b_catalog_store_product):
            // CATALOG_STORE_<ID> — целевой остаток на складе
            $storeItems = [];
            foreach (ProfilesHelper::getStores() as $store) {
                $storeTitle = trim((string)($store['TITLE'] ?? ''));
                if ($storeTitle === '') {
                    $storeTitle = trim((string)($store['CODE'] ?? ''));
                }
                if ($storeTitle === '') {
                    $storeTitle = (string)$store['ID'];
                }
                $storeItems[] = [
                    'ID' => 'CATALOG_STORE_' . (int)$store['ID'],
                    'NAME' => 'Остаток на складе: ' . $storeTitle . ' [' . (int)$store['ID'] . ']',
                ];
            }
            if ($storeItems) {
                $groups[] = [
                    'NAME' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FIELDS_STORES') ?: 'Склады',
                    'ITEMS' => $storeItems,
                ];
            }
        }

        return $groups;
    }

    /**
     * @inheritDoc
     */
    public function countElements(string $entityId, array $filter = []): int
    {
        if (!Loader::includeModule('iblock')) {
            return 0;
        }
        $filter = $this->prepareFilter((int)$entityId, $filter);
        $res = \CIBlockElement::GetList([], $filter, false, false, ['ID']);
        $count = 0;
        while ($res->Fetch()) {
            $count++;
        }
        return $count;
    }

    /**
     * @inheritDoc
     */
    public function getElements(string $entityId, $lastId, int $limit, array $select, array $filter = []): array
    {
        if (!Loader::includeModule('iblock') || $limit <= 0) {
            Logger::debug('iblockexport.getElements: skip (module or limit)', ['limit' => $limit]);
            return [];
        }
        $filter = $this->prepareFilter((int)$entityId, $filter, $lastId);
        Logger::debug('iblockexport.getElements: start', [
            'iblock' => (int)$entityId, 'lastId' => $lastId, 'limit' => $limit,
            'select' => $select, 'filter' => $filter,
        ]);

        // виртуальные поля разделов (IBLOCK_SECTION / IBLOCK_SECTION_PARENT /
        // CATEGORY_PATH) не являются колонками b_iblock_element — в SQL-выборку
        // подставляем IBLOCK_SECTION_ID, значения досчитываем после выборки
        $sectionFields = array_intersect(
            $select,
            ['IBLOCK_SECTION', 'IBLOCK_SECTION_PARENT', 'CATEGORY_PATH']
        );
        $needSections = !empty($sectionFields);
        if ($needSections) {
            $this->loadSections((int)$entityId);
            $select = array_values(array_diff($select, $sectionFields));
            if (!in_array('IBLOCK_SECTION_ID', $select, true)) {
                $select[] = 'IBLOCK_SECTION_ID';
            }
        }

        // поля связанных элементов (PROPERTY_<КОД>.<ПОЛЕ>): в SQL-выборку
        // подставляется базовое свойство PROPERTY_<КОД> (сырое значение —
        // ID связанных элементов); значения полей считаются после выборки
        foreach ($select as $i => $fieldCode) {
            if (preg_match('/^PROPERTY_[^.]+\.([A-Za-z0-9_]+)$/', (string)$fieldCode, $m)) {
                $select[$i] = substr((string)$fieldCode, 0, strpos((string)$fieldCode, '.'));
                // PAGE_URL связанного элемента строится после выборки —
                // сырые значения полей привязки и так будут в записи
            }
        }
        $select = array_values(array_unique($select));

        // ссылка на детальный элемент (DETAIL_PAGE_URL): не колонка b_iblock_element —
        // строится по шаблону инфоблока после выборки; для макросов шаблона
        // (#CODE#, #XML_ID#, #SECTION_CODE_PATH#...) нужны поля элемента
        $needDetailUrl = in_array('DETAIL_PAGE_URL', $select, true);
        if ($needDetailUrl) {
            $select = array_values(array_diff($select, ['DETAIL_PAGE_URL']));
            foreach (['CODE', 'XML_ID', 'IBLOCK_SECTION_ID'] as $fieldCode) {
                if (!in_array($fieldCode, $select, true)) {
                    $select[] = $fieldCode;
                }
            }
        }

        // мета нужных свойств (PROPERTY_*) + значения enum списков:
        // сырые значения свойств берутся из b_iblock_element_property
        $tPropMeta = microtime(true);
        $this->buildPropMeta((int)$entityId, $select);
        $this->addTiming('propmeta', $tPropMeta);

        // свойства (все, одиночные и множественные) из select GetList убираем —
        // LEFT JOIN b_iblock_element_property на каждое свойство заметно
        // замедляет запрос; значения досчитываются одним запросом по
        // ID элементов порции (loadBatchProperties)
        $propKeys = [];
        foreach ($this->propMeta as $meta) {
            $propKeys[] = $meta['KEY'];
        }
        if ($propKeys) {
            $select = array_values(array_filter($select, function ($f) use ($propKeys) {
                return !in_array((string)$f, $propKeys, true);
            }));
        }

        // TEXT/LONGTEXT-поля (PREVIEW_TEXT/DETAIL_TEXT и их типы) из select
        // GetList: SELECT DISTINCT с TEXT/BLOB-колонками вынуждает MySQL
        // строить дисковую временную таблицу (запрос на 100 строк — десятки
        // секунд); значения досчитываются одним запросом ElementTable по ID
        // порции (loadBatchTexts)
        $textFields = ['PREVIEW_TEXT', 'PREVIEW_TEXT_TYPE', 'DETAIL_TEXT', 'DETAIL_TEXT_TYPE'];
        $needTexts = array_values(array_intersect($select, $textFields));
        if ($needTexts) {
            $select = array_values(array_diff($select, $textFields));
        }

        $rows = [];
        $this->timings = [];
        // SQL-трекер старого ядра: в лог попадает точный SQL GetList/запросов
        // порции со временем выполнения (диагностика медленной выгрузки)
        global $DB;
        $prevShowSqlStat = !empty($DB) && !empty($DB->ShowSqlStat);
        $prevDebugCount = is_object($DB) ? count($DB->arQueryDebug ?? []) : 0;
        if (is_object($DB)) $DB->ShowSqlStat = true;
        $tGetList = microtime(true);
        // старое ядро при ошибке SQL не всегда кидает исключение — GetList
        // возвращает пустой результат, порция выглядит как «конец листа»
        // и экспорт ложно завершается (done) с неполным файлом. Сбрасываем
        // db_Error перед запросом и проверяем после
        $prevDbError = '';
        if (is_object($DB)) {
            $prevDbError = (string)($DB->db_Error ?? '');
            $DB->db_Error = '';
        }
        try {
            $res = \CIBlockElement::GetList(
                ['ID' => 'ASC'],
                $filter,
                false,
                ['nTopCount' => $limit],
                $select
            );
        } catch (\Throwable $e) {
            if (is_object($DB)) $DB->ShowSqlStat = $prevShowSqlStat;
            Logger::error('iblockexport.getElements: GetList failed', [
                'error' => $e->getMessage(), 'select' => $select, 'filter' => $filter,
            ]);
            throw $e;
        }
        $dbError = is_object($DB) ? trim((string)($DB->db_Error ?? '')) : '';
        if ($dbError !== '' || !is_object($res)) {
            if (is_object($DB)) $DB->db_Error = '';
            Logger::error('iblockexport.getElements: GetList db error', [
                'error' => $dbError, 'select' => $select, 'filter' => $filter,
            ]);
            throw new \RuntimeException(
                'Ошибка SQL-выборки элементов: '.($dbError !== '' ? $dbError : 'пустой результат GetList')
            );
        }
        if (is_object($DB)) $DB->db_Error = $prevDbError;
        $this->addTiming('getlist', $tGetList);
        $tRowsLoop = microtime(true);
        while ($fields = $res->GetNext(false, false)) {
            // GetNext без htmlspecialchars/text-конвертации — сырые значения
            // (экранирование выполняет движок выгрузки при записи строки)
            if (!is_array($fields)) break;
            // изображения/файлы: в сыром значении — ID файла (b_file);
            // конкретный формат вывода (путь/ID/имя/внешний код) выбирается
            // опцией PIC_MODE колонки (шестеренка, Pexport::resolveFileValue);
            // GetNext может вернуть картинку массивом — приводим к ID
            foreach (['PREVIEW_PICTURE', 'DETAIL_PICTURE'] as $picField) {
                if (isset($fields[$picField]) && is_array($fields[$picField])) {
                    $fields[$picField] = (int)($fields[$picField]['ID'] ?? 0);
                }
                $fields[$picField] = $fields[$picField] ? (int)$fields[$picField] : '';
            }
            if ($needDetailUrl && !$fields['DETAIL_PAGE_URL']) {
                // ссылка на детальный элемент по шаблону инфоблока
                // («URL детальной страницы»: /#SECTION_CODE_PATH#/#ELEMENT_ID#.html);
                // ReplaceDetailUrl подставляет #ELEMENT_ID#/#CODE#/#XML_ID#/
                // #SECTION_ID#/#SECTION_CODE#/#SECTION_CODE_PATH#...
                $fields['DETAIL_PAGE_URL'] = $this->buildDetailPageUrl(
                    (int)$entityId,
                    (array)$fields
                );
            }
            if ($needSections) {
                $sectionId = (int)($fields['IBLOCK_SECTION_ID'] ?? 0);
                $tSections = microtime(true);
                try {
                    // множественность разделов: все разделы элемента
                    // (b_iblock_section_element), основной — первый.
                    // В записи храним ID разделов — конкретное значение
                    // (название/ID/код/внешний код) и разделитель пути
                    // резолвятся в extractFieldValue по опциям колонки
                    $elementSections = $this->getElementSections((int)$fields['ID']);
                    if (!$elementSections && $sectionId > 0) $elementSections = [$sectionId];
                    $fields['IBLOCK_SECTION'] = $elementSections;
                    $parent = (int)((self::$sectionsCache[$sectionId]['PARENT'] ?? 0));
                    $fields['IBLOCK_SECTION_PARENT'] = ($parent > 0) ? $parent : '';
                    $fields['CATEGORY_PATH'] = $elementSections;
                } catch (\Throwable $e) {
                    // сбой расчета разделов не должен валить весь экспорт
                    Logger::error('iblockexport.getElements: section resolve failed', [
                        'element' => (int)($fields['ID'] ?? 0), 'error' => $e->getMessage(),
                    ]);
                    $fields['IBLOCK_SECTION'] = '';
                    $fields['IBLOCK_SECTION_PARENT'] = '';
                    $fields['CATEGORY_PATH'] = '';
                }
                $this->addTiming('sections', $tSections);
            }
            $rows[] = $fields;
        }
        $this->addTiming('rows_fetch', $tRowsLoop);
        // свойства: один запрос по всем элементам порции (без JOIN в GetList)
        $tProps = microtime(true);
        $this->loadBatchProperties($rows);
        $this->addTiming('props', $tProps);
        // тексты (TEXT/LONGTEXT): одним запросом по ID порции
        if ($needTexts) {
            $tTexts = microtime(true);
            $this->loadBatchTexts($rows, $needTexts);
            $this->addTiming('texts', $tTexts);
        }
        if (is_object($DB)) $DB->ShowSqlStat = $prevShowSqlStat;
        // SQL-запросы порции с временем (медленный запрос — сразу виден)
        $sqlQueries = [];
        if (is_object($DB)) {
            foreach ((array)($DB->arQueryDebug ?? []) as $qIndex => $q) {
                if ($qIndex < $prevDebugCount) continue;
                $qTime = is_callable([$q, 'getTime']) ? $q->getTime() : ($q->time ?? 0);
                $qSql = is_callable([$q, 'getSql']) ? $q->getSql() : ($q->sql ?? '');
                $sqlQueries[] = [
                    'ms' => round((float)$qTime * 1000, 1),
                    'sql' => mb_substr((string)$qSql, 0, 500),
                ];
            }
            $DB->arQueryDebug = array_slice($DB->arQueryDebug ?? [], 0, $prevDebugCount);
        }
        // тайминги выборки (диагностика скорости выгрузки)
        $timingsMs = [];
        foreach ($this->timings as $key => $sec) {
            $timingsMs[$key] = round($sec * 1000, 1);
        }
        Logger::debug('iblockexport.getElements: timing', [
            'iblock' => (int)$entityId, 'rows' => count($rows),
            'timings_ms' => $timingsMs,
            'sql' => $sqlQueries,
        ]);
        $this->timings = [];
        return $rows;
    }

    /** @var array тайминги выборки порции (сек накопительно) */
    protected array $timings = [];

    protected function addTiming(string $key, float $startedAt): void
    {
        $this->timings[$key] = ($this->timings[$key] ?? 0) + (microtime(true) - $startedAt);
    }

    /** @var array|null кеш разделов инфоблока: ID => [ID, NAME, IBLOCK_SECTION_ID] */
    protected static ?array $sectionsCache = null;
    /** @var int инфоблок, для которого собран кеш разделов */
    protected static int $sectionsCacheIblock = 0;

    /** @var array кеш всех разделов элементов: ID элемента => [ID раздела, ...] */
    protected static array $elementSectionsCache = [];

    /**
     * Все разделы элемента (множественная привязка, GetElementGroups).
     *
     * @param int $elementId ID элемента
     * @return int[] ID разделов (основной раздел — первый)
     */
    protected function getElementSections(int $elementId): array
    {
        if (isset(self::$elementSectionsCache[$elementId])) {
            return self::$elementSectionsCache[$elementId];
        }
        // прямая выборка связок из b_iblock_section_element (без API-фильтров
        // активности, которые отсекают привязки к неактивным разделам)
        try {
            $ids = [];
            $res = \Bitrix\Iblock\SectionElementTable::getList([
                'select' => ['IBLOCK_SECTION_ID'],
                'filter' => ['=IBLOCK_ELEMENT_ID' => $elementId],
                'order' => ['ADDITIONAL_PROPERTY_ID' => 'ASC', 'IBLOCK_SECTION_ID' => 'ASC'],
            ]);
            while ($row = $res->fetch()) {
                $sid = (int)$row['IBLOCK_SECTION_ID'];
                if ($sid > 0 && !in_array($sid, $ids, true)) {
                    $ids[] = $sid;
                }
            }
            return self::$elementSectionsCache[$elementId] = $ids;
        } catch (\Throwable $e) {
            return self::$elementSectionsCache[$elementId] = [];
        }
    }

    /**
     * Ссылка на детальный элемент по шаблону инфоблока («URL детальной
     * страницы»); шаблон кешируется на процесс. Пустой шаблон → ''.
     *
     * @param int $iblockId ID инфоблока
     * @param array $fields поля элемента (ID, CODE, XML_ID, IBLOCK_SECTION_ID, ...)
     * @return string
     */
    protected function buildDetailPageUrl(int $iblockId, array $fields): string
    {
        static $templates = [];
        static $iblocks = [];
        if (!isset($templates[$iblockId])) {
            $iblocks[$iblockId] = \CIBlock::GetArrayByID($iblockId);
            $templates[$iblockId] = (string)($iblocks[$iblockId]['DETAIL_PAGE_URL'] ?? '');
        }
        $template = $templates[$iblockId];
        if ($template === '') {
            return '';
        }
        $fields['IBLOCK_ID'] = $iblockId;
        $tUrl = microtime(true);
        $url = \CIBlock::ReplaceDetailUrl($template, $fields, false, 'E');
        $this->addTiming('detailurl', $tUrl);
        return (string)$url;
    }

    /**
     * Коды полей-файлов инфоблока (сырое значение — ID файла b_file):
     * PREVIEW_PICTURE, DETAIL_PICTURE и свойства типа «Файл» (PROPERTY_<CODE>).
     */
    public function getFileFields(string $entityId): array
    {
        static $cache = [];
        $iblockId = (int)$entityId;
        if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
            return [];
        }
        if (isset($cache[$iblockId])) {
            return $cache[$iblockId];
        }
        $fields = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
        $propIterator = \Bitrix\Iblock\PropertyTable::getList([
            'select' => ['CODE', 'ID'],
            'filter' => [
                '=IBLOCK_ID' => $iblockId,
                '=ACTIVE' => 'Y',
                '=PROPERTY_TYPE' => 'F',
            ],
        ]);
        while ($prop = $propIterator->fetch()) {
            $fields[] = 'PROPERTY_'.($prop['CODE'] ? $prop['CODE'] : $prop['ID']);
        }
        return $cache[$iblockId] = $fields;
    }

    /**
     * Загрузка всех разделов инфоблока в кеш (ID => [NAME, IBLOCK_SECTION_ID]).
     */
    protected function loadSections(int $iblockId): array
    {
        if (self::$sectionsCache !== null && self::$sectionsCacheIblock === $iblockId) {
            return self::$sectionsCache;
        }
        self::$sectionsCache = [];
        self::$sectionsCacheIblock = $iblockId;
        try {
            $res = \CIBlockSection::GetList(
                [],
                ['IBLOCK_ID' => $iblockId],
                false,
                ['ID', 'NAME', 'IBLOCK_SECTION_ID', 'CODE', 'XML_ID']
            );
            while ($row = $res->Fetch()) {
                self::$sectionsCache[(int)$row['ID']] = [
                    'NAME' => (string)$row['NAME'],
                    'PARENT' => (int)$row['IBLOCK_SECTION_ID'],
                    'CODE' => (string)$row['CODE'],
                    'XML_ID' => (string)$row['XML_ID'],
                ];
            }
        } catch (\Throwable $e) {
            Logger::error('iblockexport.loadSections: failed', [
                'iblock' => $iblockId, 'error' => $e->getMessage(),
            ]);
        }
        Logger::debug('iblockexport.loadSections: done', [
            'iblock' => $iblockId, 'sections' => count(self::$sectionsCache),
        ]);
        return self::$sectionsCache;
    }

    /**
     * Значение раздела по типу из опций колонки ('' — название, id, code, xml_id).
     */
    protected function getSectionValue(int $sectionId, string $valueType): string
    {
        if ($sectionId <= 0) return '';
        if ($valueType === 'id') return (string)$sectionId;
        $cache = self::$sectionsCache ?? [];
        if (!isset($cache[$sectionId])) return '';
        switch ($valueType) {
            case 'code':
                return (string)$cache[$sectionId]['CODE'];
            case 'xml_id':
                return (string)$cache[$sectionId]['XML_ID'];
            default:
                return (string)$cache[$sectionId]['NAME'];
        }
    }

    /**
     * Путь раздела от корня к разделу (значения по типу из опций колонки,
     * разделитель пути — из опций колонки).
     */
    protected function getSectionPath(int $sectionId, string $valueType = '', string $pathDelim = '|'): string
    {
        if ($sectionId <= 0) return '';
        $cache = self::$sectionsCache ?? [];
        if (!isset($cache[$sectionId])) return '';
        $values = [];
        $current = $sectionId;
        $depth = 0;
        while ($current > 0 && isset($cache[$current]) && $depth < 50) {
            $depth++;
            $values[] = $this->getSectionValue($current, $valueType);
            $parent = $cache[$current]['PARENT'];
            if ($parent <= 0 || !isset($cache[$parent])) break;
            $current = $parent;
        }
        return implode($pathDelim, array_reverse($values));
    }

    /**
     * HTML блока «Обработчик завершения экспорта» (этап 4 экспорта).
     * Список полей и опций экспорта определяется самим сервисом-источником
     * (как getFields). Сейчас — информация об обработчике завершения
     * (событие onAwzAllxlsExportFinish), опции ротации выгрузок
     * (резервное копирование, rotateFinalFile) и список уже созданных
     * копий (ссылки с ?t=<mtime> — против кеша браузера).
     *
     * @param array $settings настройки профиля
     * @return string HTML (пустая строка — блок не показывается)
     */
    public function getFinishOptionsHtml(array $settings): string
    {
        $info = '<div class="ui-alert ui-alert-info" style="margin-bottom:14px;">'
            .'<span class="ui-alert-message">'
            .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_FINISH_INFO')
                ?: 'Обработчик завершения подключен. По окончании экспорта срабатывает событие onAwzAllxlsExportFinish '
                    .'(модуль awz.allxls) — дополнительные действия сейчас не заданы.')
            .'</span>'
        .'</div>';

        // --- ротация выгрузок (резервное копирование) ---
        $on = (string)($settings['EXPORT_ROTATION'] ?? 'N') === 'Y';
        $monthly = max(0, (int)($settings['EXPORT_ROTATION_MONTHLY'] ?? 1));
        $weekly = max(0, (int)($settings['EXPORT_ROTATION_WEEKLY'] ?? 4));
        $daily = max(0, (int)($settings['EXPORT_ROTATION_DAILY'] ?? 3));
        $hourly = max(0, (int)($settings['EXPORT_ROTATION_HOURLY'] ?? 12));
        $html = $info
            .'<div class="awz-opt-row">'
                .'<span class="awz-opt-row__label awz-allxls-switch__label">'
                    .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_ON')
                        ?: 'Ротация выгрузок (резервное копирование)').'<span class="awz-help" tabindex="0">'
                        .'<span class="awz-help__popup">'
                        .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_HELP')
                            ?: 'По окончании экспорта финальный файл копируется в архивные слоты: ежедневные, недельные и месячные копии хранятся по одному файлу на слот (карусель). Копии лежат в отдельном каталоге со случайным секретом (/upload/.awz.allxls.rotation/<hash>/...), не подбираемым по ID профиля.')
                        .'</span>?</span>'
                    .'</span>'
                .'<div class="awz-opt-row__control">'
                    .'<label class="awz-switch">'
                        .'<input type="checkbox" id="awz_allxls_export_rotation_on"'.($on ? ' checked' : '')
                        .' onchange="var b=document.getElementById(\'awz_allxls_export_rotation_params\'); if(b){b.style.display=this.checked?\'\':\'none\';}">'
                        .'<span></span>'
                    .'</label>'
                .'</div>'
            .'</div>'
            .'<div id="awz_allxls_export_rotation_params" style="'.($on ? '' : 'display:none;').'">'
                .'<div class="awz-opt-row">'
                    .'<span class="awz-opt-row__label">'
                        .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_MONTHLY') ?: 'Месячных копий')
                    .'</span>'
                    .'<div class="awz-opt-row__control">'
                        .'<input type="number" min="0" max="12" id="awz_allxls_export_rotation_monthly" value="'.$monthly.'" style="width:80px;">'
                    .'</div>'
                .'</div>'
                .'<div class="awz-opt-row">'
                    .'<span class="awz-opt-row__label">'
                        .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_WEEKLY') ?: 'Недельных копий')
                    .'</span>'
                    .'<div class="awz-opt-row__control">'
                        .'<input type="number" min="0" max="26" id="awz_allxls_export_rotation_weekly" value="'.$weekly.'" style="width:80px;">'
                    .'</div>'
                .'</div>'
                .'<div class="awz-opt-row">'
                    .'<span class="awz-opt-row__label">'
                        .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_DAILY') ?: 'Ежедневных копий')
                    .'</span>'
                    .'<div class="awz-opt-row__control">'
                        .'<input type="number" min="0" max="31" id="awz_allxls_export_rotation_daily" value="'.$daily.'" style="width:80px;">'
                    .'</div>'
                .'</div>'
                .'<div class="awz-opt-row">'
                    .'<span class="awz-opt-row__label">'
                        .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_HOURLY') ?: 'Часовых копий')
                    .'</span>'
                    .'<div class="awz-opt-row__control">'
                        .'<input type="number" min="0" max="48" id="awz_allxls_export_rotation_hourly" value="'.$hourly.'" style="width:80px;">'
                    .'</div>'
                .'</div>'
            .'</div>'
            // кнопка вне блока параметров — видна при выключенной ротации,
            // стиль как у кнопки «Сохранить настройки» основного блока
            .'<div style="margin-top:14px;">'
                .'<button type="button" class="awz-allxls-btn awz-allxls-btn--ghost" id="awz_allxls_export_rotation_save"'
                .' onclick="var b=document.getElementById(\'awz_allxls_profile_process_save\'); if(b){b.click();}"'
                .' title="'.htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_SAVE_TITLE') ?: 'Сохранить настройки ротации в профиль').'">'
                .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_SAVE') ?: 'Сохранить')
                .'</button>'
            .'</div>';

        // --- список уже созданных копий (ссылки с ?t=<mtime> — против кеша) ---
        $files = $this->getRotationFiles($settings);
        if ($files) {
            $labels = [
                'hourly' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_PERIOD_HOURLY') ?: 'Часовая',
                'daily' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_PERIOD_DAILY') ?: 'Ежедневная',
                'weekly' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_PERIOD_WEEKLY') ?: 'Недельная',
                'monthly' => Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_PERIOD_MONTHLY') ?: 'Месячная',
            ];
            $docRoot = \Bitrix\Main\Application::getDocumentRoot();
            $listHtml = '';
            foreach ($files as $file) {
                $mtime = (int)$file['mtime'];
                $listHtml .= '<tr>'
                    .'<td style="padding:2px 10px 2px 0;">'.htmlspecialcharsbx($labels[$file['period']] ?? $file['period']).'</td>'
                    .'<td style="padding:2px 10px 2px 0;">s'.(int)$file['slot'].'</td>'
                    .'<td style="padding:2px 10px 2px 0;">'.htmlspecialcharsbx(date('d.m.Y H:i', $mtime)).'</td>'
                    .'<td style="padding:2px 10px 2px 0;">'.number_format($file['size'] / 1024, 1).' Кб</td>'
                    .'<td style="padding:2px 10px 2px 0;">'
                        .'<a href="'.htmlspecialcharsbx(mb_substr($file['path'], mb_strlen($docRoot))).'?t='.$mtime.'" target="_blank">'
                        .htmlspecialcharsbx($file['name'])
                        .'</a>'
                    .'</td>'
                .'</tr>';
            }
            $html .= '<div style="margin-top:14px;">'
                .'<b>'.htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_LIST') ?: 'Доступные резервные копии').'</b>'
                .'<table style="margin-top:6px;font-size:12px;">'
                    .'<tr>'
                        .'<th style="text-align:left;padding:2px 10px 2px 0;">Период</th>'
                        .'<th style="text-align:left;padding:2px 10px 2px 0;">Слот</th>'
                        .'<th style="text-align:left;padding:2px 10px 2px 0;">Дата</th>'
                        .'<th style="text-align:left;padding:2px 10px 2px 0;">Размер</th>'
                        .'<th style="text-align:left;padding:2px 10px 2px 0;">Файл</th>'
                    .'</tr>'
                    .$listHtml
                .'</table>'
            .'</div>';
        } elseif ($on) {
            $html .= '<div class="ui-alert ui-alert-warning" style="margin-top:14px;">'
                .'<span class="ui-alert-message">'
                .htmlspecialcharsbx(Loc::getMessage('AWZ_ALLXLS_SERVICES_IBLOCKEXPORT_ROTATION_LIST_EMPTY')
                    ?: 'Резервных копий пока нет — они появятся после завершения экспорта.')
                .'</span>'
            .'</div>';
        }
        return $html;
    }

    /**
     * Каталог ротации для профиля: /upload/.awz.allxls.rotation/<md5(secret)>/.
     * Каталог не подбирается по ID профиля — имя папки строится из случайного
     * секрета EXPORT_ROTATION_SECRET (генерируется при первой ротации и
     * хранится в настройках профиля). Точка в начале — скрытый каталог,
     * дополнительно в него кладется .htaccess (deny — для Apache;
     * при nginx файлы всё равно доступны по точному URL).
     *
     * @param array $settings настройки профиля (с EXPORT_ROTATION_SECRET)
     * @return string|null абсолютный путь каталога (null — секрета нет)
     */
    protected function getRotationDir(array $settings): ?string
    {
        $secret = (string)($settings['EXPORT_ROTATION_SECRET'] ?? '');
        if ($secret === '') return null;
        return \Bitrix\Main\Application::getDocumentRoot()
            .'/upload/.awz.allxls.rotation/'.md5('awz.allxls|rotation|'.$secret);
    }

    /**
     * Список существующих резервных копий (для UI этапа 4).
     *
     * @param array $settings настройки профиля
     * @return array [['period','slot','name','path','size','mtime'], ...]
     */
    public function getRotationFiles(array $settings): array
    {
        $dir = $this->getRotationDir($settings);
        if ($dir === null || !is_dir($dir)) return [];
        $counts = [
            'hourly' => max(0, (int)($settings['EXPORT_ROTATION_HOURLY'] ?? 12)),
            'daily' => max(0, (int)($settings['EXPORT_ROTATION_DAILY'] ?? 3)),
            'weekly' => max(0, (int)($settings['EXPORT_ROTATION_WEEKLY'] ?? 4)),
            'monthly' => max(0, (int)($settings['EXPORT_ROTATION_MONTHLY'] ?? 1)),
        ];
        $files = [];
        foreach ($counts as $period => $count) {
            for ($slot = 0; $slot < $count; $slot++) {
                $slotDir = $dir.'/'.$period.'/s'.$slot;
                if (!is_dir($slotDir)) continue;
                foreach (['csv', 'xlsx', 'xls', 'json', 'xml', 'yml'] as $ext) {
                    // имена файлов — export_<период>_s<слот>.<ext>
                    foreach (glob($slotDir.'/*.'.$ext) ?: [] as $path) {
                        if (!is_file($path)) continue;
                        $files[] = [
                            'period' => $period,
                            'slot' => $slot,
                            'name' => basename($path),
                            'path' => $path,
                            'size' => filesize($path),
                            'mtime' => filemtime($path),
                        ];
                    }
                }
            }
        }
        // порядок периодов: час → день → неделя → месяц, внутри периода — по дате (новые сверху)
        $priority = ['hourly' => 0, 'daily' => 1, 'weekly' => 2, 'monthly' => 3];
        usort($files, function (array $a, array $b) use ($priority) {
            $pa = $priority[$a['period']] ?? 99;
            $pb = $priority[$b['period']] ?? 99;
            if ($pa !== $pb) return $pa <=> $pb;
            return $b['mtime'] <=> $a['mtime'];
        });
        return $files;
    }

    /**
     * Секрет ротации профиля: при первом запуске генерируется случайный
     * и ДОБАВЛЯЕТСЯ В НАСТРОЙКИ (по ссылке) — сохраняется в профиль
     * вместе с состоянием экспорта.
     */
    protected function ensureRotationSecret(array &$settings): string
    {
        $secret = (string)($settings['EXPORT_ROTATION_SECRET'] ?? '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(16));
            $settings['EXPORT_ROTATION_SECRET'] = $secret;
        }
        return $secret;
    }

    /**
     * Ротация выгрузок (резервное копирование) по окончании экспорта:
     * финальный файл копируется в архивные слоты
     * /upload/.awz.allxls.rotation/<md5(секрет)>/{daily|weekly|monthly}/s<N>/
     * — каталог не подбирается по ID профиля (случайный секрет из
     * настроек). Слот = номер периода % количество копий (карусель:
     * каждый следующий день/неделя/месяц пишется в следующий слот,
     * в каждом слоте — файл за свой период). Количество копий — из
     * настроек: EXPORT_ROTATION_DAILY/WEEKLY/MONTHLY (умолч. 3/4/1),
     * включатель — EXPORT_ROTATION ('Y'/'N'). Имя файла —
     * export_<период>_s<слот>.<ext> (без ID профиля).
     *
     * @param int    $profileId   ID профиля (для лога)
     * @param string $finalAbsPath абсолютный путь финального файла выгрузки
     * @param array  $settings     настройки профиля (по ссылке: секрет
     *                             добавляется в SETTINGS при первом запуске)
     * @return array ['rotated' => [период => путь], ...]
     */
    public function rotateFinalFile(int $profileId, string $finalAbsPath, array &$settings): array
    {
        if ((string)($settings['EXPORT_ROTATION'] ?? 'N') !== 'Y') return [];
        if (!is_file($finalAbsPath)) return [];
        $docRoot = \Bitrix\Main\Application::getDocumentRoot();
        $rotationRoot = $docRoot.'/upload/.awz.allxls.rotation';
        if (!is_dir($rotationRoot)) {
            @mkdir($rotationRoot, BX_DIR_PERMISSIONS ?? 0755, true);
        }
        // deny для Apache: файлы не должны отдаваться перечислением/директорией
        if (!is_file($rotationRoot.'/.htaccess')) {
            @file_put_contents($rotationRoot.'/.htaccess', "Require all denied\n");
        }
        $secret = $this->ensureRotationSecret($settings);
        $dirBase = $docRoot.'/upload/.awz.allxls.rotation/'.md5('awz.allxls|rotation|'.$secret);
        $now = time();
        $ext = strtolower(pathinfo($finalAbsPath, PATHINFO_EXTENSION));
        // номер периода: уникален для каждого часа/дня/недели/месяца
        $buckets = [
            'hourly' => (int)floor($now / 3600),
            'daily' => (int)floor($now / 86400),
            'weekly' => (int)floor($now / (86400 * 7)),
            'monthly' => ((int)date('Y', $now) - 1970) * 12 + ((int)date('n', $now) - 1),
        ];
        $counts = [
            'hourly' => max(0, (int)($settings['EXPORT_ROTATION_HOURLY'] ?? 12)),
            'daily' => max(0, (int)($settings['EXPORT_ROTATION_DAILY'] ?? 3)),
            'weekly' => max(0, (int)($settings['EXPORT_ROTATION_WEEKLY'] ?? 4)),
            'monthly' => max(0, (int)($settings['EXPORT_ROTATION_MONTHLY'] ?? 1)),
        ];
        $result = ['rotated' => []];
        foreach ($buckets as $period => $bucket) {
            $count = $counts[$period];
            if ($count <= 0) continue;
            $slot = $bucket % $count;
            $dir = $dirBase.'/'.$period.'/s'.$slot;
            if (!is_dir($dir)) {
                if (!@mkdir($dir, BX_DIR_PERMISSIONS ?? 0755, true)) {
                    Logger::error('iblockexport.rotateFinalFile: mkdir failed', [
                        'profile_id' => $profileId, 'period' => $period, 'slot' => $slot,
                    ]);
                    continue;
                }
            }
            $target = $dir.'/export_'.$period.'_s'.$slot.($ext !== '' ? '.'.$ext : '');
            if (@copy($finalAbsPath, $target)) {
                @chmod($target, 0666);
                $result['rotated'][$period] = $target;
            } else {
                Logger::error('iblockexport.rotateFinalFile: copy failed', [
                    'profile_id' => $profileId, 'period' => $period, 'slot' => $slot,
                ]);
            }
        }
        if ($result['rotated']) {
            Logger::info('iblockexport.rotateFinalFile: rotated', [
                'profile_id' => $profileId, 'slots' => array_keys($result['rotated']),
            ]);
        }
        return $result;
    }

    /**
     * @inheritDoc
     */
    public function getRecordId(array $record)
    {
        return (int)($record['ID'] ?? 0);
    }

    /**
     * @inheritDoc
     */
    public function extractFieldValue(array $record, string $field, string $delimiter = ', ', array $opts = []): string
    {
        if ($field === '') return '';
        $delimiter = $delimiter !== '' ? $delimiter : ', ';
        $pathDelim = (string)($opts['PATH_DELIMETER'] ?? '|');
        if ($pathDelim === '') $pathDelim = '|';
        $sectionValue = (string)($opts['SECTION_VALUE'] ?? '');

        // поля разделов: в записи — ID разделов (или один ID родителя),
        // значения резолвятся по типу из опций колонки
        if (in_array($field, ['IBLOCK_SECTION', 'IBLOCK_SECTION_PARENT', 'CATEGORY_PATH'], true)) {
            $value = $record[$field] ?? '';
            if ($value === '' || $value === []) return '';
            if (!is_array($value)) $value = [$value];
            if ($field === 'CATEGORY_PATH') {
                // путь каждого раздела, несколько путей — через разделитель колонки
                return implode($delimiter, array_map(
                    fn(int $sid) => $this->getSectionPath((int)$sid, $sectionValue, $pathDelim),
                    array_map('intval', $value)
                ));
            }
            return implode($delimiter, array_map(
                fn(int $sid) => $this->getSectionValue((int)$sid, $sectionValue),
                array_map('intval', $value)
            ));
        }

        // поля связанных элементов: PROPERTY_<КОД>.<ПОЛЕ> — значения
        // элементов, указанных в свойстве типа «Привязка к элементам»
        // (выбор полей — группа «Поля связанных элементов» на шаге 3)
        if (preg_match('/^PROPERTY_(.+)\.([A-Za-z0-9_]+)$/', $field, $m)) {
            return $this->extractLinkedElementField(
                $record['PROPERTY_'.$m[1].'_VALUE'] ?? ($record['PROPERTY_'.$m[1]] ?? ''),
                $m[1],
                $m[2],
                $delimiter
            );
        }

        if (strpos($field, 'PROPERTY_') === 0) {
            $value = $record[$field.'_VALUE'] ?? ($record[$field] ?? '');
        } else {
            $value = $record[$field] ?? '';
        }
        if (is_array($value)) {
            $value = implode($delimiter, array_map('strval', $value));
        }
        return (string)$value;
    }

    /**
     * Значение поля связанного элемента (свойство типа «Привязка к
     * элементам»): PROPERTY_<КОД>.<ПОЛЕ>, где ПОЛЕ — NAME/ID/XML_ID/CODE/
     * SORT/ACTIVE/PREVIEW_PICTURE/DETAIL_PICTURE/DETAIL_PAGE_URL.
     * Элементы привязки загружаются с кешем на процесс; несколько
     * привязанных элементов — через разделитель колонки.
     */
    protected function extractLinkedElementField($ids, string $propCode, string $field, string $delimiter): string
    {
        $ids = is_array($ids) ? $ids : (($ids !== '' && $ids !== null) ? [$ids] : []);
        $ids = array_values(array_filter(array_map('intval', $ids)));
        if (!$ids || $field === '') return '';
        static $cache = [];
        // инфоблок связанного элемента — из мета свойства-привязки;
        // IBLOCK_ID указывается только в фильтре (не в выборке)
        $linkIblockId = (int)(self::$linkedPropsMeta[$propCode] ?? 0);
        $out = [];
        foreach ($ids as $id) {
            if (!isset($cache[$id])) {
                $filter = ['ID' => $id];
                if ($linkIblockId > 0) $filter['IBLOCK_ID'] = $linkIblockId;
                $dbRes = \CIBlockElement::GetList(
                    [],
                    $filter,
                    false,
                    false,
                    ['ID', 'NAME', 'CODE', 'XML_ID', 'SORT', 'ACTIVE', 'IBLOCK_SECTION_ID', 'PREVIEW_PICTURE', 'DETAIL_PICTURE']
                );
                $cache[$id] = is_object($dbRes) ? ($dbRes->Fetch() ?: []) : [];
            }
            $linked = $cache[$id];
            if (!$linked) continue;
            if ($field === 'DETAIL_PAGE_URL') {
                $out[] = $this->buildDetailPageUrl($linkIblockId, $linked);
            } else {
                $out[] = (string)($linked[$field] ?? '');
            }
        }
        return implode($delimiter, $out);
    }

    /**
     * Сборка фильтра выборки элементов: инфоблок + курсор >ID + JSON-фильтр профиля.
     *
     * @param int $entityId ID инфоблока
     * @param array $filter пользовательский фильтр (JSON-фильтр профиля)
     * @param string|int $lastId курсор выборки
     * @return array
     */
    protected function prepareFilter(int $entityId, array $filter, $lastId = 0): array
    {
        $result = ['IBLOCK_ID' => $entityId];
        if ((int)$lastId > 0) {
            $result['>ID'] = (int)$lastId;
        }
        foreach ($filter as $key => $value) {
            if (is_string($key) && $key !== '') {
                $result[$key] = $value;
            }
        }
        // права не должны влиять на выборку при экспорте
        $result['CHECK_PERMISSIONS'] = 'N';
        return $result;
    }
}
