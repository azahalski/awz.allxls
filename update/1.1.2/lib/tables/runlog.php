<?php
namespace Awz\Allxls\Tables;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Config\Option;
use Awz\Allxls\Logger;

/**
 * ORM журнал запусков профилей (история запусков).
 * Записывается Runner'ом (cron-прогон, агент Bitrix, отдельное cron-задание):
 * статус прогона (done|error|step), процент обработки, обработано/всего строк,
 * количество ошибок, краткое сообщение и полная статистика хитов (STATS — serialize).
 *
 * Используется админ-страницей Tables\AdminPages\RunList («История запусков»).
 * Очистка — агентом cleanAgent() по опции RUN_LOG_KEEP_DAYS (дни, 0 — не удалять).
 */
class RunLogTable extends DataManager
{
    /** @var bool|null готовность таблицы (ленивая миграция) */
    private static ?bool $tableReady = null;

    /** @var string имя функции агента очистки (для регистрации) */
    public const AGENT_FUNCTION = '\\Awz\\Allxls\\Tables\\RunLogTable::cleanAgent();';

    /** статус: прогон завершен */
    public const STATUS_DONE = 'done';
    /** статус: ошибка прогона */
    public const STATUS_ERROR = 'error';
    /** статус: пошаговый режим, обработка не завершена (продолжится на следующем вызове) */
    public const STATUS_STEP = 'step';
    /** статус: обработка в процессе (ручной запуск) */
    public const STATUS_RUN = 'run';
    /** статус: обработка остановлена вручную из интерфейса (можно продолжить) */
    public const STATUS_PAUSE = 'pause';
    /** статус: прогон прерван (сбой, закрытие страницы, новый прогон) */
    public const STATUS_INTERRUPT = 'interrupt';
    /** статус: прогон не состоялся (профиль заблокирован/не время и т.п.) */
    public const STATUS_SKIP = 'skip';

    public static function getTableName(): string
    {
        return 'b_awz_allxls_runs';
    }

    public static function getMap(): array
    {
        return [
            (new IntegerField('ID'))
                ->configurePrimary(true)
                ->configureAutocomplete(true),

            (new IntegerField('PROFILE_ID'))
                ->configureRequired(true)
                ->configureDefaultValue(0)
                ->configureTitle('ID профиля'),

            (new StringField('TYPE'))
                ->configureRequired(true)
                ->configureDefaultValue('import')
                ->configureSize(10)
                ->configureTitle('Тип профиля (import|export)'),

            (new StringField('STATUS'))
                ->configureRequired(true)
                ->configureDefaultValue(self::STATUS_DONE)
                ->configureSize(10)
                ->configureTitle('Статус прогона (done|error|step|skip)'),

            (new FloatField('PERCENT'))
                ->configureDefaultValue(0)
                ->configureTitle('Процент обработки'),

            (new IntegerField('PROCESSED'))
                ->configureDefaultValue(0)
                ->configureTitle('Обработано строк/записей'),

            (new IntegerField('TOTAL'))
                ->configureDefaultValue(0)
                ->configureTitle('Всего строк/записей (0 — неизвестно)'),

            (new IntegerField('ERRORS_COUNT'))
                ->configureDefaultValue(0)
                ->configureTitle('Количество ошибок прогона'),

            (new StringField('MESSAGE'))
                ->configureSize(255)
                ->configureTitle('Сообщение прогона'),

            (new TextField('STATS'))
                ->configureTitle('Полная статистика (serialize)'),

            (new StringField('SOURCE'))
                ->configureRequired(true)
                ->configureDefaultValue('cron')
                ->configureSize(10)
                ->configureTitle('Способ запуска (agent|cron|explicit)'),

            (new DatetimeField('DATE_START'))
                ->configureRequired(true)
                ->configureDefaultValue(function () {
                    return new DateTime();
                })
                ->configureTitle('Время старта прогона'),

            (new DatetimeField('DATE_END'))
                ->configureTitle('Время завершения прогона'),

            (new IntegerField('DURATION'))
                ->configureDefaultValue(0)
                ->configureTitle('Длительность, сек'),
        ];
    }

    /**
     * Проверка доступности таблицы (создается инсталлятором, install.sql).
     */
    public static function ensureTable(): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        self::$tableReady = false;
        try {
            \Bitrix\Main\Application::getConnection()
                ->queryScalar("SELECT COUNT(*) FROM " . static::getTableName());
            self::$tableReady = true;
        } catch (\Throwable $e) {
            self::$tableReady = false;
        }
        return self::$tableReady;
    }

    /**
     * Начало прогона: запись старта.
     * @param int $profileId
     * @param string $type import|export
     * @param string $source agent|cron|explicit|manual
     * @param string|null $status null — cron-прогон (STATUS_STEP); STATUS_RUN — ручной запуск
     * @return int ID записи (0 — не удалось)
     */
    public static function logStart(int $profileId, string $type, string $source, ?string $status = null): int
    {
        if (!self::ensureTable() || $profileId <= 0) {
            Logger::debug('RunLogTable::logStart: запись старта пропущена', [
                'profile_id' => $profileId,
                'type' => $type,
                'source' => $source,
                'table_ready' => self::$tableReady,
            ]);
            return 0;
        }
        try {
            // незавершенные/приостановленные прогоны этого профиля — прерваны
            // (новый запуск закрыл их)
            self::closeStale($profileId);
            $result = self::add([
                'PROFILE_ID' => $profileId,
                'TYPE' => ($type === 'export') ? 'export' : 'import',
                'STATUS' => ($status !== null) ? $status : self::STATUS_STEP,
                'SOURCE' => mb_substr($source, 0, 10),
                'DATE_START' => new DateTime(),
            ]);
            $id = $result->isSuccess() ? (int)$result->getId() : 0;
            Logger::debug('RunLogTable::logStart: старт прогона', [
                'id' => $id,
                'profile_id' => $profileId,
                'type' => $type,
                'source' => $source,
                'errors' => $result->isSuccess() ? [] : $result->getErrorMessages(),
            ]);
            return $id;
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось записать старт прогона', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Обновление прогресса активного прогона.
     * @param int $id ID записи запуска
     * @param float $percent
     * @param int $processed
     * @param int $total
     * @param int $errorsCount
     * @param bool $done true — прогон завершен (статус done, дата завершения, длительность)
     * @param string|null $message
     */
    public static function logProgress(
        int $id,
        float $percent = 0,
        int $processed = 0,
        int $total = 0,
        int $errorsCount = 0,
        bool $done = false,
        ?string $message = null
    ): void {
        if ($id <= 0) {
            Logger::debug('RunLogTable::logProgress: нет активной записи прогона (id=0)', [
                'percent' => $percent,
                'processed' => $processed,
            ]);
            return;
        }
        try {
            $fields = [
                'STATUS' => $done ? self::STATUS_DONE : self::STATUS_RUN,
                'PERCENT' => (float)$percent,
                'PROCESSED' => max(0, $processed),
                'TOTAL' => max(0, $total),
                'ERRORS_COUNT' => max(0, $errorsCount),
            ];
            if ($message !== null) {
                $fields['MESSAGE'] = mb_substr($message, 0, 255);
            }
            if ($done) {
                $fields['DATE_END'] = new DateTime();
                $fields['DURATION'] = self::durationFromStart($id);
            }
            self::update($id, $fields);
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось записать прогресс прогона', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Остановка обработки из интерфейса: последний активный прогон — пауза.
     * @param int $profileId
     * @return bool
     */
    public static function pauseLatest(int $profileId): bool
    {
        if ($profileId <= 0 || !self::ensureTable()) {
            return false;
        }
        try {
            $row = self::getList([
                'select' => ['ID'],
                'filter' => ['=PROFILE_ID' => $profileId, '=STATUS' => self::STATUS_RUN],
                'order' => ['ID' => 'DESC'],
                'limit' => 1,
            ])->fetch();
            if (!$row) {
                return false;
            }
            return self::update((int)$row['ID'], ['STATUS' => self::STATUS_PAUSE])->isSuccess();
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось записать паузу прогона', ['error' => $e->getMessage()]);
            return false;
        }
    }

    /**
     * Финализация активного/приостановленного ручного прогона («Завершить»
     * или новый запуск): запись закрывается с датой завершения и длительностью.
     * @param int $profileId
     * @param string $status STATUS_DONE | STATUS_INTERRUPT
     */
    public static function finalizeActive(int $profileId, string $status = self::STATUS_DONE): void
    {
        if ($profileId <= 0 || !self::ensureTable()) {
            return;
        }
        try {
            $conn = \Bitrix\Main\Application::getConnection();
            $helper = $conn->getSqlHelper();
            $now = $helper->convertToDbDateTime(new DateTime());
            // длительность: NOW - DATE_START
            $conn->queryExecute(sprintf(
                "UPDATE %s SET STATUS = '%s', DATE_END = %s, DURATION = %s WHERE PROFILE_ID = %d AND STATUS IN ('%s','%s')",
                $helper->quote(self::getTableName()),
                self::STATUS_INTERRUPT === $status ? self::STATUS_INTERRUPT : self::STATUS_DONE,
                $now,
                ($conn->getType() === 'pgsql') ? 'EXTRACT(EPOCH FROM (NOW() - DATE_START))' : 'TIMESTAMPDIFF(SECOND, DATE_START, NOW())',
                $profileId,
                self::STATUS_RUN,
                self::STATUS_PAUSE
            ));
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось завершить активный прогон', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Последняя активная запись прогона (run/pause) — продолжение прогона.
     * @param int $profileId
     * @return int 0 — активных записей нет
     */
    public static function latestActive(int $profileId): int
    {
        if ($profileId <= 0) {
            return 0;
        }
        try {
            $row = self::getList([
                'select' => ['ID'],
                'filter' => ['=PROFILE_ID' => $profileId, ['=STATUS' => self::STATUS_RUN]],
                'order' => ['ID' => 'DESC'],
                'limit' => 1,
            ])->fetch();
            if (!$row) {
                $row = self::getList([
                    'select' => ['ID'],
                    'filter' => ['=PROFILE_ID' => $profileId, '=STATUS' => self::STATUS_PAUSE],
                    'order' => ['ID' => 'DESC'],
                    'limit' => 1,
                ])->fetch();
            }
            $id = $row ? (int)$row['ID'] : 0;
            Logger::debug('RunLogTable::latestActive: поиск активного прогона', [
                'profile_id' => $profileId,
                'found_id' => $id,
            ]);
            return $id;
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable::latestActive: ошибка поиска активного прогона', ['error' => $e->getMessage()]);
            return 0;
        }
    }

    /**
     * Незавершенные прогоны (run/pause) закрываются статусом interrupt.
     * @param int $profileId
     * @param int $excludeId ID записи, которую не трогать
     */
    public static function closeStale(int $profileId, int $excludeId = 0): void
    {
        if ($profileId <= 0 || !self::ensureTable()) {
            return;
        }
        try {
            $conn = \Bitrix\Main\Application::getConnection();
            $helper = $conn->getSqlHelper();
            $now = $helper->convertToDbDateTime(new DateTime());
            $conn->queryExecute(sprintf(
                "UPDATE %s SET STATUS = '%s', DATE_END = %s WHERE PROFILE_ID = %d AND ID <> %d AND STATUS IN ('%s','%s')",
                $helper->quote(self::getTableName()),
                self::STATUS_INTERRUPT,
                $now,
                $profileId,
                $excludeId,
                self::STATUS_RUN,
                self::STATUS_PAUSE
            ));
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось закрыть незавершенные прогоны', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Длительность прогона (от DATE_START), сек.
     * @param int $id
     * @return int
     */
    private static function durationFromStart(int $id): int
    {
        try {
            $row = self::getRow(['select' => ['DATE_START'], 'filter' => ['=ID' => $id]]);
            if ($row && $row['DATE_START'] instanceof DateTime) {
                return max(0, time() - $row['DATE_START']->getTimestamp());
            }
        } catch (\Throwable $e) {
        }
        return 0;
    }

    /**
     * Завершение прогона: запись итогов.
     * @param int $id ID записи запуска
     * @param string $status done|error|step|skip
     * @param string $message
     * @param float $percent
     * @param int $processed
     * @param int $total
     * @param int $errorsCount
     * @param array|null $stats полная статистика (serialize)
     * @param int|null $duration сек (null — посчитать от DATE_START)
     */
    public static function logFinish(
        int $id,
        string $status,
        string $message = '',
        float $percent = 0,
        int $processed = 0,
        int $total = 0,
        int $errorsCount = 0,
        ?array $stats = null,
        ?int $duration = null
    ): void {
        if ($id <= 0) {
            return;
        }
        try {
            $fields = [
                'STATUS' => mb_substr($status, 0, 10),
                'MESSAGE' => mb_substr($message, 0, 255),
                'PERCENT' => (float)$percent,
                'PROCESSED' => max(0, $processed),
                'TOTAL' => max(0, $total),
                'ERRORS_COUNT' => max(0, $errorsCount),
                'STATS' => is_array($stats) ? serialize($stats) : null,
            ];
            // дата завершения — только по факту финального статуса;
            // пошаговый режим (step) продолжится на следующем вызове
            if ($status !== self::STATUS_STEP) {
                $fields['DATE_END'] = new DateTime();
                $fields['DURATION'] = ($duration !== null) ? max(0, $duration) : self::durationFromStart($id);
            }
            self::update($id, $fields);
        } catch (\Throwable $e) {
            Logger::warning('RunLogTable: не удалось записать итог прогона', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Очистка истории запусков по опции RUN_LOG_KEEP_DAYS (дни).
     * 0 — очистка выключена.
     */
    public static function cleanOld(): void
    {
        $days = (int)Option::get('awz.allxls', 'RUN_LOG_KEEP_DAYS', '0', '');
        if ($days <= 0 || !self::ensureTable()) {
            return;
        }
        $deadline = new DateTime();
        $deadline->add('-' . $days . ' days');
        try {
            self::deleteByFilter(['<DATE_START' => $deadline]);
        } catch (\Throwable $e) {
        }
    }

    /**
     * Агент очистки истории запусков (раз в сутки).
     * @return string
     */
    public static function cleanAgent(): string
    {
        try {
            self::cleanOld();
        } catch (\Throwable $e) {
        }
        // заодно — история хитов (та же опция хранения)
        try {
            RunHitTable::cleanOld();
        } catch (\Throwable $e) {
        }
        return self::AGENT_FUNCTION;
    }

    /**
     * Регистрация агента очистки (интервал 24 часа).
     * @return bool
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
            '', 'Y', '', 210, false
        );
    }

    /**
     * Снять агент очистки.
     * @return bool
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
