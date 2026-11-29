<?php

namespace Tests\Feature;

use App\Filament\Auth\AdminLogin;
use App\Filament\Pages\Communities;
use App\Filament\Pages\Users;
use App\Models\Administrator;
use App\Models\User;
use App\Modules\Admin\AdminCatalog;
use App\Modules\Admin\AdminManagement;
use App\Modules\Admin\AdminRole;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\IsolatedDatabaseTestCase;

final class AdminPanelTest extends IsolatedDatabaseTestCase
{
    public function test_login_renders_authenticates_and_rotates_the_session(): void
    {
        $admin = $this->administrator(AdminRole::Analyst, 'Correct-Passphrase-45!');
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertSee('GistKora Admin')->assertSee('Sign in');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $component = Livewire::test(AdminLogin::class);
        $oldSession = session()->getId();
        $component->fillForm(['email' => $admin->email, 'password' => 'Correct-Passphrase-45!'])->call('authenticate')->assertHasNoErrors();
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->assertNotSame($oldSession, session()->getId());
        $this->assertSame($admin->sessionFingerprint(), session('admin.fingerprint'));
        $this->get('/admin')->assertOk()->assertSee('Registered accounts')->assertDontSee('Reports overview');
        $this->post('/admin/logout')->assertRedirect();
        $this->assertGuest('admin');
    }

    public function test_invalid_credentials_are_throttled_and_mobile_sessions_do_not_authenticate(): void
    {
        $admin = $this->administrator(AdminRole::Analyst, 'Correct-Passphrase-45!');
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $login = Livewire::test(AdminLogin::class)->fillForm(['email' => $admin->email, 'password' => 'wrong']);
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $login->call('authenticate')->assertHasErrors('data.email');
        }
        $login->fillForm(['email' => $admin->email, 'password' => 'Correct-Passphrase-45!'])
            ->call('authenticate')->assertNotified();
        $this->assertGuest('admin');
        $user = User::factory()->create();
        $this->actingAs($user, 'web')->get('/admin')->assertRedirect('/admin/login');
        $this->withHeader('Authorization', 'Bearer '.$user->createToken('fixture')->plainTextToken)
            ->get('/admin/users')->assertRedirect('/admin/login');
    }

    public function test_least_privilege_filters_and_secrets(): void
    {
        $analyst = $this->administrator(AdminRole::Analyst);
        $this->signIn($analyst);
        $active = User::factory()->create(['email' => 'secret-mobile@example.test']);
        $active->profile()->create(['username' => 'profile_fixture', 'display_name' => 'Limited fixture']);
        User::factory()->create(['account_status' => 'suspended']);
        $this->get('/admin')->assertOk()->assertSee('Active account status');
        foreach (['users', 'communities', 'system-health', 'operations-flags', 'eligibility-overview', 'reports-overview', 'audit-logs', 'administrators'] as $path) {
            $this->get('/admin/'.$path)->assertForbidden();
        }
        $support = $this->administrator(AdminRole::Support);
        $this->signIn($support);
        $this->get('/admin/users')->assertOk()->assertSee('Limited fixture')->assertDontSee($active->email)->assertDontSee($active->password);
        Livewire::test(Users::class)->set('status', 'suspended')->assertDontSee('Limited fixture')
            ->set('status', 'active')->set('search', (string) $active->id)->assertSee('Limited fixture');
        $this->get('/admin/eligibility-overview')->assertForbidden();
        $safety = $this->administrator(AdminRole::Safety);
        $this->signIn($safety);
        $this->get('/admin/eligibility-overview')->assertOk()->assertSee('Self-declared adult')->assertSee('Verified adult status');
        $this->get('/admin/reports-overview')->assertOk()->assertSee('Queue and type');
        $this->get('/admin/users')->assertForbidden();
        $platform = $this->administrator(AdminRole::Platform);
        $this->signIn($platform);
        config(['services.google.client_ids' => ['test-secret-identifier'], 'reverb.apps.apps.0.key' => 'test-secret-reverb']);
        $this->get('/admin/system-health')->assertOk()->assertSee('live sign-in unverified')->assertDontSee('test-secret-identifier')->assertDontSee('test-secret-reverb');
        $this->get('/admin/operations-flags')->assertOk()->assertSee('Private voice notes')->assertSee('Disabled')->assertDontSee('Enable feature');
    }

    public function test_access_changes_prevent_self_escalation_and_revoke_old_sessions(): void
    {
        $management = app(AdminManagement::class);
        $super = $this->administrator(AdminRole::Super);
        $peer = $this->administrator(AdminRole::Platform);
        foreach ([[$peer, $peer->id], [$super, $super->id]] as [$actor, $target]) {
            try {
                $management->change($actor, $target, AdminRole::Super, false);
                $this->fail('Forbidden role change succeeded.');
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode());
            }
        }
        $this->assertSame(1, Administrator::query()->where('active', true)->where('role', 'super')->count());
        $this->signIn($peer);
        $management->change($super, $peer->id, AdminRole::Analyst, false);
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => $super->id, 'target_id' => $peer->id, 'action' => 'administrator.suspended']);
        $this->signIn($peer->fresh());
        $this->get('/admin')->assertForbidden();
        $this->signIn($peer);
        $management->change($super, $peer->id, AdminRole::Analyst, true);
        $this->actingAs($peer->fresh(), 'admin')->get('/admin')->assertForbidden();
    }

    public function test_provisioning_requires_a_super_admin_first_and_a_confirmed_unique_password(): void
    {
        $service = app(AdminManagement::class);
        $password = 'Provision-Fixture-17!'.Str::random(8);
        foreach ([[AdminRole::Analyst, $password, 'role'], [AdminRole::Super, 'different', 'password']] as [$role, $confirmation, $error]) {
            try {
                $service->provision('Fixture', 'fixture@example.test', $password, $confirmation, $role);
                $this->fail('Invalid provisioning succeeded.');
            } catch (ValidationException $e) {
                $this->assertArrayHasKey($error, $e->errors());
            }
        }
        $admin = $service->provision('Fixture', 'fixture@example.test', $password, $password, AdminRole::Super);
        $this->assertTrue(Hash::check($password, $admin->password));
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => null, 'target_id' => $admin->id, 'action' => 'administrator.provision']);
        try {
            $service->provision('Fixture', 'FIXTURE@example.test', $password, $password, AdminRole::Super);
            $this->fail('Duplicate provisioning succeeded.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->errors());
        }
    }

    public function test_community_actions_and_interest_lifecycle_are_audited(): void
    {
        $catalog = app(AdminCatalog::class);
        $platform = $this->administrator(AdminRole::Platform);
        $analyst = $this->administrator(AdminRole::Analyst);
        $owner = User::factory()->create();
        $first = $this->community($owner);
        $second = $this->community($owner);
        try {
            $catalog->community($analyst, $first, 'approve', 'Reviewed');
            $this->fail('Unauthorized approval succeeded.');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
        $this->signIn($platform);
        $this->get('/admin/communities')->assertOk()->assertSee('Active members');
        Livewire::test(Communities::class)->callAction(TestAction::make('review')->arguments(['record' => $first]), ['decision' => 'approve'])
            ->assertHasNoActionErrors();
        $this->assertDatabaseHas('communities', ['id' => $first, 'status' => 'active']);
        $this->assertDatabaseHas('community_rooms', ['community_id' => $first, 'slug' => 'general']);
        try {
            $catalog->community($platform, $second, 'reject', '');
            $this->fail('Rejection without reason succeeded.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reason', $e->errors());
        }
        $catalog->community($platform, $second, 'reject', 'Insufficient information');
        $this->assertDatabaseHas('communities', ['id' => $second, 'status' => 'rejected']);
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => $platform->id, 'target_id' => $first, 'action' => 'community.approve']);
        $this->get('/admin/interests')->assertOk()->assertSee('Dating preferences');
        $catalog->interest($platform, null, 'Board games', true, 'board-games');
        $interest = DB::table('interests')->where('slug', 'board-games')->value('id');
        $profile = $owner->profile()->create([]);
        $profile->interests()->attach($interest);
        $catalog->interest($platform, $interest, 'Tabletop games', false);
        $this->assertDatabaseHas('profile_interest', ['user_profile_id' => $profile->id, 'interest_id' => $interest]);
        $this->assertDatabaseHas('administrator_audits', ['administrator_id' => $platform->id, 'target_id' => $interest, 'action' => 'interest.updated']);
        $this->get('/admin/audit-logs')->assertForbidden();
        $this->signIn($this->administrator(AdminRole::Super));
        $this->get('/admin/audit-logs')->assertOk()->assertSee('Community approve');
        $this->post('/admin/audit-logs')->assertMethodNotAllowed();
    }

    private function community(User $owner): int
    {
        return DB::table('communities')->insertGetId([
            'name' => 'Review fixture', 'slug' => (string) Str::uuid(), 'description' => 'Community description',
            'owner_id' => $owner->id, 'status' => 'pending',
        ]);
    }

    private function administrator(AdminRole $role, ?string $password = null): Administrator
    {
        $admin = new Administrator;
        $admin->forceFill(['name' => 'Disposable fixture', 'email' => Str::uuid().'@example.test', 'role' => $role->value,
            'password' => Hash::make($password ?? Str::random(40)), 'active' => true, 'session_version' => 1])->save();

        return $admin;
    }

    private function signIn(Administrator $admin): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($admin, 'admin')->withSession(['admin.fingerprint' => $admin->sessionFingerprint()]);
    }
}
