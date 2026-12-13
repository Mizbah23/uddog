<?php

namespace App\Http\Controllers;

use App\BranchAccess;
use App\Models\Branch;
use App\Models\Contact;
use App\Models\Document;
use App\Models\EcommerceOrder;
use App\Models\Organization;
use App\Models\Product;
use App\Models\ProductStock;
use App\Services\InventoryService;
use App\Services\SteadfastCourier;
use App\Support\StorefrontDomains;
use App\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EcommerceController extends Controller
{
    private function publicStore(Request $request): Organization
    {
        $organization = app(TenantContext::class)->organization();
        if (! $organization && ! config('tenancy.enabled') && $request->attributes->has(StorefrontDomains::REQUEST_COMPANY)) {
            $organization = Organization::query()->findOrFail($request->attributes->get(StorefrontDomains::REQUEST_COMPANY));
        }
        if (! $organization && ! config('tenancy.enabled')) {
            $suffix = '.'.strtolower((string) config('tenancy.base_domain'));
            $host = strtolower($request->getHost());
            abort_unless(str_ends_with($host, $suffix), 404);
            $label = substr($host, 0, -strlen($suffix));
            abort_if($label === '' || str_contains($label, '.'), 404);
            $organization = Organization::query()->where('subdomain', $label)->firstOrFail();
        }
        abort_unless($organization?->ecommerce_enabled && $organization->canUseWorkspace(), 404);
        $this->expireReservations($organization->id);

        return $organization;
    }

    private function ownerStore(Request $request): Organization
    {
        $organization = $request->user()->organization()->firstOrFail();
        abort_unless($organization->ecommerce_enabled, 404);
        $this->expireReservations($organization->id);

        return $organization;
    }

    private function expireReservations(int $organizationId): void
    {
        EcommerceOrder::query()->where('organization_id', $organizationId)->where('status', 'pending')
            ->where('created_at', '<=', now()->subHours(12))
            ->update(['status' => 'expired', 'processed_at' => now()]);
    }

    private function storefrontBranch(Organization $organization): Branch
    {
        return Branch::query()->where('organization_id', $organization->id)->where('active', true)
            ->where('is_default', true)->firstOrFail();
    }

    private function available(Product $product, int $branchId): float
    {
        $sourceId = $product->stock_source_product_id ?: $product->id;
        $quantity = (float) ProductStock::query()->where('organization_id', $product->organization_id)
            ->where('branch_id', $branchId)->where('product_id', $sourceId)->value('quantity_on_hand');
        $ratio = $product->stock_source_product_id ? (float) $product->stock_source_quantity : 1;
        $quantity -= $this->reservedStock($product->organization_id, $branchId)[$sourceId] ?? 0;

        return $ratio > 0 ? max(0, floor($quantity / $ratio * 1000) / 1000) : 0;
    }

    private function reservedStock(int $organizationId, int $branchId): array
    {
        $orders = EcommerceOrder::query()->where('organization_id', $organizationId)->where('branch_id', $branchId)->where('status', 'pending')->where('created_at', '>', now()->subHours(12))->get(['items']);
        $ids = $orders->flatMap(fn ($order) => array_column($order->items, 'product_id'))->unique();
        $products = Product::query()->where('organization_id', $organizationId)->whereIn('id', $ids)->get()->keyBy('id');
        $reserved = [];
        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $product = $products->get($item['product_id']);
                if (! $product) {
                    continue;
                }
                $source = $item['stock_source_id'] ?? ($product->stock_source_product_id ?: $product->id);
                $ratio = $item['stock_ratio'] ?? ($product->stock_source_product_id ? (float) $product->stock_source_quantity : 1);
                $reserved[$source] = ($reserved[$source] ?? 0) + (float) $item['quantity'] * $ratio;
            }
        }

        return $reserved;
    }

    public function show(Request $request): Response
    {
        $organization = $this->publicStore($request);
        $branch = $this->storefrontBranch($organization);
        $origin = $this->storefrontOrigin($request, $organization);

        $catalog = $this->catalogData($organization, $branch);

        return response()->view('ecommerce', [
            'storeName' => $catalog['store']['name'],
            'storefrontUrl' => $this->storefrontUrl($origin),
            'initialData' => $catalog,
        ])->header('Cache-Control', 'no-store');
    }

    public function product(Request $request, int $product): Response|JsonResponse
    {
        $organization = $this->publicStore($request);
        $branch = $this->storefrontBranch($organization);
        $record = $this->publicProducts($organization)->whereKey($product)->with('category:id,name')->firstOrFail();
        $store = $this->storeData($organization, $branch);
        $detail = $this->productData($record, $this->available($record, $branch->id), true);

        if ($organization->ecommerce_pack_sizes && filled($record->ecommerce_pack_group) && ! $record->stock_source_product_id) {
            $detail['pack_sizes'] = $this->publicProducts($organization)
                ->whereKeyNot($record->id)
                ->whereNull('stock_source_product_id')
                ->where('ecommerce_pack_group', $record->ecommerce_pack_group)
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Product $pack): array => [
                    'name' => $pack->name,
                    'url' => route('ecommerce.products.show', ['product' => $pack->id], false),
                ])->all();
        }

        if ($request->expectsJson()) {
            return response()->json(['store' => $store, 'product' => $detail])->header('Cache-Control', 'no-store');
        }

        $origin = $this->storefrontOrigin($request, $organization);
        $canonicalUrl = $origin.route('ecommerce.products.show', ['product' => $record->id], false);
        $images = array_map(
            fn (string $image): string => str_starts_with($image, '/') ? $origin.$image : $image,
            $detail['images'] ?: array_filter([$detail['image_url']]),
        );
        $structuredData = array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            'name' => $detail['name'],
            'description' => $detail['description'],
            'image' => $images,
            'url' => $canonicalUrl,
            'offers' => $detail['price'] === null ? null : [
                '@type' => 'Offer',
                'url' => $canonicalUrl,
                'priceCurrency' => 'BDT',
                'price' => $detail['price'],
                'availability' => $detail['in_stock'] ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
            ],
        ], fn ($value) => $value !== null && $value !== '' && $value !== []);

        return response()->view('ecommerce', [
            'storeName' => $store['name'],
            'storefrontUrl' => $this->storefrontUrl($origin),
            'canonicalUrl' => $canonicalUrl,
            'product' => $detail,
            'structuredData' => $structuredData,
            'initialData' => ['store' => $store, 'product' => $detail],
        ])->header('Cache-Control', 'no-store');
    }

    public function sitemap(Request $request): Response|RedirectResponse
    {
        $organization = $this->publicStore($request);
        $this->storefrontBranch($organization);
        $origin = $this->storefrontOrigin($request, $organization);

        if ($origin !== $request->getSchemeAndHttpHost()) {
            return redirect()->away($origin.'/sitemap.xml', 301);
        }

        return response()->view('ecommerce-sitemap', [
            'storefrontUrl' => $this->storefrontUrl($origin),
            'origin' => $origin,
            'productIds' => $this->publicProducts($organization)->orderBy('id')->pluck('id'),
        ])->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    private function storefrontOrigin(Request $request, Organization $organization): string
    {
        $host = StorefrontDomains::preferredHost($organization);

        if ($host === null || $host === $request->getHost()) {
            return $request->getSchemeAndHttpHost();
        }

        return 'https://'.$host;
    }

    private function storefrontUrl(string $origin): string
    {
        $host = parse_url($origin, PHP_URL_HOST);

        return $origin.(StorefrontDomains::companyForHost($host) !== null ? '/' : route('ecommerce.storefront', [], false));
    }

    public function branding(Request $request, string $image): StreamedResponse
    {
        $organization = $this->publicStore($request);
        $settings = $organization->setup()['ecommerce'];
        $url = route('ecommerce.branding', ['image' => $image], false);
        abort_unless(in_array($url, [$settings['logo_url'], $settings['favicon_url'], ...$settings['hero_images']], true), 404);

        $disk = Storage::disk('local');
        $path = 'store-branding/'.$organization->id.'/'.$image;
        abort_unless($disk->exists($path), 404);

        return $disk->response($path, null, [
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'public, max-age=86400',
        ]);
    }

    public function image(Request $request, int $product, string $image): StreamedResponse
    {
        $organization = $this->publicStore($request);
        $record = $this->publicProducts($organization)->whereKey($product)->firstOrFail();

        return app(ProductImageController::class)->image($record, $image);
    }

    public function catalog(Request $request): JsonResponse
    {
        $organization = $this->publicStore($request);
        $branch = $this->storefrontBranch($organization);

        return response()->json($this->catalogData($organization, $branch))
            ->header('Cache-Control', 'no-store');
    }

    private function catalogData(Organization $organization, Branch $branch): array
    {
        $products = $this->publicProducts($organization)->with('category:id,name')->orderBy('name')->get();
        $stocks = ProductStock::query()->where('organization_id', $organization->id)->where('branch_id', $branch->id)
            ->whereIn('product_id', $products->map(fn (Product $product) => $product->stock_source_product_id ?: $product->id))
            ->pluck('quantity_on_hand', 'product_id');
        $reserved = $this->reservedStock($organization->id, $branch->id);
        $items = $products->map(function (Product $product) use ($stocks, $reserved): array {
            $source = $product->stock_source_product_id ?: $product->id;
            $stock = (float) ($stocks[$source] ?? 0) - ($reserved[$source] ?? 0);
            $ratio = $product->stock_source_product_id ? (float) $product->stock_source_quantity : 1;
            $available = $ratio > 0 ? max(0, floor($stock / $ratio * 1000) / 1000) : 0;

            return $this->productData($product, $available);
        });

        $categories = $items->groupBy('category')->map(fn ($products, $name): array => [
            'name' => (string) $name,
            'image' => $products->first(fn (array $product): bool => ! empty($product['image_url']))['image_url'] ?? null,
        ])->values();

        return ['store' => $this->storeData($organization, $branch), 'products' => $items, 'categories' => $categories];
    }

    private function publicProducts(Organization $organization): Builder
    {
        return Product::query()->where('organization_id', $organization->id)
            ->where('active', true)->where('ecommerce_visible', true)
            ->when(! $organization->shared_stock_sales, fn ($query) => $query->whereNull('stock_source_product_id'));
    }

    private function storeData(Organization $organization, Branch $branch): array
    {
        $appearance = $organization->setup()['ecommerce'];

        return [
            'name' => $appearance['name'] ?: $organization->name,
            'appearance' => $appearance,
            'phone' => $organization->phone ?: $branch->phone,
            'address' => $organization->address ?: $branch->address,
        ];
    }

    private function productData(Product $product, float $available, bool $withDescription = false): array
    {
        $minimum = $product->usesWholePieces() ? 1 : 0.001;
        $data = [
            'id' => $product->id,
            'name' => $product->name,
            'unit' => $product->unit,
            'category' => $product->category?->name ?? 'Everyday essentials',
            'price' => $product->is_gold_item ? null : $product->sale_price,
            'images' => array_map(fn ($path) => '/online-store/products/'.$product->id.'/images/'.basename($path), $product->ecommerce_images ?? []),
            'image_url' => ! empty($product->ecommerce_images) ? '/online-store/products/'.$product->id.'/images/'.basename($product->ecommerce_images[0]) : $product->ecommerce_image_url,
            'available_quantity' => $available,
            'in_stock' => $available >= $minimum,
            'quantity_step' => $minimum,
            'requires_quote' => $product->is_gold_item,
        ];

        if ($withDescription) {
            $data['description'] = $product->ecommerce_description;
        }

        return $data;
    }

    public function checkout(Request $request): JsonResponse
    {
        $organization = $this->publicStore($request);
        $branch = $this->storefrontBranch($organization);
        if (is_string($request->input('phone'))) {
            $request->merge(['phone' => preg_replace('/[\s()-]+/u', '', strtr($request->input('phone'), array_combine(
                preg_split('//u', '০১২৩৪৫৬৭৮৯', -1, PREG_SPLIT_NO_EMPTY),
                str_split('0123456789'),
            )))]);
        }
        $data = $request->validate([
            'checkout_token' => ['required', 'uuid'], 'customer_name' => ['required', 'string', 'max:100'],
            'phone' => ['required', 'string', 'regex:/\A(?:0|\+?880|00880)1[3-9][0-9]{8}\z/'], 'address' => ['required', 'string', 'max:1000'],
            'delivery_area' => ['required', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:1000'], 'expected_total' => ['required', 'numeric', 'min:0', 'max:999999999999.99'],
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*.product_id' => ['required', 'integer', 'distinct'],
            'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999', 'decimal:0,3'],
        ], ['phone.regex' => 'Enter a valid Bangladeshi mobile number, such as 01712345678 or +8801712345678.']);
        $order = DB::connection(app(TenantContext::class)->connectionName())->transaction(function () use ($organization, $branch, $data): EcommerceOrder {
            DB::connection(app(TenantContext::class)->connectionName())->table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $existing = EcommerceOrder::query()->where('organization_id', $organization->id)->where('checkout_token', $data['checkout_token'])->first();
            if ($existing) {
                return $existing;
            }
            $items = [];
            $requestedStock = [];
            $deliveryAreas = Organization::query()->findOrFail($organization->id)->setup()['ecommerce']['delivery_areas'];
            $deliveryArea = collect($deliveryAreas)->firstWhere('name', '===', $data['delivery_area']);
            if (! $deliveryArea) {
                throw ValidationException::withMessages(['delivery_area' => 'This delivery area is unavailable. Refresh the store and select an available area.']);
            }
            $deliveryCost = $deliveryArea['charge'];
            $total = (int) round((float) $deliveryCost * 100);
            foreach ($data['items'] as $item) {
                $product = Product::query()->where('organization_id', $organization->id)->where('active', true)
                    ->where('ecommerce_visible', true)->lockForUpdate()->find($item['product_id']);
                if (! $product || $product->is_gold_item || ($product->stock_source_product_id && ! $organization->shared_stock_sales)) {
                    throw ValidationException::withMessages(['items' => 'A product is no longer available online. Refresh the store and review your cart.']);
                }
                $quantity = (float) $item['quantity'];
                $source = $product->stock_source_product_id ?: $product->id;
                $ratio = $product->stock_source_product_id ? (float) $product->stock_source_quantity : 1;
                $alreadyRequested = $requestedStock[$source] ?? 0;
                if (($product->usesWholePieces() && $quantity !== floor($quantity)) || $quantity + ($ratio > 0 ? $alreadyRequested / $ratio : 0) > $this->available($product, $branch->id)) {
                    throw ValidationException::withMessages(['items' => "Please review the available quantity for {$product->name}."]);
                }
                $requestedStock[$source] = $alreadyRequested + $quantity * $ratio;
                $lineAmount = round($quantity * (float) $product->sale_price * 100);
                if (! is_finite($lineAmount) || $lineAmount < 0 || $lineAmount > 99999999999999) {
                    throw ValidationException::withMessages(['items' => 'The order total exceeds the supported range.']);
                }
                $lineTotal = (int) $lineAmount;
                $total += $lineTotal;
                if ($total > 99999999999999) {
                    throw ValidationException::withMessages(['items' => 'The order total exceeds the supported range.']);
                }
                $items[] = ['product_id' => $product->id, 'stock_source_id' => $source, 'stock_ratio' => $ratio, 'name' => $product->name, 'unit' => $product->unit, 'quantity' => $quantity, 'unit_price' => $product->sale_price, 'line_total' => number_format($lineTotal / 100, 2, '.', '')];
            }
            if ($total !== (int) round((float) $data['expected_total'] * 100)) {
                throw ValidationException::withMessages(['items' => 'Prices or delivery costs have changed. Refresh the store and review your cart before ordering.']);
            }

            do {
                $number = strtoupper(Str::random(5));
            } while (EcommerceOrder::query()->where('number', $number)->exists());

            if ($organization->setup()['ecommerce']['customer_tracking'] ?? false) {
                $this->onlineCustomer($organization, $data['customer_name'], $data['phone'], $data['address'].', '.$deliveryArea['name']);
            }

            return EcommerceOrder::create([
                'organization_id' => $organization->id, 'branch_id' => $branch->id, 'checkout_token' => $data['checkout_token'],
                'number' => $number, 'customer_name' => $data['customer_name'], 'phone' => $data['phone'],
                'address' => $data['address'].', '.$deliveryArea['name'], 'notes' => $data['notes'] ?? null, 'items' => $items,
                'delivery_cost' => $deliveryCost, 'total' => number_format($total / 100, 2, '.', ''), 'status' => 'pending',
            ]);
        });

        return response()->json(['number' => $order->number, 'status' => $order->status], 201)->header('Cache-Control', 'no-store');
    }

    public function track(Request $request): JsonResponse
    {
        $organization = $this->publicStore($request);
        if ($request->isMethod('get') && $request->filled('search')) {
            $data = $request->validate(['search' => ['required', 'string', 'max:100']]);
            $search = trim($data['search']);
            $phones = $this->phoneVariants($search);
            $orders = EcommerceOrder::query()->where('organization_id', $organization->id)
                ->where(function ($query) use ($search, $phones): void {
                    $query->where('number', strtoupper($search))->orWhereIn('phone', $phones);
                })->latest()->paginate(20, ['number', 'status', 'total', 'delivery_cost', 'items', 'created_at']);

            return response()->json($orders)->header('Cache-Control', 'no-store');
        }
        $data = $request->validate(['number' => ['required', 'string', 'max:100'], 'token' => ['required', 'uuid']]);
        $order = EcommerceOrder::query()->where('organization_id', $organization->id)->where('number', $data['number'])->where('checkout_token', $data['token'])->firstOrFail();
        if ($request->isMethod('post')) {
            DB::connection(app(TenantContext::class)->connectionName())->transaction(function () use ($order): void {
                $locked = EcommerceOrder::query()->lockForUpdate()->findOrFail($order->id);
                if ($locked->status !== 'pending') {
                    throw ValidationException::withMessages(['order' => 'Only pending orders can be cancelled.']);
                }
                $locked->update(['status' => 'cancelled', 'processed_at' => now()]);
            });
            $order->refresh();
        }

        return response()->json(['number' => $order->number, 'status' => $order->status, 'total' => $order->total])->header('Cache-Control', 'no-store');
    }

    public function visibility(Request $request, int $product): JsonResponse
    {
        $organization = $this->ownerStore($request);
        $saved = Product::query()->where('organization_id', $organization->id)->findOrFail($product);
        $data = $request->validate(['ecommerce_visible' => ['required', 'boolean']]);
        $saved->update($data);

        return response()->json(['id' => $saved->id, 'ecommerce_visible' => $saved->ecommerce_visible]);
    }

    public function orders(Request $request): JsonResponse
    {
        $organization = $this->ownerStore($request);
        if ($request->boolean('count_only')) {
            return response()->json(['count' => EcommerceOrder::query()->where('organization_id', $organization->id)->whereNull('processed_by')->count()]);
        }

        $orders = EcommerceOrder::query()->where('organization_id', $organization->id);
        $connection = $orders->getModel()->getConnection();
        $flagsAvailable = $connection->getSchemaBuilder()->hasColumn('ecommerce_orders', 'flagged_at');
        $page = (clone $orders)
            ->when($flagsAvailable && $request->boolean('flagged_only'), fn (Builder $query) => $query->whereNotNull('flagged_at'))
            ->latest('id')->paginate(100);

        if ($flagsAvailable && $page->isNotEmpty()) {
            $phones = $page->getCollection()->pluck('phone')->unique()->flatMap($this->phoneVariants(...))->unique()->values();
            $counts = $orders->whereNotNull('flagged_at')->whereIn('phone', $phones)
                ->selectRaw('phone, count(*) as flag_count')->groupBy('phone')->pluck('flag_count', 'phone');
            $page->through(function (EcommerceOrder $order) use ($counts): EcommerceOrder {
                $count = collect($this->phoneVariants($order->phone))->sum(fn (string $phone) => $counts->get($phone, 0));
                $order->setAttribute('other_flagged_orders', max(0, $count - (int) ($order->flagged_at !== null)));

                return $order;
            });
        }

        return response()->json([...$page->toArray(), 'flags_available' => $flagsAvailable])->header('Cache-Control', 'no-store');
    }

    public function flaggedCustomers(Request $request): JsonResponse
    {
        $organization = $this->ownerStore($request);
        $query = EcommerceOrder::query()->where('organization_id', $organization->id);
        $available = $query->getModel()->getConnection()->getSchemaBuilder()->hasColumn('ecommerce_orders', 'flagged_at');
        $customers = [];

        if ($available) {
            $orders = $query->whereNotNull('flagged_at')
                ->select(['id', 'phone', 'customer_name', 'number', 'flagged_at', 'flag_reason'])->lazyById();
            foreach ($orders as $order) {
                $national = $this->nationalPhone($order->phone);
                $phone = $national === null ? $order->phone : '0'.$national;
                $entry = $customers[$phone] ?? null;
                $count = ($entry['flag_count'] ?? 0) + 1;
                if ($entry === null || $order->flagged_at->greaterThanOrEqualTo($entry['last_flagged_at'])) {
                    $entry = [
                        'phone' => $phone,
                        'customer_name' => $order->customer_name,
                        'last_order_number' => $order->number,
                        'last_flagged_at' => $order->flagged_at,
                        'last_reason' => $order->flag_reason,
                    ];
                }
                $customers[$phone] = [...$entry, 'flag_count' => $count];
            }
        }

        return response()->json([
            'data' => collect($customers)->sortByDesc('last_flagged_at')->values(),
            'flags_available' => $available,
        ])->header('Cache-Control', 'no-store');
    }

    private function onlineCustomer(Organization $organization, string $name, string $phone, string $address): Contact
    {
        $phoneKey = fn (string $value): string => $this->nationalPhone($value) ?? preg_replace('/\D/', '', $value);
        $key = $phoneKey($phone);
        $customer = Contact::query()->where('organization_id', $organization->id)->whereNotNull('phone')
            ->orderBy('id')->get()->first(fn (Contact $contact): bool => $phoneKey($contact->phone) === $key);
        if ($customer) {
            return $customer;
        }

        return Contact::create(['organization_id' => $organization->id, 'type' => 'customer', 'name' => $name, 'phone' => $phone, 'address' => $address, 'active' => true]);
    }

    private function nationalPhone(string $phone): ?string
    {
        $digits = preg_replace('/[\s()+-]/', '', $phone);

        return preg_match('/^(?:00880|880|0)?(1[3-9][0-9]{8})$/', $digits, $matches) ? $matches[1] : null;
    }

    private function phoneVariants(string $phone): array
    {
        $national = $this->nationalPhone($phone);
        if ($national === null) {
            return [$phone];
        }

        return array_unique([$phone, '0'.$national, '880'.$national, '+880'.$national, '00880'.$national, $national]);
    }

    public function updateOrderFlag(Request $request, int $order): JsonResponse
    {
        $organization = $this->ownerStore($request);
        $data = $request->validate([
            'flagged' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);
        $saved = EcommerceOrder::query()->where('organization_id', $organization->id)->findOrFail($order);
        abort_unless(array_key_exists('flagged_at', $saved->getAttributes()), 503, 'Apply the database update before flagging orders.');

        $saved->getConnection()->transaction(function () use ($saved, $data): void {
            $locked = $saved->newModelQuery()->whereKey($saved->id)->lockForUpdate()->firstOrFail();
            $locked->flagged_at = $data['flagged'] ? ($locked->flagged_at ?? now()) : null;
            $locked->flag_reason = $data['flagged'] ? ($data['reason'] ?? null) : null;
            $locked->save();
        });

        return response()->json(['flagged' => (bool) $data['flagged']]);
    }

    public function courierSettings(Request $request): JsonResponse
    {
        $organization = $this->ownerStore($request);
        $settings = $organization->courier_settings ?? [];

        return response()->json([
            'enabled' => (bool) ($settings['enabled'] ?? false),
            'configured' => isset($settings['api_key'], $settings['secret_key']),
        ])->header('Cache-Control', 'no-store');
    }

    public function updateCourierSettings(Request $request): JsonResponse
    {
        $organization = $this->ownerStore($request);
        abort_unless(array_key_exists('courier_settings', $organization->getAttributes()), 503, 'Apply the database update before setting up courier booking.');
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'api_key' => ['nullable', 'required_with:secret_key', 'string', 'max:255', 'regex:/\A[!-~]+\z/'],
            'secret_key' => ['nullable', 'required_with:api_key', 'string', 'max:255', 'regex:/\A[!-~]+\z/'],
        ]);
        $settings = $organization->courier_settings ?? [];
        if (isset($data['api_key'], $data['secret_key'])) {
            $settings = ['api_key' => $data['api_key'], 'secret_key' => $data['secret_key']];
        }
        $configured = isset($settings['api_key'], $settings['secret_key']);
        if ($data['enabled'] && ! $configured) {
            throw ValidationException::withMessages(['api_key' => 'Enter both Steadfast API credentials to enable booking.']);
        }
        $organization->courier_settings = [...$settings, 'enabled' => (bool) $data['enabled']];
        $organization->save();

        return response()->json(['enabled' => (bool) $data['enabled'], 'configured' => $configured]);
    }

    public function courierStatus(Request $request, int $order, SteadfastCourier $courier): JsonResponse
    {
        $organization = $request->user()->organization()->firstOrFail();
        abort_unless($organization->ecommerce_enabled, 404);
        $saved = EcommerceOrder::query()->where('organization_id', $organization->id)->findOrFail($order);
        app(BranchAccess::class)->ensure($request->user(), $organization->id, $saved->branch_id);
        $tracking = $saved->courier_booking['tracking_code'] ?? null;
        $settings = $organization->courier_settings ?? [];
        if (! $tracking || ! isset($settings['api_key'], $settings['secret_key'])) {
            throw ValidationException::withMessages(['courier' => 'A Steadfast tracking code and saved API credentials are required.']);
        }

        return response()->json(['delivery_status' => $courier->deliveryStatus($settings, $tracking)])
            ->header('Cache-Control', 'no-store');
    }

    public function process(Request $request, int $order, InventoryService $inventory, SteadfastCourier $courier): JsonResponse
    {
        $organization = $this->ownerStore($request);
        $data = $request->validate([
            'action' => ['required', Rule::in(['accept', 'cancel', 'reject', 'place', 'deliver', 'receive', 'confirm_courier', 'reset_courier'])],
            'tracking_code' => ['required_if:action,confirm_courier', 'nullable', 'string', 'regex:/\A[A-Za-z0-9_-]{1,100}\z/'],
        ]);
        $settings = $organization->courier_settings ?? [];
        $payload = null;
        $connection = DB::connection(app(TenantContext::class)->connectionName());
        $saved = $connection->transaction(function () use ($order, $organization, $request, $inventory, $data, $settings, $courier, &$payload): EcommerceOrder {
            DB::connection(app(TenantContext::class)->connectionName())->table('organizations')->where('id', $organization->id)->lockForUpdate()->first();
            $saved = EcommerceOrder::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($order);
            if ($saved->status === 'pending' && $saved->created_at->lte(now()->subHours(12))) {
                throw ValidationException::withMessages(['order' => 'This order reservation has expired. Ask the customer to place a new order.']);
            }
            app(BranchAccess::class)->ensure($request->user(), $organization->id, $saved->branch_id);
            $booking = $saved->courier_booking ?? [];
            $needsReview = ($booking['state'] ?? null) === 'review'
                || (($booking['state'] ?? null) === 'booking' && $booking['started_at'] <= now()->subMinute()->timestamp);
            $allowed = match ($saved->status) {
                'expired', 'cancelled' => $saved->processed_by === null ? ['cancel'] : [],
                'pending' => ['accept', 'cancel', 'reject'],
                'accepted' => $needsReview ? ['confirm_courier', 'reset_courier'] : (($booking['state'] ?? null) === 'booking' ? [] : ['place']),
                'placed' => ['deliver'], 'delivered' => ['receive'], default => []
            };
            if (! in_array($data['action'], $allowed, true)) {
                throw ValidationException::withMessages(['order' => 'This order has already been processed.']);
            }
            if ($data['action'] === 'reset_courier') {
                $saved->courier_booking = null;
                $saved->save();

                return $saved;
            }
            if ($data['action'] === 'confirm_courier') {
                $saved->courier_booking = ['state' => 'booked', 'invoice' => $booking['invoice'], 'tracking_code' => $data['tracking_code']];
            }
            if ($data['action'] === 'place' && ($settings['enabled'] ?? false)) {
                $sale = Document::query()->where('organization_id', $organization->id)->where('branch_id', $saved->branch_id)->findOrFail($saved->document_id);
                $amountDue = number_format(max(0, (float) $sale->total - (float) $sale->amount_paid), 2, '.', '');
                $payload = $courier->payload($saved, $amountDue);
                $saved->courier_booking = ['state' => 'booking', 'invoice' => $payload['invoice'], 'started_at' => now()->timestamp, 'attempt' => (string) Str::uuid()];
                $saved->save();

                return $saved;
            }
            if ($data['action'] === 'accept') {
                if (! $organization->setup()['sales']['allow_due_sales']) {
                    throw ValidationException::withMessages(['order' => 'Enable due sales in System Setup to accept cash-on-delivery orders.']);
                }
                $branch = Branch::query()->where('organization_id', $organization->id)->where('active', true)->findOrFail($saved->branch_id);
                foreach ($saved->items as $item) {
                    $product = Product::query()->where('organization_id', $organization->id)->where('active', true)->where('ecommerce_visible', true)->find($item['product_id']);
                    if (! $product || $product->is_gold_item || ($product->stock_source_product_id && ! $organization->shared_stock_sales)) {
                        throw ValidationException::withMessages(['order' => 'An ordered product is no longer available online.']);
                    }
                }
                $customer = $this->onlineCustomer($organization, $saved->customer_name, $saved->phone, $saved->address);
                $sale = $inventory->createDocument([
                    'type' => 'sale', 'contact_id' => $customer->id, 'document_date' => now('Asia/Dhaka')->toDateString(),
                    'payment_type' => 'due', 'payment_method' => 'credit', 'discount' => 0, 'tax' => 0, 'delivery_cost' => $saved->delivery_cost,
                    'notes' => 'Online order '.$saved->number,
                    'items' => array_map(fn (array $item): array => ['product_id' => $item['product_id'], 'quantity' => $item['quantity'], 'unit' => $item['unit'], 'unit_price' => $item['unit_price']], $saved->items),
                ], $request->user()->id, $organization->id, $branch->id);
                $saved->document_id = $sale->id;
            }
            if ($data['action'] === 'receive') {
                $sale = Document::query()->where('organization_id', $organization->id)->lockForUpdate()->findOrFail($saved->document_id);
                $balance = round((float) $sale->total - (float) $sale->amount_paid, 2);
                if ($balance > 0) {
                    $inventory->recordSalePayment($sale, ['amount' => $balance, 'payment_method' => 'cash', 'payment_date' => now('Asia/Dhaka')->toDateString(), 'notes' => 'Cash received for online order '.$saved->number], $request->user()->id, $organization->id);
                }
            }
            $saved->status = match ($data['action']) {
                'accept' => 'accepted', 'reject' => 'rejected', 'place', 'confirm_courier' => 'placed', 'deliver' => 'delivered', 'receive' => 'money_received', default => 'cancelled'
            };
            $saved->processed_by = $request->user()->id;
            $saved->processed_at = now();
            $saved->save();

            return $saved;
        });

        if ($payload !== null) {
            $result = $courier->book($settings, $payload);
            $attempt = $saved->courier_booking['attempt'];
            $saved = $connection->transaction(function () use ($saved, $attempt, $result, $payload, $request): EcommerceOrder {
                $locked = $saved->newQuery()->lockForUpdate()->findOrFail($saved->id);
                if (($locked->courier_booking['attempt'] ?? null) !== $attempt) {
                    return $locked;
                }
                $locked->courier_booking = [...$result, 'invoice' => $payload['invoice']];
                if ($result['state'] === 'booked') {
                    $locked->status = 'placed';
                    $locked->processed_by = $request->user()->id;
                    $locked->processed_at = now();
                }
                $locked->save();

                return $locked;
            });
        }

        return response()->json($saved);
    }
}
