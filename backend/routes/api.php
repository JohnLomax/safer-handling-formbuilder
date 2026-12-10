<?php

use App\Http\Controllers\Api\BrevoWebhookController;
use App\Http\Controllers\Api\ChatGptEnquiryController;
use App\Http\Controllers\Api\EnquiryAttendeesController;
use App\Http\Controllers\Api\TrainingMatrixController;
use App\Http\Controllers\Api\XeroWebhookController;
use Illuminate\Support\Facades\Route;

Route::get('/training-matrix', [TrainingMatrixController::class, 'index']);

// Xero developer portal → Webhooks delivery URL (must be public HTTPS).
Route::post('/xero/webhooks', XeroWebhookController::class)->name('api.xero.webhooks');

// Brevo transactional webhooks (opened / uniqueOpened) for enquiry email read status.
Route::post('/brevo/webhooks', BrevoWebhookController::class)->name('api.brevo.webhooks');

// External systems (e.g. Forge): add attendees + create additional Xero invoice (£80/attendee by default).
Route::post('/enquiries/{enquiry}/attendees', [EnquiryAttendeesController::class, 'store'])
    ->middleware('log.enquiry.api')
    ->name('api.enquiries.attendees.store');

// ChatGPT Custom GPT Actions — same Enquiry API token as attendees endpoint.
Route::prefix('chatgpt')->name('api.chatgpt.')->middleware('log.enquiry.api')->group(function () {
    Route::get('/openapi.json', [ChatGptEnquiryController::class, 'openapi'])->name('openapi');
    Route::get('/enquiries/search', [ChatGptEnquiryController::class, 'search'])->name('enquiries.search');
    Route::post('/enquiries', [ChatGptEnquiryController::class, 'store'])->name('enquiries.store');
    Route::get('/enquiries/{enquiry}', [ChatGptEnquiryController::class, 'show'])->name('enquiries.show');
    Route::patch('/enquiries/{enquiry}', [ChatGptEnquiryController::class, 'update'])->name('enquiries.update');
    Route::post('/enquiries/{enquiry}/resend-quote', [ChatGptEnquiryController::class, 'resendQuote'])->name('enquiries.resend-quote');
    Route::post('/enquiries/{enquiry}/resend-invoice', [ChatGptEnquiryController::class, 'resendInvoice'])->name('enquiries.resend-invoice');
    Route::post('/enquiries/{enquiry}/attendees', [ChatGptEnquiryController::class, 'addAttendees'])->name('enquiries.attendees');
});
