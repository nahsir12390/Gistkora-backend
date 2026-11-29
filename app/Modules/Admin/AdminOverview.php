<?php

namespace App\Modules\Admin;

use App\Models\Administrator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\ExecutableFinder;
use Throwable;

final class AdminOverview
{
    public const REPORTS = [
        'User accounts' => 'user_reports', 'Feed and community posts' => 'content_reports',
        'Communities' => 'community_reports', 'Room messages' => 'room_message_reports',
        'Private message reports' => 'private_message_reports',
    ];

    public function statistics(Administrator $actor, int $days): array
    {
        abort_unless($actor->allows('statistics'), 403);

        return Cache::remember('admin:stats:'.$actor->role.':'.$days, 30, function () use ($actor, $days): array {
            $registrations = DB::table('users')->when($days, fn ($query) => $query->where('created_at', '>=', now()->subDays($days)));
            $counts = [
                'Registered accounts' => DB::table('users')->count(),
                'Active account status' => DB::table('users')->where('account_status', 'active')->count(),
                'Suspended accounts' => DB::table('users')->where('account_status', 'suspended')->count(),
                $days ? "Registrations in last {$days} days" : 'Registrations (all time)' => $registrations->count(),
                'Accepted connections' => DB::table('connections')->where('status', 'accepted')->count(),
                'Active dating participation' => DB::table('dating_profiles')->where('participation', 'active')->count(),
                'Current mutual matches' => DB::table('dating_matches')->where('status', 'active')->count(),
                'Personal posts' => DB::table('posts')->whereNull('community_id')->whereNull('deleted_at')->count(),
                'Active approved communities' => DB::table('communities')->where('status', 'active')->count(),
                'Pending community submissions' => DB::table('communities')->where('status', 'pending')->count(),
            ];
            if ($actor->allows('eligibility')) {
                $eligibility = $this->eligibility($actor);
                $counts['Verified adult status'] = $eligibility['Verified adult status'];
                $counts['Eligibility review required'] = $eligibility['Review required'];
            }
            if ($actor->allows('reports')) {
                $counts['Open reports'] = array_sum(array_map(fn ($table) => DB::table($table)->where('status', 'open')->count(), self::REPORTS));
            }
            if ($actor->allows('moderation.queue')) {
                $cases = DB::table('moderation_cases')->whereNotIn('status', ['resolved', 'dismissed']);
                $counts['Open moderation cases'] = (clone $cases)->count();
                $counts['Critical moderation cases'] = $cases->where('priority', 'critical')->count();
                $counts['Restricted accounts'] = DB::table('account_restrictions')->whereNull('ended_at')->count();
            }
            if ($actor->allows('moderation.appeal')) {
                $counts['Pending appeals'] = DB::table('moderation_appeals')->whereIn('status', ['submitted', 'under_review', 'escalated'])->count();
            }

            return $counts;
        });
    }

    public function eligibility(Administrator $actor): array
    {
        abort_unless($actor->allows('eligibility'), 403);
        $states = DB::table('users')->selectRaw("
            CASE
                WHEN age_declaration = 'underage' OR adult_eligibility_status IN ('rejected', 'ineligible') THEN 'Rejected or restricted'
                WHEN adult_eligibility_status = 'verified' THEN 'Verified adult status'
                WHEN adult_eligibility_status = 'review_required' THEN 'Review required'
                WHEN age_declaration = 'self_declared_adult' THEN 'Self-declared adult'
                ELSE 'Undeclared'
            END AS label, COUNT(*) AS total
        ")->groupBy('label')->pluck('total', 'label')->all();

        return array_replace(array_fill_keys(['Undeclared', 'Self-declared adult', 'Review required', 'Verified adult status', 'Rejected or restricted'], 0), $states);
    }

    public function reports(Administrator $actor, int $days): array
    {
        abort_unless($actor->allows('reports'), 403);
        $rows = [];
        foreach (self::REPORTS as $queue => $table) {
            foreach (DB::table($table)->where('created_at', '>=', now()->subDays($days))
                ->selectRaw('DATE(created_at) AS day, reason, status, COUNT(*) AS total')
                ->groupBy('day', 'reason', 'status')->orderByDesc('day')->orderBy('reason')->orderBy('status')->limit(100)->get() as $row) {
                $rows[] = [$queue, $row->day, $row->reason, $row->status, $row->total];
            }
        }

        return $rows;
    }

    public function flags(Administrator $actor): array
    {
        abort_unless($actor->allows('operations'), 403);
        $flags = [
            'Dating discovery' => ['dating.discovery_enabled', null],
            'Dating matching' => ['dating.matching_enabled', null],
            'Community rooms' => ['community_rooms.enabled', null],
            'Private messaging' => ['messaging.enabled', null],
            'Private voice notes' => ['communications.voice_enabled', 'Private messaging'],
            'In-app notifications' => ['communications.notifications_enabled', null],
            'Push notification delivery' => ['communications.push_enabled', 'In-app notifications'],
        ];
        $rows = [];
        foreach ($flags as $name => [$key, $dependency]) {
            $configured = config($key) === true;
            $effective = $configured && ($dependency === null || $rows[$dependency][2] === 'Enabled');
            $rows[$name] = [$name, $configured ? 'Enabled' : 'Disabled', $effective ? 'Enabled' : 'Disabled', $dependency ?? '—'];
        }

        return array_values($rows);
    }

    public function health(Administrator $actor): array
    {
        abort_unless($actor->allows('operations'), 403);
        $database = $this->check(fn () => DB::selectOne('SELECT 1') !== null);
        $queue = config('queue.default');
        $reverb = config('reverb.apps.apps.0', []);
        $privateStorage = $this->check(fn () => is_dir(Storage::disk('voice_notes')->path('')) && is_readable(Storage::disk('voice_notes')->path('')) && is_writable(Storage::disk('voice_notes')->path('')));

        return [
            'Laravel application' => 'Available',
            'Database' => $database,
            'Private voice storage (local directory)' => $privateStorage,
            'Queue driver' => in_array($queue, ['database', 'sync', 'redis', 'sqs', 'beanstalkd'], true) ? $queue.' (configured)' : 'Unverified',
            'Pending database jobs' => $queue === 'database' && $database === 'Available' ? DB::table('jobs')->whereNull('reserved_at')->count() : 'Unverified',
            'Failed jobs stored' => $database === 'Available' ? DB::table('failed_jobs')->count() : 'Unverified',
            'Reverb' => filled($reverb['key'] ?? null) && filled($reverb['secret'] ?? null) ? 'Configured · connectivity unverified' : 'Unavailable',
            'Firebase' => filled(config('communications.firebase_project')) && $this->credentialReadable()
                ? 'Configured · delivery unverified' : (config('communications.push_enabled') ? 'Unavailable' : 'Disabled'),
            'FFmpeg' => $this->binary(config('communications.ffmpeg')),
            'FFprobe' => $this->binary(config('communications.ffprobe')),
            'Google sign-in' => config('services.google.client_ids') ? 'Configured · live sign-in unverified' : 'Unavailable',
        ];
    }

    private function credentialReadable(): bool
    {
        $path = config('communications.firebase_credentials');

        return is_string($path) && is_file($path) && is_readable($path);
    }

    private function binary(string $name): string
    {
        $found = strpbrk($name, '/\\') !== false ? is_file($name) : (new ExecutableFinder)->find($name) !== null;

        return $found ? 'Configured · execution unverified' : 'Unavailable';
    }

    private function check(callable $probe): string
    {
        try {
            return $probe() ? 'Available' : 'Unavailable';
        } catch (Throwable) {
            return 'Unavailable';
        }
    }
}
