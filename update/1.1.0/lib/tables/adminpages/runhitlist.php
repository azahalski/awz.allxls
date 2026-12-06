<?php

namespace Awz\Allxls\Tables\AdminPages;

use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Bitrix\Main\Localization\Loc;
use Awz\Admin\IList;
use Awz\Admin\IParams;

Loc::loadMessages(__FILE__);

class RunHitList extends IList implements IParams {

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
        $row->AddViewField('STATUS', $this->getStatusHtml((string)($row->arRes['STATUS'] ?? '')));
        $row->AddViewField('TYPE', $this->getTypeHtml((string)($row->arRes['TYPE'] ?? '')));
        $row->AddViewField('PERCENT', $this->getPercentHtml($row->arRes['PERCENT'] ?? 0));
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
        $title = Loc::getMessage('AWZ_ALLXLS_S_RUN_HIT_LIST_TITLE');
        if (!is_string($title) || $title === '') {
            $title = 'Хиты прогонов';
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

        return array(
            "ENTITY" => "\\Awz\\Allxls\\Tables\\RunHitTable",
            "BUTTON_CONTEXTS"=>array(),
            "ADD_GROUP_ACTIONS"=>$ADD_GROUP_ACTIONS,
            "ADD_LIST_ACTIONS"=>$ADD_LIST_ACTIONS,
            "FIND"=>array(),
            "FIND_FROM_ENTITY"=>array(
                'PROFILE_ID'=>[],
                'RUN_ID'=>[],
                'TYPE'=>[],
                'STATUS'=>[],
                'DATE_START'=>[],
            ),
            "COLS"=>array('ID','RUN_ID','PROFILE_ID','TYPE','HIT_NUM','DATE_START','DURATION','PROCESSED','PERCENT','ERRORS_COUNT','STATUS','MESSAGE')
        );
    }

    /**
     * Статус шага — цветной бейдж.
     */
    private function getStatusHtml(string $status): string
    {
        $colors = [
            'ok' => ['#1565c0', '#e3f2fd'],
            'done' => ['#2e7d32', '#e8f5e9'],
            'error' => ['#c62828', '#ffebee'],
        ];
        $titles = [
            'ok' => 'Отработан',
            'done' => 'Прогон завершен',
            'error' => 'Ошибка',
        ];
        [$color, $bg] = $colors[$status] ?? ['#5a6a7a', '#eceff1'];
        $title = $titles[$status] ?? $status;
        return '<span style="color:'.$color.';background:'.$bg.';padding:2px 8px;border-radius:10px;'
            .'font-size:11px;white-space:nowrap;display:inline-block;">'.htmlspecialcharsbx($title).'</span>';
    }

    /**
     * Тип профиля — бейдж.
     */
    private function getTypeHtml(string $type): string
    {
        $colors = ['import' => ['#1565c0', '#e3f2fd'], 'export' => ['#6a1b9a', '#f3e5f5']];
        $titles = ['import' => 'Импорт', 'export' => 'Экспорт'];
        [$color, $bg] = $colors[$type] ?? ['#5a6a7a', '#eceff1'];
        $title = $titles[$type] ?? $type;
        return '<span style="color:'.$color.';background:'.$bg.';padding:2px 8px;border-radius:10px;'
            .'font-size:11px;white-space:nowrap;display:inline-block;">'.htmlspecialcharsbx($title).'</span>';
    }

    /**
     * Процент обработки — цветной текст.
     */
    private function getPercentHtml($percent): string
    {
        $percent = (float)$percent;
        $val = number_format($percent, 1, '.', '');
        $color = ($percent >= 100) ? '#2e7d32' : '#b26a00';
        return '<span style="color:'.$color.';white-space:nowrap;">'.htmlspecialcharsbx($val).' %</span>';
    }
}
