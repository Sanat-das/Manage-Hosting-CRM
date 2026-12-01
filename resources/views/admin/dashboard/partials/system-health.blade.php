@php
    /*
     * "All systems nominal" only when every one of the three headline facts is
     * clean — scheduler ticking, nothing failed, nothing queued. Anything else
     * gets the full row breakdown instead of five rows of zeros.
     */
    $nominal = $health->schedulerHealthy && $health->failedJobsCount === 0 && $health->queueDepth === 0;

    // Whole minutes since the last tick, or null when it has never ticked.
    $lastTickMinutes = $health->lastTickAt?->diffInMinutes(\Illuminate\Support\Carbon::now());
@endphp

<x-adminlte-card icon="bi bi-heart-pulse" title="System health">
    <x-slot:tools>
        <button type="button" class="btn btn-sm btn-outline-secondary py-1 px-2" data-widget-toggle title="Hide widget" aria-pressed="false"><i class="bi bi-eye" aria-hidden="true"></i><span class="visually-hidden">Hide widget</span></button>
        @can('cron.view')
            <a href="{{ route('admin.cron.index') }}" class="btn btn-sm btn-outline-secondary py-1 px-2">View all</a>
        @endcan
    </x-slot:tools>

    @if ($nominal)
        <div class="d-flex flex-wrap align-items-center gap-2">
            <i class="bi bi-check-circle-fill text-success flex-shrink-0" aria-hidden="true"></i>
            <span class="fw-medium">All systems nominal</span>
            <span class="text-muted small">Scheduler ticking, no failed jobs, queue empty.</span>
        </div>
    @else
        <div class="d-flex flex-column gap-3">
            {{-- Scheduler heartbeat — the OS-level cron entry, not the tasks themselves --}}
            <div class="d-flex align-items-start justify-content-between gap-2">
                <div class="d-flex flex-column gap-1">
                    <span class="fw-medium">Scheduler</span>
                    @if ($health->lastTickAt !== null)
                        <span class="text-muted small">
                            @if ($health->schedulerHealthy)
                                Last tick {{ $health->lastTickAt->diffForHumans() }}
                            @else
                                Last tick {{ (int) $lastTickMinutes }} min ago — expected every minute
                            @endif
                        </span>
                    @else
                        <span class="text-muted small">—</span>
                        <span class="text-muted small"><code>schedule:run</code> has never completed on this installation.</span>
                    @endif
                </div>
                @if ($health->schedulerHealthy)
                    <x-adminlte.partials.status-badge status="healthy" label="Healthy" :map="['healthy' => 'success']" variant="subtle" />
                @else
                    <x-adminlte.partials.status-badge status="stale" label="Stale" :map="['stale' => 'danger']" variant="subtle" />
                @endif
            </div>

            {{-- Failed jobs — crashed queue work, invisible until a customer complains --}}
            <div class="d-flex align-items-start justify-content-between gap-2">
                <div class="d-flex flex-column gap-1">
                    <span class="fw-medium">Failed jobs</span>
                    @if ($health->failedJobsCount > 0)
                        <span class="text-muted small">
                            @if ($health->lastFailedAt !== null)
                                Most recent {{ $health->lastFailedAt->diffForHumans() }}
                            @else
                                No failure timestamp recorded
                            @endif
                        </span>
                    @else
                        <span class="text-muted small">No failures recorded</span>
                    @endif
                </div>
                @if ($health->failedJobsCount > 0)
                    <x-adminlte.partials.status-badge status="failed" :label="$health->failedJobsCount" :map="['failed' => 'danger']" variant="subtle" />
                @else
                    <x-adminlte.partials.status-badge status="none" label="0" :map="['none' => 'secondary']" variant="subtle" />
                @endif
            </div>

            {{-- Queue depth — pending work in the default connection and in the emails queue --}}
            <div class="d-flex align-items-start justify-content-between gap-2">
                <div class="d-flex flex-column gap-1">
                    <span class="fw-medium">Queue depth</span>
                    <span class="text-muted small">
                        @if ($health->emailsQueueDepth > 0)
                            <span class="text-warning">{{ $health->emailsQueueDepth }} in the emails queue</span>
                        @else
                            Emails queue empty
                        @endif
                    </span>
                </div>
                @if ($health->queueDepth > 0)
                    <x-adminlte.partials.status-badge status="pending" :label="$health->queueDepth . ' pending'" :map="['pending' => 'warning']" variant="subtle" />
                @else
                    <x-adminlte.partials.status-badge status="empty" label="0" :map="['empty' => 'secondary']" variant="subtle" />
                @endif
            </div>

            {{-- Last scheduled run — the most recent row in cron_task_runs --}}
            <div class="d-flex align-items-start justify-content-between gap-2">
                <div class="d-flex flex-column gap-1 min-w-0">
                    <span class="fw-medium">Last scheduled run</span>
                    @if ($health->lastRun !== null)
                        <code class="text-break">{{ $health->lastRun->task_key }}</code>
                        <span class="text-muted small">
                            @if ($health->lastRun->status === App\Models\CronTaskRun::STATUS_RUNNING)
                                Started {{ $health->lastRun->started_at?->diffForHumans() }}
                            @else
                                Finished {{ $health->lastRun->finished_at?->diffForHumans() ?? $health->lastRun->started_at?->diffForHumans() }}
                            @endif
                        </span>
                        @if ($health->lastFailedRunKey !== null && $health->lastFailedRunKey !== $health->lastRun->task_key)
                            <span class="text-muted small">Most recent failure: <code>{{ $health->lastFailedRunKey }}</code></span>
                        @endif
                    @else
                        <span class="text-muted small">—</span>
                        <span class="text-muted small">No run recorded yet</span>
                    @endif
                </div>
                @if ($health->lastRun !== null)
                    <x-adminlte.partials.status-badge :status="$health->lastRun->status" variant="subtle" />
                @else
                    <x-adminlte.partials.status-badge status="never" label="Never" :map="['never' => 'secondary']" variant="subtle" />
                @endif
            </div>
        </div>
    @endif
</x-adminlte-card>
