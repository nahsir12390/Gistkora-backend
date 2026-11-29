<?php

use App\Modules\Safety\Moderation\ReportSources;
use App\Modules\Safety\Moderation\Restrictions;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('voice-notes:orphans {--grace-hours=24}', function () {
    $disk = Storage::disk('voice_notes');
    $cutoff = now()->subHours(max(24, (int) $this->option('grace-hours')))->timestamp;
    $orphans = 0;
    foreach ($disk->getDriver()->listContents('audio', false) as $object) {
        if ($object->isFile() && $object->lastModified() !== null && $object->lastModified() < $cutoff
            && ! DB::table('private_message_audio')->where('object_key', $object->path())->exists()) {
            $orphans++;
        }
    }
    $this->info("Unreferenced audio objects older than the grace period: {$orphans}");
})->purpose('Count possible orphan voice objects for retention review');

Artisan::command('moderation:sync', function () {
    $this->info('Cases imported: '.app(ReportSources::class)->import());
})->purpose('Import unresolved reports into the moderation queue');

Artisan::command('moderation:expire', function () {
    $this->info('Temporary restrictions ended: '.app(Restrictions::class)->expire());
})->purpose('End expired temporary account restrictions');

Schedule::command('moderation:sync')->everyMinute()->withoutOverlapping();
Schedule::command('moderation:expire')->everyMinute()->withoutOverlapping();
