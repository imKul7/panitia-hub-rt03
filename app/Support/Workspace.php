<?php

namespace App\Support;

use App\Models\{EventPeriod, ActivityLog};
use Illuminate\Support\Facades\Auth;

final class Workspace
{
    public static function period(): EventPeriod
    {
        $request = app()->bound('request') ? request() : null;
        $cached = $request?->attributes->get('rt03.workspace.period');
        if ($cached instanceof EventPeriod) {
            return $cached;
        }

        $period = EventPeriod::query()->where('status', 'active')->first()
            ?? EventPeriod::query()->where('status', 'draft')->orderByDesc('year')->firstOrFail();

        $request?->attributes->set('rt03.workspace.period', $period);

        return $period;
    }

    public static function forgetPeriodCache(): void
    {
        if (app()->bound('request')) {
            request()->attributes->remove('rt03.workspace.period');
            request()->attributes->remove('rt03.access.period');
            request()->attributes->remove('rt03.access.memberships');
        }
    }

    public static function log(string $action, string $description, ?int $subjectId = null, ?string $subjectType = null): void
    {
        ActivityLog::create([
            'event_period_id' => self::period()->id,
            'user_id' => Auth::id(),
            'action' => $action,
            'description' => $description,
            'subject_id' => $subjectId,
            'subject_type' => $subjectType,
        ]);
    }
}
