<?php

namespace Awz\Allxls\Tables\AdminPages;

use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Bitrix\Main\Localization\Loc;
use Awz\Admin\IList;
use Awz\Admin\IParams;
use Awz\Admin\Helper;

Loc::loadMessages(__FILE__);

class HistoryList extends IList implements IParams {

    public function __construct($params){
        global $POST_RIGHT;
        parent::__construct($params);
        if(!AccessController::can(0,ActionDictionary::ACTION_HIST_VIEW)){
            $this->getAdminList()->arGroupErrors[] = ["Нет прав на просмотр истории"];
        }
        if(AccessController::can(0,ActionDictionary::ACTION_HIST_DELETE)){
            $POST_RIGHT = 'W';
        }
    }

    public function trigerGetRowListAdmin($row){
        $row->AddViewField('ACTION', $this->getActionHtml((string)($row->arRes['ACTION'] ?? '')));
        $row->AddViewField('OLD_VALUES', $this->getValuesHtml($row->arRes['OLD_VALUES'] ?? ''));
        $row->AddViewField('NEW_VALUES', $this->getValuesHtml($row->arRes['NEW_VALUES'] ?? ''));
        $row->AddViewField('FILES', $this->getFilesHtml($row->arRes['FILES'] ?? ''));
    }

    public function trigerInitFilter(){
        if(!AccessController::can(0,ActionDictionary::ACTION_HIST_VIEW)){
            $this->filter['<ID'] = 0;
        }
    }

    public function trigerGetRowListActions(array $actions): array
    {
        return $actions;
    }

    public static function getTitle(): string
    {
        $title = Loc::getMessage('AWZ_ALLXLS_S_HISTORY_LIST_TITLE');
        if (!is_string($title) || $title === '') {
            $title = 'Журнал изменений';
        }
        return $title;
    }

    public static function getParams(): array
    {
        $ADD_GROUP_ACTIONS = [];
        $ADD_LIST_ACTIONS = [];
        if(AccessController::can(0,ActionDictionary::ACTION_HIST_DELETE)){
            $ADD_GROUP_ACTIONS[] = 'delete';
            $ADD_LIST_ACTIONS[] = 'delete';
        }

        $arParams = array(
            "ENTITY" => "\\Awz\\Allxls\\Tables\\HistoryTable",
            "BUTTON_CONTEXTS"=>array(),
            "ADD_GROUP_ACTIONS"=>$ADD_GROUP_ACTIONS,
            "ADD_LIST_ACTIONS"=>$ADD_LIST_ACTIONS,
            "FIND"=>array(),
            "FIND_FROM_ENTITY"=>array(
                'PROFILE_ID'=>[],
                'DATE_CREATE'=>[],
            ),
            // serialized-колонки рендерятся вручную в trigerGetRowListAdmin
            "COLS"=>array('ID','PROFILE_ID','ENTITY_ID','ELEMENT_ID','ACTION','OLD_VALUES','NEW_VALUES','FILES','DATE_CREATE')
        );
        // кнопка полной очистки журнала (право на удаление записей)
        if(AccessController::can(0,ActionDictionary::ACTION_HIST_DELETE)){
            $confirm = Loc::getMessage('AWZ_ALLXLS_S_HISTORY_LIST_CLEAR_CONFIRM');
            if((string)$confirm === '' || $confirm === 'AWZ_ALLXLS_S_HISTORY_LIST_CLEAR_CONFIRM'){
                $confirm = 'Удалить ВСЕ записи журнала изменений? Откат изменений по этим записям станет невозможным.';
            }
            $btnTitle = Loc::getMessage('AWZ_ALLXLS_S_HISTORY_LIST_CLEAR_BTN');
            if((string)$btnTitle === '' || $btnTitle === 'AWZ_ALLXLS_S_HISTORY_LIST_CLEAR_BTN'){
                $btnTitle = 'Очистить журнал';
            }
            $onclick = "if(confirm(" . \CUtil::PhpToJsObject($confirm) . ")){"
                . " var __awzHistClear=function(){"
                . " BX.ajax.runAction('awz:allxls.api.pimport.historyclearall',{data:{}})"
                . " .then(function(r){ var d=(r&&r.data)||{}; if(d.partial){ __awzHistClear(); } else { window.location.reload(); } },"
                . " function(){ window.location.reload(); });"
                . " }; __awzHistClear(); }";
            $arParams["BUTTON_CONTEXTS"] = array(array(
                'TEXT' => $btnTitle,
                'TITLE' => $btnTitle,
                'LINK' => 'javascript:void(0)',
                'ICON' => 'btn_delete',
                'ONCLICK' => $onclick,
            ));
        }
        return $arParams;
    }

    /**
     * Действие — цветной бейдж.
     */
    private function getActionHtml(string $action): string
    {
        $colors = [
            'add' => ['#2e7d32', '#e8f5e9'],
            'update' => ['#b26a00', '#fff3e0'],
            'delete' => ['#c62828', '#ffebee'],
        ];
        $titles = ['add' => 'Добавление', 'update' => 'Изменение', 'delete' => 'Удаление'];
        [$color, $bg] = $colors[$action] ?? ['#5a6a7a', '#eceff1'];
        $title = $titles[$action] ?? $action;
        return '<span style="color:'.$color.';background:'.$bg.';padding:2px 8px;border-radius:10px;'
            .'font-size:11px;white-space:nowrap;display:inline-block;">'.htmlspecialcharsbx($title).'</span>';
    }

    /**
     * Значения данных (serialize) — таблица ключ => значение.
     */
    private function getValuesHtml($raw): string
    {
        if (!$raw) return '';
        $data = @unserialize((string)$raw, ['allowed_classes' => false]);
        if (!is_array($data) || !$data) return '';
        $rows = '';
        foreach ($data as $key => $value) {
            $rows .= '<tr>'
                .'<td style="padding:1px 8px 1px 0;vertical-align:top;white-space:nowrap;color:#5a6a7a;font-size:11px;">'
                .htmlspecialcharsbx((string)$key).'</td>'
                .'<td style="padding:1px 0;vertical-align:top;font-size:12px;">'.$this->formatValue($value).'</td>'
                .'</tr>';
        }
        return '<table style="border-collapse:collapse;">'.$rows.'</table>';
    }

    /**
     * Форматирование одного значения снимка (включая вложенные структуры каталога).
     */
    private function formatValue($value): string
    {
        if (is_array($value)) {
            if (!$value) return '<span style="color:#8a94a6;">—</span>';
            $isList = array_keys($value) === range(0, count($value) - 1);
            if ($isList) {
                $parts = [];
                foreach ($value as $v) {
                    $parts[] = is_array($v) ? '('.$this->formatValue($v).')' : $this->formatScalar($v);
                }
                return implode(', ', $parts);
            }
            // ассоциативные структуры каталога: _CATALOG и др.
            $pairs = [];
            foreach ($value as $k => $v) {
                $pairs[] = htmlspecialcharsbx((string)$k).': '.$this->formatValue($v);
            }
            return implode(', ', $pairs);
        }
        return $this->formatScalar($value);
    }

    private function formatScalar($value): string
    {
        if ($value === null || $value === '') {
            return '<span style="color:#8a94a6;">—</span>';
        }
        if (is_bool($value)) {
            return $value ? 'Y' : 'N';
        }
        return htmlspecialcharsbx((string)$value);
    }

    /**
     * Бэкап файлов (serialize) — список сохраненных копий.
     */
    private function getFilesHtml($raw): string
    {
        if (!$raw) return '';
        $files = @unserialize((string)$raw, ['allowed_classes' => false]);
        if (!is_array($files) || !$files) return '';
        $items = '';
        foreach ($files as $field => $path) {
            $items .= '<div style="font-size:11px;white-space:nowrap;">'
                .'<span style="color:#5a6a7a;">'.htmlspecialcharsbx((string)$field).'</span> → '
                .htmlspecialcharsbx((string)$path).'</div>';
        }
        return $items;
    }
}
