<?php

namespace App\Modules\Identity;

use App\Models\User;
use Illuminate\Database\Query\Builder;

final class EligibilityPolicy
{
    public static function restrictedByAge(User $user): bool
    {
        return $user->age_declaration === 'underage' || $user->adultEligibilityStatus() === 'rejected';
    }

    public static function canUseAccount(User $user): bool
    {
        return $user->isActive() && ! self::restrictedByAge($user);
    }

    public static function verificationStatus(User $user): string
    {
        if (self::restrictedByAge($user)) {
            return 'unverified';
        }

        return match ($user->adultEligibilityStatus()) {
            'verified' => 'verified_adult',
            'review_required' => 'review_required',
            default => 'unverified',
        };
    }

    public static function canAccessAdultFeatures(User $user): bool
    {
        return self::canUseAccount($user) && (
            $user->adultEligibilityStatus() === 'verified'
            || ($user->age_declaration === 'self_declared_adult'
                && $user->age_policy_version === AdultEligibility::POLICY_VERSION
                && $user->age_declared_at !== null)
        );
    }

    public static function filterAdultAccounts(Builder $query, string $table = 'users'): Builder
    {
        return $query->where($table.'.account_status', 'active')
            ->where($table.'.age_declaration', '<>', 'underage')
            ->whereNotIn($table.'.adult_eligibility_status', ['rejected', 'ineligible'])
            ->where(fn (Builder $accounts) => $accounts
                ->where($table.'.adult_eligibility_status', 'verified')
                ->orWhere(fn (Builder $declared) => $declared
                    ->where($table.'.age_declaration', 'self_declared_adult')
                    ->where($table.'.age_policy_version', AdultEligibility::POLICY_VERSION)
                    ->whereNotNull($table.'.age_declared_at')));
    }

    public static function capabilities(User $user): array
    {
        return [
            'complete_profile' => self::canUseAccount($user),
            'prepare_dating_draft' => self::canUseAccount($user),
            'dating_participation' => self::canAccessAdultFeatures($user),
            'adult_social' => self::canAccessAdultFeatures($user),
            'dating_discovery' => config('dating.discovery_enabled') && self::canAccessAdultFeatures($user),
            'adult_matching' => config('dating.matching_enabled') && self::canAccessAdultFeatures($user),
            'in_app_notifications' => config('communications.notifications_enabled') && self::canAccessAdultFeatures($user),
            'background_push' => config('communications.notifications_enabled') && config('communications.push_enabled') && self::canAccessAdultFeatures($user),
            'private_chat' => config('messaging.enabled') && self::canAccessAdultFeatures($user),
            'report_users' => $user->isActive(),
            'manage_blocks' => $user->isActive(),
        ];
    }
}
