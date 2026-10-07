<?php

use GlpiPlugin\Mist\Connection;
use GlpiPlugin\Mist\RightDefinition;

include('../../../inc/includes.php');

Session::checkRight(RightDefinition::CONFIG, READ);

Html::header(Connection::getTypeName(2), '', \GlpiPlugin\Pgnsuite\Menu::SECTOR, 'mist', 'connection');
\GlpiPlugin\Pgnsuite\Menu::renderSubNav('mist', 'connection');
Search::show(Connection::class);
Html::footer();
