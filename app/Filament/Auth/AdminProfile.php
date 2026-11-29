<?php

namespace App\Filament\Auth;

use Filament\Auth\Pages\EditProfile;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;

final class AdminProfile extends EditProfile
{
    public function save(): void
    {
        abort(403);
    }

    #[Unexposed]
    public function content(Schema $schema): Schema
    {
        return $schema->components(array_filter([$this->getMultiFactorAuthenticationContentComponent()]));
    }
}
