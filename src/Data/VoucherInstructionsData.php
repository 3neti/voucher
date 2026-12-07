<?php

namespace LBHurtado\Voucher\Data;

use Carbon\CarbonInterval;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;
use InvalidArgumentException;
use LBHurtado\Voucher\Data\Casts\CarbonIntervalCast;
use LBHurtado\Voucher\Data\Traits\HasSafeDefaults;
use LBHurtado\Voucher\Data\Transformers\TtlToStringTransformer;
use LBHurtado\Voucher\Enums\RiderContentFormat;
use LBHurtado\Voucher\Enums\RiderStampArtworkSource;
use LBHurtado\Voucher\Enums\RiderStampArtworkTreatment;
use LBHurtado\Voucher\Enums\RiderStampClaimMarker;
use LBHurtado\Voucher\Enums\RiderStampClaimMarkerPosition;
use LBHurtado\Voucher\Enums\RiderStampCopySource;
use LBHurtado\Voucher\Enums\RiderStampFit;
use LBHurtado\Voucher\Enums\RiderStampPosition;
use LBHurtado\Voucher\Enums\RiderStampSource;
use LBHurtado\Voucher\Enums\RiderStampTheme;
use LBHurtado\Voucher\Enums\VoucherInputField;
use LBHurtado\Voucher\Enums\VoucherType;
use LBHurtado\Voucher\Rules\ValidISODuration;
use Propaganistas\LaravelPhone\Rules\Phone;
use Spatie\LaravelData\Attributes\WithCast;
use Spatie\LaravelData\Attributes\WithTransformer;
use Spatie\LaravelData\Casts\DateTimeInterfaceCast;
use Spatie\LaravelData\Data;
use Spatie\LaravelData\Optional;
use Spatie\LaravelData\Transformers\DateTimeInterfaceTransformer;

class VoucherInstructionsData extends Data
{
    use HasSafeDefaults;

    public function __construct(
        public CashInstructionData $cash,
        public InputFieldsData $inputs,
        public FeedbackInstructionData $feedback,
        public RiderInstructionData $rider,
        public ?int $count,            // Number of vouchers to generate
        public ?string $prefix,           // Prefix for voucher codes
        public ?string $mask,             // Mask for voucher codes
        #[WithTransformer(TtlToStringTransformer::class)]
        #[WithCast(CarbonIntervalCast::class)]
        public ?CarbonInterval $ttl,              // Expiry time (TTL)
        #[WithTransformer(DateTimeInterfaceTransformer::class)]
        #[WithCast(DateTimeInterfaceCast::class)]
        public ?Carbon $starts_at = null,
        #[WithTransformer(DateTimeInterfaceTransformer::class)]
        #[WithCast(DateTimeInterfaceCast::class)]
        public ?Carbon $expires_at = null,
        public ?ValidationInstructionData $validation = null, // Validation instructions
        public ?VoucherMetadataData $metadata = null,   // System metadata (version, copyright, licenses, issuer, redemption URLs)
        public ?VoucherType $voucher_type = null, // Settlement voucher type (REDEEMABLE, PAYABLE, SETTLEMENT)
        public ?float $target_amount = null, // Target amount for PAYABLE/SETTLEMENT vouchers
        public ?array $rules = null,         // Settlement-specific rules (min_payment, max_payment, allow_overpayment, etc.)
        public bool $onboarding = false,
        public ?ExecutionInstructionData $execution = null,
        public ?ClaimInstructionData $claim = null,
        public ?VoucherSlicePlanData $slice_plan = null,
        public ?string $fee_bearer = null,
        public array|Optional $presentation = new Optional,
        public array|Optional $pricing = new Optional,
        public array|Optional $campaign = new Optional,
        public VoucherPaymentDetailsData|Optional $payment_details = new Optional,
    ) {
        if ($this->fee_bearer !== null && ! in_array($this->fee_bearer, ['issuer', 'payer'], true)) {
            throw new InvalidArgumentException('Fee bearer must be issuer or payer.');
        }
        $this->applyRulesAndDefaults();
        $this->assertSlicePlanMatchesCash();
        //        $this->ttl = $ttl ?: CarbonInterval::hours(config('instructions.ttl'));
    }

    public function presentationData(): ?VoucherPresentationData
    {
        return $this->execution?->schema === ExecutionInstructionData::SCHEMA_V2 && is_array($this->presentation)
            ? VoucherPresentationData::from($this->presentation)
            : null;
    }

    public function pricingData(): ?VoucherPricingDecisionData
    {
        return $this->execution?->schema === ExecutionInstructionData::SCHEMA_V2 && is_array($this->pricing)
            ? VoucherPricingDecisionData::from($this->pricing)
            : null;
    }

    public function campaignData(): ?VoucherCampaignData
    {
        return $this->execution?->schema === ExecutionInstructionData::SCHEMA_V2 && is_array($this->campaign)
            ? VoucherCampaignData::from($this->campaign)
            : null;
    }

    public static function rules(): array
    {
        return [
            'cash.amount' => 'required|numeric|min:0',
            'cash.currency' => 'required|string|size:3',

            'cash.validation.secret' => 'nullable|string',
            'cash.validation.mobile' => ['nullable', (new Phone)->country('PH')->type('mobile')],
            'cash.validation.payable' => 'nullable|string',
            'cash.validation.country' => 'nullable|string|size:2',
            'cash.validation.location' => 'nullable|string',
            'cash.validation.radius' => 'nullable|string',
            'cash.validation.mobile_verification' => 'nullable',
            'cash.settlement_rail' => 'nullable|string|in:INSTAPAY,PESONET',
            'cash.fee_strategy' => 'nullable|string|in:absorb,include,add',
            'cash.slice_mode' => 'nullable|string|in:fixed,open',
            'cash.slices' => 'nullable|integer|min:1',
            'cash.max_slices' => 'nullable|integer|min:1',
            'cash.min_withdrawal' => 'nullable|numeric|min:0',

            'inputs' => ['nullable', 'array'],
            'inputs.fields' => ['nullable', 'array'],
            'inputs.fields.*' => ['nullable', 'string', 'in:'.implode(',', VoucherInputField::values())],
            'inputs.documents' => ['sometimes', 'nullable', 'array', 'list', 'max:'.max(1, (int) config('instructions.documents.max_items', 5))],
            'inputs.documents.*' => ['required', 'array:key,label,accept,required'],
            'inputs.documents.*.key' => ['required', 'string', 'max:64', 'regex:/\A[a-zA-Z0-9_-]+\z/', 'distinct:ignore_case'],
            'inputs.documents.*.label' => ['required', 'string', 'max:100'],
            'inputs.documents.*.accept' => ['required', 'array', 'list', 'min:1'],
            'inputs.documents.*.accept.*' => ['required', 'string', 'in:application/pdf,application/msword,application/vnd.openxmlformats-officedocument.wordprocessingml.document,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv,image/png,image/jpeg'],
            'inputs.documents.*.required' => ['required', 'boolean'],
            'feedback.mobile' => ['nullable', (new Phone)->country('PH')->type('mobile')],
            'feedback.email' => 'nullable|email',
            'feedback.webhook' => 'nullable|url',
            'feedback.webhooks' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'array'],
            'feedback.webhooks.*' => ['required', 'array:url,events'],
            'feedback.webhooks.*.url' => ['required', 'url'],
            'feedback.webhooks.*.events' => ['required', 'array', 'min:1'],
            'feedback.webhooks.*.events.*' => ['required', 'string', 'distinct'],
            'presentation' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'array:stamp,share'],
            'presentation.stamp' => ['sometimes', 'array:design_id,design_version,show_logo,show_tagline,claim_marker'],
            'presentation.stamp.design_id' => ['required_with:presentation.stamp', 'string'],
            'presentation.stamp.design_version' => ['required_with:presentation.stamp', 'integer', 'min:1'],
            'presentation.stamp.show_logo' => ['nullable', 'boolean'],
            'presentation.stamp.show_tagline' => ['nullable', 'boolean'],
            'presentation.stamp.claim_marker' => ['nullable', 'string'],
            'presentation.share' => ['sometimes', 'array:title,description,image_source'],
            'presentation.share.title' => ['nullable', 'string'],
            'presentation.share.description' => ['nullable', 'string'],
            'presentation.share.image_source' => ['nullable', 'string'],
            'payment_details' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'prohibited_unless:voucher_type,payable,settlement', 'array:description,reference,fields,documents'],
            'payment_details.description' => ['nullable', 'string', 'max:2000'],
            'payment_details.reference' => ['nullable', 'string', 'max:255'],
            'payment_details.fields' => ['sometimes', 'array', 'max:20'],
            'payment_details.fields.*' => ['required', 'array:label,value'],
            'payment_details.fields.*.label' => ['required', 'string', 'max:100'],
            'payment_details.fields.*.value' => ['required', 'string', 'max:1000'],
            'payment_details.documents' => ['sometimes', 'array', 'max:5'],
            'payment_details.documents.*' => ['required', 'array:id,type,label'],
            'payment_details.documents.*.id' => ['required', 'string', 'ulid', 'distinct'],
            'payment_details.documents.*.type' => ['required', 'string', 'max:64'],
            'payment_details.documents.*.label' => ['required', 'string', 'max:255'],
            'pricing' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'array:quote_reference,currency,fee_bearer,quote_hash'],
            'pricing.quote_reference' => ['required_with:pricing', 'string'],
            'pricing.currency' => ['required_with:pricing', 'string', 'size:3'],
            'pricing.fee_bearer' => ['required_with:pricing', 'in:issuer,payer'],
            'pricing.quote_hash' => ['nullable', 'regex:/^[a-f0-9]{64}$/'],
            'campaign' => ['prohibited_unless:execution.schema,voucher.execution.v2', 'array:campaign_reference,campaign_revision,template_id,template_version,definition_hash,payment_recognition_reference'],
            'campaign.campaign_reference' => ['required_with:campaign', 'string'],
            'campaign.campaign_revision' => ['required_with:campaign', 'string'],
            'campaign.template_id' => ['required_with:campaign', 'string'],
            'campaign.template_version' => ['required_with:campaign', 'string'],
            'campaign.definition_hash' => ['required_with:campaign', 'regex:/^[a-f0-9]{64}$/'],
            'campaign.payment_recognition_reference' => ['nullable', 'string'],

            'rider.message' => 'nullable|string|min:1',
            'rider.url' => 'nullable|url',
            'rider.redirect_timeout' => 'nullable|integer|min:0|max:300',
            'rider.splash' => 'nullable|string|max:51200',
            'rider.splash_timeout' => 'nullable|integer|min:0|max:60',
            'rider.splash_meta' => 'nullable|array',
            'rider.splash_meta.sanitized' => 'nullable|boolean',
            'rider.splash_meta.html_profile' => 'nullable|string',
            'rider.og_source' => 'nullable|string|in:message,url,splash',
            'rider.message_format' => 'nullable|string|in:'.implode(',', array_column(RiderContentFormat::cases(), 'value')),
            'rider.splash_format' => 'nullable|string|in:'.implode(',', array_column(RiderContentFormat::cases(), 'value')),
            'rider.stamp' => 'nullable|array',
            'rider.stamp.source' => 'nullable|string|in:'.implode(',', array_column(RiderStampSource::cases(), 'value')),
            'rider.stamp.title' => 'nullable|string|max:120',
            'rider.stamp.description' => 'nullable|string|max:240',
            'rider.stamp.fit' => 'nullable|string|in:'.implode(',', array_column(RiderStampFit::cases(), 'value')),
            'rider.stamp.position' => 'nullable|string|in:'.implode(',', array_column(RiderStampPosition::cases(), 'value')),
            'rider.stamp.scrim' => 'nullable|integer|min:0|max:100',
            'rider.stamp.theme' => 'nullable|string|in:'.implode(',', array_column(RiderStampTheme::cases(), 'value')),
            'rider.stamp.version' => 'nullable|integer|in:'.implode(',', [
                RiderStampData::LEGACY_SCHEMA_VERSION,
                RiderStampData::COMPOSITION_SCHEMA_VERSION,
                RiderStampData::SCHEMA_VERSION,
            ]),
            'rider.stamp.design_id' => 'required_if:rider.stamp.version,'.RiderStampData::SCHEMA_VERSION.'|nullable|string|regex:/^[a-z][a-z0-9-]{0,79}$/',
            'rider.stamp.design_version' => 'required_if:rider.stamp.version,'.RiderStampData::SCHEMA_VERSION.'|nullable|integer|min:1',
            'rider.stamp.artwork_source' => 'nullable|string|in:'.implode(',', array_column(RiderStampArtworkSource::cases(), 'value')),
            'rider.stamp.artwork_treatment' => 'nullable|string|in:'.implode(',', array_column(RiderStampArtworkTreatment::cases(), 'value')),
            'rider.stamp.copy_source' => 'nullable|string|in:'.implode(',', array_column(RiderStampCopySource::cases(), 'value')),
            'rider.stamp.show_logo' => 'nullable|boolean',
            'rider.stamp.show_tagline' => 'nullable|boolean',
            'rider.stamp.claim_marker' => 'nullable|string|in:'.implode(',', array_column(RiderStampClaimMarker::cases(), 'value')),
            'rider.stamp.claim_marker_position' => 'nullable|string|in:'.implode(',', array_column(RiderStampClaimMarkerPosition::cases(), 'value')),

            'count' => 'required|integer|min:1',
            'prefix' => 'nullable|string|min:1',
            'mask' => [
                'nullable',
                'string',
                function ($attribute, $value, $fail) {
                    if (! preg_match("/^[\*\-]+$/", $value)) {
                        $fail('The :attribute may only contain asterisks (*) and hyphens (-).');
                    }

                    $asterisks = substr_count($value, '*');
                    $min = config('voucher.mask.min_asterisks', 4);
                    $max = config('voucher.mask.max_asterisks', 8);

                    if ($asterisks < $min) {
                        $fail("The :attribute must contain at least {$min} asterisks (*).");
                    }

                    if ($asterisks > $max) {
                        $fail("The :attribute must contain at most {$max} asterisks (*).");
                    }
                },
            ],
            'ttl' => ['nullable', new ValidISODuration],
            'starts_at' => 'nullable|date',
            'expires_at' => 'nullable|date|after_or_equal:starts_at',

            // Settlement voucher fields
            'voucher_type' => 'nullable|string|in:redeemable,payable,settlement',
            'fee_bearer' => 'nullable|string|in:issuer,payer',
            'target_amount' => 'nullable|numeric|min:0|required_if:voucher_type,payable,settlement',
            'metadata.collection_wallet_id' => 'nullable|required_if:voucher_type,payable,settlement',
            'rules' => 'nullable|array',
            'rules.settlement_mode' => 'nullable|string|in:disburse_then_repay',
            'rules.min_payment' => 'nullable|numeric|min:0',
            'rules.max_payment' => 'nullable|numeric|min:0',
            'rules.allow_overpayment' => 'nullable|boolean',
            'rules.auto_close_on_full_payment' => 'nullable|boolean',

            'onboarding' => ['nullable', 'boolean'],

            'execution' => ['nullable', 'array'],
            'execution.schema' => ['nullable', 'string', 'min:1'],
            'execution.driver' => ['nullable', 'string', 'min:1'],
            'execution.mode' => ['nullable', 'string', 'min:1'],
            'execution.pipeline' => ['nullable', 'array'],
            'execution.pipeline.*' => ['string', 'min:1'],
            'execution.fallback' => ['nullable', 'string', 'min:1'],
            'execution.visibility' => ['nullable', 'array'],
            'execution.visibility.*' => ['string', 'min:1'],
            'execution.metadata' => ['nullable', 'array'],
            'execution.settlement' => ['nullable', 'array'],
            'execution.value_flow' => ['nullable', 'array'],
            'execution.events' => ['nullable', 'array'],
            'execution.events.subscriptions' => ['prohibited_unless:execution.schema,'.ExecutionInstructionData::SCHEMA_V2, 'nullable', 'array'],
            'execution.document_requirements' => ['prohibited_unless:execution.schema,'.ExecutionInstructionData::SCHEMA_V2, 'nullable', 'array', 'max:20', 'list'],
            'execution.document_requirements.*' => ['required', 'array:type,timing,requires_acceptance,contributor'],
            'execution.document_requirements.*.type' => ['required', 'string', 'max:64', 'distinct'],
            'execution.document_requirements.*.timing' => ['required', 'in:optional,before_payment,later_review'],
            'execution.document_requirements.*.requires_acceptance' => ['required', 'boolean'],
            'execution.document_requirements.*.contributor' => ['required', 'in:payer,claimant,invited'],

            'claim' => ['nullable', 'array'],
            'claim.outcomes' => ['required_with:claim', 'array', 'min:1'],
            'claim.outcomes.*' => ['required', 'array'],
            'claim.outcomes.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]*$/'],
            'claim.outcomes.*.pricing_profile' => ['nullable', 'string', 'min:1'],
            'claim.outcomes.*.requirements' => ['nullable', 'array'],
            'claim.selection' => ['nullable', 'string', 'in:claimant,server'],
            'claim.consumption' => ['nullable', 'string', 'in:one_of'],
            'claim.default_outcome' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]*$/'],
            'claim.onboarding' => ['nullable', 'array'],
            'claim.onboarding.mode' => ['nullable', 'string', 'in:never,if_required,required'],
            'claim.onboarding.profile' => ['nullable', 'string', 'min:1'],
            'claim.claimant' => ['nullable', 'array'],
            'claim.claimant.mode' => ['nullable', 'string', 'in:unbound,recipient'],
            'claim.claimant.reference' => [
                'nullable',
                'string',
                'min:1',
                'required_if:claim.claimant.mode,recipient',
            ],
            'claim.profile' => ['nullable', 'string', 'in:'.ClaimInstructionData::SCHEMA],

            'slice_plan' => ['nullable', 'array'],
            'slice_plan.schema' => ['required_with:slice_plan', 'string', 'in:'.VoucherSlicePlanData::SCHEMA],
            'slice_plan.mode' => ['required_with:slice_plan', 'string', 'in:equal,flexible,scheduled'],
            'slice_plan.selection' => ['required_with:slice_plan', 'string', 'in:next_only,one,one_or_many,flexible_amount'],
            'slice_plan.total_minor' => ['required_with:slice_plan', 'integer', 'min:1'],
            'slice_plan.currency' => ['required_with:slice_plan', 'string', 'size:3', 'uppercase'],
            'slice_plan.slices' => ['nullable', 'array'],
            'slice_plan.slices.*.id' => ['required', 'string', 'regex:/^[a-z][a-z0-9_-]{0,79}$/'],
            'slice_plan.slices.*.label' => ['required', 'string', 'min:1', 'max:120'],
            'slice_plan.slices.*.amount_minor' => ['required', 'integer', 'min:1'],
            'slice_plan.slices.*.sequence' => ['required', 'integer', 'min:1'],
            'slice_plan.slices.*.claim_on' => ['nullable', 'date'],
            'slice_plan.slices.*.claim_by' => ['nullable', 'date', 'after_or_equal:slice_plan.slices.*.claim_on'],
            'slice_plan.max_slices' => ['nullable', 'integer', 'min:1'],
            'slice_plan.min_amount_minor' => ['nullable', 'integer', 'min:1'],

            'metadata' => ['nullable', 'array'],
            'metadata.flow_type' => ['nullable', 'string'],
            'metadata.issuer_id' => ['nullable', 'string'],

            // Validation instructions
            'validation' => 'nullable|array',
            'validation.location' => 'nullable|array',
            'validation.location.required' => 'required_with:validation.location|boolean',
            'validation.location.target_lat' => 'required_with:validation.location|numeric|between:-90,90',
            'validation.location.target_lng' => 'required_with:validation.location|numeric|between:-180,180',
            'validation.location.radius_meters' => 'required_with:validation.location|integer|min:1|max:10000',
            'validation.location.on_failure' => 'required_with:validation.location|in:block,warn',

            'validation.time' => 'nullable|array',
            'validation.time.window' => 'nullable|array',
            'validation.time.window.start_time' => 'required_with:validation.time.window|date_format:H:i',
            'validation.time.window.end_time' => 'required_with:validation.time.window|date_format:H:i',
            'validation.time.window.timezone' => 'required_with:validation.time.window|string|timezone',
            'validation.time.limit_minutes' => 'nullable|integer|min:1|max:1440',
            'validation.time.track_duration' => 'nullable|boolean',

            'validation.signature' => 'nullable|array',
            'validation.signature.required' => 'required_with:validation.signature|boolean',
            'validation.signature.on_failure' => 'nullable|in:block,warn',

            'validation.selfie' => 'nullable|array',
            'validation.selfie.required' => 'required_with:validation.selfie|boolean',
            'validation.selfie.on_failure' => 'nullable|in:block,warn',

            'validation.otp' => 'nullable|array',
            'validation.otp.required' => 'required_with:validation.otp|boolean',
            'validation.otp.on_failure' => 'nullable|in:block,warn',

            'validation.face_match' => 'nullable|array',
            'validation.face_match.required' => 'required_with:validation.face_match|boolean',
            'validation.face_match.on_failure' => 'nullable|in:block,warn',
            'validation.face_match.min_confidence' => 'nullable|numeric|min:0|max:1',
        ];
    }

    private static function v2ExecutionRules(array $attributes): array
    {
        $rules = [
            'execution.settlement' => ['nullable', 'array:reference,driver,version,readiness_gate,payment_requirement'],
            'execution.settlement.reference' => ['nullable', 'string', 'min:1', 'max:255'],
            'execution.settlement.driver' => ['required_with:execution.settlement', 'string', 'min:1', 'max:120'],
            'execution.settlement.version' => ['nullable', 'string', 'min:1', 'max:120'],
            'execution.settlement.readiness_gate' => ['nullable', 'string', 'min:1', 'max:120'],
            'execution.settlement.payment_requirement' => ['nullable', 'string', 'min:1', 'max:120'],
            'execution.value_flow' => ['nullable', 'array:source,destination'],
            'execution.value_flow.source' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'execution.value_flow.destination' => ['sometimes', 'required', 'string', 'min:1', 'max:255'],
            'execution.events' => ['nullable', 'array'],
            'execution.events.subscriptions' => ['sometimes', 'array', 'list', 'max:32'],
            'execution.events.subscriptions.*' => ['required', 'array:event,delivery'],
            'execution.events.subscriptions.*.event' => ['required', 'string', 'max:120'],
            'execution.events.subscriptions.*.delivery' => ['required', 'array:method,connection,connection_version,path,headers,payload'],
            'execution.events.subscriptions.*.delivery.method' => ['required', 'in:POST,GET,PUT,PATCH'],
            'execution.events.subscriptions.*.delivery.connection' => ['required', 'string', 'max:120'],
            'execution.events.subscriptions.*.delivery.connection_version' => ['nullable', 'integer', 'min:1'],
            'execution.events.subscriptions.*.delivery.path' => ['nullable', 'string', 'max:500'],
            'execution.events.subscriptions.*.delivery.headers' => ['nullable', 'array'],
            'execution.events.subscriptions.*.delivery.headers.*' => ['string', 'max:200'],
            'execution.events.subscriptions.*.delivery.payload' => ['nullable', 'array', 'max:32'],
            'execution.events.subscriptions.*.delivery.payload.*' => ['string', 'max:200'],
        ];
        foreach (array_keys((array) data_get($attributes, 'execution.events', [])) as $key) {
            if ($key === 'subscriptions') {
                continue;
            }
            $path = 'execution.events.'.str_replace('.', '\\.', (string) $key);
            $rules[$path] = ['required', 'array:actor,requires,surface,authentication'];
            $rules[$path.'.actor'] = ['required', 'string', 'min:1', 'max:120'];
            $rules[$path.'.requires'] = ['sometimes', 'array'];
            $rules[$path.'.requires.*'] = ['required', 'string', 'min:1', 'max:120'];
            $rules[$path.'.surface'] = ['nullable', 'string', 'min:1', 'max:120'];
            $rules[$path.'.authentication'] = ['nullable', 'string', 'in:anonymous,required,optional'];
        }

        return $rules;
    }

    public static function createFromAttribs(array $attribs): VoucherInstructionsData
    {
        $rules = static::rules();
        if (data_get($attribs, 'execution.schema') === ExecutionInstructionData::SCHEMA_V2) {
            $rules = array_replace($rules, self::v2ExecutionRules($attribs));
        }
        $validator = validator($attribs, $rules);
        $validator->after(function ($validator) use ($attribs): void {
            foreach (array_keys((array) data_get($attribs, 'execution.events', [])) as $eventName) {
                if (! is_string($eventName) || ! preg_match('/^[A-Za-z0-9_.-]+$/D', $eventName)) {
                    $validator->errors()->add('execution.events', 'Event names may contain only letters, numbers, dots, underscores, and hyphens.');
                }
            }
            $documents = data_get($attribs, 'inputs.documents', []);
            $fields = data_get($attribs, 'inputs.fields', []);
            if (is_array($documents) && $documents !== [] && (! is_array($fields) || ! in_array('documents', $fields, true))) {
                $validator->errors()->add('inputs.documents', 'The documents field must be selected.');
            }
            if (is_array($fields) && in_array('documents', $fields, true) && (! is_array($documents) || $documents === [])) {
                $validator->errors()->add('inputs.documents', 'At least one document must be configured.');
            }
            $keys = collect(is_array($documents) ? $documents : [])->pluck('key')->filter(fn ($key) => is_string($key))->map(fn ($key) => strtolower($key))->all();
            foreach ((array) data_get($attribs, 'execution.document_requirements', []) as $requirement) {
                $type = is_array($requirement) ? ($requirement['type'] ?? null) : null;
                if (is_string($type) && in_array(strtolower($type), $keys, true)) {
                    $validator->errors()->add('inputs.documents', 'A document cannot be configured in both claim and execution requirements.');
                }
            }
        });
        $validated = $validator->validate();
        $data_array = [
            'cash' => [
                'amount' => $validated['cash']['amount'],
                'currency' => $validated['cash']['currency'],
                'settlement_rail' => $validated['cash']['settlement_rail'] ?? null,
                'fee_strategy' => $validated['cash']['fee_strategy'] ?? 'absorb',
                'slice_mode' => $validated['cash']['slice_mode'] ?? null,
                'slices' => $validated['cash']['slices'] ?? null,
                'max_slices' => $validated['cash']['max_slices'] ?? null,
                'min_withdrawal' => isset($validated['cash']['min_withdrawal'])
                    ? (float) $validated['cash']['min_withdrawal']
                    : null,
                'validation' => [
                    'secret' => $validated['cash']['validation']['secret'] ?? null,
                    'mobile' => $validated['cash']['validation']['mobile'] ?? null,
                    'payable' => $validated['cash']['validation']['payable'] ?? null,
                    'country' => $validated['cash']['validation']['country'] ?? null,
                    'location' => $validated['cash']['validation']['location'] ?? null,
                    'radius' => $validated['cash']['validation']['radius'] ?? null,
                    'mobile_verification' => $validated['cash']['validation']['mobile_verification'] ?? null,
                ],
            ],
            'inputs' => [
                'fields' => $validated['inputs']['fields'] ?? null,
                ...(isset($validated['inputs']['documents']) ? ['documents' => $validated['inputs']['documents']] : []),
            ],
            'feedback' => [
                'email' => $validated['feedback']['email'] ?? null,
                'mobile' => $validated['feedback']['mobile'] ?? null,
                'webhook' => $validated['feedback']['webhook'] ?? null,
                ...(isset($validated['feedback']['webhooks']) ? ['webhooks' => $validated['feedback']['webhooks']] : []),
            ],
            'rider' => [
                'message' => $validated['rider']['message'] ?? null,
                'url' => $validated['rider']['url'] ?? null,
                'redirect_timeout' => $validated['rider']['redirect_timeout'] ?? null,
                'splash' => $validated['rider']['splash'] ?? null,
                'splash_timeout' => $validated['rider']['splash_timeout'] ?? null,
                'splash_meta' => $validated['rider']['splash_meta'] ?? null,
                'og_source' => $validated['rider']['og_source'] ?? null,
                'message_format' => $validated['rider']['message_format'] ?? null,
                'splash_format' => $validated['rider']['splash_format'] ?? null,
                'stamp' => $validated['rider']['stamp'] ?? null,
            ],
            'validation' => isset($validated['validation']) ? [
                'signature' => isset($validated['validation']['signature']) ? [
                    'required' => $validated['validation']['signature']['required'],
                    'on_failure' => $validated['validation']['signature']['on_failure'] ?? 'block',
                ] : null,

                'selfie' => isset($validated['validation']['selfie']) ? [
                    'required' => $validated['validation']['selfie']['required'],
                    'on_failure' => $validated['validation']['selfie']['on_failure'] ?? 'block',
                ] : null,
                'location' => isset($validated['validation']['location']) ? [
                    'required' => $validated['validation']['location']['required'],
                    'target_lat' => $validated['validation']['location']['target_lat'],
                    'target_lng' => $validated['validation']['location']['target_lng'],
                    'radius_meters' => $validated['validation']['location']['radius_meters'],
                    'on_failure' => $validated['validation']['location']['on_failure'],
                ] : null,
                'otp' => isset($validated['validation']['otp']) ? [
                    'required' => $validated['validation']['otp']['required'],
                    'on_failure' => $validated['validation']['otp']['on_failure'] ?? 'block',
                ] : null,
                'time' => isset($validated['validation']['time']) ? [
                    'window' => isset($validated['validation']['time']['window']) ? [
                        'start_time' => $validated['validation']['time']['window']['start_time'],
                        'end_time' => $validated['validation']['time']['window']['end_time'],
                        'timezone' => $validated['validation']['time']['window']['timezone'],
                    ] : null,
                    'limit_minutes' => $validated['validation']['time']['limit_minutes'] ?? null,
                    'track_duration' => $validated['validation']['time']['track_duration'] ?? true,
                ] : null,
                'face_match' => isset($validated['validation']['face_match']) ? [
                    'required' => $validated['validation']['face_match']['required'],
                    'on_failure' => $validated['validation']['face_match']['on_failure'] ?? 'block',
                    'min_confidence' => isset($validated['validation']['face_match']['min_confidence'])
                        ? (float) $validated['validation']['face_match']['min_confidence']
                        : null,
                ] : null,
            ] : null,
            'count' => $validated['count'],
            'prefix' => $validated['prefix'] ?? '',
            'mask' => $validated['mask'] ?? '',
            'ttl' => $validated['ttl'] ?? null,
            'starts_at' => $validated['starts_at'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
            'metadata' => $validated['metadata'] ?? null,
            'voucher_type' => $validated['voucher_type'] ?? null,
            'fee_bearer' => $validated['fee_bearer'] ?? null,
            'target_amount' => $validated['target_amount'] ?? null,
            'rules' => $validated['rules'] ?? null,
            'onboarding' => $validated['onboarding']
                ?? data_get($validated, 'claim.onboarding.mode') === 'required',
            'execution' => isset($validated['execution']) ? [
                'schema' => $validated['execution']['schema'] ?? ExecutionInstructionData::SCHEMA,
                'driver' => $validated['execution']['driver'] ?? 'default',
                'mode' => $validated['execution']['mode'] ?? null,
                'pipeline' => $validated['execution']['pipeline'] ?? null,
                'fallback' => $validated['execution']['fallback'] ?? null,
                'visibility' => $validated['execution']['visibility'] ?? null,
                'metadata' => $validated['execution']['metadata'] ?? null,
                ...(($validated['execution']['schema'] ?? ExecutionInstructionData::SCHEMA) === ExecutionInstructionData::SCHEMA_V2 ? [
                    'settlement' => $validated['execution']['settlement'] ?? null,
                    'value_flow' => $validated['execution']['value_flow'] ?? null,
                    'events' => $validated['execution']['events'] ?? null,
                    'document_requirements' => $validated['execution']['document_requirements'] ?? null,
                ] : []),
            ] : null,
            'claim' => isset($validated['claim']) ? [
                'outcomes' => $validated['claim']['outcomes'],
                'selection' => $validated['claim']['selection'] ?? 'claimant',
                'consumption' => $validated['claim']['consumption'] ?? 'one_of',
                'default_outcome' => $validated['claim']['default_outcome'] ?? null,
                'onboarding' => $validated['claim']['onboarding'] ?? null,
                'claimant' => $validated['claim']['claimant'] ?? null,
                'profile' => $validated['claim']['profile'] ?? ClaimInstructionData::SCHEMA,
            ] : null,
            'slice_plan' => $validated['slice_plan'] ?? null,
            ...(isset($validated['presentation']) ? ['presentation' => $validated['presentation']] : []),
            ...(isset($validated['pricing']) ? ['pricing' => $validated['pricing']] : []),
            ...(isset($validated['campaign']) ? ['campaign' => $validated['campaign']] : []),
            ...(isset($validated['payment_details']) ? ['payment_details' => $validated['payment_details']] : []),
        ];

        return VoucherInstructionsData::from($data_array);
    }

    public static function generateFromScratch(): VoucherInstructionsData
    {
        $data_array = [
            'cash' => [
                'amount' => 0,
                'currency' => Number::defaultCurrency(),
                'settlement_rail' => null,
                'fee_strategy' => 'absorb',
                'slice_mode' => null,
                'slices' => null,
                'max_slices' => null,
                'min_withdrawal' => null,
                'validation' => [
                    'secret' => null,
                    'mobile' => null,
                    'payable' => null,
                    'country' => config('instructions.cash.validation_rules.country'),
                    'location' => null,
                    'radius' => null,
                ],
            ],
            'inputs' => [
                'fields' => [],
            ],
            'feedback' => [
                'mobile' => null,
                'email' => null,
                'webhook' => null,
            ],
            'rider' => [
                'message' => null,
                'url' => null,
                'redirect_timeout' => null,
                'splash' => null,
                'splash_timeout' => null,
                'splash_meta' => null,
                'og_source' => null,
                'message_format' => null,
                'splash_format' => null,
                'stamp' => null,
            ],
            'validation' => [
                'signature' => null,
                'selfie' => null,
                'location' => null,
                'otp' => null,
                'time' => null,
                'face_match' => null,
            ],
            'count' => 1, // New field for count
            'prefix' => null, // New field for prefix
            'mask' => null, // New field for mask
            'ttl' => null, // New field for ttl
            'starts_at' => null,
            'expires_at' => null,
            'onboarding' => false,
            'slice_plan' => null,
        ];

        return VoucherInstructionsData::from($data_array);
    }

    public function executionInstruction(): ExecutionInstructionData
    {
        return $this->execution ?? ExecutionInstructionData::from([]);
    }

    private function assertSlicePlanMatchesCash(): void
    {
        if ($this->slice_plan === null) {
            return;
        }

        if ($this->cash->slice_mode !== null
            || $this->cash->slices !== null
            || $this->cash->max_slices !== null
            || $this->cash->min_withdrawal !== null) {
            throw new InvalidArgumentException(
                'Canonical voucher slice plans cannot be combined with retired cash slice fields.',
            );
        }

        if ($this->cash->getAmount()->getMinorAmount()->toInt() !== $this->slice_plan->total_minor) {
            throw new InvalidArgumentException(
                'Voucher slice plan total must exactly equal the cash instruction amount.',
            );
        }

        if (strtoupper($this->cash->currency) !== $this->slice_plan->currency) {
            throw new InvalidArgumentException(
                'Voucher slice plan currency must match the cash instruction currency.',
            );
        }
    }

    protected function rulesAndDefaults(): array
    {
        return [
            'count' => [
                ['required', 'integer', 'min:1'],
                config('instructions.count', 1),
            ],
            'prefix' => [
                ['required', 'string', 'min:1', 'max:10'],
                config('instructions.prefix', ''),
            ],
            'mask' => [
                ['required', 'string', 'min:3', 'regex:/\*/'],
                config('instructions.mask'),
            ],
            //            'ttl' => [
            //                // nullable ISO-8601 duration format:
            //                ['required', 'string',
            //                    // this regex loosely matches e.g. P1DT2H30M or PT12H
            //                    'regex:/^P(?!$)(\d+Y)?(\d+M)?(\d+W)?(\d+D)?(T(\d+H)?(\d+M)?(\d+S)?)?$/'
            //                ],
            //                // default to 12 hours (or pull from config('instructions.ttl','PT12H'))
            //                CarbonInterval::hours(config('instructions.ttl', 12)),
            //            ],
        ];
    }

    // TODO: move to a helper class (e.g., ArrayCleaner::clean())
    public function toCleanArray(): array
    {
        $array = $this->toArray();

        return self::cleanArray($array);
    }

    protected static function cleanArray(array $array, string $parentKey = ''): array
    {
        return collect($array)
            ->map(function ($value, $key) use ($parentKey) {
                $currentKey = $parentKey ? "{$parentKey}.{$key}" : $key;

                if (is_array($value)) {
                    // Recursively clean nested arrays
                    $cleaned = self::cleanArray($value, $currentKey);

                    return $cleaned;
                }

                // Leave scalars intact if not empty
                return $value;
            })
            ->filter(function ($value, $key) use ($parentKey) {
                $currentKey = $parentKey ? "{$parentKey}.{$key}" : $key;

                // Preserve the original Rider wire shape while allowing additive fields
                // to remain absent from legacy payloads until they are configured.
                $legacyRiderFields = [
                    'rider.message',
                    'rider.url',
                    'rider.redirect_timeout',
                    'rider.splash',
                    'rider.splash_timeout',
                    'rider.splash_meta',
                    'rider.og_source',
                ];

                if ($currentKey === 'rider' || in_array($currentKey, $legacyRiderFields, true)) {
                    return true;
                }

                if ($currentKey === 'onboarding' && $value === false) {
                    return false;
                }

                // Filter out only nulls and empty strings — keep empty arrays
                return ! (is_null($value) || (is_string($value) && trim($value) === ''));
            })
            ->all();
    }
}
