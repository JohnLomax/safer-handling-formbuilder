<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiRequestLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'surface',
        'action',
        'method',
        'path',
        'route_name',
        'status_code',
        'authorized',
        'enquiry_id',
        'duration_ms',
        'ip_address',
        'user_agent',
        'query',
        'request_body',
        'response_meta',
        'summary',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'authorized' => 'boolean',
            'query' => 'array',
            'request_body' => 'array',
            'response_meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    public function surfaceLabel(): string
    {
        return match ($this->surface) {
            'chatgpt' => 'ChatGPT / Enquiry API',
            'attendees' => 'Attendees API',
            default => Str::headline((string) $this->surface),
        };
    }

    public function actionLabel(): string
    {
        $action = (string) ($this->action ?? '');

        return match ($action) {
            'openapi' => 'OpenAPI schema',
            'search' => 'Search',
            'show' => 'Get enquiry',
            'store' => 'Create enquiry',
            'update' => 'Update enquiry',
            'resend-quote' => 'Resend quote',
            'resend-invoice' => 'Resend invoice',
            'attendees' => 'Add attendees',
            default => $action !== '' ? Str::headline(str_replace(['_', '-'], ' ', $action)) : 'Request',
        };
    }

    public function statusPillClass(): string
    {
        $code = (int) ($this->status_code ?? 0);
        if ($code >= 200 && $code < 300) {
            return 'status-pill-success';
        }
        if ($code === 401 || $code === 403) {
            return 'status-pill-muted';
        }
        if ($code >= 400 && $code < 500) {
            return 'status-pill-progress';
        }
        if ($code >= 500) {
            return 'status-pill-muted';
        }

        return 'status-pill-progress';
    }

    public function authLabel(): string
    {
        return $this->authorized ? 'Authorised' : 'Unauthorised';
    }

    public function authPillClass(): string
    {
        return $this->authorized ? 'status-pill-success' : 'status-pill-muted';
    }

    public function enquiryUrl(): ?string
    {
        $id = (int) ($this->enquiry_id ?? 0);

        return $id > 0 ? route('admin.enquiries.show', $id) : null;
    }

    /**
     * @return list<array{label:string,value:string}>
     */
    public function detailRows(): array
    {
        $rows = [];
        $query = is_array($this->query) ? $this->query : [];
        $body = is_array($this->request_body) ? $this->request_body : [];
        $meta = is_array($this->response_meta) ? $this->response_meta : [];

        foreach ([
            'q' => 'Search',
            'term' => 'Search',
            'email' => 'Email',
            'enquiry_id' => 'Enquiry ID',
            'last_days' => 'Last days',
            'from' => 'From',
            'to' => 'To',
            'booked_only' => 'Booked only',
            'latest_booked' => 'Latest booked',
            'status' => 'Status filter',
            'limit' => 'Limit',
        ] as $key => $label) {
            if (! array_key_exists($key, $query) || $query[$key] === null || $query[$key] === '') {
                continue;
            }
            $value = $query[$key];
            if (is_bool($value)) {
                $value = $value ? 'Yes' : 'No';
            }
            $rows[] = [
                'label' => $label,
                'value' => is_scalar($value) ? (string) $value : json_encode($value),
            ];
        }

        foreach (['name', 'email', 'organisation', 'enquiry_type', 'status'] as $key) {
            if (! array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
                continue;
            }
            $rows[] = [
                'label' => Str::headline($key),
                'value' => is_scalar($body[$key]) ? (string) $body[$key] : json_encode($body[$key]),
            ];
        }

        if (array_key_exists('count', $meta) && $meta['count'] !== null) {
            $rows[] = ['label' => 'Result count', 'value' => (string) $meta['count']];
        }
        if (! empty($meta['message']) && is_string($meta['message'])) {
            $rows[] = ['label' => 'Message', 'value' => $meta['message']];
        }
        if (array_key_exists('success', $meta) && is_bool($meta['success'])) {
            $rows[] = ['label' => 'Success', 'value' => $meta['success'] ? 'Yes' : 'No'];
        }

        return $rows;
    }

    public function deviceSummary(): string
    {
        $ua = trim((string) ($this->user_agent ?? ''));
        if ($ua === '') {
            return '—';
        }

        if (stripos($ua, 'openai') !== false || stripos($ua, 'chatgpt') !== false) {
            return 'ChatGPT / OpenAI';
        }
        if (stripos($ua, 'curl') !== false) {
            return 'curl';
        }
        if (stripos($ua, 'postman') !== false) {
            return 'Postman';
        }

        $browser = 'Client';
        if (str_contains($ua, 'Chrome/')) {
            $browser = 'Chrome';
        } elseif (str_contains($ua, 'Firefox/')) {
            $browser = 'Firefox';
        } elseif (str_contains($ua, 'Safari/') && ! str_contains($ua, 'Chrome/')) {
            $browser = 'Safari';
        }

        return $browser;
    }
}
