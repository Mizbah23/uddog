<?php

namespace App\Http\Controllers;

use App\BranchAccess;
use App\Models\Contact;
use App\Models\Document;
use App\Models\OpeningDuePayment;
use App\Models\SupportImpersonation;
use App\Services\CashBalanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ContactDirectoryController extends Controller
{
    public function customers(Request $request): JsonResponse
    {
        return $this->directory($request, 'customer');
    }

    public function suppliers(Request $request): JsonResponse
    {
        return $this->directory($request, 'supplier');
    }

    public function collectOpeningDue(Request $request, int $contact): JsonResponse
    {
        $organizationId = $this->organizationId();
        $data = $request->validate([
            'branch_id' => ['required', 'integer'],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:999999999999.99', 'decimal:0,2'],
            'payment_method' => ['required', Rule::in(['cash', 'card', 'mobile_banking', 'bank_transfer'])],
            'payment_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);
        app(BranchAccess::class)->ensure(Auth::user(), $organizationId, $data['branch_id']);
        $payment = (new Contact)->getConnection()->transaction(function () use ($organizationId, $contact, $data): OpeningDuePayment {
            $customer = Contact::query()->where('organization_id', $organizationId)
                ->whereIn('type', ['customer', 'both'])->lockForUpdate()->findOrFail($contact);
            $paid = OpeningDuePayment::query()->where('contact_id', $customer->id)->sum('amount');
            $remaining = CashBalanceService::cents($customer->opening_due) - CashBalanceService::cents($paid);
            if (CashBalanceService::cents($data['amount']) > $remaining) {
                throw ValidationException::withMessages(['amount' => 'The amount exceeds the remaining opening due.']);
            }

            return OpeningDuePayment::create([...$data, 'organization_id' => $organizationId, 'contact_id' => $customer->id, 'created_by' => Auth::id()]);
        });

        return response()->json($payment, 201);
    }

    private function directory(Request $request, string $type): JsonResponse
    {
        $organizationId = $this->organizationId();
        $branchIds = app(BranchAccess::class)->ids(Auth::user(), $organizationId);
        $contacts = Contact::query()
            ->where('organization_id', $organizationId)
            ->whereIn('type', [$type, 'both'])
            ->orderBy('name')
            ->get();
        $metrics = $this->metrics($organizationId, $type, $branchIds);

        $openingPayments = $type === 'customer' ? OpeningDuePayment::query()->where('organization_id', $organizationId)
            ->selectRaw('contact_id, SUM(amount) as total')->groupBy('contact_id')->pluck('total', 'contact_id') : collect();

        $points = $type === 'customer' ? $this->customerPoints($organizationId, $branchIds) : [];
        $today = Carbon::today('Asia/Dhaka');

        return response()->json($contacts->map(function (Contact $contact) use ($metrics, $type, $openingPayments, $today, $points) {
            $metric = $metrics[$contact->id] ?? ['gross' => 0, 'returns' => 0, 'paid' => 0];
            $total = $metric['gross'] - $metric['returns'];
            $openingPaid = (float) $openingPayments->get($contact->id, 0);
            $paid = $metric['paid'] + $openingPaid;

            return [
                ...$contact->toArray(),
                ...($type === 'customer' ? [
                    'customer_points' => $points[$contact->id] ?? 0,
                    'last_purchase_days' => isset($metric['last_purchase_date'])
                        ? max(0, (int) Carbon::parse($metric['last_purchase_date'], 'Asia/Dhaka')->startOfDay()->diffInDays($today))
                        : null,
                ] : []),
                ...($type === 'customer' ? ['opening_due_remaining' => number_format((float) $contact->opening_due - $openingPaid, 2, '.', '')] : []),
                $type === 'customer' ? 'sales_total' : 'purchases_total' => number_format($total, 2, '.', ''),
                'paid_total' => number_format($paid, 2, '.', ''),
                'balance_total' => number_format($total - $paid + ($type === 'customer' ? (float) $contact->opening_due : (float) $contact->opening_payable), 2, '.', ''),
            ];
        })->values());
    }

    private function customerPoints(int $organizationId, array $branchIds): array
    {
        $points = [];
        $sales = Document::query()->where('documents.organization_id', $organizationId)
            ->whereIn('documents.branch_id', $branchIds)->whereNotNull('customer_point_rate')
            ->select(['documents.id', 'documents.contact_id', 'documents.subtotal', 'documents.discount', 'documents.customer_point_rate', 'documents.customer_points_per_threshold'])
            ->selectSub(Document::query()->from('documents as returns')
                ->whereColumn('returns.organization_id', 'documents.organization_id')
                ->whereColumn('returns.sale_id', 'documents.id')->where('returns.type', 'sale_return')
                ->selectRaw('SUM(returns.subtotal - returns.discount)'), 'returned_value');

        foreach ($sales->lazyById(1000, 'documents.id', 'id') as $sale) {
            $net = CashBalanceService::cents($sale->subtotal) - CashBalanceService::cents($sale->discount)
                - CashBalanceService::cents($sale->returned_value ?? 0);
            $points[$sale->contact_id] = ($points[$sale->contact_id] ?? 0)
                + intdiv(max(0, $net), CashBalanceService::cents($sale->customer_point_rate)) * (int) $sale->customer_points_per_threshold;
        }

        return $points;
    }

    private function metrics(int $organizationId, string $type, array $branchIds): array
    {
        $positiveTypes = $type === 'customer' ? ['sale', 'resale'] : ['purchase'];
        $returnType = $type === 'customer' ? 'sale_return' : 'purchase_return';
        $metrics = [];

        Document::query()
            ->selectRaw("contact_id, type, MAX(document_date) as latest_date, SUM(total) as total, SUM(amount_paid) as paid, SUM(CASE WHEN payment_method IS NOT NULL AND payment_method != 'credit' THEN total ELSE 0 END) as refunded")
            ->where('organization_id', $organizationId)
            ->whereIn('branch_id', $branchIds)
            ->whereIn('type', [...$positiveTypes, $returnType])
            ->groupBy('contact_id', 'type')
            ->get()
            ->each(function (Document $document) use (&$metrics, $positiveTypes) {
                $metrics[$document->contact_id] ??= ['gross' => 0, 'returns' => 0, 'paid' => 0];
                if (in_array($document->type, $positiveTypes, true)) {
                    $metrics[$document->contact_id]['gross'] += (float) $document->total;
                    $metrics[$document->contact_id]['paid'] += (float) $document->paid;
                    $metrics[$document->contact_id]['last_purchase_date'] = max(
                        $metrics[$document->contact_id]['last_purchase_date'] ?? '',
                        $document->latest_date,
                    );
                } else {
                    $metrics[$document->contact_id]['returns'] += (float) $document->total;
                    if ($document->type === 'sale_return') {
                        $metrics[$document->contact_id]['paid'] -= (float) $document->refunded;
                    }
                }
            });

        return $metrics;
    }

    private function organizationId(): int
    {
        if (Auth::user()?->isSuperadmin() && ! SupportImpersonation::activeFor(request())) {
            abort(403, 'Open a company through View as owner before using its workspace.');
        }
        abort_unless(Auth::user()?->organization_id, 403, 'Select a client account before using the inventory workspace.');

        return Auth::user()->organization_id;
    }
}
