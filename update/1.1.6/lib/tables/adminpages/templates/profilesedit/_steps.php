<?php
defined('B_PROLOG_INCLUDED') and B_PROLOG_INCLUDED === true or die();
/**
 * Общий блок этапов в шапке мастера профиля.
 * Все 4 этапа выводятся всегда, каждый — ссылка (переход без сохранения).
 *
 * Доступные переменные (передаются из step*.php):
 *
 * @var array  $profile     данные профиля
 * @var int    $profileId   ID профиля (0 — создание)
 * @var int    $currentStep номер текущего шага (1-4)
 */

use Bitrix\Main\Localization\Loc;

// шаг 2/3/4 доступны только для существующего профиля
$stepUrl = function (int $step) use ($profile, $profileId): string {
    $type = (($profile['TYPE'] ?? 'import') === 'export') ? 'export' : 'import';
    return '/bitrix/admin/awz_allxls_profiles_edit.php?id=' . $profileId
        . '&step=' . $step . '&lang=' . LANGUAGE_ID . '&' . $type . '=Y';
};

$stepNames = [
    1 => Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_STEP1_NAME'),
    2 => Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_STEP2_NAME'),
    3 => Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_STEP3_NAME'),
    4 => Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_STEP4_NAME'),
];

$hasProfile = $profileId > 0;

// предупреждение о большом журнале изменений (выше шагов):
// для импорт-профилей с большим количеством записей предлагается очистка
$historyBannerHtml = '';
if ($hasProfile && (($profile['TYPE'] ?? 'import') !== 'export')) {
    try {
        $historyCount = \Awz\Allxls\Services\History::countProfile((int)$profileId);
    } catch (\Throwable $e) {
        $historyCount = 0;
    }
    if ($historyCount >= \Awz\Allxls\Services\History::MANY_RECORDS) {
        $historyBannerHtml = '<div class="awz-allxls-history-banner">'
            . '<span>' . Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_HISTORY_MANY', ['#COUNT#' => number_format($historyCount, 0, '', ' ')]) . '</span>'
            . '<button type="button" class="awz-allxls-btn awz-allxls-btn--ghost" id="awz_allxls_history_clear">'
            . Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_HISTORY_CLEAR')
            . '</button>'
            . '<span id="awz_allxls_history_clear_status" style="margin-left:8px;"></span>'
            . '</div>';
    }
}
?>
<?php if ($historyBannerHtml !== ''): ?>
<style>
.awz-allxls-history-banner { display:flex; align-items:center; gap:12px; flex-wrap:wrap;
    margin:0 0 12px; padding:10px 14px; box-sizing:border-box;
    background:#fff8e1; border:1px solid #f0d47a; border-radius:6px; color:#5c4a12; font-size:13px; }
</style>
<div class="awz-allxls-history-banner-wrap"><?= $historyBannerHtml ?></div>
<script>
(function(){
    var btn = document.getElementById('awz_allxls_history_clear');
    if (!btn) return;
    var status = document.getElementById('awz_allxls_history_clear_status');
    var profileId = <?= (int)$profileId ?>;
    btn.addEventListener('click', function(e){
        e.preventDefault();
        if (!window.confirm('<?= \CUtil::JSEscape(Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_HISTORY_CLEAR_CONFIRM')) ?>')) return;
        btn.disabled = true;
        if (status) status.textContent = '<?= \CUtil::JSEscape(Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_HISTORY_CLEAR_RUNNING')) ?>';
        BX.ajax.runAction('awz:allxls.api.pimport.historyclear', {
            data: { id: profileId }
        }).then(function(res){
            var removed = (res.data && res.data.removed) || 0;
            if (status) status.textContent = '<?= \CUtil::JSEscape(Loc::getMessage('AWZ_ALLXLS_S_PROFILES_EDIT_HISTORY_CLEAR_DONE')) ?>'.replace('#COUNT#', removed);
            btn.disabled = false;
        }, function(res){
            var msg = 'Ошибка';
            if (res && res.errors && res.errors.length) msg = res.errors[0].message || res.errors[0].code || msg;
            if (status) status.textContent = msg;
            btn.disabled = false;
        });
    });
})();
</script>
<?php endif; ?>
<div class="awz-allxls-steps">
    <?php foreach ($stepNames as $num => $name): ?>
        <?php if ($num > 1): ?><div class="awz-allxls-step__line"></div><?php endif; ?>
        <?php
        // текущий этап подсвечивается, но остаётся ссылкой;
        // этапы 2-4 без ID профиля выводятся как некликабельные
        $isCurrent = ($num === $currentStep);
        $classes = ['awz-allxls-step'];
        if ($isCurrent) $classes[] = 'awz-allxls-step--active';
        if ($num < $currentStep) $classes[] = 'awz-allxls-step--done';
        if (!$hasProfile) $classes[] = 'awz-allxls-step--disabled';
        ?>
        <?php if ($hasProfile): ?>
            <a href="<?=$stepUrl($num)?>" class="<?=implode(' ', $classes)?> awz-allxls-step--link">
                <span class="awz-allxls-step__circle"><?=$num?></span>
                <span class="awz-allxls-step__label"><?=htmlspecialcharsbx($name)?></span>
            </a>
        <?php else: ?>
            <div class="<?=implode(' ', $classes)?>">
                <span class="awz-allxls-step__circle"><?=$num?></span>
                <span class="awz-allxls-step__label"><?=htmlspecialcharsbx($name)?></span>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>
</div>
