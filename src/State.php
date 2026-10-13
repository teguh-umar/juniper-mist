<?php

namespace GlpiPlugin\Mist;

/**
 * The ONLY definitions of match states, review reasons and match sources (hub §4: one enum,
 * one definition). Resolver, Device search options, Setup counts and tests read these.
 */
final class State
{
    public const LINKED        = 'linked';
    public const REVIEW        = 'review';
    public const SITE_UNMAPPED = 'site_unmapped';
    public const PENDING       = 'pending';
    public const TRASHED       = 'trashed';

    public const STATES = [self::LINKED, self::REVIEW, self::SITE_UNMAPPED, self::PENDING, self::TRASHED];

    public const R_SERIAL_MULTI   = 'serial_multi';
    public const R_MAC_MULTI      = 'mac_multi';
    public const R_OTHER_SOURCE   = 'other_source';
    public const R_NAME_IP        = 'name_ip_conflict';
    public const R_ITEMTYPE_UNSET = 'itemtype_unset';
    public const R_OTHER_ENTITY   = 'other_entity';
    public const R_WRONG_ITEMTYPE = 'wrong_itemtype';

    public const REASONS = [self::R_SERIAL_MULTI, self::R_MAC_MULTI, self::R_OTHER_SOURCE, self::R_NAME_IP, self::R_ITEMTYPE_UNSET, self::R_OTHER_ENTITY, self::R_WRONG_ITEMTYPE];

    public const S_CREATED = 'created';
    public const S_SERIAL  = 'serial';
    public const S_MAC     = 'mac';
    public const S_MANUAL  = 'manual';

    public const SOURCES = [self::S_CREATED, self::S_SERIAL, self::S_MAC, self::S_MANUAL];

    /** @return array<string, string> */
    public static function stateLabels(): array
    {
        return [
            self::LINKED        => __('Linked to a GLPI asset', 'mist'),
            self::REVIEW        => __('Needs review', 'mist'),
            self::SITE_UNMAPPED => __('Site not mapped', 'mist'),
            self::PENDING       => __('Pending (write failed)', 'mist'),
            self::TRASHED       => __('Asset in trash', 'mist'),
        ];
    }

    /** @return array<string, string> */
    public static function reasonLabels(): array
    {
        return [
            self::R_SERIAL_MULTI   => __('Serial matches several GLPI assets', 'mist'),
            self::R_MAC_MULTI      => __('MAC matches several GLPI assets', 'mist'),
            self::R_OTHER_SOURCE   => __('Asset is owned by another inventory source', 'mist'),
            self::R_NAME_IP        => __('A GLPI asset already has this name or IP', 'mist'),
            self::R_ITEMTYPE_UNSET => __('No GLPI asset type set for this device type', 'mist'),
            self::R_OTHER_ENTITY   => __('Asset is outside the entities of this connection', 'mist'),
            self::R_WRONG_ITEMTYPE => __('Linked asset is a different GLPI type than configured - use "Move to a different asset type" to fix', 'mist'),
        ];
    }
}
