<?php

use Glpi\Plugin\Hooks;
use GlpiPlugin\Prtg\Menu;

function plugin_init_prtg(): void
{
    global $PLUGIN_HOOKS;
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['prtg'] = 'config';
    $PLUGIN_HOOKS[Hooks::SECURED_CONFIGS]['prtg'] = ['api_key'];
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['prtg'] = 'css/prtg.css';
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['prtg'] = 'js/prtg.js';
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['prtg'] = ['tools' => [Menu::class]];
    $PLUGIN_HOOKS[Hooks::ITEM_ADD]['prtg'] = [ITILFollowup::class => 'plugin_prtg_followup_added'];
    $PLUGIN_HOOKS[Hooks::ITEM_PURGE]['prtg'] = [Ticket::class => 'plugin_prtg_ticket_purged'];
}

function plugin_version_prtg(): array
{
    return [
        'name' => 'PRTG',
        'version' => '1.0.11',
        'author' => 'Fran M.',
        'license' => 'GPL-3.0-or-later',
        'requirements' => ['glpi' => ['min' => '12.0.2', 'max' => '13.0.0'], 'php' => ['min' => '8.2']],
    ];
}
