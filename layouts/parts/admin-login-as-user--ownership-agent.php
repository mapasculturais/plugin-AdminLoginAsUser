<?php
/**
 * @var MapasCulturais\App $app
 * @var MapasCulturais\Themes\BaseV2\Theme $this
 */

use MapasCulturais\i;
?>
<button v-if="type == 'agent' && !entity.parent && global.auth.is('admin') && entity.userId && global.auth.user.id != entity.userId"
    type="button"
    class="button button-secondary button--sm"
    @click="loginAsAgent(entity)">
    <mc-icon name="arrow-up"></mc-icon>
    <?= i::__('logar') ?>
</button>
