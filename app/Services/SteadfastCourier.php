<?php

namespace App\Services;

use App\Models\EcommerceOrder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

class SteadfastCourier
{
    public function payload(EcommerceOrder $order, string $amountDue): array
    {
        return $this->shipmentPayload('UDDOG-'.$order->organization_id.'-'.$order->id.'-'.$order->number, $order->customer_name, $order->phone, $order->address, $amountDue);
    }

    public function shipmentPayload(string $invoice, string $name, string $recipientPhone, string $address, string $amountDue): array
    {
        $phone = preg_replace('/^(?:00880|\+?880)/', '0', preg_replace('/[\s()-]+/', '', $recipientPhone));
        if (! preg_match('/\A01[0-9]{9}\z/', $phone) || mb_strlen($address) > 250) {
            throw ValidationException::withMessages([
                'order' => 'Steadfast requires a Bangladesh mobile number and a delivery address of at most 250 characters.',
            ]);
        }

        return [
            'invoice' => $invoice,
            'recipient_name' => $name,
            'recipient_phone' => $phone,
            'recipient_address' => $address,
            'cod_amount' => $amountDue,
        ];
    }

    public function deliveryStatus(array $settings, string $trackingCode): string
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders(['Api-Key' => $settings['api_key'], 'Secret-Key' => $settings['secret_key']])
                ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->get('https://portal.packzy.com/api/v1/status_by_trackingcode/'.rawurlencode($trackingCode));
        } catch (ConnectionException) {
            $response = null;
        }

        if (in_array($response?->status(), [401, 403], true)) {
            throw ValidationException::withMessages(['courier' => 'Steadfast rejected the saved API credentials. Check your courier settings.']);
        }

        $status = $response?->json('delivery_status');
        if (! $response?->successful() || ! is_string($status) || ! preg_match('/\A[a-z_]{1,50}\z/', $status) || $status === 'unknown') {
            throw ValidationException::withMessages(['courier' => 'Steadfast could not provide a delivery status for this tracking code.']);
        }

        return $status;
    }

    public function book(array $settings, array $payload): array
    {
        try {
            $response = Http::acceptJson()
                ->withHeaders(['Api-Key' => $settings['api_key'], 'Secret-Key' => $settings['secret_key']])
                ->withoutRedirecting()->connectTimeout(3)->timeout(10)
                ->post('https://portal.packzy.com/api/v1/create_order', $payload);
        } catch (ConnectionException) {
            return ['state' => 'review'];
        }

        if (in_array($response->status(), [401, 403], true)) {
            return ['state' => 'credentials_rejected'];
        }

        $id = $response->json('consignment.consignment_id');
        $tracking = $response->json('consignment.tracking_code');
        if (! $response->successful() || (! is_int($id) && ! is_string($id)) || ! ctype_digit((string) $id)
            || ! is_string($tracking) || ! preg_match('/\A[A-Za-z0-9_-]{1,100}\z/', $tracking)) {
            return ['state' => 'review'];
        }

        return ['state' => 'booked', 'consignment_id' => (string) $id, 'tracking_code' => $tracking];
    }
}
