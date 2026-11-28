<?php
namespace Awz\Allxls\Services;

use Bitrix\Main\Loader;

/**
 * Сервис журнала изменений для инфоблоков (DEST_TYPE=iblock).
 * Снимок элемента (поля + свойства + разделы + каталог: товар, цены,
 * остатки по складам) и восстановление из снимка (откат).
 * Файловые свойства и изображения бэкапятся в папку JOURNAL_FILES_DIR.
 */
class Historyiblock implements HistoryBase
{
    /** @var array кеш файловых свойств инфоблоков */
    private static array $filePropsCache = [];

    public function capture(string $entityId, int $elementId, ?array $onlyNewKeys = null): ?array
    {
        return self::captureElement($entityId, $elementId, $onlyNewKeys);
    }

    public function backupFiles(string $action, array $oldValues, array $newValues): array
    {
        // файлы бэкапятся только при удалении/замене старых значений
        if ($action === \Awz\Allxls\Tables\HistoryTable::ACTION_DELETE && !empty($oldValues)) {
            return $this->backupElementFiles((int)$entityId, $oldValues);
        }
        if ($action === \Awz\Allxls\Tables\HistoryTable::ACTION_UPDATE) {
            return $this->backupReplacedFiles((int)$entityId, $oldValues, $newValues);
        }
        return [];
    }

    public function elementExists(string $entityId, int $elementId): bool
    {
        if ($elementId <= 0 || !Loader::includeModule('iblock')) {
            return false;
        }
        return (bool)\CIBlockElement::GetList(
            [],
            ['ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            ['nTopCount' => 1]
        )->Fetch();
    }

    public function deleteElement(string $entityId, int $elementId): bool
    {
        if ($elementId <= 0 || !Loader::includeModule('iblock')) {
            return false;
        }
        return (bool)\CIBlockElement::Delete($elementId);
    }

    public function restoreElement(string $entityId, array $oldValues, array $filesMap): int
    {
        $fields = $this->buildUpdateFields((int)$entityId, $oldValues, $filesMap);
        unset($fields['ID'], $fields['TIMESTAMP_X'], $fields['DATE_CREATE'], $fields['CREATED_BY'], $fields['MODIFIED_BY']);
        $fields['IBLOCK_ID'] = (int)$entityId;
        $el = new \CIBlockElement();
        $newId = (int)$el->Add($fields, false, false, true);
        if ($newId <= 0) {
            throw new \RuntimeException((string)$el->LAST_ERROR);
        }
        // восстановление множественных разделов
        if (!empty($fields['IBLOCK_SECTION_LIST']) && is_array($fields['IBLOCK_SECTION_LIST'])) {
            \CIBlockElement::SetElementSection($newId, $fields['IBLOCK_SECTION_LIST'], false, (int)$entityId);
        }
        // восстановление каталога: товар, цены, остатки по складам
        self::restoreCatalog($newId, $oldValues);
        return $newId;
    }

    public function restoreUpdate(string $entityId, int $elementId, array $oldValues, array $filesMap): bool
    {
        $fields = $this->buildUpdateFields((int)$entityId, $oldValues, $filesMap);
        unset($fields['IBLOCK_ID']);
        $el = new \CIBlockElement();
        if (!$el->Update($elementId, $fields, false, true)) {
            throw new \RuntimeException((string)$el->LAST_ERROR);
        }
        // восстановление разделов (если снимались)
        $sections = $oldValues['IBLOCK_SECTION_LIST'] ?? null;
        if (is_array($sections) && $sections) {
            \CIBlockElement::SetElementSection($elementId, $sections, false, (int)$entityId);
        }
        // восстановление каталога: товар, цены, остатки по складам
        self::restoreCatalog($elementId, $oldValues);
        return true;
    }

    /**
     * Снимок элемента инфоблока для журнала.
     * Полный снимок (поля со значениями + свойства + разделы + каталог:
     * товар, цены, остатки по складам) — для удаления (rollback восстанавливает
     * элемент целиком). Пустые значения в снимок не попадают.
     * Для обновления передайте $onlyNewKeys — массив ключей
     * загрузки импорта; тогда в снимок попадут только значения полей, которые
     * реально будут изменены (формат снимка: PROPERTY_XXX -> PROPERTY_XXX_VALUE),
     * а при наличии CATALOG_/STORE_/IBLOCK_SECTION ключей — соответствующие
     * каталожные данные (_CATALOG/_PRICES/_STORES) и разделы элемента.
     * Вызывается импортом ДО фактического изменения/удаления.
     */
    public static function captureElement(string $entityId, int $elementId, ?array $onlyNewKeys = null): ?array
    {
        if ($elementId <= 0 || !Loader::includeModule('iblock')) {
            return null;
        }
        $res = \CIBlockElement::GetList(
            [],
            ['ID' => $elementId, 'CHECK_PERMISSIONS' => 'N', 'SHOW_HISTORY' => 'Y'],
            false,
            false,
            ['*', 'PROPERTY_*']
        );
        $row = $res->GetNextElement(false, false);
        if (!$row) {
            return null;
        }
        $fields = $row->GetFields();
        if ($onlyNewKeys !== null) {
            // только значения изменяемых полей; служебные ключи импорта не снимаются.
            // Строим из ПОЛНОГО снимка: его ключи свойств — PROPERTY_<КОД>_VALUE
            // (через GetProperties), а ключи GetFields для свойств — PROPERTY_<ID>_VALUE
            // (по ID, не по коду), прямое пересечение ненадежно
            $needCatalog = false;
            $needStores = false;
            $needSections = false;
            $wanted = [];
            $wantedPropCodes = [];
            foreach ($onlyNewKeys as $key) {
                if (!is_string($key) || $key === '') continue;
                $upper = strtoupper($key);
                if (str_starts_with($upper, 'SYSTEM_') || str_ends_with($upper, '_BIND') || str_ends_with($upper, '_MULTI') || str_ends_with($upper, '_DELIM') || str_ends_with($upper, '_CREATE_ENUM')) continue;
                // каталожные данные и разделы снимаются отдельными блоками
                if (str_starts_with($upper, 'CATALOG_')) {
                    // остатки по складам приходят ключами CATALOG_STORE_<ID> —
                    // снимаются блоком _STORES, а не как поля элемента
                    if (str_starts_with($upper, 'CATALOG_STORE_')) {
                        $needStores = true;
                        continue;
                    }
                    $needCatalog = true;
                    continue;
                }
                if (str_starts_with($upper, 'STORE_')) {
                    $needStores = true;
                    continue;
                }
                if (str_starts_with($upper, 'IBLOCK_SECTION')) {
                    $needSections = true;
                    continue;
                }
                if (str_starts_with($upper, 'PROPERTY_') && str_ends_with($upper, '_DESCRIPTION')) {
                    $wantedPropCodes[] = substr($upper, 9, -12);
                    continue;
                }
                if (str_starts_with($upper, 'PROPERTY_') && str_ends_with($upper, '_VALUE')) {
                    $wantedPropCodes[] = substr($upper, 9, -6);
                    continue;
                }
                if (str_starts_with($upper, 'PROPERTY_')) {
                    $wantedPropCodes[] = substr($upper, 9);
                    continue;
                }
                $wanted[] = $key;
            }
            $full = self::captureElement($entityId, $elementId, null);
            if (!is_array($full)) {
                return null;
            }
            $result = [];
            foreach ($full as $k => $v) {
                $upperK = strtoupper((string)$k);
                if (in_array($k, $wanted, true)) {
                    $result[$k] = $v;
                    continue;
                }
                // свойства полного снимка — по коду
                if (str_starts_with($upperK, 'PROPERTY_') && (str_ends_with($upperK, '_VALUE') || str_ends_with($upperK, '_DESCRIPTION'))) {
                    $code = str_ends_with($upperK, '_VALUE') ? substr($upperK, 9, -6) : substr($upperK, 9, -12);
                    if (in_array($code, $wantedPropCodes, true)) {
                        $result[$k] = $v;
                    }
                }
            }
            if ($needCatalog) {
                foreach (['_CATALOG', '_PRICES'] as $k) {
                    if (!empty($full[$k])) $result[$k] = $full[$k];
                }
            }
            if ($needStores && !empty($full['_STORES'])) {
                $result['_STORES'] = $full['_STORES'];
            }
            if ($needSections && !empty($full['IBLOCK_SECTION_LIST'])) {
                $result['IBLOCK_SECTION_LIST'] = $full['IBLOCK_SECTION_LIST'];
            }
            // страховка: не теряем данные снимка — пустой выбор дает полный снимок
            return $result ?: $full;
        }
        foreach ($fields as $key => $value) {
            // технические поля в снимок не попадают (поиск, метки времени)
            $upperKey = strtoupper((string)$key);
            if (in_array($upperKey, ['SEARCHABLE_CONTENT', 'TIMESTAMP_X', 'TIMESTAMP_X_UNIX'], true)) {
                unset($fields[$key]);
                continue;
            }
            // в снимок попадают только поля со значениями
            if (self::isEmptyValue($value)) {
                unset($fields[$key]);
            }
        }
        $props = $row->GetProperties();
        foreach ($props as $prop) {
            if (self::isEmptyValue($prop['VALUE'])) {
                continue;
            }
            $code = strtoupper((string)($prop['CODE'] ?: $prop['ID']));
            $fields['PROPERTY_' . $code . '_VALUE'] = $prop['VALUE'];
            if (!self::isEmptyValue($prop['DESCRIPTION'])) {
                $fields['PROPERTY_' . $code . '_DESCRIPTION'] = $prop['DESCRIPTION'];
            }
        }
        // все разделы элемента (для восстановления привязки при откате)
        $sections = [];
        $rsSections = \CIBlockElement::GetElementGroups($elementId, true, ['ID']);
        while ($section = $rsSections->Fetch()) {
            $sections[] = (int)$section['ID'];
        }
        if ($sections) {
            $fields['IBLOCK_SECTION_LIST'] = $sections;
        }
        // каталог: товар, цены, остатки по складам
        self::captureCatalog($elementId, $fields);
        return $fields;
    }

    /**
     * Пустое значение снимка (в снимок попадают только поля со значениями).
     */
    private static function isEmptyValue(mixed $value): bool
    {
        if ($value === null || $value === '') return true;
        if (is_array($value)) {
            foreach ($value as $v) {
                if (self::isEmptyValue($v)) return false;
            }
            return true;
        }
        return false;
    }

    /**
     * Каталожные данные элемента: b_catalog_product, цены, остатки по складам.
     * Хранятся под служебными ключами _CATALOG/_PRICES/_STORES.
     */
    private static function captureCatalog(int $elementId, array &$fields): void
    {
        if (!Loader::includeModule('catalog')) {
            return;
        }
        $product = \CCatalogProduct::GetByID($elementId);
        if (is_array($product) && $product) {
            unset($product['ID'], $product['TIMESTAMP_X'], $product['DATE_CREATE'], $product['MODIFIED_BY'], $product['CREATED_BY']);
            foreach ($product as $key => $value) {
                if (self::isEmptyValue($value)) {
                    unset($product[$key]);
                }
            }
            if ($product) {
                $fields['_CATALOG'] = $product;
            }
        }
        $prices = [];
        $rsPrices = \CPrice::GetList([], ['PRODUCT_ID' => $elementId]);
        while ($price = $rsPrices->Fetch()) {
            $prices[] = [
                'CATALOG_GROUP_ID' => (int)$price['CATALOG_GROUP_ID'],
                'PRICE' => $price['PRICE'],
                'CURRENCY' => (string)$price['CURRENCY'],
                'QUANTITY_FROM' => $price['QUANTITY_FROM'],
                'QUANTITY_TO' => $price['QUANTITY_TO'],
            ];
        }
        if ($prices) {
            $fields['_PRICES'] = $prices;
        }
        $stores = [];
        $rsStores = \CCatalogStoreProduct::GetList([], ['PRODUCT_ID' => $elementId]);
        while ($store = $rsStores->Fetch()) {
            if ($store['AMOUNT'] === null || $store['AMOUNT'] === '') continue;
            $stores[] = [
                'STORE_ID' => (int)$store['STORE_ID'],
                'AMOUNT' => $store['AMOUNT'],
            ];
        }
        if ($stores) {
            $fields['_STORES'] = $stores;
        }
    }

    /**
     * Восстановить каталожные данные из снимка (товар, цены, остатки по складам).
     */
    private static function restoreCatalog(int $elementId, array $oldValues): void
    {
        if (!Loader::includeModule('catalog')) {
            return;
        }
        $catalog = $oldValues['_CATALOG'] ?? null;
        if (is_array($catalog) && $catalog) {
            $catalog = array_diff_key($catalog, array_flip(['ID', 'TIMESTAMP_X', 'DATE_CREATE', 'MODIFIED_BY', 'CREATED_BY']));
            if (\CCatalogProduct::GetByID($elementId)) {
                \CCatalogProduct::Update($elementId, $catalog);
            } else {
                $catalog['ID'] = $elementId;
                \CCatalogProduct::Add($catalog);
            }
        }
        $prices = $oldValues['_PRICES'] ?? null;
        if (is_array($prices)) {
            foreach ($prices as $price) {
                if (!is_array($price)) continue;
                $priceTypeId = (int)($price['CATALOG_GROUP_ID'] ?? 0);
                if ($priceTypeId <= 0) continue;
                $priceFields = [
                    'PRODUCT_ID' => $elementId,
                    'CATALOG_GROUP_ID' => $priceTypeId,
                    'PRICE' => (float)($price['PRICE'] ?? 0),
                    'CURRENCY' => (string)($price['CURRENCY'] ?? ''),
                ];
                if (is_numeric($price['QUANTITY_FROM'] ?? null)) $priceFields['QUANTITY_FROM'] = (int)$price['QUANTITY_FROM'];
                if (is_numeric($price['QUANTITY_TO'] ?? null)) $priceFields['QUANTITY_TO'] = (int)$price['QUANTITY_TO'];
                $existingId = 0;
                $rs = \CPrice::GetList([], ['PRODUCT_ID' => $elementId, 'CATALOG_GROUP_ID' => $priceTypeId]);
                while ($existing = $rs->Fetch()) {
                    $existingId = (int)$existing['ID'];
                    break;
                }
                if ($existingId > 0) {
                    \CPrice::Update($existingId, $priceFields);
                } else {
                    \CPrice::Add($priceFields);
                }
            }
        }
        $stores = $oldValues['_STORES'] ?? null;
        if (is_array($stores)) {
            foreach ($stores as $store) {
                if (!is_array($store)) continue;
                $storeId = (int)($store['STORE_ID'] ?? 0);
                if ($storeId <= 0) continue;
                $amount = (float)($store['AMOUNT'] ?? 0);
                $existing = \Bitrix\Catalog\StoreProductTable::getList([
                    'select' => ['ID'],
                    'filter' => ['=PRODUCT_ID' => $elementId, '=STORE_ID' => $storeId],
                    'limit' => 1,
                ])->fetch();
                if ($existing) {
                    \Bitrix\Catalog\StoreProductTable::update((int)$existing['ID'], ['AMOUNT' => $amount]);
                } else {
                    \Bitrix\Catalog\StoreProductTable::add([
                        'PRODUCT_ID' => $elementId,
                        'STORE_ID' => $storeId,
                        'AMOUNT' => $amount,
                    ]);
                }
            }
        }
    }

    /**
     * ID файловых свойств инфоблока (PROPERTY_TYPE=F).
     */
    private static function getFileProps(int $iblockId): array
    {
        if (isset(self::$filePropsCache[$iblockId])) {
            return self::$filePropsCache[$iblockId];
        }
        $props = [];
        if ($iblockId > 0 && Loader::includeModule('iblock')) {
            $res = \CIBlockProperty::GetList([], ['IBLOCK_ID' => $iblockId, 'PROPERTY_TYPE' => 'F']);
            while ($row = $res->Fetch()) {
                $props[] = $row['CODE'] ?: $row['ID'];
            }
        }
        self::$filePropsCache[$iblockId] = $props;
        return $props;
    }

    /**
     * Скопировать все файлы элемента (картинки + файловые свойства)
     * в папку бэкапа. Возвращает карту [имя_поля => относительный путь].
     */
    private function backupElementFiles(int $iblockId, array $oldValues): array
    {
        $fields = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
        foreach (self::getFileProps($iblockId) as $code) {
            $fields[] = 'PROPERTY_' . strtoupper((string)$code) . '_VALUE';
        }
        $result = [];
        foreach ($fields as $field) {
            $value = $oldValues[$field] ?? null;
            foreach ((array)$value as $fileId) {
                $path = History::copyBackupFile((int)$fileId);
                if ($path !== '') {
                    $result[$field . '#' . $fileId] = $path;
                }
            }
        }
        return $result;
    }

    /**
     * Скопировать файлы, заменяемые при обновлении: файловое поле есть
     * в новых значениях и отличается от старого → старый файл может быть
     * удален ядром, сохраняем копию.
     */
    private function backupReplacedFiles(int $iblockId, array $oldValues, array $newValues): array
    {
        $result = [];
        $fileFields = ['PREVIEW_PICTURE', 'DETAIL_PICTURE'];
        foreach (self::getFileProps($iblockId) as $code) {
            $fileFields[] = 'PROPERTY_' . strtoupper((string)$code) . '_VALUE';
        }
        foreach ($fileFields as $field) {
            if (!array_key_exists($field, $newValues)) {
                continue;
            }
            $oldIds = [];
            foreach ((array)($oldValues[$field] ?? []) as $v) {
                if (is_numeric($v)) $oldIds[] = (int)$v;
            }
            $newVal = $newValues[$field];
            // файловые поля приходят как ID/путь/массив MakeFileArray/'false'
            if (is_string($newVal) && $newVal === 'false') {
                $changed = !empty($oldIds);
            } elseif (is_array($newVal)) {
                $changed = true;
                foreach ($newVal as $nv) {
                    if (is_scalar($nv) && is_numeric($nv) && in_array((int)$nv, $oldIds, true)) {
                        // файл не меняется (тот же ID) — бэкап не нужен
                        $changed = false;
                    }
                }
            } else {
                $changed = !(is_scalar($newVal) && in_array((int)$newVal, $oldIds, true));
            }
            if (!$changed) {
                continue;
            }
            foreach ($oldIds as $fileId) {
                $path = History::copyBackupFile($fileId);
                if ($path !== '') {
                    $result[$field . '#' . $fileId] = $path;
                }
            }
        }
        return $result;
    }

    /**
     * Собрать массив полей из снимка элемента: поля + свойства.
     * Файловые значения восстанавливаются из бэкапа (если файл уже
     * удален из b_file) либо по ID исходного файла.
     */
    private function buildUpdateFields(int $iblockId, array $oldValues, array $filesMap): array
    {
        $fileProps = self::getFileProps($iblockId);
        $fields = [];
        $props = [];
        foreach ($oldValues as $key => $value) {
            if (!is_string($key)) {
                continue;
            }
            // служебные снимочные блоки (_CATALOG/_PRICES/_STORES) и ключи,
            // восстанавливаемые отдельно (разделы, каталог) — не поля элемента
            if (str_starts_with($key, '_') || $key === 'IBLOCK_SECTION_LIST') {
                continue;
            }
            $upperKey = strtoupper($key);
            if (str_starts_with($upperKey, 'CATALOG_') || str_starts_with($upperKey, 'STORE_')) {
                continue;
            }
            if (str_starts_with($key, 'PROPERTY_') && str_ends_with($key, '_VALUE')) {
                $code = strtoupper(substr($key, 9, -6));
                if (in_array($code, $fileProps, true)) {
                    $newFileValues = [];
                    foreach ((array)$value as $i => $fileId) {
                        $restored = $this->restoreFileArray($filesMap, $key . '#' . $fileId);
                        $newFileValues[$i] = ($restored !== false) ? $restored : (int)$fileId;
                    }
                    $props[$code] = $newFileValues;
                } else {
                    $props[$code] = $value;
                }
                continue;
            }
            if (str_ends_with($key, '_DESCRIPTION') || str_ends_with($key, '_VALUE')) {
                continue;
            }
            if (in_array($key, ['ID', 'IBLOCK_ID', 'TIMESTAMP_X', 'DATE_CREATE', 'SHOW_COUNTER', 'SHOW_COUNTER_START'], true)) {
                continue;
            }
            if ($key === 'PREVIEW_PICTURE' || $key === 'DETAIL_PICTURE') {
                $fileId = (int)$value;
                if ($fileId > 0) {
                    $restored = $this->restoreFileArray($filesMap, $key . '#' . $fileId);
                    $fields[$key] = ($restored !== false) ? $restored : $fileId;
                } else {
                    $fields[$key] = $value;
                }
                continue;
            }
            $fields[$key] = $value;
        }
        if ($props) {
            $fields['PROPERTY_VALUES'] = $props;
        }
        return $fields;
    }

    /**
     * Абсолютный путь к сохраненной копии файла.
     */
    private static function backupFilePath(string $relative): string
    {
        return History::backupFilePath($relative);
    }

    /**
     * Восстановить файл из бэкапа: MakeFileArray из сохраненной копии.
     * @return array|false массив для CIBlockElement или false
     */
    private function restoreFileArray(array $filesMap, string $key)
    {
        $relative = $filesMap[$key] ?? '';
        if ($relative === '') {
            return false;
        }
        $path = self::backupFilePath($relative);
        if (!file_exists($path)) {
            return false;
        }
        return \CFile::MakeFileArray($path);
    }
}
