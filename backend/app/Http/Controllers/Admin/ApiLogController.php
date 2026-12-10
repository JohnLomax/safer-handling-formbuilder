<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApiRequestLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class ApiLogController extends Controller
{
    public function index(Request $request): View
    {
        $surfaceFilter = (string) $request->query('surface', 'all');
        $actionFilter = (string) $request->query('action', 'all');
        $authFilter = (string) $request->query('auth', 'all');
        $statusFilter = (string) $request->query('status', 'all');
        $search = trim((string) $request->query('q', ''));
        $from = trim((string) $request->query('from', ''));
        $to = trim((string) $request->query('to', ''));

        $query = ApiRequestLog::query()
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($surfaceFilter !== '' && $surfaceFilter !== 'all') {
            $query->where('surface', $surfaceFilter);
        }

        if ($actionFilter !== '' && $actionFilter !== 'all') {
            $query->where('action', $actionFilter);
        }

        if ($authFilter === 'yes') {
            $query->where('authorized', true);
        } elseif ($authFilter === 'no') {
            $query->where('authorized', false);
        }

        if ($statusFilter === '2xx') {
            $query->whereBetween('status_code', [200, 299]);
        } elseif ($statusFilter === '4xx') {
            $query->whereBetween('status_code', [400, 499]);
        } elseif ($statusFilter === '5xx') {
            $query->whereBetween('status_code', [500, 599]);
        } elseif ($statusFilter === '401') {
            $query->where('status_code', 401);
        } elseif (ctype_digit($statusFilter)) {
            $query->where('status_code', (int) $statusFilter);
        }

        if ($from !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
            $query->where('created_at', '>=', $from.' 00:00:00');
        }
        if ($to !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) {
            $query->where('created_at', '<=', $to.' 23:59:59');
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($builder) use ($search, $like): void {
                $builder
                    ->where('summary', 'like', $like)
                    ->orWhere('path', 'like', $like)
                    ->orWhere('ip_address', 'like', $like)
                    ->orWhere('user_agent', 'like', $like)
                    ->orWhere('route_name', 'like', $like)
                    ->orWhere('action', 'like', $like);

                if (ctype_digit($search)) {
                    $builder->orWhere('enquiry_id', (int) $search)
                        ->orWhere('status_code', (int) $search);
                }
            });
        }

        $actionOptions = ApiRequestLog::query()
            ->select('action')
            ->whereNotNull('action')
            ->distinct()
            ->orderBy('action')
            ->pluck('action')
            ->filter()
            ->mapWithKeys(function (string $action): array {
                return [$action => (new ApiRequestLog(['action' => $action]))->actionLabel()];
            });

        return view('admin.api-logs.index', [
            'logs' => $query->paginate(40)->withQueryString(),
            'surfaceFilter' => $surfaceFilter,
            'actionFilter' => $actionFilter,
            'authFilter' => $authFilter,
            'statusFilter' => $statusFilter,
            'search' => $search,
            'from' => $from,
            'to' => $to,
            'actionOptions' => $actionOptions,
            'totalCount' => ApiRequestLog::query()->count(),
        ]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $mode = (string) $request->input('mode', 'all');
        $deleted = 0;

        if ($mode === 'older_than') {
            $days = max(1, min(3650, (int) $request->input('days', 30)));
            $deleted = ApiRequestLog::query()
                ->where('created_at', '<', now()->subDays($days))
                ->delete();

            return redirect()
                ->route('admin.api-logs.index')
                ->with('status', "Deleted {$deleted} API log".($deleted === 1 ? '' : 's')." older than {$days} day".($days === 1 ? '' : 's').'.');
        }

        $deleted = ApiRequestLog::query()->delete();

        return redirect()
            ->route('admin.api-logs.index')
            ->with('status', "Cleared {$deleted} API log".($deleted === 1 ? '' : 's').'.');
    }
}
