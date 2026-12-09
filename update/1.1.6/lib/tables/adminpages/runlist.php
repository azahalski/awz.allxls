<?php

namespace Awz\Allxls\Tables\AdminPages;

use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Bitrix\Main\Localization\Loc;
use Awz\Admin\IList;
use Awz\Admin\IParams;

Loc::loadMessages(__FILE__);

class RunList extends IList implements IParams {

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
        $row->AddViewField('SOURCE', $this->getSourceHtml((string)($row->arRes['SOURCE'] ?? '')));
        $row->AddViewField('PERCENT', $this->getPercentHtml($row->arRes['PERCENT'] ?? 0, $row->arRes['STATUS'] ?? ''));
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
        $title = Loc::getMessage('AWZ_ALLXLS_S_RUN_LIST_TITLE');
        if (!is_string($title) || $title === '') {
            $title = 'История запусков';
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
            "ENTITY" => "\\Awz\\Allxls\\Tables\\RunLogTable",
            "BUTTON_CONTEXTS"=>array(),
            "ADD_GROUP_ACTIONS"=>$ADD_GROUP_ACTIONS,
            "ADD_LIST_ACTIONS"=>$ADD_LIST_ACTIONS,
            "FIND"=>array(),
            "FIND_FROM_ENTITY"=>array(
                'PROFILE_ID'=>[],
                'TYPE'=>[],
                'STATUS'=>[],
                'SOURCE'=>[],
                'DATE_START'=>[],
            ),
            // STATS (serialize) в списке не показывается — полная статистика
            // доступна в диагностике процесса (SETTINGS.PROCESS)
            "COLS"=>array('ID','PROFILE_ID','TYPE','STATUS','PERCENT','PROCESSED','TOTAL','ERRORS_COUNT','MESSAGE','SOURCE','DATE_START','DATE_END','DURATION')
        );
        return $arParams;
    }

    /**
     * Статус прогона — цветной бейдж.
     */
    private function getStatusHtml(string $status): string
    {
        $colors = [
            'done' => ['#2e7d32', '#e8f5e9'],
            'error' => ['#c62828', '#ffebee'],
            'step' => ['#b26a00', '#fff3e0'],
            'run' => ['#1565c0', '#e3f2fd'],
            'pause' => ['#ef6c00', '#fff3e0'],
            'interrupt' => ['#5a6a7a', '#eceff1'],
            'skip' => ['#5a6a7a', '#eceff1'],
        ];
        $titles = [
            'done' => 'Завершен',
            'error' => 'Ошибка',
            'step' => 'Пошагово (не завершен)',
            'run' => 'В процессе',
            'pause' => 'Остановлен (пауза)',
            'interrupt' => 'Прерван',
            'skip' => 'Пропущен',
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
     * Способ запуска — бейдж.
     */
    private function getSourceHtml(string $source): string
    {
        $colors = [
            'agent' => ['#00695c', '#e0f2f1'],
            'cron' => ['#4527a0', '#ede7f6'],
            'explicit' => ['#c62828', '#ffebee'],
            'manual' => ['#2e7d32', '#e8f5e9'],
        ];
        $titles = [
            'agent' => 'Агент Bitrix',
            'cron' => 'Cron',
            'explicit' => 'Отдельное cron-задание',
            'manual' => 'Вручную',
        ];
        [$color, $bg] = $colors[$source] ?? ['#5a6a7a', '#eceff1'];
        $title = $titles[$source] ?? $source;
        return '<span style="color:'.$color.';background:'.$bg.';padding:2px 8px;border-radius:10px;'
            .'font-size:11px;white-space:nowrap;display:inline-block;">'.htmlspecialcharsbx($title).'</span>';
    }

    /**
     * Процент обработки — с визуальной шкалой.
     */
    private function getPercentHtml($percent, string $status): string
    {
        $percent = (float)$percent;
        $val = number_format($percent, 1, '.', '');
        if ($status === 'skip') {
            return '<span style="color:#8a94a6;">—</span>';
        }
        $color = '#2e7d32';
        if ($percent < 100) {
            $color = '#b26a00';
        }
        return '<span style="color:'.$color.';white-space:nowrap;">'.htmlspecialcharsbx($val).' %</span>';
    }
}
