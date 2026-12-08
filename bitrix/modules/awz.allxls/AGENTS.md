# SPEC — модуль `awz.allxls` (v1.1.5)

Спецификация модуля «Пошаговый импорт/экспорт XLSX/CSV» для Bitrix. Подключается в каждую сессию работы по модулю — держи актуальным при изменениях.

## Как читать эту документацию (инструкция агенту)
- **`AGENTS.md`** (этот файл) — общий каркас: назначение, зависимости, структура, БД, права, инсталлер, конвенции кода, логгер, техдолг. Обязателен к прочтению в каждой сессии.
- **`SPEC_IMPORT.md`** — импорт: контроллер `Pimport`, дедуп-хеши, сервисы приёмника (`Services\iblock`/`hlblock`), движок `MapRules`, диалоги `Map`, ридеры (`FastXlsReader`/`FastXmlReader`/`FastJsonReader`), журнал изменений и откат (`History`), обработчики `Handlers`. Читай перед любой работой по импорту.
 - **`SPEC_EXPORT.md`** — экспорт: контроллер `Pexport`, сервисы (`ExportBase`/`iblockexport`), виртуальные колонки разделов, правила колонок, UI шага 4 экспорта. Читай перед любой работой по экспорту. REST-описание экшенов экспорта для ИИ-агентов — **`README_API_EXPORT.md`**.
- **`SPEC_CRON.md`** — cron-запуск: агент/CLI, режимы прогона, блокировки, heartbeat, падения cron, живой прогресс в UI, админка расписания. Читай перед работой по cron.
- **`SPEC_UI.md`** — UI мастера ProfilesEdit: шаг 3 (создание свойств/UF-полей), watchdog, select2, Promise-цепочки. Читай перед работой по UI мастера.
- **`SPEC_TESTS.md`** — автотесты (Selenium + Python): стек, структура `D:\project\yandex.zahalski.dev\tests\`, фикстуры, сценарии, запуск. **Тесты запускать ТОЛЬКО если явно передано в промпте** — без явного запроса тесты не запускать.

Правило: правки импортной логики → `SPEC_IMPORT.md`; экспортной → `SPEC_EXPORT.md`; cron → `SPEC_CRON.md`; UI мастера → `SPEC_UI.md`; тестов → `SPEC_TESTS.md` (файлы тестов — в `D:\project\yandex.zahalski.dev\tests\`); каркас → `AGENTS.md`. Общие механизмы (структура, БД, права, лэнг, конвенции) — только здесь, без дублей в spec-файлах.

## Назначение
Импорт и экспорт данных (XLSX/CSV/XML/YML/JSON; экспорт — XLSX/CSV/JSON/XML) в сущности Bitrix (сейчас — инфоблоки и HL-блоки) через пошаговый мастер в админке с профилями, разделами профилей, правилами сопоставления колонок и собственной системой прав.

## Зависимости
- `iblock` (обязательно), `highloadblock` (DEST_TYPE=hlblock), `main`, `awz.admin` (обвязка админ-страниц `Awz\Admin\IList/IForm`)
- `phpoffice/phpspreadsheet` — в `vendor/` модуля (autoload в `include.php`, только если класса ещё нет)
- JS-ext `awz_allxls` (jQuery3 + ajax), регистрация в `include.php`; `version` параметр поднимать при изменении JS

## Структура
```
awz.allxls/
├── include.php          — composer autoload + CJSCore::RegisterExt('awz_allxls', ...)
├── options.php          — настройки модуля; права в SidePanel через lib/access/include/moduleright.php
├── .settings.php        — D7 services, контроллеры (\Awz\Allxls\Api), ui.entity-selector (awzallxls-user/group)
├── admin/               — тонкие точки входа: menu.php, profiles_list/edit.php, sections_list/edit.php
├── install/             — CModule-инсталлер (index.php, миграции checkOldInstallTables), db/{mysql,pgsql}/, admin/awz_allxls_*.php, components/allxls.config.permissions
├── cron/                — run.php (CLI-точка входа)

├── lib/
│   ├── api/             — REST-контроллеры (Bitrix\Main\Engine\Controller): profiles, pimport, pexport, map
│   ├── cron/            — runner.php, schedule.php, agents.php (детали — SPEC_CRON.md)
│   ├── maprules.php     — статический движок правил сопоставления
│   ├── logger.php       — PSR-логгер (Bitrix\Main\Diag\Logger + fallback CEventLog)
│   ├── handlers.php     — обработчики событий iblock/catalog (сброс хешей элемента)
│   ├── services/        — интерфейсы Base/ExportBase/HistoryBase + реализации iblock/hlblock/*export/*history
│   ├── helper/          — FastXlsReader, FastXmlReader, FastJsonReader, ProfilesHelper, Iblock
│   ├── tables/          — ORM Profiles/Sections/ProfilesHashes/History + AdminPages\* (админ-страницы, не ORM)
│   └── access/          — система прав на Bitrix\Main\Access
└── lang/ru/             — языковые файлы (зеркало структуры lib/)
```

## БД
- `b_awz_allxls_sections` (ID, NAME, CODE, SORT, DATE_UPDATE, UPDATED_BY)
- `b_awz_allxls_profiles` (ID, NAME, DESC, ACTIVE, TYPE=`import|export`, SECTION_ID, SETTINGS longtext, SETTINGS_HASH, RUN_COUNT, DATE_LAST_RUN/END/NEXT_RUN; cron-колонки — SPEC_CRON.md)
- `b_awz_allxls_profiles_hashes` (PROFILE_ID, SETTINGS_HASH, ROW_HASH, ELEMENT_ID varchar(50), ENTITY_ID varchar(50)) — дедуп строк импорта; индекс (ENTITY_ID, ELEMENT_ID)
- `b_awz_allxls_history` (PROFILE_ID, ENTITY_ID, ELEMENT_ID, ACTION, OLD_VALUES/NEW_VALUES/FILES, RUN_ID, DATE_CREATE) — журнал изменений; детали — SPEC_IMPORT.md
- НОВЫЕ ТАБЛИЦЫ создавать ТОЛЬКО через `install/db/{mysql,pgsql}/install.sql` (+ зеркальный DROP в `uninstall.sql`). Отдельных lazy-SQL-файлов нет: `ensureTable()` таблиц runs/runs_hits/history только ПРОВЕРЯЕТ существование таблицы (SELECT COUNT) — создание выполняет инсталлятор. Ранее lazy-файлы вызывали тихий отказ записи: `ensureTable()` возвращал false при отсутствии файла, даже если таблица создана (фикс 2026-12-06: прогоны/хиты/журнал не писались)
- `b_awz_allxls_runs` (PROFILE_ID, TYPE, STATUS run|pause|step|interrupt|done|error|skip, PERCENT, PROCESSED, TOTAL, ERRORS_COUNT, MESSAGE, STATS serialize, SOURCE agent|cron|explicit|manual, DATE_START/END, DURATION) — история запусков профилей; cron/агент — Runner (logStart на захвате замка, logFinish после снятия, `Runner::currentRunLogId` → `Pimport/Pexport::setRunLogId`), ручной запуск — Pimport::importAction / Pexport::exportAction (прогресс на каждом хите), пауза — кнопка «Остановить» → `pimport.runpause`/`pexport.runpause` (STATUS pause), «Завершить» → finalizeActive (done), незакрытые прогоны — interrupt при новом запуске; админ-страница «История запусков» (`Tables\AdminPages\RunList`, thin `admin/runs_list.php`); очистка агентом `RunLogTable::cleanAgent()` по опции `RUN_LOG_KEEP_DAYS` (дни, 0 — не удалять); доступность таблицы — `RunLogTable::ensureTable()`
- `b_awz_allxls_runs_hits` (RUN_ID, PROFILE_ID, TYPE, HIT_NUM, DATE_START, DURATION, PROCESSED за шаг, PERCENT, ERRORS_COUNT, STATUS ok|done|error, MESSAGE) — история хитов (шагов) обработки: запись на каждый вызов `importAction`/`exportAction` (`RunHitTable::logHitStart/logHitEnd`, привязка к прогону по RUN_ID, ручные и cron-прогоны; упавший шаг — `logHitEnd(..., error: true)` со STATUS=error и текстом ошибки, иначе в журнале остается «нулевка» ok); админ-страница «Хиты прогонов» (`Tables\AdminPages\RunHitList`, thin `admin/runs_hits_list.php`, меню «История» → «Хиты прогонов»); очистка — тем же агентом; удаление прогона каскадно удаляет его хиты (`RunLogTable::onBeforeDelete`); доступность таблицы — `ensureTable()`
- `awz_allxls_role`, `awz_allxls_role_relation`, `awz_allxls_permission` — таблицы прав Bitrix\Access (без b_ префикса)
- Сериализация `SETTINGS`: base64(gzcompress(Json, 9)); совместим с «сырым» json/base64 (`Tables\ProfilesTable`); поле `DEST_TYPE` ('iblock'|'hlblock') определяет сервис приёмника из ServiceLocator

## Ключевые классы (карта; детали — в spec-файлах)
- `Tables\ProfilesTable` — события onBeforeAdd/Update/Delete проверяют права через `AccessController::can`; `prepareUpdateFields` автозаполняет DATE_UPDATE/UPDATED_BY и пересчитывает `SETTINGS_HASH` (md5 JSON с рекурсивной сортировкой; летучие ключи `PROCESS*`, `HIT_TIME_LIMIT`, `MAX_EXECUTION_TIME`, `LOG_ERRORS`, `HASH_TYPE`, `HASH_MEM_CACHE`, `HASH_USED_COLUMNS`, `STEP_BY_STEP`, `CRON_MODE`, `HISTORY_*` исключаются); смена хеша → `ProfilesHashesTable::clearProfileHashes()`
- `Tables\SectionsTable` — запрет удаления раздела с профилями. `Tables\ProfilesHashesTable` — дедуп-хеши (детали — SPEC_IMPORT.md). `Tables\AdminPages\{ProfilesList, ProfilesEdit, SectionsList, SectionsEdit, HistoryList, RunList}` — админ-страницы поверх `Awz\Admin\IList/IForm`; мастер ProfilesEdit = 4 шага (шаблоны `tables/adminpages/templates/profilesedit/step*.php` + `script*.php`)
- REST-контроллеры `Awz\Allxls\Api` (маршруты `awz:allxls.api.<controller>.<action>`, BX.ajax.runAction, prefilters `Authentication` + `CloseSession`): `Profiles` (мастер шагов 1–3, `copy` — копирование профиля из списка: права как на создание, имя + « (копия)», ACTIVE=N, служебные/летучие ключи состояния (PROCESS*/CRON_*/HISTORY_*/FINISH-состояние/EXPORT_ROTATION_SECRET) и счетчики/даты прогонов не переносятся), `Pimport` (→ SPEC_IMPORT.md), `Pexport` (→ SPEC_EXPORT.md), `Map` (диалоги правил, → SPEC_IMPORT.md)
- Движок правил `Awz\Allxls\MapRules` (lib/maprules.php) — общий для импорта и экспорта; полный формат MAP_SETTINGS и макросы — SPEC_IMPORT.md
- Сервисы `Awz\Allxls\Services`: импортные `iblock`/`hlblock` и экспортные `ExportBase`/`iblockexport`/`hlblockexport` (→ соответствующие spec-файлы); журнал/откат `History` + `HistoryBase`/`Historyiblock`/`Historyhlblock` (→ SPEC_IMPORT.md)
- Хелперы `Awz\Allxls\Helper`: `FastXlsReader`/`FastXmlReader`/`FastJsonReader` (потоковые ридеры, → SPEC_IMPORT.md), `ProfilesHelper` (transliterate, toUtf8, getFieldGroups — поля элемента+свойства+цены, событие `onAwzAllxlsGetProfileFields`), `Iblock` (generateUniqueCode, codeExists)
- `Logger` (lib/logger.php) — PSR-логгер на `Bitrix\Main\Diag\Logger`: статические `info/warning/error/debug`, requestId на процесс, PSR-инстанс один раз; fallback `\CEventLog` (AUDIT_TYPE `AWZ_ALLXLS_*`) только при опции `ENABLE_JOURNAL_LOG` (по умолчанию выключено; debug в журнал не пишется). Конфиг PSR-логгера — `bitrix/.settings.php` секция `loggers` (`awz.allxls` → FileLogger → `/upload/awz.allxls/logs/allxls.log`)
- `Handlers` (lib/handlers.php) — события iblock (`OnAfterIBlockElementUpdate`, `OnBeforeIBlockElementDelete`) и catalog (`OnProductUpdate`, `OnBeforeProductDelete`, `OnPriceAdd/Update/Delete`, D7 PriceTable/ProductTable) сбрасывают хеши элемента (`clearElementHashes`/`clearCatalogElementHashes`); обновления, выполненные самим импортом, хеши не трогают (`Handlers::withImportFlag`, `disableForEntity`/`enableForEntity`)

## Система прав (`Awz\Allxls\Access`)
Паттерн `Bitrix\Main\Access`. Вход: `AccessController::can($userId='', $action, $itemId=null, $params=null)` (`''` → текущий пользователь). Хелперы `isViewRight/isEditRight/isViewSettings/isEditSettings`.
- Слои: `Permission\*` (база) + `Custom\*` (оверрайды кодогенератора, помечены `/*awz.gen ... nodelete*/` — не редактировать блоки)
- Права: модульные `settview/settedit/rightview/rightedit`; разделы `section{add,edit,delete,view}`; экспорт `export{view,add,edit,delete,load}`; импорт `import{view,add,edit,delete,load}`; история `historyview/historydelete` (PERMISSION `HIST_VIEW=40`/`HIST_DELETE=44`); есть зарезервированные `*my`-варианты
- `RuleFactory` — action `import_edit` → `Custom\Rules\Importedit`, фолбэк `Permission\Rules\*`; `UserModel` — роли по `RoleRelationTable`, синхронизация через события `main::OnAfterUserAdd/Update`
- UI: компонент `allxls.config.permissions`, селекторы `EntitySelectors\{User, Group}`, include `lib/access/include/moduleright.php`

## Инсталлер (`install/index.php`, class `awz_allxls`)
`DoInstall`: InstallFiles (компонент прав) → InstallDB (RunSQLBatch) → миграции `checkOldInstallTables` (колонки `DESC`/`SETTINGS_HASH`/`TYPE`, hashes-таблица, `ELEMENT_ID`/`ENTITY_ID`) → InstallEvents (main: user-обработчики; iblock + catalog: `Handlers` — сброс хешей при внешнем изменении) → RegisterModule. Агентов и почтовых событий нет (cron-агенты — SPEC_CRON.md). `DoUninstall` — двухшаговый (unstep.php), опции/таблицы можно сохранить.

## Конвенции кода
- Кодировки (КРИТИЧНО): сайт всегда в UTF-8 (`utf_mode=true`), внутренние данные модуля (БД, SETTINGS, ответы API, значения из файлов) — только UTF-8. Запрещено перекодировать уже валидный UTF-8 из/в cp1251: двойная конвертация дает mojibake («РЎС‚РёР»СЊ») и накапливается от прохода к проходу. Любая конвертация cp1251→UTF-8 выполняется ТОЛЬКО после проверки невалидности UTF-8 (`mb_check_encoding($v,'UTF-8')` / `preg_match('//u', $v)`) — использовать `ProfilesHelper::toUtf8Safe()`. Данные из XLSX (PhpSpreadsheet) и XML приходят в UTF-8 — их не перекодировать. Не перекодировать содержимое файла-источника «на месте» и не перезаписывать его конвертированной версией. Файлы модуля править только инструментами, сохраняющими байты UTF-8 как есть (Edit/Write-инструменты агента); PowerShell `Get-Content`/`Set-Content` перекодирует UTF-8 в cp1251 и необратимо портит файл (приводило к битым байтам в `lib/api/map.php` — «Malformed UTF-8» в JSON-ответах и mojibake в диалоге настроек поля).
- Namespace: `Awz\Allxls\` + `\Api`, `\Tables`, `\Helper`, `\Services`, `\Access\{...}`. PSR-4 через автозагрузку Bitrix (lib/)
- Ядро: D7 (ORM, Engine\Controller, ServiceLocator, EventManager) для бизнес-логики; старое ядро (`\CIBlockElement`, админ-стиль) — для инфоблоков и админки. CSV читается только `fgetcsv` (не `\CCSVData` — ломается байтовый курсор на многострочных полях в кавычках)
- Lang: `Loc::loadMessages(__FILE__)`, файлы `lang/ru/<зеркало пути>`, ключи `AWZ_ALLXLS_<ПУТЬ>_<СМЫСЛ>`; в UI правил допустимы русские строки напрямую
- REST: ajax только через `BX.ajax.runAction`; ошибки — `$this->addError(new Error(...), 'UPPER_SNAKE_CODE')`. Все контроллеры API подключают трейт `Utf8ErrorTrait` (lib/api/utf8errortrait.php): сообщения ошибок/исключений (`addError`/`runProcessingException`) и данные всех ответов (`processAfterAction`) санитизируются до валидного UTF-8 (`ProfilesHelper::toUtf8Safe`/`sanitizeUtf8Deep`) — иначе не-UTF-8 байты из исходных файлов в тексте ошибок ломали `Json::encode` ответа ("Malformed UTF-8 characters")
- Состояние импорта/экспорта — только в `SETTINGS.PROCESS` / `SETTINGS.PROCESS_EXPORT` (устойчиво к обрывам хита); служебные ключи не влияют на SETTINGS_HASH
- Дедуп импорта: хеши строк сохраняются только после успешной обработки; ITEM-хеш нестабилен при правилах, меняющих результат (unique_code) — строковый хеш проверяется всегда
- Фоновая вкладка браузера: цепочка хитов держится на watchdog в Web Worker (не троттлится), перезапуск только если ответов нет >15 сек (`lastActivity`) — исключены параллельные цепочки
- Тонкие admin-файлы (replace generator) — реальная логика в `Tables\AdminPages\*`
- Генерируемые блоки `/*awz.gen ... nodelete*/` в `lib/access/custom/*` — правки только вне блоков

## Известные особенности / техдолг
- `install/db/mysql/install.sql`: дублирующая колонка `DESC` в CREATE TABLE (строки 43, 46)
- `ProfilesTable::onBeforeUpdate/onBeforeDelete` для импорта по ошибке проверяет `ACTION_EXPORT_EDIT`/`ACTION_EXPORT_DELETE` (profiles.php:155, 180)
- Сохранение опций в options.php закомментировано
- `ProfilesHashesTable` кеширует SETTINGS_HASH профилей на процесс (сброс только через `clearProfileHashes`); `Services\iblock` кеширует свойства/enum/связи на процесс — при параллельном импорте кеши независимы (корректно)
