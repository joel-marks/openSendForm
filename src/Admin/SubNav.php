<?php

declare(strict_types=1);

namespace OpenSendForm\Admin;

/**
 * The pages inside the top-level sections that have a left sub-navigation
 * (Status and Email only). The routes and the menu are both built from this
 * list. A page's address is /admin/{section}/{slug}.
 */
final class SubNav
{
    /** @var array<string, array{label: string, pages: array<string, array{label: string, icon: string}>}> */
    public const SECTIONS = [
        'email' => [
            'label' => 'Email',
            'pages' => [
                'settings'       => ['label' => 'Settings', 'icon' => 'mail'],
                'deliverability' => ['label' => 'Deliverability', 'icon' => 'shield-check'],
            ],
        ],
        'status' => [
            'label' => 'Status',
            'pages' => [
                'environment'     => ['label' => 'Environment', 'icon' => 'monitor'],
                'security'        => ['label' => 'Security', 'icon' => 'shield'],
                'mail'            => ['label' => 'Mail', 'icon' => 'mail'],
                'database'        => ['label' => 'Database', 'icon' => 'database'],
                'updates'         => ['label' => 'Updates', 'icon' => 'rotate-ccw'],
                'upgrade'         => ['label' => 'Upgrade', 'icon' => 'download'],
                'monitoring'      => ['label' => 'Monitoring', 'icon' => 'activity'],
                'scheduled-tasks' => ['label' => 'Scheduled tasks', 'icon' => 'clock'],
            ],
        ],
    ];

    public static function url(string $section, string $slug): string
    {
        return '/admin/' . $section . '/' . $slug;
    }
}
