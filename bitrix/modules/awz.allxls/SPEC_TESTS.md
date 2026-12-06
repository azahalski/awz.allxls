# SPEC — тесты (`awz.allxls`)

Автотесты модуля: **Selenium (браузер) + Python**. Полный каркас модуля — в `AGENTS.md`.

## ВАЖНО (инструкция агенту)
- **Тесты запускаются ТОЛЬКО если явно передано в промпте** («запусти тесты», «прогони selenium» и т.п.). Без явного запроса тесты не запускать — ни pytest, ни selenium-сессии.
- При изменении модуля НЕ по тестам — обновлять эту спеку, если поведение изменилось.

## Стек
- Python 3.10+; `pytest` + `pytest-xdist` (параллель), `selenium` (WebDriver), `webdriver-manager` (или системный chromedriver).
- Точка входа админки — `/bitrix/admin/awz_allxls_profiles_edit.php?ID=<id>&lang=ru` (мастер ProfilesEdit, 4 шага) и `/bitrix/admin/awz_allxls_profiles_list.php`.
- Авторизация: логин администратора через `/bitrix/admin/` (среда — локальный стенд D:\project\yandex.zahalski.dev, URL задаётся env `AWZ_BASE_URL`).

## Структура
```
D:\project\yandex.zahalski.dev\tests\
├── conftest.py        — фикстуры: driver (Chrome headless), base_url, login, cleanup профилей
├── config.py          — чтение env: AWZ_BASE_URL, AWZ_LOGIN, AWZ_PASSWORD, AWZ_IBLOCK_ID
├── pages/             — Page Object'ы: profiles_list.py, profiles_edit.py (шаги 1–4), history_list.py
├── test_import.py     — сценарии импорта (XLSX/CSV/XML/YML/JSON)
├── test_export.py     — сценарии экспорта (xlsx/csv/json, колонки разделов)
├── test_rules.py      — диалог Map, правила сопоставления (MapRules)
├── test_cron.py       — cron-запуск, блокировки, heartbeat
└── fixtures/          — тестовые файлы источников (xlsx/csv/xml/yml/json)
```

## Фикстуры (conftest.py)
- `driver` — Chrome headless (`--headless=new`, `--window-size=1920,1080`), явные ожидания `WebDriverWait` (timeout 30s), никаких `time.sleep`.
- `login` — автологин в админку, сессия на модуль.
- `profile_factory` — создание профиля через UI мастера (или REST `awz:allxls.api.profiles.saveAction` через `BX.ajax.runAction` в `driver.execute_script` — быстрее для setup), teardown — удаление профиля.
- Тестовые файлы генерируются в `fixtures/` фикстурой (openpyxl для XLSX, csv, строковые шаблоны для XML/YML/JSON) — не хранить бинарники в git.

## Сценарии (минимальный набор)
- **Импорт**: мастер шаги 1–4 → загрузка XLSX/CSV → шаг 3 сопоставление → шаг 4 запуск → «Выгружено строк» = ожидаемое; проверка созданных элементов инфоблока (`CIBlockElement::GetList` через admin-пейдж или API).
- **Дедуп**: повторный импорт того же файла — строк 0; внешнее изменение элемента → хеши сброшены → повторный импорт обрабатывает строку.
- **Правила**: правило replace/unique_code/delete в диалоге Map — результирующее значение поля.
- **Экспорт**: запуск экспорта → скачивание файла (CSV/XLSX) → проверка количества строк и виртуальных колонок `IBLOCK_SECTION`/`CATEGORY_PATH`.
- **Откат**: импорт → откат последнего запуска через карточку «Откат изменений» → элементы удалены/восстановлены.
- **Права**: пользователь без `importedit` — шаг 4 недоступен.

## Запуск
```bash
# только по явному запросу!
cd D:\project\yandex.zahalski.dev
pip install -r tests/requirements.txt
pytest tests\ -v                     # все
pytest tests\test_import.py -v       # импорт
pytest tests\ -k export -v           # по ключевому слову
```

## Конвенции
- Page Object'ы обязательны; селекторы — по `id` (`awz_allxls_*`) или стабильным классам, не по XPath-позициям.
- Идентификаторы тестов: комментарии `# TC-<номер>` и docstring с описанием сценария.
- Каждый тест должен оставлять чистое состояние: удалять созданные профили/элементы (фикстура teardown).
- Прогон-артефакты (скриншоты при падении) — в `tests/artifacts/` (в git не добавлять).
