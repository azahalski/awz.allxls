<?php

namespace Awz\Allxls\Tables\AdminPages;

use Awz\Admin\Helper;
use Awz\Allxls\Access\AccessController;
use Awz\Allxls\Access\Custom\ActionDictionary;
use Bitrix\Main\Error;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Result;
use Awz\Admin\IForm;
use Awz\Admin\IParams;

Loc::loadMessages(__FILE__);

class HistoryEdit extends IForm implements IParams {

    public function __construct($params){
        global $POST_RIGHT;
        parent::__construct($params);
        $POST_RIGHT = 'D';
        if(AccessController::can(0,ActionDictionary::ACTION_HIST_VIEW)){
            $POST_RIGHT = 'R';
        }
        if(AccessController::can(0,ActionDictionary::ACTION_HIST_DELETE)){
            $POST_RIGHT = 'W';
        }
    }

    public function trigerCheckActionAdd($func){
        return function(){
            return (new Result())->addError(new Error('Редактирование журнала запрещено'));
        };
    }

    public function trigerCheckActionUpdate($func){
        return function(){
            return (new Result())->addError(new Error('Редактирование журнала запрещено'));
        };
    }

    public static function getTitle(): string
    {
        return Loc::getMessage('AWZ_ALLXLS_S_HISTORY_EDIT_TITLE');
    }

    public static function getParams(): array
    {
        $arParams = array(
            "ENTITY" => "\\Awz\\Allxls\\Tables\\HistoryTable",
            "BUTTON_CONTEXTS"=>array('btn_list'=>false),
            "LIST_URL"=>'/bitrix/admin/',
            "TABS"=>array(
                "edit1" => array(
                    "NAME"=>Loc::getMessage('AWZ_ALLXLS_S_HISTORY_EDIT_EDIT1'),
                    "FIELDS" => array(
                    )
                )
            )
        );
        return $arParams;
    }
}
