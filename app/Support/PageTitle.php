<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * EA-5 (U-01, WCAG 2.4.2): each page has its own title, "Fleet board | Dot.Central", so a person with several tabs or a screen
 * reader can tell where they are. A page may set its own with `<x-app-layout title="...">`; otherwise the route name decides.
 */
class PageTitle
{
    private const NAMES = [
        'dashboard' => 'Overview',
        'control-rooms.index' => 'Control rooms',
        'control-rooms.create' => 'New control room',
        'control-rooms.show' => 'Control room',
        'control-rooms.edit' => 'Edit control room',
        'control-rooms.admin' => 'Control room admin',
        'control-rooms.fleet' => 'Fleet board',
        'control-rooms.equipment.index' => 'Equipment ledger',
        'control-rooms.equipment.show' => 'Equipment',
        'control-rooms.shifts.index' => 'Shifts',
        'control-rooms.shifts.start' => 'Start a shift',
        'control-rooms.connection.edit' => 'Dot.Mines connection',
        'shifts.show' => 'Shift',
        'shifts.lineup' => 'Line-up',
        'shifts.production' => 'Production',
        'shifts.downtime' => 'Downtime',
        'shifts.hours' => 'Hours',
        'shifts.review' => 'Shift review',
        'alerts.index' => 'Alerts',
        'approvals.index' => 'Approvals',
        'audit.index' => 'Audit log',
        'exceptions.index' => 'Exceptions',
        'notifications.index' => 'Notifications',
        'quality.index' => 'Data quality',
        'health.index' => 'Health',
        'reports.index' => 'Reports',
        'agents.hub' => 'Agents',
        'agents.index' => 'Agents',
        'agents.chat' => 'Agent chat',
        'agent-knowledge.index' => 'Agent knowledge',
        'search' => 'Search',
        'cookies' => 'Cookie Policy',
        'policy.show' => 'Privacy Policy',
        'terms.show' => 'Terms of Service',
        'login' => 'Sign in',
        'password.request' => 'Reset your password',
        'profile.show' => 'Profile',
    ];

    public static function for(?string $routeName, ?string $explicit = null): string
    {
        $name = $explicit ?: (self::NAMES[(string) $routeName] ?? self::fromRouteName($routeName));

        return $name === '' ? 'Dot.Central' : $name.' | Dot.Central';
    }

    private static function fromRouteName(?string $routeName): string
    {
        if ($routeName === null || $routeName === '') {
            return '';
        }

        return Str::headline(str_replace(['.', '-'], ' ', Str::afterLast($routeName, '.') === 'index' ? Str::beforeLast($routeName, '.') : $routeName));
    }
}
