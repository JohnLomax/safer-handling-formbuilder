<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\Concerns\AuthenticatesEnquiryApi;
use App\Http\Controllers\Controller;
use App\Models\Enquiry;
use App\Models\EnquiryEvent;
use App\Services\EnquiryProcessRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Throwable;

/**
 * ChatGPT Custom GPT Actions API for enquiry lookup, create, edit, and email resends.
 * Auth: same Enquiry API token as the attendees endpoint.
 */
class ChatGptEnquiryController extends Controller
{
    use AuthenticatesEnquiryApi;

    public function openapi(): JsonResponse
    {
        $base = rtrim((string) config('app.url'), '/');

        return response()->json($this->openapiDocument($base));
    }

    public function search(Request $request): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        $enquiryId = (int) $request->query('enquiry_id', 0);
        $email = strtolower(trim((string) $request->query('email', '')));
        $latestBooked = filter_var($request->query('latest_booked', false), FILTER_VALIDATE_BOOLEAN);
        $limit = min(50, max(1, (int) $request->query('limit', 10)));

        if ($enquiryId <= 0 && $email === '') {
            return response()->json([
                'success' => false,
                'message' => 'Provide enquiry_id and/or email.',
            ], 422);
        }

        $query = Enquiry::query()->orderByDesc('id');

        if ($enquiryId > 0) {
            $query->where('id', $enquiryId);
        }

        if ($email !== '') {
            $query->where(function ($inner) use ($email): void {
                $inner->whereRaw('LOWER(email) = ?', [$email])
                    ->orWhereRaw('LOWER(invoice_quote_email) = ?', [$email]);
            });
        }

        if ($latestBooked) {
            $query->whereNotNull('booking_submitted_at')
                ->orderByDesc('booking_submitted_at')
                ->orderByDesc('id');
        }

        $rows = $query->limit($limit)->get();

        return response()->json([
            'success' => true,
            'count' => $rows->count(),
            'latest_booked' => $latestBooked,
            'enquiries' => $rows->map(fn (Enquiry $enquiry) => $this->serializeEnquiry($enquiry))->values(),
        ]);
    }

    public function show(Request $request, Enquiry $enquiry): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        return response()->json([
            'success' => true,
            'enquiry' => $this->serializeEnquiry($enquiry, detailed: true),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        $validator = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:200'],
            'phone' => ['nullable', 'string', 'max:40'],
            'organisation' => ['nullable', 'string', 'max:200'],
            'enquiry_type' => ['nullable', 'string', 'in:training,equipment,guidance'],
            'extra_notes' => ['nullable', 'string', 'max:5000'],
            'assisted' => ['nullable', 'boolean'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $token = bin2hex(random_bytes(24));
        $formData = array_filter([
            'phone' => trim((string) ($data['phone'] ?? '')),
            'organisationCompany' => trim((string) ($data['organisation'] ?? '')),
            'source' => 'chatgpt_api',
        ], static fn ($value) => $value !== '');

        $enquiry = Enquiry::query()->create([
            'name' => trim((string) $data['name']),
            'email' => trim((string) $data['email']),
            'enquiry_type' => (string) ($data['enquiry_type'] ?? 'training'),
            'status' => 'in_progress',
            'organisation_company' => trim((string) ($data['organisation'] ?? '')) ?: null,
            'extra_notes' => trim((string) ($data['extra_notes'] ?? '')) ?: null,
            'form_data_json' => $formData,
            'resume_token' => $token,
        ]);

        EnquiryEvent::query()->create([
            'enquiry_id' => $enquiry->id,
            'event_type' => 'chatgpt_enquiry_created',
            'message' => 'Enquiry created via ChatGPT / Enquiry API.',
            'metadata' => [
                'source' => 'chatgpt_api',
                'assisted' => (bool) ($data['assisted'] ?? true),
            ],
            'created_at' => now(),
        ]);

        $formEditUrl = $enquiry->formEditUrl();
        $separator = str_contains($formEditUrl, '?') ? '&' : '?';

        return response()->json([
            'success' => true,
            'message' => 'Enquiry created.',
            'enquiry' => $this->serializeEnquiry($enquiry->fresh(), detailed: true),
            'form_edit_url' => $formEditUrl.$separator.'assisted=1',
        ], 201);
    }

    public function update(Request $request, Enquiry $enquiry): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        $validator = Validator::make($request->all(), [
            'name' => ['sometimes', 'string', 'max:200'],
            'email' => ['sometimes', 'email', 'max:200'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:40'],
            'organisation' => ['sometimes', 'nullable', 'string', 'max:200'],
            'extra_notes' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'invoice_quote_name' => ['sometimes', 'nullable', 'string', 'max:200'],
            'invoice_quote_email' => ['sometimes', 'nullable', 'email', 'max:200'],
            'preferred_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'preferred_time' => ['sometimes', 'nullable', 'date_format:H:i'],
            'date_not_sure' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'string', 'in:in_progress,submitted,contacted,quote_sent,quote_accepted,quote_won,failed'],
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $updates = [];
        $changed = [];

        foreach (['name', 'email', 'extra_notes', 'invoice_quote_name', 'invoice_quote_email', 'status'] as $field) {
            if (array_key_exists($field, $data)) {
                $value = is_string($data[$field]) ? trim($data[$field]) : $data[$field];
                $updates[$field] = $value === '' ? null : $value;
                $changed[] = $field;
            }
        }

        if (array_key_exists('organisation', $data)) {
            $updates['organisation_company'] = trim((string) ($data['organisation'] ?? '')) ?: null;
            $changed[] = 'organisation';
        }

        if (array_key_exists('date_not_sure', $data)) {
            $updates['date_not_sure'] = (bool) $data['date_not_sure'];
            if ($updates['date_not_sure']) {
                $updates['preferred_date_time'] = null;
            }
            $changed[] = 'date_not_sure';
        }

        if (array_key_exists('preferred_date', $data) || array_key_exists('preferred_time', $data)) {
            $date = trim((string) ($data['preferred_date'] ?? ''));
            $time = trim((string) ($data['preferred_time'] ?? ''));
            if ($date !== '') {
                $updates['preferred_date_time'] = $time !== '' ? $date.'T'.$time : $date;
                $updates['date_not_sure'] = false;
                $changed[] = 'preferred_date_time';
            } elseif (array_key_exists('preferred_date', $data) && $date === '') {
                $updates['preferred_date_time'] = null;
                $changed[] = 'preferred_date_time';
            }
        }

        $form = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];
        if (array_key_exists('phone', $data)) {
            $form['phone'] = trim((string) ($data['phone'] ?? ''));
            $updates['form_data_json'] = $form;
            $changed[] = 'phone';
        }

        if ($updates === []) {
            return response()->json([
                'success' => false,
                'message' => 'No editable fields were provided.',
            ], 422);
        }

        $enquiry->forceFill($updates)->save();

        EnquiryEvent::query()->create([
            'enquiry_id' => $enquiry->id,
            'event_type' => 'chatgpt_enquiry_updated',
            'message' => 'Enquiry updated via ChatGPT / Enquiry API ('.implode(', ', array_unique($changed)).').',
            'metadata' => [
                'source' => 'chatgpt_api',
                'changed' => array_values(array_unique($changed)),
            ],
            'created_at' => now(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Enquiry updated.',
            'enquiry' => $this->serializeEnquiry($enquiry->fresh(), detailed: true),
        ]);
    }

    public function resendQuote(Request $request, Enquiry $enquiry, EnquiryProcessRetry $retry): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        try {
            $result = $retry->resendOrSendQuoteEmail($enquiry);

            return response()->json([
                'success' => true,
                'message' => $result['message'],
                'sent' => $result['sent'],
                'resent' => $result['resent'],
                'to_email' => $result['to_email'],
                'enquiry' => $this->serializeEnquiry($enquiry->fresh()),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e instanceof RuntimeException ? 422 : 500);
        }
    }

    public function resendInvoice(Request $request, Enquiry $enquiry, EnquiryProcessRetry $retry): JsonResponse
    {
        if (! $this->tokenIsValid($request)) {
            return $this->unauthorizedResponse();
        }

        try {
            $result = $retry->emailXeroInvoiceToCustomer($enquiry);

            return response()->json([
                'success' => true,
                'message' => ! empty($result['resent'])
                    ? 'Invoice authorised and re-emailed to the customer.'
                    : 'Invoice emailed to the customer.',
                'emailed' => (bool) ($result['emailed'] ?? false),
                'resent' => (bool) ($result['resent'] ?? false),
                'to_email' => $result['to_email'] ?? null,
                'invoice_status' => $result['invoice_status'] ?? null,
                'enquiry' => $this->serializeEnquiry($enquiry->fresh()),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], $e instanceof RuntimeException ? 422 : 500);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeEnquiry(Enquiry $enquiry, bool $detailed = false): array
    {
        $form = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];
        $payload = [
            'id' => (int) $enquiry->id,
            'name' => (string) $enquiry->name,
            'email' => (string) $enquiry->email,
            'phone' => trim((string) ($form['phone'] ?? '')),
            'organisation' => (string) ($enquiry->organisation_company ?? ''),
            'enquiry_type' => (string) $enquiry->enquiry_type,
            'status' => (string) $enquiry->status,
            'status_label' => $enquiry->statusLabel(),
            'preferred_date_time' => (string) ($enquiry->preferred_date_time ?? ''),
            'preferred_date_label' => $enquiry->preferredDateTimeLabel(),
            'date_not_sure' => (bool) $enquiry->date_not_sure,
            'quote_email_sent_at' => optional($enquiry->quote_email_sent_at)?->toIso8601String(),
            'xero_quote_number' => (string) ($enquiry->xero_quote_number ?? ''),
            'xero_invoice_number' => (string) ($enquiry->xero_invoice_number ?? ''),
            'xero_invoice_sent_at' => optional($enquiry->xero_invoice_sent_at)?->toIso8601String(),
            'booking_submitted_at' => optional($enquiry->booking_submitted_at)?->toIso8601String(),
            'submitted_at' => optional($enquiry->submitted_at)?->toIso8601String(),
            'created_at' => optional($enquiry->created_at)?->toIso8601String(),
            'admin_url' => rtrim((string) config('app.url'), '/').'/admin/enquiries/'.$enquiry->id,
            'form_edit_url' => $enquiry->formEditUrl(),
            'booking_form_url' => $enquiry->bookingFormUrl(),
        ];

        if ($detailed) {
            $payload['invoice_quote_name'] = (string) ($enquiry->invoice_quote_name ?? '');
            $payload['invoice_quote_email'] = (string) ($enquiry->invoice_quote_email ?? '');
            $payload['extra_notes'] = (string) ($enquiry->extra_notes ?? '');
            $payload['attendees'] = $enquiry->attendees;
            $payload['matrix_attendees'] = $enquiry->matrix_attendees;
            $payload['quote_net_final'] = $enquiry->quote_net_final;
            $payload['xero_invoice_id'] = (string) ($enquiry->xero_invoice_id ?? '');
            $payload['xero_quote_id'] = (string) ($enquiry->xero_quote_id ?? '');
            $payload['has_booking_details'] = $enquiry->hasBookingDetails();
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function openapiDocument(string $base): array
    {
        $apiBase = $base.'/api/chatgpt';

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => 'Safer Handling Enquiry API (ChatGPT)',
                'version' => '1.0.0',
                'description' => 'Find, create, and edit Safer Handling enquiries; resend quote and invoice emails. Authenticate with the Enquiry API token from Admin → Integration settings.',
            ],
            'servers' => [
                ['url' => $apiBase],
            ],
            'security' => [
                ['BearerAuth' => []],
            ],
            'paths' => [
                '/enquiries/search' => [
                    'get' => [
                        'operationId' => 'searchEnquiries',
                        'summary' => 'Find enquiries by ID and/or email',
                        'description' => 'Lookup enquiries. Use latest_booked=true with an email to return the most recently booked enquiry for that address first.',
                        'parameters' => [
                            [
                                'name' => 'enquiry_id',
                                'in' => 'query',
                                'schema' => ['type' => 'integer'],
                                'description' => 'Exact enquiry ID',
                            ],
                            [
                                'name' => 'email',
                                'in' => 'query',
                                'schema' => ['type' => 'string', 'format' => 'email'],
                                'description' => 'Customer or invoice quote email',
                            ],
                            [
                                'name' => 'latest_booked',
                                'in' => 'query',
                                'schema' => ['type' => 'boolean', 'default' => false],
                                'description' => 'If true, only booked enquiries, newest booking first',
                            ],
                            [
                                'name' => 'limit',
                                'in' => 'query',
                                'schema' => ['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Matching enquiries'],
                            '401' => ['description' => 'Unauthorised'],
                            '422' => ['description' => 'Missing enquiry_id/email'],
                        ],
                    ],
                ],
                '/enquiries' => [
                    'post' => [
                        'operationId' => 'createEnquiry',
                        'summary' => 'Create a new enquiry',
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'required' => ['name', 'email'],
                                        'properties' => [
                                            'name' => ['type' => 'string'],
                                            'email' => ['type' => 'string', 'format' => 'email'],
                                            'phone' => ['type' => 'string'],
                                            'organisation' => ['type' => 'string'],
                                            'enquiry_type' => ['type' => 'string', 'enum' => ['training', 'equipment', 'guidance']],
                                            'extra_notes' => ['type' => 'string'],
                                            'assisted' => ['type' => 'boolean', 'default' => true],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '201' => ['description' => 'Created'],
                            '401' => ['description' => 'Unauthorised'],
                            '422' => ['description' => 'Validation failed'],
                        ],
                    ],
                ],
                '/enquiries/{enquiry_id}' => [
                    'get' => [
                        'operationId' => 'getEnquiry',
                        'summary' => 'Get one enquiry by ID',
                        'parameters' => [
                            [
                                'name' => 'enquiry_id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Enquiry'],
                            '401' => ['description' => 'Unauthorised'],
                            '404' => ['description' => 'Not found'],
                        ],
                    ],
                    'patch' => [
                        'operationId' => 'updateEnquiry',
                        'summary' => 'Edit enquiry contact / notes / status / preferred date',
                        'parameters' => [
                            [
                                'name' => 'enquiry_id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'requestBody' => [
                            'required' => true,
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'name' => ['type' => 'string'],
                                            'email' => ['type' => 'string', 'format' => 'email'],
                                            'phone' => ['type' => 'string'],
                                            'organisation' => ['type' => 'string'],
                                            'extra_notes' => ['type' => 'string'],
                                            'invoice_quote_name' => ['type' => 'string'],
                                            'invoice_quote_email' => ['type' => 'string', 'format' => 'email'],
                                            'preferred_date' => ['type' => 'string', 'format' => 'date'],
                                            'preferred_time' => ['type' => 'string', 'pattern' => '^([01]\\d|2[0-3]):[0-5]\\d$'],
                                            'date_not_sure' => ['type' => 'boolean'],
                                            'status' => [
                                                'type' => 'string',
                                                'enum' => ['in_progress', 'submitted', 'contacted', 'quote_sent', 'quote_accepted', 'quote_won', 'failed'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Updated'],
                            '401' => ['description' => 'Unauthorised'],
                            '404' => ['description' => 'Not found'],
                            '422' => ['description' => 'Validation failed'],
                        ],
                    ],
                ],
                '/enquiries/{enquiry_id}/resend-quote' => [
                    'post' => [
                        'operationId' => 'resendQuoteEmail',
                        'summary' => 'Send or resend the quote email',
                        'parameters' => [
                            [
                                'name' => 'enquiry_id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Quote emailed'],
                            '401' => ['description' => 'Unauthorised'],
                            '422' => ['description' => 'Not ready / failed'],
                        ],
                    ],
                ],
                '/enquiries/{enquiry_id}/resend-invoice' => [
                    'post' => [
                        'operationId' => 'resendInvoiceEmail',
                        'summary' => 'Authorise (if needed) and email / resend the Xero tax invoice PDF',
                        'parameters' => [
                            [
                                'name' => 'enquiry_id',
                                'in' => 'path',
                                'required' => true,
                                'schema' => ['type' => 'integer'],
                            ],
                        ],
                        'responses' => [
                            '200' => ['description' => 'Invoice emailed'],
                            '401' => ['description' => 'Unauthorised'],
                            '422' => ['description' => 'No invoice / failed'],
                        ],
                    ],
                ],
            ],
            'components' => [
                'securitySchemes' => [
                    'BearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'description' => 'Enquiry API token from Admin → Integration settings (Enquiry API).',
                    ],
                ],
            ],
        ];
    }
}
