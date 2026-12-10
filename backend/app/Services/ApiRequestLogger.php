<?php

namespace App\Services;

use App\Models\ApiRequestLog;
use App\Models\Setting;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class ApiRequestLogger
{
    /** @var list<string> */
    private const SENSITIVE_KEYS = [
        'token',
        'api_token',
        'enquiry_api_token',
        'authorization',
        'password',
        'secret',
        'client_secret',
    ];

    public static function log(Request $request, Response $response, float $startedAt): void
    {
        try {
            $routeName = (string) ($request->route()?->getName() ?? '');
            $path = '/'.ltrim($request->path(), '/');
            $surface = self::surfaceFor($routeName, $path);
            if ($surface === null) {
                return;
            }

            $status = $response->getStatusCode();
            $enquiryId = self::enquiryIdFromRequest($request);
            $action = self::actionFromRoute($routeName, $path);
            // OpenAPI schema is intentionally public; treat successful fetches as authorised.
            $authorized = $action === 'openapi' && $status < 400
                ? true
                : self::requestWasAuthorized($request, $status);
            $durationMs = (int) max(0, round((microtime(true) - $startedAt) * 1000));
            $responseMeta = self::responseMeta($response);
            $query = self::sanitizeArray($request->query());
            $body = self::sanitizeArray($request->all());
            // Prefer body-only payload (exclude query duplicates for cleaner logs).
            foreach (array_keys($query) as $key) {
                unset($body[$key]);
            }

            ApiRequestLog::query()->create([
                'surface' => $surface,
                'action' => $action,
                'method' => strtoupper($request->method()),
                'path' => mb_substr($path, 0, 500),
                'route_name' => $routeName !== '' ? $routeName : null,
                'status_code' => $status,
                'authorized' => $authorized,
                'enquiry_id' => $enquiryId,
                'duration_ms' => $durationMs,
                'ip_address' => $request->ip(),
                'user_agent' => mb_substr((string) $request->userAgent(), 0, 1000),
                'query' => $query !== [] ? $query : null,
                'request_body' => $body !== [] ? $body : null,
                'response_meta' => $responseMeta !== [] ? $responseMeta : null,
                'summary' => self::summary($surface, $action, $status, $authorized, $enquiryId, $responseMeta),
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // Never break API responses because of logging.
        }
    }

    private static function surfaceFor(string $routeName, string $path): ?string
    {
        if (str_starts_with($routeName, 'api.chatgpt.') || str_starts_with($path, '/api/chatgpt')) {
            return 'chatgpt';
        }
        if ($routeName === 'api.enquiries.attendees.store' || preg_match('#^/api/enquiries/\d+/attendees#', $path) === 1) {
            return 'attendees';
        }

        return null;
    }

    private static function actionFromRoute(string $routeName, string $path): string
    {
        if (str_contains($routeName, 'openapi') || str_ends_with($path, '/openapi.json')) {
            return 'openapi';
        }
        if (str_contains($routeName, 'search') || str_contains($path, '/enquiries/search')) {
            return 'search';
        }
        if (str_contains($routeName, 'resend-quote')) {
            return 'resend-quote';
        }
        if (str_contains($routeName, 'resend-invoice')) {
            return 'resend-invoice';
        }
        if (str_contains($routeName, 'attendees') || str_contains($path, '/attendees')) {
            return 'attendees';
        }
        if (str_ends_with($routeName, '.store') || (str_contains($path, '/enquiries') && ! preg_match('#/enquiries/\d+#', $path) && request()->isMethod('post'))) {
            return 'store';
        }
        if (str_ends_with($routeName, '.update') || request()->isMethod('patch')) {
            return 'update';
        }
        if (str_ends_with($routeName, '.show') || preg_match('#/enquiries/\d+$#', $path) === 1) {
            return 'show';
        }

        return 'request';
    }

    private static function enquiryIdFromRequest(Request $request): ?int
    {
        $routeEnquiry = $request->route('enquiry');
        if (is_object($routeEnquiry) && isset($routeEnquiry->id)) {
            return (int) $routeEnquiry->id;
        }
        if (is_numeric($routeEnquiry)) {
            return (int) $routeEnquiry;
        }

        $fromQuery = (int) $request->query('enquiry_id', 0);
        if ($fromQuery > 0) {
            return $fromQuery;
        }

        $fromBody = (int) $request->input('enquiry_id', 0);

        return $fromBody > 0 ? $fromBody : null;
    }

    private static function requestWasAuthorized(Request $request, int $status): bool
    {
        if ($status === 401) {
            return false;
        }

        $expected = trim((string) (getenv('ENQUIRY_API_TOKEN') ?: Setting::getValue('enquiry_api_token', '')));
        if ($expected === '') {
            return false;
        }

        $provided = trim((string) $request->bearerToken());
        if ($provided === '') {
            $provided = trim((string) $request->header('X-Api-Token', ''));
        }
        if ($provided === '') {
            $provided = trim((string) $request->query('token', ''));
        }

        return $provided !== '' && hash_equals($expected, $provided);
    }

    /**
     * @return array<string, mixed>
     */
    private static function responseMeta(Response $response): array
    {
        $contentType = (string) $response->headers->get('Content-Type', '');
        if (! str_contains($contentType, 'json')) {
            return [];
        }

        $raw = $response->getContent();
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return [];
        }

        $meta = [];
        if (array_key_exists('success', $decoded)) {
            $meta['success'] = (bool) $decoded['success'];
        }
        if (isset($decoded['message']) && is_string($decoded['message'])) {
            $meta['message'] = mb_substr($decoded['message'], 0, 300);
        }
        if (isset($decoded['count'])) {
            $meta['count'] = $decoded['count'];
        }
        if (isset($decoded['enquiry']['id'])) {
            $meta['enquiry_id'] = (int) $decoded['enquiry']['id'];
        } elseif (isset($decoded['id']) && is_numeric($decoded['id'])) {
            $meta['enquiry_id'] = (int) $decoded['id'];
        }

        return $meta;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function sanitizeArray(array $input): array
    {
        $clean = [];
        foreach ($input as $key => $value) {
            $keyStr = is_string($key) ? $key : (string) $key;
            if (self::isSensitiveKey($keyStr)) {
                $clean[$keyStr] = '[redacted]';
                continue;
            }
            if (is_array($value)) {
                $clean[$keyStr] = self::sanitizeArray($value);
                continue;
            }
            if (is_bool($value) || is_int($value) || is_float($value) || is_null($value)) {
                $clean[$keyStr] = $value;
                continue;
            }
            if (is_string($value)) {
                $clean[$keyStr] = mb_substr($value, 0, 500);
                continue;
            }
            $clean[$keyStr] = '[omitted]';
        }

        return $clean;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        foreach (self::SENSITIVE_KEYS as $needle) {
            if ($lower === $needle || str_contains($lower, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $responseMeta
     */
    private static function summary(
        string $surface,
        string $action,
        int $status,
        bool $authorized,
        ?int $enquiryId,
        array $responseMeta,
    ): string {
        $parts = [
            strtoupper($surface === 'chatgpt' ? 'ChatGPT' : 'Attendees'),
            self::humanAction($action),
            'HTTP '.$status,
            $authorized ? 'OK auth' : 'no/invalid token',
        ];
        if ($enquiryId) {
            $parts[] = 'enquiry #'.$enquiryId;
        } elseif (! empty($responseMeta['enquiry_id'])) {
            $parts[] = 'enquiry #'.(int) $responseMeta['enquiry_id'];
        }
        if (array_key_exists('count', $responseMeta)) {
            $parts[] = 'count='.$responseMeta['count'];
        }

        return mb_substr(implode(' · ', $parts), 0, 500);
    }

    private static function humanAction(string $action): string
    {
        return match ($action) {
            'openapi' => 'OpenAPI',
            'search' => 'search',
            'show' => 'get',
            'store' => 'create',
            'update' => 'update',
            'resend-quote' => 'resend quote',
            'resend-invoice' => 'resend invoice',
            'attendees' => 'add attendees',
            default => $action,
        };
    }
}
