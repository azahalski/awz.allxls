<?php
namespace Awz\Allxls\Tables;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\FloatField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Config\Option;
use Awz\Allxls\Logger;

/**
 * ORM журнал хитов (шагов) обработки — запись на каждый вызов
 * importAction/exportAction: номер шага внутри прогона, время старта шага,
 * длительность, обработано строк за шаг, процент, ошибки, сообщение.
 * Привязан к прогону (RUN_ID — ID записи RunLogTable) и профилю.
 *
 * Используется админ-страницей Tables\AdminPages\RunHitList («Хиты прогонов»).
 * Очистка — агентом RunLogTable::cleanAgent() по опции RUN_LOG_KEEP_DAYS.
 */
class RunHitTable extends DataManager
{
    /** @var bool|null готовность таблицы (ленивая миграция) */
    private static ?bool $tableReady = null;

    /** шаг успешно обработан (обработка продолжится следующим хитом) */
    public const STATUS_OK = 'ok';
    /** шаг завершил весь прогон */
    public const STATUS_DONE = 'done';
    /** шаг завершился ошибкой */
    public const STATUS_ERROR = 'error';

    public static function getTableName(): string
    {
        return 'b_awz_allxls_runs_hits';
    }

    public static function getMap(): array
    {
        return [
            (new IntegerField('ID'))
                ->configurePrimary(true)
                ->configureAutocomplete(true),

            (new IntegerField('RUN_ID'))
                ->configureRequired(true)
                ->configureDefaultValue(0)
                ->configureTitle('ID записи прогона (RunLogTable)'),

            (new IntegerField('PROFILE_ID'))
                ->configureRequired(true)
                ->configureDefaultValue(0)
                ->configureTitle('ID профиля'),

            (new StringField('TYPE'))
                ->configureRequired(true)
                ->configureDefaultValue('import')
                ->configureSize(10)
                ->configureTitle('Тип профиля (import|export)'),

            (new IntegerField('HIT_NUM'))
                ->configureDefaultValue(1)
                ->configureTitle('Номер шага в прогоне'),

            (new DatetimeField('DATE_START'))
                ->configureRequired(true)
                ->configureDefaultValue(function () {
                    return new DateTime();
                })
                ->configureTitle('Время старта шага'),

            (new IntegerField('DURATION'))
                ->configureDefaultValue(0)
                ->configureTitle('Длительность шага, сек'),

            (new IntegerField('PROCESSED'))
                ->configureDefaultValue(0)
                ->configureTitle('Обработано строк за шаг'),

            (new FloatField('PERCENT'))
                ->configureDefaultValue(0)
                ->configureTitle('Процент обработки'),

            (new IntegerField('ERRORS_COUNT'))
                ->configureDefaultValue(0)
                ->configureTitle('Количество ошибок шага'),

            (new StringField('STATUS'))
                ->configureRequired(true)
                ->configureDefaultValue(self::STATUS_OK)
                ->configureSize(10)
                ->configureTitle('Статус шага (ok|done|error)'),

            (new StringField('MESSAGE'))
                ->configureSize(255)
                ->configureTitle('Сообщение шага'),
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
     * Старт шага (хита) обработки.
     * @param int $runId ID записи прогона (0 — хит не привязывается)
     * @param int $profileId
     * @param string $type import|export
     * @return array {id, hit_num} id=0 — запись не создана
     */
    public static function logHitStart(int $runId, int $profileId, string $type): array
    {
        $res = ['id' => 0, 'hit_num' => 0];
        if (!self::ensureTable() || $runId <= 0 || $profileId <= 0) {
            Logger::debug('RunHitTable::logHitStart: запись шага пропущена', [
                'run_id' => $runId,
                'profile_id' => $profileId,
                'type' => $type,
                'table_ready' => self::$tableReady,
            ]);
            return $res;
        }
        try {
            // номер шага — следующий за последним шагом этого прогона
            $prev = self::getList([
                'select' => ['HIT_NUM'],
                'filter' => ['=RUN_ID' => $runId],
                'order' => ['HIT_NUM' => 'DESC'],
                'limit' => 1,
            ])->fetch();
            $res['hit_num'] = $prev ? ((int)$prev['HIT_NUM'] + 1) : 1;
            $result = self::add([
                'RUN_ID' => $runId,
                'PROFILE_ID' => $profileId,
                'TYPE' => ($type === 'export') ? 'export' : 'import',
                'HIT_NUM' => $res['hit_num'],
                'DATE_START' => new DateTime(),
            ]);
            if ($result->isSuccess()) {
                $res['id'] = (int)$result->getId();
            }
            Logger::debug('RunHitTable::logHitStart: старт шага', [
                'id' => $res['id'],
                'run_id' => $runId,
                'profile_id' => $profileId,
                'hit_num' => $res['hit_num'],
                'errors' => $result->isSuccess() ? [] : $result->getErrorMessages(),
            ]);
        } catch (\Throwable $e) {
            Logger::warning('RunHitTable: не удалось записать старт шага', ['error' => $e->getMessage()]);
        }
        return $res;
    }

    /**
     * Завершение шага (хита): длительность, обработано за шаг, процент, ошибки.
     * @param int $id ID записи шага
     * @param float $percent
     * @param int $processed обработано строк за шаг
     * @param int $errorsCount
     * @param bool $done шаг завершил весь прогон
     * @param string $message
     */
    public static function logHitEnd(
        int $id,
        float $percent = 0,
        int $processed = 0,
        int $errorsCount = 0,
        bool $done = false,
        string $message = '',
        bool $error = false
    ): void {
        if ($id <= 0) {
            Logger::debug('RunHitTable::logHitEnd: нет записи шага (id=0)', [
                'percent' => $percent,
                'processed' => $processed,
            ]);
            return;
        }
        try {
            $row = self::getRow(['select' => ['DATE_START'], 'filter' => ['=ID' => $id]]);
            $duration = 0;
            if ($row && $row['DATE_START'] instanceof DateTime) {
                $duration = max(0, time() - $row['DATE_START']->getTimestamp());
            }
            self::update($id, [
                'PERCENT' => (float)$percent,
                'PROCESSED' => max(0, $processed),
                'ERRORS_COUNT' => max(0, $errorsCount),
                'DURATION' => $duration,
                'STATUS' => $error ? self::STATUS_ERROR : ($done ? self::STATUS_DONE : self::STATUS_OK),
                'MESSAGE' => mb_substr($message, 0, 255),
            ]);
        } catch (\Throwable $e) {
            Logger::warning('RunHitTable: не удалось записать итог шага', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Очистка истории хитов по опции RUN_LOG_KEEP_DAYS (дни, 0 — не удалять).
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
     * Событие: при удалении записи прогона удаляются и его шаги (хиты).
     */
    public static function onBeforeDelete(\Bitrix\Main\ORM\Event $event): void
    {
        try {
            $id = (int)$event->getParameter('id');
            if ($id > 0 && self::ensureTable()) {
                self::deleteByFilter(['=RUN_ID' => $id]);
            }
        } catch (\Throwable $e) {
        }
    }
}
