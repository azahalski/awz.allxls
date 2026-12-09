<?php
namespace Awz\Allxls\Api;

use Bitrix\Main\Request;
use Bitrix\Main\Loader;
use Bitrix\Main\Error;
use Bitrix\Main\IO\Directory;
use Bitrix\Main\IO\File;
use Bitrix\Main\Engine\ActionFilter;
use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Awz\Allxls\Helper\ProfilesHelper;

/**
 * Технические методы API: загрузка файлов в /upload/awz.allxls/import/,
 * скачивание файла по внешней ссылке, список инфоблоков.
 *
 * Экшены: awz:allxls.api.tech.<action>
 */
class Tech extends \Bitrix\Main\Engine\Controller {

    use Utf8ErrorTrait;

    /** Допустимые расширения итогового файла (gz — с распаковкой на сервере) */
    protected array $allowExtensions = ['csv', 'xlsx', 'xls', 'gz'];

    /** Расширения после распаковки .gz */
    protected array $unpackedExtensions = ['csv', 'xlsx', 'xls'];

    /**
     * Constructor Controller.
     * @param Request|null $request
     */
    public function __construct(Request $request = null)
    {
        \Bitrix\Main\Loader::includeModule('awz.allxls');
        parent::__construct($request);
    }

    public function configureActions()
    {
        $config = [
            'upload'=>[
                'prefilters' => [
                    new ActionFilter\Authentication(),
                    new ActionFilter\CloseSession(),
                ]
            ],
            'iblocks'=>[
                'prefilters' => [
                    new ActionFilter\Authentication(),
                    new ActionFilter\CloseSession(),
                ]
            ],
            'forward'=> [
                'prefilters' => []
            ]
        ];

        return $config;
    }

    /**
     * Загрузка файла в /upload/awz.allxls/import/ (folder можно переопределить).
     * Путь результата пригоден для saveFileAction (этап 2) без изменений.
     *
     * Два режима:
     *  - multipart: поле формы file (PHP upload; лимиты upload_max_filesize/post_max_size — на 60 МБ проверьте настройки сервера);
     *  - по ссылке: параметр url — сервер сам скачивает файл (опционально через proxy вида http(s)://user:pass@host:port).
     *
     * Поддерживается .gz: файл распаковывается на сервере (gzdecode) и
     * сохраняется с итоговым расширением csv/xlsx/xls (price.csv.gz -> price.csv).
     *
     * Экшен: awz:allxls.api.tech.upload
     *
     * @param array $file загруженный файл (multipart) — массив {name, type, tmp_name, size, error}
     * @param string $url внешняя ссылка на файл (http/https), если multipart не используется
     * @param string $folder подпапка внутри /upload/awz.allxls/ (по умолчанию import; транслит, [a-z0-9_-])
     * @param string $proxy прокси для скачивания по url — http(s)://user:pass@host:port
     * @return array|null {file_path, name, size}
     */
    public function uploadAction(array $file = [], string $url = '', string $folder = '', string $proxy = '', string $content_b64 = '', string $name = '')
    {
        // проверка прав модуля: экшен недоступен «просто авторизованному» пользователю
        $hasRight = false;
        foreach ([ActionDictionary::ACTION_IMPORT_ADD, ActionDictionary::ACTION_IMPORT_LOAD] as $code) {
            if (AccessController::can(0, $code)) { $hasRight = true; break; }
        }
        if (!$hasRight) {
            $this->addError(new Error('Доступ запрещен', 'ACCESS_DENIED'));
            return null;
        }

        $isUrl = (trim((string)$url) !== '');
        // третий режим: содержимое файла base64-строкой — для хуков (awz.api),
        // multipart там недоступен; приоритет: url → file (multipart) → content_b64
        $isB64 = (!$isUrl && trim((string)$content_b64) !== '');
        $tmpPath = '';
        $origName = '';

        if ($isUrl) {
            // режим скачивания по внешней ссылке
            $url = trim((string)$url);
            if (!preg_match('#^https?://#i', $url)) {
                $this->addError(new Error('Допустимы только ссылки http/https', 'URL_INVALID'));
                return null;
            }
            $folder = ($folder !== '') ? $folder : 'import';
            $tmpPath = tempnam(sys_get_temp_dir(), 'awzxls_');
            if (!$tmpPath) {
                $this->addError(new Error('Не удалось создать временный файл', 'TMP_FAIL'));
                return null;
            }
            $httpCode = 0;
            if (!$this->downloadUrl($url, $tmpPath, (string)$proxy, $httpCode)) {
                @unlink($tmpPath);
                $this->addError(new Error('Не удалось скачать файл по ссылке (HTTP '.$httpCode.')', 'URL_DOWNLOAD_FAIL'));
                return null;
            }
            $size = (int)filesize($tmpPath);
            if ($size <= 0) {
                @unlink($tmpPath);
                $this->addError(new Error('Скачан пустой файл', 'FILE_EMPTY'));
                return null;
            }
            // имя: из ссылки (query/якорь отбрасываются)
            $pathPart = parse_url($url, PHP_URL_PATH) ?: '';
            $origName = basename($pathPart);
            if ($origName === '' || $origName === '/') {
                $origName = 'download_'.date('YmdHis');
            }
        } elseif ($isB64) {
            // режим base64: имя файла обязательно (по нему определяется расширение)
            $origName = trim((string)$name);
            if ($origName === '') {
                $this->addError(new Error('Не передано имя файла (параметр name)', 'FILE_NAME_EMPTY'));
                return null;
            }
            $decoded = base64_decode((string)$content_b64, true);
            if ($decoded === false || $decoded === '') {
                $this->addError(new Error('Некорректный base64 или пустой файл', 'FILE_EMPTY'));
                return null;
            }
            $tmpPath = tempnam(sys_get_temp_dir(), 'awzxls_');
            if (!$tmpPath || @file_put_contents($tmpPath, $decoded) === false) {
                $this->addError(new Error('Не удалось сохранить временный файл', 'TMP_FAIL'));
                return null;
            }
            unset($decoded);
        } else {
            // режим multipart
            if (!is_array($file) || empty($file['tmp_name'])) {
                $this->addError(new Error('Не передан файл (поле file, multipart), url или content_b64+name', 'FILE_EMPTY'));
                return null;
            }
            $err = (int)($file['error'] ?? \UPLOAD_ERR_OK);
            if ($err !== \UPLOAD_ERR_OK) {
                $this->addError(new Error('Ошибка загрузки файла, код '.$err, 'FILE_UPLOAD_ERROR'));
                return null;
            }
            if (!is_uploaded_file((string)$file['tmp_name'])) {
                $this->addError(new Error('Некорректная загрузка файла', 'FILE_NOT_UPLOADED'));
                return null;
            }
            $size = (int)($file['size'] ?? 0);
            if ($size <= 0) {
                $this->addError(new Error('Пустой файл', 'FILE_EMPTY'));
                return null;
            }
            $folder = ($folder !== '') ? $folder : 'import';
            $tmpPath = (string)$file['tmp_name'];
            $origName = (string)($file['name'] ?? '');
        }

        // расширение: по оригинальному имени, безопасный список
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
        if (!in_array($ext, $this->allowExtensions, true)) {
            if ($isUrl) @unlink($tmpPath);
            $this->addError(new Error(
                'Недопустимое расширение файла. Допустимо: '.implode(', ', $this->allowExtensions),
                'FILE_EXT_INVALID'
            ));
            return null;
        }

        // имя файла: транслит + безопасные символы
        $name = ProfilesHelper::transliterate(pathinfo($origName, PATHINFO_FILENAME));
        $name = strtolower(preg_replace('/[^a-z0-9_-]/i', '_', (string)$name));
        $name = trim($name, '_');
        if ($name === '') {
            $name = 'file_'.date('YmdHis');
        }

        // распаковка .gz: итоговое расширение — из имени без .gz
        $needGunzip = false;
        if ($ext === 'gz') {
            $innerExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if ($innerExt !== '' && in_array($innerExt, $this->unpackedExtensions, true)) {
                $name = pathinfo($name, PATHINFO_FILENAME);
                $ext = $innerExt;
            } else {
                // раньше молча считали содержимое CSV — файл не того типа
                // ломал импорт на разборе; теперь явная ошибка с подсказкой
                $this->addError(new Error(
                    'Не удалось определить тип данных внутри .gz — переименуйте файл в <имя>.csv.gz / .xlsx.gz / .xls.gz',
                    'GUNZIP_EXT_UNKNOWN'
                ));
                return null;
            }
            $needGunzip = true;
        }

        // папка: /upload/awz.allxls/<folder>/ — только один уровень
        $safeFolder = strtolower(preg_replace('/[^a-z0-9_-]/i', '_', (string)$folder));
        $relDir = '/upload/awz.allxls/'.($safeFolder !== '' ? $safeFolder.'/' : '');
        $absDir = \Bitrix\Main\Application::getDocumentRoot().$relDir;
        if (!Directory::isDirectoryExists($absDir)) {
            Directory::createDirectory($absDir);
        }

        // уникальность имени: суффикс _1, _2...
        $fileName = $name.'.'.$ext;
        $base = $name;
        $i = 0;
        while (File::isFileExists($absDir.$fileName)) {
            $i++;
            $fileName = $base.'_'.$i.'.'.$ext;
        }
        $absPath = $absDir.$fileName;

        if ($needGunzip) {
            // распаковка потоково (порциями gzread) — большие файлы не грузятся
            // в память целиком (file_get_contents('compress.zlib://') грузил весь
            // файл в память и молча отдавал обрезанные данные при нехватке лимита)
            $unpacked = ProfilesHelper::gunzipFile($tmpPath, $absPath);
            if ($isUrl || $isB64) @unlink($tmpPath);
            if (!$unpacked) {
                @unlink($absPath); // недописанный/пустой файл не оставляем
                $this->addError(new Error('Не удалось распаковать .gz файл (файл не gzip, поврежден или пуст)', 'GUNZIP_FAIL'));
                return null;
            }
        } elseif ($isUrl || $isB64) {
            // скачивание по ссылке / base64 — во временный файл уже записаны,
            // переносим в upload
            if (!@rename($tmpPath, $absPath)) {
                $ok = @copy($tmpPath, $absPath);
                @unlink($tmpPath);
                if (!$ok) {
                    $this->addError(new Error('Не удалось сохранить файл', 'FILE_SAVE_FAIL'));
                    return null;
                }
            }
        } else {
            if (!move_uploaded_file($tmpPath, $absPath)) {
                $this->addError(new Error('Не удалось сохранить файл', 'FILE_SAVE_FAIL'));
                return null;
            }
        }

        return [
            'file_path' => $relDir.$fileName,
            'name' => $fileName,
            'size' => (int)filesize($absPath),
        ];
    }

    /**
     * Скачивание файла по внешней ссылке в указанный локальный путь.
     * Поддержка прокси: http(s)://user:pass@host:port (как PROXY в профиле).
     *
     * Защита от SSRF: только http/https, редиректы обрабатываются вручную
     * с проверкой IP каждого хопа (запрещены loopback/приватные/link-local адреса),
     * проверка TLS включена.
     *
     * @param string $url ссылка
     * @param string $destPath абсолютный локальный путь назначения
     * @param string $proxy опциональный прокси
     * @param int &$httpCode код HTTP-ответа
     * @return bool
     */
    protected function downloadUrl(string $url, string $destPath, string $proxy = '', int &$httpCode = 0): bool
    {
        if (!$this->isAllowedRemoteUrl($url)) {
            $httpCode = 0;
            return false;
        }
        $out = @fopen($destPath, 'wb');
        if (!$out) {
            return false;
        }
        $ch = curl_init((string)$url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $out,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_USERAGENT => 'awz.allxls',
        ]);
        if ($proxy !== '') {
            curl_setopt($ch, CURLOPT_PROXY, $proxy);
            curl_setopt($ch, CURLOPT_PROXYTYPE, str_starts_with(strtolower($proxy), 'https://') ? CURLPROXY_HTTPS : CURLPROXY_HTTP);
        }
        $curlErr = 0;
        $redirects = 0;
        while (true) {
            curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_errno($ch);
            if ($curlErr !== 0) {
                break;
            }
            if (in_array($httpCode, [301, 302, 303, 307, 308], true)) {
                $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
                if ($loc === '') {
                    break;
                }
                $redirects++;
                if ($redirects > 5 || !$this->isAllowedRemoteUrl($loc)) {
                    $curlErr = CURLE_TOO_MANY_REDIRECTS;
                    break;
                }
                curl_setopt($ch, CURLOPT_URL, $loc);
                ftruncate($out, 0);
                rewind($out);
                continue;
            }
            break;
        }
        curl_close($ch);
        fclose($out);
        if ($curlErr !== 0 || ($httpCode > 0 && $httpCode >= 400)) {
            return false;
        }
        return filesize($destPath) > 0;
    }

    /**
     * Проверка URL для скачивания: схема http/https и публичный IP хоста
     * (запрещены loopback, приватные и link-local диапазоны).
     *
     * @param string $url
     * @return bool
     */
    protected function isAllowedRemoteUrl(string $url): bool
    {
        $p = parse_url((string)$url);
        if (!$p || empty($p['scheme']) || empty($p['host'])) {
            return false;
        }
        if (!in_array(strtolower((string)$p['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $host = (string)$p['host'];
        $ips = [];
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips[] = $host;
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $rec) {
                    if (!empty($rec['ip'])) $ips[] = (string)$rec['ip'];
                    if (!empty($rec['ipv6'])) $ips[] = (string)$rec['ipv6'];
                }
            }
            if (!$ips) {
                $ip = @gethostbyname($host);
                if ($ip !== $host) {
                    $ips[] = $ip;
                }
            }
        }
        if (!$ips) {
            return false;
        }
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_NO_PRIV_RANGE)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Список инфоблоков (для выбора IBLOCK_ID на этапе 2).
     *
     * Экшен: awz:allxls.api.tech.iblocks
     *
     * @param string $filter подстрока для поиска по названию/коду инфоблока
     * @param string $type фильтр по типу инфоблока (IBLOCK_TYPE_ID)
     * @param string $activeOnly Y - только активные инфоблоки (по умолчанию)
     * @return array|null {items: [{ID, NAME, CODE, IBLOCK_TYPE_ID, ACTIVE, LID, ELEMENTS_CNT}], count}
     */
    public function iblocksAction(string $filter = '', string $type = '', string $activeOnly = 'Y')
    {
        // проверка прав модуля: список инфоблоков недоступен «просто авторизованному» пользователю
        $hasRight = false;
        foreach ([ActionDictionary::ACTION_IMPORT_VIEW, ActionDictionary::ACTION_IMPORT_ADD, ActionDictionary::ACTION_IMPORT_LOAD, ActionDictionary::ACTION_IMPORT_EDIT] as $code) {
            if (AccessController::can(0, $code)) { $hasRight = true; break; }
        }
        if (!$hasRight) {
            $this->addError(new Error('Доступ запрещен', 'ACCESS_DENIED'));
            return null;
        }

        $filter = trim((string)$filter);
        $type = trim((string)$type);

        if (!Loader::includeModule('iblock')) {
            $this->addError(new Error('Модуль iblock не установлен', 'NO_MODULE'));
            return null;
        }

        $arParams = ['CHECK_PERMISSIONS' => 'N'];
        if ($activeOnly !== 'N') {
            $arParams['ACTIVE'] = 'Y';
        }
        if ($type !== '') {
            $arParams['IBLOCK_TYPE_ID'] = $type;
        }
        if ($filter !== '') {
            $arParams['?NAME'] = $filter;
        }

        $items = [];
        $res = \CIBlock::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            $arParams,
            true
        );
        while ($row = $res->Fetch()) {
            $items[] = [
                'ID' => (int)$row['ID'],
                'NAME' => (string)$row['NAME'],
                'CODE' => (string)($row['CODE'] ?? ''),
                'IBLOCK_TYPE_ID' => (string)$row['IBLOCK_TYPE_ID'],
                'ACTIVE' => (string)$row['ACTIVE'],
                'LID' => (string)($row['LID'] ?? ''),
                'ELEMENTS_CNT' => (int)($row['ELEMENT_CNT'] ?? 0),
            ];
        }

        return [
            'items' => $items,
            'count' => count($items),
        ];
    }
}
