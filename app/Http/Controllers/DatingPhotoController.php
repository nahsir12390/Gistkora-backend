<?php

namespace App\Http\Controllers;

use App\Modules\Dating\DatingDiscovery;
use App\Modules\Dating\DatingInteractionLists;
use App\Modules\Dating\DatingProfile;
use App\Modules\Dating\ManageDating;
use App\Modules\Profiles\NormalizeProfilePhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DatingPhotoController
{
    public function upload(Request $request, ManageDating $dating, NormalizeProfilePhoto $normalizer): Response
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048']]);
        $photo = $normalizer->encode($request->file('photo'));
        $dating->update($request->user(), function (DatingProfile $profile) use ($photo): void {
            $profile->forceFill(['main_photo_revision' => null, 'main_photo_grant' => null])->save();
            DB::table('dating_photos')->updateOrInsert(['dating_profile_id' => $profile->id], ['encoded_photo' => base64_encode($photo['contents'])]);
        });

        return response()->noContent();
    }

    public function delete(Request $request, ManageDating $dating): Response
    {
        $dating->update($request->user(), fn (DatingProfile $profile) => DB::table('dating_photos')->where('dating_profile_id', $profile->id)->delete());

        return response()->noContent();
    }

    public function own(Request $request): Response
    {
        return $this->image(DB::table('dating_photos')
            ->join('dating_profiles', 'dating_profiles.id', '=', 'dating_photos.dating_profile_id')
            ->where('dating_profiles.user_id', $request->user()->id)->value('encoded_photo'));
    }

    public function candidate(Request $request, string $candidate, DatingDiscovery $discovery): Response
    {
        return $this->image($discovery->candidatePhoto($request->user()->id, $candidate, $this->sourceGrant($request)));
    }

    public function activity(Request $request, string $context, string $candidate, DatingInteractionLists $lists): Response
    {
        return $this->image($lists->photo($request->user()->id, $context === 'matches', $candidate, $this->sourceGrant($request)));
    }

    private function sourceGrant(Request $request): ?string
    {
        $grant = $request->query('source');
        abort_if($grant !== null && (! is_string($grant) || ! Str::isUuid($grant)), 404);

        return $grant;
    }

    private function image(?string $encoded): Response
    {
        $bytes = $encoded === null ? false : base64_decode($encoded, true);
        abort_if($bytes === false || $bytes === '', 404);

        return response($bytes, 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
