<?php

namespace App\Http\Controllers;

use App\Models\{Task, Division, Competition, CommitteeMember, ActivityLog, EventSchedule};
use App\Support\{Access, Workspace};

class DashboardController extends Controller
{
    public function __invoke()
    {
        Access::ensure('view');
        $period = Workspace::period();
        $today = today()->toDateString();
        $taskStats = Task::where('event_period_id', $period->id)
            ->selectRaw(
                "COUNT(*) as total, "
                ."SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) as done_count, "
                ."SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) as blocked_count, "
                ."SUM(CASE WHEN status != 'done' AND due_date < ? THEN 1 ELSE 0 END) as late_count",
                [$today]
            )
            ->first();
        $stats = [
            'tasks' => (int) ($taskStats->total ?? 0),
            'done' => (int) ($taskStats->done_count ?? 0),
            'blocked' => (int) ($taskStats->blocked_count ?? 0),
            'late' => (int) ($taskStats->late_count ?? 0),
            'competitions' => Competition::where('event_period_id', $period->id)->count(),
            'members' => CommitteeMember::where('event_period_id', $period->id)->where('is_active', true)->distinct('user_id')->count('user_id'),
        ];
        $myTasks = Task::with('division')->where('event_period_id', $period->id)->where('assigned_to', auth()->id())->orderBy('due_date')->take(6)->get();
        $recent = ActivityLog::where('event_period_id', $period->id)->latest()->take(8)->get();
        $divisions = Division::where('event_period_id', $period->id)->get();
        $upcoming = EventSchedule::where('event_period_id', $period->id)->where('starts_at', '>=', now())->orderBy('starts_at')->take(4)->get();
        return view('panitia.dashboard', compact('period', 'stats', 'myTasks', 'recent', 'divisions', 'upcoming'));
    }
}
