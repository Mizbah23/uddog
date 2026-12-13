<?php

namespace App\Http\Controllers;

use App\BranchAccess;
use App\Models\Document;
use App\Models\EcommerceOrder;
use App\Services\SteadfastCourier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SaleCourierController extends Controller
{
    public function show(Request $request, int $document): JsonResponse
    {
        $sale = $this->sale($request, $document);
        $online = $this->onlineOrder($sale);
        $settings = $request->user()->organization()->firstOrFail()->courier_settings ?? [];

        return response()->json([
            'booking' => $online ? $online->courier_booking : $sale->courier_booking,
            'online_order' => $online !== null,
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'recipient_name' => $sale->contact?->name,
            'phone' => $sale->contact?->phone,
            'address' => $sale->contact?->address,
            'cod_amount' => $sale->balance_due,
        ]);
    }

    public function update(Request $request, int $document, SteadfastCourier $courier): JsonResponse
    {
        $sale = $this->sale($request, $document);
        $data = $request->validate([
            'action' => ['required', Rule::in(['book', 'link', 'reset'])],
            'recipient_name' => ['required_if:action,book', 'nullable', 'string', 'max:100'],
            'phone' => ['required_if:action,book', 'nullable', 'string', 'max:24'],
            'address' => ['required_if:action,book', 'nullable', 'string', 'max:250'],
            'tracking_code' => ['required_if:action,link', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/'],
        ]);
        $settings = $request->user()->organization()->firstOrFail()->courier_settings ?? [];
        $payload = null;
        $connection = $sale->getConnection();
        $booking = $connection->transaction(function () use ($sale, $data, $settings, $courier, &$payload): ?array {
            $locked = $sale->newQuery()->lockForUpdate()->findOrFail($sale->id);
            if ($this->onlineOrder($locked)) {
                throw ValidationException::withMessages(['courier' => 'Manage this storefront shipment in Online Orders.']);
            }
            $existing = $locked->courier_booking ?? [];
            $state = $existing['state'] ?? null;
            $inProgress = $state === 'booking' && $existing['started_at'] > now()->subMinute()->timestamp;
            if ($state === 'booked' || $inProgress) {
                throw ValidationException::withMessages(['courier' => 'A shipment already exists or is being booked for this sale.']);
            }

            $invoice = 'UDDOG-SALE-'.$locked->organization_id.'-'.$locked->id.'-'.$locked->number;
            if ($data['action'] === 'link') {
                $locked->courier_booking = ['state' => 'booked', 'invoice' => $invoice, 'tracking_code' => $data['tracking_code']];
            } elseif ($data['action'] === 'reset') {
                if (! in_array($state, ['booking', 'review'], true)) {
                    throw ValidationException::withMessages(['courier' => 'This shipment does not need review.']);
                }
                $locked->courier_booking = null;
            } else {
                if (in_array($state, ['booking', 'review'], true)) {
                    throw ValidationException::withMessages(['courier' => 'Check Steadfast for the existing shipment before booking again.']);
                }
                if (! ($settings['enabled'] ?? false) || ! isset($settings['api_key'], $settings['secret_key'])) {
                    throw ValidationException::withMessages(['courier' => 'Enable Steadfast booking and save your credentials in Online Orders first.']);
                }
                $payload = $courier->shipmentPayload($invoice, $data['recipient_name'], $data['phone'], $data['address'], $locked->balance_due);
                $locked->courier_booking = ['state' => 'booking', 'invoice' => $invoice, 'started_at' => now()->timestamp, 'attempt' => (string) Str::uuid()];
            }
            $locked->save();

            return $locked->courier_booking;
        });

        if ($payload !== null) {
            $result = $courier->book($settings, $payload);
            $booking = $connection->transaction(function () use ($sale, $booking, $result): ?array {
                $locked = $sale->newQuery()->lockForUpdate()->findOrFail($sale->id);
                if (($locked->courier_booking['attempt'] ?? null) === $booking['attempt']) {
                    $locked->courier_booking = [...$result, 'invoice' => $booking['invoice']];
                    $locked->save();
                }

                return $locked->courier_booking;
            });
        }

        return response()->json(['booking' => $booking]);
    }

    public function status(Request $request, int $document, SteadfastCourier $courier): JsonResponse
    {
        $sale = $this->sale($request, $document);
        $online = $this->onlineOrder($sale);
        $tracking = ($online ? $online->courier_booking : $sale->courier_booking)['tracking_code'] ?? null;
        $settings = $request->user()->organization()->firstOrFail()->courier_settings ?? [];
        if (! $tracking || ! isset($settings['api_key'], $settings['secret_key'])) {
            throw ValidationException::withMessages(['courier' => 'A Steadfast tracking code and saved API credentials are required.']);
        }

        return response()->json(['delivery_status' => $courier->deliveryStatus($settings, $tracking)])
            ->header('Cache-Control', 'no-store');
    }

    private function sale(Request $request, int $document): Document
    {
        $organization = $request->user()->organization()->firstOrFail();
        abort_unless($organization->ecommerce_enabled, 404);
        $sale = Document::query()->where('organization_id', $organization->id)->where('type', 'sale')->findOrFail($document);
        app(BranchAccess::class)->ensure($request->user(), $organization->id, $sale->branch_id);

        return $sale;
    }

    private function onlineOrder(Document $sale): ?EcommerceOrder
    {
        return EcommerceOrder::query()->where('organization_id', $sale->organization_id)->where('document_id', $sale->id)->first();
    }
}
