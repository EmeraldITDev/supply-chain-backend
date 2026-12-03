<?php

namespace App\Support;

use App\Models\SystemSetting;
use App\Models\User;

class PoWorkflowNotificationSettings
{
    private const CATEGORY = 'po_workflow_notifications';
    private const KEY = 'copy_recipients';

    public static function canManage(?User $user): bool
    {
        return $user !== null && in_array($user->scmRole(), [
            'admin',
            'supply_chain_director',
            'supply_chain',
            'procurement_manager',
        ], true);
    }

    /** @return list<string> */
    public static function recipients(): array
    {
        $value = SystemSetting::query()
            ->where('category', self::CATEGORY)
            ->where('key', self::KEY)
            ->value('value');

        $decoded = is_string($value) ? json_decode($value, true) : null;
        return self::normalize(is_array($decoded) ? $decoded : []);
    }

    /** @param array<mixed> $emails
     *  @return list<string>
     */
    public static function save(array $emails): array
    {
        $normalized = self::normalize($emails);

        SystemSetting::query()->updateOrCreate(
            ['category' => self::CATEGORY, 'key' => self::KEY],
            ['value' => json_encode($normalized, JSON_THROW_ON_ERROR)],
        );

        return $normalized;
    }

    /** @param array<mixed> $emails
     *  @return list<string>
     */
    private static function normalize(array $emails): array
    {
        $normalized = [];
        foreach ($emails as $email) {
            if (! is_string($email)) {
                continue;
            }

            $email = strtolower(trim($email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $normalized[$email] = $email;
            }
        }

        return array_values($normalized);
    }
}
