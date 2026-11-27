<?php

namespace GlpiPlugin\Prtg;

use CommonGLPI;

/** Entry of the plugin in the Tools menu. */
final class Menu extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'PRTG';
    }

    public static function getMenuName()
    {
        return 'PRTG';
    }

    public static function getIcon()
    {
        return 'ti ti-heart-rate-monitor';
    }

    public static function canView(): bool
    {
        return Settings::canView();
    }

    public static function getMenuContent()
    {
        if (!Settings::canView()) {
            return false;
        }
        return [
            'title' => 'PRTG',
            'page' => '/plugins/prtg/monitor',
            'icon' => self::getIcon(),
            'links' => ['search' => '/plugins/prtg/monitor'],
        ];
    }
}
