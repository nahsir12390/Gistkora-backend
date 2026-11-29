<?php

namespace App\Http\Controllers;

use App\Models\Administrator;
use App\Modules\Admin\AdminAudit;
use App\Modules\Feed\FeedImages;
use App\Modules\Safety\Moderation\Evidence;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ModerationAudioController
{
    public function __invoke(Request $request, Evidence $evidence, int $case): Response
    {
        $actor = $this->actor($request);

        return $this->access($actor, $case, fn () => $evidence->audio($actor, $case, (string) $request->query('reason')));
    }

    public function summary(Request $request, Evidence $evidence, int $case): Response
    {
        $actor = $this->actor($request);
        $reason = (string) $request->query('reason');
        $details = $this->access($actor, $case, fn () => $evidence->details($actor, $case, $reason));
        $links = array_map(fn ($image) => URL::temporarySignedRoute('filament.admin.moderation.image', now()->addMinutes(2), [
            'case' => $case, 'image' => $image, 'operator' => $actor->id, 'reason' => $reason,
        ]), $details['images']);

        return response()->view('admin.case-evidence', ['summary' => $details['text'], 'links' => $links], 200, [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'",
        ]);
    }

    public function image(Request $request, Evidence $evidence, FeedImages $media, int $case, int $image): Response
    {
        $actor = $this->actor($request);

        return $this->access($actor, $case, fn () => $evidence->image($actor, $case, $image, (string) $request->query('reason'), $media));
    }

    private function actor(Request $request): Administrator
    {
        $actor = Auth::guard('admin')->user();
        abort_unless($actor instanceof Administrator && (string) $actor->id === $request->query('operator'), 403);

        return $actor;
    }

    private function access(Administrator $actor, int $case, callable $callback): mixed
    {
        try {
            return $callback();
        } catch (HttpExceptionInterface $error) {
            if ($error->getStatusCode() === 403) {
                app(AdminAudit::class)->record($actor, 'moderation.evidence_denied', 'moderation_case', $case, outcome: 'denied');
            }
            throw $error;
        }
    }
}
