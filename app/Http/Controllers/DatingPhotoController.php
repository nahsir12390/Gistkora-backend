<?php

namespace App\Http\Controllers;

use App\Modules\Dating\DatingDiscovery;
use App\Modules\Dating\DatingProfile;
use App\Modules\Dating\ManageDating;
use App\Modules\Profiles\NormalizeProfilePhoto;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

final class DatingPhotoController
{
    public function upload(Request $request, ManageDating $dating, NormalizeProfilePhoto $normalizer): Response
    {
        $request->validate(['photo' => ['required', 'file', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048']]);
        $photo = $normalizer->encode($request->file('photo'));
        $dating->update($request->user(), function (DatingProfile $profile) use ($photo): void {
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
        return $this->image($request->user()->datingProfile?->id);
    }

    public function candidate(Request $request, string $candidate, DatingDiscovery $discovery): Response
    {
        $discovery->detail($request->user()->id, $candidate);

        return $this->image((int) $candidate);
    }

    private function image(?int $id): Response
    {
        abort_if($id === null, 404);
        $encoded = DB::table('dating_photos')->where('dating_profile_id', $id)->value('encoded_photo');
        abort_if($encoded === null, 404);

        return response(base64_decode($encoded, true), 200, [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
