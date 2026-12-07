<?php

namespace App\Enums;

/**
 * Who may open the instance to other people — a deployment setting
 * (TASKR_INSTANCE_MODE), never a workspace's choice.
 *
 * - Private (the shipped default): no public sign-up once the instance has
 *   an account, accounts are created through workspace invitations only,
 *   and only instance administrators may create workspaces.
 * - Public: anyone signs up and gets a workspace, any account may create
 *   workspaces.
 *
 * An unknown or missing value closes the instance: in doubt, private.
 */
enum InstanceMode: string
{
    case Private = 'private';
    case Public = 'public';

    public static function current(): self
    {
        $configured = strtolower(trim((string) config('taskr.instance_mode')));

        return self::tryFrom($configured) ?? self::Private;
    }

    public function isPrivate(): bool
    {
        return $this === self::Private;
    }
}
