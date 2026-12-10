@php
    $booking = is_array($enquiry->booking_details_json) ? $enquiry->booking_details_json : [];
    $formData = is_array($enquiry->form_data_json) ? $enquiry->form_data_json : [];
    $defaultInvoiceName = $booking['invoiceName']
        ?? ($enquiry->invoice_quote_name ?: null)
        ?? ($formData['invoiceQuoteName'] ?? null)
        ?? $enquiry->name;
    $defaultInvoiceEmail = $booking['invoiceEmail']
        ?? ($enquiry->invoice_quote_email ?: null)
        ?? ($formData['invoiceQuoteEmail'] ?? null)
        ?? $enquiry->email;
    $formId = $formId ?? 'booking-edit-form';
@endphp

<form
    id="{{ $formId }}"
    method="POST"
    action="{{ route('admin.enquiries.booking.update', $enquiry) }}"
    enctype="multipart/form-data"
    class="space-y-4"
>
    @csrf

    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <x-input-label for="bookerName" value="Booker name" />
            <x-text-input id="bookerName" name="bookerName" type="text" class="mt-1 block w-full" :value="old('bookerName', $booking['bookerName'] ?? $enquiry->name)" required />
        </div>
        <div>
            <x-input-label for="organisation" value="Organisation" />
            <x-text-input id="organisation" name="organisation" type="text" class="mt-1 block w-full" :value="old('organisation', $booking['organisation'] ?? $enquiry->organisation_company)" />
        </div>
        <div>
            <x-input-label for="email" value="Email" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $booking['email'] ?? $enquiry->email)" required />
        </div>
        <div>
            <x-input-label for="phone" value="Phone" />
            <x-text-input id="phone" name="phone" type="text" class="mt-1 block w-full" :value="old('phone', $booking['phone'] ?? '')" required />
        </div>
    </div>

    @php
        $defaultNotSure = (bool) old(
            'dateNotSure',
            ! empty($booking['dateNotSure'])
                || (
                    $enquiry->date_not_sure
                    && trim((string) ($booking['preferredDate'] ?? '')) === ''
                    && ! preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $enquiry->preferred_date_time)
                )
        );
        $preferredDateValue = old(
            'preferredDate',
            $defaultNotSure
                ? ''
                : (
                    $booking['preferredDate']
                        ?? (preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $enquiry->preferred_date_time, $m) ? $m[0] : '')
                )
        );
        $preferredTimeSource = (string) old(
            'preferredTime',
            $booking['preferredTime']
                ?? (
                    preg_match('/T([01]\d|2[0-3]):([0-5]\d)/', str_replace(' ', 'T', (string) $enquiry->preferred_date_time), $tm)
                        ? sprintf('%02d:%02d', (int) $tm[1], (int) $tm[2])
                        : ''
                )
        );
        $preferredTimeValue = $defaultNotSure ? '' : $preferredTimeSource;
    @endphp
    <div
        x-data="{
            notSure: {{ $defaultNotSure ? 'true' : 'false' }},
            sync() {
                if (this.notSure) {
                    this.$refs.preferredDate.value = '';
                    this.$refs.preferredDate.disabled = true;
                    this.$refs.preferredDate.required = false;
                    if (this.$refs.preferredTime) {
                        this.$refs.preferredTime.value = '';
                        this.$refs.preferredTime.disabled = true;
                    }
                } else {
                    this.$refs.preferredDate.disabled = false;
                    this.$refs.preferredDate.required = true;
                    if (this.$refs.preferredTime) {
                        this.$refs.preferredTime.disabled = false;
                    }
                }
            }
        }"
        x-init="sync()"
        class="space-y-2"
    >
        <x-input-label for="preferredDate" value="Preferred date" />
        <x-text-input
            id="preferredDate"
            name="preferredDate"
            type="date"
            class="mt-1 block w-full"
            x-ref="preferredDate"
            :value="$preferredDateValue"
            x-on:input="if ($event.target.value) { notSure = false; sync(); }"
        />
        <div class="mt-2">
            <x-input-label for="preferredTime" value="Session time" />
            <x-text-input
                id="preferredTime"
                name="preferredTime"
                type="time"
                class="mt-1 block w-full"
                x-ref="preferredTime"
                :value="$preferredTimeValue"
            />
            <p class="mt-1 text-xs text-sh-mid">Admins can set any time here. Matrix default times are locked for customers on the public form.</p>
        </div>
        <label class="mt-2 flex items-center gap-2 text-sm text-sh-text">
            <input
                type="checkbox"
                name="dateNotSure"
                value="1"
                class="rounded border-sh-border text-brand focus:ring-brand/30"
                x-model="notSure"
                x-on:change="sync()"
            />
            <span>Not sure on date yet</span>
        </label>
        <p class="mt-1 text-xs text-sh-mid">Customers can leave this as “not sure yet”. You can set or update the preferred date here at any time — shown on the Accept &amp; add venue form. Within 2 days of a set date, customers cannot change it online.</p>
    </div>

    <div>
        <x-input-label for="venueAddress" value="Training venue address" />
        <textarea id="venueAddress" name="venueAddress" rows="3" class="mt-1 block w-full rounded-[10px] border border-[#b7d3ee] px-3 py-2 text-sm shadow-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" required>{{ old('venueAddress', $booking['venueAddress'] ?? '') }}</textarea>
    </div>

    @php
        $defaultStudentNames = old('studentNames');
        if ($defaultStudentNames === null) {
            $defaultStudentNames = trim((string) ($booking['studentNames'] ?? ''));
            if ($defaultStudentNames === '' && empty($booking['delegates'])) {
                $defaultStudentNames = trim((string) ($enquiry->name ?? ''));
            } elseif ($defaultStudentNames === '' && ! empty($booking['delegates']) && is_array($booking['delegates'])) {
                $defaultStudentNames = implode("\n", array_values(array_filter(array_map(
                    static fn ($d): string => is_array($d) ? trim((string) ($d['name'] ?? '')) : '',
                    $booking['delegates']
                ))));
            }
        }
        $defaultStudentEmails = old('studentEmails');
        if ($defaultStudentEmails === null) {
            $defaultStudentEmails = trim((string) ($booking['studentEmails'] ?? ''));
            if ($defaultStudentEmails === '' && empty($booking['delegates'])) {
                $defaultStudentEmails = trim((string) ($enquiry->email ?? ''));
            } elseif ($defaultStudentEmails === '' && ! empty($booking['delegates']) && is_array($booking['delegates'])) {
                $defaultStudentEmails = implode("\n", array_values(array_filter(array_map(
                    static fn ($d): string => is_array($d) ? trim((string) ($d['email'] ?? '')) : '',
                    $booking['delegates']
                ))));
            }
        }
    @endphp
    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <x-input-label for="studentNames" value="Student names (one per line)" />
            <textarea id="studentNames" name="studentNames" rows="5" class="mt-1 block w-full rounded-[10px] border border-[#b7d3ee] px-3 py-2 text-sm shadow-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" placeholder="Pre-filled with the booker — remove or add lines as needed">{{ $defaultStudentNames }}</textarea>
            <p class="mt-1 text-xs text-sh-mid">Required unless a delegate file is uploaded. Kajabi enrolls these people. The booker is pre-filled and can be removed.</p>
            <x-input-error :messages="$errors->get('studentNames')" class="mt-2" />
        </div>
        <div>
            <x-input-label for="studentEmails" value="Student emails (one per line)" />
            <textarea id="studentEmails" name="studentEmails" rows="5" class="mt-1 block w-full rounded-[10px] border border-[#b7d3ee] px-3 py-2 text-sm shadow-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" placeholder="Matching emails, one per line">{{ $defaultStudentEmails }}</textarea>
            <x-input-error :messages="$errors->get('studentEmails')" class="mt-2" />
        </div>
    </div>

    <div>
        <x-input-label for="studentNamesFile" value="Delegate file upload" />
        <input id="studentNamesFile" name="studentNamesFile" type="file" class="mt-1 block w-full text-sm" accept=".csv,.xlsx,.xls,.txt,.pdf,.doc,.docx" />
        <p class="mt-1 text-xs text-sh-mid">Use this instead of typing names/emails for larger groups. Required if names and emails are left blank.</p>
        @if (! empty($booking['studentNamesFile']['originalName']))
            <p class="mt-1 text-xs text-sh-mid">Current file: {{ $booking['studentNamesFile']['originalName'] }}</p>
        @endif
        <x-input-error :messages="$errors->get('studentNamesFile')" class="mt-2" />
    </div>

    <div>
        <x-input-label for="specialRequests" value="Special requests" />
        <textarea id="specialRequests" name="specialRequests" rows="3" class="mt-1 block w-full rounded-[10px] border border-[#b7d3ee] px-3 py-2 text-sm shadow-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30">{{ old('specialRequests', $booking['specialRequests'] ?? '') }}</textarea>
    </div>

    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <x-input-label for="invoiceName" value="Invoice name" />
            <x-text-input id="invoiceName" name="invoiceName" type="text" class="mt-1 block w-full" :value="old('invoiceName', $defaultInvoiceName)" required />
        </div>
        <div>
            <x-input-label for="invoiceEmail" value="Invoice email" />
            <x-text-input id="invoiceEmail" name="invoiceEmail" type="email" class="mt-1 block w-full" :value="old('invoiceEmail', $defaultInvoiceEmail)" required />
        </div>
    </div>

    <div>
        <x-input-label for="invoiceAddress" value="Invoice address" />
        <textarea id="invoiceAddress" name="invoiceAddress" rows="3" class="mt-1 block w-full rounded-[10px] border border-[#b7d3ee] px-3 py-2 text-sm shadow-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" required>{{ old('invoiceAddress', $booking['invoiceAddress'] ?? '') }}</textarea>
    </div>

    <div class="grid gap-4 sm:grid-cols-2">
        <div>
            <x-input-label for="invoicePhone" value="Invoice phone" />
            <x-text-input id="invoicePhone" name="invoicePhone" type="text" class="mt-1 block w-full" :value="old('invoicePhone', $booking['invoicePhone'] ?? '')" />
        </div>
        <div>
            <x-input-label for="purchaseOrderNumber" value="Purchase order number" />
            <x-text-input id="purchaseOrderNumber" name="purchaseOrderNumber" type="text" class="mt-1 block w-full" :value="old('purchaseOrderNumber', $booking['purchaseOrderNumber'] ?? '')" />
        </div>
    </div>

    <label class="flex items-start gap-3 rounded-[10px] border border-sh-border bg-white/70 p-3 text-sm text-sh-text">
        <input type="checkbox" name="venueRequirements" value="1" class="mt-1" @checked(old('venueRequirements', ! empty($booking['venueRequirementsConfirmed']))) required />
        <span>Venue can meet legal briefing and physical skills requirements.</span>
    </label>

    <label class="flex items-start gap-3 rounded-[10px] border border-sh-border bg-white/70 p-3 text-sm text-sh-text">
        <input type="checkbox" name="termsAccepted" value="1" class="mt-1" @checked(old('termsAccepted', ! empty($booking['termsAccepted']) || $enquiry->terms_accepted_at)) required />
        <span>Safer Handling Terms and Conditions accepted.</span>
    </label>
</form>
