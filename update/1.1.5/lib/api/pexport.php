<?php
namespace Awz\Allxls\Api;

use Bitrix\Main\Loader;
use Bitrix\Main\Localization\Loc;
use Awz\Allxls\Tables\ProfilesTable;
use Awz\Allxls\Tables\RunLogTable;
use Awz\Allxls\Tables\RunHitTable;
use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Awz\Allxls\Services\ExportBase;
use Awz\Allxls\Services\iblockexport;
use Awz\Allxls\MapRules;
use Awz\Allxls\Helper\ProfilesHelper;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

/**
 * Контроллер пошагового экспорта профиля (этап 4, TYPE=export).
 * Экшены:
 *  - awz:allxls.api.pexport.export      — пошаговая выгрузка элементов в файл
 *  - awz:allxls.api.pexport.saveparams  — сохранение параметров запуска
 *  - awz:allxls.api.pexport.finish      — принудительное завершение
 *  - awz:allxls.api.pexport.settings    — настройки экспорта (этап 3): листы + поля
 *  - awz:allxls.api.pexport.savesettings— сохранение настроек экспорта (этап 3)
 *
 * Файл выгрузки: /upload/awz.allxls/export/profile_<id>.xlsx (PhpSpreadsheet).
 * Пошаговость: за один хит выгружается порция элементов (лимит по времени),
 * состояние (индекс листа, последний ID элемента) хранится в SETTINGS['PROCESS_EXPORT'].
 *
 * Источник данных — сервис приёмника (Awz\Allxls\Services\ExportBase, по
 * DEST_TYPE: 'awz.allxls.<dest_type>export' из ServiceLocator, по умолчанию
 * awz.allxls.iblockexport). Подмена — событие onAwzAllxlsResolveExportService.
 * JSON-фильтр выборки (SETTINGS['EXPORT_FILTER'], шаг 2) передается в сервис.
 * Правила обработки колонок — движок импорта Awz\Allxls\MapRules
 * (TYPE=transform|skip: действия преобразования + пропуск строки).
 */
class Pexport extends \Bitrix\Main\Engine\Controller {

    use Utf8ErrorTrait;

    /** @var array накопительная статистика */
    protected array $processStats = [];
    /** @var array список ошибок */
    protected array $processErrors = [];
    /** @var array тайминги хита экспорта (сек накопительно): fetch/rows/write */
    protected array $hitTimings = [];
    /** @var int строк обработано за хит (для таймингов) */
    protected int $hitRows = 0;
    /** @var float время старта хита (для unaccounted) */
    protected float $hitStartedAt = 0;

    /** @var int запись журнала запусков cron-прогона (передается Runner'ом) */
    protected int $runLogId = 0;

    /**
     * История запусков: привязка хитов к записи прогона (Runner).
     * @param int $id
     */
    public function setRunLogId(int $id): void
    {
        $this->runLogId = $id;
    }

    /**
     * Накопление тайминга этапа хита (ключ → сек).
     */
    protected function addTiming(string $key, float $startedAt): void
    {
        $this->hitTimings[$key] = ($this->hitTimings[$key] ?? 0) + (microtime(true) - $startedAt);
    }

    /**
     * Лог таймингов хита (диагностика скорости выгрузки).
     */
    protected function logHitTiming(int $id, string $suffix = ''): void
    {
        $timingsMs = [];
        foreach ($this->hitTimings as $key => $sec) {
            $timingsMs[$key] = round($sec * 1000, 1);
        }
        $totalMs = 0;
        if ($this->hitStartedAt > 0) {
            $totalMs = round((microtime(true) - $this->hitStartedAt) * 1000, 1);
        }
        $unaccountedMs = round(max(0, $totalMs - array_sum($this->hitTimings) * 1000), 1);
        \Awz\Allxls\Logger::debug('pexport.export: hit timing'.$suffix, [
            'profile_id' => $id,
            'rows' => $this->hitRows,
            'total_ms' => $totalMs,
            'timings_ms' => $timingsMs,
            'unaccounted_ms' => $unaccountedMs,
        ]);
    }

    public function __construct(\Bitrix\Main\Request $request = null)
    {
        \Bitrix\Main\Loader::includeModule('awz.allxls');
        parent::__construct($request);
        self::ensureTypeColumn();
    }

    protected function init()
    {
        // Включаем readonly-режим для сессии ДО инициализации родительского контроллера
        if (!defined('BX_SECURITY_SESSION_READONLY')) {
            define('BX_SECURITY_SESSION_READONLY', true);
        }

        parent::init();
    }

    /**
     * Защита от ручного запуска, пока профиль выполняется cron-процессом.
     *
     * @param int $id ID профиля
     * @param bool $allowFromCron true — вызов из cron-процесса
     * @return bool false — доступ запрещен (ошибка добавлена)
     */
    protected function cronRunGuard(int $id, bool $allowFromCron = false): bool
    {
        if ($id <= 0) return true;
        if (!\Awz\Allxls\Cron\Runner::isProfileLocked($id)) return true;
        if ($allowFromCron) return true;
        // блокировка без обновления статистики дольше 3 минут — cron считается
        // упавшим: ручное продолжение разрешено, блокировка и счетчик падений
        // сбрасываются (ручное вмешательство = восстановление)
        if (!\Awz\Allxls\Cron\Runner::isCronAlive($id)) {
            \Awz\Allxls\Cron\Runner::releaseLock($id);
            \Awz\Allxls\Cron\Runner::resetCronFalls($id);
            return true;
        }
        $this->addError(new \Bitrix\Main\Error(
            Loc::getMessage('AWZ_ALLXLS_API_PEXPORT_CRON_LOCKED'),
            'CRON_RUNNING'
        ));
        return false;
    }

    /**
     * Защита от изменения настроек профиля с незавершенной выгрузкой
     * (PROCESS_EXPORT.DONE != Y и есть прогресс): работающий экспорт
     * перезаписывает SETTINGS своим состоянием — изменения терялись бы молча.
     *
     * @param int $id ID профиля
     * @return bool true — выгрузка не завершена (ошибка добавлена)
     */
    protected function processNotDoneGuard(int $id): bool
    {
        if ($id <= 0) return false;
        try {
            $row = ProfilesTable::getRow([
                'select' => ['SETTINGS'],
                'filter' => ['=ID' => $id],
            ]);
            if (!$row) return false;
            $st = is_array($row['SETTINGS'] ?? null) ? $row['SETTINGS'] : [];
            $proc = is_array($st['PROCESS_EXPORT'] ?? null) ? $st['PROCESS_EXPORT'] : [];
            $unfinished = (($proc['DONE'] ?? 'Y') !== 'Y')
                && ((int)($proc['PROCESSED'] ?? 0) > 0 || (string)($proc['LAST_ID'] ?? '') !== '');
            if (!$unfinished) return false;
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PROFILES_PROCESS_NOT_DONE'),
                'PROCESS_NOT_DONE'
            ));
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Миграция: добавление колонки TYPE в таблицу профилей (для существующих установок).
     */
    public static function ensureTypeColumn(): void
    {
        static $checked = false;
        if ($checked) return;
        $checked = true;
        try {
            $conn = \Bitrix\Main\Application::getConnection();
            if (!$conn->isTableExists(ProfilesTable::getTableName())) return;
            $columns = $conn->getTableFields(ProfilesTable::getTableName());
            if (!isset($columns['TYPE'])) {
                $conn->queryExecute(
                    "ALTER TABLE ".ProfilesTable::getTableName()
                    ." ADD COLUMN TYPE varchar(10) NOT NULL DEFAULT 'import'"
                );
            }
        } catch (\Throwable $e) {
            // игнорируем: колонка может быть добавлена штатной установкой
        }
    }

    /**
     * Проверка прав модуля перед действием (защита от IDOR:
     * выгрузка/настройки чужого профиля без права). Чтение настроек —
     * ACTION_EXPORT_VIEW, запуск выгрузки — ACTION_EXPORT_LOAD,
     * изменение параметров/настроек/завершение — ACTION_EXPORT_EDIT.
     *
     * @param \Bitrix\Main\Engine\Action $action
     * @return bool
     */
    protected function processBeforeAction(\Bitrix\Main\Engine\Action $action)
    {
        if (!parent::processBeforeAction($action)) return false;

        $name = (string)$action->getName();
        if ($name === 'forward') return true;

        $viewActions = ['settings' => true, 'colsettings' => true];
        $loadActions = ['export' => true];
        $editActions = ['savesettings' => true, 'saveparams' => true, 'finish' => true];

        if (isset($viewActions[$name])) {
            if (!AccessController::can(0, ActionDictionary::ACTION_EXPORT_VIEW)) {
                $this->addError(new \Bitrix\Main\Error('Доступ запрещен', 'ACCESS_DENIED'));
                return false;
            }
            return true;
        }
        if (isset($loadActions[$name])) {
            // запуск — LOAD; пользователю с VIEW но без LOAD выгрузка недоступна
            if (!AccessController::can(0, ActionDictionary::ACTION_EXPORT_LOAD)) {
                $this->addError(new \Bitrix\Main\Error('Доступ запрещен', 'ACCESS_DENIED'));
                return false;
            }
            return true;
        }
        if (isset($editActions[$name])) {
            if (!AccessController::can(0, ActionDictionary::ACTION_EXPORT_EDIT)) {
                $this->addError(new \Bitrix\Main\Error('Доступ запрещен', 'ACCESS_DENIED'));
                return false;
            }
            return true;
        }
        return true;
    }

    public function configureActions()
    {
        return [
            'export' => [
                'prefilters' => [
                    new \Bitrix\Main\Engine\ActionFilter\Authentication(),
                    new \Bitrix\Main\Engine\ActionFilter\CloseSession(),
                ]
            ],
            'settings' => [
                'prefilters' => [
                    new \Bitrix\Main\Engine\ActionFilter\Authentication(),
                    new \Bitrix\Main\Engine\ActionFilter\CloseSession(),
                ]
            ],
            'savesettings' => [
                'prefilters' => [
                    new \Bitrix\Main\Engine\ActionFilter\Authentication(),
                    new \Bitrix\Main\Engine\ActionFilter\CloseSession(),
                ]
            ],
            'colsettings' => [
                'prefilters' => [
                    new \Bitrix\Main\Engine\ActionFilter\Authentication(),
                    new \Bitrix\Main\Engine\ActionFilter\CloseSession(),
                ]
            ],
        ];
    }


    /**
     * Резолв сервиса-источника экспорта по DEST_TYPE профиля.
     *
     * Код сервиса: 'awz.allxls.<dest_type>export' (по умолчанию iblockexport).
     * Подмена/расширение — событие D7 onAwzAllxlsResolveExportService
     * (обработчик меняет параметр service — объект Services\ExportBase —
     * и добавляет EventResult(SUCCESS, [])).
     *
     * @param array $settings настройки профиля
     * @return ExportBase
     */
    protected function resolveService(array $settings): ExportBase
    {
        $destType = (string)($settings['DEST_TYPE'] ?? 'iblock');
        if ($destType === '') $destType = 'iblock';
        $service = null;
        $code = 'awz.allxls.'.$destType.'export';
        try {
            $locator = \Bitrix\Main\DI\ServiceLocator::getInstance();
            if ($locator->has($code)) {
                $service = $locator->get($code);
            }
        } catch (\Throwable $e) {
            $service = null;
        }
        if (!$service instanceof ExportBase) {
            \Awz\Allxls\Logger::warning('pexport.resolveService: service not registered, fallback to iblockexport', [
                'dest_type' => $destType, 'code' => $code,
            ]);
            $service = new iblockexport();
        }

        $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsResolveExportService', [
            'dest_type' => $destType,
            'service' => $service,
        ]);
        $event->send();
        foreach ($event->getResults() as $result) {
            if ($result->getType() === \Bitrix\Main\EventResult::SUCCESS) {
                $params = $result->getParameters();
                if (isset($params['service']) && $params['service'] instanceof ExportBase) {
                    $service = $params['service'];
                }
            }
        }
        return $service;
    }

    /**
     * ID сущности-источника из настроек профиля: для DEST_TYPE=hlblock —
     * HLBLOCK_ID, для DEST_TYPE=orm — путь к файлу ORM-класса (ORM_FILE),
     * иначе — IBLOCK_ID.
     *
     * @param array $settings настройки профиля
     * @return string
     */
    protected function getEntityId(array $settings): string
    {
        $destType = (string)($settings['DEST_TYPE'] ?? '');
        if ($destType === 'hlblock') {
            return (string)($settings['HLBLOCK_ID'] ?? 0);
        }
        if ($destType === 'orm') {
            return trim(str_replace('\\', '/', (string)($settings['ORM_FILE'] ?? '')));
        }
        return (string)($settings['IBLOCK_ID'] ?? 0);
    }

    /**
     * JSON-фильтр выборки элементов (шаг 2) в виде массива.
     *
     * @param array $settings настройки профиля
     * @return array (невалидный/пустой JSON — пустой массив)
     */
    protected function getExportFilter(array $settings): array
    {
        $raw = trim((string)($settings['EXPORT_FILTER'] ?? ''));
        if ($raw === '') return [];
        try {
            $decoded = \Bitrix\Main\Web\Json::decode($raw);
            return is_array($decoded) ? $decoded : [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Итоговый фильтр выборки записей для сервиса экспорта.
     *
     * База — JSON-фильтр профиля (SETTINGS['EXPORT_FILTER'], шаг 2).
     * Финальный фильтр можно изменить обработчиком события D7
     * onAwzAllxlsBuildExportFilter (модуль awz.allxls):
     *
     *   EventManager::getInstance()->addEventHandler(
     *       'awz.allxls', 'onAwzAllxlsBuildExportFilter',
     *       function (\Bitrix\Main\Event $event) {
     *           $filter = $event->getParameter('filter');   // текущий массив фильтра
     *           $filter['ACTIVE'] = 'Y';                    // ... свои условия
     *           $event->setParameter('filter', $filter);
     *           $event->addResult(new \Bitrix\Main\EventResult(
     *               \Bitrix\Main\EventResult::SUCCESS, []
     *           ));
     *       }
     *   );
     *
     * Параметры события: id (ID профиля), dest_type, entity_id, filter, settings.
     *
     * @param int $id ID профиля
     * @param array $settings настройки профиля
     * @return array фильтр в формате сервиса-источника
     */
    protected function buildExportFilter(int $id, array $settings): array
    {
        $destType = (string)($settings['DEST_TYPE'] ?? 'iblock');
        $entityId = (string)$this->getEntityId($settings);
        $filter = $this->getExportFilter($settings);

        $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsBuildExportFilter', [
            'id' => $id,
            'dest_type' => $destType,
            'entity_id' => $entityId,
            'filter' => $filter,
            'settings' => $settings,
        ]);
        $event->send();
        foreach ($event->getResults() as $result) {
            $params = $result->getParameters();
            if (isset($params['filter']) && is_array($params['filter'])) {
                $filter = $params['filter'];
            }
        }
        return $filter;
    }

    /**
     * Настройки экспорта (этап 3): сохраненные листы + список полей инфоблока.
     *
     * @param int $id ID профиля
     * @return array|null
     */
    public function settingsAction(int $id = 0)
    {
        $id = (int)$id;
        $profile = $this->getProfile($id);
        if ($profile === null) return null;

        $settings = $profile['SETTINGS'] ?? null;

        // список полей для выбора — из сервиса-источника экспорта,
        // расширение/замена — обработчиком события onAwzAllxlsGetExportFields
        $groups = $this->getExportFields($id, $profile, is_array($settings) ? $settings : []);

        return [
            'id' => $id,
            'iblock_id' => (int)($settings['IBLOCK_ID'] ?? 0),
            'sheets' => is_array($settings['EXPORT_SHEETS'] ?? null) ? $settings['EXPORT_SHEETS'] : [],
            'groups' => $groups,
            'json_template' => (string)($settings['EXPORT_JSON_TEMPLATE'] ?? ''),
        ];
    }

    /**
     * Группированный список полей источника для селектов колонок (шаг 3).
     *
     * База — сервис-источник экспорта (Services\ExportBase::getFields,
     * для iblockexport — ProfilesHelper::getFieldGroups: базовые поля +
     * свойства инфоблока + цены/каталог/склады + событие onAwzAllxlsGetProfileFields).
     *
     * Расширение/замена списка — обработчиком события D7
     * onAwzAllxlsGetExportFields (модуль awz.allxls):
     *
     *   EventManager::getInstance()->addEventHandler(
     *       'awz.allxls', 'onAwzAllxlsGetExportFields',
     *       function (\Bitrix\Main\Event $event) {
     *           $groups = $event->getParameter('GROUPS');
     *           $groups[] = ['NAME' => 'Мои поля', 'ITEMS' => [['ID' => 'MY_FIELD', 'NAME' => 'Мое поле']]];
     *           $event->setParameter('GROUPS', $groups);
     *           $event->addResult(new \Bitrix\Main\EventResult(
     *               \Bitrix\Main\EventResult::SUCCESS, []
     *           ));
     *       }
     *   );
     *
     * Параметры события: PROFILE_ID, DEST_TYPE, ENTITY_ID, GROUPS, SETTINGS.
     *
     * @param int $id ID профиля
     * @param array $profile строка профиля
     * @param array $settings настройки профиля
     * @return array
     */
    protected function getExportFields(int $id, array $profile, array $settings): array
    {
        $service = $this->resolveService($settings);
        $entityId = (string)$this->getEntityId($settings);
        $groups = $service->getFields($entityId);
        if (!$groups) {
            \Awz\Allxls\Logger::warning('pexport.getExportFields: empty field groups', [
                'profile_id' => $id,
                'dest_type' => (string)($settings['DEST_TYPE'] ?? ''),
                'entity_id' => $entityId,
                'service' => get_class($service),
            ]);
        }

        $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsGetExportFields', [
            'PROFILE_ID' => $id,
            'DEST_TYPE' => (string)($settings['DEST_TYPE'] ?? 'iblock'),
            'ENTITY_ID' => $entityId,
            'GROUPS' => $groups,
            'SETTINGS' => $settings,
        ]);
        $event->send();
        foreach ($event->getResults() as $result) {
            if ($result->getType() === \Bitrix\Main\EventResult::SUCCESS) {
                $params = $result->getParameters();
                if (is_array($params['GROUPS'] ?? null)) {
                    $groups = $params['GROUPS'];
                }
            }
        }
        return $groups;
    }

    /**
     * Сохранение настроек экспорта (этап 3).
     * Структура листа: {NAME: имя листа, COLUMNS: [{NAME: заголовок колонки, FIELD: поле}]}
     *
     * @param int $id ID профиля
     * @param array $sheets листы экспорта
     * @return array|null
     */
    public function saveSettingsAction(int $id = 0, array $sheets = [], string $json_template = '')
    {
        $id = (int)$id;
        if ($this->processNotDoneGuard($id)) return null;
        $profile = $this->getProfile($id);
        if ($profile === null) return null;

        $settings = $profile['SETTINGS'] ?? null;
        if (!is_array($settings)) $settings = [];

        // CSV: лист может быть только один
        $filePath = (string)($settings['FILE_PATH'] ?? '');
        $isCsv = $filePath !== '' && strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'csv';
        if ($isCsv) {
            $sheets = array_slice($sheets, 0, 1);
        }

        // JSON/XML-шаблон корня выгрузки (макросы #<ИМЯ ЛИСТА>#) — для форматов json и xml
        if (in_array(strtolower(pathinfo($filePath, PATHINFO_EXTENSION)), ['json', 'xml'], true)) {
            $settings['EXPORT_JSON_TEMPLATE'] = trim($json_template);
        } else {
            $settings['EXPORT_JSON_TEMPLATE'] = '';
        }

        $normalized = [];
        $sheetNum = 0;
        foreach ($sheets as $sheet) {
            if (!is_array($sheet)) continue;
            $name = trim((string)($sheet['NAME'] ?? ''));
            if ($name === '') $name = 'SHEET'.($sheetNum + 1);

            $columns = [];
            $isXmlExport = strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'xml';
            foreach ((array)($sheet['COLUMNS'] ?? []) as $col) {
                if (!is_array($col)) continue;
                $colName = trim((string)($col['NAME'] ?? ''));
                // шаблонная колонка XML: тег с атрибутами в имени колонки,
                // каждый ### — слот со своим полем и настройками
                $isTplCol = $isXmlExport
                    && (strpos($colName, '###') !== false || strpos($colName, '<') !== false);
                $field = trim((string)($col['FIELD'] ?? ''));
                if ($field === '' && !$isTplCol) continue;

                // опции обработки значения (шестеренка в настройке колонок)
                $case = (string)($col['CASE'] ?? '');
                if (!in_array($case, ['lower', 'upper', 'firstupper'], true)) $case = '';

                // правила обработки — полный формат импорта (MapRules):
                // TYPE=transform (действие преобразования) и TYPE=skip (пропуск строки)
                $rules = self::normalizeExportRules((array)($col['RULES'] ?? []));

                // разделитель пути разделов (Категория 1/Подкатегория) — опция
                // полей разделов IBLOCK_SECTION/IBLOCK_SECTION_PARENT/CATEGORY_PATH
                $pathDelimeter = (string)($col['PATH_DELIMETER'] ?? '|');
                if ($pathDelimeter === '') $pathDelimeter = '|';
                // что выводить для раздела: '' (название) | id | code | xml_id
                $sectionValue = (string)($col['SECTION_VALUE'] ?? '');
                if (!in_array($sectionValue, ['', 'id', 'code', 'xml_id'], true)) $sectionValue = '';

                // XML-опции колонки (выгрузка .xml): тег/шаблон, поля
                // значения атрибута и тега, формат текста (escape|cdata)
                $xmlTag = trim((string)($col['XML_TAG'] ?? ''));
                $xmlAttrField = trim((string)($col['XML_ATTR_FIELD'] ?? ''));
                $xmlValueField = trim((string)($col['XML_VALUE_FIELD'] ?? ''));
                $xmlTextMode = (string)($col['XML_TEXT_MODE'] ?? 'escape');
                if (!in_array($xmlTextMode, ['escape', 'cdata', 'none'], true)) $xmlTextMode = 'escape';

                // формат вывода изображений/файлов колонки (PIC_MODE)
                $picMode = (string)($col['PIC_MODE'] ?? 'path');
                if (!in_array($picMode, ['path', 'id', 'name', 'external_id'], true)) $picMode = 'path';

                // слоты шаблонной колонки (### в имени): поле + свои настройки
                $xmlSlots = [];
                if ($isTplCol) {
                    foreach ((array)($col['XML_SLOTS'] ?? []) as $slot) {
                        if (!is_array($slot)) continue;
                        $slotField = trim((string)($slot['FIELD'] ?? ''));
                        if ($slotField === '') continue;
                        $slotCase = (string)($slot['CASE'] ?? '');
                        if (!in_array($slotCase, ['lower', 'upper', 'firstupper'], true)) $slotCase = '';
                        $slotPathDlmtr = (string)($slot['PATH_DELIMETER'] ?? '|');
                        if ($slotPathDlmtr === '') $slotPathDlmtr = '|';
                        $slotSectionValue = (string)($slot['SECTION_VALUE'] ?? '');
                        if (!in_array($slotSectionValue, ['', 'id', 'code', 'xml_id'], true)) $slotSectionValue = '';
                        $slotPicMode = (string)($slot['PIC_MODE'] ?? 'path');
                        if (!in_array($slotPicMode, ['path', 'id', 'name', 'external_id'], true)) $slotPicMode = 'path';
                        $xmlSlots[] = [
                            'FIELD' => $slotField,
                            'TRIM' => (($slot['TRIM'] ?? '') === 'Y') ? 'Y' : 'N',
                            'CASE' => $slotCase,
                            'DELIMETER' => (string)($slot['DELIMETER'] ?? ', '),
                            'PATH_DELIMETER' => $slotPathDlmtr,
                            'SECTION_VALUE' => $slotSectionValue,
                            'XML_TEXT_MODE' => in_array((string)($slot['XML_TEXT_MODE'] ?? 'escape'), ['escape', 'cdata', 'none'], true)
                                ? (string)($slot['XML_TEXT_MODE'] ?? 'escape') : 'escape',
                            'PIC_MODE' => $slotPicMode,
                            'RULES' => self::normalizeExportRules((array)($slot['RULES'] ?? [])),
                        ];
                    }
                }

                $columns[] = [
                    'NAME' => $colName,
                    'FIELD' => $field,
                    'ACTIVE' => (($col['ACTIVE'] ?? 'Y') === 'N') ? 'N' : 'Y',
                    'TRIM' => (($col['TRIM'] ?? '') === 'Y') ? 'Y' : 'N',
                    'CASE' => $case,
                    'DELIMETER' => (string)($col['DELIMETER'] ?? ', '),
                    'PATH_DELIMETER' => $pathDelimeter,
                    'SECTION_VALUE' => $sectionValue,
                    'XML_TAG' => $xmlTag,
                    'XML_ATTR_FIELD' => $xmlAttrField,
                    'XML_VALUE_FIELD' => $xmlValueField,
                    'XML_TEXT_MODE' => $xmlTextMode,
                    'PIC_MODE' => $picMode,
                    'XML_SLOTS' => $xmlSlots,
                    'RULES' => $rules,
                ];
            }
            if (!$columns) continue;

            $normalized['SHEET'.(++$sheetNum)] = [
                'NAME' => $name,
                'COLUMNS' => $columns,
            ];
        }

        if (!$normalized) {
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PEXPORT_SHEETS_EMPTY'),
                'SHEETS_EMPTY'
            ));
            return null;
        }

        $settings['EXPORT_SHEETS'] = $normalized;

        $result = ProfilesTable::update($id, ['SETTINGS' => $settings]);
        if ($result->isSuccess()) {
            return [
                'id' => $id,
                'sheets' => $normalized,
                'nextStepUrl' => '/bitrix/admin/awz_allxls_profiles_edit.php?id='.$id.'&step=4&lang='.LANGUAGE_ID
            ];
        }
        foreach ($result->getErrors() as $error) {
            $this->addError($error);
        }
        return null;
    }

    /**
     * HTML настроек колонки выгрузки для всплывающего окна (этап 3, экспорт).
     * Окно и правила оформлены как в импорте: те же классы awz-allxls-mapdlg
     * и тот же конструктор правил BX.TreeConditions (действие — пропуск строки).
     *
     * @param int   $id     ID профиля
     * @param int   $sheet  индекс листа (0..N-1)
     * @param int   $col    индекс колонки (0..N-1)
     * @param array $column текущая колонка с клиента (несохраненные изменения:
     *                      новая колонка еще не записана в EXPORT_SHEETS)
     * @return array|null
     */
    public function colsettingsAction(int $id = 0, int $sheet = 0, int $col = 0, array $columnCfg = [], int $slot = -1)
    {
        $id = (int)$id;
        $profile = $this->getProfile($id);
        if ($profile === null) return null;

        $settings = $profile['SETTINGS'] ?? null;
        $sheets = array_values(is_array($settings['EXPORT_SHEETS'] ?? null) ? $settings['EXPORT_SHEETS'] : []);
        $sheetCfg = $sheets[$sheet] ?? null;
        $column = is_array($sheetCfg) ? ((array)($sheetCfg['COLUMNS'] ?? [])[$col] ?? null) : null;
        // колонки еще нет в сохраненных настройках (добавлена на шаге 3 и не
        // сохранена) — используем текущее состояние с клиента; состояние с
        // клиента приоритетно всегда (диалог открыт из несохраненной формы —
        // правки до нажатия «Сохранить» на шаге не должны теряться)
        $clientCfg = (is_array($columnCfg)
            && (trim((string)($columnCfg['FIELD'] ?? '')) !== '' || self::isXmlTemplateColumn($columnCfg)))
            ? $columnCfg : null;
        $slotMode = ($slot >= 0);
        if ($slotMode) {
            // слот шаблонной колонки (### в имени): настройки читаются из слота
            $slotCfg = is_array($column) ? ((array)($column['XML_SLOTS'] ?? [])[$slot] ?? null) : null;
            $column = $clientCfg ?: ($slotCfg ?: $column);
        } else {
            $column = $clientCfg ?: $column;
        }
        if (!$column) {
            $this->addError(new \Bitrix\Main\Error('Колонка не найдена', 'COL_NOT_FOUND'));
            return null;
        }

        $name = (string)($column['NAME'] ?? '');
        if ($name === '') $name = (string)($column['FIELD'] ?? '');

        $trim = (($column['TRIM'] ?? 'N') === 'Y') ? ' checked' : '';
        $case = (string)($column['CASE'] ?? '');
        $dlmtr = (string)($column['DELIMETER'] ?? ', ');
        // опции полей разделов: разделитель пути + какое значение выводить
        $pathDlmtr = (string)($column['PATH_DELIMETER'] ?? '|');
        if ($pathDlmtr === '') $pathDlmtr = '|';
        $sectionValue = (string)($column['SECTION_VALUE'] ?? '');
        if (!in_array($sectionValue, ['', 'id', 'code', 'xml_id'], true)) $sectionValue = '';
        $field = (string)($column['FIELD'] ?? '');

        // XML-опции колонки (только для выгрузки .xml)
        $isXmlExport = $this->exportFileExt(is_array($settings) ? $settings : []) === 'xml';
        $xmlTextMode = (string)($column['XML_TEXT_MODE'] ?? 'escape');
        if (!in_array($xmlTextMode, ['escape', 'cdata', 'none'], true)) $xmlTextMode = 'escape';

        // опция формата изображений — только для файловых полей
        $isFileField = false;
        try {
            $service = $this->resolveService(is_array($settings) ? $settings : []);
            $fileFields = $service->getFileFields((string)$this->getEntityId(is_array($settings) ? $settings : []));
            $isFileField = in_array($field, $fileFields, true);
        } catch (\Throwable $e) {
            $isFileField = false;
        }
        $picMode = (string)($column['PIC_MODE'] ?? 'path');
        if (!in_array($picMode, ['path', 'id', 'name', 'external_id'], true)) $picMode = 'path';

        // многозначность поля: разделитель множ. значения показывается
        // только для полей, где значений может быть несколько
        $iblockId = (int)($settings['IBLOCK_ID'] ?? 0);
        $isMulti = self::isMultiExportField($field, $iblockId);
        // поле раздела: опции пути и значения раздела
        $isSectionField = in_array($field, ['IBLOCK_SECTION', 'IBLOCK_SECTION_PARENT', 'CATEGORY_PATH'], true);
        // правила приводим к формату импорта (MapRules) — старые форматы конвертируются
        $rules = self::normalizeExportRules(
            (isset($column['RULES']) && is_array($column['RULES'])) ? $column['RULES'] : []
        );

        $uniq = 'awz_exp_cond_' . md5($id . '|export|' . $sheet . '|' . $col) . '_' . mt_rand(1000, 999999);

        // источники условий и макросы — по колонкам листа (формат импорта:
        // ключ колонки = код поля, HEADER = заголовок колонки)
        $pseudoColumns = [];
        foreach ((array)($sheetCfg['COLUMNS'] ?? []) as $colKey => $colCfg) {
            if (!is_array($colCfg)) continue;
            $field = (string)($colCfg['FIELD'] ?? '');
            if ($field === '') continue;
            $pseudoColumns[$field] = [
                'LETTER' => (string)($colKey + 1),
                'HEADER' => (string)($colCfg['NAME'] ?? ''),
                'ALIAS' => '',
            ];
        }
        $condRules = self::buildExportCondRules($pseudoColumns, (string)($column['FIELD'] ?? ''));
        $condValues = \Awz\Allxls\Api\Map::buildCondValues($rules);
        $macros = self::buildExportMacros($pseudoColumns);

        ob_start();
        ?>
        <div class="awz-allxls-mapdlg">
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Обрезать пробелы:</label>
                <input type="checkbox" name="MAP_TRIM"<?=$trim?> value="Y">
            </div>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Регистр значения:</label>
                <select name="MAP_CASE">
                    <option value="">как есть</option>
                    <option value="lower"<?=$case === 'lower' ? ' selected' : ''?>>нижний</option>
                    <option value="upper"<?=$case === 'upper' ? ' selected' : ''?>>ВЕРХНИЙ</option>
                    <option value="firstupper"<?=$case === 'firstupper' ? ' selected' : ''?>>Заглавная (первая буква)</option>
                </select>
            </div>
            <?if ($isMulti) {?>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Разделитель множ. значения:</label>
                <input type="text" name="DELIMETER" value="<?=htmlspecialcharsbx($dlmtr)?>">
            </div>
            <?}?>
            <?if ($isSectionField) {?>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Значение раздела:</label>
                <select name="SECTION_VALUE">
                    <option value=""<?=$sectionValue === '' ? ' selected' : ''?>>Название</option>
                    <option value="id"<?=$sectionValue === 'id' ? ' selected' : ''?>>ID</option>
                    <option value="code"<?=$sectionValue === 'code' ? ' selected' : ''?>>Символьный код</option>
                    <option value="xml_id"<?=$sectionValue === 'xml_id' ? ' selected' : ''?>>Внешний код</option>
                </select>
            </div>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Разделитель пути раздела:</label>
                <input type="text" name="PATH_DELIMETER" value="<?=htmlspecialcharsbx($pathDlmtr)?>">
            </div>
            <?}?>

            <?if ($isFileField) {?>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Формат изображения:</label>
                <select name="PIC_MODE">
                    <option value="path"<?=$picMode === 'path' ? ' selected' : ''?>>Путь к изображению</option>
                    <option value="id"<?=$picMode === 'id' ? ' selected' : ''?>>ID файла</option>
                    <option value="name"<?=$picMode === 'name' ? ' selected' : ''?>>Имя файла</option>
                    <option value="external_id"<?=$picMode === 'external_id' ? ' selected' : ''?>>Внешний код файла</option>
                </select>
            </div>
            <?}?>

            <?if ($isXmlExport) {?>
            <div class="awz-allxls-mapdlg__section">XML</div>
            <?if ($slotMode) {?>
            <div style="color:#8a94a6;font-size:11px;padding:2px 0 6px;">Слот <b>###<?=($slot + 1)?></b> шаблона в имени колонки — значение подставляется на место этого ###</div>
            <?}?>
            <div class="awz-allxls-mapdlg__row">
                <label class="awz-allxls-mapdlg__label">Текст тега:</label>
                <select name="XML_TEXT_MODE">
                    <option value="escape"<?=$xmlTextMode === 'escape' ? ' selected' : ''?>>Экранирование спецсимволов</option>
                    <option value="cdata"<?=$xmlTextMode === 'cdata' ? ' selected' : ''?>>CDATA</option>
                    <option value="none"<?=$xmlTextMode === 'none' ? ' selected' : ''?>>Без преобразования</option>
                </select>
            </div>
            <?}?>

            <div class="awz-allxls-mapdlg__section">Правила обработки</div>

            <form id="<?= $uniq ?>_form" data-map-cond-form onsubmit="return false;">
                <div id="<?= $uniq ?>"></div>
            </form>
            <script>
                (window.AwzAllxlsMapCondQueue = window.AwzAllxlsMapCondQueue || []).push({
                    container: '<?= $uniq ?>',
                    form: '<?= $uniq ?>_form',
                    prefix: 'maprule',
                    rules: <?= \Bitrix\Main\Web\Json::encode($condRules) ?>,
                    values: <?= \Bitrix\Main\Web\Json::encode($condValues) ?>,
                    macros: <?= \Bitrix\Main\Web\Json::encode($macros) ?>
                });
            </script>
            <style>
            <?foreach(\Awz\Allxls\Api\Map::getRuleActions(true) as $visibleId=>$visibleAr){?>
                <?foreach(['aval','aval2'] as $action){?>
                    <?if(!in_array($action, $visibleAr)){?>
                    .awz-allxls-mapdlg a[data-a="<?=$visibleId?>"][data-inp="<?=$action?>"], .awz-allxls-mapdlg a[data-a="<?=$visibleId?>"][data-inp="<?=$action?>"] + input + a {display: none!important;}
                    <?}?>
                <?}?>
            <?}?>
            <?foreach(\Awz\Allxls\Api\Map::getRuleOperators(true) as $visibleId=>$visibleAr){?>
                <?foreach(['value','value2'] as $action){?>
                    <?if(!in_array($action, $visibleAr)){?>
                    .awz-allxls-mapdlg a[data-op="<?=$visibleId?>"][data-inp="<?=$action?>"], .awz-allxls-mapdlg a[data-op="<?=$visibleId?>"][data-inp="<?=$action?>"] + input + a {display: none!important;}
                    <?}?>
                <?}?>
            <?}?>
            </style>
        </div>
        <?php
        $html = ob_get_clean();

        return [
            'id' => $id,
            'sheet' => $sheet,
            'col' => $col,
            'name' => $name,
            'html' => $html,
        ];
    }

    /**
     * Описания контролов BX.TreeConditions для правил экспорта (как в импорте).
     * Доступные правила: transform (действие преобразования значения) и
     * skip (пропуск строки); условия — по любой колонке листа (SOURCE),
     * вложенные группы без ограничений.
     *
     * @param array $columns псевдоколонки листа (код поля => {LETTER, HEADER})
     * @param string $from код поля текущей колонки
     * @return array
     */
    public static function buildExportCondRules(array $columns = [], string $from = ''): array
    {
        $currentSourceValues = \Awz\Allxls\Api\Map::getRuleCurrentValues([], $columns, $from, '');

        $groupVisual = [
            'controls' => ['fLevel', 'notLevel'],
            'values' => [
                ['fLevel' => 'AND', 'notLevel' => 'N'],
                ['fLevel' => 'OR', 'notLevel' => 'N'],
                ['fLevel' => 'AND', 'notLevel' => 'Y'],
                ['fLevel' => 'OR', 'notLevel' => 'Y'],
            ],
            'logic' => [
                ['style' => 'condition-logic-and', 'message' => 'И'],
                ['style' => 'condition-logic-or', 'message' => 'ИЛИ'],
                ['style' => 'condition-logic-and', 'message' => 'И НЕ'],
                ['style' => 'condition-logic-or', 'message' => 'ИЛИ НЕ'],
            ],
        ];

        $rules = [];

        // корневая группа — набор правил
        $rules[] = [
            'controlId' => 'CondGroup',
            'defaultText' => '',
            'group' => true,
            'label' => 'Добавить правило',
            'showIn' => [],
            'visual' => [
                'controls' => ['fLevel'],
                'values' => [['fLevel' => 'AND']],
                'logic' => [['style' => 'condition-logic-and', 'message' => '+']],
            ],
            'control' => [
                'Выполнять ',
                [
                    'id' => 'fLevel',
                    'name' => 'aggregator',
                    'type' => 'select',
                    'values' => ['AND' => 'все правила'],
                    'defaultText' => 'все правила',
                    'defaultValue' => 'AND',
                ],
            ],
        ];

        // условие (лист) — источник: колонки листа / макросы
        $rules[] = [
            'controlId' => 'cond',
            'group' => false,
            'label' => 'Условие',
            'defaultText' => 'Условие',
            'showIn' => ['ruleTransform', 'ruleSkip', 'ruleSkipCol', 'condGroup'],
            'control' => [
                'Если ',
                [
                    'type' => 'select',
                    'id' => 'source',
                    'name' => 'source',
                    'values' => $currentSourceValues,
                    'defaultValue' => isset($currentSourceValues[$from]) ? $from : '',
                ],
                [
                    'type' => 'select',
                    'id' => 'op',
                    'name' => 'op',
                    'values' => \Awz\Allxls\Api\Map::getRuleOperators(),
                    'defaultValue' => 'eq',
                ],
                [
                    'type' => 'input',
                    'id' => 'value',
                    'name' => 'value',
                    'defaultValue' => '',
                ],
                [
                    'type' => 'input',
                    'id' => 'value2',
                    'name' => 'value2',
                    'defaultValue' => '',
                ],
            ],
        ];

        // вложенная группа условий
        $rules[] = [
            'controlId' => 'condGroup',
            'group' => true,
            'label' => 'Группа условий',
            'defaultText' => 'Группа условий',
            'showIn' => ['ruleTransform', 'ruleSkip', 'ruleSkipCol', 'condGroup'],
            'visual' => $groupVisual,
            'control' => [
                [
                    'id' => 'fLevel',
                    'name' => 'aggregator',
                    'type' => 'select',
                    'values' => ['AND' => 'все условия', 'OR' => 'любое из условий'],
                    'defaultValue' => 'AND',
                ],
                [
                    'id' => 'notLevel',
                    'name' => 'not',
                    'type' => 'select',
                    'values' => ['N' => 'выполнено(ы)', 'Y' => 'не выполнено(ы)'],
                    'defaultValue' => 'N',
                ],
            ],
        ];

        // правило: преобразовать значение выгрузки
        $rules[] = [
            'controlId' => 'ruleTransform',
            'group' => true,
            'label' => 'Преобразовать значение',
            'defaultText' => 'Преобразовать значение',
            'showIn' => ['CondGroup'],
            'visual' => $groupVisual,
            'control' => [
                'Действие со значением: ',
                [
                    'type' => 'select',
                    'id' => 'action',
                    'name' => 'action',
                    'values' => \Awz\Allxls\Api\Map::getRuleActions(),
                    'defaultValue' => 'replace',
                ],
                [
                    'type' => 'input',
                    'id' => 'aval',
                    'name' => 'aval',
                    'defaultValue' => '',
                ],
                [
                    'type' => 'input',
                    'id' => 'aval2',
                    'name' => 'aval2',
                    'defaultValue' => '',
                ],
                'Если ',
                [
                    'id' => 'fLevel',
                    'name' => 'aggregator',
                    'type' => 'select',
                    'values' => ['AND' => 'все условия', 'OR' => 'любое из условий'],
                    'defaultValue' => 'AND',
                ],
                [
                    'id' => 'notLevel',
                    'name' => 'not',
                    'type' => 'select',
                    'values' => ['N' => 'выполнено(ы)', 'Y' => 'не выполнено(ы)'],
                    'defaultValue' => 'N',
                ],
            ],
        ];

        // правило: пропустить строку выгрузки
        $rules[] = [
            'controlId' => 'ruleSkip',
            'group' => true,
            'label' => 'Пропустить строку',
            'defaultText' => 'Пропустить строку',
            'showIn' => ['CondGroup'],
            'visual' => $groupVisual,
            'control' => [
                'Пропустить строку, если ',
                [
                    'id' => 'fLevel',
                    'name' => 'aggregator',
                    'type' => 'select',
                    'values' => ['AND' => 'все условия', 'OR' => 'любое из условий'],
                    'defaultValue' => 'AND',
                ],
                [
                    'id' => 'notLevel',
                    'name' => 'not',
                    'type' => 'select',
                    'values' => ['N' => 'выполнено(ы)', 'Y' => 'не выполнено(ы)'],
                    'defaultValue' => 'N',
                ],
            ],
        ];

        // правило: пропустить колонку (не выводить значение/тег в текущей строке)
        $rules[] = [
            'controlId' => 'ruleSkipCol',
            'group' => true,
            'label' => 'Пропустить колонку',
            'defaultText' => 'Пропустить колонку',
            'showIn' => ['CondGroup'],
            'visual' => $groupVisual,
            'control' => [
                'Пропустить колонку, если ',
                [
                    'id' => 'fLevel',
                    'name' => 'aggregator',
                    'type' => 'select',
                    'values' => ['AND' => 'все условия', 'OR' => 'любое из условий'],
                    'defaultValue' => 'AND',
                ],
                [
                    'id' => 'notLevel',
                    'name' => 'not',
                    'type' => 'select',
                    'values' => ['N' => 'выполнено(ы)', 'Y' => 'не выполнено(ы)'],
                    'defaultValue' => 'N',
                ],
            ],
        ];

        return $rules;
    }

    /**
     * Макросы правил экспорта: значение колонки-источника + макросы по
     * колонкам листа (#COL_<КОД ПОЛЯ># — начальное значение).
     *
     * @param array $columns псевдоколонки листа (код поля => {LETTER, HEADER})
     * @return array
     */
    protected static function buildExportMacros(array $columns = []): array
    {
        $macros = [
            '#VALUE#' => 'Начальное значение колонки-источника (до правил)',
            '#VALUE_PROCESSED#' => 'Текущее (обработанное) значение колонки-источника',
        ];
        foreach ($columns as $k => $v) {
            $letter = (string)($v['LETTER'] ?? '');
            $title = 'Колонка ' . ($letter ?: $k) . ($v['HEADER'] ? ': ' . $v['HEADER'] : '');
            $macros['#COL_' . strtoupper(preg_replace('/[^a-z0-9]/i', '', $k)) . '#'] =
                $title . ' — начальное значение';
            $macros['#COL_PROCESSED_' . strtoupper(preg_replace('/[^a-z0-9]/i', '', $k)) . '#'] =
                $title . ' — обработанное значение';
        }
        // событие D7: сторонние модули добавляют свои макросы
        $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsGetMacros', [
            'macros' => $macros,
            'columns' => $columns,
            'groups' => [],
        ]);
        $event->send();
        foreach ($event->getResults() as $result) {
            if ($result->getType() === \Bitrix\Main\EventResult::SUCCESS) {
                $params = $result->getParameters();
                if (isset($params['macros']) && is_array($params['macros'])) {
                    $macros = $params['macros'] + $macros;
                }
            }
        }
        return $macros;
    }

    /**
     * Сохранение параметров запуска экспорта.
     */
    public function saveParamsAction(
        int $id = 0, int $hitTimeLimit = 20, int $maxExecutionTime = 0, string $logErrors = 'N',
        int $requestDelay = 0, string $stepByStep = 'N',
        string $rotation = 'N', int $rotationMonthly = 1, int $rotationWeekly = 4, int $rotationDaily = 3,
        int $rotationHourly = 12
    )
    {
        $id = (int)$id;
        $profile = $this->getProfile($id);
        if ($profile === null) return null;

        $settings = $profile['SETTINGS'] ?? null;
        if (!is_array($settings)) $settings = [];
        $settings['EXPORT_HIT_TIME_LIMIT'] = max(0, $hitTimeLimit);
        $settings['EXPORT_MAX_EXECUTION_TIME'] = max(0, $maxExecutionTime);
        $settings['EXPORT_LOG_ERRORS'] = ($logErrors === 'Y') ? 'Y' : 'N';
        $settings['EXPORT_REQUEST_DELAY'] = max(0, $requestDelay);
        $settings['EXPORT_STEP_BY_STEP'] = ($stepByStep === 'Y') ? 'Y' : 'N';
        // ротация выгрузок (резервное копирование, см. iblockexport::rotateFinalFile)
        $settings['EXPORT_ROTATION'] = ($rotation === 'Y') ? 'Y' : 'N';
        $settings['EXPORT_ROTATION_MONTHLY'] = min(12, max(0, $rotationMonthly));
        $settings['EXPORT_ROTATION_WEEKLY'] = min(26, max(0, $rotationWeekly));
        $settings['EXPORT_ROTATION_DAILY'] = min(31, max(0, $rotationDaily));
        $settings['EXPORT_ROTATION_HOURLY'] = min(48, max(0, $rotationHourly));
        ProfilesTable::update($id, ['SETTINGS' => $settings]);
        return ['finished' => true, 'file_url' => $this->fileUrl((string)($process['FILE'] ?? ''))];
    }

    /**
     * История запусков: остановка ручного экспорта из интерфейса
     * (кнопка «Остановить») — активный прогон помечается статусом pause.
     *
     * @param int $id
     * @return bool
     */
    public function runPauseAction(int $id = 0): bool
    {
        Loader::includeModule('awz.allxls');
        if (!AccessController::can(0, ActionDictionary::ACTION_EXPORT_EDIT)) {
            return false;
        }
        if ($id <= 0) {
            return false;
        }
        return RunLogTable::pauseLatest($id);
    }

    /**
     * Принудительное завершение экспорта (файл остается на диске).
     */
    public function finishAction(int $id = 0)
    {
        $id = (int)$id;
        $profile = $this->getProfile($id);
        if ($profile === null) return null;

        $settings = $profile['SETTINGS'] ?? null;
        if (!is_array($settings)) $settings = [];
        $process = is_array($settings['PROCESS_EXPORT'] ?? null) ? $settings['PROCESS_EXPORT'] : [];
        $process['DONE'] = 'Y';
        $process['UPDATED'] = date('Y-m-d H:i:s');
        if (!empty($process['STATS']) && empty($process['STATS_VIEW'])) {
            $process['STATS_VIEW'] = $process['STATS'];
        }
        $settings['PROCESS_EXPORT'] = $process;
        // событие финализации экспорта (до записи состояния в профиль)
        $this->fireExportFinishEvent($id, $settings);
        ProfilesTable::update($id, ['SETTINGS' => $settings]);
        // история запусков: «Завершить» вручную закрывает активный/приостановленный
        // прогон (Runner сам закрывает свою запись — CLI-вызовы не трогаем)
        if (PHP_SAPI !== 'cli') {
            RunLogTable::finalizeActive($id, RunLogTable::STATUS_DONE);
        }
        return ['finished' => true, 'file_url' => $this->fileUrl((string)($process['FILE'] ?? ''))];
    }

    /**
     * Событие финализации экспорта (до записи завершенного состояния в профиль):
     * 'awz.allxls', 'onAwzAllxlsExportFinish'.
     * Обработчик может изменить настройки профиля: вернуть EventResult(SUCCESS,
     * ['settings' => [...]]) — массив заменит SETTINGS перед ProfilesTable::update.
     *
     * @param int $id ID профиля
     * @param array $settings настройки профиля (могут быть заменены обработчиками)
     */
    protected function fireExportFinishEvent(int $id, array &$settings): void
    {
        try {
            $event = new \Bitrix\Main\Event('awz.allxls', 'onAwzAllxlsExportFinish', [
                'profile_id' => $id,
                'settings' => $settings,
            ]);
            $event->send();
            foreach ($event->getResults() as $result) {
                if ($result->getType() !== \Bitrix\Main\EventResult::SUCCESS) continue;
                $params = $result->getParameters();
                if (is_array($params['settings'] ?? null)) {
                    $settings = $params['settings'];
                }
            }
        } catch (\Throwable $e) {
            \Awz\Allxls\Logger::warning(
                'Ошибка обработчика onAwzAllxlsExportFinish',
                ['profile_id' => $id, 'error' => $e->getMessage()]
            );
        }
    }

    /**
     * Пошаговый экспорт.
     *
     * @param int $id ID профиля
     * @param int $hitTimeLimit лимит времени хита, сек
     * @param int $maxExecutionTime макс. время скрипта, сек
     * @param string $reset Y — новый запуск (файл и состояние сбрасываются)
     * @param string $logErrors Y — писать ошибки в журнал
     * @return array|null
     */
    public function exportAction(int $id = 0, int $hitTimeLimit = 20, int $maxExecutionTime = 0, string $reset = 'N', string $logErrors = 'N', string $fromCron = 'N', int $requestDelay = 0, string $stepByStep = 'N')
    {
        $id = (int)$id;
        $hitTimeLimit = max(1, $hitTimeLimit);
        $reset = ($reset === 'Y');
        $logErrors = ($logErrors === 'Y');
        // режим «экспорт по одному элементу»: один элемент за запрос,
        // следующий — по кнопке «Продолжить» (JS)
        $stepByStep = ($stepByStep === 'Y');
        $requestDelay = max(0, $requestDelay);

        // тайминги хита: диагностика скорости выгрузки
        $this->hitTimings = [];
        $this->hitRows = 0;
        $this->hitStartedAt = microtime(true);

        // профиль, выполняемый cron-процессом, может обрабатываться только самим cron
        if (!$this->cronRunGuard($id, $fromCron === 'Y')) return null;

        // история запусков: ручной запуск (не cron) — старт прогона;
        // продолжение прерванного прогона — активная запись уже есть
        $manualRunLogId = 0;
        if ($fromCron !== 'Y' && $id > 0) {
            if ($reset) {
                $manualRunLogId = RunLogTable::logStart($id, 'export', 'manual', RunLogTable::STATUS_RUN);
            } else {
                $manualRunLogId = RunLogTable::latestActive($id);
            }
            if ($manualRunLogId <= 0) {
                \Awz\Allxls\Logger::debug('Pexport: активная запись прогона отсутствует', [
                    'profile_id' => $id,
                    'reset' => $reset ? 'Y' : 'N',
                    'from_cron' => $fromCron,
                ]);
            }
        }
        $runLogId = ($manualRunLogId > 0) ? $manualRunLogId : $this->runLogId;

        // история хитов: запись на каждый вызов экспорта (шаг прогона)
        $hitLog = RunHitTable::logHitStart($runLogId, $id, 'export');
        if (($hitLog['id'] ?? 0) <= 0) {
            \Awz\Allxls\Logger::debug('Pexport: запись шага не создана', [
                'profile_id' => $id,
                'run_log_id' => $runLogId,
                'hit_log' => $hitLog,
            ]);
        }

        $profile = $this->getProfile($id);
        if ($profile === null) {
            RunHitTable::logHitEnd($hitLog['id'], 0, 0, count($this->getErrors()), false, $this->errorSummary(), true);
            return null;
        }

        $settings = $profile['SETTINGS'] ?? null;
        if (!is_array($settings)) $settings = [];
        // ключи листов (SHEET1/SHEET2/...) приводим к числовым индексам 0..N-1
        $sheets = array_values(is_array($settings['EXPORT_SHEETS'] ?? null) ? $settings['EXPORT_SHEETS'] : []);
        $entityId = $this->getEntityId($settings);

        if (!$sheets) {
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PEXPORT_SHEETS_EMPTY'), 'SHEETS_EMPTY'
            ));
            RunHitTable::logHitEnd($hitLog['id'], 0, 0, count($this->getErrors()), false, $this->errorSummary(), true);
            return null;
        }
        $destTypeCheck = (string)($settings['DEST_TYPE'] ?? '');
        if ($destTypeCheck === 'orm') {
            if (trim((string)$entityId) === '') {
                $this->addError(new \Bitrix\Main\Error(
                    Loc::getMessage('AWZ_ALLXLS_API_PEXPORT_ORM_FILE_EMPTY')
                        ?: 'Укажите файл ORM-сущности в настройках профиля', 'ORM_FILE_EMPTY'
                ));
                RunHitTable::logHitEnd($hitLog['id'], 0, 0, count($this->getErrors()), false, $this->errorSummary(), true);
                return null;
            }
        } elseif ($entityId <= 0) {
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PEXPORT_IBLOCK_EMPTY'), 'IBLOCK_EMPTY'
            ));
            RunHitTable::logHitEnd($hitLog['id'], 0, 0, count($this->getErrors()), false, $this->errorSummary(), true);
            return null;
        }

        // сервис-источник экспорта (DEST_TYPE, подмена через событие) и
        // итоговый фильтр выборки записей (JSON-фильтр шага 2 + событие)
        $service = $this->resolveService($settings);
        $exportFilter = $this->buildExportFilter($id, $settings);
        \Awz\Allxls\Logger::info('pexport.export: hit start', [
            'profile_id' => $id, 'reset' => $reset, 'lastId' => $lastId ?? null,
            'hitTimeLimit' => $hitTimeLimit, 'stepByStep' => $stepByStep,
            'service' => get_class($service),
        ]);

        $scriptLimit = ($maxExecutionTime > 0 ? $maxExecutionTime : ($hitTimeLimit + 60)) + 30;
        // в cron-прогоне (CLI) PHP-лимит не ставим — контрольные точки хита
        // проверяются модулем самостоятельно, а жесткий PHP-лимит убивал
        // процесс посреди длинного батча до сохранения состояния
        if ($fromCron === 'Y') {
            if (function_exists('set_time_limit')) @set_time_limit(0);
            if (function_exists('ini_set')) @ini_set('max_execution_time', '0');
        } else {
            if (function_exists('set_time_limit')) @set_time_limit($scriptLimit);
            if (function_exists('ini_set')) @ini_set('max_execution_time', (string)$scriptLimit);
            // повторная проверка фактического лимита: если хостинг не дал поднять
            // max_execution_time (set_time_limit/ini_set молча не сработали) —
            // корректируем время хита под реальное значение, чтобы процесс
            // не был убит до сохранения состояния
            $iniEffective = (int)ini_get('max_execution_time');
            if ($iniEffective > 0 && $iniEffective < $scriptLimit) {
                $hitTimeLimit = max(10, $iniEffective - 15);
            }
        }

        $hitStart = microtime(true);

        // состояние экспорта
        $state = is_array($settings['PROCESS_EXPORT'] ?? null) ? $settings['PROCESS_EXPORT'] : [];
        if ($reset) {
            $state = [];
        }
        // обработано строк на старте хита (для дельты шага в истории хитов)
        $hitRowsBase = (int)($state['PROCESSED'] ?? 0);
        // маркер cron-запуска (CLI): интерфейс показывает «выгрузка на crontab»
        $source = ($fromCron === 'Y') ? 'cron' : (string)($state['SOURCE'] ?? '');
        // heartbeat cron-процесса (для детекта падения cron, 3 мин без обновления)
        $cronAlive = ($fromCron === 'Y') ? time() : (int)($state['CRON_ALIVE'] ?? 0);
        // время старта текущего прогона (UI считает общее время как elapsed)
        $runStarted = (int)($state['RUN_STARTED'] ?? 0);
        if ($reset || $runStarted <= 0) {
            $runStarted = time();
        }
        $sheetIdx = (int)($state['SHEET'] ?? 0);
        $lastId = (int)($state['LAST_ID'] ?? 0);
        $processed = (int)($state['PROCESSED'] ?? 0);
        $this->processStats = is_array($state['STATS'] ?? null) ? $state['STATS'] : [];
        $this->processErrors = is_array($state['ERRORS'] ?? null) ? $state['ERRORS'] : [];

        // путь к файлу выгрузки — из настроек профиля (этап 2), по умолчанию profile_<id>.xlsx.
        // Выгрузка идет во временный файл /upload/tmp/awz.allxls/export/ и копируется
        // по финальному пути при завершении (DONE) — промежуточное состояние файла недоступно
        $relDir = '/upload/awz.allxls/export/';
        $absDir = \Bitrix\Main\Application::getDocumentRoot().$relDir;
        if (!is_dir($absDir)) @mkdir($absDir, BX_DIR_PERMISSIONS ?? 0755, true);
        // формат выгрузки: сначала EXPORT_FILE_EXT (для json имя файла не задается),
        // затем по расширению FILE_PATH, по умолчанию xlsx
        $fileExt = strtolower((string)($settings['EXPORT_FILE_EXT'] ?? ''));
        if ($fileExt === '') {
            $fileExt = strtolower(pathinfo((string)($settings['FILE_PATH'] ?? ''), PATHINFO_EXTENSION));
        }
        if (!in_array($fileExt, ['csv', 'xlsx', 'json', 'xml'], true)) $fileExt = 'xlsx';
        $finalPath = (string)($settings['FILE_PATH'] ?? '');
        // путь выгрузки — только каталог <upload>/awz.allxls/ (upload может
        // быть символической ссылкой/вне document root, upload_dir —
        // кастомный) и расширение из allowlist (защита от перезаписи
        // произвольных файлов); иначе — штатный путь по умолчанию
        if ($finalPath === ''
            || strpos($finalPath, '..') !== false
            || strpos($finalPath, ProfilesHelper::getUploadDirRel().'/awz.allxls/') !== 0
            || !in_array(strtolower(pathinfo($finalPath, PATHINFO_EXTENSION)), ['csv', 'xlsx', 'json', 'xml'], true)) {
            $finalPath = $relDir.'profile_'.$id.'.'.$fileExt;
        }
        $tmpDir = '/upload/tmp/awz.allxls/export/';
        $tmpAbsDir = \Bitrix\Main\Application::getDocumentRoot().$tmpDir;
        if (!is_dir($tmpAbsDir)) @mkdir($tmpAbsDir, BX_DIR_PERMISSIONS ?? 0755, true);
        $tmpExt = $fileExt;
        $relPath = $tmpDir.'profile_'.$id.'.'.$tmpExt;
        $absPath = \Bitrix\Main\Application::getDocumentRoot().$relPath;
        $isCsv = $fileExt === 'csv';
        $isJson = $fileExt === 'json';
        $isXml = $fileExt === 'xml';
        if ($isCsv) {
            // CSV — только один лист
            $sheets = array_slice($sheets, 0, 1);
            $sheetIdx = 0;
            // разделитель CSV (одиночный символ, иначе — запятая)
            $csvDelimiter = (string)($settings['CSV_DELIMITER'] ?? '');
            if (strlen($csvDelimiter) !== 1) $csvDelimiter = ',';
            // целевая кодировка CSV (значения конвертируются при записи,
            // перекодировка готового файла между хитами не нужна)
            $csvEncoding = (string)($settings['CSV_ENCODING'] ?? 'utf8');
            if ($csvEncoding === 'cp1251') {
                $csvTargetCharset = 'Windows-1251';
            } elseif ($csvEncoding === 'other' && (string)($settings['CSV_ENCODING_CUSTOM'] ?? '') !== '') {
                // нормализация произвольного имени кодировки (КОИ-8/Р → KOI8-R,
                // CP1251 → Windows-1251 и т.д.); нераспознанное имя → ошибка,
                // значения молча оставались в UTF-8
                $csvTargetCharset = self::normalizeCharset((string)$settings['CSV_ENCODING_CUSTOM']);
                if ($csvTargetCharset === '') {
                    $this->processErrors[] = 'Кодировка «'
                        .(string)$settings['CSV_ENCODING_CUSTOM']
                        .'» не поддерживается сервером — выгрузка в UTF-8';
                    \Awz\Allxls\Logger::error('pexport.export: unsupported csv charset', [
                        'profile_id' => $id,
                        'charset' => (string)$settings['CSV_ENCODING_CUSTOM'],
                    ]);
                }
            } else {
                $csvTargetCharset = '';
            }
            if ($csvTargetCharset !== '' && strcasecmp($csvTargetCharset, 'UTF-8') === 0) {
                $csvTargetCharset = '';
            }
        } else {
            $csvDelimiter = ',';
            $csvTargetCharset = '';
        }

        if ($reset && file_exists($absPath)) {
            @unlink($absPath);
        }

        try {
            // JSON: потоковая дозапись построчно (без пересборки файла).
            // С шаблоном EXPORT_JSON_TEMPLATE: каждая обработанная строка идет
            // в свой part-файл (tmp), при завершении собирается итоговый JSON —
            // литералы шаблона + содержимое part-файлов на месте макросов
            // #<ИМЯ ЛИСТА># (без шаблона — массив объектов первого листа)
            $jsonHandle = null;
            $csvHandle = null;
            $xmlHandle = null;
            $jsonPartPath = '';
            $jsonTemplateRaw = ($isJson || $isXml) ? trim((string)($settings['EXPORT_JSON_TEMPLATE'] ?? '')) : '';
            $jsonTemplateMode = ($isJson || $isXml) && $jsonTemplateRaw !== '';
            // кеш ключей объектов JSON (по колонкам текущего листа)
            $this->jsonKeys = [];
            $this->jsonKeysUsed = [];
            // макросы шаблона: ИМЯ ЛИСТА (верхний регистр) => индекс листа
            $jsonSheetKeys = [];
            foreach ($sheets as $i => $sheetCfg) {
                $sheetName = strtoupper(trim((string)($sheetCfg['NAME'] ?? ('SHEET'.($i + 1)))));
                if ($sheetName === '') $sheetName = 'SHEET'.($i + 1);
                $jsonSheetKeys[$sheetName] = $i;
            }
            if ($jsonTemplateMode && $reset) {
                // сброс: удаляем part-файлы листов
                foreach (array_keys($jsonSheetKeys) as $partIdx) {
                    @unlink(\Bitrix\Main\Application::getDocumentRoot()
                        .$tmpDir.'profile_'.$id.'_s'.$partIdx.'.'.$tmpExt);
                }
            }

            if (!$isJson && !$isCsv && !$isXml) {
                // xlsx: открываем книгу: существующую или новую (листы по конфигу)
                // пустой/обрывочный файл (0 байт) от падшего хита — не загружаем:
                // пересоздаем с нуля, иначе каждый следующий хит падает на load()
                if (file_exists($absPath) && filesize($absPath) < 2) {
                    @unlink($absPath);
                }
                if (file_exists($absPath)) {
                    $spreadsheet = IOFactory::load($absPath);
                } else {
                    $spreadsheet = new Spreadsheet();
                    $spreadsheet->removeSheetByIndex(0);
                    foreach ($sheets as $sheetCfg) {
                        $sheet = new \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet(
                            $spreadsheet, (string)($sheetCfg['NAME'] ?? 'SHEET')
                        );
                        $spreadsheet->addSheet($sheet);
                    }
                    // строка заголовков из имен колонок (только активные)
                    foreach ($sheets as $i => $sheetCfg) {
                        $ws = $spreadsheet->getSheet($i);
                        $col = 1;
                        foreach ((array)($sheetCfg['COLUMNS'] ?? []) as $column) {
                            if (is_array($column) && ($column['ACTIVE'] ?? 'Y') === 'N') continue;
                            $ws->setCellValue(Coordinate::stringFromColumnIndex($col).'1', (string)($column['NAME'] ?? ''));
                            $col++;
                        }
                    }
                }
            }

            $done = false;
            $batchSize = $stepByStep ? 1 : 100;

            // общее количество записей источника по фильтру экспорта —
            // для реального прогресса («Остаток, %»); считается один раз
            // на прогон и кешируется в состоянии (TOTAL), пересчет при reset
            $total = (int)($state['TOTAL'] ?? 0);
            if ($total <= 0) {
                $total = $service->countElements((string)$entityId, $exportFilter);
                \Awz\Allxls\Logger::debug('pexport.export: total counted', [
                    'profile_id' => $id, 'total' => $total,
                ]);
            }

            // защитный запас перед новым элементом: не начинаем обработку,
            // если до конца хита осталось мало времени — обработка одного
            // элемента (поиск + сборка + запись) может занять десятки секунд,
            // а внешние «убийцы» процесса (FPM request_terminate_timeout,
            // systemd TimeoutSec) убивают PHP на жесткой границе раньше, чем
            // set_time_limit: хит обязан закончиться заметно раньше лимита
            // (финальное сохранение файла выгрузки должно успеть)
            // запас — не менее 10% от лимита хита, но не больше половины
            // лимита: при коротком лимите хита запас 15+ сек делает условие
            // цикла ложным сразу — хит не обрабатывает ни одной строки и
            // клиентская цепочка крутится бесконечно (пустые хиты 0/0)
            $hitMargin = max(15.0, $hitTimeLimit * 0.1);
            if ($hitTimeLimit > 0 && $hitMargin >= $hitTimeLimit) {
                $hitMargin = (int)($hitTimeLimit * 0.5);
            }
            while ((microtime(true) - $hitStart) < ($hitTimeLimit - $hitMargin)) {
                if ($sheetIdx >= count($sheets)) {
                    $done = true;
                    break;
                }
                $sheetCfg = $sheets[$sheetIdx];
                $ws = ($isJson || $isCsv || $isXml) ? null : $spreadsheet->getSheet($sheetIdx);

                if ($isCsv) {
                    // CSV — потоковая дозапись (fputcsv) без пересборки книги:
                    // перечитывание CSV через IOFactory::load на каждом хите
                    // читало файл с настройками по умолчанию (не совпадающими
                    // с CSV_DELIMITER/кодировкой писателя), после чего save()
                    // перезаписывал файл «с начала», теряя строки предыдущих хитов
                    $csvPartPath = $absPath;
                    $csvHandle = @fopen($csvPartPath, 'c+');
                    if (!$csvHandle) {
                        throw new \Bitrix\Main\IO\IoException('Не удалось открыть файл выгрузки CSV: '.$csvPartPath);
                    }
                    @flock($csvHandle, LOCK_EX);
                    $size = filesize($csvPartPath);
                    if ($size === false || $size < 2) {
                        // новый файл: строка заголовков из имен активных колонок
                        ftruncate($csvHandle, 0);
                        fseek($csvHandle, 0);
                        $header = [];
                        foreach ((array)($sheetCfg['COLUMNS'] ?? []) as $column) {
                            if (is_array($column) && ($column['ACTIVE'] ?? 'Y') === 'N') continue;
                            $header[] = $this->csvEncodeValue((string)($column['NAME'] ?? ''), $csvTargetCharset);
                        }
                        fputcsv($csvHandle, $header, $csvDelimiter, '"', '\\');
                        \Awz\Allxls\Logger::debug('pexport.export: csv header written', [
                            'profile_id' => $id, 'path' => $relPath,
                            'delimiter' => $csvDelimiter, 'columns' => count($header),
                        ]);
                    } else {
                        // существующий файл: курсор — в конец; ремонт хвоста
                        // после обрыва хита (незавершенная строка без \n)
                        fseek($csvHandle, 0, SEEK_END);
                        $size = (int)fstat($csvHandle)['size'];
                        $scan = min(65536, $size - 1);
                        if ($scan > 0) {
                            fseek($csvHandle, $size - $scan);
                            $tail = fread($csvHandle, $scan);
                            $nl = strrpos($tail, "\n");
                            if ($nl === false) {
                                // целостный хвост не найден — начинаем заново
                                ftruncate($csvHandle, 0);
                                fseek($csvHandle, 0);
                                $header = [];
                                foreach ((array)($sheetCfg['COLUMNS'] ?? []) as $column) {
                                    if (is_array($column) && ($column['ACTIVE'] ?? 'Y') === 'N') continue;
                                    $header[] = $this->csvEncodeValue((string)($column['NAME'] ?? ''), $csvTargetCharset);
                                }
                                fputcsv($csvHandle, $header, $csvDelimiter, '"', '\\');
                                \Awz\Allxls\Logger::debug('pexport.export: csv tail unrecoverable, header rewritten', [
                                    'profile_id' => $id, 'path' => $relPath, 'size' => $size,
                                ]);
                            } else {
                                $keep = $size - $scan + $nl + 1;
                                if ($keep < $size) {
                                    ftruncate($csvHandle, $keep);
                                    \Awz\Allxls\Logger::debug('pexport.export: csv tail repaired', [
                                        'profile_id' => $id, 'path' => $relPath,
                                        'size' => $size, 'kept' => $keep,
                                    ]);
                                }
                                fseek($csvHandle, 0, SEEK_END);
                            }
                        }
                    }
                    \Awz\Allxls\Logger::debug('pexport.export: csv handle opened', [
                        'profile_id' => $id, 'path' => $relPath,
                        'size' => (int)@filesize($csvPartPath),
                    ]);
                } elseif ($isXml) {
                    // ключи тегов XML пересчитываются на каждый лист (как в JSON)
                    $this->jsonKeys = [];
                    $this->jsonKeysUsed = [];
                    // тег элемента строки = имя листа; санитизация:
                    // `[^A-Za-z0-9_\-.]` → `_`, пустое/с цифры/префикс xml → 'item'
                    $itemTag = trim((string)($sheetCfg['NAME'] ?? ''));
                    $itemTag = preg_replace('/[^A-Za-z0-9_\-.]/', '_', $itemTag);
                    if ($itemTag === '' || preg_match('/^[0-9.]/', $itemTag) || preg_match('/^xml/i', $itemTag)) {
                        $itemTag = 'item';
                    }
                    $xmlItemTag = $itemTag;
                    // открытие/продолжение файла поточной записи (XML):
                    // без шаблона — корень <items>, каждая строка —
                    // самодостаточный <тег листа>...</тег листа>\n;
                    // с шаблоном — строки идут в part-файл листа (сборка на done)
                    $xmlPartPath = $jsonTemplateMode
                        ? (\Bitrix\Main\Application::getDocumentRoot().$tmpDir.'profile_'.$id.'_s'.$sheetIdx.'.'.$tmpExt)
                        : $absPath;
                    $xmlHandle = @fopen($xmlPartPath, 'c+');
                    if (!$xmlHandle) {
                        throw new \Bitrix\Main\IO\IoException('Не удалось открыть файл выгрузки XML: '.$xmlPartPath);
                    }
                    @flock($xmlHandle, LOCK_EX);
                    $size = filesize($xmlPartPath);
                    if ($size === false || $size < 2) {
                        // новый файл: пролог + открывающий тег корня (без шаблона)
                        ftruncate($xmlHandle, 0);
                        fseek($xmlHandle, 0);
                        if (!$jsonTemplateMode) {
                            fwrite($xmlHandle, '<?xml version="1.0" encoding="UTF-8"?>'."\n<items>\n");
                        }
                    } else {
                        // существующий файл: курсор записи — в конец;
                        // ремонт хвоста после обрыва хита: строки многострочные
                        // (тег элемента на своей строке) — откат к последнему
                        // ЗАКРЫТОМУ </item> (плюс перевод строки)
                        fseek($xmlHandle, 0, SEEK_END);
                        $size = (int)fstat($xmlHandle)['size'];
                        $scan = min(65536, $size - 1);
                        if ($scan > 0) {
                            fseek($xmlHandle, $size - $scan);
                            $tail = fread($xmlHandle, $scan);
                            $itemEnd = strrpos($tail, '</'.$xmlItemTag.'>');
                            if ($itemEnd === false) {
                                // целостный элемент не найден — начинаем заново
                                ftruncate($xmlHandle, 0);
                                fseek($xmlHandle, 0);
                                if (!$jsonTemplateMode) {
                                    fwrite($xmlHandle, '<?xml version="1.0" encoding="UTF-8"?>'."\n<items>\n");
                                }
                            } else {
                                $keep = $size - $scan + $itemEnd + strlen('</'.$xmlItemTag.'>');
                                if ($keep < $size) {
                                    ftruncate($xmlHandle, $keep);
                                }
                                fseek($xmlHandle, 0, SEEK_END);
                            }
                        } else {
                            fseek($xmlHandle, 0, SEEK_END);
                        }
                    }
                } elseif ($isJson) {
                    // ключи объектов JSON пересчитываются на каждый лист
                    $this->jsonKeys = [];
                    $this->jsonKeysUsed = [];
                    // открытие/продолжение файла поточной записи (JSON)
                    $jsonPartPath = $jsonTemplateMode
                        ? (\Bitrix\Main\Application::getDocumentRoot().$tmpDir.'profile_'.$id.'_s'.$sheetIdx.'.'.$tmpExt)
                        : $absPath;
                    $jsonHandle = @fopen($jsonPartPath, 'c+');
                    if (!$jsonHandle) {
                        throw new \Bitrix\Main\IO\IoException('Не удалось открыть файл выгрузки JSON: '.$jsonPartPath);
                    }
                    @flock($jsonHandle, LOCK_EX);
                    $size = filesize($jsonPartPath);
                    if ($size === false || $size < 2) {
                        ftruncate($jsonHandle, 0);
                        fseek($jsonHandle, 0);
                        fwrite($jsonHandle, "[\n");
                    } else {
                        // существующий файл: курсор записи — в конец;
                        // ремонт хвоста после обрыва хита (незавершенная строка)
                        fseek($jsonHandle, 0, SEEK_END);
                        $size = (int)fstat($jsonHandle)['size'];
                        $scan = min(65536, $size - 2);
                        if ($scan > 0) {
                            fseek($jsonHandle, $size - $scan);
                            $tail = fread($jsonHandle, $scan);
                            $nl = strrpos($tail, "\n");
                            if ($nl === false) {
                                // целостный хвост не найден — начинаем заново
                                ftruncate($jsonHandle, 0);
                                fseek($jsonHandle, 0);
                                fwrite($jsonHandle, "[\n");
                            } else {
                                $keep = $size - $scan + $nl + 1;
                                if ($keep < $size) {
                                    ftruncate($jsonHandle, $keep);
                                }
                                fseek($jsonHandle, 0, SEEK_END);
                            }
                        } else {
                            fseek($jsonHandle, 0, SEEK_END);
                        }
                    }
                }

                // активные колонки листа (ACTIVE != N)
                $activeColumns = [];
                foreach ((array)($sheetCfg['COLUMNS'] ?? []) as $column) {
                    if (is_array($column) && ($column['ACTIVE'] ?? 'Y') === 'N') continue;
                    $activeColumns[] = $column;
                }

                // выборка порции записей источника (по возрастанию ID, после LAST_ID);
                // свойства из select убраны (LEFT JOIN b_iblock_element_property
                // на каждое свойство замедлял выборку в разы) — значения свойств
                // сервис досчитывает одним запросом по ID элементов порции
                $select = ['ID'];
                foreach ($activeColumns as $column) {
                    $field = (string)($column['FIELD'] ?? '');
                    // поле связанного элемента PROPERTY_X.FIELD → базовое PROPERTY_X
                    if (preg_match('/^(PROPERTY_[^.]+)\./', $field, $m)) $field = $m[1];
                    if ($field === '' || in_array($field, $select, true)) continue;
                    // свойства не попадают в SQL-выборку
                    if (strpos($field, 'PROPERTY_') === 0) continue;
                    $select[] = $field;
                }

                // поля-изображения (сырое значение — ID файла): формат вывода
                // задается опцией колонки PIC_MODE (путь | ID | имя | внешний код)
                $fileFields = $service->getFileFields($entityId);
                $picModes = [];
                foreach ($activeColumns as $column) {
                    $field = (string)($column['FIELD'] ?? '');
                    if ($field === '') continue;
                    $picModes[$field] = (string)($column['PIC_MODE'] ?? 'path');
                }

                \Awz\Allxls\Logger::debug('pexport.export: batch fetch', [
                    'profile_id' => $id, 'sheet' => $sheetIdx, 'lastId' => $lastId,
                    'batchSize' => $batchSize, 'select' => $select,
                ]);
                $tFetch = microtime(true);
                $rows = $service->getElements(
                    (string)$entityId,
                    $lastId,
                    $batchSize,
                    $select,
                    $exportFilter
                );
                $this->addTiming('fetch', $tFetch);
                \Awz\Allxls\Logger::debug('pexport.export: batch fetched', [
                    'profile_id' => $id, 'rows' => count($rows),
                ]);

                if (!$rows) {
                    // страховка от ложного завершения: пустая порция при
                    // активном курсоре может быть сбоем запроса, а не концом
                    // листа — перепроверяем независимым запросом на 1 запись.
                    // Запись есть → сбой: хит завершается ошибкой (без done,
                    // файл не финализируется, cron продолжит с места обрыва)
                    if ((int)$lastId > 0) {
                        $verifyRows = $service->getElements(
                            (string)$entityId, $lastId, 1, ['ID'], $exportFilter
                        );
                        if ($verifyRows) {
                            throw new \RuntimeException(
                                'Выборка вернула пустую порцию при активном курсоре (lastId='.(int)$lastId
                                .'), но записи в источнике есть — сбой запроса, экспорт не завершен'
                            );
                        }
                    }
                    // лист закончился: финализируем его JSON-файл и идем дальше
                    if ($isJson && is_resource($jsonHandle)) {
                        $this->jsonFinalizePart($jsonHandle);
                        $jsonHandle = null;
                    }
                    if ($isXml && is_resource($xmlHandle)) {
                        fflush($xmlHandle);
                        @flock($xmlHandle, LOCK_UN);
                        fclose($xmlHandle);
                        $xmlHandle = null;
                    }
                    if ($isCsv && is_resource($csvHandle)) {
                        fflush($csvHandle);
                        @flock($csvHandle, LOCK_UN);
                        fclose($csvHandle);
                        $csvHandle = null;
                    }
                    $sheetIdx++;
                    $lastId = 0;
                    continue;
                }

                // для JSON строка-заголовок отсутствует (объекты), нумерация
                // строк книги нужна только xlsx/csv
                $rowNum = ($isJson || $isCsv || $isXml) ? 0 : $ws->getHighestRow();
                if ($rowNum < 1) $rowNum = 1;
                $tRows = microtime(true);
                foreach ($rows as $fields) {
                    $recordId = $service->getRecordId(is_array($fields) ? $fields : []);
                    // сырые значения всех активных колонок строки (источник
                    // условий SOURCE — начальные значения колонок, как в импорте)
                    $rawValues = [];
                    foreach ($activeColumns as $column) {
                        $field = (string)($column['FIELD'] ?? '');
                        if ($field === '') continue;
                        // опции поля: разделитель пути/значения раздела (поля разделов)
                        $fieldOpts = [
                            'PATH_DELIMETER' => (string)($column['PATH_DELIMETER'] ?? '|') ?: '|',
                            'SECTION_VALUE' => (string)($column['SECTION_VALUE'] ?? ''),
                        ];
                        $rawValues[$field] = $service->extractFieldValue(
                            $fields,
                            $field,
                            (string)($column['DELIMETER'] ?? ', '),
                            $fieldOpts
                        );
                    }
                    // конфиг колонок для макросов #COL_*# (формат импорта)
                    $columnsCfg = [];
                    foreach ($activeColumns as $column) {
                        $field = (string)($column['FIELD'] ?? '');
                        if ($field === '' || isset($columnsCfg[$field])) continue;
                        $columnsCfg[$field] = [
                            'LETTER' => '',
                            'HEADER' => (string)($column['NAME'] ?? ''),
                            'ALIAS' => '',
                        ];
                    }

                    // обработка значений колонок (TRIM/CASE + правила MapRules)
                    $rowValues = [];
                    $skipRow = false;
                    $debugRow = null;
                    if ($stepByStep) {
                        $debugRow = [
                            'element_id' => (int)$recordId,
                            'columns' => [],
                            'skip' => false,
                            'skip_reason' => '',
                        ];
                        // печать полей записи: сырые значения всех выбираемых полей
                        // (как debug.raw в импорте — значения колонок из файла)
                        $debugRow['raw'] = [];
                        foreach ($select as $fieldCode) {
                            $debugRow['raw'][] = [
                                'field' => (string)$fieldCode,
                                'value' => $service->extractFieldValue($fields, (string)$fieldCode, ', ', [
                                    'PATH_DELIMETER' => '|',
                                    'SECTION_VALUE' => '',
                                ]),
                            ];
                        }
                    }
                    // опции контекста правил (колонки для макросов #COL_*# и т.д.)
                    $options = [
                        'columns' => $columnsCfg,
                        'iblock_id' => $entityId,
                        'entity_id' => $entityId,
                    ];
                    // накопитель сработавших правил строки (как в импорте)
                    $rowApplied = [];
                    // колонки с правилом skipcol: индекс => true — колонка не
                    // выводится в текущей строке (тег не вставляется в элемент)
                    $skipCols = [];
                    $colIdxLoop = 0;
                    foreach ($activeColumns as $column) {
                        $field = (string)($column['FIELD'] ?? '');
                        $rawValue = $rawValues[$field] ?? '';
                        // изображение/файл: ID b_file переводится в выбранный
                        // формат (path/id/name/external_id) ДО trim/case
                        if ($field !== '' && in_array($field, $fileFields, true)) {
                            $rawValue = $this->resolveFileValue($rawValue, (string)($column['PIC_MODE'] ?? 'path'));
                        }
                        $value = $this->applyColumnValue($rawValue, is_array($column) ? $column : []);

                        // правила обработки колонки: transform (преобразование
                        // значения) + skip (пропуск строки) + skipcol (не выводить
                        // колонку в строке) — движок импорта
                        $rules = self::normalizeExportRules((array)($column['RULES'] ?? []));
                        if ($rules) {
                            MapRules::$lastSkip = false;
                            MapRules::$lastDelete = false;
                            MapRules::$lastUnset = false;
                            MapRules::$lastSkipCol = false;
                            MapRules::$lastApplied = [];
                            $options['from'] = $field;
                            $result = MapRules::processRules($rules, $value, $rawValues, $options);
                            $value = $result['value'];
                            // сработавшие правила колонки — в общий список строки
                            foreach (MapRules::$lastApplied as $applied) {
                                $applied['field'] = (string)($column['NAME'] ?? $field);
                                $rowApplied[] = $applied;
                            }
                            if (!empty($result['skipcol'])) {
                                // тег колонки не вставляется в элемент текущей строки
                                $skipCols[$colIdxLoop] = true;
                            }
                            if (!empty($result['skip'])) {
                                $skipRow = true;
                                if ($stepByStep && is_array($debugRow)) {
                                    $debugRow['skip'] = true;
                                    $debugRow['skip_rule'] = MapRules::$lastSkipRule;
                                    $debugRow['skip_value'] = MapRules::$lastSkipValue;
                                    $debugRow['skip_reason'] = 'Правило ('
                                        .(string)(MapRules::$lastSkipRule['TYPE'] ?? 'skip')
                                        .') в колонке «'.(string)($column['NAME'] ?? $field).'»'
                                        .' (значение: '.(string)(MapRules::$lastSkipValue ?? $value).')';
                                }
                                break;
                            }
                        }

                        if ($stepByStep && is_array($debugRow)) {
                            $debugRow['columns'][] = [
                                'name' => (string)($column['NAME'] ?? ''),
                                'field' => $field,
                                'raw' => $rawValue,
                                'value' => $value,
                            ];
                            // значения макросов для отладки правил (как в импорте)
                            $options['from'] = $field;
                            $debugRow['macros'] = MapRules::getMacrosValues(
                                $columnsCfg, $field, $value, $rawValues, $options
                            );
                        }
                        $rowValues[] = $value;
                        // skipcol: значение колонки в строке пустое (CSV/XLSX),
                        // для JSON/XML колонка пропускается целиком при записи
                        if (isset($skipCols[$colIdxLoop])) $rowValues[count($rowValues) - 1] = '';
                        $colIdxLoop++;
                    }
                    if ($stepByStep && is_array($debugRow)) {
                        $debugRow['rules'] = $rowApplied;
                    }
                    if ($skipRow) {
                        $rowNum--; // строка не используется
                        if ((int)$recordId > 0) $lastId = (int)$recordId;
                        if ($stepByStep) {
                            if (is_array($debugRow)) {
                                // последняя колонка дала пропуск — убираем её значения из дебага
                                $debugRow['columns'] = array_slice($debugRow['columns'], 0, -1);
                            }
                            $this->processStats['Пропущено строк'] = ((int)($this->processStats['Пропущено строк'] ?? 0)) + 1;
                            break 2;
                        }
                        continue;
                    }

                    if ($isJson || $isXml) {
                        // потоковая дозапись строки JSON/XML: ключи объектов/
                        // тегов — валидные идентификаторы: транслит названия
                        // колонки (кириллица → латиница), только [a-z0-9_],
                        // тире/пробелы → подчеркивания; дубликаты — с суффиксом
                        // _2, _3... (кеш на лист, как у заголовков CSV)
                        $item = [];
                        $idx = 0;
                        foreach ($activeColumns as $column) {
                            $name = trim((string)($column['NAME'] ?? ''));
                            if ($name === '') $name = 'col'.($idx + 1);
                            $key = $this->jsonKeys[$idx] ?? null;
                            if ($key === null) {
                                if (preg_match('/^[A-Za-z_][A-Za-z0-9_\-:.]*$/', $name)) {
                                    // имя уже валидный идентификатор тега —
                                    // используется как есть (g:image_link,
                                    // gimage_link, g:sale-price; транслит
                                    // вырезал бы двоеточие/дефис)
                                    $key = strtolower($name);
                                } else {
                                    $key = ProfilesHelper::transliterate($name);
                                    // двоеточие/дефис сохраняются: префикс
                                    // пространства имен тега (g:image_link)
                                    $key = strtolower(preg_replace('/[^a-z0-9:_\-]+/i', '_', $key));
                                    $key = trim($key, '_:');
                                }
                                if ($key === '' || preg_match('/^[:.\-]/', $key)) $key = 'col'.($idx + 1);
                                if (preg_match('/^[0-9]/', $key)) $key = 'col'.$key;
                                if (isset($this->jsonKeysUsed[$key])) {
                                    $n = 2;
                                    while (isset($this->jsonKeysUsed[$key.'_'.$n])) $n++;
                                    $key .= '_'.$n;
                                }
                                $this->jsonKeysUsed[$key] = true;
                                $this->jsonKeys[$idx] = $key;
                            }
                            $item[$key] = $rowValues[$idx] ?? '';
                            // skipcol: ключ в JSON-строке не пишется
                            if (isset($skipCols[$idx])) unset($item[$key]);
                            $idx++;
                        }
                        if ($isXml) {
                            // одна строка = один самодостаточный тег-элемент
                            // на строке файла (завершающий \n позволяет
                            // ремонтировать хвост); имя тега = имя листа,
                            // тег/атрибут/формат текста — опции колонки
                            // XML_TAG, XML_ATTR_FIELD/XML_VALUE_FIELD, XML_TEXT_MODE
                            $xmlRow = '<'.$xmlItemTag.">\n";
                            $xmlSkipRow = false;
                            foreach ($activeColumns as $idx => $column) {
                                if (isset($skipCols[$idx])) {
                                    // skipcol: тег колонки не вставляется
                                    continue;
                                }
                                if (self::isXmlTemplateColumn($column)) {
                                    // колонка-шаблон: тег с атрибутами в имени
                                    // колонки, каждый ### — слот со своим полем
                                    $res = $this->buildXmlTemplateColumn($column, $rawValues, $fields, $service, $fileFields);
                                    if (!empty($res['skip'])) {
                                        $xmlSkipRow = true;
                                        break;
                                    }
                                    $xmlRow .= $res['html']."\n";
                                    continue;
                                }
                                $key = $this->jsonKeys[$idx] ?? ('col'.($idx + 1));
                                $xmlRow .= $this->buildXmlTag(
                                    (string)$key,
                                    (string)($rowValues[$idx] ?? ''),
                                    is_array($column) ? $column : [],
                                    $rawValues,
                                    $fields,
                                    $service,
                                    $fileFields,
                                    $picModes
                                )."\n";
                            }
                            if ($xmlSkipRow) {
                                // правило слота дало пропуск — строка не пишется
                                if ((int)$recordId > 0) $lastId = (int)$recordId;
                                $this->processStats['Пропущено строк'] = ((int)($this->processStats['Пропущено строк'] ?? 0)) + 1;
                                continue;
                            }
                            $xmlRow .= '</'.$xmlItemTag.">\n";
                            $tWrite = microtime(true);
                            fwrite($xmlHandle, $xmlRow);
                            $this->addTiming('write', $tWrite);
                        } else {
                            $tWrite = microtime(true);
                            fwrite($jsonHandle, json_encode($item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).",\n");
                            $this->addTiming('write', $tWrite);
                        }
                    } elseif ($isCsv) {
                        // потоковая дозапись строки CSV: значения сразу в целевой
                        // кодировке (перекодировка готового файла не требуется)
                        $csvRow = [];
                        $tWrite = microtime(true);
                        foreach ($rowValues as $value) {
                            $csvRow[] = $this->csvEncodeValue($value, $csvTargetCharset);
                        }
                        fputcsv($csvHandle, $csvRow, $csvDelimiter, '"', '\\');
                        $this->addTiming('write', $tWrite);
                    } else {
                        $rowNum++;
                        $col = 1;
                        $tWrite = microtime(true);
                        foreach ($rowValues as $value) {
                            $ws->setCellValue(Coordinate::stringFromColumnIndex($col).$rowNum, $value);
                            $col++;
                        }
                        $this->addTiming('write', $tWrite);
                    }
                    if ((int)$recordId > 0) $lastId = (int)$recordId;
                    $processed++;
                    $this->hitRows++;
                    $this->processStats['Выгружено строк'] = $processed;
                    $this->processStats['Текущий лист'] = (string)($sheetCfg['NAME'] ?? ('SHEET'.($sheetIdx + 1)));
                    if ($stepByStep) {
                        if (is_array($debugRow)) {
                            $debugRow['row'] = $rowNum;
                            $debugRow['sheet'] = (string)($sheetCfg['NAME'] ?? ('SHEET'.($sheetIdx + 1)));
                        }
                        break 2;
                    }
                }
                $this->addTiming('rows', $tRows);
                // реальный прогресс: обработано из общего количества по фильтру
                $this->processStats['Прогресс, %'] = ($total > 0)
                    ? min(99, (int)floor($processed * 100 / $total))
                    : 0;
            }

            if ($sheetIdx >= count($sheets) && !$rows) {
                $done = true;
            }

            // сохраняем файл книги (CSV — с настроенным разделителем)
            if ($isJson) {
                // финализация: закрываем последний part-файл
                if (is_resource($jsonHandle)) {
                    $this->jsonFinalizePart($jsonHandle);
                    $jsonHandle = null;
                }
                if ($done && $jsonTemplateMode) {
                    // сборка итогового JSON: литералы шаблона + part-файлы
                    // на месте макросов #<ИМЯ ЛИСТА>#
                    $docRoot = \Bitrix\Main\Application::getDocumentRoot();
                    $parts = [];
                    foreach ($jsonSheetKeys as $key => $partIdx) {
                        $parts[$key] = $docRoot.$tmpDir.'profile_'.$id.'_s'.$partIdx.'.'.$tmpExt;
                    }
                    $parts = $this->jsonFinalizeParts($parts);
                    $out = @fopen($absPath, 'w');
                    if (!$out) {
                        throw new \Bitrix\Main\IO\IoException('Не удалось открыть файл выгрузки JSON: '.$relPath);
                    }
                    $segments = preg_split('/#([A-Za-z0-9_\-]+)#/', $jsonTemplateRaw, -1, PREG_SPLIT_DELIM_CAPTURE);
                    for ($i = 0; $i < count($segments); $i++) {
                        if (($i % 2) === 0) {
                            fwrite($out, $segments[$i]);
                            continue;
                        }
                        $key = strtoupper(trim((string)$segments[$i]));
                        if (isset($parts[$key]) && is_file($parts[$key])) {
                            // потоковое копирование содержимого part-файла
                            $in = @fopen($parts[$key], 'r');
                            if ($in) {
                                while (!feof($in)) {
                                    fwrite($out, (string)fread($in, 262144));
                                }
                                fclose($in);
                            }
                        } else {
                            fwrite($out, '[]');
                        }
                    }
                    fflush($out);
                    fclose($out);
                    // part-файлы больше не нужны
                    foreach ($parts as $partFile) {
                        if (is_file($partFile)) @unlink($partFile);
                    }
                }
            } elseif ($isXml) {
                // XML: файл записан потоково — закрываем хендл, если хит
                // прервался по таймеру в середине листа; при завершении
                // дописываем закрывающий тег корня (пустая выгрузка —
                // валидный пустой <items>); с шаблоном — собираем итоговый
                // XML: литералы шаблона + part-файлы листов на месте макросов
                if (is_resource($xmlHandle)) {
                    fflush($xmlHandle);
                    @flock($xmlHandle, LOCK_UN);
                    fclose($xmlHandle);
                    $xmlHandle = null;
                }
                if ($done && $jsonTemplateMode) {
                    $docRoot = \Bitrix\Main\Application::getDocumentRoot();
                    $parts = [];
                    foreach ($jsonSheetKeys as $key => $partIdx) {
                        $parts[$key] = $docRoot.$tmpDir.'profile_'.$id.'_s'.$partIdx.'.'.$tmpExt;
                    }
                    $out = @fopen($absPath, 'w');
                    if (!$out) {
                        throw new \Bitrix\Main\IO\IoException('Не удалось открыть файл выгрузки XML: '.$relPath);
                    }
                    $segments = preg_split('/#([A-Za-z0-9_\-]+)#/', $jsonTemplateRaw, -1, PREG_SPLIT_DELIM_CAPTURE);
                    for ($i = 0; $i < count($segments); $i++) {
                        if (($i % 2) === 0) {
                            fwrite($out, $segments[$i]);
                            continue;
                        }
                        $key = strtoupper(trim((string)$segments[$i]));
                        if (isset($parts[$key]) && is_file($parts[$key])) {
                            $in = @fopen($parts[$key], 'r');
                            if ($in) {
                                while (!feof($in)) {
                                    fwrite($out, (string)fread($in, 262144));
                                }
                                fclose($in);
                            }
                        }
                        // лист без данных/не в шаблоне — пустая строка
                    }
                    fflush($out);
                    fclose($out);
                    // part-файлы больше не нужны
                    foreach ($parts as $partFile) {
                        if (is_file($partFile)) @unlink($partFile);
                    }
                } elseif ($done && file_exists($absPath)) {
                    $out = @fopen($absPath, 'a');
                    if ($out) {
                        fwrite($out, "</items>\n");
                        fflush($out);
                        fclose($out);
                    }
                }
                // права: чтение+запись всем (0666) — как для xlsx
                if (file_exists($absPath)) {
                    @chmod($absPath, 0666);
                }
                \Awz\Allxls\Logger::debug('pexport.export: xml saved', [
                    'profile_id' => $id, 'path' => $relPath,
                    'size' => (int)@filesize($absPath),
                    'processed' => $processed,
                ]);
            } elseif ($isCsv) {
                // CSV: файл уже записан потоково (fputcsv) — закрываем хендл,
                // если хит прервался по таймеру в середине листа
                if (is_resource($csvHandle)) {
                    fflush($csvHandle);
                    @flock($csvHandle, LOCK_UN);
                    fclose($csvHandle);
                    $csvHandle = null;
                }
                // права: чтение+запись всем (0666) — как для xlsx
                if (file_exists($absPath)) {
                    @chmod($absPath, 0666);
                }
                \Awz\Allxls\Logger::debug('pexport.export: csv saved', [
                    'profile_id' => $id, 'path' => $relPath,
                    'size' => (int)@filesize($absPath),
                    'processed' => $processed,
                ]);
            } else {
                $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
                \Awz\Allxls\Logger::debug('pexport.export: saving book', [
                    'profile_id' => $id, 'ext' => $fileExt, 'path' => $relPath,
                ]);
                $tSave = microtime(true);
                $writer->save($absPath);
                $this->addTiming('xlsx_save', $tSave);
                $spreadsheet->disconnectWorksheets();
                unset($spreadsheet);
                // права: чтение+запись всем (0666), чтобы файл был доступен
                // на запись другим процессам (cron, CLI, веб-хиты)
                if (file_exists($absPath)) {
                    @chmod($absPath, 0666);
                }
                \Awz\Allxls\Logger::debug('pexport.export: book saved', [
                    'profile_id' => $id, 'size' => (int)@filesize($absPath),
                ]);
            }

            // CSV-выгрузка пишется сразу в целевой кодировке ($csvTargetCharset),
            // отдельная конвертация готового файла между хитами не нужна
            // (раньше перекодировка на каждом хите портила уже перекодированное)

            // накопленное общее время работы экспорта (продолжается между вызовами)
            $elapsed = microtime(true) - $hitStart;
            $totalTime = (float)($state['TOTAL_TIME'] ?? 0) + $elapsed;
            $totalSec = (int)round($totalTime);
            $this->processStats['Общее время работы'] =
                (intdiv($totalSec, 60) > 0 ? intdiv($totalSec, 60) . ' мин ' : '') . ($totalSec % 60) . ' сек';
            // скорость выгрузки: средняя за весь экспорт и за последний хит
            $totalRows = (int)($this->processStats['Выгружено строк'] ?? 0);
            $this->processStats['RPS: среднее'] =
                ($totalTime > 0 && $totalRows > 0) ? round($totalRows / $totalTime, 1) : 0;
            $rowsInHit = max(0, $processed - (int)($state['PROCESSED'] ?? 0));
            $this->processStats['RPS: последний хит'] =
                ($elapsed > 0 && $rowsInHit > 0) ? round($rowsInHit / $elapsed, 1) : 0;

            // завершение: копируем временный файл по финальному пути
            $stateFile = $relPath;
            $finalAbs = '';
            if ($done && is_file($absPath)) {
                $finalAbs = \Bitrix\Main\Application::getDocumentRoot().$finalPath;
                // финальный путь — только выделенный каталог выгрузок
                // <upload>/awz.allxls/ (realpath + префикс; upload может быть
                // символической ссылкой/вне document root, upload_dir —
                // кастомный) и расширение из allowlist; при нарушении — файл
                // остается во временном каталоге, выгрузка отдается из него
                $allowedDir = realpath(ProfilesHelper::getUploadDirReal().'/awz.allxls');
                if ($allowedDir === false) {
                    $allowedDir = str_replace('\\', '/', ProfilesHelper::getUploadDirReal().'/awz.allxls');
                }
                $finalDirReal = realpath(dirname($finalAbs));
                $finalExt = strtolower(pathinfo($finalAbs, PATHINFO_EXTENSION));
                $finalCheck = $finalDirReal !== false
                    ? $finalDirReal.'/'.basename($finalPath)
                    : false;
                if ($allowedDir === false || $finalCheck === false
                    || strpos($finalCheck, $allowedDir.DIRECTORY_SEPARATOR) !== 0
                    || !in_array($finalExt, ['csv', 'xlsx', 'json', 'xml'], true)) {
                    \Awz\Allxls\Logger::error('pexport.export: final path denied', [
                        'profile_id' => $id, 'final_path' => $finalPath,
                    ]);
                    $this->processErrors[] = 'Недопустимый путь файла выгрузки — файл остался во временном каталоге';
                    $finalAbs = '';
                }
                if ($finalAbs !== '') {
                    $finalDir = dirname($finalAbs);
                    if (!is_dir($finalDir)) @mkdir($finalDir, BX_DIR_PERMISSIONS ?? 0755, true);
                    if (@copy($absPath, $finalAbs)) {
                        @unlink($absPath);
                        $stateFile = $finalPath;
                    }
                }
            }

            // ротация выгрузок (резервное копирование) — механика на стороне сервиса:
            // ExportBase-сервис с методом rotateFinalFile раскладывает финальный
            // файл по слотам daily/weekly/monthly (каталог со случайным секретом,
            // секрет добавляется в SETTINGS по ссылке — сохраняется в профиль)
            if ($done && $finalAbs !== '' && is_file($finalAbs) && method_exists($service, 'rotateFinalFile')) {
                try {
                    $service->rotateFinalFile($id, $finalAbs, $settings);
                } catch (\Throwable $e) {
                    \Awz\Allxls\Logger::error('pexport.export: rotation failed', [
                        'profile_id' => $id, 'error' => $e->getMessage(),
                    ]);
                }
            }

            // сохраняем состояние
            $state = [
                'SHEET' => $done ? 0 : $sheetIdx,
                'LAST_ID' => $done ? 0 : $lastId,
                'PROCESSED' => $processed,
                // общее количество записей источника (кеш на прогон)
                'TOTAL' => $total,
                'STATS' => $this->processStats,
                // «живой» дамп для отображения прогресса cron-запуска в UI
                'STATS_VIEW' => $this->processStats,
                'ERRORS' => $this->processErrors,
                'FILE' => $stateFile,
                'DONE' => $done ? 'Y' : 'N',
                'UPDATED' => date('Y-m-d H:i:s'),
                'TOTAL_TIME' => $totalTime,
                // маркер cron-запуска (CLI) + heartbeat + старт прогона
                'SOURCE' => ($source !== '') ? $source : null,
                'CRON_ALIVE' => ($cronAlive > 0) ? $cronAlive : null,
                'RUN_STARTED' => $runStarted,
            ];
            $settings['PROCESS_EXPORT'] = $state;
            // событие финализации экспорта (до записи состояния в профиль)
            if ($done) {
                $this->fireExportFinishEvent($id, $settings);
            }
            ProfilesTable::update($id, ['SETTINGS' => $settings]);

            \Awz\Allxls\Logger::info('pexport.export: hit done', [
                'profile_id' => $id, 'done' => $done ? 'Y' : 'N',
                'processed' => $processed, 'sheetIdx' => $sheetIdx, 'lastId' => $lastId,
                'stateFile' => $stateFile, 'stateSize' => (int)@filesize($stateFile),
            ]);
            // тайминги хита (диагностика скорости выгрузки)
            $this->logHitTiming($id);

            if ($done) {
                $this->processStats['Прогресс, %'] = 100;
            } else {
                // остаток по количеству записей источника (фильтр экспорта)
                $this->processStats['Прогресс, %'] = ($total > 0)
                    ? min(99, (int)floor($processed * 100 / $total))
                    : 0;
            }

            // история запусков: прогресс/завершение ручного прогона
            if ($manualRunLogId > 0) {
                RunLogTable::logProgress(
                    $manualRunLogId,
                    (float)($this->processStats['Прогресс, %'] ?? 0),
                    (int)$processed,
                    (int)$total,
                    is_array($this->processErrors) ? count($this->processErrors) : 0,
                    !empty($done)
                );
            }

            // история хитов: итог текущего шага
            RunHitTable::logHitEnd(
                $hitLog['id'],
                (float)($this->processStats['Прогресс, %'] ?? 0),
                max(0, (int)$processed - $hitRowsBase),
                is_array($this->processErrors) ? count($this->processErrors) : 0,
                !empty($done)
            );

            return [
                'processed' => $processed,
                'total' => $total,
                'done' => $done,
                'percent' => (int)($this->processStats['Прогресс, %'] ?? 0),
                'errors' => $this->processErrors,
                'stats' => $this->processStats,
                'file_url' => $this->fileUrl($stateFile),
                'step_by_step' => $stepByStep,
                // подробная информация по выгруженному элементу (режим по одному)
                'debug' => (is_array($debugRow ?? null)) ? $debugRow : null,
                'item' => (is_array($debugRow ?? null))
                    ? ['id' => $debugRow['element_id'], 'skip' => $debugRow['skip']]
                    : null,
            ];
        } catch (\Throwable $e) {
            // тайминги хита при падении (диагностика скорости выгрузки)
            try { $this->logHitTiming($id, ' (exception)'); } catch (\Throwable $ignored) {}
            if (isset($xmlHandle) && is_resource($xmlHandle)) {
                @flock($xmlHandle, LOCK_UN);
                fclose($xmlHandle);
                $xmlHandle = null;
            }
            if (isset($csvHandle) && is_resource($csvHandle)) {
                @flock($csvHandle, LOCK_UN);
                fclose($csvHandle);
                $csvHandle = null;
            }
            \Awz\Allxls\Logger::error('pexport.export: exception', [
                'profile_id' => $id,
                'error' => $e->getMessage(),
                'file' => $e->getFile().':'.$e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            if ($logErrors) {
                \CEventLog::Add([
                    'SEVERITY' => 'ERROR',
                    'AUDIT_TYPE_ID' => 'AWZ_ALLXLS_PEXPORT_'.$id,
                    'MODULE_ID' => 'awz.allxls',
                    'ITEM_ID' => 'PROFILE#'.$id,
                    'DESCRIPTION' => $e->getMessage().' ('.$e->getTraceAsString().')',
                ]);
            }
            $this->addError(new \Bitrix\Main\Error($e->getMessage(), 'EXCEPTION'));
            // история хитов: фиксация упавшего шага (иначе в журнале
            // остается «нулевка» со статусом ok без понятной причины)
            RunHitTable::logHitEnd($hitLog['id'], 0, 0, 1, false, mb_substr($e->getMessage(), 0, 250), true);
            return null;
        }
    }

    /**
     * Сводка ошибок контроллера одной строкой (для журнала хитов).
     * @return string
     */
    protected function errorSummary(): string
    {
        $parts = [];
        foreach ($this->getErrors() as $error) {
            $parts[] = $error->getMessage().' ['.$error->getCode().']';
        }
        return mb_substr(implode('; ', array_unique($parts)), 0, 250);
    }

    /**
     * Финализация поточного JSON-файла: снимаем висячую запятую последнего
     * элемента и дописываем закрывающую скобку массива (пустой файл → []).
     */
    protected function jsonFinalizePart($handle): void
    {
        if (!is_resource($handle)) return;
        $size = (int)fstat($handle)['size'];
        if ($size > 2) {
            fseek($handle, $size - 2);
            $tail = fread($handle, 2);
            if ($tail === ",\n") {
                ftruncate($handle, $size - 2);
            }
            fseek($handle, 0, SEEK_END);
            fwrite($handle, "\n]");
        } else {
            ftruncate($handle, 0);
            fwrite($handle, "[]");
        }
        fflush($handle);
        @flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Финализация part-файлов листов (каждый — самостоятельный JSON-массив):
     * файл без закрывающей скобки (записи закончились запятой после обрыва
     * хита) доводится до валидного массива.
     *
     * @param array $parts [ключ => путь к part-файлу]
     * @return array
     */
    protected function jsonFinalizeParts(array $parts): array
    {
        foreach ($parts as $path) {
            if (!is_file($path)) continue;
            $size = (int)@filesize($path);
            if ($size >= 3 && substr((string)@file_get_contents($path, false, null, $size - 3, 3), 0, 1) !== ']') {
                $handle = @fopen($path, 'c+');
                if (!$handle) continue;
                $this->jsonFinalizePart($handle);
            }
        }
        return $parts;
    }

    /**
     * Нормализация произвольного имени кодировки CSV (CSV_ENCODING_CUSTOM)
     * к каноническому виду, понятному mb_convert_encoding/iconv:
     *  - кириллические названия транслитерируются («КОИ-8/Р» → KOI8-R,
     *    «ВИНДОВС-1251» → Windows-1251);
     *  - известные алиасы сводятся к канону (CP1251 → Windows-1251);
     *  - неподдерживаемые имена возвращаются пустой строкой (выгрузка
     *    остается в UTF-8, в список ошибок экспорта добавляется запись).
     *
     * @param string $charset исходное имя кодировки
     * @return string каноническое имя или '' если кодировка не поддерживается
     */
    public static function normalizeCharset(string $charset): string
    {
        $charset = trim($charset);
        if ($charset === '') return '';
        // звуковые замены русских названий кодировок (КИРИЛЛИЦА верхним регистром)
        $sound = str_replace(
            ['КОИ', 'ВИНДОВС', 'УТФ', 'СР', 'ИСО', 'ИБМ', '8Р', '8-Р'],
            ['KOI', 'WINDOWS', 'UTF', 'CP', 'ISO', 'IBM', '8R', '8R'],
            mb_strtoupper(trim($charset), 'UTF-8')
        );
        // кириллица → латиница (буквы, встречающиеся в названиях кодировок)
        $cyr = ['А'=>'A','В'=>'B','С'=>'C','Е'=>'E','Н'=>'H','К'=>'K','М'=>'M','О'=>'O',
                'Р'=>'R','Т'=>'T','Х'=>'X','У'=>'U','И'=>'I','Д'=>'D','П'=>'P','Ф'=>'F',
                'Л'=>'L','Г'=>'G','З'=>'Z','Ы'=>'Y','Э'=>'E','Ю'=>'YU','Я'=>'YA'];
        $latin = strtr($sound, $cyr);
        // канонические алиасы: без разделителей и в верхнем регистре
        $compact = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $latin));
        $canonical = [
            'KOI8R' => 'KOI8-R',
            'CP1251' => 'Windows-1251',
            'WINDOWS1251' => 'Windows-1251',
            'CP1252' => 'Windows-1252',
            'WINDOWS1252' => 'Windows-1252',
            'UTF8' => 'UTF-8',
            'CP65001' => 'UTF-8',
            'CP866' => 'CP866',
            'IBM866' => 'CP866',
            'ISO88591' => 'ISO-8859-1',
            'LATIN1' => 'ISO-8859-1',
            'ISO885915' => 'ISO-8859-15',
            'CP1250' => 'Windows-1250',
            'WINDOWS1250' => 'Windows-1250',
            'CP1257' => 'Windows-1257',
            'WINDOWS1257' => 'Windows-1257',
        ];
        if (isset($canonical[$compact])) return $canonical[$compact];
        // не канонический алиас — проверяем исходное имя как есть
        if (self::charsetSupported($latin)) return $latin;
        if (self::charsetSupported($charset)) return $charset;
        return '';
    }

    /**
     * Проверка, что кодировка поддерживается mb_convert_encoding или iconv.
     */
    protected static function charsetSupported(string $charset): bool
    {
        if ($charset === '') return false;
        try {
            $t = @mb_convert_encoding('a', $charset, 'UTF-8');
            if (is_string($t) && $t !== '') return true;
        } catch (\Throwable $e) {
            // PHP 8: ValueError на неизвестной кодировке
        }
        $t = @iconv('UTF-8', $charset, 'a');
        return ($t !== false && $t !== null);
    }

    /**
     * Конвертация значения CSV-ячейки в целевую кодировку выгрузки
     * ($charset: UTF-8/пусто → без изменений). Единая для заголовка
     * и данных — иначе файл получается в разных кодировках.
     */
    protected function csvEncodeValue(string $value, string $charset): string
    {
        if ($charset === '' || $value === '') return $value;
        try {
            $converted = @mb_convert_encoding($value, $charset, 'UTF-8');
        } catch (\Throwable $e) {
            $converted = false;
        }
        if (is_string($converted) && $converted !== '') return $converted;
        try {
            $converted = @iconv('UTF-8', $charset.'//TRANSLIT', $value);
        } catch (\Throwable $e) {
            $converted = false;
        }
        if (is_string($converted)) return $converted;
        // не удалось сконвертировать — ячейка без преобразования
        \Awz\Allxls\Logger::warning('pexport.export: csv value charset conversion failed', [
            'charset' => $charset,
        ]);
        return $value;
    }

    /**
     * Применение опций обработки колонки к значению: TRIM, CASE.
     */
    protected function applyColumnValue(string $value, array $column): string
    {
        if (($column['TRIM'] ?? '') === 'Y') {
            $value = trim($value);
        }
        $case = (string)($column['CASE'] ?? '');
        if ($case !== '' && $value !== '') {
            switch ($case) {
                case 'lower':
                    $value = mb_strtolower($value, 'UTF-8');
                    break;
                case 'upper':
                    $value = mb_strtoupper($value, 'UTF-8');
                    break;
                case 'firstupper':
                    $value = mb_strtoupper(mb_substr($value, 0, 1, 'UTF-8'), 'UTF-8')
                        .mb_strtolower(mb_substr($value, 1, null, 'UTF-8'), 'UTF-8');
                    break;
            }
        }
        return $value;
    }

    /**
     * Многозначность поля экспорта: у одиночных полей разделитель
     * множественного значения не показывается и не применяется.
     *
     * @param string $field код поля (ID поля источника)
     * @param int    $iblockId ID инфоблока (для свойств)
     * @return bool
     */
    protected static function isMultiExportField(string $field, int $iblockId): bool
    {
        // поля разделов с множественностью
        if (in_array($field, ['IBLOCK_SECTION', 'CATEGORY_PATH'], true)) return true;
        // свойства: множественность — из флага свойства
        if (strpos($field, 'PROPERTY_') === 0 && $iblockId > 0) {
            $code = substr($field, strlen('PROPERTY_'));
            try {
                $prop = \Bitrix\Iblock\PropertyTable::getList([
                    'select' => ['MULTIPLE'],
                    'filter' => ['=IBLOCK_ID' => $iblockId, '=CODE' => $code],
                    'limit' => 1,
                ])->fetch();
                if ($prop) return ($prop['MULTIPLE'] ?? 'N') === 'Y';
            } catch (\Throwable $e) {
                \Awz\Allxls\Logger::warning('pexport.isMultiExportField: property lookup failed', [
                    'iblock' => $iblockId, 'field' => $field,
                ]);
            }
        }
        return false;
    }

    /**
     * Нормализация правил колонки в формате импорта (MapRules).
     *
     * Поддерживаются типы transform и skip (delete/unset/entity экспорту
     * не применимы и отбрасываются). Старые форматы конвертируются:
     *  - {ACTION: skip_row} → skip с условием «пустое значение»;
     *  - условие прямо в правиле (OP/VALUE/VALUE2 без CONDITIONS) —
     *    заворачивается в CONDITIONS.
     *
     * @param array $rules массив правил
     * @return array
     */
    protected static function normalizeExportRules(array $rules): array
    {
        $result = [];
        foreach ($rules as $rule) {
            if (!is_array($rule)) continue;
            $type = (string)($rule['TYPE'] ?? '');
            // старый формат: {ACTION: skip_row, CONDITION: empty}
            if ($type === '' && (string)($rule['ACTION'] ?? '') === 'skip_row') {
                $result[] = [
                    'TYPE' => 'skip',
                    'AGG' => 'AND',
                    'CONDITIONS' => [['OP' => 'empty', 'VALUE' => '', 'VALUE2' => '']],
                ];
                continue;
            }
            if ($type !== 'transform' && $type !== 'skip' && $type !== 'skipcol') continue;

            // обратная совместимость: условие прямо в правиле (без CONDITIONS)
            $conditions = (isset($rule['CONDITIONS']) && is_array($rule['CONDITIONS']))
                ? $rule['CONDITIONS']
                : [['OP' => (string)($rule['OP'] ?? 'eq'), 'VALUE' => (string)($rule['VALUE'] ?? ''), 'VALUE2' => (string)($rule['VALUE2'] ?? '')]];

            $entry = [
                'TYPE' => $type,
                'AGG' => in_array(($rule['AGG'] ?? 'AND'), ['AND', 'OR', 'AND_NOT', 'OR_NOT'], true) ? $rule['AGG'] : 'AND',
                'CONDITIONS' => self::normalizeExportConditions($conditions),
            ];
            if ($type === 'transform') {
                $entry['ACTION'] = (string)($rule['ACTION'] ?? 'replace');
                $entry['ACTION_VALUE'] = (string)($rule['ACTION_VALUE'] ?? '');
                $entry['ACTION_VALUE2'] = (string)($rule['ACTION_VALUE2'] ?? '');
            }
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * Нормализация дерева условий правил экспорта (формат импорта,
     * лист-условие может задавать SOURCE — колонку/макрос источника).
     */
    protected static function normalizeExportConditions(array $conditions): array
    {
        $result = [];
        foreach ($conditions as $cond) {
            if (!is_array($cond)) continue;
            if (isset($cond['CHILDREN']) && is_array($cond['CHILDREN'])) {
                $agg = (string)($cond['AGG'] ?? 'AND');
                $result[] = [
                    'AGG' => in_array($agg, ['AND', 'OR', 'AND_NOT', 'OR_NOT'], true) ? $agg : 'AND',
                    'CHILDREN' => self::normalizeExportConditions($cond['CHILDREN']),
                ];
                continue;
            }
            $entry = [
                'SOURCE' => (string)($cond['SOURCE'] ?? ''),
                'OP' => (string)($cond['OP'] ?? 'eq'),
                'VALUE' => (string)($cond['VALUE'] ?? ''),
                'VALUE2' => (string)($cond['VALUE2'] ?? ''),
            ];
            if ($entry['SOURCE'] === '') unset($entry['SOURCE']);
            $result[] = $entry;
        }
        return $result;
    }

    /**
     * URL файла выгрузки (относительный).
     */
    protected function fileUrl(string $relPath): string
    {
        return $relPath !== '' ? $relPath : '';
    }

    /**
     * Формат файла выгрузки: EXPORT_FILE_EXT, иначе — расширение FILE_PATH.
     */
    protected function exportFileExt(array $settings): string
    {
        $ext = strtolower(trim((string)($settings['EXPORT_FILE_EXT'] ?? '')));
        if ($ext === '') {
            $ext = strtolower(pathinfo((string)($settings['FILE_PATH'] ?? ''), PATHINFO_EXTENSION));
        }
        return $ext;
    }

    /**
     * Колонка-шаблон XML: тег с атрибутами прописан в имени колонки
     * (содержит ### или <), каждый ### — слот со своим полем.
     */
    public static function isXmlTemplateColumn($column): bool
    {
        if (!is_array($column)) return false;
        $name = (string)($column['NAME'] ?? '');
        return (strpos($name, '###') !== false || strpos($name, '<') !== false);
    }

    /**
     * Сборка значения колонки-шаблона XML: тег с атрибутами прописан
     * в имени колонки, например <g:availability name="###">###</g:availability>;
     * каждый ### — слот (XML_SLOTS) со своим полем и настройками
     * (TRIM/CASE/RULES/XML_TEXT_MODE/PIC_MODE). Если ### стоит внутри
     * кавычек атрибута (= "###") — значение экранируется как атрибут,
     * иначе — как текст (escape или CDATA по настройке слота).
     *
     * @return array {html: string, skip: bool} — skip: правило слота
     *     потребовало пропустить всю строку выгрузки
     */
    protected function buildXmlTemplateColumn(array $column, array $rawValues, array $fields, ExportBase $service, array $fileFields = []): array
    {
        $template = (string)($column['NAME'] ?? '');
        $slots = is_array($column['XML_SLOTS'] ?? null) ? $column['XML_SLOTS'] : [];

        // конфиг слотов для макросов #COL_*# (формат импорта)
        $columnsCfg = [];
        foreach ($slots as $slot) {
            $field = (string)($slot['FIELD'] ?? '');
            if ($field === '' || isset($columnsCfg[$field])) continue;
            $columnsCfg[$field] = ['LETTER' => '', 'HEADER' => '', 'ALIAS' => ''];
        }
        $options = [
            'columns' => $columnsCfg,
            'iblock_id' => '',
            'entity_id' => '',
        ];

        $segments = explode('###', $template);
        $total = count($segments);
        $html = '';
        $slotIdx = 0;
        for ($i = 0; $i < $total; $i++) {
            $html .= $segments[$i];
            if ($i === $total - 1) break;
            $slot = is_array($slots[$slotIdx] ?? null) ? $slots[$slotIdx] : null;
            $slotIdx++;
            if (!$slot || (string)($slot['FIELD'] ?? '') === '') {
                continue; // слот без поля — пустое значение
            }
            $field = (string)$slot['FIELD'];
            $value = (string)($rawValues[$field]
                ?? $service->extractFieldValue($fields, $field, (string)($slot['DELIMETER'] ?? ', ')));
            if (in_array($field, $fileFields, true)) {
                // изображение/файл: формат вывода — опция слота PIC_MODE
                $value = $this->resolveFileValue($value, (string)($slot['PIC_MODE'] ?? 'path'));
            }
            $value = $this->applyColumnValue($value, $slot);

            // правила обработки слота (transform + skip + skipcol, движок импорта)
            $rules = self::normalizeExportRules((array)($slot['RULES'] ?? []));
            if ($rules) {
                MapRules::$lastSkip = false;
                MapRules::$lastDelete = false;
                MapRules::$lastUnset = false;
                MapRules::$lastSkipCol = false;
                MapRules::$lastApplied = [];
                $options['from'] = $field;
                $result = MapRules::processRules($rules, $value, $rawValues, $options);
                $value = $result['value'];
                if (!empty($result['skip'])) {
                    return ['html' => '', 'skip' => true];
                }
                if (!empty($result['skipcol'])) {
                    // skipcol слота: значение слота пустое (### → пусто)
                    $value = '';
                }
            }

            // ### внутри кавычек атрибута (= "###" / ='###') — значение
            // атрибута (всегда экранирование), иначе — текст тега
            // (escape | cdata | none)
            $isAttr = preg_match('/=\s*"[^"]*$/', $html) || preg_match("/=\s*'[^']*$/", $html);
            $slotMode = (string)($slot['XML_TEXT_MODE'] ?? 'escape');
            if ($isAttr) {
                $html .= \Awz\Allxls\Helper\ProfilesHelper::xmlEscape($value);
            } elseif ($slotMode === 'cdata') {
                $html .= $this->xmlCdata($value);
            } elseif ($slotMode === 'none') {
                $html .= $value;
            } else {
                $html .= \Awz\Allxls\Helper\ProfilesHelper::xmlEscape($value);
            }
        }
        return ['html' => $html, 'skip' => false];
    }

    /**
     * Значение файлового поля (PREVIEW_PICTURE/DETAIL_PICTURE/свойство «Файл»)
     * в выбранном формате (опция колонки PIC_MODE, шестеренка):
     *  - path (по умолчанию) — путь к файлу (/upload/...);
     *  - id — ID файла (b_file);
     *  - name — имя файла (FILE_NAME);
     *  - external_id — внешний код файла (EXTERNAL_ID из b_file).
     * Файл ID < 1 или не найден → пустая строка.
     */
    protected function resolveFileValue($fileId, string $mode = 'path'): string
    {
        $fileId = (int)$fileId;
        if ($fileId <= 0) return '';
        if (!in_array($mode, ['id', 'name', 'external_id'], true)) {
            // path и неизвестные режимы — путь (обратная совместимость)
            return (string)\CFile::GetPath($fileId);
        }
        if ($mode === 'id') return (string)$fileId;
        static $cache = [];
        if (!isset($cache[$fileId])) {
            $dbRes = \CFile::GetByID($fileId);
            $cache[$fileId] = is_object($dbRes) ? (array)($dbRes->Fetch() ?: []) : [];
        }
        $file = $cache[$fileId];
        if (!$file) return '';
        if ($mode === 'name') return (string)($file['FILE_NAME'] ?? '');
        return (string)($file['EXTERNAL_ID'] ?? '');
    }

    /**
     * Обертка значения в CDATA-секцию (вхождение ]]> экранируется
     * разбиением на две секции).
     */
    protected function xmlCdata(string $value): string
    {
        // пустое значение — тег без CDATA-обертки
        if ($value === '') return '';
        return '<![CDATA['.str_replace(']]>', ']]]]><![CDATA[>', $value).']]>';
    }

    /**
     * Значение XML-тега колонки с учетом настроек (шаг 3, формат .xml):
     *  - XML_TAG — имя тега (можно с префиксом: g:availability) или полный
     *    шаблон вида <g:availability name="###">###</g:availability>;
     *    вхождения ###: первое — значение атрибута, второе — значение тега
     *    (пустой шаблон — тег по транслиту названия колонки);
     *  - XML_ATTR_FIELD / XML_VALUE_FIELD — поля источника для значения
     *    атрибута и значения тега (пусто — значение самой колонки);
     *  - XML_TEXT_MODE — escape (экранирование спецсимволов, по умолчанию)
     *    | cdata (обертка <![CDATA[...]]>).
     */
    protected function buildXmlTag(
        string $fallbackKey,
        string $value,
        array $column,
        array $rawValues,
        array $fields,
        ExportBase $service,
        array $fileFields = [],
        array $picModes = []
    ): string {
        $tag = trim((string)($column['XML_TAG'] ?? ''));
        $mode = (string)($column['XML_TEXT_MODE'] ?? 'escape');
        if (!in_array($mode, ['escape', 'cdata', 'none'], true)) $mode = 'escape';

        // значение тега: выбранное поле или значение самой колонки
        $valueField = trim((string)($column['XML_VALUE_FIELD'] ?? ''));
        if ($valueField !== '' && $valueField !== (string)($column['FIELD'] ?? '')) {
            $value = (string)($rawValues[$valueField]
                ?? $service->extractFieldValue($fields, $valueField, ', '));
            if (in_array($valueField, $fileFields, true)) {
                // файловое поле: формат по опции PIC_MODE колонки-цели
                $value = $this->resolveFileValue($value, (string)($picModes[$valueField] ?? 'path'));
            }
        }
        $content = match ($mode) {
            'cdata' => $this->xmlCdata($value),
            'none' => $value,
            default => \Awz\Allxls\Helper\ProfilesHelper::xmlEscape($value),
        };

        // значение атрибута: выбранное поле или значение самой колонки
        $attrField = trim((string)($column['XML_ATTR_FIELD'] ?? ''));
        $attrValue = '';
        if ($attrField !== '') {
            $attrRaw = (string)($rawValues[$attrField]
                ?? $service->extractFieldValue($fields, $attrField, ', '));
            if (in_array($attrField, $fileFields, true)) {
                $attrRaw = $this->resolveFileValue($attrRaw, (string)($picModes[$attrField] ?? 'path'));
            }
            $attrValue = \Awz\Allxls\Helper\ProfilesHelper::xmlEscape($attrRaw);
        }

        if ($tag === '') {
            return '<'.$fallbackKey.'>'.$content.'</'.$fallbackKey.'>';
        }

        if (strpos($tag, '<') === false) {
            // имя тега (возможно с префиксом); ### — значение атрибута;
            // закрывающий тег — только имя, без атрибутов
            $tagName = trim((string)(explode(' ', trim($tag))[0] ?? $tag));
            if (strpos($tag, '###') !== false) {
                if ($attrValue !== '') {
                    $tag = preg_replace('/###/', $attrValue, $tag, 1);
                } else {
                    // атрибут не выбран — убираем ### вместе с пустым атрибутом
                    $tag = trim(preg_replace('/\S*###/', '', $tag, 1));
                    $tagName = trim((string)(explode(' ', trim($tag))[0] ?? $tag));
                }
            } elseif ($attrValue !== '') {
                // атрибут выбран, в имени тега нет ### — добавляем name="..."
                $tag .= ' name="'.$attrValue.'"';
            }
            return '<'.$tag.'>'.$content.'</'.$tagName.'>';
        }

        // полный шаблон тега: 1-е ### — атрибут, 2-е — значение тега
        $count = 0;
        if ($attrValue !== '') {
            $tag = preg_replace('/###/', $attrValue, $tag, 1, $count);
        } else {
            $tag = preg_replace('/[a-zA-Z0-9_\-:]+\s*=\s*"###"\s*/', '', $tag, 1, $count);
        }
        $tag = preg_replace('/###/', $content, $tag, 1);
        return $tag;
    }

    /**
     * Загрузка профиля с проверкой типа (export).
     */
    protected function getProfile(int $id): ?array
    {
        $id = (int)$id;
        if ($id <= 0) {
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PROFILES_NOT_FOUND'), 'NOT_FOUND'
            ));
            return null;
        }
        $profile = ProfilesTable::getById($id)->fetch();
        if (!$profile) {
            $this->addError(new \Bitrix\Main\Error(
                Loc::getMessage('AWZ_ALLXLS_API_PROFILES_NOT_FOUND'), 'NOT_FOUND'
            ));
            return null;
        }
        return $profile;
    }
}
