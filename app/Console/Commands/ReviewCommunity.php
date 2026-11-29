<?php

namespace App\Console\Commands;

use App\Modules\Communities\CommunityModeration;
use Illuminate\Console\Command;

class ReviewCommunity extends Command
{
    protected $signature = 'communities:review {community} {decision} {--reason=}';

    protected $description = 'Approve, reject, suspend or restore a community as a trusted operator';

    public function handle(CommunityModeration $moderation): int
    {
        $id = filter_var($this->argument('community'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $reason = trim((string) $this->option('reason'));
        if ($id === false || $reason === '' || mb_strlen($reason) > 500
            || ! $moderation->review($id, $this->argument('decision'), $reason)) {
            $this->error('The community, decision or reason is invalid.');

            return self::FAILURE;
        }

        $this->info('Community decision recorded.');

        return self::SUCCESS;
    }
}
