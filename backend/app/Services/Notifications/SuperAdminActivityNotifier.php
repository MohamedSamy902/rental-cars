<?php

namespace App\Services\Notifications;

use App\Models\User;
use Throwable;

class SuperAdminActivityNotifier
{
    public function __construct(private readonly NotificationDispatchService $notifications) {}

    public function actorIsSuperAdmin(?int $actorId): bool
    {
        if (! $actorId) {
            return false;
        }

        $actor = User::query()->with('role')->find($actorId);

        return $actor?->role?->name === 'super_admin';
    }

    /**
     * إشعار فوري لكل سوبر أدمن نشط، ما عدا من نفّذ العملية.
     */
    public function notify(?int $actorId, string $title, string $body, ?string $linkType = null, ?int $linkId = null): void
    {
        try {
            $recipients = User::query()
                ->where('is_active', true)
                ->whereHas('role', fn ($role) => $role->where('name', 'super_admin'))
                ->when($actorId, fn ($query) => $query->where('id', '!=', $actorId))
                ->get();

            foreach ($recipients as $user) {
                $this->notifications->notify($user, $title, $body, $linkType, $linkId);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function money(int $amount): string
    {
        return number_format($amount, 0, '.', ',').' ج.م';
    }

    public function actorLabel(?int $actorId): string
    {
        if (! $actorId) {
            return 'مستخدم غير معروف';
        }

        $actor = User::query()->with(['role', 'employee'])->find($actorId);
        if (! $actor) {
            return 'مستخدم غير معروف';
        }

        $role = trim((string) ($actor->role?->label ?: $actor->role?->name ?: ''));
        $name = $actor->displayName();

        return $role !== '' ? $role.' ('.$name.')' : $name;
    }
}
