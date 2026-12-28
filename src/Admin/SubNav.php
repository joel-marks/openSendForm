<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

/**
 * The pages of the System tab, the only section with a left sub-navigation. The
 * menu and the routes of the status pages are built from this list.
 *
 * A key is the page's address under /admin. The addresses are older than the tab:
 * do not change them, because an upgrade that is running depends on them.
 */
final class SubNav
{
    public const LABEL = 'System';

    /** @var array<string, array<string, array{label: string, icon: string}>> */
    public const GROUPS = [
        'Health' => [
            'status/environment'     => ['label' => 'Environment', 'icon' => 'monitor'],
            'status/database'        => ['label' => 'Database', 'icon' => 'database'],
            'status/security'        => ['label' => 'Security', 'icon' => 'shield'],
            'status/monitoring'      => ['label' => 'Monitoring', 'icon' => 'activity'],
            'status/scheduled-tasks' => ['label' => 'Scheduled tasks', 'icon' => 'clock'],
        ],
        'Email' => [
            'email/settings'       => ['label' => 'Email settings', 'icon' => 'mail'],
            'email/deliverability' => ['label' => 'Deliverability', 'icon' => 'shield-check'],
        ],
        'Version' => [
            'status/updates' => ['label' => 'Updates', 'icon' => 'rotate-ccw'],
            'status/upgrade' => ['label' => 'Upgrade', 'icon' => 'download'],
        ],
    ];

    /** @return array<string, array{label: string, icon: string}> */
    public static function pages(): array
    {
        return array_merge(...array_values(self::GROUPS));
    }

    public static function url(string $page): string
    {
        return '/admin/' . $page;
    }
}
