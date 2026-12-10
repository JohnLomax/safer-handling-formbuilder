<?php

namespace App\Services;

use App\Models\Enquiry;
use App\Models\EnquiryEvent;
use RuntimeException;
use Throwable;

class EnquiryProcessRetry
{
    public function __construct()
    {
        $this->bootFormHelpers();
    }

    /**
     * @return list<string>
     */
    public function retryableActions(Enquiry $enquiry): array
    {
        $actions = [];

        if ($this->canRetryQuoteEmail($enquiry)) {
            $actions[] = 'quote_email';
        }

        if ($this->canRetryLeadNotification($enquiry)) {
            $actions[] = 'lead_notification';
        }

        if ($this->canRetryResumeEmail($enquiry)) {
            $actions[] = 'resume_email';
        }

        if ($this->canRetryBookingEmail($enquiry)) {
            $actions[] = 'booking_email';
        }

        if ($this->canRetryXeroInvoice($enquiry)) {
            $actions[] = 'xero_invoice';
        }

        if ($this->canSyncXeroInvoiceSent($enquiry)) {
            $actions[] = 'xero_invoice_sent';
        }

        if ($this->canRetryKajabiEnroll($enquiry)) {
            $actions[] = 'kajabi_enroll';
        }

        if ($this->canForgeResync($enquiry)) {
            $actions[] = 'forge_resync';
        }

        if ($this->canForgeCancel($enquiry)) {
            $actions[] = 'forge_cancel';
        }

        return $actions;
    }

    public function canRetryQuoteEmail(Enquiry $enquiry): bool
    {
        return in_array($enquiry->status, ['submitted', 'contacted', 'quote_sent', 'quote_accepted'], true)
            && $enquiry->quote_email_sent_at === null
            && ! $this->hasSuccessfulEvent($enquiry, 'quote_email_sent')
            && ($this->isTrainerFlow($enquiry) || $this->isOrganisationTrainingFlow($enquiry));
    }

    /**
     * Create and email a fresh Xero quote after the quote net changes (e.g. voucher apply/remove).
     * Blocked when the enquiry is already Quote Won.
     *
     * @return array{regenerated:bool,channel:?string,message:string}
     */
    public function regenerateQuoteAfterVoucherChange(Enquiry $enquiry): array
    {
        $this->bootFormHelpers();

        if ($enquiry->status === 'quote_won') {
            throw new RuntimeException('Can\'t apply a voucher because this enquiry is Quote Won.');
        }

        if (! $this->isTrainerFlow($enquiry) && ! $this->isOrganisationTrainingFlow($enquiry)) {
            return [
                'regenerated' => false,
                'channel' => null,
                'message' => 'This enquiry is not on a live-quote path.',
            ];
        }

        $hadQuote = $enquiry->quote_email_sent_at !== null
            || $enquiry->xero_quote_sent_at !== null
            || filled($enquiry->xero_quote_id)
            || $this->hasSuccessfulEvent($enquiry, 'quote_email_sent');

        if (! $hadQuote) {
            return [
                'regenerated' => false,
                'channel' => null,
                'message' => 'No quote has been sent yet — the next quote send will use the updated amount.',
            ];
        }

        if (! xeroEnabled() && ! brevoEmailEnabled()) {
            return [
                'regenerated' => false,
                'channel' => null,
                'message' => 'Xero/Brevo quote sending is disabled, so the quote was not regenerated.',
            ];
        }

        $enquiry->refresh();
        $quoteData = $this->buildQuoteEmailData($enquiry);
        if ($enquiry->quote_net_final !== null) {
            $quoteData['quoteValue'] = number_format((float) $enquiry->quote_net_final, 2, '.', '');
        } elseif ($enquiry->quote_net_original !== null && ! $enquiry->hasVoucher()) {
            $quoteData['quoteValue'] = number_format((float) $enquiry->quote_net_original, 2, '.', '');
        }

        if ($enquiry->hasVoucher()) {
            $quoteData['voucherCode'] = (string) ($enquiry->voucher_code ?: ($quoteData['voucherCode'] ?? ''));
            $quoteData['voucherAmount'] = $enquiry->voucher_amount !== null
                ? number_format((float) $enquiry->voucher_amount, 2, '.', '')
                : (string) ($quoteData['voucherAmount'] ?? '');
            $quoteData['quoteValueOriginal'] = $enquiry->quote_net_original !== null
                ? number_format((float) $enquiry->quote_net_original, 2, '.', '')
                : (string) ($quoteData['quoteValueOriginal'] ?? '');
            if ($enquiry->relationLoaded('voucher') && $enquiry->voucher) {
                $quoteData['voucherName'] = (string) $enquiry->voucher->name;
            } elseif (! isset($quoteData['voucherName'])) {
                $quoteData['voucherName'] = '';
            }
        } else {
            $quoteData['voucherCode'] = '';
            $quoteData['voucherName'] = '';
            $quoteData['voucherAmount'] = '';
            $quoteData['quoteValueOriginal'] = '';
        }

        $recipient = $this->invoiceQuoteRecipient($enquiry);
        $quoteData['enquiryId'] = (int) $enquiry->id;
        $quoteData['resumeToken'] = enquiryLoggerEnsureResumeToken((int) $enquiry->id);
        $quoteData['email'] = $recipient['email'];
        $quoteData['name'] = $recipient['name'];
        $quoteData['enquiryContactName'] = (string) $enquiry->name;
        $quoteData['enquiryContactEmail'] = (string) $enquiry->email;
        if ($recipient['custom']) {
            $form = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];
            $invoiceQuoteName = trim((string) ($enquiry->invoice_quote_name ?: ($form['invoiceQuoteName'] ?? '')));
            $invoiceQuoteEmail = trim((string) ($enquiry->invoice_quote_email ?: ($form['invoiceQuoteEmail'] ?? '')));
            if ($invoiceQuoteName !== '') {
                $quoteData['invoiceQuoteName'] = $invoiceQuoteName;
            }
            if ($invoiceQuoteEmail !== '') {
                $quoteData['invoiceQuoteEmail'] = $invoiceQuoteEmail;
            }
        }

        try {
            $result = sendQuoteToClient($recipient['email'], $recipient['name'], $quoteData);
            $enquiry->forceFill(['quote_email_sent_at' => now()])->save();

            if (($result['channel'] ?? '') === 'xero') {
                $quote = $result['xero']['quote'] ?? [];
                $contact = $result['xero']['contact'] ?? [];
                $enquiry->forceFill([
                    'xero_contact_id' => $contact['ContactID'] ?? $enquiry->xero_contact_id,
                    'xero_quote_id' => $quote['QuoteID'] ?? $enquiry->xero_quote_id,
                    'xero_quote_number' => $quote['QuoteNumber'] ?? $enquiry->xero_quote_number,
                    'xero_quote_sent_at' => now(),
                ])->save();

                $this->logEvent(
                    $enquiry,
                    'quote_email_sent',
                    'Xero quote regenerated and emailed after voucher change (PDF attached).',
                    [
                        'channel' => 'xero',
                        'regenerated' => true,
                        'reason' => 'voucher_change',
                        'xero_quote_id' => $quote['QuoteID'] ?? null,
                        'xero_quote_number' => $quote['QuoteNumber'] ?? null,
                        'xero_contact_id' => $contact['ContactID'] ?? null,
                        'subtotal' => $quote['SubTotal'] ?? null,
                        'vat' => $quote['TotalTax'] ?? null,
                        'total' => $quote['Total'] ?? null,
                        'brevo_message_id' => $result['brevo_message_id'] ?? null,
                        'email_kind' => 'quote',
                    ]
                );

                return [
                    'regenerated' => true,
                    'channel' => 'xero',
                    'message' => 'Xero quote regenerated and emailed to the customer.',
                ];
            }

            $this->logEvent(
                $enquiry,
                'quote_email_sent',
                'Quote confirmation regenerated and emailed after voucher change.',
                [
                    'channel' => 'brevo',
                    'regenerated' => true,
                    'reason' => 'voucher_change',
                    'brevo_message_id' => $result['brevo_message_id'] ?? null,
                    'email_kind' => 'quote',
                ]
            );

            return [
                'regenerated' => true,
                'channel' => 'brevo',
                'message' => 'Quote email regenerated and sent to the customer.',
            ];
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'quote_email_failed',
                'Could not regenerate quote after voucher change.',
                [
                    'regenerated' => false,
                    'reason' => 'voucher_change',
                    'error' => $e->getMessage(),
                ]
            );

            throw $e;
        }
    }

    /**
     * Send the quote email if not yet sent, or resend it if it was already emailed.
     *
     * @return array{sent:bool,resent:bool,channel:?string,to_email:?string,message:string}
     */
    public function resendOrSendQuoteEmail(Enquiry $enquiry): array
    {
        $this->bootFormHelpers();

        if ($this->canRetryQuoteEmail($enquiry)) {
            $this->retryQuoteEmail($enquiry);
            $enquiry->refresh();
            $recipient = $this->invoiceQuoteRecipient($enquiry);

            return [
                'sent' => true,
                'resent' => false,
                'channel' => null,
                'to_email' => $recipient['email'] !== '' ? $recipient['email'] : null,
                'message' => 'Quote email sent to the customer.',
            ];
        }

        $alreadySent = $enquiry->quote_email_sent_at !== null
            || $enquiry->xero_quote_sent_at !== null
            || filled($enquiry->xero_quote_id)
            || $this->hasSuccessfulEvent($enquiry, 'quote_email_sent');

        if (! $alreadySent) {
            throw new RuntimeException('This enquiry is not ready for a quote email (needs a submitted training quote path).');
        }

        if (! $this->isTrainerFlow($enquiry) && ! $this->isOrganisationTrainingFlow($enquiry)) {
            throw new RuntimeException('This enquiry is not on a live-quote path.');
        }

        if (! xeroEnabled() && ! brevoEmailEnabled()) {
            throw new RuntimeException('Quote sending is disabled (Xero/Brevo).');
        }

        $enquiry->refresh();
        $quoteData = $this->buildQuoteEmailData($enquiry);
        if ($enquiry->quote_net_final !== null) {
            $quoteData['quoteValue'] = number_format((float) $enquiry->quote_net_final, 2, '.', '');
        } elseif ($enquiry->quote_net_original !== null) {
            $quoteData['quoteValue'] = number_format((float) $enquiry->quote_net_original, 2, '.', '');
        }

        $recipient = $this->invoiceQuoteRecipient($enquiry);
        if ($recipient['email'] === '') {
            throw new RuntimeException('Enquiry has no email address to send the quote to.');
        }

        $quoteData['enquiryId'] = (int) $enquiry->id;
        $quoteData['resumeToken'] = enquiryLoggerEnsureResumeToken((int) $enquiry->id);
        $quoteData['email'] = $recipient['email'];
        $quoteData['name'] = $recipient['name'];
        $quoteData['enquiryContactName'] = (string) $enquiry->name;
        $quoteData['enquiryContactEmail'] = (string) $enquiry->email;

        try {
            $result = sendQuoteToClient($recipient['email'], $recipient['name'], $quoteData);
            $enquiry->forceFill(['quote_email_sent_at' => now()])->save();
            $channel = (string) ($result['channel'] ?? 'brevo');

            if ($channel === 'xero') {
                $quote = $result['xero']['quote'] ?? [];
                $contact = $result['xero']['contact'] ?? [];
                $enquiry->forceFill([
                    'xero_contact_id' => $contact['ContactID'] ?? $enquiry->xero_contact_id,
                    'xero_quote_id' => $quote['QuoteID'] ?? $enquiry->xero_quote_id,
                    'xero_quote_number' => $quote['QuoteNumber'] ?? $enquiry->xero_quote_number,
                    'xero_quote_sent_at' => now(),
                ])->save();
            }

            $this->logEvent(
                $enquiry,
                'quote_email_sent',
                'Quote email resent to the customer.',
                [
                    'channel' => $channel,
                    'resent' => true,
                    'reason' => 'api_resend',
                    'brevo_message_id' => $result['brevo_message_id'] ?? null,
                    'email_kind' => 'quote',
                    'to_email' => $recipient['email'],
                ]
            );

            return [
                'sent' => true,
                'resent' => true,
                'channel' => $channel,
                'to_email' => $recipient['email'],
                'message' => 'Quote email resent to '.$recipient['email'].'.',
            ];
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'quote_email_failed',
                'Could not resend quote email.',
                [
                    'resent' => true,
                    'reason' => 'api_resend',
                    'error' => $e->getMessage(),
                ]
            );

            throw $e;
        }
    }

    public function canRetryLeadNotification(Enquiry $enquiry): bool
    {
        return in_array($enquiry->status, ['submitted', 'contacted', 'quote_sent', 'quote_accepted'], true)
            && ! $this->hasSuccessfulEvent($enquiry, 'lead_notification_sent')
            && ($this->isTrainerFlow($enquiry) || $this->isOrganisationTrainingFlow($enquiry));
    }

    public function canRetryResumeEmail(Enquiry $enquiry): bool
    {
        $this->bootFormHelpers();

        return brevoResumeEmailEnabled()
            && trim((string) $enquiry->email) !== ''
            && trim((string) $enquiry->name) !== ''
            && $enquiry->resume_email_sent_at === null
            && ! $this->hasSuccessfulEvent($enquiry, 'resume_email_sent');
    }

    public function canRetryBookingEmail(Enquiry $enquiry): bool
    {
        return $this->canSendAcceptVenueEmail($enquiry)
            && $enquiry->booking_email_sent_at === null
            && ! $this->hasSuccessfulEvent($enquiry, 'booking_email_sent');
    }

    public function canResendResumeEmail(Enquiry $enquiry): bool
    {
        $this->bootFormHelpers();

        return brevoResumeEmailEnabled()
            && trim((string) $enquiry->email) !== ''
            && trim((string) $enquiry->name) !== ''
            && brevoApiKey() !== '';
    }

    public function canResendBookingEmail(Enquiry $enquiry): bool
    {
        // Resend while booking is incomplete and more than 1 day before preferred date.
        return $this->canSendAcceptVenueEmail($enquiry)
            && (
                $enquiry->booking_email_sent_at !== null
                || $this->hasSuccessfulEvent($enquiry, 'booking_email_sent')
                || $enquiry->quote_email_sent_at !== null
                || $enquiry->xero_quote_sent_at !== null
                || in_array($enquiry->status, ['quote_sent', 'quote_accepted'], true)
            );
    }

    /**
     * Shared gates for first-send and resend of the Accept Quote / venue details email.
     */
    public function canSendAcceptVenueEmail(Enquiry $enquiry): bool
    {
        if (brevoApiKey() === '') {
            return false;
        }

        if (trim((string) $enquiry->email) === '' || trim((string) $enquiry->name) === '') {
            return false;
        }

        if ($enquiry->booking_submitted_at !== null || $enquiry->hasBookingDetails()) {
            return false;
        }

        return $this->acceptVenueEmailWithinPreferredDateWindow($enquiry);
    }

    /**
     * Allowed until 1 day before the preferred date (days until preferred > 1).
     * If no preferred date is set, resend remains available.
     */
    public function acceptVenueEmailWithinPreferredDateWindow(Enquiry $enquiry): bool
    {
        if ($enquiry->date_not_sure) {
            return true;
        }

        $preferredDate = enquiryPreferredDateOnly((string) $enquiry->preferred_date_time);
        if ($preferredDate === '') {
            return true;
        }

        $daysUntil = enquiryPreferredDateDaysUntil($preferredDate);

        return $daysUntil === null || $daysUntil > 1;
    }

    public function acceptVenueEmailBlockedReason(Enquiry $enquiry): ?string
    {
        if ($enquiry->booking_submitted_at !== null || $enquiry->hasBookingDetails()) {
            return 'Booking details have already been completed.';
        }

        if (! $this->acceptVenueEmailWithinPreferredDateWindow($enquiry)) {
            return 'Cannot send within 1 day of the preferred date — contact the client directly.';
        }

        if (brevoApiKey() === '') {
            return 'Brevo API key is not configured.';
        }

        if (trim((string) $enquiry->email) === '' || trim((string) $enquiry->name) === '') {
            return 'Customer name and email are required.';
        }

        return null;
    }

    public function canRetryXeroInvoice(Enquiry $enquiry): bool
    {
        return xeroEnabled()
            && trim((string) $enquiry->xero_quote_id) !== ''
            && trim((string) $enquiry->xero_invoice_id) === ''
            && (
                $enquiry->booking_submitted_at !== null
                || $enquiry->terms_accepted_at !== null
                || $enquiry->status === 'quote_accepted'
                || $enquiry->hasBookingDetails()
            );
    }

    public function canSyncXeroInvoiceSent(Enquiry $enquiry): bool
    {
        // Allow first send and resend (authorise + email tax invoice PDF).
        return xeroEnabled()
            && trim((string) $enquiry->xero_invoice_id) !== '';
    }

    public function canRetryKajabiEnroll(Enquiry $enquiry): bool
    {
        if (! function_exists('kajabiEnabled') || ! kajabiEnabled()) {
            return false;
        }

        if ($enquiry->isKajabiDisabledForCourseCombination()) {
            return false;
        }

        $ready = $enquiry->status === 'quote_won'
            || $enquiry->xero_invoice_sent_at !== null
            || $this->hasSuccessfulEvent($enquiry, 'xero_invoice_sent')
            || $this->hasSuccessfulEvent($enquiry, 'monday_moved_quote_won')
            || $this->hasSuccessfulEvent($enquiry, 'kajabi_enroll_failed');

        if (! $ready) {
            return false;
        }

        // First enroll, or retry after a failed / partial student enrollment.
        return $enquiry->kajabi_enrolled_at === null
            || $this->hasSuccessfulEvent($enquiry, 'kajabi_enroll_failed');
    }

    public function retryKajabiEnroll(Enquiry $enquiry): void
    {
        if (! $this->canRetryKajabiEnroll($enquiry) && $enquiry->kajabi_enrolled_at === null) {
            throw new RuntimeException('Kajabi enrollment cannot be retried for this enquiry yet.');
        }

        $result = kajabiMaybeEnrollAfterQuoteWon((int) $enquiry->id, true);
        $enquiry->refresh();

        $enrolledCount = (int) ($result['enrolled_count'] ?? 0);
        if ($enrolledCount < 1 && empty($result['enrolled'])) {
            throw new RuntimeException((string) ($result['error'] ?? 'Kajabi enrollment failed.'));
        }

        if (! empty($result['error']) && $enrolledCount > 0) {
            throw new RuntimeException((string) $result['error']);
        }
    }

    public function canForgeResync(Enquiry $enquiry): bool
    {
        if (! function_exists('forgeEnabled') || ! forgeEnabled()) {
            return false;
        }

        if (trim((string) forgeWebhookUrl()) === '' || trim((string) forgeWebhookToken()) === '') {
            return false;
        }

        // Always allow when already synced (refresh / re-queue).
        if ($enquiry->forge_synced_at !== null) {
            return true;
        }

        // First sync: training enquiries with enough identifying data.
        return $enquiry->enquiry_type === 'training'
            && (
                trim((string) $enquiry->organisation_company) !== ''
                || trim((string) $enquiry->name) !== ''
                || is_array($enquiry->booking_details_json)
            );
    }

    public function canForgeCancel(Enquiry $enquiry): bool
    {
        if (! function_exists('forgeEnabled') || ! forgeEnabled()) {
            return false;
        }

        if ($enquiry->forge_synced_at === null) {
            return false;
        }

        $status = strtolower(trim((string) $enquiry->forge_booking_status));

        return $status !== 'cancelled' && $status !== 'canceled';
    }

    /**
     * @return array<string, mixed>
     */
    public function forgeResync(Enquiry $enquiry): array
    {
        if (! $this->canForgeResync($enquiry)) {
            throw new RuntimeException('Forge resync is not available for this enquiry.');
        }

        $result = forgeAdminResyncBooking((int) $enquiry->id);
        $enquiry->refresh();

        return is_array($result) ? $result : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function forgeCancel(Enquiry $enquiry): array
    {
        if (! $this->canForgeCancel($enquiry)) {
            throw new RuntimeException('Forge cancel is not available for this enquiry.');
        }

        $result = forgeAdminCancelBooking((int) $enquiry->id);
        $enquiry->refresh();

        return is_array($result) ? $result : [];
    }

    public function retryQuoteEmail(Enquiry $enquiry): void
    {
        if (! $this->canRetryQuoteEmail($enquiry)) {
            throw new RuntimeException('Quote email has already been sent, or cannot be sent for this enquiry.');
        }

        $quoteData = $this->buildQuoteEmailData($enquiry);
        $recipient = $this->invoiceQuoteRecipient($enquiry);
        $quoteData['enquiryId'] = (int) $enquiry->id;
        $quoteData['resumeToken'] = enquiryLoggerEnsureResumeToken((int) $enquiry->id);
        $quoteData['email'] = $recipient['email'];
        $quoteData['name'] = $recipient['name'];
        $quoteData['enquiryContactName'] = (string) $enquiry->name;
        $quoteData['enquiryContactEmail'] = (string) $enquiry->email;
        if ($recipient['custom']) {
            $form = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];
            $invoiceQuoteName = trim((string) ($enquiry->invoice_quote_name ?: ($form['invoiceQuoteName'] ?? '')));
            $invoiceQuoteEmail = trim((string) ($enquiry->invoice_quote_email ?: ($form['invoiceQuoteEmail'] ?? '')));
            if ($invoiceQuoteName !== '') {
                $quoteData['invoiceQuoteName'] = $invoiceQuoteName;
            }
            if ($invoiceQuoteEmail !== '') {
                $quoteData['invoiceQuoteEmail'] = $invoiceQuoteEmail;
            }
        }

        try {
            $result = sendQuoteToClient($recipient['email'], $recipient['name'], $quoteData);
            $enquiry->forceFill(['quote_email_sent_at' => now()])->save();
            if (($result['channel'] ?? '') === 'xero') {
                $quote = $result['xero']['quote'] ?? [];
                $contact = $result['xero']['contact'] ?? [];
                $enquiry->forceFill([
                    'status' => 'quote_sent',
                    'xero_contact_id' => $contact['ContactID'] ?? $enquiry->xero_contact_id,
                    'xero_quote_id' => $quote['QuoteID'] ?? $enquiry->xero_quote_id,
                    'xero_quote_number' => $quote['QuoteNumber'] ?? $enquiry->xero_quote_number,
                    'xero_quote_sent_at' => now(),
                ])->save();
                $this->logEvent(
                    $enquiry,
                    'quote_email_sent',
                    'Xero quote created and emailed to the customer via Brevo (PDF attached).',
                    [
                        'retried' => true,
                        'channel' => 'xero',
                        'xero_quote_id' => $quote['QuoteID'] ?? null,
                        'xero_quote_number' => $quote['QuoteNumber'] ?? null,
                        'xero_contact_id' => $contact['ContactID'] ?? null,
                        'subtotal' => $quote['SubTotal'] ?? null,
                        'vat' => $quote['TotalTax'] ?? null,
                        'total' => $quote['Total'] ?? null,
                        'status' => 'quote_sent',
                        'brevo_message_id' => $result['brevo_message_id'] ?? null,
                        'email_kind' => 'quote',
                    ]
                );

                try {
                    mondayMoveEnquiryToQuoteSentAfterXeroQuote((int) $enquiry->id);
                    $enquiry->unsetRelation('events');
                    $enquiry->refresh();
                } catch (Throwable $moveError) {
                    $this->logEvent(
                        $enquiry,
                        'monday_move_failed',
                        'Could not move enquiry to Monday group "Quote Sent" after Xero quote was emailed.',
                        ['retried' => true, 'error' => $moveError->getMessage()]
                    );
                }
            } else {
                $enquiry->forceFill(['status' => 'contacted'])->save();
                $this->logEvent(
                    $enquiry,
                    'quote_email_sent',
                    'Quote confirmation email resent to the customer via Brevo.',
                    [
                        'retried' => true,
                        'channel' => 'brevo',
                        'status' => 'contacted',
                        'brevo_message_id' => $result['brevo_message_id'] ?? null,
                        'email_kind' => 'quote',
                    ]
                );
            }
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'quote_email_failed',
                'Quote confirmation email could not be resent.',
                ['retried' => true, 'error' => $e->getMessage()]
            );

            throw $e;
        }
    }

    public function retryLeadNotification(Enquiry $enquiry): void
    {
        if (! $this->canRetryLeadNotification($enquiry)) {
            throw new RuntimeException('Lead notification has already been sent, or cannot be sent for this enquiry.');
        }

        $quoteData = $this->buildQuoteEmailData($enquiry);
        $post = $this->formPayload($enquiry);
        $leadData = buildNewLeadEmailData(
            (string) $enquiry->name,
            (string) $enquiry->email,
            (string) $enquiry->enquiry_type,
            (int) $enquiry->id,
            $this->isTrainerFlow($enquiry),
            $quoteData,
            $post
        );

        $officeEmail = brevoOfficeEmail();

        try {
            sendNewLeadNotificationViaBrevo($leadData);
            $this->logEvent(
                $enquiry,
                'lead_notification_sent',
                'New lead notification email resent to '.$officeEmail.' via Brevo.',
                ['retried' => true, 'office_email' => $officeEmail]
            );
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'lead_notification_failed',
                'New lead notification email to '.$officeEmail.' could not be resent.',
                [
                    'retried' => true,
                    'office_email' => $officeEmail,
                    'error' => $e->getMessage(),
                ]
            );

            throw $e;
        }
    }

    public function retryResumeEmail(Enquiry $enquiry): void
    {
        $this->bootFormHelpers();

        if (! brevoResumeEmailEnabled()) {
            throw new RuntimeException('Edit Enquiry Emails are disabled in Integration settings.');
        }

        if (! $this->canRetryResumeEmail($enquiry)) {
            throw new RuntimeException('Edit Enquiry Email has already been sent, or cannot be sent for this enquiry.');
        }

        if (brevoApiKey() === '') {
            throw new RuntimeException('Brevo API key is not configured.');
        }

        $token = $enquiry->resume_token;
        if (! is_string($token) || $token === '') {
            $token = bin2hex(random_bytes(16));
            $enquiry->forceFill(['resume_token' => $token])->save();
        }

        $resumeUrl = buildEnquiryResumeUrl((int) $enquiry->id, $token);
        if ($resumeUrl === '') {
            throw new RuntimeException('Form base URL is not configured.');
        }

        try {
            $messageId = sendResumeEnquiryEmailViaBrevo((string) $enquiry->email, (string) $enquiry->name, [
                'name' => (string) $enquiry->name,
                'email' => (string) $enquiry->email,
                'enquiryId' => (int) $enquiry->id,
                'enquiryType' => (string) $enquiry->enquiry_type,
                'resumeUrl' => $resumeUrl,
            ]);
            $enquiry->forceFill(['resume_email_sent_at' => now()])->save();
            $this->logEvent(
                $enquiry,
                'resume_email_sent',
                'Edit Enquiry Email resent so the customer can return to their saved form.',
                [
                    'retried' => true,
                    'email_kind' => 'resume',
                    'brevo_message_id' => $messageId !== '' ? $messageId : null,
                ]
            );

            try {
                mondayMoveEnquiryToBeingContactedAfterEditEmail((int) $enquiry->id);
                $enquiry->unsetRelation('events');
            } catch (Throwable $moveError) {
                $this->logEvent(
                    $enquiry,
                    'monday_move_failed',
                    'Could not move enquiry to Monday group "Being Contacted" after Edit Enquiry Email was sent.',
                    [
                        'retried' => true,
                        'monday_item_id' => $enquiry->monday_item_id,
                        'error' => $moveError->getMessage(),
                    ]
                );
            }
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'resume_email_failed',
                'Edit Enquiry Email could not be resent.',
                ['retried' => true, 'error' => $e->getMessage()]
            );

            throw $e;
        }
    }

    public function retryBookingEmail(Enquiry $enquiry): void
    {
        if (! $this->canRetryBookingEmail($enquiry)) {
            throw new RuntimeException(
                $this->acceptVenueEmailBlockedReason($enquiry)
                    ?? 'Accept Quote / venue details email has already been sent, or cannot be sent for this enquiry.'
            );
        }

        try {
            $sent = maybeSendBookingDetailsEmail(
                (int) $enquiry->id,
                (string) $enquiry->name,
                (string) $enquiry->email,
                true
            );
            if (! $sent) {
                throw new RuntimeException('Accept Quote / venue details email could not be sent.');
            }
            $enquiry->forceFill(['booking_email_sent_at' => now()])->save();
            $enquiry->unsetRelation('events');
            $enquiry->refresh();
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'booking_email_failed',
                'Accept Quote / venue details email could not be sent.',
                ['retried' => true, 'error' => $e->getMessage()]
            );

            throw $e;
        }
    }

    public function resendResumeEmail(Enquiry $enquiry): void
    {
        if (! $this->canResendResumeEmail($enquiry)) {
            throw new RuntimeException('Edit Enquiry Email cannot be resent for this enquiry.');
        }

        try {
            $sent = maybeSendResumeEnquiryEmail(
                (int) $enquiry->id,
                (string) $enquiry->name,
                (string) $enquiry->email,
                (string) $enquiry->enquiry_type,
                true
            );
            if (! $sent) {
                throw new RuntimeException('Edit Enquiry Email could not be resent.');
            }
            $enquiry->forceFill(['resume_email_sent_at' => now()])->save();
            $enquiry->unsetRelation('events');
            $enquiry->refresh();
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'resume_email_failed',
                'Edit Enquiry Email could not be resent.',
                ['resent' => true, 'error' => $e->getMessage()]
            );

            throw $e;
        }
    }

    public function resendBookingEmail(Enquiry $enquiry): void
    {
        if (! $this->canResendBookingEmail($enquiry)) {
            throw new RuntimeException(
                $this->acceptVenueEmailBlockedReason($enquiry)
                    ?? 'Accept Quote / venue details email cannot be resent for this enquiry.'
            );
        }

        try {
            $sent = maybeSendBookingDetailsEmail(
                (int) $enquiry->id,
                (string) $enquiry->name,
                (string) $enquiry->email,
                true
            );
            if (! $sent) {
                throw new RuntimeException('Accept Quote / venue details email could not be resent.');
            }
            $enquiry->forceFill(['booking_email_sent_at' => now()])->save();
            $enquiry->unsetRelation('events');
            $enquiry->refresh();
        } catch (Throwable $e) {
            $this->logEvent(
                $enquiry,
                'booking_email_failed',
                'Accept Quote / venue details email could not be resent.',
                ['resent' => true, 'error' => $e->getMessage()]
            );

            throw $e;
        }
    }

    public function retryXeroInvoice(Enquiry $enquiry): void
    {
        if (! $this->canRetryXeroInvoice($enquiry)) {
            throw new RuntimeException('A Xero draft invoice cannot be created for this enquiry.');
        }

        $details = is_array($enquiry->booking_details_json) ? $enquiry->booking_details_json : [];

        $invoice = xeroMaybeCreateDraftInvoiceAfterQuoteAccepted((int) $enquiry->id, $details);
        $enquiry->unsetRelation('events');
        $enquiry->refresh();

        if ($invoice === null && trim((string) $enquiry->xero_invoice_id) === '') {
            throw new RuntimeException('Xero draft invoice was not created.');
        }
    }

    /**
     * Email the Xero invoice PDF to the customer (Brevo). Customer delivery is the source of truth.
     *
     * @return array<string, mixed>
     */
    public function emailXeroInvoiceToCustomer(Enquiry $enquiry): array
    {
        if (! $this->canSyncXeroInvoiceSent($enquiry)) {
            throw new RuntimeException('This enquiry has no Xero invoice to email.');
        }

        $result = xeroEmailInvoiceToCustomer((int) $enquiry->id);
        $enquiry->unsetRelation('events');
        $enquiry->refresh();

        return $result;
    }

    /**
     * @deprecated Prefer emailXeroInvoiceToCustomer — kept for webhook/manual Xero-status sync.
     *
     * @return array{processed:bool,sent:bool,already_sent:bool,invoice_status:?string,monday_quote_won:?array,monday_courses_ongoing:?array}
     */
    public function syncXeroInvoiceSent(Enquiry $enquiry): array
    {
        return $this->emailXeroInvoiceToCustomer($enquiry);
    }

    public function retryFromFailedEvent(Enquiry $enquiry, EnquiryEvent $event): string
    {
        $processKey = $event->processKey();
        if ($processKey !== null) {
            $successType = match ($processKey) {
                'xero_invoice' => 'xero_invoice_created',
                'xero_invoice_sent' => 'xero_invoice_sent',
                'monday_courses_ongoing' => 'monday_courses_ongoing_created',
                'monday_booking' => 'monday_booking_synced',
                'kajabi_enroll' => 'kajabi_enrolled',
                'forge_booking' => 'forge_booking_synced',
                default => $processKey.'_sent',
            };
            if ($processKey !== 'forge_booking'
                && (
                    $this->hasSuccessfulEvent($enquiry, $successType)
                    || ($processKey === 'xero_invoice_sent' && $this->hasSuccessfulEvent($enquiry, 'xero_invoice_emailed'))
                    || ($processKey === 'monday_courses_ongoing' && $this->hasSuccessfulEvent($enquiry, 'monday_courses_ongoing_synced'))
                )) {
                throw new RuntimeException('This step has already completed successfully.');
            }
        }

        return match ($event->event_type) {
            'quote_email_failed' => tap('quote_email', fn () => $this->retryQuoteEmail($enquiry)),
            'lead_notification_failed' => tap('lead_notification', fn () => $this->retryLeadNotification($enquiry)),
            'resume_email_failed' => tap('resume_email', fn () => $this->retryResumeEmail($enquiry)),
            'booking_email_failed' => tap('booking_email', fn () => $this->retryBookingEmail($enquiry)),
            'xero_invoice_failed' => tap('xero_invoice', fn () => $this->retryXeroInvoice($enquiry)),
            'xero_invoice_email_failed' => tap('xero_invoice_sent', fn () => $this->emailXeroInvoiceToCustomer($enquiry)),
            'monday_courses_ongoing_failed' => tap('monday_courses_ongoing', fn () => $this->retryMondayCoursesOngoing($enquiry)),
            'monday_booking_sync_failed' => tap('monday_booking', fn () => $this->retryMondayBookingSync($enquiry)),
            'kajabi_enroll_failed' => tap('kajabi_enroll', fn () => $this->retryKajabiEnroll($enquiry)),
            'forge_booking_sync_failed' => tap('forge_resync', fn () => $this->forgeResync($enquiry)),
            default => throw new RuntimeException('This journey step cannot be retried.'),
        };
    }

    public function retryMondayCoursesOngoing(Enquiry $enquiry): void
    {
        $details = is_array($enquiry->booking_details_json) ? $enquiry->booking_details_json : [];
        $result = mondaySyncCoursesOngoingBookingItem((int) $enquiry->id, $details);
        $enquiry->unsetRelation('events');
        $enquiry->refresh();

        if (empty($result['itemId'])) {
            throw new RuntimeException('Client Booking Form (Courses Ongoing) record was not created.');
        }
    }

    public function retryMondayBookingSync(Enquiry $enquiry): void
    {
        $details = is_array($enquiry->booking_details_json) ? $enquiry->booking_details_json : [];
        if ($details === []) {
            throw new RuntimeException('No booking details are stored for this enquiry.');
        }

        $result = mondaySyncBookingDetails((int) $enquiry->id, $details);
        $enquiry->unsetRelation('events');
        $enquiry->refresh();

        if (empty($result['itemId']) && empty($result['moved'])) {
            // Sync may succeed without move; only fail if nothing useful happened and an error path was expected.
        }
    }

    private function hasSuccessfulEvent(Enquiry $enquiry, string $eventType): bool
    {
        if ($enquiry->relationLoaded('events')) {
            return $enquiry->events->contains(
                fn (EnquiryEvent $event): bool => $event->event_type === $eventType
            );
        }

        return $enquiry->events()
            ->where('event_type', $eventType)
            ->exists();
    }

    /**
     * @return array<string, mixed>
     */
    private function buildQuoteEmailData(Enquiry $enquiry): array
    {
        $post = $this->formPayload($enquiry);
        $recipient = $this->invoiceQuoteRecipient($enquiry);

        return buildQuoteEmailDataFromSubmission($post, $recipient['name'], $recipient['email']);
    }

    /**
     * @return array{name:string,email:string,custom:bool}
     */
    private function invoiceQuoteRecipient(Enquiry $enquiry): array
    {
        require_once dirname(base_path()).'/enquiry_logger.php';

        $form = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];

        return enquiryResolveInvoiceQuoteRecipient(
            $form,
            [
                'invoice_quote_name' => $enquiry->invoice_quote_name,
                'invoice_quote_email' => $enquiry->invoice_quote_email,
            ],
            (string) $enquiry->name,
            (string) $enquiry->email
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function formPayload(Enquiry $enquiry): array
    {
        $payload = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];

        $payload['name'] = $payload['name'] ?? $enquiry->name;
        $payload['email'] = $payload['email'] ?? $enquiry->email;
        if (filled($enquiry->invoice_quote_name)) {
            $payload['invoiceQuoteName'] = (string) $enquiry->invoice_quote_name;
        }
        if (filled($enquiry->invoice_quote_email)) {
            $payload['invoiceQuoteEmail'] = (string) $enquiry->invoice_quote_email;
        }
        $payload['enquiryType'] = $payload['enquiryType'] ?? $enquiry->enquiry_type;
        $payload['audienceType'] = $payload['audienceType'] ?? $enquiry->audience_type;
        $payload['personalGoal'] = $payload['personalGoal'] ?? $enquiry->personal_goal;
        $payload['trainerCourseSelect'] = $payload['trainerCourseSelect'] ?? $enquiry->trainer_course_select;
        $payload['trainerAttendees'] = $payload['trainerAttendees'] ?? $enquiry->trainer_attendees;
        $payload['sector'] = $payload['sector'] ?? $enquiry->sector;
        $payload['orgCourse'] = $payload['orgCourse'] ?? $enquiry->org_course;
        $payload['courseFormat'] = $payload['courseFormat'] ?? $enquiry->course_format;
        $payload['formatSubOption'] = $payload['formatSubOption'] ?? $enquiry->format_sub_option;
        $payload['matrixAttendees'] = $payload['matrixAttendees'] ?? $enquiry->matrix_attendees;
        $payload['organisationCompany'] = $payload['organisationCompany'] ?? $enquiry->organisation_company;
        $payload['attendees'] = $payload['attendees'] ?? $enquiry->attendees;
        $payload['extraNotes'] = $payload['extraNotes'] ?? $enquiry->extra_notes;
        if (! isset($payload['quoteValue']) || trim((string) $payload['quoteValue']) === '') {
            // Keep any stored quote value from the original submission payload.
            $payload['quoteValue'] = $payload['quoteValue'] ?? '';
        }

        // Prefer enquiry voucher columns so regenerated Xero descriptions stay accurate.
        if ($enquiry->hasVoucher()) {
            $payload['voucherCode'] = (string) ($enquiry->voucher_code ?: ($payload['voucherCode'] ?? ''));
            if ($enquiry->voucher_amount !== null) {
                $payload['voucherAmount'] = number_format((float) $enquiry->voucher_amount, 2, '.', '');
            }
            if ($enquiry->quote_net_original !== null) {
                $payload['quoteValueOriginal'] = number_format((float) $enquiry->quote_net_original, 2, '.', '');
            }
            if ($enquiry->quote_net_final !== null) {
                $payload['quoteValue'] = number_format((float) $enquiry->quote_net_final, 2, '.', '');
            }
        } else {
            unset($payload['voucherCode'], $payload['voucherName'], $payload['voucherAmount'], $payload['quoteValueOriginal']);
        }

        // Enquiry columns are the source of truth for preferred date. Stale
        // form_data_json (e.g. leftover dateNotSure) was causing quote emails to
        // show a different date — or none — vs admin.
        unset($payload['dateNotSure'], $payload['preferredDateTime'], $payload['preferredDate'], $payload['preferredTime']);
        if ($enquiry->date_not_sure) {
            $payload['dateNotSure'] = 'on';
        } elseif (filled($enquiry->preferred_date_time)) {
            $payload['preferredDateTime'] = $enquiry->preferred_date_time;
            $payload['preferredDate'] = $enquiry->preferred_date_time;
        }

        if ($enquiry->booking_via_company && ! isset($payload['bookingViaCompany'])) {
            $payload['bookingViaCompany'] = '1';
        }

        return $payload;
    }

    private function isTrainerFlow(Enquiry $enquiry): bool
    {
        return $enquiry->audience_type === 'me' && $enquiry->personal_goal === 'becomeTrainer';
    }

    private function isOrganisationTrainingFlow(Enquiry $enquiry): bool
    {
        if ($enquiry->enquiry_type !== 'training') {
            return false;
        }

        if ($enquiry->audience_type === 'organisation') {
            return true;
        }

        return $enquiry->audience_type === 'me'
            && in_array((string) $enquiry->personal_goal, ['bookCourse', ''], true);
    }

    /**
     * @param  array<string, mixed>|null  $metadata
     */
    private function logEvent(Enquiry $enquiry, string $eventType, string $message, ?array $metadata = null): void
    {
        EnquiryEvent::query()->create([
            'enquiry_id' => $enquiry->id,
            'event_type' => $eventType,
            'message' => $message,
            'metadata' => $metadata,
            'created_at' => now(),
        ]);
    }

    private function bootFormHelpers(): void
    {
        static $booted = false;
        if ($booted) {
            return;
        }

        $root = dirname(base_path());
        require_once $root.'/config.php';
        require_once $root.'/enquiry_logger.php';
        require_once $root.'/monday_helpers.php';
        require_once $root.'/brevo_email.php';
        require_once $root.'/xero.php';
        require_once $root.'/kajabi.php';
        require_once $root.'/forge_webhook.php';
        $booted = true;
    }
}
