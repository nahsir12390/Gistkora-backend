<?php

namespace App\Modules\Admin;

enum AdminRole: string
{
    case Super = 'super';
    case Platform = 'platform';
    case Safety = 'safety';
    case Support = 'support';
    case Analyst = 'analyst';

    public const LABELS = [
        'super' => 'Super Administrator', 'platform' => 'Platform Administrator',
        'safety' => 'Safety Moderator', 'support' => 'Support Officer', 'analyst' => 'Read-only Analyst',
    ];

    public function permissions(): array
    {
        return match ($this) {
            self::Super => ['statistics', 'users', 'communities', 'community.review', 'interests', 'interest.write', 'eligibility', 'reports', 'operations', 'audits', 'administrators',
                'moderation.queue', 'moderation.assign', 'moderation.review', 'moderation.escalate', 'moderation.evidence',
                'moderation.private', 'moderation.voice', 'moderation.content', 'moderation.suspend', 'moderation.reinstate',
                'moderation.community', 'moderation.eligibility', 'moderation.appeal', 'moderation.audit'],
            self::Platform => ['statistics', 'users', 'communities', 'community.review', 'interests', 'interest.write', 'operations'],
            self::Safety => ['statistics', 'eligibility', 'reports', 'moderation.queue', 'moderation.review',
                'moderation.escalate', 'moderation.evidence', 'moderation.appeal'],
            self::Support => ['statistics', 'users'],
            self::Analyst => ['statistics'],
        };
    }
}
