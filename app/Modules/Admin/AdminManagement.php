<?php

namespace App\Modules\Admin;

use App\Models\Administrator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

final class AdminManagement
{
    public function __construct(private AdminAudit $audit) {}

    public function provision(string $name, string $email, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $confirmation, AdminRole $role): Administrator
    {
        return DB::transaction(function () use ($name, $email, $password, $confirmation, $role): Administrator {
            $this->lock();
            $input = Validator::make([
                'name' => trim($name), 'email' => strtolower(trim($email)), 'password' => $password, 'password_confirmation' => $confirmation,
            ], [
                'name' => ['required', 'string', 'max:100'],
                'email' => ['required', 'email:rfc', 'max:255', 'unique:administrators,email'],
                'password' => ['required', 'confirmed', 'max:64', Password::min(16)->mixedCase()->numbers()->symbols()],
            ])->validate();
            if (strlen($password) > 72) {
                throw ValidationException::withMessages(['password' => 'The password must be at most 72 bytes.']);
            }
            if (! Administrator::query()->exists() && $role !== AdminRole::Super) {
                throw ValidationException::withMessages(['role' => 'The first administrator must be a Super Administrator.']);
            }
            $admin = new Administrator;
            $admin->forceFill([...$input, 'role' => $role->value])->save();
            $this->audit->record(null, 'administrator.provision', 'administrator', $admin->id);

            return $admin;
        }, attempts: 3);
    }

    public function change(Administrator $actor, int $id, AdminRole $role, bool $active): void
    {
        DB::transaction(function () use ($actor, $id, $role, $active): void {
            $this->lock();
            $current = Administrator::query()->lockForUpdate()->findOrFail($actor->id);
            abort_unless($current->allows('administrators'), 403);
            $target = Administrator::query()->lockForUpdate()->findOrFail($id);
            abort_if($target->id === $current->id, 403);
            if ($target->active && $target->role === AdminRole::Super->value && (! $active || $role !== AdminRole::Super)) {
                $count = Administrator::query()->where('role', AdminRole::Super->value)->where('active', true)->count();
                if ($count === 1) {
                    throw ValidationException::withMessages(['role' => 'At least one active Super Administrator is required.']);
                }
            }
            $target->forceFill(['role' => $role->value, 'active' => $active]);
            if (! $target->isDirty()) {
                return;
            }
            $roleChanged = $target->isDirty('role');
            $activeChanged = $target->isDirty('active');
            $target->session_version++;
            $target->save();
            if ($roleChanged) {
                $this->audit->record($current, 'administrator.role_changed', 'administrator', $id, $role->value);
            }
            if ($activeChanged) {
                $this->audit->record($current, $active ? 'administrator.reinstated' : 'administrator.suspended', 'administrator', $id);
            }
        }, attempts: 3);
    }

    private function lock(): void
    {
        DB::table('administrator_access_lock')->where('id', 1)->lockForUpdate()->firstOrFail();
    }
}
