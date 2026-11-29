<?php

namespace App\Providers;

use App\Filament\Auth\AdminLogin;
use App\Filament\Auth\AdminProfile;
use App\Filament\LocalAvatar;
use App\Http\Controllers\ModerationAudioController;
use App\Http\Middleware\ValidateAdminSession;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\Http\Middleware\EnsureMultiFactorAuthenticationIsEnabled;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

final class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->brandName('GistKora Admin')
            ->colors(['primary' => Color::hex(config('admin-ui.accent'))])
            ->defaultAvatarProvider(LocalAvatar::class)
            ->sidebarWidth('13.5rem')
            ->collapsedSidebarWidth('4rem')
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups(['Overview', 'Platform management', 'Safety and moderation', 'Administration', 'Operations'])
            ->renderHook(PanelsRenderHook::STYLES_AFTER, fn () => view('admin.theme'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => view('admin.operator'))
            ->authGuard('admin')
            ->login(AdminLogin::class)
            ->profile(AdminProfile::class)
            ->multiFactorAuthentication(AppAuthentication::make(), isRequired: fn (): bool => app()->isProduction())
            ->authenticatedRoutes(function (): void {
                Route::middleware(app()->isProduction() ? ['signed', EnsureMultiFactorAuthenticationIsEnabled::class] : ['signed'])
                    ->where(['case' => '[1-9][0-9]{0,17}'])->group(function (): void {
                        Route::get('/moderation/{case}/audio', ModerationAudioController::class)->name('moderation.audio');
                        Route::get('/moderation/{case}/evidence', [ModerationAudioController::class, 'summary'])->name('moderation.evidence');
                        Route::get('/moderation/{case}/evidence/images/{image}', [ModerationAudioController::class, 'image'])
                            ->where('image', '[1-9][0-9]{0,17}')->name('moderation.image');
                    });
            })
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->middleware([
                EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class,
                ShareErrorsFromSession::class, ValidateCsrfToken::class,
                SubstituteBindings::class, DisableBladeIconComponents::class, DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([Authenticate::class, ValidateAdminSession::class], isPersistent: true);
    }
}
