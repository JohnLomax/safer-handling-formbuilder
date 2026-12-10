<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

trait AuthenticatesEnquiryApi
{
    private function tokenIsValid(Request $request): bool
    {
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

    private function unauthorizedResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Unauthorised. Set Enquiry API token in Admin → Integration settings, then send Authorization: Bearer YOUR_TOKEN.',
        ], 401);
    }
}
