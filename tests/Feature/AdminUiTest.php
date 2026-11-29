<?php

namespace Tests\Feature;

use App\Filament\Pages\EligibilityReviews;
use App\Filament\Pages\Interests;
use App\Models\Administrator;
use App\Models\User;
use App\Modules\Admin\AdminTrends;
use App\Modules\Identity\AdultEligibility;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\IsolatedDatabaseTestCase;

final class AdminUiTest extends IsolatedDatabaseTestCase
{
    public function test_dashboard_uses_role_scoped_real_series_and_calendar_windows(): void
    {
        $analyst = $this->operator('analyst');
        $this->signIn($analyst);
        User::factory()->create(['created_at' => today()->subDays(6)->addHour()]);
        User::factory()->create(['created_at' => today()->subDays(7)->addHour()]);
        $series = app(AdminTrends::class)->series($analyst, 'registrations', 7);
        $this->assertCount(7, $series);
        $this->assertSame(1, $series[today()->subDays(6)->format('d M')]);
        $this->assertArrayNotHasKey(today()->subDays(7)->format('d M'), $series);
        $this->get('/admin')->assertOk()->assertSee('Activity trends')->assertSee('User registrations')
            ->assertDontSee('Moderation cases by status')->assertDontSee('Open moderation cases');
        $this->get('/admin/moderation-history')->assertForbidden();

        $this->signIn($this->operator('super'));
        $this->get('/admin')->assertOk()->assertSee('Open moderation cases')->assertSee('Reports by category');
        $this->get('/admin/roles-permissions')->assertOk()->assertSee('Voice note evidence')->assertSee('Read-only Analyst');
    }

    public function test_interest_filter_resets_pagination_and_preserves_existing_catalog(): void
    {
        $this->signIn($this->operator('platform'));
        foreach (range(1, 26) as $number) {
            DB::table('interests')->insert(['slug' => 'uifixture-'.$number, 'name' => sprintf('Ui fixture %02d', $number), 'active' => $number !== 26]);
        }
        $component = Livewire::test(Interests::class)->set('search', 'Ui fixture')
            ->assertSee('1–25 of 26 results')->assertDontSee('Ui fixture 26');
        $component->call('nextPage')->assertSee('Ui fixture 26')
            ->set('status', 'inactive')->assertSee('Ui fixture 26')->assertDontSee('Ui fixture 01');
        $this->assertDatabaseHas('interests', ['slug' => 'books', 'active' => true]);
        Livewire::test(Interests::class)->callAction(TestAction::make('createInterest'), [])
            ->assertHasActionErrors(['slug' => 'required', 'name' => 'required']);
    }

    public function test_case_workspace_renders_metadata_and_denies_a_declared_conflict(): void
    {
        $reporter = User::factory()->create();
        $target = User::factory()->create();
        $operator = $this->operator('safety');
        $report = DB::table('user_reports')->insertGetId(['reporter_id' => $reporter->id, 'target_id' => $target->id, 'reason' => 'harassment']);
        $case = DB::table('moderation_cases')->insertGetId(['source' => 'user_reports', 'report_id' => $report, 'type' => 'account',
            'priority' => 'critical', 'category' => 'harassment', 'status' => 'under_review', 'assigned_id' => $operator->id]);
        $this->signIn($operator);
        $path = '/admin/moderation/cases/'.$case;
        $this->get($path)->assertOk()->assertSee('Case #'.$case)->assertSee('Critical')->assertSee('Request evidence')
            ->assertDontSee($reporter->email)->assertDontSee($target->email);
        $this->get('/admin/moderation/cases/invalid')->assertNotFound();
        DB::table('moderation_conflicts')->insert(['case_id' => $case, 'administrator_id' => $operator->id]);
        $this->get($path)->assertForbidden();
    }

    public function test_waiting_age_declarations_are_visible_and_can_enter_the_existing_case_workflow(): void
    {
        $operator = $this->operator('super');
        $owner = User::factory()->create();
        $ownAccount = User::factory()->create(['email' => $operator->email]);
        $policy = app(AdultEligibility::class);
        $policy->declare($owner, true, AdultEligibility::POLICY_VERSION);
        $policy->declare($ownAccount, true, AdultEligibility::POLICY_VERSION);

        $this->signIn($this->operator('analyst'));
        $this->get('/admin/eligibility-reviews')->assertForbidden();

        $this->signIn($operator);
        $this->get('/admin/eligibility-reviews')->assertOk()
            ->assertSee('Declarations awaiting a case')->assertSee('Open review case')
            ->assertDontSee($owner->email);
        $component = Livewire::test(EligibilityReviews::class);
        $pending = $component->instance()->getAdminData()['pendingDeclarations'];
        $this->assertSame([$owner->id, $ownAccount->id], $pending['rows']->pluck(0)->all());
        $this->assertSame($ownAccount->id, $pending['hideOwnAction']);
        $component->callAction(TestAction::make('reviewDeclaration')->arguments(['record' => $owner->id]))
            ->assertHasNoActionErrors();
        $this->assertSame([$ownAccount->id], $component->instance()->getAdminData()['pendingDeclarations']['rows']->pluck(0)->all());
        $this->assertDatabaseHas('moderation_cases', ['source' => 'eligibility', 'assigned_id' => $operator->id]);
        $this->assertSame('review_required', $owner->fresh()->adultEligibilityStatus());
    }

    private function operator(string $role): Administrator
    {
        $admin = new Administrator;
        $admin->forceFill(['name' => 'UI operator', 'email' => Str::uuid().'@example.test', 'password' => Str::random(32), 'role' => $role,
            'session_version' => 1, 'active' => true])->save();

        return $admin;
    }

    private function signIn(Administrator $operator): void
    {
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($operator, 'admin')->withSession(['admin.fingerprint' => $operator->sessionFingerprint()]);
    }
}
