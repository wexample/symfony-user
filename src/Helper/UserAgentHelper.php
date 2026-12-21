<?php

namespace Wexample\SymfonyUser\Helper;

/**
 * A user agent read as its holder would name the device: its browser on its
 * system — "Firefox on Linux" —, enough to tell two of their devices apart.
 */
final class UserAgentHelper
{
    // Ordered: Edge and Opera say Chrome too, Chrome says Safari.
    private const array BROWSERS = [
        'Edg/' => 'Edge',
        'OPR/' => 'Opera',
        'Firefox/' => 'Firefox',
        'Chrome/' => 'Chrome',
        'Safari/' => 'Safari',
    ];

    // Ordered: Android says Linux, iOS says Mac OS X.
    private const array SYSTEMS = [
        'Android' => 'Android',
        'iPhone' => 'iPhone',
        'iPad' => 'iPad',
        'Windows' => 'Windows',
        'Mac OS X' => 'macOS',
        'CrOS' => 'ChromeOS',
        'Linux' => 'Linux',
    ];

    public static function describe(?string $userAgent): string
    {
        $browser = self::find((string) $userAgent, self::BROWSERS);
        $system = self::find((string) $userAgent, self::SYSTEMS);

        return match (true) {
            $browser && $system => $browser . ' on ' . $system,
            default => $browser ?? $system ?? 'Device',
        };
    }

    /**
     * @param array<string, string> $names
     */
    private static function find(string $userAgent, array $names): ?string
    {
        foreach ($names as $marker => $name) {
            if (str_contains($userAgent, $marker)) {
                return $name;
            }
        }

        return null;
    }
}
