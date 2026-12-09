<?php
namespace Awz\Allxls\Api\Chain;

use Bitrix\Main\DI\ServiceLocator;
use Bitrix\Main\Request;
use Bitrix\Main\Loader;
use Bitrix\Main\Engine\ActionFilter;
use Bitrix\Main\Localization\Loc;
use Awz\Allxls\Tables\ProfilesTable;
use Awz\Allxls\Tables\ProfilesHashesTable;
use Awz\Allxls\MapRules;
use Awz\Allxls\Helper\FastXlsReader;
use Awz\Allxls\Helper\FastXmlReader;
use Awz\Allxls\Helper\ProfilesHelper;
use Awz\Allxls\Logger;
use Awz\Allxls\Handlers;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

/**
 * Работа с хешами импорта (дедупликация строк): поиск/сохранение/удаление
 * хешей, хеш в памяти профиля.
 */
class Hashes extends Stats {

    /** @var array|null набор ROW_HASH профиля в памяти (опция HASH_MEM_CACHE=Y, null — не загружен); ключ ROW_HASH => ELEMENT_ID */
    protected ?array $hashMemSet = null;

    /** @var bool набор в памяти недоступен (ошибка БД или превышен лимит) — дедуп запросами в БД */
    protected bool $hashMemFailed = false;

    /** @var string маркер ELEMENT_ID для строк, пропущенных по правилам сопоставления (элемент не создается) */
    protected const HASH_SKIP_MARK = 'skip';


    protected function tracePhase(int $profileId, string $phase, array $context = []): void
    {
        Logger::debug('Фаза импорта: '.$phase, $context + ['profile_id' => $profileId, 'phase' => $phase]);
    }

    /**
     * Активны ли финишные опции профиля (очистка устаревших элементов
     * и/или свойство по завершении): при активных опциях элементы,
     * присутствующие в файле, должны получать актуальный TIMESTAMP_X
     * даже без опции SYSTEM_REPLACE_DATE — иначе финишная очистка
     * считает их «устаревшими» (не было в файле) и деактивирует/удаляет.
     */
    protected function finishCleanActive(array $settings): bool
    {
        if ((string)($settings['DEST_TYPE'] ?? '') !== 'iblock') {
            return false;
        }
        $mode = (string)($settings['FINISH_CLEAN_MODE'] ?? '');
        if (in_array($mode, ['deactivate', 'delete'], true)) {
            return true;
        }
        $propCode = strtoupper(trim((string)($settings['FINISH_SET_PROP_CODE'] ?? '')));
        $propCode = preg_replace('/^PROPERTY_/', '', $propCode);
        return $propCode !== '';
    }

    protected function touchHashElement(int $profileId, string $rowHash, array $settings): void
{
    $finishActive = $this->finishCleanActive($settings);
    if ((string)($settings['SYSTEM_REPLACE_DATE'] ?? 'N') !== 'Y' && !$finishActive) {
        return;
    }
    $__perfT0 = microtime(true);
    try {
        if ($this->hashMemSet !== null) {
            // ELEMENT_ID из набора в памяти (без запроса в БД на каждую строку)
            $rawElementId = (string)($this->hashMemSet[$rowHash] ?? '');
        } else {
            $rawElementId = ProfilesHashesTable::getRowElementId($profileId, $rowHash);
        }
        $elementId = (int)$rawElementId;
        if ($elementId <= 0) {
            // ELEMENT_ID в хеше пуст или это маркер пропуска по правилам
            // (HASH_SKIP_MARK): элемента нет — обновлять нечего
            Logger::debug(
                $rawElementId === 'skip'
                    ? 'Хеш строки с маркером skip (пропуск по правилам в прошлом прогоне) — элемента нет, дата не обновляется'
                    : 'ELEMENT_ID не найден в хеше строки — дата не обновлена',
                ['profile_id' => $profileId, 'row_hash' => $rowHash, 'element_id_raw' => $rawElementId]
            );
            return;
        }
        $settingsAll = (array)($this->profileData['SETTINGS'] ?? []);
        $destType = (string)($settingsAll['DEST_TYPE'] ?? '');
        $entityId = $this->profileEntityId($settingsAll);
        if ($entityId <= 0) return;
        // способ обновления даты: 'sql' — прямой UPDATE, 'update' — старое ядро;
        // при активации только финишными опциями (без SYSTEM_REPLACE_DATE) —
        // всегда sql-режим (быстрый батч в конце хита)
        $touchMode = ((string)($settings['SYSTEM_REPLACE_DATE_MODE'] ?? 'update') === 'sql') ? 'sql' : 'update';
        if ($finishActive && (string)($settings['SYSTEM_REPLACE_DATE'] ?? 'N') !== 'Y') {
            $touchMode = 'sql';
        }
        if ($touchMode === 'sql') {
            // SQL-режим: ID копятся в очередь и сбрасываются одним
            // UPDATE ... IN в конце хита (flushTouchQueue) — вместо
            // отдельного запроса на каждый пропущенный элемент
            $this->touchQueue[(string)$entityId][$elementId] = true;
            return;
        }
        /** @var \Awz\Allxls\Services\Base $entityService */
        $entityService = $this->resolveService($destType);
        // замер времени обновления даты — в импорт-классе
        $this->svcTime('touch', function () use ($entityService, $settings, $elementId, $entityId, $touchMode) {
            Handlers::withImportFlag(function () use ($entityService, $settings, $elementId, $entityId, $touchMode) {
                $entityService->touchElement(
                    (string)$entityId,
                    $elementId,
                    $touchMode
                );
            }, (string)$entityId);
        });
    } catch (\Throwable $e) {
        Logger::error(
            'Ошибка обновления даты неизмененного элемента',
            ['profile_id' => $profileId, 'error' => $e->getMessage()]
        );
    }
    self::perfAccum('touch_hash', microtime(true) - $__perfT0);
}

    /** @var array очередь touch (SYSTEM_REPLACE_DATE_MODE=sql): entityId => [elementId => true] */
    protected array $touchQueue = [];

    /**
     * Сброс очереди touch одним батч-запросом (в конце хита импорта).
     */
    protected function flushTouchQueue(): void
    {
        if (!$this->touchQueue) {
            return;
        }
        $settingsAll = (array)($this->profileData['SETTINGS'] ?? []);
        $destType = (string)($settingsAll['DEST_TYPE'] ?? '');
        foreach ($this->touchQueue as $entityId => $ids) {
            $ids = array_map('intval', array_keys($ids));
            if (!$ids) continue;
            try {
                /** @var \Awz\Allxls\Services\Base $entityService */
                $entityService = $this->resolveService($destType);
                $this->svcTime('touch', function () use ($entityService, $entityId, $ids) {
                    Handlers::withImportFlag(function () use ($entityService, $entityId, $ids) {
                        if (method_exists($entityService, 'touchElements')) {
                            $entityService->touchElements((string)$entityId, $ids);
                        } else {
                            foreach ($ids as $touchId) {
                                $entityService->touchElement((string)$entityId, $touchId, 'sql');
                            }
                        }
                    }, (string)$entityId);
                });
            } catch (\Throwable $e) {
                Logger::error(
                    'Ошибка батч-обновления даты неизмененных элементов',
                    ['entity_id' => $entityId, 'count' => count($ids), 'error' => $e->getMessage()]
                );
            }
        }
        $this->touchQueue = [];
    }
    protected function checkHashSafe(int $profileId, string $rowHash): bool
{
    if ($this->hashMemSet !== null) {
        return isset($this->hashMemSet[$rowHash]);
    }
    try {
        $__perfT0 = microtime(true);
        $result = ProfilesHashesTable::checkRowHash($profileId, $rowHash);
        self::perfAccum('hash_check', microtime(true) - $__perfT0);
        return $result;
    } catch (\Throwable $e) {
        Logger::error(
            'Ошибка проверки хеша строки (дедуп отключен)',
            ['profile_id' => $profileId, 'error' => $e->getMessage()]
        );
        return false;
    }
}
    protected function isHashFinal(int $profileId, string $rowHash): bool
{
    if ($this->hashMemSet !== null) {
        return (string)($this->hashMemSet[$rowHash] ?? '') !== '';
    }
    try {
        $__perfT0 = microtime(true);
        $result = ProfilesHashesTable::getRowElementId($profileId, $rowHash) !== '';
        self::perfAccum('hash_final', microtime(true) - $__perfT0);
        return $result;
    } catch (\Throwable $e) {
        Logger::error(
            'Ошибка чтения ELEMENT_ID хеша строки (строка будет обработана повторно)',
            ['profile_id' => $profileId, 'error' => $e->getMessage()]
        );
        return false;
    }
}
    protected function saveHashSafe(int $profileId, string $rowHash, string $elementId = '', string $entityId = ''): void
{
    try {
        // при активном наборе в памяти: если хеш уже сохранен с тем же
        // ELEMENT_ID — запись в БД не нужна (повторные прогоны не тратят
        // SELECT+INSERT на каждую строку)
        if ($this->hashMemSet !== null && $rowHash !== ''
            && (string)($this->hashMemSet[$rowHash] ?? null) === $elementId) {
            return;
        }
        $__perfT0 = microtime(true);
        ProfilesHashesTable::saveRowHash($profileId, $rowHash, $elementId, $entityId);
        self::perfAccum('hash_save', microtime(true) - $__perfT0);
        if ($this->hashMemSet !== null && $rowHash !== '') {
            // защита по памяти: набор растет на каждый новый хеш в рамках
            // хита (на прогоне-пропуске — 2 хеша на строку); при превышении
            // лимита набор сбрасывается — дедуп уходит на запросы в БД
            if (count($this->hashMemSet) >= \Awz\Allxls\Api\Pimport::HASH_MEM_MAX_ROWS) {
                $this->hashMemSet = null;
                $this->hashMemFailed = true;
                Logger::info(
                    'Набор хешей в памяти превысил лимит — дедуп переведен на запросы в БД',
                    ['profile_id' => $profileId, 'limit' => \Awz\Allxls\Api\Pimport::HASH_MEM_MAX_ROWS]
                );
                return;
            }
            $this->hashMemSet[$rowHash] = $elementId;
        }
    } catch (\Throwable $e) {
        Logger::error(
            'Ошибка сохранения хеша строки (дедуп не работает)',
            ['profile_id' => $profileId, 'element_id' => $elementId, 'entity_id' => $entityId, 'error' => $e->getMessage()]
        );
    }
}
    protected function deleteHashSafe(int $profileId, string $rowHash): void
{
    try {
        ProfilesHashesTable::deleteRowHash($profileId, $rowHash);
        if ($this->hashMemSet !== null) {
            unset($this->hashMemSet[$rowHash]);
        }
    } catch (\Throwable $e) {
        Logger::error(
            'Ошибка удаления хеша строки',
            ['profile_id' => $profileId, 'error' => $e->getMessage()]
        );
    }
}
    protected function usedRowHash(array $row, array $sheetConfig): string
{
    $columns = is_array($sheetConfig['COLUMNS'] ?? null) ? $sheetConfig['COLUMNS'] : [];
    $used = [];
    foreach ($columns as $key => $col) {
        if (($col['INCLUDE'] ?? 'Y') === 'N') continue;
        $maps = is_array($col['MAPS'] ?? null) ? $col['MAPS'] : [];
        $hasMaps = false;
        foreach ($maps as $field) {
            if (trim((string)$field) !== '') {
                $hasMaps = true;
                break;
            }
        }
        if (!$hasMaps) continue;
        $index = (int)filter_var($key, FILTER_SANITIZE_NUMBER_INT);
        $used[$key] = (string)($row[$index] ?? '');
    }
    return $this->rowHash($used);
}
    protected function rowHash(array $row): string
{
    // рекурсивная нормализация: сортировка ключей, приведение к строкам
    $normalize = static function ($value) use (&$normalize) {
        if (is_array($value)) {
            ksort($value);
            return array_map($normalize, $value);
        }
        return (string)$value;
    };
    $json = json_encode($normalize($row), JSON_UNESCAPED_UNICODE);
    return md5($json === false ? serialize($row) : $json);
}
}
