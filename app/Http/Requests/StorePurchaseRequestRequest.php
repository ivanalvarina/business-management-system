<?php

namespace App\Http\Requests;

use App\Models\Company;
use App\Models\ProductService;
use App\Models\PurchaseRequest;
use App\Models\Vendor;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StorePurchaseRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', PurchaseRequest::class) ?? false;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'company_id' => ['required', 'integer', 'exists:companies,id'],
            'vendor_id' => ['nullable', 'required_without:vendor_name', 'integer', 'exists:vendors,id'],
            'vendor_name' => ['nullable', 'required_without:vendor_id', 'string', 'max:255'],
            'request_date' => ['required', 'date'],
            'date_required' => ['nullable', 'date', 'after_or_equal:request_date'],
            'request_type' => ['required', Rule::in(PurchaseRequest::types())],
            'client_project' => ['nullable', 'required_if:request_type,'.PurchaseRequest::TYPE_CLIENT, 'string', 'max:255'],
            'department' => ['nullable', 'required_if:request_type,'.PurchaseRequest::TYPE_INTERNAL, 'string', 'max:255'],
            'purpose' => ['nullable', 'required_if:request_type,'.PurchaseRequest::TYPE_INTERNAL, 'string', 'max:2000'],
            'requested_by_name' => ['nullable', 'string', 'max:255'],
            'checked_by_name' => ['nullable', 'string', 'max:255'],
            'noted_by_name' => ['nullable', 'string', 'max:255'],
            'currency' => ['required', 'string', 'size:3'],
            'notes' => ['nullable', 'string'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_service_id' => ['nullable', 'integer', 'exists:product_services,id'],
            'items.*.description' => ['required', 'string'],
            'items.*.quantity' => ['required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999.99'],
            'items.*.unit' => ['required', 'string', 'max:50'],
            'items.*.unit_price' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
            'items.*.tax' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999999.99'],
        ];
    }

    /**
     * Readable field names for validation messages.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'company_id' => 'company',
            'vendor_id' => 'vendor',
            'vendor_name' => 'vendor name',
            'request_date' => 'request date',
            'date_required' => 'date required',
            'request_type' => 'request type',
            'client_project' => 'client / project',
            'requested_by_name' => 'requested by',
            'checked_by_name' => 'checked by',
            'noted_by_name' => 'noted by',
            'items' => 'items',
            'items.*.product_service_id' => 'item #:position product',
            'items.*.description' => 'item #:position description',
            'items.*.quantity' => 'item #:position quantity',
            'items.*.unit' => 'item #:position unit',
            'items.*.unit_price' => 'item #:position price',
            'items.*.tax' => 'item #:position VAT/tax',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'vendor_id.required_without' => __('Select a vendor or type a new vendor name.'),
            'vendor_name.required_without' => __('Select a vendor or type a new vendor name.'),
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $this->validateCompanyAccess($validator);
                $this->validateVendorCompany($validator);
                $this->validateTypedVendor($validator);
                $this->validateActiveProducts($validator);
            },
        ];
    }

    /**
     * A typed name is added to the vendor list on save, or reuses the vendor with that name.
     * An existing vendor that was deactivated is not silently brought back.
     */
    private function validateTypedVendor(Validator $validator): void
    {
        if ($this->filled('vendor_id') || ! $this->filled('vendor_name') || $validator->errors()->hasAny(['company_id', 'vendor_name'])) {
            return;
        }

        $existingVendor = Vendor::query()
            ->named($this->string('vendor_name'))
            ->with(['companies' => fn ($query) => $query->whereKey($this->integer('company_id'))])
            ->first();

        if ($existingVendor === null) {
            return;
        }

        $companyLink = $existingVendor->companies->first()?->pivot;

        if ($existingVendor->status !== Vendor::STATUS_ACTIVE || ($companyLink !== null && $companyLink->status !== Company::STATUS_ACTIVE)) {
            $validator->errors()->add('vendor_name', __(':name is already in the vendor list but inactive for this company. Ask an admin to activate it.', [
                'name' => $existingVendor->vendor_name,
            ]));
        }
    }

    private function validateCompanyAccess(Validator $validator): void
    {
        if ($validator->errors()->has('company_id')) {
            return;
        }

        $company = Company::find($this->integer('company_id'));

        if (! $company || ! $this->user()?->canAccessCompany($company)) {
            $validator->errors()->add('company_id', __('You may only create purchase requests for companies you can access.'));
        }
    }

    private function validateVendorCompany(Validator $validator): void
    {
        if ($this->input('vendor_id') === null || $validator->errors()->hasAny(['company_id', 'vendor_id'])) {
            return;
        }

        $vendorBelongsToCompany = Vendor::query()
            ->whereKey($this->integer('vendor_id'))
            ->where('vendors.status', Vendor::STATUS_ACTIVE)
            ->whereHas('companies', fn ($query) => $query
                ->whereKey($this->integer('company_id'))
                ->where('companies.status', Company::STATUS_ACTIVE)
                ->where('company_vendor.status', Company::STATUS_ACTIVE))
            ->exists();

        if (! $vendorBelongsToCompany) {
            $validator->errors()->add('vendor_id', __('The selected vendor is not active for the selected company.'));
        }
    }

    private function validateActiveProducts(Validator $validator): void
    {
        $productIds = collect((array) $this->input('items', []))
            ->pluck('product_service_id')
            ->filter()
            ->map(fn (mixed $productId): int => (int) $productId)
            ->unique()
            ->values();

        if ($productIds->isEmpty()) {
            return;
        }

        $activeProductIds = ProductService::query()
            ->whereIn('id', $productIds)
            ->where('status', ProductService::STATUS_ACTIVE)
            ->pluck('id')
            ->all();

        $inactiveProductIds = $productIds->diff($activeProductIds);

        foreach ((array) $this->input('items', []) as $index => $item) {
            if ($inactiveProductIds->contains((int) ($item['product_service_id'] ?? 0))) {
                $validator->errors()->add("items.{$index}.product_service_id", __('Only active products or services can be selected.'));
            }
        }
    }
}
