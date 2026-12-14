<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name', 'email', 'password', 'phone', 'role_id', 'employee_id', 'is_active', 'session_minutes',
    ];

    protected $hidden = [
        'password', 'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function directPermissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class, 'permission_user');
    }

    /**
     * All effective permission keys (role + direct per-user grants).
     *
     * @return list<string>
     */
    public function allPermissionKeys(): array
    {
        $this->loadMissing(['role.permissions', 'directPermissions']);
        $roleKeys = $this->role?->permissions?->pluck('key')->all() ?? [];
        $directKeys = $this->directPermissions?->pluck('key')->all() ?? [];

        return array_values(array_unique(array_merge($roleKeys, $directKeys)));
    }

    public function hasPermission(string $key): bool
    {
        $this->loadMissing(['role.permissions', 'directPermissions']);
        if ($this->role?->name === 'super_admin') {
            return true;
        }

        return (bool) (
            $this->role?->permissions?->contains('key', $key)
            || $this->directPermissions?->contains('key', $key)
        );
    }

    /** بصمة الصلاحيات الفعلية (الدور + المباشرة) — لمفاتيح الكاش التي تعتمد على ما يراه المستخدم. */
    public function permissionFingerprint(): string
    {
        $keys = $this->allPermissionKeys();
        sort($keys);

        return md5(($this->role?->name ?? '').'|'.implode(',', $keys));
    }

    /** تفاصيل رواتب الأفراد (أسماء + مبالغ لكل موظف) — حساسة بصلاحيات الموارد البشرية لا المحاسبة وحدها. */
    public function canSeeSalaryDetails(): bool
    {
        return $this->hasPermission('hr.salaries')
            || $this->hasPermission('sensitive.view_salaries')
            || $this->hasPermission('hr.payroll_approve');
    }

    /**
     * Person-facing name for «من سجّل» / audit / attribution.
     * Never returns a bare role/permission title when a person identity exists.
     */
    public function displayName(): string
    {
        $this->loadMissing(['employee', 'role']);

        $employeeName = trim((string) ($this->employee?->name ?? ''));
        if ($employeeName !== '') {
            return $employeeName;
        }

        $stored = trim((string) $this->name);
        if ($stored !== '' && ! $this->nameLooksLikeRoleTitle($stored)) {
            return $stored;
        }

        $phone = trim((string) ($this->phone ?? ''));
        if ($phone !== '') {
            return $phone;
        }

        $email = trim((string) ($this->email ?? ''));
        if ($email !== '') {
            return $email;
        }

        return $stored !== '' ? $stored : 'مستخدم';
    }

    private function nameLooksLikeRoleTitle(string $name): bool
    {
        $norm = static function (string $s): string {
            $s = preg_replace('/\s+/u', '', $s) ?? $s;
            $s = preg_replace('/^ال/u', '', $s) ?? $s;

            return mb_strtolower($s);
        };

        $needle = $norm($name);
        if ($needle === '') {
            return false;
        }

        $candidates = array_filter([
            $this->role?->label,
            $this->role?->name,
            'مدير أعلى',
            'مدير النظام',
            'مدير تشغيل',
            'مدير التشغيل',
            'مبيعات',
            'مسؤول المبيعات',
            'أسطول',
            'مسؤول الأسطول',
            'صيانة',
            'مسؤول الصيانة',
            'حسابات',
            'المحاسب',
            'موارد بشرية',
            'مسؤول الموارد البشرية',
            'مشاهدة فقط',
            'المشاهد',
            'super_admin',
            'ops_manager',
            'sales',
            'fleet',
            'maintenance',
            'accounts',
            'hr',
            'viewer',
        ], static fn ($v) => is_string($v) && trim($v) !== '');

        foreach ($candidates as $candidate) {
            if ($norm((string) $candidate) === $needle) {
                return true;
            }
        }

        return false;
    }
}
