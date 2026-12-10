<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\SupportImpersonation;
use App\Services\TenantProvisioner;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SystemSetupController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $organization = $this->organization($request);

        return response()->json([...$organization->setup(), 'company' => $organization->only(['name', 'phone', 'address'])]);
    }

    public function update(Request $request, TenantProvisioner $provisioner): JsonResponse
    {
        $organization = $this->organization($request);
        if (is_string($request->input('settings'))) {
            $settings = json_decode($request->input('settings'), true);
            abort_unless(is_array($settings), 422, 'Invalid system settings.');
            $request->merge($settings);
        }

        $data = $request->validate([
            'hero_files' => ['sometimes', 'array', 'max:5'],
            'hero_files.*' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:max_width=3840,max_height=2160'],
            'remove_hero_images' => ['sometimes', 'array', 'max:5'],
            'remove_hero_images.*' => ['required', 'string', 'max:100'],
            'logo_file' => ['sometimes', 'required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'],
            'ecommerce' => ['sometimes', 'array:name,hero,subtitle,primary_color,hero_color,accent_color,logo_url,favicon_url,delivery_areas,hero_images,customer_tracking'],
            'ecommerce.customer_tracking' => ['sometimes', 'boolean'],
            'ecommerce.hero_images' => ['exclude'],
            'ecommerce.logo_url' => ['nullable', 'url:https', 'max:2048'],
            'ecommerce.favicon_url' => ['nullable', 'url:https', 'max:2048'],
            'ecommerce.delivery_areas' => ['sometimes', 'array', 'list', 'max:100'],
            'ecommerce.delivery_areas.*' => ['required', 'array:name,charge'],
            'ecommerce.delivery_areas.*.name' => ['required', 'string', 'max:100', 'distinct:ignore_case'],
            'ecommerce.delivery_areas.*.charge' => ['required', 'numeric', 'min:0', 'max:999999.99', 'decimal:0,2'],
            'ecommerce.name' => ['nullable', 'string', 'max:100'],
            'ecommerce.hero' => ['nullable', 'string', 'max:200'],
            'ecommerce.subtitle' => ['nullable', 'string', 'max:600'],
            'ecommerce.primary_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'ecommerce.hero_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'ecommerce.accent_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'company' => ['sometimes', 'array:name,phone,address'],
            'company.name' => ['required_with:company', 'string', 'max:255', Rule::unique('organizations', 'name')->ignore($organization)],
            'company.phone' => ['nullable', 'string', 'max:50'],
            'company.address' => ['nullable', 'string', 'max:1000'],
            'sales' => ['required', 'array:customer_point_rate,customer_points_per_threshold,show_invoice_discount_tax,manual_unit_price,allow_due_sales,allow_installment_sales,allow_sales_returns,allow_resales,default_payment_method'],
            'sales.show_invoice_discount_tax' => ['sometimes', 'boolean'],
            'sales.customer_points_per_threshold' => ['sometimes', 'required', 'integer', 'min:1', 'max:1000'],
            'sales.customer_point_rate' => ['sometimes', 'required', 'numeric', 'decimal:0,2', 'min:0.01', 'max:999999999999.99'],
            'sales.manual_unit_price' => ['sometimes', 'boolean'],
            'sales.allow_due_sales' => ['required', 'boolean'],
            'sales.allow_installment_sales' => ['required', 'boolean'],
            'sales.allow_sales_returns' => ['required', 'boolean'],
            'sales.allow_resales' => ['required', 'boolean'],
            'sales.default_payment_method' => ['required', Rule::in(['cash', 'card', 'mobile_banking', 'bank_transfer'])],
            'purchases' => ['required', 'array:allow_purchase_returns'],
            'purchases.allow_purchase_returns' => ['required', 'boolean'],
            'supplier_advances' => ['sometimes', 'array:enabled'],
            'supplier_advances.enabled' => ['sometimes', 'boolean'],
            'store' => ['required', 'array:allow_stock_adjustments,allow_stock_transfers,allow_cash_handover,allow_staff_custom_dates,default_reorder_level,units,unit_conversions'],
            'store.allow_stock_adjustments' => ['required', 'boolean'],
            'store.allow_stock_transfers' => ['required', 'boolean'],
            'store.allow_cash_handover' => ['sometimes', 'boolean'],
            'store.allow_staff_custom_dates' => ['sometimes', 'boolean'],
            'store.default_reorder_level' => ['required', 'numeric', 'min:0', 'max:999999', 'decimal:0,3'],
            'store.units' => ['sometimes', 'array', 'min:1', 'max:50'],
            'store.units.*' => ['required', 'string', 'max:30', 'distinct:strict'],
            'store.unit_conversions' => ['sometimes', 'array'],
            'store.unit_conversions.*' => ['required', 'integer', 'min:1', 'max:1000000'],
            'store.unit_conversions.pc' => ['sometimes', 'integer', Rule::in([1])],
        ]);
        $data['store']['units'] = array_values(array_unique($data['store']['units'] ?? $organization->setup()['store']['units']));
        $data['store']['allow_cash_handover'] = (bool) ($data['store']['allow_cash_handover'] ?? $organization->setup()['store']['allow_cash_handover']);
        $data['store']['allow_staff_custom_dates'] = (bool) ($data['store']['allow_staff_custom_dates'] ?? $organization->setup()['store']['allow_staff_custom_dates']);
        $data['supplier_advances']['enabled'] = (bool) ($data['supplier_advances']['enabled'] ?? $organization->setup()['supplier_advances']['enabled']);
        $existingConversions = $organization->setup()['store']['unit_conversions'];
        $submittedConversions = $data['store']['unit_conversions'] ?? $existingConversions;
        $data['store']['unit_conversions'] = [];
        foreach (array_unique([...array_keys(Organization::defaultUnitConversions()), ...$data['store']['units']]) as $unit) {
            $data['store']['unit_conversions'][$unit] = $unit === 'pc' ? 1 : (int) ($submittedConversions[$unit] ?? $existingConversions[$unit] ?? 1);
        }
        $newHeroImages = [];
        $uploaded = [];
        $disk = Storage::disk('local');
        try {
            if (isset($data['logo_file'])) {
                abort_unless($organization->ecommerce_enabled, 403);
                $path = $data['logo_file']->store('store-branding/'.$organization->id, 'local');
                abort_if($path === false, 500, 'The storefront image could not be saved.');
                $uploaded[] = $path;
                $data['ecommerce']['logo_url'] = route('ecommerce.branding', ['image' => basename($path)], false);
            }

            foreach ($data['hero_files'] ?? [] as $file) {
                abort_unless($organization->ecommerce_enabled, 403);
                $path = $file->store('store-branding/'.$organization->id, 'local');
                abort_if($path === false, 500, 'The storefront image could not be saved.');
                $uploaded[] = $path;
                $newHeroImages[] = route('ecommerce.branding', ['image' => basename($path)], false);
            }

            $replaced = $organization->getConnection()->transaction(function () use ($organization, $data, $newHeroImages): array {
                $current = Organization::query()->lockForUpdate()->findOrFail($organization->id);
                $oldBranding = $current->setup()['ecommerce'];
                $branding = array_replace($oldBranding, $data['ecommerce'] ?? []);
                // Older settings could reference the same upload as both logo and favicon.
                if ($branding['logo_url'] !== $oldBranding['logo_url']
                    && $oldBranding['favicon_url'] === $oldBranding['logo_url']
                    && ! array_key_exists('favicon_url', $data['ecommerce'] ?? [])) {
                    $branding['favicon_url'] = null;
                }
                $branding['hero_images'] = [
                    ...array_diff($oldBranding['hero_images'], $data['remove_hero_images'] ?? []),
                    ...$newHeroImages,
                ];
                if (count($branding['hero_images']) > 5) {
                    throw ValidationException::withMessages(['hero_files' => 'You can save up to five hero banners.']);
                }

                $current->update([
                    ...($data['company'] ?? []),
                    'system_settings' => [
                        ...collect($data)->only(['purchases', 'supplier_advances', 'store'])->all(),
                        'sales' => [
                            ...$data['sales'],
                            'show_invoice_discount_tax' => (bool) ($data['sales']['show_invoice_discount_tax'] ?? $current->setup()['sales']['show_invoice_discount_tax']),
                            'customer_points_per_threshold' => $current->customer_points_enabled
                                ? (int) ($data['sales']['customer_points_per_threshold'] ?? $current->setup()['sales']['customer_points_per_threshold'])
                                : $current->setup()['sales']['customer_points_per_threshold'],
                            'customer_point_rate' => $current->customer_points_enabled ? ($data['sales']['customer_point_rate'] ?? $current->setup()['sales']['customer_point_rate']) : $current->setup()['sales']['customer_point_rate'],
                            'manual_unit_price' => (bool) ($data['sales']['manual_unit_price'] ?? $current->setup()['sales']['manual_unit_price']),
                        ],
                        'ecommerce' => $branding,
                    ],
                ]);

                return array_diff(
                    [$oldBranding['logo_url'], $oldBranding['favicon_url'], ...$oldBranding['hero_images']],
                    [$branding['logo_url'], $branding['favicon_url'], ...$branding['hero_images']],
                );
            });
        } catch (\Throwable $exception) {
            $disk->delete($uploaded);
            throw $exception;
        }

        foreach ($replaced as $url) {
            if (is_string($url) && preg_match('~\A/online-store/branding/([a-zA-Z0-9]+\.(?:png|jpe?g|webp))\z~', $url, $matches)) {
                $disk->delete('store-branding/'.$organization->id.'/'.$matches[1]);
            }
        }
        $organization->refresh();
        $provisioner->syncOrganizationShadow($organization);

        return response()->json([...$organization->fresh()->setup(), 'company' => $organization->only(['name', 'phone', 'address'])]);
    }

    private function organization(Request $request): Organization
    {
        $organization = Organization::query()->findOrFail($request->user()->organization_id);
        abort_if($organization->isDemo() && ! SupportImpersonation::activeFor($request), 403);

        return $organization;
    }
}
