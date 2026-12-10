<x-app-layout>
    <x-slot name="header">
        <x-admin.page-header
            title="API Logs"
            description="Every hit on the Enquiry API (ChatGPT search/create/edit/resend) and the Attendees API. Tokens are never stored."
        />
    </x-slot>

    <div class="admin-shell">
        <div class="brand-panel !p-0">
            @include('admin.partials.alerts')

            <form method="GET" action="{{ route('admin.api-logs.index') }}" class="flex flex-wrap items-end gap-3 border-b border-sh-border/80 px-6 py-4">
                <div class="min-w-[180px] flex-1">
                    <label for="api-log-q" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">Search</label>
                    <input
                        id="api-log-q"
                        type="search"
                        name="q"
                        value="{{ $search }}"
                        placeholder="Path, IP, enquiry ID, summary…"
                        class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm"
                    />
                </div>

                <div class="min-w-[150px]">
                    <label for="api-log-surface" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">API</label>
                    <select id="api-log-surface" name="surface" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm">
                        <option value="all" @selected($surfaceFilter === 'all')>All</option>
                        <option value="chatgpt" @selected($surfaceFilter === 'chatgpt')>ChatGPT / Enquiry</option>
                        <option value="attendees" @selected($surfaceFilter === 'attendees')>Attendees</option>
                    </select>
                </div>

                <div class="min-w-[150px]">
                    <label for="api-log-action" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">Action</label>
                    <select id="api-log-action" name="action" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm">
                        <option value="all" @selected($actionFilter === 'all')>All actions</option>
                        @foreach ($actionOptions as $actionValue => $actionLabel)
                            <option value="{{ $actionValue }}" @selected($actionFilter === $actionValue)>{{ $actionLabel }}</option>
                        @endforeach
                    </select>
                </div>

                <div class="min-w-[140px]">
                    <label for="api-log-auth" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">Auth</label>
                    <select id="api-log-auth" name="auth" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm">
                        <option value="all" @selected($authFilter === 'all')>All</option>
                        <option value="yes" @selected($authFilter === 'yes')>Authorised</option>
                        <option value="no" @selected($authFilter === 'no')>Unauthorised</option>
                    </select>
                </div>

                <div class="min-w-[130px]">
                    <label for="api-log-status" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">HTTP</label>
                    <select id="api-log-status" name="status" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm">
                        <option value="all" @selected($statusFilter === 'all')>All</option>
                        <option value="2xx" @selected($statusFilter === '2xx')>2xx success</option>
                        <option value="401" @selected($statusFilter === '401')>401</option>
                        <option value="4xx" @selected($statusFilter === '4xx')>4xx</option>
                        <option value="5xx" @selected($statusFilter === '5xx')>5xx</option>
                    </select>
                </div>

                <div class="min-w-[140px]">
                    <label for="api-log-from" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">From</label>
                    <input id="api-log-from" type="date" name="from" value="{{ $from }}" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm" />
                </div>

                <div class="min-w-[140px]">
                    <label for="api-log-to" class="mb-1 block text-xs font-semibold uppercase tracking-wide text-sh-mid">To</label>
                    <input id="api-log-to" type="date" name="to" value="{{ $to }}" class="w-full rounded-[10px] border border-sh-border px-3 py-2 text-sm" />
                </div>

                <div class="flex gap-2">
                    <button type="submit" class="btn-brand">Filter</button>
                    <a href="{{ route('admin.api-logs.index') }}" class="btn-brand-outline">Reset</a>
                </div>
            </form>

            <div class="flex flex-wrap items-center justify-between gap-3 border-b border-sh-border/80 px-6 py-3">
                <p class="text-sm text-sh-mid">
                    {{ number_format($totalCount) }} log{{ $totalCount === 1 ? '' : 's' }} stored
                </p>
                <div class="flex flex-wrap items-center gap-2">
                    <form method="POST" action="{{ route('admin.api-logs.destroy') }}" class="flex items-center gap-2" onsubmit="return confirm('Delete API logs older than the selected number of days?');">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="mode" value="older_than" />
                        <label for="api-log-days" class="sr-only">Days</label>
                        <select id="api-log-days" name="days" class="rounded-[10px] border border-sh-border px-2 py-1.5 text-sm">
                            <option value="7">Older than 7 days</option>
                            <option value="30" selected>Older than 30 days</option>
                            <option value="90">Older than 90 days</option>
                        </select>
                        <button type="submit" class="btn-brand-outline text-xs">Purge</button>
                    </form>
                    <form method="POST" action="{{ route('admin.api-logs.destroy') }}" onsubmit="return confirm('Clear ALL API logs? This cannot be undone.');">
                        @csrf
                        @method('DELETE')
                        <input type="hidden" name="mode" value="all" />
                        <button type="submit" class="btn-brand-outline text-xs text-red-700">Clear all</button>
                    </form>
                </div>
            </div>

            <div class="admin-table-wrap !rounded-none !border-0">
                <table class="admin-table admin-table-fixed">
                    <thead>
                        <tr>
                            <th class="w-[12%]">When</th>
                            <th class="w-[14%]">API / action</th>
                            <th class="w-[10%]">Status</th>
                            <th class="w-[40%]">Details</th>
                            <th class="w-[12%]">IP / client</th>
                            <th class="w-[12%]">Time</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($logs as $log)
                            @php
                                $detailRows = $log->detailRows();
                                $enquiryUrl = $log->enquiryUrl();
                            @endphp
                            <tr>
                                <td class="text-sh-mid whitespace-nowrap align-top">
                                    <div class="font-medium text-sh-text">{{ $log->created_at?->format('d M Y') ?? '—' }}</div>
                                    <div class="text-xs">{{ $log->created_at?->format('H:i:s') ?? '' }}</div>
                                </td>
                                <td class="align-top">
                                    <div class="text-[11px] font-semibold uppercase tracking-wide text-sh-mid">{{ $log->surfaceLabel() }}</div>
                                    <div class="mt-1 font-medium text-sh-text">{{ $log->actionLabel() }}</div>
                                    <div class="mt-0.5 text-xs text-sh-mid">{{ $log->method }}</div>
                                </td>
                                <td class="align-top">
                                    <span class="status-pill {{ $log->statusPillClass() }}">{{ $log->status_code ?? '—' }}</span>
                                    <div class="mt-1.5">
                                        <span class="status-pill {{ $log->authPillClass() }}">{{ $log->authLabel() }}</span>
                                    </div>
                                </td>
                                <td class="align-top">
                                    <div class="text-sm font-medium text-sh-text">{{ $log->summary ?: $log->path }}</div>
                                    <div class="mt-0.5 break-all text-xs text-sh-mid">{{ $log->path }}</div>
                                    @if ($enquiryUrl)
                                        <div class="mt-1">
                                            <a href="{{ $enquiryUrl }}" class="link-brand text-xs">Open enquiry #{{ $log->enquiry_id }}</a>
                                        </div>
                                    @endif
                                    @if (count($detailRows) > 0)
                                        <div class="mt-2 space-y-1">
                                            @foreach ($detailRows as $row)
                                                <div class="text-xs text-sh-mid">
                                                    <span class="font-semibold text-sh-text/80">{{ $row['label'] }}:</span>
                                                    {{ $row['value'] }}
                                                </div>
                                            @endforeach
                                        </div>
                                    @endif
                                </td>
                                <td class="align-top">
                                    <div class="font-medium text-sh-text">{{ $log->ip_address ?: '—' }}</div>
                                    <div class="mt-0.5 text-xs text-sh-mid" title="{{ $log->user_agent }}">
                                        {{ $log->deviceSummary() }}
                                    </div>
                                </td>
                                <td class="align-top text-sm text-sh-mid">
                                    {{ $log->duration_ms !== null ? $log->duration_ms.' ms' : '—' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="py-10 text-center text-sm text-sh-mid">
                                    No API hits recorded yet. ChatGPT / Enquiry API and Attendees calls will appear here.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            @if ($logs->hasPages())
                <div class="border-t border-sh-border/80 px-6 py-4">
                    {{ $logs->links() }}
                </div>
            @endif
        </div>
    </div>
</x-app-layout>
