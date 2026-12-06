# API экспорта модуля `awz.allxls` — описание для ИИ-агентов

REST-контроллер `Awz\Allxls\Api\Pexport` (`bitrix/modules/awz.allxls/lib/api/pexport.php`)
+ профильные экшены `Awz\Allxls\Api\Profiles` (шаги 1–2 общие).
Все вызовы — `BX.ajax.runAction('awz:allxls.api.<контроллер>.<экшен>', {data: {...}})`.
Префиксы: `Authentication` + `CloseSession`. Ошибки — в `errors[]` с кодами `UPPER_SNAKE`.

Профиль экспорта (`TYPE=export`) проходит те же 4 шага мастера, но шаги 3–4 — экшены
контроллера `Pexport`. Общий цикл для агента:

```
1. profiles.save (TYPE=export)      → id
2. profiles.saveFile                → файл выгрузки + приемник (iblock/orm)
3. pexport.settings (чтение) / pexport.saveSettings (листы, колонки, XML-опции)
4. pexport.saveParams               → параметры запуска
   pexport.export (цикл до done=true) → файл /upload/awz.allxls/export/...
   pexport.finish (или дождаться done)
```

---

## 1. Шаги 1–2 — общие (контроллер `Profiles`)

| Экшен | Назначение |
|-------|-----------|
| `awz:allxls.api.profiles.save` | создание/обновление профиля: `id`, `fields.NAME`, `fields.TYPE='export'`, `fields.ACTIVE`, `fields.SECTION_ID`, `fields.DESC` |
| `awz:allxls.api.profiles.saveFile` | файл выгрузки и приёмник |

Для экспорта в `saveFile`:

| Параметр | Значение |
|----------|----------|
| `file_path` | `/upload/awz.allxls/<путь>.<ext>` — итоговый файл выгрузки; расширение `csv\|xlsx\|json\|xml` (иначе `FILE_EXPORT_INVALID`) |
| `export_filter` | JSON-фильтр выборки элементов (`SETTINGS.EXPORT_FILTER`, передается сервис-источнику; невалидный JSON → `EXPORT_FILTER_INVALID`) |
| `dest_type` | `iblock` \| `orm` (приёмник) |
| `iblock_id` / `orm_file` | источник (для экспорта это сущность, **из которой** выгружаются данные) |

Коды ошибок шага 2 (экспорт): `FILE_EXPORT_INVALID` (не `/upload/awz.allxls/` или расширение не csv/xlsx/json/xml), `EXPORT_FILTER_INVALID`, `NOT_FOUND`, `CRON_RUNNING`, `PROCESS_NOT_DONE`, `EXCEPTION`.

---

## 2. `settings` — шаг 3: чтение настроек выгрузки

**Экшен:** `awz:allxls.api.pexport.settings`

| Параметр | Тип | Описание |
|----------|-----|----------|
| `id` | int | ID профиля |

Ответ: `{id, iblock_id, sheets: EXPORT_SHEETS, groups: группы полей источника, json_template}`.

`groups` — группы полей для селектов колонок: базовые поля элемента, свойства
(формат кода `PROPERTY_<КОД|ID>`, тип в названии `E: Бренд [BRAND]`), цены
(`CATALOG_PRICE_<ID>[_CURRENCY]`), каталожные поля, склады. Специальные группы:
- «Поля связанных элементов»: `PROPERTY_<КОД>.<ПОЛЕ>` (свойство типа E;
  ПОЛЕ: NAME/ID/XML_ID/CODE/SORT/ACTIVE/PREVIEW_PICTURE/DETAIL_PICTURE/DETAIL_PAGE_URL)
- виртуальные поля разделов: `IBLOCK_SECTION`, `IBLOCK_SECTION_PARENT`, `CATEGORY_PATH`
- `DETAIL_PAGE_URL` — ссылка по шаблону URL детальной страницы инфоблока

Расширение списка — событие D7 `onAwzAllxlsGetExportFields` (модуль awz.allxls).

Коды ошибок: `NOT_FOUND`, `EXCEPTION`.

---

## 3. `saveSettings` — шаг 3: сохранение листов и колонок

**Экшен:** `awz:allxls.api.pexport.saveSettings`

| Параметр | Тип | Описание |
|----------|-----|----------|
| `id` | int | ID профиля |
| `sheets` | array | Листы выгрузки (см. ниже) |
| `json_template` | string | Шаблон корня выгрузки (`SETTINGS.EXPORT_JSON_TEMPLATE`), для форматов `json` и `xml`; макросы `#<ИМЯ ЛИСТА>#` |

`json_template` (JSON): `{products: {sheet1: #SHEET1#}}` — на месте макроса JSON-массив строк листа.
`json_template` (XML): `<rss ...><channel>...#SHEET1#...</channel></rss>` — на месте макроса
теги-элементы строк листа (тег элемента = имя листа). Пусто: JSON — массив объектов первого
листа; XML — корень `<items>`.

Структура `sheets[]`:

```js
{
  NAME: 'item',            // имя листа; для XML также тег элемента строки
  COLUMNS: [
    {
      NAME: 'g:id',        // имя колонки (тег; XML-шаблон с ###/ <!...> — см. ниже)
      FIELD: 'ID',         // код поля источника из groups (пусто допустимо
                           // только у колонок-шаблонов XML с ###-слотами)
      ACTIVE: 'Y',         // N — колонка выгружается пустой
      TRIM: 'Y',           // обрезать пробелы
      CASE: '',            // '' | lower | upper | firstupper
      DELIMETER: ', ',     // разделитель множественных значений поля
      PATH_DELIMETER: '|', // разделитель пути разделов (IBLOCK_SECTION*, CATEGORY_PATH)
      SECTION_VALUE: '',   // вывод раздела: '' (название) | id | code | xml_id
      PIC_MODE: 'path',    // файловые поля: path | id | name | external_id
      XML_TAG: '',         // (только xml) имя тега/шаблон, пусто — транслит NAME
      XML_ATTR_FIELD: '',  // (только xml) поле значения атрибута
      XML_VALUE_FIELD: '', // (только xml) поле значения тега
      XML_TEXT_MODE: 'escape', // (только xml) escape | cdata | none
      XML_SLOTS: [],       // слоты шаблонной колонки (см. ниже)
      RULES: []            // правила обработки (см. ниже)
    }
  ]
}
```

Форматы выгрузки: `xlsx` (все листы), `csv` (только первый лист), `json`, `xml`.
`CSV: один лист` — сервер отсекает остальные (`array_slice`). Для json/xml расхождение
`EXPORT_FILE_EXT` vs расширение `FILE_PATH` — несущественно, формат хранится в `SETTINGS.EXPORT_FILE_EXT`.

### 3.1. Колонки-шаблоны XML (тег с атрибутами в имени колонки)

Если `NAME` колонки содержит `###` или `<` — это шаблонная колонка (основной FIELD не обязателен):

- `<g:availability name="###">###</g:availability>` — каждый `###` = слот со своим полем
  (в UI — отдельный селект на каждый `###`, порядок слотов = порядок `###` в шаблоне);
  первый `###` внутри `="..."` — значение атрибута (всегда экранируется),
  второй — значение тега (формат по слоту)
- `g:availability` — просто имя тега (префикс `g:` допустим); с выбранным
  `XML_ATTR_FIELD` автоматически добавляется `name="<значение>"`

Слоты (`XML_SLOTS[i]`): `{FIELD, TRIM, CASE, DELIMETER, PATH_DELIMETER, SECTION_VALUE,
XML_TEXT_MODE, PIC_MODE, RULES}` — у каждого своя обработка. Skip-правило слота
пропускает всю строку, skipcol-правило слота делает значение слота пустым.

### 3.2. Правила колонок/слотов (`RULES`)

```js
{
  TYPE: 'transform',   // transform | skip | skipcol
  AGG: 'AND',          // AND | OR | AND_NOT | OR_NOT
  CONDITIONS: [        // дерево условий (как в импорте)
    {SOURCE: 'ID', OP: 'eq', VALUE: '1', VALUE2: ''}
  ],
  ACTION: 'replace',   // (transform) действия Map::getRuleActions: replace, formula,
                       // json_html, xml_escape, lower, upper, ...
  ACTION_VALUE: '',    // aval (макросы #VALUE#, #COL_*#, #VALUE_PROCESSED#)
  ACTION_VALUE2: ''
}
```

- `skip` — пропустить всю строку выгрузки
- `skipcol` — не выводить колонку в текущей строке (XML — без тега, JSON — без ключа,
  CSV/XLSX — пустое значение); на слоте — только значение слота пустое
- источник условия: любая колонка листа; `SOURCE` пустой — значение самой колонки

### 3.3. Изображения (`PIC_MODE`)

Файловые поля (`PREVIEW_PICTURE`, `DETAIL_PICTURE`, свойства типа F):
`path` (по умолчанию) — `/upload/...`, `id` — ID файла b_file, `name` — имя файла,
`external_id` — внешний код файла. `XML_VALUE_FIELD`/`XML_ATTR_FIELD` и слоты
берут формат из `PIC_MODE` колонки-цели/слота.

Ответ: `{saved: true}`. Коды ошибок: `NOT_FOUND`, `CRON_RUNNING`, `PROCESS_NOT_DONE`, `EXCEPTION`.

---

## 4. `colsettings` — HTML-диалог настроек колонки/слота

**Экшен:** `awz:allxls.api.pexport.colsettings`

| Параметр | Тип | Описание |
|----------|-----|----------|
| `id`, `sheet`, `col` | int | индексы |
| `slot` | int | `-1` (или не передан) — настройки колонки; `0..N-1` — настройки слота шаблонной колонки |
| `columnCfg` | array | текущее состояние колонки/слота с клиента (приоритетно — правки до нажатия «Сохранить» на шаге 3 не теряются) |

Ответ: `{id, sheet, col, name, html}` — HTML контролов (TRIM/CASE, PIC_MODE — для
файловых полей, «Текст тега» — для xml, дерево правил BX.TreeConditions).
Агентам вызывать не обязательно: все опции сохраняются напрямую через `saveSettings`.

---

## 5. `saveParams` — параметры запуска экспорта

**Экшен:** `awz:allxls.api.pexport.saveParams`

| Параметр | Тип | По умолч. | Описание |
|----------|-----|-----------|----------|
| `id` | int | 0 | ID профиля |
| `hitTimeLimit` | int | 20 | лимит времени одного хита `export`, сек (`SETTINGS.EXPORT_HIT_TIME_LIMIT`) |
| `maxExecutionTime` | int | 0 | макс. время скрипта, сек |
| `logErrors` | `Y\|N` | `N` | писать ошибки в журнал (`EXPORT_LOG_ERRORS`) |
| `requestDelay` | int | 0 | пауза между хитами, сек (`EXPORT_REQUEST_DELAY`) |
| `stepByStep` | `Y\|N` | `N` | режим «по одному элементу»: один элемент за запрос + `debug` в ответе (`EXPORT_STEP_BY_STEP`) |
| `rotation` | `Y\|N` | `N` | ротация выгрузок (резервные копии файла) |
| `rotationMonthly/Weekly/Daily/Hourly` | int | 1/4/3/12 | глубина ротации (месяцев/недель/дней/часов) |

Ответ: `{saved: true}`. Ошибки: `NOT_FOUND`, `CRON_RUNNING`, `PROCESS_NOT_DONE`, `EXCEPTION`.

---

## 6. `export` — пошаговый запуск (шаг 4)

**Экшен:** `awz:allxls.api.pexport.export`

| Параметр | Тип | По умолч. | Описание |
|----------|-----|-----------|----------|
| `id` | int | 0 | ID профиля |
| `hitTimeLimit` | int | 20 | лимит времени хита, сек (min 1) |
| `maxExecutionTime` | int | 0 | макс. время скрипта |
| `reset` | `Y\|N` | `N` | `Y` — новый запуск: сброс состояния и файла (tmp-файл и статистика обнуляются) |
| `logErrors` | `Y\|N` | `N` | писать ошибки в журнал |
| `fromCron` | `Y\|N` | `N` | признак cron-запуска (не для агентов UI) |
| `requestDelay` | int | 0 | пауза между хитами, сек |
| `stepByStep` | `Y\|N` | `N` | один элемент за запрос + подробный `debug` |

Агент вызывает экшен в цикле, пока `done !== true`. Состояние хранится в
`SETTINGS.PROCESS_EXPORT` (устойчиво к обрывам; продолжение без `reset` — с последней
выгруженной записи). Файл пишется потоково в tmp `/upload/tmp/awz.allxls/export/`
и копируется в `/upload/awz.allxls/export/profile_<id>.<ext>` при завершении.

Ответ:

```js
{
  processed: 15,      // выгружено всего
  total: 123,         // всего по фильтру
  done: false,        // true — выгрузка завершена
  percent: 12,
  errors: [],         // список ошибок хита
  stats: {},          // «Выгружено строк», «Пропущено строк», «Прогресс, %», «Текущий лист»...
  file_url: '/upload/awz.allxls/export/profile_5.xml',  // итоговый URL (актуален при done)
  step_by_step: 'N',
  debug: {...},       // только stepByStep=Y: элемент, колонки, сырые значения,
                      // макросы, сработавшие правила, skip/skip_reason
  item: {id: 456, skip: false}
}
```

Ошибки: `NOT_FOUND`, `CRON_RUNNING` (живая cron-блокировка), `EXCEPTION`
(ошибки источника/IO — ответ `null` + `errors[]`). Успех сохраняет `PROCESS_EXPORT.DONE='Y'`.

Режим по одному элементу (`stepByStep=Y`): за запрос выгружается один элемент,
в `debug` — сырые значения полей, значения макросов, сработавшие правила по колонкам
и причина пропуска (skip_reason).

---

## 7. `finish` — принудительное завершение

**Экшен:** `awz:allxls.api.pexport.finish`

| Параметр | Тип | Описание |
|----------|-----|----------|
| `id` | int | ID профиля |

Ставит `PROCESS_EXPORT.DONE='Y'` (текущее состояние файла остается на диске,
tmp не удаляется, файл копируется по финальному пути). Ответ:
`{finished: true, file_url}`. Событие D7 `onAwzAllxlsExportFinish` (до записи
состояния — обработчик может заменить SETTINGS). Ошибки: `NOT_FOUND`, `EXCEPTION`.

---

## 8. Замечания для агентов

- Все экшены `Pexport` доступны и через веб-хук `awz.bxorm` под кодом `awzaiexport`:
  `awzaiexport.{settings,savesettings,colsettings,saveparams,export,finish}`
  (генерируются `GenHook`, `lib/helper/genhook.php`; точка входа и передача параметров —
  раздел 12 `README_API_PROFILES.md`, типовой цикл — раздел 11.2 там же).
- Гварды `CRON_RUNNING`/`PROCESS_NOT_DONE` действуют на все экшены записи: если
  профиль выполняется (cron или фоновая цепочка UI), правки отклоняются. Завершение —
  `pexport.finish` или естественный `done`.
- Не передавайте `fromCron=Y` из UI-контекста.
- Пустые листы (без активных колонок с FIELD) пропускаются; колонки без FIELD
  сохраняются только если это XML-шаблоны с `###`.
- Проверка прав: все операции через ORM/контроллеры проверяют права
  `export{view,add,edit,load}` (`Awz\Allxls\Access\AccessController`).
- Детали движка/форматов — `SPEC_EXPORT.md`; импорт — `README_API_PROFILES.md`/`SPEC_IMPORT.md`.
