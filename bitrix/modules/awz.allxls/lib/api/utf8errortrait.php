<?php
namespace Awz\Allxls\Api;

use Awz\Allxls\Helper\ProfilesHelper;

/**
 * Санитизация UTF-8 в ошибках REST-контроллеров.
 *
 * Сообщения исключений (БД, файловые библиотеки, iconv) могут содержать
 * байты не-UTF-8 (значения из исходных файлов в cp1251, попавшие в текст
 * ошибки) — тогда Json::encode ответа AjaxJson падает с
 * "Malformed UTF-8 characters", и клиент получает 500 вместо ошибки.
 * Трейт гарантирует валидный UTF-8 во всех ошибках контроллера.
 */
trait Utf8ErrorTrait
{
    /**
     * Санитизация данных ответа: значения из исходных файлов (cp1251 и иные
     * не-UTF-8) могут попадать в результат экшена — Json::encode ответа
     * AjaxJson на них падает с "Malformed UTF-8 characters".
     */
    protected function processAfterAction(\Bitrix\Main\Engine\Action $action, $result)
    {
        if ($result instanceof \Bitrix\Main\HttpResponse) {
            return $result;
        }
        return ProfilesHelper::sanitizeUtf8Deep($result);
    }

    protected function addError(\Bitrix\Main\Error $error)
    {
        $msg = $error->getMessage();
        $clean = ProfilesHelper::toUtf8Safe($msg);
        if ($clean !== $msg) {
            $error = new \Bitrix\Main\Error($clean, $error->getCode());
        }
        return parent::addError($error);
    }

    protected function runProcessingException(\Exception $e)
    {
        $this->addError(new \Bitrix\Main\Error(
            ProfilesHelper::toUtf8Safe($e->getMessage()),
            (string)$e->getCode()
        ));
    }

    protected function runProcessingError(\Error $error)
    {
        $this->addError(new \Bitrix\Main\Error(
            ProfilesHelper::toUtf8Safe($error->getMessage()),
            (string)$error->getCode()
        ));
    }
}
