<?php

namespace App\Http\Controllers;

use App\Http\Responses\ApiResponse;
use App\Models\User;
use App\Modules\Identity\AdultEligibility;
use App\Modules\Identity\EligibilityPolicy;
use App\Modules\Identity\SignInWithGoogle;
use App\Modules\Identity\UserProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class AccountController
{
    public function google(Request $request, SignInWithGoogle $signIn): JsonResponse
    {
        $input = $request->validate(['id_token' => ['required', 'string', 'max:8192']]);

        return ApiResponse::success($signIn->execute($input['id_token']))->header('Cache-Control', 'no-store');
    }

    public function show(Request $request): JsonResponse
    {
        $user = $request->user()->load('profile');

        return ApiResponse::success([
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'profile' => ['display_name' => $user->profile?->display_name],
            ...$this->states($user),
        ])->header('Cache-Control', 'no-store');
    }

    public function status(Request $request): JsonResponse
    {
        $user = $request->user();

        return ApiResponse::success([
            ...$this->states($user),
            ...(config('messaging.realtime') && config('messaging.enabled') && $user->canAccessAdultFeatures()
                ? ['messaging_channel' => 'private-messaging.users.'.$user->id]
                : []),
        ])->header('Cache-Control', 'no-store');
    }

    public function onboarding(Request $request): JsonResponse
    {
        $profile = $request->user()->profile ?? new UserProfile;
        $missing = $profile->missingRequiredFields();

        return ApiResponse::success([
            'profile_complete' => $missing === [],
            'onboarding_status' => $request->user()->onboarding_status,
            'missing_required_fields' => $missing,
        ])->header('Cache-Control', 'no-store');
    }

    public function eligibility(Request $request): JsonResponse
    {
        return $this->eligibilityResponse($request->user());
    }

    public function declareEligibility(Request $request, AdultEligibility $eligibility): JsonResponse
    {
        $input = $request->validate([
            'is_at_least_18' => ['required', 'boolean:strict'],
            'policy_version' => ['required', 'string', 'max:32'],
        ]);

        return $this->eligibilityResponse($eligibility->declare($request->user(), $input['is_at_least_18'], $input['policy_version']));
    }

    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    private function states(User $user): array
    {
        return [
            'account_status' => $user->account_status,
            'onboarding_status' => $user->onboarding_status,
            'adult_eligibility_status' => $user->adultEligibilityStatus(),
            'can_access_adult_features' => $user->canAccessAdultFeatures(),
        ];
    }

    private function eligibilityResponse(User $user): JsonResponse
    {
        return ApiResponse::success([
            'status' => $user->adultEligibilityStatus(),
            'minimum_age' => AdultEligibility::MINIMUM_AGE,
            'can_access_adult_features' => $user->canAccessAdultFeatures(),
            'age_declaration' => $user->age_declaration ?? 'unknown',
            'verification_status' => EligibilityPolicy::verificationStatus($user),
            'declared_at' => $user->age_declared_at?->toISOString(),
            'accepted_policy_version' => $user->age_policy_version,
            'current_policy_version' => AdultEligibility::POLICY_VERSION,
            'capabilities' => EligibilityPolicy::capabilities($user),
        ])->header('Cache-Control', 'no-store');
    }
}
