<?php

namespace App\Support;

/**
 * Reads the version of our own WordPress plugin from its /health payload: our entry in
 * the payload's plugin list. Works with and without the {success, data} envelope.
 */
class LsmPluginVersion
{
    public const PLUGIN_NAME = 'Landeseiten Maintenance';

    public static function fromHealth(mixed $payload): ?string
    {
        if (!is_array($payload)) {
            return null;
        }

        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;
        $list = $data['plugins']['list'] ?? null;
        if (!is_array($list)) {
            return null;
        }

        foreach ($list as $plugin) {
            if (is_array($plugin) && ($plugin['name'] ?? null) === self::PLUGIN_NAME) {
                $version = $plugin['version'] ?? null;

                return is_string($version) && preg_match('/^[0-9][0-9A-Za-z.\-+]{0,19}$/', $version) ? $version : null;
            }
        }

        return null;
    }
}
