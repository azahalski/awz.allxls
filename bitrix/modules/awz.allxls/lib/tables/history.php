<?php
namespace Awz\Allxls\Tables;

use Bitrix\Main\ORM\Data\DataManager;
use Bitrix\Main\ORM\Fields\IntegerField;
use Bitrix\Main\ORM\Fields\StringField;
use Bitrix\Main\ORM\Fields\TextField;
use Bitrix\Main\ORM\Fields\DatetimeField;
use Bitrix\Main\Type\DateTime;

/**
 * ORM журнал изменений элементов импорта.
 * Хранит записи о фактических изменениях: создание, обновление,
 * удаление элементов (в т.ч. по правилу TYPE=delete).
 * Пропущенные и неизмененные элементы не записываются.
 *
 * Значения OLD_VALUES/NEW_VALUES/PROFILE_SETTINGS/ENTITY_SETTINGS/FILES — serialize().
 * Используется сервисом \Awz\Allxls\Services\History для механизма отката.
 */
class HistoryTable extends DataManager
{
    /** @var bool|null готовность таблицы (ленивая миграция) */
    private static ?bool $tableReady = null;

    /** действия над элементом */
    public const ACTION_ADD = 'add';
    public const ACTION_UPDATE = 'update';
    public const ACTION_DELETE = 'delete';
    /** импорт создал раздел инфоблока (откат — удаление раздела) */
    public const ACTION_SECTION_ADD = 'section';
    /** импорт создал свойство инфоблока (откат — удаление свойства) */
    public const ACTION_PROPERTY_ADD = 'prop';

    public static function getTableName(): string
    {
        return 'b_awz_allxls_history';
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
                ->configureTitle('ID профиля импорта'),

            (new StringField('ENTITY_ID'))
                ->configureRequired(true)
                ->configureDefaultValue('')
                ->configureSize(50)
                ->configureTitle('Идентификатор сущности (ID инфоблока)'),

            (new StringField('ELEMENT_ID'))
                ->configureRequired(true)
                ->configureDefaultValue('')
                ->configureSize(50)
                ->configureTitle('Идентификатор элемента'),

            (new StringField('ACTION'))
                ->configureRequired(true)
                ->configureDefaultValue(self::ACTION_UPDATE)
                ->configureSize(10)
                ->configureTitle('Действие (add|update|delete)'),

            (new TextField('OLD_VALUES'))
                ->configureTitle('Старые значения элемента (serialize)'),

            (new TextField('NEW_VALUES'))
                ->configureTitle('Новые значения элемента (serialize)'),

            (new TextField('FILES'))
                ->configureTitle('Бэкап файлов: поле => относительный путь (serialize)'),

            (new StringField('RUN_ID'))
                ->configureRequired(true)
                ->configureDefaultValue('')
                ->configureSize(32)
                ->configureTitle('Маркер запуска импорта (PROCESS.RUN_STARTED)'),

            (new DatetimeField('DATE_CREATE'))
                ->configureRequired(true)
                ->configureDefaultValue(function () {
                    return new DateTime();
                })
                ->configureTitle('Время записи'),
        ];
    }

    /**
     * Ленивое создание таблицы (для установок, где install.sql
     * не выполнялся после добавления журнала).
     */
    public static function ensureTable(): bool
    {
        if (self::$tableReady !== null) {
            return self::$tableReady;
        }
        self::$tableReady = false;
        $connection = \Bitrix\Main\Application::getConnection();
        $type = $connection->getType();
        $sqlFile = null;
        if ($type === 'pgsql') {
            $sqlFile = __DIR__ . '/../../install/db/pgsql/history.sql';
        } elseif ($type === 'mysql') {
            $sqlFile = __DIR__ . '/../../install/db/mysql/history.sql';
        }
        if (!$sqlFile || !file_exists($sqlFile)) {
            return false;
        }
        try {
            $sql = file_get_contents($sqlFile);
            // pgsql-файл содержит несколько операторов (индексы отдельными
            // запросами); mysql-файл — один CREATE TABLE
            foreach (preg_split('~;\s*\n~', $sql) as $stmt) {
                $stmt = trim($stmt);
                if ($stmt !== '') {
                    $connection->queryExecute($stmt);
                }
            }
            self::$tableReady = true;
        } catch (\Throwable $e) {
            try {
                // таблица могла быть создана параллельным процессом
                $connection->queryScalar("SELECT COUNT(*) FROM " . static::getTableName());
                self::$tableReady = true;
            } catch (\Throwable $e2) {
                self::$tableReady = false;
            }
        }
        if (self::$tableReady) {
            self::ensureRunIdColumn();
        }
        return self::$tableReady;
    }

    /**
     * Ленивая миграция: колонка RUN_ID (маркер запуска) для таблиц,
     * созданных до её появления.
     */
    private static function ensureRunIdColumn(): void
    {
        try {
            $connection = \Bitrix\Main\Application::getConnection();
            $table = static::getTableName();
            $fields = $connection->getTableFields($table);
            if (isset($fields['RUN_ID'])) {
                return;
            }
            if ($connection->getType() === 'pgsql') {
                $connection->queryExecute("ALTER TABLE " . $table . " ADD COLUMN RUN_ID varchar(32) DEFAULT ''");
            } else {
                $connection->queryExecute("ALTER TABLE " . $table . " ADD COLUMN RUN_ID varchar(32) NOT NULL DEFAULT ''");
            }
            try {
                $connection->queryExecute("CREATE INDEX IX_AWZ_ALLXLS_HISTORY_RUN ON " . $table . " (PROFILE_ID, RUN_ID)");
            } catch (\Throwable $e2) {
            }
        } catch (\Throwable $e) {
        }
    }
}
