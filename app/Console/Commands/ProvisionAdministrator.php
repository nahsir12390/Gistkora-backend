<?php

namespace App\Console\Commands;

use App\Modules\Admin\AdminManagement;
use App\Modules\Admin\AdminRole;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

final class ProvisionAdministrator extends Command
{
    protected $signature = 'admin:provision';

    protected $description = 'Interactively provision a dedicated administrator';

    public function handle(AdminManagement $management): int
    {
        if (! $this->input->isInteractive()) {
            $this->error('Provisioning requires an interactive terminal.');

            return self::FAILURE;
        }
        $name = (string) $this->ask('Administrator name');
        $email = (string) $this->ask('Administrator email');
        $role = AdminRole::from($this->choice('Explicit role', array_column(AdminRole::cases(), 'value')));
        $password = (string) $this->secret('Password', fallback: false);
        $confirmation = (string) $this->secret('Confirm password', fallback: false);
        try {
            $management->provision($name, $email, $password, $confirmation, $role);
        } catch (ValidationException $problem) {
            $this->error($problem->validator->errors()->first());

            return self::FAILURE;
        }
        $this->info('Administrator provisioned.');

        return self::SUCCESS;
    }
}
