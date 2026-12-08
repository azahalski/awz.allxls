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

    /**
     * Маркер сжатого значения: 'AWZGZ1:' + base64(gzcompress(serialize, 9)).
     * Значения без маркера (старые записи) читаются как есть — совместимость
     * с существующими записями журнала сохранена.
     */
    public const GZ_PREFIX = 'AWZGZ1:';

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
                ->configureTitle('Старые значения элемента (serialize)')
                ->addSaveDataModifier([self::class, 'compressField'])
                ->addFetchDataModifier([self::class, 'decompressField']),

            (new TextField('NEW_VALUES'))
                ->configureTitle('Новые значения элемента (serialize)')
                ->addSaveDataModifier([self::class, 'compressField'])
                ->addFetchDataModifier([self::class, 'decompressField']),

            (new TextField('FILES'))
                ->configureTitle('Бэкап файлов: поле => относительный путь (serialize)')
                ->addSaveDataModifier([self::class, 'compressField'])
                ->addFetchDataModifier([self::class, 'decompressField']),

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
        if (self::$tableReady) {
            self::ensureRunIdColumn();
        }
        return self::$tableReady;
    }

    /**
     * Модификатор сохранения: gzip-сжатие на максимум (gzcompress, уровень 9)
     * с маркером совместимости. Строка уже с маркером (повторное сохранение)
     * не пережимается; пустые значения не трогаются.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function compressField($value)
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (str_starts_with($value, self::GZ_PREFIX)) {
            return $value;
        }
        $compressed = @gzcompress($value, 9);
        if ($compressed === false) {
            return $value;
        }
        $encoded = base64_encode($compressed);
        if ($encoded === false) {
            return $value;
        }
        // маркер + base64: байты безопасны для utf8-колонок
        return self::GZ_PREFIX . $encoded;
    }

    /**
     * Модификатор чтения: значения с маркером распаковываются (gzuncompress),
     * старые записи без маркера возвращаются как есть.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function decompressField($value)
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }
        if (!str_starts_with($value, self::GZ_PREFIX)) {
            return $value;
        }
        $raw = base64_decode(substr($value, strlen(self::GZ_PREFIX)), true);
        if ($raw === false) {
            return '';
        }
        $uncompressed = @gzuncompress($raw);
        return $uncompressed === false ? '' : $uncompressed;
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
