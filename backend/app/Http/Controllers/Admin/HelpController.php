<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use Illuminate\View\View;

class HelpController extends Controller
{
    public function index(): View
    {
        $settings = Setting::allCached();
        $unitPrice = trim((string) ($settings['additional_attendee_unit_price'] ?? '80'));
        if ($unitPrice === '' || ! is_numeric($unitPrice)) {
            $unitPrice = '80';
        }

        $appUrl = rtrim((string) config('app.url'), '/');

        return view('admin.help.index', [
            'attendeesApiUrl' => $appUrl.'/api/enquiries/{id}/attendees',
            'attendeesApiTokenConfigured' => trim((string) ($settings['enquiry_api_token'] ?? '')) !== '',
            'additionalAttendeeUnitPrice' => number_format((float) $unitPrice, 2, '.', ''),
            'chatgptOpenApiUrl' => $appUrl.'/api/chatgpt/openapi.json',
            'chatgptSearchUrl' => $appUrl.'/api/chatgpt/enquiries/search',
            'chatgptApiTokenConfigured' => trim((string) ($settings['enquiry_api_token'] ?? '')) !== '',
        ]);
    }
}
