<?php

namespace GlpiPlugin\Mist;

/**
 * Single source of truth for the plugin's profile rights.
 *
 * | right                  | mask          | gates                                            |
 * |------------------------|---------------|--------------------------------------------------|
 * | plugin_mist_config     | READ | UPDATE | Setup section; Devices actions (pin, apply, retry) |
 * | plugin_mist_monitoring | READ          | Devices list/form (read-only), Monitoring (Plan 2) |
 */
final class RightDefinition
{
    public const CONFIG     = 'plugin_mist_config';
    public const MONITORING = 'plugin_mist_monitoring';

    /** right name => allowed mask */
    public const ALL = [
        self::CONFIG     => READ | UPDATE,
        self::MONITORING => READ,
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    /** @return array<int, string> column labels for Profile::displayRightsChoiceMatrix */
    public static function rightsMatrix(string $name): array
    {
        return match ($name) {
            self::CONFIG     => [READ => __('Read'), UPDATE => __('Update')],
            self::MONITORING => [READ => __('Read')],
            default          => [],
        };
    }
}
