<?php
/**
 * Обновление 1.1.3: гарантирует наличие всех таблиц и индексов модуля
 * (из install/db/<тип>/install.sql) на установках, где инсталлятор
 * отработал до появления таблиц прогонов/хитов или запускался частично.
 *
 * @var CUpdater $updater
 */
$moduleId = 'awz.allxls';

if (\Bitrix\Main\ModuleManager::isModuleInstalled($moduleId)) {
    // копирование служебных файлов обновления, если есть в пакете
    if (is_dir(__DIR__ . '/install/js')) {
        $updater->CopyFiles("install/js", "bitrix/js/" . $moduleId);
    }
    if (is_dir(__DIR__ . '/install/css')) {
        $updater->CopyFiles("install/css", "bitrix/css/" . $moduleId);
    }
    if (is_dir(__DIR__ . '/install/admin')) {
        $updater->CopyFiles("install/admin", "bitrix/admin");
    }

    $connection = \Bitrix\Main\Application::getConnection();
    $dbType = $connection->getType(); // mysql | pgsql

    $tables = [
        'awz_allxls_role',
        'awz_allxls_role_relation',
        'awz_allxls_permission',
        'b_awz_allxls_sections',
        'b_awz_allxls_profiles',
        'b_awz_allxls_profiles_hashes',
        'b_awz_allxls_history',
        'b_awz_allxls_runs',
        'b_awz_allxls_runs_hits',
    ];

    $missing = [];
    foreach ($tables as $table) {
        if (!$connection->isTableExists($table)) {
            $missing[] = strtolower($table);
        }
    }

    // 1. Создание отсутствующих таблиц из install.sql
    if (!empty($missing)) {
        $sqlFile = __DIR__ . '/install/db/' . $dbType . '/install.sql';
        if (is_file($sqlFile)) {
            $sql = file_get_contents($sqlFile);
            foreach (preg_split('~;\s*\r?\n~', $sql) as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '' || stripos($stmt, 'CREATE TABLE') !== 0) {
                    continue;
                }
                if (preg_match('~CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"]?([a-zA-Z0-9_]+)~i', $stmt, $m)) {
                    if (in_array(strtolower($m[1]), $missing, true)) {
                        try {
                            $connection->queryExecute($stmt);
                        } catch (\Exception $e) {
                            // таблица могла быть создана параллельным процессом
                        }
                    }
                }
            }
        }
    }

    // 2. Проверка и создание индексов
    if ($dbType === 'pgsql') {
        $indexes = [
            ['table' => 'awz_allxls_role_relation', 'name' => 'awz_allxls_role_relation_role_id', 'unique' => false, 'columns' => 'ROLE_ID'],
            ['table' => 'awz_allxls_role_relation', 'name' => 'awz_allxls_role_relation_relation', 'unique' => false, 'columns' => 'RELATION'],
            ['table' => 'awz_allxls_permission', 'name' => 'awz_allxls_permission_role_id', 'unique' => false, 'columns' => 'ROLE_ID'],
            ['table' => 'awz_allxls_permission', 'name' => 'awz_allxls_permission_permission_id', 'unique' => false, 'columns' => 'PERMISSION_ID'],
            ['table' => 'b_awz_allxls_sections', 'name' => 'IX_AWZ_ALLXLS_SECTIONS_CODE', 'unique' => false, 'columns' => 'CODE'],
            ['table' => 'b_awz_allxls_sections', 'name' => 'IX_AWZ_ALLXLS_SECTIONS_SORT', 'unique' => false, 'columns' => 'SORT'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_SECTION_ID', 'unique' => false, 'columns' => 'SECTION_ID'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_ACTIVE', 'unique' => false, 'columns' => 'ACTIVE'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_NEXT_RUN', 'unique' => false, 'columns' => 'DATE_NEXT_RUN'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_CRON', 'unique' => false, 'columns' => 'CRON_ACTIVE, DATE_NEXT_RUN'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_ROW', 'unique' => false, 'columns' => 'PROFILE_ID, SETTINGS_HASH, ROW_HASH'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_ELEMENT', 'unique' => false, 'columns' => 'ENTITY_ID, ELEMENT_ID'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'UK_AWZ_ALLXLS_HASHES_ROW', 'unique' => true, 'columns' => 'PROFILE_ID, ROW_HASH'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_ELEMENT', 'unique' => false, 'columns' => 'ENTITY_ID, ELEMENT_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_RUN', 'unique' => false, 'columns' => 'PROFILE_ID, RUN_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_DATE', 'unique' => false, 'columns' => 'DATE_CREATE'],
            ['table' => 'b_awz_allxls_runs', 'name' => 'IX_AWZ_ALLXLS_RUNS_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID, DATE_START'],
            ['table' => 'b_awz_allxls_runs', 'name' => 'IX_AWZ_ALLXLS_RUNS_DATE', 'unique' => false, 'columns' => 'DATE_START'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_RUN', 'unique' => false, 'columns' => 'RUN_ID, HIT_NUM'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_DATE', 'unique' => false, 'columns' => 'DATE_START'],
        ];
    } else {
        $indexes = [
            ['table' => 'awz_allxls_role_relation', 'name' => 'ROLE_ID', 'unique' => false, 'columns' => 'ROLE_ID'],
            ['table' => 'awz_allxls_role_relation', 'name' => 'RELATION', 'unique' => false, 'columns' => 'RELATION'],
            ['table' => 'awz_allxls_permission', 'name' => 'ROLE_ID', 'unique' => false, 'columns' => 'ROLE_ID'],
            ['table' => 'awz_allxls_permission', 'name' => 'PERMISSION_ID', 'unique' => false, 'columns' => 'PERMISSION_ID'],
            ['table' => 'b_awz_allxls_sections', 'name' => 'IX_AWZ_ALLXLS_SECTIONS_CODE', 'unique' => false, 'columns' => 'CODE'],
            ['table' => 'b_awz_allxls_sections', 'name' => 'IX_AWZ_ALLXLS_SECTIONS_SORT', 'unique' => false, 'columns' => 'SORT'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_SECTION_ID', 'unique' => false, 'columns' => 'SECTION_ID'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_ACTIVE', 'unique' => false, 'columns' => 'ACTIVE'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_NEXT_RUN', 'unique' => false, 'columns' => 'DATE_NEXT_RUN'],
            ['table' => 'b_awz_allxls_profiles', 'name' => 'IX_AWZ_ALLXLS_PROFILES_CRON', 'unique' => false, 'columns' => 'CRON_ACTIVE, DATE_NEXT_RUN'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'UK_AWZ_ALLXLS_HASHES_ROW', 'unique' => true, 'columns' => 'PROFILE_ID, ROW_HASH'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_ROW', 'unique' => false, 'columns' => 'PROFILE_ID, SETTINGS_HASH, ROW_HASH'],
            ['table' => 'b_awz_allxls_profiles_hashes', 'name' => 'IX_AWZ_ALLXLS_HASHES_ELEMENT', 'unique' => false, 'columns' => 'ENTITY_ID, ELEMENT_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_ELEMENT', 'unique' => false, 'columns' => 'ENTITY_ID, ELEMENT_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_RUN', 'unique' => false, 'columns' => 'PROFILE_ID, RUN_ID'],
            ['table' => 'b_awz_allxls_history', 'name' => 'IX_AWZ_ALLXLS_HISTORY_DATE', 'unique' => false, 'columns' => 'DATE_CREATE'],
            ['table' => 'b_awz_allxls_runs', 'name' => 'IX_AWZ_ALLXLS_RUNS_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID, STATUS'],
            ['table' => 'b_awz_allxls_runs', 'name' => 'IX_AWZ_ALLXLS_RUNS_DATE', 'unique' => false, 'columns' => 'DATE_START'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_RUN', 'unique' => false, 'columns' => 'RUN_ID, HIT_NUM'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_PROFILE', 'unique' => false, 'columns' => 'PROFILE_ID'],
            ['table' => 'b_awz_allxls_runs_hits', 'name' => 'IX_AWZ_ALLXLS_RUNS_HITS_DATE', 'unique' => false, 'columns' => 'DATE_START'],
        ];
    }

    $checkIndex = function ($table, $indexName) use ($connection, $dbType) {
        try {
            if ($dbType === 'pgsql') {
                $res = $connection->query(
                    "SELECT indexname FROM pg_indexes WHERE tablename = '" . strtolower($table) . "'"
                );
                while ($row = $res->fetch()) {
                    if (strcasecmp((string)$row['indexname'], $indexName) === 0) {
                        return true;
                    }
                }
                return false;
            }
            $res = $connection->query("SHOW INDEX FROM `" . $table . "`");
            while ($row = $res->fetch()) {
                $key = $row['Key_name'] ?? $row['key_name'] ?? '';
                if (strcasecmp((string)$key, $indexName) === 0) {
                    return true;
                }
            }
        } catch (\Exception $e) {
        }
        return false;
    };

    foreach ($indexes as $idx) {
        $table = $idx['table'];
        if (!$connection->isTableExists($table)) {
            continue;
        }
        if ($checkIndex($table, $idx['name'])) {
            continue;
        }
        $sql = 'CREATE ' . ($idx['unique'] ? 'UNIQUE ' : '') . 'INDEX '
            . ($dbType === 'pgsql' ? '"' . $idx['name'] . '"' : '`' . $idx['name'] . '`')
            . ' ON ' . ($dbType === 'pgsql' ? $table : '`' . $table . '`') . ' ('
            . $idx['columns'] . ')';
        try {
            $connection->queryExecute($sql);
        } catch (\Exception $e) {
            // индекс мог быть создан параллельным процессом
        }
    }
}
