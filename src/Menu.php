<?php

namespace GlpiPlugin\Mist;

use Session;

/**
 * Mist's entry in the shared suite sidebar menu (hub §5, lib/pgnsuite/Menu.php, ICT Tools, order 70).
 * No Setup entry: settings live in Setup > General > (suite tab).
 */
class Menu
{
    /** The Licences page (menu option 'license'); the dashboard cards link to it. */
    public const LICENSE_PAGE = '/plugins/mist/front/license.php';

    /** Provider for \GlpiPlugin\Pgnsuite\Menu::HOOK; null hides the entry. */
    public static function entry(): ?array
    {
        if (!Session::haveRight(RightDefinition::MONITORING, READ)) {
            return null;
        }
        return [
            'title'   => 'Juniper Mist',
            'icon'    => 'ti ti-wifi',
            'page'    => Device::getSearchURL(false),
            'order'   => 70,
            'options' => [
                'device' => [
                    'title'          => Device::getTypeName(2),
                    'page'           => Device::getSearchURL(false),
                    'icon'           => Device::getIcon(),
                    'links'          => ['search' => Device::getSearchURL(false)],
                    'lists_itemtype' => Device::class,
                ],
                'connection' => [
                    'title'          => Connection::getTypeName(2),
                    'page'           => Connection::getSearchURL(false),
                    'icon'           => Connection::getIcon(),
                    'links'          => ['search' => Connection::getSearchURL(false)],
                    'lists_itemtype' => Connection::class,
                ],
                'license' => [
                    'title'          => __('Licences', 'mist'),
                    'page'           => self::LICENSE_PAGE,
                    'icon'           => 'ti ti-license',
                    'links'          => [],
                ],
            ],
        ];
    }
}
