<?php

use GlpiPlugin\Mist\Device;
use GlpiPlugin\Mist\RightDefinition;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::MONITORING, READ);

Html::header(Device::getTypeName(2), '', 'mist', 'device');
Search::show(Device::class);
Html::footer();
