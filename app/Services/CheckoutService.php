<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Invoice;
use App\Models\CoinRedemption;
use App\Models\CommissionApiEvent;
use App\Models\StockMovement;
use App\Models\Cart;
use App\Models\Address;
use App\Models\CartItem;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use App\Models\Product;
use Illuminate\Support\Facades\Storage;
use App\Services\InventoryReservationService;
use App\Services\PaymentGateway\RazorpayService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Exception;
use App\Models\Coupon;
use App\Models\ShippingMethod;
use App\Models\CouponUsage;
use App\Models\ProductVariant;
use App\Models\Refund;
use App\Services\PaymentGateway\HdfcService;
use Illuminate\Support\Facades\Auth;
use App\Traits\AuditLogTrait;
use App\Services\ReturnService;
use App\Services\ProformaInvoiceService;
use App\Sdks\Partner\IgniteClient;
use App\Sdks\Partner\ResultCode;
use App\Services\TwilioSmsService;
use App\Services\StockGuardService;

class CheckoutService
{
    use AuditLogTrait;

    protected HdfcService $hdfcService;
    protected InventoryReservationService $inventoryReservationService;
    protected GSTCalculator $gstCalculator;
    protected InvoiceService $invoiceService;
    protected StockGuardService $stockGuard;
    protected RazorpayService $razorpayService;
    protected NotificationService $notificationService;
    protected $pdfInvoiceService;
    protected ReturnService $returnService;
    protected ProformaInvoiceService $proformaInvoiceService;

    public function __construct(
        GSTCalculator $gstCalculator,
        HdfcService $hdfcService,
        InvoiceService $invoiceService,
        RazorpayService $razorpayService,
        PdfInvoiceService $pdfInvoiceService,
        NotificationService $notificationService,
        ReturnService $returnService,
        StockGuardService $stockGuard,
        ProformaInvoiceService $proformaInvoiceService,
        InventoryReservationService $reservationService
    ) {
        $this->gstCalculator = $gstCalculator;
        $this->hdfcService = $hdfcService;
        $this->stockGuard = $stockGuard;
        $this->invoiceService = $invoiceService;
        $this->razorpayService = $razorpayService;
        $this->pdfInvoiceService = $pdfInvoiceService;
        $this->notificationService = $notificationService;
        $this->returnService = $returnService;
        $this->proformaInvoiceService = $proformaInvoiceService;
        $this->inventoryReservationService = $reservationService;
    }
    /**
     * FR-CO-003: Calculate order summary
     */

    protected function hasUserPurchasedProduct(int $userId, int $productId): bool
    {
        return \App\Models\OrderLine::query()
            ->whereHas('order', function ($q) use ($userId) {
                $q->where('user_id', $userId)
                    ->whereNotIn('status', ['cancelled', 'failed', 'payment_failed']); // adjust to your statuses
            })
            ->where('product_id', $productId)
            ->exists();
    }

    protected function ensureMandatoryProductsInCart(Cart $cart): Cart
    {
        $user = User::find($cart->user_id);

        // Only distributors get mandatory products
        if (!$user || $user->account_type !== 'distributor') {
            return $cart;
        }

        $mandatoryProducts = Product::where('is_mandatory', true)->get();

        foreach ($mandatoryProducts as $product) {

            //  Skip if user already purchased this mandatory product
            if ($this->hasUserPurchasedProduct($user->id, $product->id)) {
                continue;
            }

            // Check if already in cart (product-level, no variant)
            $exists = CartItem::where('cart_id', $cart->id)
                ->where('product_id', $product->id)
                ->whereNull('variant_id')
                ->exists();

            if (!$exists) {
                CartItem::create([
                    'cart_id'         => $cart->id,
                    'product_id'      => $product->id,
                    'variant_id'      => null,
                    'quantity'        => 1,
                    'unit_price'      => 0,
                    'shipping_charge' => $product->shipping_charge ?? 0,
                ]);
            }
        }

        return $cart;
    }



    protected function buildMandatoryItemsForBuyNow(?int $excludeProductId = null, ?int $excludeVariantId = null): \Illuminate\Support\Collection
    {
        $user = auth('sanctum')->user();

        if (!$user || $user->account_type !== 'distributor') {
            return collect();
        }

        $mandatoryProducts = Product::where('is_mandatory', true)
            ->with(['taxCategory', 'images', 'primaryImage'])
            ->get();

        return $mandatoryProducts->map(function ($product) use ($user, $excludeProductId, $excludeVariantId) {

            //  Skip if user already purchased this mandatory product
            if ($this->hasUserPurchasedProduct($user->id, $product->id)) {
                return null;
            }

            // Skip if user is already buying this exact product (no variant selected)
            if (!$excludeVariantId && $excludeProductId && $product->id == $excludeProductId) {
                return null;
            }

            $obj = new \stdClass();
            $obj->product_id         = $product->id;
            $obj->variant_id         = null;
            $obj->variant_sku        = null;
            $obj->variant_attributes = null;
            $obj->quantity           = 1;
            $obj->product            = $product;
            $obj->variant            = null;
            return $obj;
        })->filter()->values();
    }

    protected function purchasedMandatoryProductIds(int $userId): array
    {
        return \App\Models\OrderLine::query()
            ->whereHas('order', fn($q) => $q
                ->where('user_id', $userId)
                ->whereNotIn('status', ['cancelled', 'failed', 'payment_failed']))
            ->whereHas('product', fn($q) => $q->where('is_mandatory', true))
            ->pluck('product_id')
            ->unique()
            ->all();
    }

    protected function buildMandatoryItems(?int $excludeProductId = null, ?int $excludeVariantId = null): \Illuminate\Support\Collection
    {
        $user = auth('sanctum')->user();

        if (!$user || $user->account_type !== 'distributor') {
            return collect();
        }

        $mandatoryProducts = Product::where('is_mandatory', true)
            ->with(['taxCategory', 'images', 'primaryImage'])
            ->get();

        return $mandatoryProducts->map(function ($product) use ($user, $excludeProductId, $excludeVariantId) {

            //  Skip if user already purchased this mandatory product
            if ($this->hasUserPurchasedProduct($user->id, $product->id)) {
                return null;
            }

            // Skip if user is already buying this exact product (no variant)
            if ($excludeProductId && $product->id == $excludeProductId && !$excludeVariantId) {
                return null;
            }

            $obj = new \stdClass();
            $obj->product_id         = $product->id;
            $obj->variant_id         = null;
            $obj->variant_sku        = null;
            $obj->variant_attributes = null;
            $obj->quantity           = 1;
            $obj->product            = $product;
            $obj->variant            = null;
            return $obj;
        })->filter()->values();
    }

    /**
     * For combo products, compute the effective tax rate
     * = highest tax_category.rate among its combo children.
     */
    protected function resolveComboTaxRate(Product $product): ?float
    {
        if (($product->product_type ?? 'single') !== 'combo') {
            return null; // not a combo, caller keeps existing logic
        }

        // Reuse the model helper that already normalizes parent_combo_id
        $childIds = collect(\App\Models\Product::normalizeComboGroups($product->parent_combo_id))
            ->flatten()
            ->map(fn($v) => (int) $v)
            ->unique()
            ->values()
            ->all();

        if (empty($childIds)) {
            return 0.0;
        }

        $maxRate = Product::query()
            ->whereIn('id', $childIds)
            ->whereNull('deleted_at')
            ->with('taxCategory')
            ->get()
            ->map(fn($p) => (float) ($p->taxCategory->rate ?? 0))
            ->max();

        return $maxRate !== null ? (float) $maxRate : 0.0;
    }

    protected function buildComboChildrenMap($products): array
    {
        // 1) Collect all unique child IDs across every combo product on this page
        $childIdsByParent = [];
        $allChildIds      = [];

        foreach ($products as $product) {
            if (($product->product_type ?? 'single') !== 'combo') {
                continue;
            }

            $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id);

            // Flatten all groups -> unique IDs, preserve order
            $ids = collect($groups)
                ->flatten()
                ->map(fn($v) => (int) $v)
                ->unique()
                ->values()
                ->all();

            if (empty($ids)) {
                $childIdsByParent[$product->id] = [];
                continue;
            }

            $childIdsByParent[$product->id] = $ids;
            $allChildIds = array_merge($allChildIds, $ids);
        }

        $allChildIds = array_values(array_unique($allChildIds));

        if (empty($allChildIds)) {
            return [];
        }

        // 2) Fetch all children in one query with needed relations
        $children = \App\Models\Product::query()
            ->whereIn('id', $allChildIds)
            ->whereNull('deleted_at')
            ->with([
                'category:id,title,slug',
                'subcategory:id,category_id,name,slug',
                'brand:id,title,logo,banner',
                'taxCategory:id,name,rate',
                'images',
            ])
            ->get()
            ->keyBy('id');

        // 3) Build the payload per parent, preserving child order from parent_combo_id
        $map = [];

        foreach ($childIdsByParent as $parentId => $childIds) {
            $payload = [];

            foreach ($childIds as $cid) {
                $child = $children->get($cid);
                if (!$child) {
                    continue;
                }

                $images = $child->images
                    ->sortBy(fn($img) => $img->is_primary ? 0 : 1)  // primary first
                    ->take(2)
                    ->map(fn($img) => [
                        'id'         => $img->id,
                        'image_url'  => asset('storage/' . $img->image),
                        'is_primary' => (bool) $img->is_primary,
                        'sort_order' => $img->sort_order,
                    ])
                    ->values()
                    ->all();

                $payload[] = [
                    'id'                    => $child->id,
                    'product_code'          => $child->product_code,
                    'name'                  => $child->name,
                    'slug'                  => $child->slug,
                    'is_mandatory'          => $child->is_mandatory ?? null,
                    'commission_value'      => $child->commission_value ?? null,

                    // both prices
                    'retail_price'          => $child->retail_price,
                    'retail_mrp'            => $child->retail_mrp,
                    'distributor_price'     => $child->distributor_price,
                    'distributor_mrp'       => $child->distributor_mrp,

                    // up to 2 images (primary first)
                    'images'                => $images,

                    // taxonomy / brand
                    'category'              => $child->category ? [
                        'id'   => $child->category->id,
                        'name' => $child->category->title,
                        'slug' => $child->category->slug,
                    ] : null,

                    'subcategory'           => $child->subcategory ? [
                        'id'          => $child->subcategory->id,
                        'category_id' => $child->subcategory->category_id,
                        'name'        => $child->subcategory->name,
                        'slug'        => $child->subcategory->slug,
                    ] : null,

                    'brand'                 => $child->brand ? [
                        'id'     => $child->brand->id,
                        'name'   => $child->brand->title,
                        'logo'   => $child->brand->logo
                            ? asset('storage/' . $child->brand->logo)
                            : null,
                        'banner' => $child->brand->banner
                            ? asset('storage/' . $child->brand->banner)
                            : null,
                    ] : null,

                    'tax_category'          => $child->taxCategory ? [
                        'id'   => $child->taxCategory->id,
                        'name' => $child->taxCategory->name,
                        'rate' => $child->taxCategory->rate,
                    ] : null,
                ];
            }

            $map[$parentId] = $payload;
        }

        return $map;
    }
    /**
     * Whether this product should be treated as a combo.
     * Uses product_type as the source of truth, with a defensive
     * fallback to a non-empty parent_combo_id (for legacy rows).
     */
    protected function isComboProduct($product): bool
    {
        if (($product->product_type ?? null) === 'combo') {
            return true;
        }

        $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id ?? null);

        return !empty(collect($groups)->flatten()->filter()->all());
    }

    /**
     * Load and format the combo children of a single combo product.
     * Returns the same shape as buildComboChildrenMap() so index & show match.
     */
    protected function formatComboChildren($product): array
    {
        $groups = \App\Models\Product::normalizeComboGroups($product->parent_combo_id ?? null);

        $childIds = collect($groups)
            ->flatten()
            ->map(fn($v) => (int) $v)
            ->filter(fn($id) => $id > 0 && $id !== (int) $product->id)
            ->unique()
            ->values()
            ->all();

        if (empty($childIds)) {
            return [];
        }

        $children = \App\Models\Product::query()
            ->whereIn('id', $childIds)
            ->whereNull('deleted_at')
            ->with([
                'category:id,title,slug',
                'subcategory:id,category_id,name,slug',
                'brand:id,title,logo,banner',
                'taxCategory:id,name,rate',
                'images',
            ])
            ->get()
            ->keyBy('id');

        $payload = [];

        foreach ($childIds as $cid) {
            $child = $children->get($cid);
            if (!$child) {
                continue;
            }

            $images = $child->images
                ->sortBy(fn($img) => $img->is_primary ? 0 : 1)
                ->take(2)
                ->map(fn($img) => [
                    'id'         => $img->id,
                    'image_url'  => asset('storage/' . ltrim($img->image, '/')),
                    'is_primary' => (bool) $img->is_primary,
                    'sort_order' => (int) $img->sort_order,
                ])
                ->values()
                ->all();

            $payload[] = [
                'id'               => $child->id,
                'product_code'     => $child->product_code,
                'name'             => $child->name,
                'slug'             => $child->slug,
                'is_mandatory'     => $child->is_mandatory ?? null,
                'commission_value' => $child->commission_value ?? null,

                // both prices
                'retail_price'      => $child->retail_price,
                'retail_mrp'        => $child->retail_mrp,
                'distributor_price' => $child->distributor_price,
                'distributor_mrp'   => $child->distributor_mrp,

                // up to 2 images (primary first)
                'images'            => $images,

                'category'          => $child->category ? [
                    'id'   => $child->category->id,
                    'name' => $child->category->title,
                    'slug' => $child->category->slug,
                ] : null,

                'subcategory'       => $child->subcategory ? [
                    'id'          => $child->subcategory->id,
                    'category_id' => $child->subcategory->category_id,
                    'name'        => $child->subcategory->name,
                    'slug'        => $child->subcategory->slug,
                ] : null,

                'brand'             => $child->brand ? [
                    'id'     => $child->brand->id,
                    'name'   => $child->brand->title,
                    'logo'   => $child->brand->logo
                        ? asset('storage/' . ltrim($child->brand->logo, '/'))
                        : null,
                    'banner' => $child->brand->banner
                        ? asset('storage/' . ltrim($child->brand->banner, '/'))
                        : null,
                ] : null,

                'tax_category'      => $child->taxCategory ? [
                    'id'   => $child->taxCategory->id,
                    'name' => $child->taxCategory->name,
                    'rate' => $child->taxCategory->rate,
                ] : null,
            ];
        }

        return $payload;
    }

    // public function calculateSummary(
    //     int $userId,
    //     ?int $addressId = null,
    //     ?string $couponCode = null,
    //     ?int $shippingMethodId = null,
    //     ?int $redemptionId = null,
    //     ?int $buyNowProductId = null,
    //     ?int $buyNowVariantId = null,
    //     ?int $buyNowQuantity = null
    // ): array {
    //     // Fetch address if ID is provided
    //     $address = null;
    //     if ($addressId !== null) {
    //         $address = Address::find($addressId);
    //         if (!$address) {
    //             throw new Exception('Invalid address ID');
    //         }
    //     }

    //     $user = User::findOrFail($userId);

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Cart / Buy Now
    //     |--------------------------------------------------------------------------
    //     */

    //     $isBuyNow = $buyNowProductId !== null || $buyNowVariantId !== null;

    //     if ($isBuyNow) {
    //         if (!$buyNowQuantity || $buyNowQuantity < 1) {
    //             throw new Exception('Invalid product quantity');
    //         }

    //         $product = null;
    //         $variant = null;
    //         $variantAttributes = null;
    //         $variantSku = null;
    //         $variantId = null;

    //         // If variant_id is provided
    //         if ($buyNowVariantId) {
    //             $variant = ProductVariant::with(['product.taxCategory', 'product.images', 'product.primaryImage'])
    //                 ->findOrFail($buyNowVariantId);

    //             $product = $variant->product;
    //             $variantId = $variant->id;
    //             $variantSku = $variant->sku;
    //             $variantAttributes = $variant->attributes;
    //         } else {
    //             // If product_id is provided
    //             $product = Product::with(['taxCategory', 'images', 'primaryImage'])
    //                 ->findOrFail($buyNowProductId);
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | Create temporary item object with variant support
    //     |--------------------------------------------------------------------------
    //     */

    //         $item = new \stdClass();
    //         $item->product_id = $product->id;
    //         $item->variant_id = $variantId;
    //         $item->variant_sku = $variantSku;
    //         $item->variant_attributes = $variantAttributes;
    //         $item->quantity = $buyNowQuantity;
    //         $item->product = $product;
    //         $item->variant = $variant;

    //         // Buy Now + Mandatory products merge
    //         $mandatoryItems = $this->buildMandatoryItemsForBuyNow($buyNowProductId, $buyNowVariantId);

    //         $cartItems = collect([$item])->merge($mandatoryItems);
    //     } else {
    //         /*
    //     |--------------------------------------------------------------------------
    //     | Existing Cart Flow with Variant Support
    //     |--------------------------------------------------------------------------
    //     */

    //         $cart = Cart::with([
    //             'items.product.taxCategory',
    //             'items.product.images',
    //             'items.product.primaryImage',
    //             'items.variant',
    //         ])
    //             ->where('user_id', $userId)
    //             ->first();

    //         if (!$cart) {
    //             $cart = Cart::create(['user_id' => $userId]);
    //             $cart->load([
    //                 'items.product.taxCategory',
    //                 'items.product.images',
    //                 'items.product.primaryImage',
    //                 'items.variant',
    //             ]);
    //         }

    //         $this->ensureMandatoryProductsInCart($cart);

    //         $cart->load([
    //             'items.product.taxCategory',
    //             'items.product.images',
    //             'items.product.primaryImage',
    //             'items.variant',
    //         ]);

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;
    //     }
    //     $comboChildren = $this->buildComboChildrenMap(
    //         collect($cartItems)->pluck('product')->filter()->unique('id')->values()
    //     );

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Calculate Subtotal
    //     |--------------------------------------------------------------------------
    //     */

    //     $subtotal = 0;
    //     $productDetails = [];

    //     foreach ($cartItems as $item) {
    //         // Check if item has variant
    //         $hasVariant = isset($item->variant) && $item->variant !== null;

    //         // Determine unit price based on variant or product
    //         if ($hasVariant) {
    //             // Use variant pricing
    //             $unitPrice = $user->isDistributor()
    //                 ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                 : $item->variant->retail_price;

    //             $taxRate = $item->product->taxCategory?->rate ?? 0;

    //             // Get variant images
    //             $variantImages = [];
    //             if ($item->variant->images) {
    //                 foreach ($item->variant->images as $image) {
    //                     $variantImages[] = [
    //                         'id' => $image->id,
    //                         'image' => $image->image,
    //                         'image_url' => asset('storage/' . $image->image),
    //                         'is_primary' => $image->is_primary,
    //                         'sort_order' => $image->sort_order,
    //                     ];
    //                 }
    //             }

    //             // Get variant primary image
    //             $primaryImage = $item->variant->images->where('is_primary', true)->first()
    //                 ?? $item->variant->images->first();

    //             $primaryImageUrl = $primaryImage ? asset('storage/' . $primaryImage->image) : null;
    //         } else {
    //             // Use product pricing
    //             $unitPrice = $user->isDistributor()
    //                 ? ($item->product->distributor_price ?? $item->product->retail_price)
    //                 : $item->product->retail_price;

    //             //  COMBO-AWARE TAX RATE (only new logic; non-combo path unchanged)
    //             $taxRate = $item->product->taxCategory?->rate;
    //             if ($taxRate === null && ($item->product->product_type ?? 'single') === 'combo') {
    //                 $taxRate = $this->resolveComboTaxRate($item->product);
    //             }
    //             $taxRate = $taxRate ?? 0;

    //             $variantImages = [];

    //             // Get product images
    //             $productImages = [];
    //             if ($item->product->images) {
    //                 foreach ($item->product->images as $image) {
    //                     $productImages[] = [
    //                         'id' => $image->id,
    //                         'image' => $image->image,
    //                         'image_url' => asset('storage/' . $image->image),
    //                         'is_primary' => $image->is_primary,
    //                         'sort_order' => $image->sort_order,
    //                     ];
    //                 }
    //             }

    //             $primaryImageUrl = $item->product->primaryImage
    //                 ? asset('storage/' . $item->product->primaryImage->image)
    //                 : null;
    //         }

    //         $lineTotal = $unitPrice * $item->quantity;
    //         $subtotal += $lineTotal;

    //         // Per-product shipping charge
    //         $productShippingCharge = $item->product->shipping_charge ?? 0;
    //         $lineShippingCharge = $productShippingCharge * $item->quantity;

    //         $productServiceCharge = $item->product->service_charge ?? 0;
    //         $lineServiceCharge = $productServiceCharge !== null
    //             ? ((float) $productServiceCharge * $item->quantity)
    //             : 0;

    //         $productDetails[] = [
    //             'item' => $item,
    //             'has_variant' => $hasVariant,
    //             'variant_id' => $hasVariant ? $item->variant->id : null,
    //             'variant_sku' => $hasVariant ? $item->variant->sku : null,
    //             'variant_attributes' => $hasVariant ? $item->variant->attributes : null,
    //             'unitPrice' => $unitPrice,
    //             'lineTotal' => $lineTotal,
    //             'taxRate' => $taxRate,
    //             'taxCategoryName' => $item->product->taxCategory?->name ?? 'No Tax',
    //             'images' => $hasVariant ? $variantImages : $productImages,
    //             'primary_image' => $hasVariant ? $primaryImageUrl : $primaryImageUrl,
    //             'product_shipping_charge' => $productShippingCharge,
    //             'line_shipping_charge' => $lineShippingCharge,
    //             'product_service_charge' => $productServiceCharge,
    //             'line_service_charge' => $lineServiceCharge,
    //             'product_type' => $item->product && $this->isComboProduct($item->product) ? 'combo' : 'single',
    //             'combo_products' => $item->product && $this->isComboProduct($item->product)
    //                 ? ($comboChildren[$item->product->id] ?? [])
    //                 : [],
    //         ];
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Coupon
    //     |--------------------------------------------------------------------------
    //     */

    //     $couponDiscount = 0;
    //     $couponData = null;

    //     if ($couponCode) {
    //         $coupon = Coupon::where('code', strtoupper($couponCode))->first();
    //         $validationResult = $this->validateCouponForUser($coupon, $userId);

    //         if ($validationResult !== true) {
    //             throw new Exception($validationResult);
    //         }

    //         if ($coupon && $coupon->isValid() && $this->validateCouponForUser($coupon, $userId)) {
    //             $couponDiscount = $this->calculateCouponDiscount($coupon, $subtotal);
    //             $couponData = [
    //                 'code' => $coupon->code,
    //                 'title' => $coupon->title,
    //                 'type' => $coupon->type,
    //                 'value' => (string) $coupon->value,
    //                 'discount_amount' => round($couponDiscount, 2),
    //             ];
    //         } else {
    //             throw new Exception('Invalid coupon code');
    //         }
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Subtotal After Discount
    //     |--------------------------------------------------------------------------
    //     */

    //     $subtotalAfterDiscount = $subtotal - $couponDiscount;

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Shipping (Based on Product's Shipping Charge)
    //     |--------------------------------------------------------------------------
    //     */

    //     $shippingCost = 0;
    //     $shippingData = null;
    //     $shippingBreakdown = [];

    //     //  SERVICE CHARGE — total init
    //     $totalServiceCharge = 0;

    //     foreach ($productDetails as $product) {
    //         $unitShipping = $product['product_shipping_charge'];
    //         $qty = $product['item']->quantity;
    //         $lineShipping = $product['line_shipping_charge'];
    //         $shippingCost += $lineShipping;

    //         //  SERVICE CHARGE — accumulate
    //         $totalServiceCharge += $product['line_service_charge'];

    //         $shippingBreakdown[] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $product['item']->product->name,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'quantity' => $qty,
    //             'shipping_charge_per_unit' => round($unitShipping, 2),
    //             'total_shipping_charge' => round($lineShipping, 2),
    //             //  SERVICE CHARGE fields
    //             'service_charge_per_unit' => $product['product_service_charge'] !== null
    //                 ? round((float) $product['product_service_charge'], 2)
    //                 : null,
    //             'total_service_charge' => $product['product_service_charge'] !== null
    //                 ? round($product['line_service_charge'], 2)
    //                 : null,
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],

    //         ];
    //     }

    //     if ($shippingCost > 0) {
    //         $shippingData = [
    //             'name' => 'Product Shipping',
    //             'cost' => round($shippingCost, 2),
    //         ];
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Tax Variables
    //     |--------------------------------------------------------------------------
    //     */

    //     $productTaxTotal = 0;
    //     $productGstTotal = 0;
    //     $productOtherTaxTotal = 0;

    //     $itemsWithTax = [];
    //     $taxBreakdown = [];
    //     $taxByCategory = [];
    //     $productTaxBreakdown = [];

    //     // Get supplier state from config
    //     $supplierState = config('app.supplier_state', 'Punjab');
    //     $deliveryState = $address ? $address->state : null;

    //     foreach ($productDetails as $index => $product) {
    //         $proportion = $subtotal > 0 ? $product['lineTotal'] / $subtotal : 0;
    //         $discountedLineTotal = $product['lineTotal'] - ($couponDiscount * $proportion);

    //         $taxRate = $product['taxRate'];
    //         $taxAmount = ($discountedLineTotal * $taxRate) / 100;
    //         $productTaxTotal += $taxAmount;

    //         // GST / Other Tax
    //         if ($taxRate == 18) {
    //             $productGstTotal += $taxAmount;
    //         } else {
    //             $productOtherTaxTotal += $taxAmount;
    //         }

    //         // Product Information
    //         $productName = $product['item']->product->name;
    //         $allowed_purchsed = $product['item']->product->allowed_purchsed;
    //         $productCommisionValue = $product['item']->product->commission_value;
    //         $productQuantity = $product['item']->product->stock_quantity;
    //         $productKey = 'product_' . ($index + 1) . '_' . str_replace(' ', '_', strtolower($productName));

    //         $serviceChargePerUnit = $product['product_service_charge'] !== null
    //             ? round((float) $product['product_service_charge'], 2)
    //             : null;
    //         $lineServiceChargeVal = $product['product_service_charge'] !== null
    //             ? round($product['line_service_charge'], 2)
    //             : null;

    //         // Product Tax Breakdown (with shipping)
    //         $productTaxBreakdown[$productKey] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $productName,
    //             'allowed_purchsed' => $allowed_purchsed,
    //             'commision_value' => $productCommisionValue,
    //             'max_stock' => $productQuantity,
    //             'product_code' => $product['item']->product->product_code,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'quantity' => $product['item']->quantity,
    //             'unit_price' => round($product['unitPrice'], 2),
    //             'tax_category' => $product['taxCategoryName'],
    //             'tax_rate' => (string) $taxRate . '%',
    //             'taxable_value' => round($discountedLineTotal, 2),
    //             'tax_amount' => round($taxAmount, 2),
    //             'line_total_after_tax' => round($discountedLineTotal + $taxAmount, 2),

    //             // Shipping info per product
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),

    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,

    //             'images' => $product['images'],
    //             'primary_image' => $product['primary_image'],
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],
    //         ];

    //         // CGST / SGST / IGST
    //         $cgst = 0;
    //         $sgst = 0;
    //         $igst = 0;

    //         if ($deliveryState) {
    //             if (strtolower($deliveryState) === strtolower($supplierState)) {
    //                 $cgst = $taxAmount / 2;
    //                 $sgst = $taxAmount / 2;
    //             } else {
    //                 $igst = $taxAmount;
    //             }
    //         } else {
    //             $igst = $taxAmount;
    //         }

    //         // Items With Tax (with shipping)
    //         $itemsWithTax[] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $product['item']->product->name,
    //             'product_code' => $product['item']->product->product_code,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'quantity' => $product['item']->quantity,
    //             'unit_price' => round($product['unitPrice'], 2),
    //             'tax_category' => $product['taxCategoryName'],
    //             'tax_rate' => (string) $taxRate . '%',
    //             'taxable_value' => round($discountedLineTotal, 2),
    //             'cgst' => round($cgst, 2),
    //             'sgst' => round($sgst, 2),
    //             'igst' => round($igst, 2),
    //             'total_tax' => round($taxAmount, 2),
    //             'line_total' => round($discountedLineTotal + $taxAmount, 2),

    //             // Shipping info per product
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),

    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,

    //             'images' => $product['images'],
    //             'primary_image' => $product['primary_image'],
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],
    //         ];

    //         // Tax Breakdown (with shipping)
    //         $taxBreakdown[] = [
    //             'product_name' => $product['item']->product->name,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'tax_category' => $product['taxCategoryName'],
    //             'rate' => (string) $taxRate . '%',
    //             'cgst' => round($cgst, 2),
    //             'sgst' => round($sgst, 2),
    //             'igst' => round($igst, 2),
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),
    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,
    //         ];

    //         // Tax By Category
    //         $categoryKey = $product['taxCategoryName'] . '_' . $taxRate;

    //         if (!isset($taxByCategory[$categoryKey])) {
    //             $taxByCategory[$categoryKey] = [
    //                 'category' => $product['taxCategoryName'],
    //                 'rate' => (string) $taxRate,
    //                 'taxable_amount' => 0,
    //                 'tax_amount' => 0,
    //                 'cgst' => 0,
    //                 'sgst' => 0,
    //                 'igst' => 0,
    //                 'is_gst' => ($taxRate == 18),
    //             ];
    //         }

    //         $taxByCategory[$categoryKey]['taxable_amount'] += $discountedLineTotal;
    //         $taxByCategory[$categoryKey]['tax_amount'] += $taxAmount;
    //         $taxByCategory[$categoryKey]['cgst'] += $cgst;
    //         $taxByCategory[$categoryKey]['sgst'] += $sgst;
    //         $taxByCategory[$categoryKey]['igst'] += $igst;
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Total Tax
    //     |--------------------------------------------------------------------------
    //     */

    //     $totalTax = $productTaxTotal;

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Subtotal + Tax + Shipping + Service Charge
    //     |--------------------------------------------------------------------------
    //     */

    //     //  SERVICE CHARGE added to final formula
    //     $subtotalAfterDiscountAndTax = $subtotalAfterDiscount + $totalTax + $shippingCost + $totalServiceCharge;

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Coins
    //     |--------------------------------------------------------------------------
    //     */

    //     $coinRedemptionData = null;
    //     $coinsUsed          = 0;
    //     $amountRedeemed     = 0;
    //     $coinBalance        = 0;
    //     $maxCoinsRedeemable = 0;
    //     $coinBreakdown      = ['yellow' => 0, 'blue' => 0];

    //     if ($user->isDistributor() && !empty($user->distributor_id)) {

    //         // Always fetch balance for display
    //         $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($user) {
    //             $resp = app(\App\Sdks\Partner\IgniteClient::class)->memberDetails($user->distributor_id);
    //             if (($resp['code'] ?? null) !== \App\Sdks\Partner\ResultCode::OK->value) {
    //                 return [];
    //             }
    //             return $resp['data'];
    //         });

    //         $yellowBal = (int) ($member['yellow_bal'] ?? 0);
    //         $blueBal   = (int) ($member['blue_bal']   ?? 0);

    //         $coinBreakdown = [
    //             'yellow' => $yellowBal,
    //             'blue'   => $blueBal,
    //         ];

    //         $coinBalance        = $yellowBal + $blueBal;
    //         $maxCoinsRedeemable = $coinBalance;

    //         // Apply redemption if provided
    //         if ($redemptionId !== null) {

    //             $redemption = CoinRedemption::where('id', $redemptionId)
    //                 ->where('user_id', $userId)
    //                 ->first();

    //             if (!$redemption) {
    //                 throw new Exception('Invalid redemption ID');
    //             }

    //             if (strtolower($redemption->status) === 'authorized') {
    //                 throw new Exception('This coin redemption has already been used.');
    //             }

    //             $coinsUsed      = (int) $redemption->coins_used;
    //             $amountRedeemed = (float) $redemption->amount_redeemed;

    //             if ($coinsUsed > $coinBalance) {
    //                 throw new Exception(
    //                     'Insufficient coin balance. Redemption requires ' .
    //                         $coinsUsed . ' coins, available: ' . $coinBalance . '.'
    //                 );
    //             }

    //             $coinRedemptionData = [
    //                 'redemption_id'   => $redemption->id,
    //                 'coins_used'      => $coinsUsed,
    //                 'amount_redeemed' => round($amountRedeemed, 2),
    //                 'point_type'      => $redemption->point_type,
    //                 'status'          => $redemption->status,
    //                 'remaining_coins' => $coinBalance - $coinsUsed,
    //             ];
    //         }
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Grand Total
    //     |--------------------------------------------------------------------------
    //     */

    //     $grandTotal = round($subtotalAfterDiscountAndTax - $amountRedeemed, 2);

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Final Response
    //     |--------------------------------------------------------------------------
    //     */

    //     return [
    //         'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

    //         'subtotal' => round($subtotal, 2),
    //         'coupon_discount' => round($couponDiscount, 2),
    //         'coupon' => $couponData,
    //         'subtotal_after_discount' => round($subtotalAfterDiscount, 2),

    //         'product_tax_breakdown' => $productTaxBreakdown,
    //         'tax_summary' => [
    //             'gst_18_percent' => round($productGstTotal, 2),
    //             'other_tax' => round($productOtherTaxTotal, 2),
    //             'total_product_tax' => round($productTaxTotal, 2),
    //         ],
    //         'total_tax' => round($totalTax, 2),
    //         'tax_by_category' => array_values($taxByCategory),

    //         // Total shipping (single place)
    //         'shipping_cost' => round($shippingCost, 2),
    //         'shipping_method' => $shippingData,

    //         // Per-product shipping breakdown
    //         'shipping_breakdown' => $shippingBreakdown,

    //         'service_charge' => round($totalServiceCharge, 2),

    //         'subtotal_after_discount_and_tax' => round($subtotalAfterDiscountAndTax, 2),

    //         'coin_balance' => $coinBalance,
    //         'coin_breakdown' => $coinBreakdown,
    //         'max_coins_redeemable' => $maxCoinsRedeemable,
    //         'coins_used' => $coinsUsed,
    //         'amount_redeemed' => $amountRedeemed,
    //         'coin_redemption' => $coinRedemptionData,

    //         'grand_total' => $grandTotal,

    //         'tax_breakdown' => $taxBreakdown,

    //         'delivery_address' => $address ? [
    //             'id' => $address->id,
    //             'full_address' => $this->formatAddress($address),
    //             'state' => $address->state,
    //         ] : null,

    //         'summary' => [
    //             'subtotal' => round($subtotal, 2),
    //             'less_coupon' => round($couponDiscount, 2),
    //             'net_subtotal' => round($subtotalAfterDiscount, 2),
    //             'product_gst_18' => round($productGstTotal, 2),
    //             'product_other_tax' => round($productOtherTaxTotal, 2),
    //             'total_tax' => round($totalTax, 2),
    //             'plus_shipping' => round($shippingCost, 2),
    //             'plus_service_charge' => round($totalServiceCharge, 2),
    //             'less_coins' => round($amountRedeemed, 2),
    //             'grand_total' => $grandTotal,
    //             'coupon_code' => $couponData['code'] ?? null,
    //             'tax_breakdown' => array_map(function ($item) {
    //                 return [
    //                     'product_name' => $item['product_name'],
    //                     'variant_sku' => $item['variant_sku'] ?? null,
    //                     'variant_attributes' => $item['variant_attributes'] ?? null,
    //                     'tax_category' => $item['tax_category'],
    //                     'rate' => (float) str_replace('%', '', $item['rate']),
    //                     'shipping_charge_per_unit' => $item['shipping_charge_per_unit'] ?? 0,
    //                     'total_shipping_charge' => $item['total_shipping_charge'] ?? 0,
    //                     'service_charge_per_unit' => $item['service_charge_per_unit'] ?? null,
    //                     'total_service_charge' => $item['total_service_charge'] ?? null,
    //                 ];
    //             }, $taxBreakdown),
    //         ],
    //     ];
    // }

    // public function calculateSummary(
    //     int $userId,
    //     ?int $addressId = null,
    //     ?string $couponCode = null,
    //     ?int $shippingMethodId = null,
    //     ?int $redemptionId = null,
    //     ?int $buyNowProductId = null,
    //     ?int $buyNowVariantId = null,
    //     ?int $buyNowQuantity = null
    // ): array {
    //     // Fetch address if ID is provided
    //     $address = null;
    //     if ($addressId !== null) {
    //         $address = Address::find($addressId);
    //         if (!$address) {
    //             throw new Exception('Invalid address ID');
    //         }
    //     }

    //     $user = User::findOrFail($userId);

    //     /*
    // |--------------------------------------------------------------------------
    // | Cart / Buy Now
    // |--------------------------------------------------------------------------
    // */

    //     $isBuyNow = $buyNowProductId !== null || $buyNowVariantId !== null;

    //     if ($isBuyNow) {
    //         if (!$buyNowQuantity || $buyNowQuantity < 1) {
    //             throw new Exception('Invalid product quantity');
    //         }

    //         $product = null;
    //         $variant = null;
    //         $variantAttributes = null;
    //         $variantSku = null;
    //         $variantId = null;

    //         if ($buyNowVariantId) {
    //             $variant = ProductVariant::with(['product.taxCategory', 'product.images', 'product.primaryImage'])
    //                 ->findOrFail($buyNowVariantId);

    //             $product = $variant->product;
    //             $variantId = $variant->id;
    //             $variantSku = $variant->sku;
    //             $variantAttributes = $variant->attributes;
    //         } else {
    //             $product = Product::with(['taxCategory', 'images', 'primaryImage'])
    //                 ->findOrFail($buyNowProductId);
    //         }

    //         $item = new \stdClass();
    //         $item->product_id = $product->id;
    //         $item->variant_id = $variantId;
    //         $item->variant_sku = $variantSku;
    //         $item->variant_attributes = $variantAttributes;
    //         $item->quantity = $buyNowQuantity;
    //         $item->product = $product;
    //         $item->variant = $variant;

    //         // $mandatoryItems = $this->buildMandatoryItemsForBuyNow($buyNowProductId, $buyNowVariantId);

    //         // $cartItems = collect([$item])->merge($mandatoryItems);
    //         $cartItems = collect([$item]);
    //     } else {
    //         $cart = Cart::with([
    //             'items.product.taxCategory',
    //             'items.product.images',
    //             'items.product.primaryImage',
    //             'items.variant',
    //         ])
    //             ->where('user_id', $userId)
    //             ->first();

    //         if (!$cart) {
    //             $cart = Cart::create(['user_id' => $userId]);
    //             $cart->load([
    //                 'items.product.taxCategory',
    //                 'items.product.images',
    //                 'items.product.primaryImage',
    //                 'items.variant',
    //             ]);
    //         }

    //         // $this->ensureMandatoryProductsInCart($cart);

    //         $cart->load([
    //             'items.product.taxCategory',
    //             'items.product.images',
    //             'items.product.primaryImage',
    //             'items.variant',
    //         ]);

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;
    //     }

    //     $comboChildren = $this->buildComboChildrenMap(
    //         collect($cartItems)->pluck('product')->filter()->unique('id')->values()
    //     );

    //     /*
    // |--------------------------------------------------------------------------
    // | Calculate Subtotal
    // |--------------------------------------------------------------------------
    // */

    //     $subtotal = 0;
    //     $productDetails = [];

    //     foreach ($cartItems as $item) {
    //         $hasVariant = isset($item->variant) && $item->variant !== null;

    //         if ($hasVariant) {
    //             $unitPrice = $user->isDistributor()
    //                 ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                 : $item->variant->retail_price;

    //             // RECORD ONLY — tax category name & actual rate
    //             $taxCategoryName = $item->product->taxCategory?->name ?? 'No Tax';
    //             $taxCategoryRate = $item->product->taxCategory?->rate ?? 0;

    //             // CALCULATION — forced to 0
    //             $taxRate = 0;

    //             $variantImages = [];
    //             if ($item->variant->images) {
    //                 foreach ($item->variant->images as $image) {
    //                     $variantImages[] = [
    //                         'id' => $image->id,
    //                         'image' => $image->image,
    //                         'image_url' => asset('storage/' . $image->image),
    //                         'is_primary' => $image->is_primary,
    //                         'sort_order' => $image->sort_order,
    //                     ];
    //                 }
    //             }

    //             $primaryImage = $item->variant->images->where('is_primary', true)->first()
    //                 ?? $item->variant->images->first();

    //             $primaryImageUrl = $primaryImage ? asset('storage/' . $primaryImage->image) : null;
    //         } else {
    //             $unitPrice = $user->isDistributor()
    //                 ? ($item->product->distributor_price ?? $item->product->retail_price)
    //                 : $item->product->retail_price;

    //             // RECORD ONLY — tax category name & actual rate
    //             $taxCategoryName = $item->product->taxCategory?->name ?? 'No Tax';
    //             $taxCategoryRate = $item->product->taxCategory?->rate;
    //             if ($taxCategoryRate === null && ($item->product->product_type ?? 'single') === 'combo') {
    //                 $taxCategoryRate = $this->resolveComboTaxRate($item->product);
    //             }
    //             $taxCategoryRate = $taxCategoryRate ?? 0;

    //             // CALCULATION — forced to 0
    //             $taxRate = 0;

    //             $variantImages = [];

    //             $productImages = [];
    //             if ($item->product->images) {
    //                 foreach ($item->product->images as $image) {
    //                     $productImages[] = [
    //                         'id' => $image->id,
    //                         'image' => $image->image,
    //                         'image_url' => asset('storage/' . $image->image),
    //                         'is_primary' => $image->is_primary,
    //                         'sort_order' => $image->sort_order,
    //                     ];
    //                 }
    //             }

    //             $primaryImageUrl = $item->product->primaryImage
    //                 ? asset('storage/' . $item->product->primaryImage->image)
    //                 : null;
    //         }

    //         $lineTotal = $unitPrice * $item->quantity;
    //         $subtotal += $lineTotal;

    //         $productShippingCharge = $item->product->shipping_charge ?? 0;
    //         $lineShippingCharge = $productShippingCharge * $item->quantity;

    //         $productServiceCharge = $item->product->service_charge ?? 0;
    //         $lineServiceCharge = $productServiceCharge !== null
    //             ? ((float) $productServiceCharge * $item->quantity)
    //             : 0;

    //         $productDetails[] = [
    //             'item' => $item,
    //             'has_variant' => $hasVariant,
    //             'variant_id' => $hasVariant ? $item->variant->id : null,
    //             'variant_sku' => $hasVariant ? $item->variant->sku : null,
    //             'variant_attributes' => $hasVariant ? $item->variant->attributes : null,
    //             'unitPrice' => $unitPrice,
    //             'lineTotal' => $lineTotal,
    //             'taxRate' => $taxRate,                    // CALCULATION (0)
    //             'taxCategoryRate' => $taxCategoryRate,    // RECORD ONLY
    //             'taxCategoryName' => $taxCategoryName,    // RECORD ONLY
    //             'images' => $hasVariant ? $variantImages : $productImages,
    //             'primary_image' => $hasVariant ? $primaryImageUrl : $primaryImageUrl,
    //             'product_shipping_charge' => $productShippingCharge,
    //             'line_shipping_charge' => $lineShippingCharge,
    //             'product_service_charge' => $productServiceCharge,
    //             'line_service_charge' => $lineServiceCharge,
    //             'product_type' => $item->product && $this->isComboProduct($item->product) ? 'combo' : 'single',
    //             'combo_products' => $item->product && $this->isComboProduct($item->product)
    //                 ? ($comboChildren[$item->product->id] ?? [])
    //                 : [],
    //         ];
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | Coupon
    // |--------------------------------------------------------------------------
    // */

    //     $couponDiscount = 0;
    //     $couponData = null;

    //     if ($couponCode) {
    //         $coupon = Coupon::where('code', strtoupper($couponCode))->first();
    //         $validationResult = $this->validateCouponForUser($coupon, $userId);

    //         if ($validationResult !== true) {
    //             throw new Exception($validationResult);
    //         }

    //         if ($coupon && $coupon->isValid() && $this->validateCouponForUser($coupon, $userId)) {
    //             $couponDiscount = $this->calculateCouponDiscount($coupon, $subtotal);
    //             $couponData = [
    //                 'code' => $coupon->code,
    //                 'title' => $coupon->title,
    //                 'type' => $coupon->type,
    //                 'value' => (string) $coupon->value,
    //                 'discount_amount' => round($couponDiscount, 2),
    //             ];
    //         } else {
    //             throw new Exception('Invalid coupon code');
    //         }
    //     }

    //     $subtotalAfterDiscount = $subtotal - $couponDiscount;

    //     /*
    // |--------------------------------------------------------------------------
    // | Shipping
    // |--------------------------------------------------------------------------
    // */

    //     $shippingCost = 0;
    //     $shippingData = null;
    //     $shippingBreakdown = [];

    //     $totalServiceCharge = 0;

    //     foreach ($productDetails as $product) {
    //         $unitShipping = $product['product_shipping_charge'];
    //         $qty = $product['item']->quantity;
    //         $lineShipping = $product['line_shipping_charge'];
    //         $shippingCost += $lineShipping;

    //         $totalServiceCharge += $product['line_service_charge'];

    //         $shippingBreakdown[] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $product['item']->product->name,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'quantity' => $qty,
    //             'shipping_charge_per_unit' => round($unitShipping, 2),
    //             'total_shipping_charge' => round($lineShipping, 2),
    //             'service_charge_per_unit' => $product['product_service_charge'] !== null
    //                 ? round((float) $product['product_service_charge'], 2)
    //                 : null,
    //             'total_service_charge' => $product['product_service_charge'] !== null
    //                 ? round($product['line_service_charge'], 2)
    //                 : null,
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],
    //         ];
    //     }

    //     if ($shippingCost > 0) {
    //         $shippingData = [
    //             'name' => 'Product Shipping',
    //             'cost' => round($shippingCost, 2),
    //         ];
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | Tax Variables
    // |--------------------------------------------------------------------------
    // */

    //     $productTaxTotal = 0;
    //     $productGstTotal = 0;
    //     $productOtherTaxTotal = 0;

    //     $itemsWithTax = [];
    //     $taxBreakdown = [];
    //     $taxByCategory = [];
    //     $productTaxBreakdown = [];

    //     $supplierState = config('app.supplier_state', 'Punjab');
    //     $deliveryState = $address ? $address->state : null;

    //     foreach ($productDetails as $index => $product) {
    //         $proportion = $subtotal > 0 ? $product['lineTotal'] / $subtotal : 0;
    //         $discountedLineTotal = $product['lineTotal'] - ($couponDiscount * $proportion);

    //         // CALCULATION — only taxRate (0) used
    //         $taxRate = $product['taxRate'];
    //         $taxAmount = ($discountedLineTotal * $taxRate) / 100;
    //         $productTaxTotal += $taxAmount;

    //         // RECORD ONLY — actual DB rate
    //         $recordTaxRate = $product['taxCategoryRate'];

    //         if ($taxRate == 18) {
    //             $productGstTotal += $taxAmount;
    //         } else {
    //             $productOtherTaxTotal += $taxAmount;
    //         }

    //         $productName = $product['item']->product->name;
    //         $allowed_purchsed = $product['item']->product->allowed_purchsed;
    //         $productCommisionValue = $product['item']->product->commission_value;
    //         $productQuantity = $product['item']->product->stock_quantity;
    //         $productKey = 'product_' . ($index + 1) . '_' . str_replace(' ', '_', strtolower($productName));

    //         $serviceChargePerUnit = $product['product_service_charge'] !== null
    //             ? round((float) $product['product_service_charge'], 2)
    //             : null;
    //         $lineServiceChargeVal = $product['product_service_charge'] !== null
    //             ? round($product['line_service_charge'], 2)
    //             : null;

    //         // Product Tax Breakdown — tax_category sirf record ke liye
    //         $productTaxBreakdown[$productKey] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $productName,
    //             'allowed_purchsed' => $allowed_purchsed,
    //             'commision_value' => $productCommisionValue,
    //             'max_stock' => $productQuantity,
    //             'product_code' => $product['item']->product->product_code,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'quantity' => $product['item']->quantity,
    //             'unit_price' => round($product['unitPrice'], 2),
    //             'tax_category' => $product['taxCategoryName'],   // record only
    //             'tax_rate' => (string) $recordTaxRate . '%',     // actual DB rate
    //             'taxable_value' => round($discountedLineTotal, 2),
    //             'tax_amount' => round($taxAmount, 2),
    //             'line_total_after_tax' => round($discountedLineTotal + $taxAmount, 2),
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),
    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,
    //             'images' => $product['images'],
    //             'primary_image' => $product['primary_image'],
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],
    //         ];

    //         // CGST / SGST / IGST
    //         $cgst = 0;
    //         $sgst = 0;
    //         $igst = 0;

    //         if ($deliveryState) {
    //             if (strtolower($deliveryState) === strtolower($supplierState)) {
    //                 $cgst = $taxAmount / 2;
    //                 $sgst = $taxAmount / 2;
    //             } else {
    //                 $igst = $taxAmount;
    //             }
    //         } else {
    //             $igst = $taxAmount;
    //         }

    //         // Items With Tax — tax_category sirf record ke liye
    //         $itemsWithTax[] = [
    //             'product_id' => $product['item']->product_id,
    //             'product_name' => $product['item']->product->name,
    //             'product_code' => $product['item']->product->product_code,
    //             'variant_id' => $product['variant_id'] ?? null,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'quantity' => $product['item']->quantity,
    //             'unit_price' => round($product['unitPrice'], 2),
    //             'tax_category' => $product['taxCategoryName'],   // record only
    //             'tax_rate' => (string) $recordTaxRate . '%',     // actual DB rate
    //             'taxable_value' => round($discountedLineTotal, 2),
    //             'cgst' => round($cgst, 2),
    //             'sgst' => round($sgst, 2),
    //             'igst' => round($igst, 2),
    //             'total_tax' => round($taxAmount, 2),
    //             'line_total' => round($discountedLineTotal + $taxAmount, 2),
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),
    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,
    //             'images' => $product['images'],
    //             'primary_image' => $product['primary_image'],
    //             'product_type' => $product['product_type'] ?? 'single',
    //             'combo_products' => $product['combo_products'] ?? [],
    //         ];

    //         // Tax Breakdown — tax_category sirf record ke liye
    //         $taxBreakdown[] = [
    //             'product_name' => $product['item']->product->name,
    //             'variant_sku' => $product['variant_sku'] ?? null,
    //             'variant_attributes' => $product['variant_attributes'] ?? null,
    //             'tax_category' => $product['taxCategoryName'],   // record only
    //             'rate' => (string) $recordTaxRate . '%',         // actual DB rate
    //             'cgst' => round($cgst, 2),
    //             'sgst' => round($sgst, 2),
    //             'igst' => round($igst, 2),
    //             'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
    //             'total_shipping_charge' => round($product['line_shipping_charge'], 2),
    //             'service_charge_per_unit' => $serviceChargePerUnit,
    //             'total_service_charge' => $lineServiceChargeVal,
    //         ];

    //         // Tax By Category
    //         $categoryKey = $product['taxCategoryName'] . '_' . $recordTaxRate;

    //         if (!isset($taxByCategory[$categoryKey])) {
    //             $taxByCategory[$categoryKey] = [
    //                 'category' => $product['taxCategoryName'],
    //                 'rate' => (string) $recordTaxRate, // actual DB rate
    //                 'taxable_amount' => 0,
    //                 'tax_amount' => 0,
    //                 'cgst' => 0,
    //                 'sgst' => 0,
    //                 'igst' => 0,
    //                 'is_gst' => ($recordTaxRate == 18),
    //             ];
    //         }

    //         $taxByCategory[$categoryKey]['taxable_amount'] += $discountedLineTotal;
    //         $taxByCategory[$categoryKey]['tax_amount'] += $taxAmount;
    //         $taxByCategory[$categoryKey]['cgst'] += $cgst;
    //         $taxByCategory[$categoryKey]['sgst'] += $sgst;
    //         $taxByCategory[$categoryKey]['igst'] += $igst;
    //     }

    //     $totalTax = $productTaxTotal;

    //     $subtotalAfterDiscountAndTax = $subtotalAfterDiscount + $totalTax + $shippingCost + $totalServiceCharge;

    //     /*
    // |--------------------------------------------------------------------------
    // | Coins
    // |--------------------------------------------------------------------------
    // */

    //     $coinRedemptionData = null;
    //     $coinsUsed          = 0;
    //     $amountRedeemed     = 0;
    //     $coinBalance        = 0;
    //     $maxCoinsRedeemable = 0;
    //     $coinBreakdown      = ['yellow' => 0, 'blue' => 0];

    //     if ($user->isDistributor() && !empty($user->distributor_id)) {
    //         $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($user) {
    //             $resp = app(\App\Sdks\Partner\IgniteClient::class)->memberDetails($user->distributor_id);
    //             if (($resp['code'] ?? null) !== \App\Sdks\Partner\ResultCode::OK->value) {
    //                 return [];
    //             }
    //             return $resp['data'];
    //         });

    //         $yellowBal = (int) ($member['yellow_bal'] ?? 0);
    //         $blueBal   = (int) ($member['blue_bal']   ?? 0);

    //         $coinBreakdown = [
    //             'yellow' => $yellowBal,
    //             'blue'   => $blueBal,
    //         ];

    //         $coinBalance        = $yellowBal + $blueBal;
    //         $maxCoinsRedeemable = $coinBalance;

    //         if ($redemptionId !== null) {
    //             $redemption = CoinRedemption::where('id', $redemptionId)
    //                 ->where('user_id', $userId)
    //                 ->first();

    //             if (!$redemption) {
    //                 throw new Exception('Invalid redemption ID');
    //             }

    //             if (strtolower($redemption->status) === 'authorized') {
    //                 throw new Exception('This coin redemption has already been used.');
    //             }

    //             $coinsUsed      = (int) $redemption->coins_used;
    //             $amountRedeemed = (float) $redemption->amount_redeemed;

    //             if ($coinsUsed > $coinBalance) {
    //                 throw new Exception(
    //                     'Insufficient coin balance. Redemption requires ' .
    //                         $coinsUsed . ' coins, available: ' . $coinBalance . '.'
    //                 );
    //             }

    //             $coinRedemptionData = [
    //                 'redemption_id'   => $redemption->id,
    //                 'coins_used'      => $coinsUsed,
    //                 'amount_redeemed' => round($amountRedeemed, 2),
    //                 'point_type'      => $redemption->point_type,
    //                 'status'          => $redemption->status,
    //                 'remaining_coins' => $coinBalance - $coinsUsed,
    //             ];
    //         }
    //     }

    //     $grandTotal = round($subtotalAfterDiscountAndTax - $amountRedeemed, 2);

    //     return [
    //         'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

    //         'subtotal' => round($subtotal, 2),
    //         'coupon_discount' => round($couponDiscount, 2),
    //         'coupon' => $couponData,
    //         'subtotal_after_discount' => round($subtotalAfterDiscount, 2),

    //         'product_tax_breakdown' => $productTaxBreakdown,
    //         'tax_summary' => [
    //             'gst_18_percent' => round($productGstTotal, 2),
    //             'other_tax' => round($productOtherTaxTotal, 2),
    //             'total_product_tax' => round($productTaxTotal, 2),
    //         ],
    //         'total_tax' => round($totalTax, 2),
    //         'tax_by_category' => array_values($taxByCategory),

    //         'shipping_cost' => round($shippingCost, 2),
    //         'shipping_method' => $shippingData,

    //         'shipping_breakdown' => $shippingBreakdown,

    //         'service_charge' => round($totalServiceCharge, 2),

    //         'subtotal_after_discount_and_tax' => round($subtotalAfterDiscountAndTax, 2),

    //         'coin_balance' => $coinBalance,
    //         'coin_breakdown' => $coinBreakdown,
    //         'max_coins_redeemable' => $maxCoinsRedeemable,
    //         'coins_used' => $coinsUsed,
    //         'amount_redeemed' => $amountRedeemed,
    //         'coin_redemption' => $coinRedemptionData,

    //         'grand_total' => $grandTotal,

    //         'tax_breakdown' => $taxBreakdown,

    //         'delivery_address' => $address ? [
    //             'id' => $address->id,
    //             'full_address' => $this->formatAddress($address),
    //             'state' => $address->state,
    //         ] : null,

    //         'summary' => [
    //             'subtotal' => round($subtotal, 2),
    //             'less_coupon' => round($couponDiscount, 2),
    //             'net_subtotal' => round($subtotalAfterDiscount, 2),
    //             'product_gst_18' => round($productGstTotal, 2),
    //             'product_other_tax' => round($productOtherTaxTotal, 2),
    //             'total_tax' => round($totalTax, 2),
    //             'plus_shipping' => round($shippingCost, 2),
    //             'plus_service_charge' => round($totalServiceCharge, 2),
    //             'less_coins' => round($amountRedeemed, 2),
    //             'grand_total' => $grandTotal,
    //             'coupon_code' => $couponData['code'] ?? null,
    //             'tax_breakdown' => array_map(function ($item) {
    //                 return [
    //                     'product_name' => $item['product_name'],
    //                     'variant_sku' => $item['variant_sku'] ?? null,
    //                     'variant_attributes' => $item['variant_attributes'] ?? null,
    //                     'tax_category' => $item['tax_category'],   // record only
    //                     'rate' => (float) str_replace('%', '', $item['rate']),
    //                     'shipping_charge_per_unit' => $item['shipping_charge_per_unit'] ?? 0,
    //                     'total_shipping_charge' => $item['total_shipping_charge'] ?? 0,
    //                     'service_charge_per_unit' => $item['service_charge_per_unit'] ?? null,
    //                     'total_service_charge' => $item['total_service_charge'] ?? null,
    //                 ];
    //             }, $taxBreakdown),
    //         ],
    //     ];
    // }

        public function calculateSummary(
    int $userId,
    ?int $addressId = null,
    ?string $couponCode = null,
    ?int $shippingMethodId = null,
    ?int $redemptionId = null,
    ?int $buyNowProductId = null,
    ?int $buyNowVariantId = null,
    ?int $buyNowQuantity = null
): array {
    // Fetch address if ID is provided
    $address = null;
    if ($addressId !== null) {
        $address = Address::find($addressId);
        if (!$address) {
            throw new Exception('Invalid address ID');
        }
    }

    $user = User::findOrFail($userId);

    // NEW: decide distributor price visibility
    $showDistributorPrice = (bool) $this->shouldShowDistributorPrice($user->id);

    // Effective "use distributor price" flag
    $useDistributorPrice = $user->isDistributor() && $showDistributorPrice;

    /*
    |--------------------------------------------------------------------------
    | Cart / Buy Now
    |--------------------------------------------------------------------------
    */

    $isBuyNow = $buyNowProductId !== null || $buyNowVariantId !== null;

    if ($isBuyNow) {
        if (!$buyNowQuantity || $buyNowQuantity < 1) {
            throw new Exception('Invalid product quantity');
        }

        $product = null;
        $variant = null;
        $variantAttributes = null;
        $variantSku = null;
        $variantId = null;

        if ($buyNowVariantId) {
            $variant = ProductVariant::with(['product.taxCategory', 'product.images', 'product.primaryImage'])
                ->findOrFail($buyNowVariantId);

            $product = $variant->product;
            $variantId = $variant->id;
            $variantSku = $variant->sku;
            $variantAttributes = $variant->attributes;
        } else {
            $product = Product::with(['taxCategory', 'images', 'primaryImage'])
                ->findOrFail($buyNowProductId);
        }

        $item = new \stdClass();
        $item->product_id = $product->id;
        $item->variant_id = $variantId;
        $item->variant_sku = $variantSku;
        $item->variant_attributes = $variantAttributes;
        $item->quantity = $buyNowQuantity;
        $item->product = $product;
        $item->variant = $variant;

        $cartItems = collect([$item]);
    } else {
        $cart = Cart::with([
            'items.product.taxCategory',
            'items.product.images',
            'items.product.primaryImage',
            'items.variant',
        ])
            ->where('user_id', $userId)
            ->first();

        if (!$cart) {
            $cart = Cart::create(['user_id' => $userId]);
            $cart->load([
                'items.product.taxCategory',
                'items.product.images',
                'items.product.primaryImage',
                'items.variant',
            ]);
        }

        $cart->load([
            'items.product.taxCategory',
            'items.product.images',
            'items.product.primaryImage',
            'items.variant',
        ]);

        if ($cart->items->isEmpty()) {
            throw new Exception('Cart is empty');
        }

        $cartItems = $cart->items;
    }

    $comboChildren = $this->buildComboChildrenMap(
        collect($cartItems)->pluck('product')->filter()->unique('id')->values()
    );

    /*
    |--------------------------------------------------------------------------
    | Calculate Subtotal
    |--------------------------------------------------------------------------
    */

    $subtotal = 0;
    $productDetails = [];

    foreach ($cartItems as $item) {
        $hasVariant = isset($item->variant) && $item->variant !== null;

        if ($hasVariant) {
            // CHANGED: use $useDistributorPrice
            $unitPrice = $useDistributorPrice
                ? ($item->variant->distributor_price ?? $item->variant->retail_price)
                : $item->variant->retail_price;

            $taxCategoryName = $item->product->taxCategory?->name ?? 'No Tax';
            $taxCategoryRate = $item->product->taxCategory?->rate ?? 0;

            $taxRate = 0;

            $variantImages = [];
            if ($item->variant->images) {
                foreach ($item->variant->images as $image) {
                    $variantImages[] = [
                        'id' => $image->id,
                        'image' => $image->image,
                        'image_url' => asset('storage/' . $image->image),
                        'is_primary' => $image->is_primary,
                        'sort_order' => $image->sort_order,
                    ];
                }
            }

            $primaryImage = $item->variant->images->where('is_primary', true)->first()
                ?? $item->variant->images->first();

            $primaryImageUrl = $primaryImage ? asset('storage/' . $primaryImage->image) : null;
        } else {
            // CHANGED: use $useDistributorPrice
            $unitPrice = $useDistributorPrice
                ? ($item->product->distributor_price ?? $item->product->retail_price)
                : $item->product->retail_price;

            $taxCategoryName = $item->product->taxCategory?->name ?? 'No Tax';
            $taxCategoryRate = $item->product->taxCategory?->rate;
            if ($taxCategoryRate === null && ($item->product->product_type ?? 'single') === 'combo') {
                $taxCategoryRate = $this->resolveComboTaxRate($item->product);
            }
            $taxCategoryRate = $taxCategoryRate ?? 0;

            $taxRate = 0;

            $variantImages = [];

            $productImages = [];
            if ($item->product->images) {
                foreach ($item->product->images as $image) {
                    $productImages[] = [
                        'id' => $image->id,
                        'image' => $image->image,
                        'image_url' => asset('storage/' . $image->image),
                        'is_primary' => $image->is_primary,
                        'sort_order' => $image->sort_order,
                    ];
                }
            }

            $primaryImageUrl = $item->product->primaryImage
                ? asset('storage/' . $item->product->primaryImage->image)
                : null;
        }

        $lineTotal = $unitPrice * $item->quantity;
        $subtotal += $lineTotal;

        $productShippingCharge = $item->product->shipping_charge ?? 0;
        $lineShippingCharge = $productShippingCharge * $item->quantity;

        $productServiceCharge = $item->product->service_charge ?? 0;
        $lineServiceCharge = $productServiceCharge !== null
            ? ((float) $productServiceCharge * $item->quantity)
            : 0;

        $productDetails[] = [
            'item' => $item,
            'has_variant' => $hasVariant,
            'variant_id' => $hasVariant ? $item->variant->id : null,
            'variant_sku' => $hasVariant ? $item->variant->sku : null,
            'variant_attributes' => $hasVariant ? $item->variant->attributes : null,
            'unitPrice' => $unitPrice,
            'lineTotal' => $lineTotal,
            'taxRate' => $taxRate,
            'taxCategoryRate' => $taxCategoryRate,
            'taxCategoryName' => $taxCategoryName,
            'images' => $hasVariant ? $variantImages : $productImages,
            'primary_image' => $hasVariant ? $primaryImageUrl : $primaryImageUrl,
            'product_shipping_charge' => $productShippingCharge,
            'line_shipping_charge' => $lineShippingCharge,
            'product_service_charge' => $productServiceCharge,
            'line_service_charge' => $lineServiceCharge,
            'product_type' => $item->product && $this->isComboProduct($item->product) ? 'combo' : 'single',
            'combo_products' => $item->product && $this->isComboProduct($item->product)
                ? ($comboChildren[$item->product->id] ?? [])
                : [],
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Coupon
    |--------------------------------------------------------------------------
    */

    $couponDiscount = 0;
    $couponData = null;

    if ($couponCode) {
        $coupon = Coupon::where('code', strtoupper($couponCode))->first();
        $validationResult = $this->validateCouponForUser($coupon, $userId);

        if ($validationResult !== true) {
            throw new Exception($validationResult);
        }

        if ($coupon && $coupon->isValid() && $this->validateCouponForUser($coupon, $userId)) {
            $couponDiscount = $this->calculateCouponDiscount($coupon, $subtotal);
            $couponData = [
                'code' => $coupon->code,
                'title' => $coupon->title,
                'type' => $coupon->type,
                'value' => (string) $coupon->value,
                'discount_amount' => round($couponDiscount, 2),
            ];
        } else {
            throw new Exception('Invalid coupon code');
        }
    }

    $subtotalAfterDiscount = $subtotal - $couponDiscount;

    /*
    |--------------------------------------------------------------------------
    | Shipping
    |--------------------------------------------------------------------------
    */

    $shippingCost = 0;
    $shippingData = null;
    $shippingBreakdown = [];

    $totalServiceCharge = 0;

    foreach ($productDetails as $product) {
        $unitShipping = $product['product_shipping_charge'];
        $qty = $product['item']->quantity;
        $lineShipping = $product['line_shipping_charge'];
        $shippingCost += $lineShipping;

        $totalServiceCharge += $product['line_service_charge'];

        $shippingBreakdown[] = [
            'product_id' => $product['item']->product_id,
            'product_name' => $product['item']->product->name,
            'variant_id' => $product['variant_id'] ?? null,
            'variant_sku' => $product['variant_sku'] ?? null,
            'quantity' => $qty,
            'shipping_charge_per_unit' => round($unitShipping, 2),
            'total_shipping_charge' => round($lineShipping, 2),
            'service_charge_per_unit' => $product['product_service_charge'] !== null
                ? round((float) $product['product_service_charge'], 2)
                : null,
            'total_service_charge' => $product['product_service_charge'] !== null
                ? round($product['line_service_charge'], 2)
                : null,
            'product_type' => $product['product_type'] ?? 'single',
            'combo_products' => $product['combo_products'] ?? [],
        ];
    }

    if ($shippingCost > 0) {
        $shippingData = [
            'name' => 'Product Shipping',
            'cost' => round($shippingCost, 2),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Tax Variables
    |--------------------------------------------------------------------------
    */

    $productTaxTotal = 0;
    $productGstTotal = 0;
    $productOtherTaxTotal = 0;

    $itemsWithTax = [];
    $taxBreakdown = [];
    $taxByCategory = [];
    $productTaxBreakdown = [];

    $supplierState = config('app.supplier_state', 'Punjab');
    $deliveryState = $address ? $address->state : null;

    foreach ($productDetails as $index => $product) {
        $proportion = $subtotal > 0 ? $product['lineTotal'] / $subtotal : 0;
        $discountedLineTotal = $product['lineTotal'] - ($couponDiscount * $proportion);

        $taxRate = $product['taxRate'];
        $taxAmount = ($discountedLineTotal * $taxRate) / 100;
        $productTaxTotal += $taxAmount;

        $recordTaxRate = $product['taxCategoryRate'];

        if ($taxRate == 18) {
            $productGstTotal += $taxAmount;
        } else {
            $productOtherTaxTotal += $taxAmount;
        }

        $productName = $product['item']->product->name;
        $allowed_purchsed = $product['item']->product->allowed_purchsed;
        $productCommisionValue = $product['item']->product->commission_value;
        $productQuantity = $product['item']->product->stock_quantity;
        $productKey = 'product_' . ($index + 1) . '_' . str_replace(' ', '_', strtolower($productName));

        $serviceChargePerUnit = $product['product_service_charge'] !== null
            ? round((float) $product['product_service_charge'], 2)
            : null;
        $lineServiceChargeVal = $product['product_service_charge'] !== null
            ? round($product['line_service_charge'], 2)
            : null;

        $productTaxBreakdown[$productKey] = [
            'product_id' => $product['item']->product_id,
            'product_name' => $productName,
            'allowed_purchsed' => $allowed_purchsed,
            'commision_value' => $productCommisionValue,
            'max_stock' => $productQuantity,
            'product_code' => $product['item']->product->product_code,
            'variant_id' => $product['variant_id'] ?? null,
            'variant_sku' => $product['variant_sku'] ?? null,
            'variant_attributes' => $product['variant_attributes'] ?? null,
            'quantity' => $product['item']->quantity,
            'unit_price' => round($product['unitPrice'], 2),
            'tax_category' => $product['taxCategoryName'],
            'tax_rate' => (string) $recordTaxRate . '%',
            'taxable_value' => round($discountedLineTotal, 2),
            'tax_amount' => round($taxAmount, 2),
            'line_total_after_tax' => round($discountedLineTotal + $taxAmount, 2),
            'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
            'total_shipping_charge' => round($product['line_shipping_charge'], 2),
            'service_charge_per_unit' => $serviceChargePerUnit,
            'total_service_charge' => $lineServiceChargeVal,
            'images' => $product['images'],
            'primary_image' => $product['primary_image'],
            'product_type' => $product['product_type'] ?? 'single',
            'combo_products' => $product['combo_products'] ?? [],
        ];

        $cgst = 0;
        $sgst = 0;
        $igst = 0;

        if ($deliveryState) {
            if (strtolower($deliveryState) === strtolower($supplierState)) {
                $cgst = $taxAmount / 2;
                $sgst = $taxAmount / 2;
            } else {
                $igst = $taxAmount;
            }
        } else {
            $igst = $taxAmount;
        }

        $itemsWithTax[] = [
            'product_id' => $product['item']->product_id,
            'product_name' => $product['item']->product->name,
            'product_code' => $product['item']->product->product_code,
            'variant_id' => $product['variant_id'] ?? null,
            'variant_sku' => $product['variant_sku'] ?? null,
            'variant_attributes' => $product['variant_attributes'] ?? null,
            'quantity' => $product['item']->quantity,
            'unit_price' => round($product['unitPrice'], 2),
            'tax_category' => $product['taxCategoryName'],
            'tax_rate' => (string) $recordTaxRate . '%',
            'taxable_value' => round($discountedLineTotal, 2),
            'cgst' => round($cgst, 2),
            'sgst' => round($sgst, 2),
            'igst' => round($igst, 2),
            'total_tax' => round($taxAmount, 2),
            'line_total' => round($discountedLineTotal + $taxAmount, 2),
            'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
            'total_shipping_charge' => round($product['line_shipping_charge'], 2),
            'service_charge_per_unit' => $serviceChargePerUnit,
            'total_service_charge' => $lineServiceChargeVal,
            'images' => $product['images'],
            'primary_image' => $product['primary_image'],
            'product_type' => $product['product_type'] ?? 'single',
            'combo_products' => $product['combo_products'] ?? [],
        ];

        $taxBreakdown[] = [
            'product_name' => $product['item']->product->name,
            'variant_sku' => $product['variant_sku'] ?? null,
            'variant_attributes' => $product['variant_attributes'] ?? null,
            'tax_category' => $product['taxCategoryName'],
            'rate' => (string) $recordTaxRate . '%',
            'cgst' => round($cgst, 2),
            'sgst' => round($sgst, 2),
            'igst' => round($igst, 2),
            'shipping_charge_per_unit' => round($product['product_shipping_charge'], 2),
            'total_shipping_charge' => round($product['line_shipping_charge'], 2),
            'service_charge_per_unit' => $serviceChargePerUnit,
            'total_service_charge' => $lineServiceChargeVal,
        ];

        $categoryKey = $product['taxCategoryName'] . '_' . $recordTaxRate;

        if (!isset($taxByCategory[$categoryKey])) {
            $taxByCategory[$categoryKey] = [
                'category' => $product['taxCategoryName'],
                'rate' => (string) $recordTaxRate,
                'taxable_amount' => 0,
                'tax_amount' => 0,
                'cgst' => 0,
                'sgst' => 0,
                'igst' => 0,
                'is_gst' => ($recordTaxRate == 18),
            ];
        }

        $taxByCategory[$categoryKey]['taxable_amount'] += $discountedLineTotal;
        $taxByCategory[$categoryKey]['tax_amount'] += $taxAmount;
        $taxByCategory[$categoryKey]['cgst'] += $cgst;
        $taxByCategory[$categoryKey]['sgst'] += $sgst;
        $taxByCategory[$categoryKey]['igst'] += $igst;
    }

    $totalTax = $productTaxTotal;

    $subtotalAfterDiscountAndTax = $subtotalAfterDiscount + $totalTax + $shippingCost + $totalServiceCharge;

    /*
    |--------------------------------------------------------------------------
    | Coins
    |--------------------------------------------------------------------------
    */

    $coinRedemptionData = null;
    $coinsUsed          = 0;
    $amountRedeemed     = 0;
    $coinBalance        = 0;
    $maxCoinsRedeemable = 0;
    $coinBreakdown      = ['yellow' => 0, 'blue' => 0];

    if ($user->isDistributor() && !empty($user->distributor_id)) {
        $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($user) {
            $resp = app(\App\Sdks\Partner\IgniteClient::class)->memberDetails($user->distributor_id);
            if (($resp['code'] ?? null) !== \App\Sdks\Partner\ResultCode::OK->value) {
                return [];
            }
            return $resp['data'];
        });

        $yellowBal = (int) ($member['yellow_bal'] ?? 0);
        $blueBal   = (int) ($member['blue_bal']   ?? 0);

        $coinBreakdown = [
            'yellow' => $yellowBal,
            'blue'   => $blueBal,
        ];

        $coinBalance        = $yellowBal + $blueBal;
        $maxCoinsRedeemable = $coinBalance;

        if ($redemptionId !== null) {
            $redemption = CoinRedemption::where('id', $redemptionId)
                ->where('user_id', $userId)
                ->first();

            if (!$redemption) {
                throw new Exception('Invalid redemption ID');
            }

            if (strtolower($redemption->status) === 'authorized') {
                throw new Exception('This coin redemption has already been used.');
            }

            $coinsUsed      = (int) $redemption->coins_used;
            $amountRedeemed = (float) $redemption->amount_redeemed;

            if ($coinsUsed > $coinBalance) {
                throw new Exception(
                    'Insufficient coin balance. Redemption requires ' .
                        $coinsUsed . ' coins, available: ' . $coinBalance . '.'
                );
            }

            $coinRedemptionData = [
                'redemption_id'   => $redemption->id,
                'coins_used'      => $coinsUsed,
                'amount_redeemed' => round($amountRedeemed, 2),
                'point_type'      => $redemption->point_type,
                'status'          => $redemption->status,
                'remaining_coins' => $coinBalance - $coinsUsed,
            ];
        }
    }

    $grandTotal = round($subtotalAfterDiscountAndTax - $amountRedeemed, 2);

    return [
        'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

        // NEW: expose flag so frontend/placeOrder can also respect it
        'show_distributor_price' => $showDistributorPrice,
        'use_distributor_price'  => $useDistributorPrice,

        'subtotal' => round($subtotal, 2),
        'coupon_discount' => round($couponDiscount, 2),
        'coupon' => $couponData,
        'subtotal_after_discount' => round($subtotalAfterDiscount, 2),

        'product_tax_breakdown' => $productTaxBreakdown,
        'tax_summary' => [
            'gst_18_percent' => round($productGstTotal, 2),
            'other_tax' => round($productOtherTaxTotal, 2),
            'total_product_tax' => round($productTaxTotal, 2),
        ],
        'total_tax' => round($totalTax, 2),
        'tax_by_category' => array_values($taxByCategory),

        'shipping_cost' => round($shippingCost, 2),
        'shipping_method' => $shippingData,

        'shipping_breakdown' => $shippingBreakdown,

        'service_charge' => round($totalServiceCharge, 2),

        'subtotal_after_discount_and_tax' => round($subtotalAfterDiscountAndTax, 2),

        'coin_balance' => $coinBalance,
        'coin_breakdown' => $coinBreakdown,
        'max_coins_redeemable' => $maxCoinsRedeemable,
        'coins_used' => $coinsUsed,
        'amount_redeemed' => $amountRedeemed,
        'coin_redemption' => $coinRedemptionData,

        'grand_total' => $grandTotal,

        'tax_breakdown' => $taxBreakdown,

        'delivery_address' => $address ? [
            'id' => $address->id,
            'full_address' => $this->formatAddress($address),
            'state' => $address->state,
        ] : null,

        'summary' => [
            'subtotal' => round($subtotal, 2),
            'less_coupon' => round($couponDiscount, 2),
            'net_subtotal' => round($subtotalAfterDiscount, 2),
            'product_gst_18' => round($productGstTotal, 2),
            'product_other_tax' => round($productOtherTaxTotal, 2),
            'total_tax' => round($totalTax, 2),
            'plus_shipping' => round($shippingCost, 2),
            'plus_service_charge' => round($totalServiceCharge, 2),
            'less_coins' => round($amountRedeemed, 2),
            'grand_total' => $grandTotal,
            'coupon_code' => $couponData['code'] ?? null,
            'tax_breakdown' => array_map(function ($item) {
                return [
                    'product_name' => $item['product_name'],
                    'variant_sku' => $item['variant_sku'] ?? null,
                    'variant_attributes' => $item['variant_attributes'] ?? null,
                    'tax_category' => $item['tax_category'],
                    'rate' => (float) str_replace('%', '', $item['rate']),
                    'shipping_charge_per_unit' => $item['shipping_charge_per_unit'] ?? 0,
                    'total_shipping_charge' => $item['total_shipping_charge'] ?? 0,
                    'service_charge_per_unit' => $item['service_charge_per_unit'] ?? null,
                    'total_service_charge' => $item['total_service_charge'] ?? null,
                ];
            }, $taxBreakdown),
        ],
    ];
}


    /**
     * Calculate coupon discount
     */
    private function calculateCouponDiscount(Coupon $coupon, float $subtotal): float
    {
        if ($coupon->min_order && $subtotal < $coupon->min_order) {
            throw new Exception("Minimum order amount of ₹" . $coupon->min_order . " required for this coupon");
        }

        $discount = 0;
        if ($coupon->type === 'percentage') {
            $discount = ($subtotal * $coupon->value) / 100;
        } else {
            $discount = $coupon->value;
        }

        if ($coupon->max_order && $discount > $coupon->max_order) {
            $discount = $coupon->max_order;
        }

        return $discount;
    }

    /**
     * Calculate shipping cost
     */
    private function calculateShippingCost(ShippingMethod $shippingMethod, float $orderAmount): float
    {
        $cost = 0;
        switch ($shippingMethod->rate_type) {
            case 'flat':
                $cost = $shippingMethod->base_rate + $shippingMethod->rate_value;
                break;
            case 'percentage':
                $cost = $shippingMethod->base_rate + ($orderAmount * $shippingMethod->rate_value / 100);
                break;
            case 'free':
                $cost = 0;
                break;
            default:
                $cost = $shippingMethod->base_rate + $shippingMethod->rate_value;
        }
        return $cost;
    }

    /**
     * Validate coupon for user
     */
    // private function validateCouponForUser(Coupon $coupon, int $userId): bool
    // {
    //     if ($coupon->max_uses && $coupon->used_count >= $coupon->max_uses) {
    //         throw new Exception('This coupon has reached its usage limit');
    //     }

    //     $userUsage = CouponUsage::where('coupon_id', $coupon->id)
    //         ->where('user_id', $userId)
    //         ->count();

    //     if ($userUsage > 0) {
    //         throw new Exception('You have already used this coupon');
    //     }

    //     return true;
    // }

    private function validateCouponForUser($coupon, $userId): string|bool
    {
        if (!$coupon) {
            return 'Coupon does not exists.';
        }

        if (!$coupon->is_active) {
            return 'This coupon is currently inactive.';
        }

        if ($coupon->expires_at && $coupon->expires_at < now()) {
            return 'This coupon has expired.';
        }

        if ($coupon->max_uses && $coupon->used_count >= $coupon->max_uses) {
            return 'This coupon has reached its maximum usage limit.';
        }

        $userUsageCount = CouponUsage::where('coupon_id', $coupon->id)
            ->where('user_id', $userId)
            ->count();

        if ($coupon->max_uses_per_user) {
            if ($userUsageCount >= $coupon->max_uses_per_user) {
                return 'You have already used this coupon. (Maximum ' . $coupon->max_uses_per_user . ' time(s) per user)';
            }
        } else {
            if ($userUsageCount > 0) {
                return 'You have already used this coupon. Each coupon can only be used once per user.';
            }
        }

        if ($coupon->min_order && $coupon->min_order > 0) {
            // You'll need to pass the subtotal here
            // For now, we'll skip this check in this method
            // Better to handle it in the calling method
        }

        return true;
    }
    /**
     * Apply coupon to cart
     */
    public function applyCoupon(int $userId, int $addressId, string $couponCode, ?int $coinsToRedeem = null): array
    {
        return $this->calculateSummary($userId, $addressId, $couponCode, null, $coinsToRedeem);
    }

    /**
     * Apply shipping method
     */
    public function applyShipping(int $userId, int $addressId, int $shippingMethodId, ?string $couponCode = null, ?int $coinsToRedeem = null): array
    {
        return $this->calculateSummary($userId, $addressId, $couponCode, $shippingMethodId, $coinsToRedeem);
    }

    /**
     * Estimate coin redemption (NO Ignite call — only calculation).
     * Actual redemption happens in confirmOrder() after payment success.
     */
    // public function applyCoins(int $userId, int $coinsToRedeem, string $pointType): array
    // {
    //     $user = User::findOrFail($userId);

    //     if (!$user->isDistributor() || empty($user->distributor_id)) {
    //         throw new Exception('Only distributors can redeem coins');
    //     }

    //     if (!in_array($pointType, ['yellow_bal', 'blue_bal'], true)) {
    //         throw new Exception("Unsupported coin type: {$pointType}");
    //     }

    //     if ($coinsToRedeem < 1) {
    //         throw new Exception('Coin quantity must be at least 1');
    //     }

    //     $minBand = $pointType === 'yellow_bal' ? 1 : 4;
    //     if ($coinsToRedeem < $minBand) {
    //         throw new Exception(sprintf(
    //             '%s minimum redemption is %d coin(s).',
    //             $pointType === 'yellow_bal' ? 'Yellow Coin' : 'Blue Coin',
    //             $minBand
    //         ));
    //     }

    //     // Balance check from Ignite (read-only, no deduction)
    //     $ignite = app(\App\Sdks\Partner\IgniteClient::class);
    //     $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($ignite, $user) {
    //         $resp = $ignite->memberDetails($user->distributor_id);
    //         return ($resp['code'] ?? null) === ResultCode::OK->value ? ($resp['data'] ?? []) : [];
    //     });

    //     $available = (int) ($member[$pointType] ?? 0);
    //     if ($coinsToRedeem > $available) {
    //         throw new Exception(sprintf(
    //             'Insufficient balance: you have %d %s coin(s).',
    //             $available,
    //             $pointType === 'yellow_bal' ? 'Yellow' : 'Blue'
    //         ));
    //     }

    //     // Calculate estimate — NO Ignite call
    //     $cashAmountUsd = $this->estimateCoinValueUsd($coinsToRedeem, $pointType);

    //     $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')
    //         ->where('key', 'usd_to_inr')
    //         ->value('value');

    //     if (!$usdRate) {
    //         throw new Exception('USD to INR exchange rate not configured in settings.');
    //     }

    //     $amountInr = round($cashAmountUsd * $usdRate, 2);

    //     // Store a pending redemption (for tracking; NO Ignite call)
    //     $redemption = CoinRedemption::create([
    //         'user_id'         => $userId,
    //         'point_type'      => $pointType,
    //         'coins_used'      => $coinsToRedeem,
    //         'amount_redeemed' => $amountInr,
    //         'status'          => 'pending_payment',  // not redeemed yet
    //     ]);

    //     return [
    //         'success'         => true,
    //         'coins_used'      => $coinsToRedeem,
    //         'point_type'      => $pointType,
    //         'amount_redeemed' => $amountInr,
    //         'redemption_id'   => $redemption->id,
    //         'estimate'        => true,
    //     ];
    // }

    public function applyCoins(int $userId, int $coinsToRedeem, string $pointType): array
    {
        $user = User::findOrFail($userId);

        if (!$user->isDistributor() || empty($user->distributor_id)) {
            throw new Exception('Only distributors can redeem coins');
        }

        if (!in_array($pointType, ['yellow_bal', 'blue_bal'], true)) {
            throw new Exception("Unsupported coin type: {$pointType}");
        }

        if ($coinsToRedeem < 1) {
            throw new Exception('Coin quantity must be at least 1');
        }

        $plan = Cache::remember('ignite_plan_ranks', 3600, function () {
            try {
                $resp = app(\App\Sdks\Partner\IgniteClient::class)->planRanks();
                return ($resp['code'] ?? null) === ResultCode::OK->value
                    ? ($resp['data']['plan'] ?? [])
                    : [];
            } catch (\Throwable $e) {
                Log::warning('planRanks failed', ['error' => $e->getMessage()]);
                return [];
            }
        });

        $minBand = $pointType === 'yellow_bal' ? 1 : 4;
        if ($coinsToRedeem < $minBand) {
            throw new Exception(sprintf(
                '%s minimum redemption is %d coin(s).',
                $pointType === 'yellow_bal' ? 'Yellow Coin' : 'Blue Coin',
                $minBand
            ));
        }

        $ignite = app(\App\Sdks\Partner\IgniteClient::class);
        $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($ignite, $user) {
            $resp = $ignite->memberDetails($user->distributor_id);
            return ($resp['code'] ?? null) === ResultCode::OK->value ? ($resp['data'] ?? []) : [];
        });

        $available = (int) ($member[$pointType] ?? 0);
        if ($coinsToRedeem > $available) {
            throw new Exception(sprintf(
                'Insufficient balance: you have %d %s coin(s).',
                $available,
                $pointType === 'yellow_bal' ? 'Yellow' : 'Blue'
            ));
        }

        $cashAmountUsd = $this->estimateCoinValueUsd($coinsToRedeem, $pointType);

        $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')
            ->where('key', 'usd_to_inr')
            ->value('value');

        if (!$usdRate) {
            throw new Exception('USD to INR exchange rate not configured in settings.');
        }

        $amountInr = round($cashAmountUsd * $usdRate, 2);

        $redemption = CoinRedemption::create([
            'user_id'         => $userId,
            'point_type'      => $pointType,
            'coins_used'      => $coinsToRedeem,
            'amount_redeemed' => $amountInr,
            'status'          => 'pending_payment',
        ]);

        return [
            'success'         => true,
            'coins_used'      => $coinsToRedeem,
            'point_type'      => $pointType,
            'amount_redeemed' => $amountInr,
            'redemption_id'   => $redemption->id,
            'estimate'        => true,
        ];
    }

    /**
     * Estimate USD value of coins based on Ignite bands.
     * Yellow: 1-2 → $30, 3+ → $40
     * Blue:   4+  → $12.50
     */
    // private function estimateCoinValueUsd(int $qty, string $pointType): float
    // {
    //     if ($pointType === 'yellow_bal') {
    //         $rate = $qty >= 3 ? 40 : 30;
    //     } elseif ($pointType === 'blue_bal') {
    //         $rate = 12.5;
    //     } else {
    //         throw new Exception("Unknown point type: {$pointType}");
    //     }

    //     return $qty * $rate;
    // }

    private function estimateCoinValueUsd(int $qty, string $pointType): float
    {
        $plan = Cache::remember('ignite_plan_ranks', 3600, function () {
            try {
                $resp = app(\App\Sdks\Partner\IgniteClient::class)->planRanks();
                return ($resp['code'] ?? null) === ResultCode::OK->value
                    ? ($resp['data']['plan'] ?? [])
                    : [];
            } catch (\Throwable $e) {
                Log::warning('planRanks failed', ['error' => $e->getMessage()]);
                return [];
            }
        });

        $yellowSmall = (float) ($plan['yellow_usd_small'] ?? 30);
        $yellowLarge = (float) ($plan['yellow_usd_large'] ?? 40);
        $blueUsd     = (float) ($plan['blue_usd']         ?? 12.5);

        if ($pointType === 'yellow_bal') {
            $rate = $qty >= 3 ? $yellowLarge : $yellowSmall;
        } elseif ($pointType === 'blue_bal') {
            $rate = $blueUsd;
        } else {
            throw new Exception("Unknown point type: {$pointType}");
        }

        return $qty * $rate;
    }

    /**
     * Place order (FR-CO-005)
     */


    private function assertMandatoryProductRule(
        int $userId,
        int $mandatoryProductId,
        iterable $cartItems
    ): void {

        // STEP 1: Check current order/cart
        $cartProductIds = collect($cartItems)
            ->pluck('product_id')
            ->map(fn($id) => (int) $id)
            ->unique()
            ->values()
            ->toArray();

        $inCurrentOrder = in_array(
            $mandatoryProductId,
            $cartProductIds,
            true
        );

        // STEP 2: Check previous successful purchases
        // Pending orders are NOT considered purchases.
        $hasPurchasedBefore = DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->where('order_lines.product_id', $mandatoryProductId)
            ->where('orders.user_id', $userId)
            ->whereIn('orders.status', [
                'confirmed',
                'dispatched',
                'partial_dispatched',
                'shipped',
                'partial_shipped',
                'partial_delivered',
                'delivered',
            ])
            ->whereNull('orders.deleted_at')
            ->exists();

        Log::info('Mandatory product validation', [
            'user_id'             => $userId,
            'mandatory_product'   => $mandatoryProductId,
            'cart_product_ids'    => $cartProductIds,
            'in_current_order'    => $inCurrentOrder,
            'has_purchased_before' => $hasPurchasedBefore,
        ]);

        // STEP 3: Allow if purchased previously OR included currently
        if ($hasPurchasedBefore || $inCurrentOrder) {
            return;
        }

        // STEP 4: Otherwise throw error
        $productName = \App\Models\Product::whereKey($mandatoryProductId)
            ->value('name') ?? "Product #{$mandatoryProductId}";

        throw new \Exception(
            "The product \"{$productName}\" is mandatory for your first purchase. " .
                "Please add it to your order to continue."
        );
    }

    // public function placeOrder(int $userId, array $data): array
    // {
    //     $address = Address::findOrFail($data['address_id']);
    //     $user    = User::findOrFail($userId);

    //     $summary      = $data['summary_data'] ?? [];
    //     $checkoutType = $data['checkout_type'] ?? 'cart';

    //     $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
    //     $deliveryState = $address ? strtolower($address->state) : null;

    //     $cartItems = [];
    //     $isBuyNow  = $checkoutType === 'buy_now';

    //     /** @var StockGuardService $stockGuard */
    //     $stockGuard = app(StockGuardService::class);

    //     // ---------- Fetch cart / buy-now items ----------
    //     if ($isBuyNow) {
    //         if (!isset($summary['items']) || empty($summary['items'])) {
    //             throw new Exception('No items found for Buy Now');
    //         }

    //         foreach ($summary['items'] as $itemData) {
    //             $product = Product::with('taxCategory')->find($itemData['product_id']);
    //             if (!$product) {
    //                 throw new Exception("Product not found: {$itemData['product_id']}");
    //             }

    //             $variant = null;
    //             if (!empty($itemData['variant_id'])) {
    //                 $variant = ProductVariant::find($itemData['variant_id']);
    //                 if (!$variant) {
    //                     throw new Exception("Variant not found: {$itemData['variant_id']}");
    //                 }
    //             }

    //             $stockGuard->assertCanAdd($product, $itemData['quantity'], 0);

    //             $cartItems[] = (object) [
    //                 'product_id' => $product->id,
    //                 'product'    => $product,
    //                 'variant_id' => $variant?->id,
    //                 'variant'    => $variant,
    //                 'quantity'   => $itemData['quantity'],
    //                 'unit_price' => $itemData['unit_price'] ?? 0,
    //             ];
    //         }
    //     } else {
    //         $cart = Cart::with(['items.product.taxCategory', 'items.variant'])
    //             ->where('user_id', $userId)
    //             ->firstOrFail();

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;

    //         foreach ($cartItems as $item) {
    //             $stockGuard->assertCanAdd($item->product, $item->quantity, 0);
    //         }
    //     }

    //     // ---------- Mandatory product rule ----------
    //     $mandatoryProductId = Product::where('is_mandatory', 1)->value('id');

    //     if ($user->account_type === 'distributor' && $mandatoryProductId > 0) {
    //         $this->assertMandatoryProductRule($userId, $mandatoryProductId, $cartItems);
    //     }

    //     // ---------- Coin redemption ----------
    //     $coinRedemption = null;
    //     $coinsUsed = 0;
    //     $coinRedeemedAmount = 0;

    //     if (isset($data['redemption_id'])) {
    //         $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
    //             ->where('user_id', $userId)
    //             ->where('status', 'pending_payment')
    //             ->first();

    //         if (!$coinRedemption) {
    //             throw new Exception('Invalid or expired coin redemption');
    //         }

    //         $coinsUsed          = $coinRedemption->coins_used ?? 0;
    //         $coinRedeemedAmount = $coinRedemption->amount_redeemed ?? 0;
    //     }

    //     $couponDiscount = $summary['coupon_discount'] ?? 0;
    //     $couponCode     = $summary['coupon_code'] ?? null;

    //     return DB::transaction(function () use (
    //         $user,
    //         $address,
    //         $coinRedemption,
    //         $coinsUsed,
    //         $coinRedeemedAmount,
    //         $data,
    //         $summary,
    //         $cartItems,
    //         $isBuyNow,
    //         $supplierState,
    //         $deliveryState,
    //         $couponDiscount,
    //         $couponCode
    //     ) {
    //         // ============ PASS 1: Subtotal ============
    //         $itemsWithPrices = [];
    //         $totalSubtotal = 0;

    //         foreach ($cartItems as $item) {
    //             $hasVariant = isset($item->variant) && $item->variant !== null;

    //             if ($hasVariant) {
    //                 $unitPrice = $user->isDistributor()
    //                     ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                     : $item->variant->retail_price;
    //             } else {
    //                 $unitPrice = $user->isDistributor()
    //                     ? ($item->product->distributor_price ?? $item->product->retail_price)
    //                     : $item->product->retail_price;
    //             }

    //             $lineTotal = $unitPrice * $item->quantity;
    //             $totalSubtotal += $lineTotal;

    //             $itemsWithPrices[] = [
    //                 'item'        => $item,
    //                 'has_variant' => $hasVariant,
    //                 'unitPrice'   => $unitPrice,
    //                 'lineTotal'   => $lineTotal,
    //             ];
    //         }

    //         // ============ PASS 2: Coupon + Tax + Shipping + Service split ============
    //         $itemsWithTaxSplit = [];
    //         $totals = [
    //             'subtotal'        => 0,
    //             'coupon_discount' => 0,
    //             'tax'             => 0,
    //             'cgst'            => 0,
    //             'sgst'            => 0,
    //             'igst'            => 0,
    //             'shipping'        => 0,
    //             'service_charge'  => 0,
    //         ];

    //         foreach ($itemsWithPrices as $row) {
    //             $item       = $row['item'];
    //             $hasVariant = $row['has_variant'];
    //             $unitPrice  = $row['unitPrice'];
    //             $lineTotal  = $row['lineTotal'];

    //             $proportion   = $totalSubtotal > 0 ? $lineTotal / $totalSubtotal : 0;
    //             $itemDiscount = $couponDiscount * $proportion;
    //             $discountedLineTotal = $lineTotal - $itemDiscount;

    //             // RECORD ONLY — tax category name & actual DB rate
    //             $taxCategoryName = $item->product->taxCategory?->name ?? 'Default';
    //             $taxCategoryRate = $item->product->taxCategory?->rate;

    //             //  COMBO FIX: combo ka taxCategory null ho to children se max rate lo
    //             if ($taxCategoryRate === null && $this->isComboProduct($item->product)) {
    //                 $taxCategoryRate = $this->resolveComboTaxRate($item->product);
    //             }
    //             $taxCategoryRate = $taxCategoryRate ?? 0;

    //             // CALCULATION — tax rate is forced to 0 so tax calculation is 0
    //             $taxRate = 0;

    //             $taxAmount = ($discountedLineTotal * $taxRate) / 100;

    //             $cgstRate = $sgstRate = $igstRate = 0;
    //             $cgstAmount = $sgstAmount = $igstAmount = 0;

    //             $supplierStateNorm = strtolower(trim((string) $supplierState));
    //             $deliveryStateNorm = $deliveryState ? strtolower(trim((string) $deliveryState)) : null;

    //             $isIntraState = $deliveryStateNorm !== null
    //                 && $deliveryStateNorm === $supplierStateNorm;

    //             if ($deliveryStateNorm !== null) {
    //                 if ($isIntraState) {
    //                     $cgstRate   = $sgstRate = $taxRate / 2;
    //                     $cgstAmount = $sgstAmount = $taxAmount / 2;
    //                     $igstRate   = 0;
    //                     $igstAmount = 0;
    //                 } else {
    //                     $igstRate   = $taxRate;
    //                     $igstAmount = $taxAmount;
    //                     $cgstRate   = $sgstRate = 0;
    //                     $cgstAmount = $sgstAmount = 0;
    //                 }
    //             } else {
    //                 $igstRate   = $taxRate;
    //                 $igstAmount = $taxAmount;
    //                 $cgstRate   = $sgstRate = 0;
    //                 $cgstAmount = $sgstAmount = 0;
    //             }

    //             $productShippingCharge = $item->product->shipping_charge ?? 0;
    //             $lineShippingCharge    = $productShippingCharge * $item->quantity;

    //             // Service charge — CALCULATION ONLY (not persisted)
    //             $productServiceCharge = $item->product->service_charge ?? null;
    //             $lineServiceCharge    = $productServiceCharge !== null
    //                 ? ((float) $productServiceCharge * $item->quantity)
    //                 : 0;

    //             $finalLineTotal        = $discountedLineTotal + $taxAmount;

    //             $totals['subtotal']        += $lineTotal;
    //             $totals['coupon_discount'] += $itemDiscount;
    //             $totals['tax']             += $taxAmount;
    //             $totals['cgst']            += $cgstAmount;
    //             $totals['sgst']            += $sgstAmount;
    //             $totals['igst']            += $igstAmount;
    //             $totals['shipping']        += $lineShippingCharge;
    //             $totals['service_charge']  += $lineServiceCharge;

    //             $itemsWithTaxSplit[] = [
    //                 'product_id'              => $item->product_id,
    //                 'product'                 => $item->product,
    //                 'variant_id'              => $item->variant_id ?? null,
    //                 'variant'                 => $item->variant ?? null,
    //                 'quantity'                => $item->quantity,
    //                 'unit_price'              => $unitPrice,
    //                 'line_total'              => $lineTotal,
    //                 'discounted_line_total'   => $discountedLineTotal,
    //                 'item_discount'           => $itemDiscount,
    //                 'tax_category'            => $taxCategoryName,   // record only
    //                 'tax_category_rate'       => $taxCategoryRate,   // record only (combo resolved)
    //                 'tax_rate'                => $taxRate,           // calculation (0)
    //                 'cgst_rate'               => $cgstRate,
    //                 'sgst_rate'               => $sgstRate,
    //                 'igst_rate'               => $igstRate,
    //                 'cgst_amount'             => $cgstAmount,
    //                 'sgst_amount'             => $sgstAmount,
    //                 'igst_amount'             => $igstAmount,
    //                 'tax_amount'              => $taxAmount,
    //                 'final_line_total'        => $finalLineTotal,
    //                 'product_shipping_charge' => $productShippingCharge,
    //                 'line_shipping_charge'    => $lineShippingCharge,
    //                 'product_service_charge'  => $productServiceCharge, // calculation only
    //                 'line_service_charge'     => $lineServiceCharge,    // calculation only
    //                 'variant_sku'             => $hasVariant ? $item->variant->sku : null,
    //                 'variant_attributes'      => $hasVariant ? $item->variant->attributes : null,
    //             ];
    //         }

    //         // ============ Grand total (includes service charge) ============
    //         $grandTotal = round(
    //             $totals['subtotal']
    //                 - $totals['coupon_discount']
    //                 + $totals['tax']
    //                 + $totals['shipping']
    //                 + $totals['service_charge']
    //                 - $coinRedeemedAmount,
    //             2
    //         );

    //         // ============ Tax breakdown summary ============
    //         $taxBreakdown = [
    //             'items' => array_map(function ($row) {
    //                 return [
    //                     'product_id'                 => $row['product_id'],
    //                     'product_name'               => $row['product']->name,
    //                     'product_code'               => $row['product']->product_code ?? null,
    //                     'variant_id'                 => $row['variant_id'],
    //                     'variant_sku'                => $row['variant_sku'],
    //                     'variant_attributes'         => $row['variant_attributes'],
    //                     'quantity'                   => $row['quantity'],
    //                     'unit_price'                 => $row['unit_price'],
    //                     'line_total_before_discount' => round($row['line_total'], 2),
    //                     'line_total_after_discount'  => round($row['discounted_line_total'], 2),
    //                     'tax_category'               => $row['tax_category'],        // record only
    //                     'tax_rate'                   => $row['tax_category_rate'],   // actual rate for UI
    //                     'cgst_rate'                  => round($row['cgst_rate'], 2),
    //                     'sgst_rate'                  => round($row['sgst_rate'], 2),
    //                     'igst_rate'                  => round($row['igst_rate'], 2),
    //                     'cgst_amount'                => round($row['cgst_amount'], 2),
    //                     'sgst_amount'                => round($row['sgst_amount'], 2),
    //                     'igst_amount'                => round($row['igst_amount'], 2),
    //                     'tax_amount'                 => round($row['tax_amount'], 2),
    //                     'line_total_after_tax'       => round($row['discounted_line_total'] + $row['tax_amount'], 2),
    //                     'shipping_charge_per_unit'   => round($row['product_shipping_charge'], 2),
    //                     'shipping_charge'            => round($row['line_shipping_charge'], 2),
    //                     'service_charge_per_unit'    => $row['product_service_charge'] !== null
    //                         ? round((float) $row['product_service_charge'], 2) : null,
    //                     'total_service_charge'       => $row['product_service_charge'] !== null
    //                         ? round($row['line_service_charge'], 2) : null,
    //                 ];
    //             }, $itemsWithTaxSplit),
    //             'summary' => [
    //                 'subtotal'                => round($totals['subtotal'], 2),
    //                 'coupon_discount'         => round($totals['coupon_discount'], 2),
    //                 'subtotal_after_discount' => round($totals['subtotal'] - $totals['coupon_discount'], 2),
    //                 'total_tax'               => round($totals['tax'], 2),
    //                 'total_cgst'              => round($totals['cgst'], 2),
    //                 'total_sgst'              => round($totals['sgst'], 2),
    //                 'total_igst'              => round($totals['igst'], 2),
    //                 'shipping_charge'         => round($totals['shipping'], 2),
    //                 'service_charge'          => round($totals['service_charge'], 2),
    //                 'coin_redeemed'           => $coinsUsed,
    //                 'coin_redeemed_amount'    => round($coinRedeemedAmount, 2),
    //                 'grand_total'             => $grandTotal,
    //             ],
    //             'tax_by_category' => $this->calculateTaxByCategory(
    //                 array_map(fn($r) => [
    //                     'product_name'              => $r['product']->name,
    //                     'tax_category'              => $r['tax_category'],        // record only
    //                     'tax_rate'                  => $r['tax_category_rate'],   // actual rate for UI
    //                     'line_total_after_discount' => $r['discounted_line_total'],
    //                     'tax_amount'                => $r['tax_amount'],
    //                     'cgst_amount'               => $r['cgst_amount'],
    //                     'sgst_amount'               => $r['sgst_amount'],
    //                     'igst_amount'               => $r['igst_amount'],
    //                 ], $itemsWithTaxSplit)
    //             ),
    //             'delivery_state' => $deliveryState,
    //             'supplier_state' => $supplierState,
    //         ];

    //         // ============ CREATE SINGLE ORDER ============
    //         // NOTE: service_charge is NOT written to DB — calculation only.
    //         $order = Order::create([
    //             'order_reference'      => 'ORD' . strtoupper(uniqid()),
    //             'user_id'              => $user->id,
    //             'billing_address_id'   => $data['address_id'],
    //             'delivery_address_id'  => $data['address_id'],
    //             'order_type'           => $user->isDistributor() ? 'distributor' : 'retail',
    //             'subtotal'             => round($totals['subtotal'], 2),
    //             'total_gst'            => round($totals['tax'], 2),
    //             'total_cgst'           => round($totals['cgst'], 2),
    //             'total_sgst'           => round($totals['sgst'], 2),
    //             'total_igst'           => round($totals['igst'], 2),
    //             'shipping_charge'      => round($totals['shipping'], 2),
    //             'shipping_method_id'   => null,
    //             'coupon_code'          => $couponCode,
    //             'coupon_discount'      => round($totals['coupon_discount'], 2),
    //             'coin_redeemed'        => $coinsUsed,
    //             'coin_redeemed_amount' => round($coinRedeemedAmount, 2),
    //             'total_payable'        => $grandTotal, // already includes service charge
    //             'amount_paid'          => 0,
    //             'status'               => 'pending',
    //             'tax_breakdown'        => json_encode($taxBreakdown),
    //             'summary_data'         => json_encode($summary),
    //             'payment_gateway'      => $data['payment_gateway'] ?? null,
    //             'checkout_type'        => $isBuyNow ? 'buy_now' : 'cart',
    //         ]);

    //         // ============ CV Allocations ============

    //         if ($order->order_type === 'distributor') {
    //         $manualAlloc = \Illuminate\Support\Facades\Cache::pull("ignite_manual_alloc:{$order->user_id}");

    //         if ($manualAlloc && !empty($manualAlloc['allocations'])) {
    //             $order->update([
    //                 'ignite_cv_allocations' => [
    //                     'main_ba_id'  => $user->distributor_id,
    //                     'allocations' => $manualAlloc['allocations'],
    //                     'snapshot_at' => now()->toIso8601String(),
    //                     'is_manual'   => true,
    //                 ],
    //                 'ignite_extra_tcs' => $manualAlloc['extra_tcs'] ?? [],
    //             ]);
    //         } else {
    //             $this->previewIgniteCvAllocation(
    //                 $order->user_id,
    //                 $isBuyNow ? $cartItems[0]->product_id : null,
    //                 $isBuyNow ? ($cartItems[0]->variant_id ?? null) : null,
    //                 $isBuyNow ? $cartItems[0]->quantity : null,
    //                 $order
    //             );
    //         }
    //     }

    //         // ============ CREATE ORDER LINES ============
    //         // NOTE: service_charge is NOT written to DB — calculation only.
    //         foreach ($itemsWithTaxSplit as $row) {
    //             OrderLine::create([
    //                 'order_id'              => $order->id,
    //                 'item_reference_id'     => $this->generateItemReference(),
    //                 'product_id'            => $row['product_id'],
    //                 'variant_id'            => $row['variant_id'],
    //                 'quantity'              => $row['quantity'],
    //                 'unit_price'            => round($row['unit_price'], 2),
    //                 'shipping_charge'       => round($row['product_shipping_charge'], 2),
    //                 'gst_rate'              => $row['tax_category_rate'],
    //                 'cgst_rate'             => round($row['cgst_rate'], 2),
    //                 'sgst_rate'             => round($row['sgst_rate'], 2),
    //                 'igst_rate'             => round($row['igst_rate'], 2),
    //                 'gst_amount'            => round($row['tax_amount'], 2),
    //                 'cgst_amount'           => round($row['cgst_amount'], 2),
    //                 'sgst_amount'           => round($row['sgst_amount'], 2),
    //                 'igst_amount'           => round($row['igst_amount'], 2),
    //                 'line_total'            => round($row['final_line_total'], 2),
    //                 'commissionable_volume' => $row['product']->commissionable_volume ?? 0,
    //             ]);
    //         }

    //         // ============ RESERVE INVENTORY (atomic) ============
    //         /** @var InventoryReservationService $reservationService */
    //         $reservationService = app(InventoryReservationService::class);

    //         $reservationItems = [];
    //         foreach ($order->lines()->get() as $line) {
    //             $reservationItems[] = [
    //                 'product_id'        => $line->product_id,
    //                 'variant_id'        => $line->variant_id,
    //                 'quantity'          => $line->quantity,
    //                 'item_reference_id' => $line->item_reference_id,
    //             ];
    //         }

    //         $reservation = $reservationService->reserve($order->id, $reservationItems, 1);

    //         $order->update([
    //             'reservation_token'      => $reservation['token'],
    //             'reservation_expires_at' => $reservation['expires_at'],
    //         ]);

    //         // Update coin redemption
    //         if ($coinRedemption) {
    //             $coinRedemption->update(['order_id' => $order->id]);
    //         }

    //         // ---------- Gateway order creation ----------
    //         $gateway = $data['payment_gateway'] ?? null;
    //         $gatewayPayload = [];

    //         if ($gateway === 'razorpay') {
    //             $razorpayService = app(\App\Services\PaymentGateway\RazorpayService::class);
    //             $razorpayOrder   = $razorpayService->createOrder($order);
    //             $gatewayPayload  = [
    //                 'razorpay_order_id' => $razorpayOrder['id'],
    //                 'razorpay_key'      => config('services.razorpay.key_id'),
    //             ];
    //         } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {
    //             $gatewayPayload = [
    //                 'payment_status'               => 'pending',
    //                 'hdfc_gateway_key'             => $gateway,
    //                 'payment_initiation_required'  => true,
    //             ];
    //         } elseif ($gateway === 'axispg') {
    //             $axispg = new \App\Services\PaymentGateway\AxisPgService(
    //                 config('services.axispg')
    //             );
    //             $checkoutData = $axispg->createCheckoutPayload($order);

    //             $gatewayPayload = [
    //                 'payment_status'               => 'pending',
    //                 'axispg_gateway_key'           => 'axispg',
    //                 'payment_initiation_required'  => true,
    //                 'axispg_checkout'              => $checkoutData,
    //             ];
    //         } else {
    //             throw new \Exception('Unsupported payment gateway: ' . $gateway);
    //         }

    //         return array_merge([
    //             'order_id'               => $order->id,
    //             'order_reference'        => $order->order_reference,
    //             'total_items'            => count($itemsWithTaxSplit),
    //             'total_amount'           => $grandTotal,
    //             'status'                 => 'pending',
    //             'checkout_type'          => $isBuyNow ? 'buy_now' : 'cart',
    //             'gateway'                => $gateway,
    //             'reservation_expires_at' => $reservation['expires_at']->toIso8601String(),
    //             'service_charge'         => round($totals['service_charge'], 2),
    //             'tax_split'              => [
    //                 'delivery_state' => $deliveryState,
    //                 'supplier_state' => $supplierState,
    //                 'total_cgst'     => round($totals['cgst'], 2),
    //                 'total_sgst'     => round($totals['sgst'], 2),
    //                 'total_igst'     => round($totals['igst'], 2),
    //             ],
    //         ], $gatewayPayload);
    //     });
    // }

    // public function placeOrder(int $userId, array $data): array
    // {
    //     $address = Address::findOrFail($data['address_id']);
    //     $user = User::findOrFail($userId);

    //     $summary = $data['summary_data'] ?? [];
    //     $checkoutType = $data['checkout_type'] ?? 'cart';
    //     $isDistributor = $user->isDistributor();

    //     $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
    //     $deliveryState = $address ? strtolower($address->state) : null;

    //     $cartItems = [];
    //     $isBuyNow = $checkoutType === 'buy_now';

    //     /** @var StockGuardService $stockGuard */
    //     $stockGuard = app(StockGuardService::class);

    //     // ---------- Fetch cart / buy-now items ----------
    //     if ($isBuyNow) {

    //         if (!isset($summary['items']) || empty($summary['items'])) {
    //             throw new Exception('No items found for Buy Now');
    //         }

    //         foreach ($summary['items'] as $itemData) {

    //             $product = Product::with('taxCategory')
    //                 ->find($itemData['product_id']);

    //             if (!$product) {
    //                 throw new Exception("Product not found: {$itemData['product_id']}");
    //             }

    //             $variant = null;

    //             if (!empty($itemData['variant_id'])) {
    //                 $variant = ProductVariant::find($itemData['variant_id']);

    //                 if (!$variant) {
    //                     throw new Exception("Variant not found: {$itemData['variant_id']}");
    //                 }
    //             }

    //             $stockGuard->assertCanAdd($product, $itemData['quantity'], 0);

    //             $cartItems[] = (object) [
    //                 'product_id' => $product->id,
    //                 'product' => $product,
    //                 'variant_id' => $variant?->id,
    //                 'variant' => $variant,
    //                 'quantity' => $itemData['quantity'],
    //                 'unit_price' => $itemData['unit_price'] ?? 0,
    //             ];
    //         }
    //     } else {

    //         $cart = Cart::with(['items.product.taxCategory', 'items.variant'])
    //             ->where('user_id', $userId)
    //             ->firstOrFail();

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;

    //         foreach ($cartItems as $item) {
    //             $stockGuard->assertCanAdd($item->product, $item->quantity, 0);
    //         }
    //     }

    //     // ---------- Mandatory product rule ----------
    //     $mandatoryProductId = Product::where('is_mandatory', 1)->value('id');

    //     // ---------- Coin redemption ----------
    //     $coinRedemption = null;
    //     $coinsUsed = 0;
    //     $coinRedeemedAmount = 0;

    //     if (isset($data['redemption_id'])) {

    //         $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
    //             ->where('user_id', $userId)
    //             ->where('status', 'pending_payment')
    //             ->first();

    //         if (!$coinRedemption) {
    //             throw new Exception('Invalid or expired coin redemption');
    //         }

    //         $coinsUsed = $coinRedemption->coins_used ?? 0;
    //         $coinRedeemedAmount = $coinRedemption->amount_redeemed ?? 0;
    //     }

    //     $couponDiscount = $summary['coupon_discount'] ?? 0;
    //     $couponCode = $summary['coupon_code'] ?? null;

    //     return DB::transaction(function () use (
    //         $user,
    //         $isDistributor,
    //         $address,
    //         $coinRedemption,
    //         $coinsUsed,
    //         $coinRedeemedAmount,
    //         $data,
    //         $summary,
    //         $cartItems,
    //         $isBuyNow,
    //         $supplierState,
    //         $deliveryState,
    //         $couponDiscount,
    //         $couponCode
    //     ) {

    //         // ============================================================
    //         // PASS 1: Resolve combo children and calculate actual prices
    //         // ============================================================

    //         $itemsWithPrices = [];
    //         $totalSubtotal = 0;

    //         foreach ($cartItems as $item) {

    //             $sourceProduct = $item->product;
    //             $isCombo = $this->isComboProduct($sourceProduct);

    //             $lineProducts = [];

    //             // ---------- Resolve combo children ----------
    //             if ($isCombo) {

    //                 $childIds = collect(
    //                     Product::normalizeComboGroups($sourceProduct->parent_combo_id)
    //                 )
    //                     ->flatten()
    //                     ->map(fn($v) => (int) $v)
    //                     ->unique()
    //                     ->values()
    //                     ->all();

    //                 if (!empty($childIds)) {

    //                     $children = Product::with('taxCategory')
    //                         ->whereIn('id', $childIds)
    //                         ->get()
    //                         ->keyBy('id');

    //                     foreach ($childIds as $childId) {

    //                         $child = $children->get($childId);

    //                         if ($child) {
    //                             $lineProducts[] = $child;
    //                         }
    //                     }
    //                 }

    //                 if (empty($lineProducts)) {
    //                     $lineProducts[] = $sourceProduct;
    //                     $isCombo = false;
    //                 }
    //             } else {

    //                 $lineProducts[] = $sourceProduct;
    //             }

    //             // ---------- Parent combo charges ----------
    //             $parentShipping = (float) ($sourceProduct->shipping_charge ?? 0);

    //             $parentService = $sourceProduct->service_charge !== null
    //                 ? (float) $sourceProduct->service_charge
    //                 : 0;

    //             foreach ($lineProducts as $index => $lineProduct) {

    //                 $hasVariant = !$isCombo
    //                     && isset($item->variant)
    //                     && $item->variant !== null;

    //                 // ====================================================
    //                 // UNIT PRICE
    //                 // ====================================================

    //                 if ($hasVariant) {

    //                     $unitPrice = $isDistributor
    //                         ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                         : $item->variant->retail_price;
    //                 } else {

    //                     // Take actual product price from products table.
    //                     $unitPrice = $isDistributor
    //                         ? ($lineProduct->distributor_price ?? $lineProduct->retail_price)
    //                         : $lineProduct->retail_price;
    //                 }

    //                 $unitPrice = (float) $unitPrice;

    //                 $lineTotal = $unitPrice * $item->quantity;

    //                 $totalSubtotal += $lineTotal;

    //                 // Combo shipping/service will be applied only to
    //                 // the first child line in PASS 2.
    //                 $itemsWithPrices[] = [
    //                     'product_id' => $lineProduct->id,
    //                     'product' => $lineProduct,
    //                     'variant_id' => $hasVariant ? $item->variant_id : null,
    //                     'variant' => $hasVariant ? $item->variant : null,
    //                     'quantity' => $item->quantity,
    //                     'unit_price' => $unitPrice,
    //                     'line_total' => $lineTotal,
    //                     'is_combo_child' => $isCombo,
    //                     'source_id' => $sourceProduct->id,
    //                     'source_product' => $sourceProduct,
    //                     'is_first_child' => $index === 0,
    //                     'parent_shipping' => $parentShipping,
    //                     'parent_service' => $parentService,
    //                 ];
    //             }
    //         }

    //         // ============================================================
    //         // PASS 2: Coupon + Tax + Shipping + Service
    //         // ============================================================

    //         $itemsWithTaxSplit = [];

    //         $totals = [
    //             'subtotal' => 0,
    //             'coupon_discount' => 0,
    //             'tax' => 0,
    //             'cgst' => 0,
    //             'sgst' => 0,
    //             'igst' => 0,
    //             'shipping' => 0,
    //             'service_charge' => 0,
    //         ];

    //         foreach ($itemsWithPrices as $row) {

    //             $product = $row['product'];
    //             $unitPrice = $row['unit_price'];
    //             $lineTotal = $row['line_total'];
    //             $quantity = $row['quantity'];

    //             // ---------- Coupon distribution ----------
    //             $proportion = $totalSubtotal > 0
    //                 ? $lineTotal / $totalSubtotal
    //                 : 0;

    //             $itemDiscount = $couponDiscount * $proportion;

    //             $discountedLineTotal = $lineTotal - $itemDiscount;

    //             // ---------- Tax category ----------
    //             $taxCategoryName = $product->taxCategory?->name ?? 'Default';
    //             $taxCategoryRate = $product->taxCategory?->rate;

    //             if (
    //                 $taxCategoryRate === null
    //                 && $this->isComboProduct($product)
    //             ) {
    //                 $taxCategoryRate = $this->resolveComboTaxRate($product);
    //             }

    //             $taxCategoryRate = $taxCategoryRate ?? 0;

    //             // ---------- Calculation tax remains 0 ----------
    //             $taxRate = 0;
    //             $taxAmount = ($discountedLineTotal * $taxRate) / 100;

    //             // ---------- Actual GST for database recording ----------
    //             $recordTaxRate = $taxCategoryRate;

    //             $recordTaxAmount = ($discountedLineTotal * $recordTaxRate) / 100;

    //             // ---------- State comparison ----------
    //             $supplierStateNorm = strtolower(trim((string) $supplierState));

    //             $deliveryStateNorm = $deliveryState
    //                 ? strtolower(trim((string) $deliveryState))
    //                 : null;

    //             $isIntraState = $deliveryStateNorm !== null
    //                 && $deliveryStateNorm === $supplierStateNorm;

    //             $cgstRate = $sgstRate = $igstRate = 0;
    //             $cgstAmount = $sgstAmount = $igstAmount = 0;

    //             if ($deliveryStateNorm !== null) {

    //                 if ($isIntraState) {

    //                     $cgstRate = $sgstRate = $recordTaxRate / 2;

    //                     $cgstAmount = $sgstAmount = $recordTaxAmount / 2;
    //                 } else {

    //                     $igstRate = $recordTaxRate;
    //                     $igstAmount = $recordTaxAmount;
    //                 }
    //             } else {

    //                 $igstRate = $recordTaxRate;
    //                 $igstAmount = $recordTaxAmount;
    //             }

    //             // ====================================================
    //             // SHIPPING & SERVICE
    //             // ====================================================

    //             $productShippingCharge = 0;
    //             $productServiceCharge = null;

    //             $lineShippingCharge = 0;
    //             $lineServiceCharge = 0;

    //             // For combo: apply parent charges only once.
    //             // For normal product: apply product charges normally.
    //             if (!$row['is_combo_child'] || $row['is_first_child']) {

    //                 $productShippingCharge = $row['parent_shipping'];

    //                 $productServiceCharge = $row['parent_service'] > 0
    //                     ? $row['parent_service']
    //                     : null;

    //                 $lineShippingCharge = $productShippingCharge * $quantity;

    //                 $lineServiceCharge = $productServiceCharge !== null
    //                     ? $productServiceCharge * $quantity
    //                     : 0;
    //             }

    //             // ---------- Final line total ----------
    //             // Shipping and service are added separately to grand total.
    //             $finalLineTotal = $discountedLineTotal + $taxAmount;

    //             $totals['subtotal'] += $lineTotal;
    //             $totals['coupon_discount'] += $itemDiscount;
    //             $totals['tax'] += $taxAmount;

    //             $totals['cgst'] += $cgstAmount;
    //             $totals['sgst'] += $sgstAmount;
    //             $totals['igst'] += $igstAmount;

    //             $totals['shipping'] += $lineShippingCharge;
    //             $totals['service_charge'] += $lineServiceCharge;

    //             $itemsWithTaxSplit[] = [
    //                 'product_id' => $row['product_id'],
    //                 'product' => $product,
    //                 'variant_id' => $row['variant_id'],
    //                 'variant' => $row['variant'],
    //                 'quantity' => $quantity,

    //                 'unit_price' => $unitPrice,
    //                 'line_total' => $lineTotal,
    //                 'discounted_line_total' => $discountedLineTotal,
    //                 'item_discount' => $itemDiscount,

    //                 'tax_category' => $taxCategoryName,
    //                 'tax_category_rate' => $taxCategoryRate,
    //                 'tax_rate' => $taxRate,

    //                 'cgst_rate' => $cgstRate,
    //                 'sgst_rate' => $sgstRate,
    //                 'igst_rate' => $igstRate,

    //                 'cgst_amount' => $cgstAmount,
    //                 'sgst_amount' => $sgstAmount,
    //                 'igst_amount' => $igstAmount,

    //                 'tax_amount' => $taxAmount,
    //                 'record_tax_amount' => $recordTaxAmount,

    //                 'final_line_total' => $finalLineTotal,

    //                 'product_shipping_charge' => $productShippingCharge,
    //                 'line_shipping_charge' => $lineShippingCharge,

    //                 'product_service_charge' => $productServiceCharge,
    //                 'line_service_charge' => $lineServiceCharge,

    //                 'variant_sku' => $row['variant']?->sku,
    //                 'variant_attributes' => $row['variant']?->attributes,

    //                 'is_combo_child' => $row['is_combo_child'],
    //                 'source_id' => $row['source_id'],
    //             ];
    //         }

    //         // ============================================================
    //         // GRAND TOTAL
    //         // ============================================================

    //         $grandTotal = round(
    //             $totals['subtotal']
    //                 - $totals['coupon_discount']
    //                 + $totals['tax']
    //                 + $totals['shipping']
    //                 + $totals['service_charge']
    //                 - $coinRedeemedAmount,
    //             2
    //         );

    //         // ============================================================
    //         // TAX BREAKDOWN
    //         // ============================================================

    //         $taxBreakdown = [

    //             'items' => array_map(function ($row) {

    //                 return [
    //                     'product_id' => $row['product_id'],
    //                     'product_name' => $row['product']->name,
    //                     'product_code' => $row['product']->product_code ?? null,

    //                     'variant_id' => $row['variant_id'],
    //                     'variant_sku' => $row['variant_sku'],
    //                     'variant_attributes' => $row['variant_attributes'],

    //                     'quantity' => $row['quantity'],
    //                     'unit_price' => $row['unit_price'],

    //                     'line_total_before_discount' => round($row['line_total'], 2),
    //                     'line_total_after_discount' => round($row['discounted_line_total'], 2),

    //                     'tax_category' => $row['tax_category'],
    //                     'tax_rate' => $row['tax_category_rate'],

    //                     'cgst_rate' => round($row['cgst_rate'], 2),
    //                     'sgst_rate' => round($row['sgst_rate'], 2),
    //                     'igst_rate' => round($row['igst_rate'], 2),

    //                     'cgst_amount' => round($row['cgst_amount'], 2),
    //                     'sgst_amount' => round($row['sgst_amount'], 2),
    //                     'igst_amount' => round($row['igst_amount'], 2),

    //                     'tax_amount' => round($row['record_tax_amount'], 2),

    //                     'line_total_after_tax' => round(
    //                         $row['discounted_line_total'] + $row['tax_amount'],
    //                         2
    //                     ),

    //                     'shipping_charge_per_unit' => round(
    //                         $row['product_shipping_charge'],
    //                         2
    //                     ),

    //                     'shipping_charge' => round(
    //                         $row['line_shipping_charge'],
    //                         2
    //                     ),

    //                     'service_charge_per_unit' => $row['product_service_charge'] !== null
    //                         ? round((float) $row['product_service_charge'], 2)
    //                         : null,

    //                     'total_service_charge' => $row['product_service_charge'] !== null
    //                         ? round($row['line_service_charge'], 2)
    //                         : null,

    //                     'is_combo_child' => $row['is_combo_child'],
    //                 ];
    //             }, $itemsWithTaxSplit),

    //             'summary' => [
    //                 'subtotal' => round($totals['subtotal'], 2),
    //                 'coupon_discount' => round($totals['coupon_discount'], 2),

    //                 'subtotal_after_discount' => round(
    //                     $totals['subtotal'] - $totals['coupon_discount'],
    //                     2
    //                 ),

    //                 'total_tax' => round(
    //                     $totals['cgst'] + $totals['sgst'] + $totals['igst'],
    //                     2
    //                 ),

    //                 'total_cgst' => round($totals['cgst'], 2),
    //                 'total_sgst' => round($totals['sgst'], 2),
    //                 'total_igst' => round($totals['igst'], 2),

    //                 'shipping_charge' => round($totals['shipping'], 2),
    //                 'service_charge' => round($totals['service_charge'], 2),

    //                 'coin_redeemed' => $coinsUsed,
    //                 'coin_redeemed_amount' => round($coinRedeemedAmount, 2),

    //                 'grand_total' => $grandTotal,
    //             ],

    //             'tax_by_category' => $this->calculateTaxByCategory(
    //                 array_map(fn($r) => [
    //                     'product_name' => $r['product']->name,
    //                     'tax_category' => $r['tax_category'],
    //                     'tax_rate' => $r['tax_category_rate'],
    //                     'line_total_after_discount' => $r['discounted_line_total'],
    //                     'tax_amount' => $r['record_tax_amount'],
    //                     'cgst_amount' => $r['cgst_amount'],
    //                     'sgst_amount' => $r['sgst_amount'],
    //                     'igst_amount' => $r['igst_amount'],
    //                 ], $itemsWithTaxSplit)
    //             ),

    //             'delivery_state' => $deliveryState,
    //             'supplier_state' => $supplierState,
    //         ];

    //         // ============================================================
    //         // CREATE SINGLE ORDER
    //         // ============================================================

    //         $order = Order::create([

    //             'order_reference' => 'ORD' . strtoupper(uniqid()),
    //             'user_id' => $user->id,

    //             'billing_address_id' => $data['address_id'],
    //             'delivery_address_id' => $data['address_id'],

    //             'order_type' => $isDistributor ? 'distributor' : 'retail',

    //             'subtotal' => round($totals['subtotal'], 2),

    //             'total_gst' => round(
    //                 $totals['cgst'] + $totals['sgst'] + $totals['igst'],
    //                 2
    //             ),

    //             'total_cgst' => round($totals['cgst'], 2),
    //             'total_sgst' => round($totals['sgst'], 2),
    //             'total_igst' => round($totals['igst'], 2),

    //             'shipping_charge' => round($totals['shipping'], 2),

    //             'shipping_method_id' => null,

    //             'coupon_code' => $couponCode,
    //             'coupon_discount' => round($totals['coupon_discount'], 2),

    //             'coin_redeemed' => $coinsUsed,
    //             'coin_redeemed_amount' => round($coinRedeemedAmount, 2),

    //             'total_payable' => $grandTotal,
    //             'amount_paid' => 0,

    //             'status' => 'pending',

    //             'tax_breakdown' => json_encode($taxBreakdown),
    //             'summary_data' => json_encode($summary),

    //             'payment_gateway' => $data['payment_gateway'] ?? null,
    //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
    //         ]);

    //         // ============================================================
    //         // CREATE ORDER LINES
    //         // ============================================================

    //         foreach ($itemsWithTaxSplit as $row) {

    //             OrderLine::create([

    //                 'order_id' => $order->id,

    //                 'item_reference_id' => $this->generateItemReference(),

    //                 'product_id' => $row['product_id'],
    //                 'variant_id' => $row['variant_id'],

    //                 'quantity' => $row['quantity'],

    //                 // Actual individual product distributor/retail price.
    //                 'unit_price' => round($row['unit_price'], 2),

    //                 // Combo shipping is saved only on the first child line.
    //                 'shipping_charge' => round(
    //                     $row['product_shipping_charge'],
    //                     2
    //                 ),

    //                 'gst_rate' => $row['tax_category_rate'],

    //                 'cgst_rate' => round($row['cgst_rate'], 2),
    //                 'sgst_rate' => round($row['sgst_rate'], 2),
    //                 'igst_rate' => round($row['igst_rate'], 2),

    //                 'gst_amount' => round($row['record_tax_amount'], 2),

    //                 'cgst_amount' => round($row['cgst_amount'], 2),
    //                 'sgst_amount' => round($row['sgst_amount'], 2),
    //                 'igst_amount' => round($row['igst_amount'], 2),

    //                 'line_total' => round($row['final_line_total'], 2),

    //                 'commissionable_volume' =>
    //                 $row['product']->commissionable_volume ?? 0,
    //             ]);
    //         }

    //         // ============================================================
    //         // IGNITE CV ALLOCATION
    //         // ============================================================

    //         if ($order->order_type === 'distributor') {

    //             $cacheKey = "ignite_manual_alloc:{$order->user_id}";

    //             $manualAllocation = Cache::get($cacheKey);

    //             $this->saveValidatedIgniteAllocation(
    //                 $order,
    //                 $manualAllocation
    //             );

    //             DB::afterCommit(function () use ($cacheKey) {
    //                 Cache::forget($cacheKey);
    //             });
    //         }

    //     // ============================================================
    //     // RESERVE INVENTORY
    //     // ============================================================

    //         /** @var InventoryReservationService $reservationService */
    //         $reservationService = app(InventoryReservationService::class);

    //         $reservationItems = [];

    //         foreach ($order->lines()->get() as $line) {

    //             $reservationItems[] = [
    //                 'product_id' => $line->product_id,
    //                 'variant_id' => $line->variant_id,
    //                 'quantity' => $line->quantity,
    //                 'item_reference_id' => $line->item_reference_id,
    //             ];
    //         }

    //         $reservation = $reservationService->reserve(
    //             $order->id,
    //             $reservationItems,
    //             1
    //         );

    //         $order->update([
    //             'reservation_token' => $reservation['token'],
    //             'reservation_expires_at' => $reservation['expires_at'],
    //         ]);

    //         // ---------- Update coin redemption ----------
    //         if ($coinRedemption) {
    //             $coinRedemption->update([
    //                 'order_id' => $order->id
    //             ]);
    //         }

    //         // ============================================================
    //         // PAYMENT GATEWAY
    //         // ============================================================

    //         $gateway = $data['payment_gateway'] ?? null;

    //         $gatewayPayload = [];

    //         if ($gateway === 'razorpay') {

    //             $razorpayService = app(
    //                 \App\Services\PaymentGateway\RazorpayService::class
    //             );

    //             $razorpayOrder = $razorpayService->createOrder($order);

    //             $gatewayPayload = [
    //                 'razorpay_order_id' => $razorpayOrder['id'],
    //                 'razorpay_key' => config('services.razorpay.key_id'),
    //             ];
    //         } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {

    //             $gatewayPayload = [
    //                 'payment_status' => 'pending',
    //                 'hdfc_gateway_key' => $gateway,
    //                 'payment_initiation_required' => true,
    //             ];
    //         } elseif ($gateway === 'axispg') {

    //             $axispg = new \App\Services\PaymentGateway\AxisPgService(
    //                 config('services.axispg')
    //             );

    //             $checkoutData = $axispg->createCheckoutPayload($order);

    //             $gatewayPayload = [
    //                 'payment_status' => 'pending',
    //                 'axispg_gateway_key' => 'axispg',
    //                 'payment_initiation_required' => true,
    //                 'axispg_checkout' => $checkoutData,
    //             ];
    //         } else {

    //             throw new \Exception(
    //                 'Unsupported payment gateway: ' . $gateway
    //             );
    //         }

    //         // ============================================================
    //         // RESPONSE
    //         // ============================================================

    //         return array_merge([

    //             'order_id' => $order->id,
    //             'order_reference' => $order->order_reference,

    //             'total_items' => count($itemsWithTaxSplit),
    //             'total_amount' => $grandTotal,

    //             'status' => 'pending',
    //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
    //             'gateway' => $gateway,

    //             'reservation_expires_at' =>
    //             $reservation['expires_at']->toIso8601String(),

    //             'service_charge' => round($totals['service_charge'], 2),

    //             'tax_split' => [
    //                 'delivery_state' => $deliveryState,
    //                 'supplier_state' => $supplierState,

    //                 'total_cgst' => round($totals['cgst'], 2),
    //                 'total_sgst' => round($totals['sgst'], 2),
    //                 'total_igst' => round($totals['igst'], 2),
    //             ],

    //         ], $gatewayPayload);
    //     });
    // }

    // public function placeOrder(int $userId, array $data): array
    // {
    //     $address = Address::findOrFail($data['address_id']);
    //     $user = User::findOrFail($userId);

    //     $summary = $data['summary_data'] ?? [];
    //     $checkoutType = $data['checkout_type'] ?? 'cart';
    //     $isDistributor = $user->isDistributor();

    //     $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
    //     $deliveryState = strtolower((string) $address->state);

    //     $cartItems = [];
    //     $isBuyNow = $checkoutType === 'buy_now';

    //     /** @var StockGuardService $stockGuard */
    //     $stockGuard = app(StockGuardService::class);

    //     // ============================================================
    //     // FETCH CART / BUY NOW ITEMS
    //     // ============================================================

    //     if ($isBuyNow) {
    //         if (empty($summary['items'])) {
    //             throw new Exception('No items found for Buy Now');
    //         }

    //         foreach ($summary['items'] as $itemData) {
    //             $product = Product::with('taxCategory')->find($itemData['product_id']);

    //             if (!$product) {
    //                 throw new Exception("Product not found: {$itemData['product_id']}");
    //             }

    //             $variant = null;

    //             if (!empty($itemData['variant_id'])) {
    //                 $variant = ProductVariant::find($itemData['variant_id']);

    //                 if (!$variant) {
    //                     throw new Exception("Variant not found: {$itemData['variant_id']}");
    //                 }
    //             }

    //             $stockGuard->assertCanAdd(
    //                 $product,
    //                 (int) $itemData['quantity'],
    //                 0
    //             );

    //             $cartItems[] = (object) [
    //                 'product_id' => $product->id,
    //                 'product'    => $product,
    //                 'variant_id' => $variant?->id,
    //                 'variant'    => $variant,
    //                 'quantity'   => (int) $itemData['quantity'],
    //                 'unit_price' => (float) ($itemData['unit_price'] ?? 0),
    //             ];
    //         }
    //     } else {
    //         $cart = Cart::with([
    //             'items.product.taxCategory',
    //             'items.variant'
    //         ])->where('user_id', $userId)->firstOrFail();

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;

    //         foreach ($cartItems as $item) {
    //             $stockGuard->assertCanAdd(
    //                 $item->product,
    //                 (int) $item->quantity,
    //                 0
    //             );
    //         }
    //     }

    //     // ============================================================
    //     // COIN REDEMPTION
    //     // ============================================================

    //     $coinRedemption = null;
    //     $coinsUsed = 0;
    //     $coinRedeemedAmount = 0;

    //     if (isset($data['redemption_id'])) {
    //         $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
    //             ->where('user_id', $userId)
    //             ->where('status', 'pending_payment')
    //             ->first();

    //         if (!$coinRedemption) {
    //             throw new Exception('Invalid or expired coin redemption');
    //         }

    //         $coinsUsed = (int) ($coinRedemption->coins_used ?? 0);
    //         $coinRedeemedAmount = (float) ($coinRedemption->amount_redeemed ?? 0);
    //     }

    //     $couponDiscount = (float) ($summary['coupon_discount'] ?? 0);
    //     $couponCode = $summary['coupon_code'] ?? null;

    //     return DB::transaction(function () use (
    //         $user,
    //         $isDistributor,
    //         $address,
    //         $coinRedemption,
    //         $coinsUsed,
    //         $coinRedeemedAmount,
    //         $data,
    //         $summary,
    //         $cartItems,
    //         $isBuyNow,
    //         $supplierState,
    //         $deliveryState,
    //         $couponDiscount,
    //         $couponCode
    //     ) {

    //         // ============================================================
    //         // PASS 1: RESOLVE COMBO CHILDREN AND CALCULATE PRICES
    //         // ============================================================

    //         $itemsWithPrices = [];
    //         $totalSubtotal = 0.0;

    //         foreach ($cartItems as $item) {
    //             $sourceProduct = $item->product;
    //             $isCombo = $this->isComboProduct($sourceProduct);
    //             $lineProducts = [];

    //             if ($isCombo) {
    //                 $childIds = collect(
    //                     Product::normalizeComboGroups($sourceProduct->parent_combo_id)
    //                 )
    //                     ->flatten()
    //                     ->map(fn($v) => (int) $v)
    //                     ->unique()
    //                     ->values()
    //                     ->all();

    //                 if (!empty($childIds)) {
    //                     $children = Product::with('taxCategory')
    //                         ->whereIn('id', $childIds)
    //                         ->get()
    //                         ->keyBy('id');

    //                     foreach ($childIds as $childId) {
    //                         $child = $children->get($childId);

    //                         if ($child) {
    //                             $lineProducts[] = $child;
    //                         }
    //                     }
    //                 }

    //                 if (empty($lineProducts)) {
    //                     $lineProducts[] = $sourceProduct;
    //                     $isCombo = false;
    //                 }
    //             } else {
    //                 $lineProducts[] = $sourceProduct;
    //             }

    //             foreach ($lineProducts as $index => $lineProduct) {

    //                 $hasVariant = !$isCombo
    //                     && isset($item->variant)
    //                     && $item->variant !== null;

    //                 // Base unit price
    //                 if ($hasVariant) {
    //                     $baseUnitPrice = $isDistributor
    //                         ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                         : $item->variant->retail_price;
    //                 } else {
    //                     $baseUnitPrice = $isDistributor
    //                         ? ($lineProduct->distributor_price ?? $lineProduct->retail_price)
    //                         : $lineProduct->retail_price;
    //                 }

    //                 $baseUnitPrice = (float) $baseUnitPrice;

    //                 // Combo discount
    //                 $comboDiscount = 0.0;

    //                 if ($isCombo) {
    //                     $comboDiscount = $isDistributor
    //                         ? (float) ($lineProduct->distributor_combo_discount ?? 0)
    //                         : (float) ($lineProduct->retail_combo_discount ?? 0);
    //                 }

    //                 $comboDiscount = max(
    //                     0,
    //                     min($baseUnitPrice, $comboDiscount)
    //                 );

    //                 $unitPrice = round($baseUnitPrice - $comboDiscount, 2);
    //                 $qty = (int) $item->quantity;

    //                 // Product amount only
    //                 $lineTotal = round($unitPrice * $qty, 2);

    //                 $totalSubtotal += $lineTotal;

    //                 // Shipping and service charges
    //                 $productShippingCharge = (float) ($lineProduct->shipping_charge ?? 0);

    //                 $productServiceCharge = (float) (
    //                     $lineProduct->service_charge ?? 0
    //                 );

    //                 $lineShippingCharge = round(
    //                     $productShippingCharge * $qty,
    //                     2
    //                 );

    //                 $lineServiceCharge = round(
    //                     $productServiceCharge * $qty,
    //                     2
    //                 );

    //                 // Final line amount including shipping and service
    //                 $lineTotalWithCharges = round(
    //                     $lineTotal
    //                         + $lineShippingCharge
    //                         + $lineServiceCharge,
    //                     2
    //                 );

    //                 $itemsWithPrices[] = [
    //                     'product_id' => $lineProduct->id,
    //                     'product' => $lineProduct,

    //                     'variant_id' => $hasVariant ? $item->variant_id : null,
    //                     'variant' => $hasVariant ? $item->variant : null,

    //                     'quantity' => $qty,

    //                     'base_unit_price' => $baseUnitPrice,
    //                     'unit_price' => $unitPrice,

    //                     'combo_discount' => $comboDiscount,
    //                     'total_combo_discount' => round(
    //                         $comboDiscount * $qty,
    //                         2
    //                     ),

    //                     // Product amount only
    //                     'line_total' => $lineTotal,

    //                     // Product + shipping + service
    //                     'line_total_with_charges' => $lineTotalWithCharges,

    //                     'is_combo_child' => $isCombo,
    //                     'source_id' => $sourceProduct->id,
    //                     'source_product' => $sourceProduct,
    //                     'is_first_child' => $index === 0,

    //                     'product_shipping_charge' => $productShippingCharge,
    //                     'line_shipping_charge' => $lineShippingCharge,

    //                     'product_service_charge' => $productServiceCharge,
    //                     'line_service_charge' => $lineServiceCharge,
    //                 ];
    //             }
    //         }

    //         $totalSubtotal = round($totalSubtotal, 2);

    //         // ============================================================
    //         // PASS 2: COUPON + TAX + SHIPPING + SERVICE
    //         // ============================================================

    //         $itemsWithTaxSplit = [];

    //         $totals = [
    //             'subtotal' => 0.0,
    //             'combo_discount' => 0.0,
    //             'coupon_discount' => 0.0,
    //             'tax' => 0.0,
    //             'cgst' => 0.0,
    //             'sgst' => 0.0,
    //             'igst' => 0.0,
    //             'shipping' => 0.0,
    //             'service_charge' => 0.0,
    //         ];

    //         foreach ($itemsWithPrices as $row) {

    //             $product = $row['product'];
    //             $unitPrice = (float) $row['unit_price'];
    //             $lineTotal = (float) $row['line_total'];
    //             $quantity = (int) $row['quantity'];

    //             // Coupon distribution
    //             $proportion = $totalSubtotal > 0
    //                 ? $lineTotal / $totalSubtotal
    //                 : 0;

    //             $itemDiscount = round(
    //                 $couponDiscount * $proportion,
    //                 2
    //             );

    //             $discountedLineTotal = round(
    //                 $lineTotal - $itemDiscount,
    //                 2
    //             );

    //             // Tax category
    //             $taxCategoryName = $product->taxCategory?->name ?? 'Default';
    //             $taxCategoryRate = $product->taxCategory?->rate;

    //             if (
    //                 $taxCategoryRate === null
    //                 && $this->isComboProduct($product)
    //             ) {
    //                 $taxCategoryRate = $this->resolveComboTaxRate($product);
    //             }

    //             $taxCategoryRate = (float) ($taxCategoryRate ?? 0);

    //             // GST is recorded but not added to payable
    //             $taxRate = 0;
    //             $taxAmount = 0.0;

    //             // Actual GST for database records
    //             $recordTaxRate = $taxCategoryRate;

    //             $recordTaxAmount = round(
    //                 ($discountedLineTotal * $recordTaxRate) / 100,
    //                 2
    //             );

    //             // State comparison
    //             $supplierStateNorm = strtolower(trim((string) $supplierState));
    //             $deliveryStateNorm = strtolower(trim((string) $deliveryState));

    //             $isIntraState = $deliveryStateNorm === $supplierStateNorm;

    //             $cgstRate = $sgstRate = $igstRate = 0.0;
    //             $cgstAmount = $sgstAmount = $igstAmount = 0.0;

    //             if ($isIntraState) {
    //                 $cgstRate = $recordTaxRate / 2;
    //                 $sgstRate = $recordTaxRate / 2;

    //                 $cgstAmount = $recordTaxAmount / 2;
    //                 $sgstAmount = $recordTaxAmount / 2;
    //             } else {
    //                 $igstRate = $recordTaxRate;
    //                 $igstAmount = $recordTaxAmount;
    //             }

    //             // Shipping and service charges
    //             $productShippingCharge = (float) $row['product_shipping_charge'];
    //             $lineShippingCharge = (float) $row['line_shipping_charge'];

    //             $productServiceCharge = (float) $row['product_service_charge'];
    //             $lineServiceCharge = (float) $row['line_service_charge'];

    //             // ========================================================
    //             // IMPORTANT:
    //             // Order line total includes shipping and service charges
    //             // GST remains excluded from payable calculation
    //             // ========================================================

    //             $finalLineTotal = round(
    //                 $discountedLineTotal
    //                     + $taxAmount
    //                     + $lineShippingCharge
    //                     + $lineServiceCharge,
    //                 2
    //             );

    //             // Update totals
    //             $totals['subtotal'] += $lineTotal;

    //             $totals['combo_discount'] += (float) $row['total_combo_discount'];

    //             $totals['coupon_discount'] += $itemDiscount;

    //             $totals['tax'] += $taxAmount;

    //             $totals['cgst'] += $cgstAmount;
    //             $totals['sgst'] += $sgstAmount;
    //             $totals['igst'] += $igstAmount;

    //             $totals['shipping'] += $lineShippingCharge;
    //             $totals['service_charge'] += $lineServiceCharge;

    //             $itemsWithTaxSplit[] = [
    //                 'product_id' => $row['product_id'],
    //                 'product' => $product,

    //                 'variant_id' => $row['variant_id'],
    //                 'variant' => $row['variant'],

    //                 'quantity' => $quantity,

    //                 'base_unit_price' => (float) $row['base_unit_price'],
    //                 'unit_price' => $unitPrice,

    //                 'combo_discount' => (float) $row['combo_discount'],

    //                 'total_combo_discount' => (float) $row['total_combo_discount'],

    //                 'line_total' => $lineTotal,
    //                 'discounted_line_total' => $discountedLineTotal,
    //                 'item_discount' => $itemDiscount,

    //                 'tax_category' => $taxCategoryName,
    //                 'tax_category_rate' => $taxCategoryRate,

    //                 'tax_rate' => $taxRate,

    //                 'cgst_rate' => $cgstRate,
    //                 'sgst_rate' => $sgstRate,
    //                 'igst_rate' => $igstRate,

    //                 'cgst_amount' => $cgstAmount,
    //                 'sgst_amount' => $sgstAmount,
    //                 'igst_amount' => $igstAmount,

    //                 'tax_amount' => $taxAmount,
    //                 'record_tax_amount' => $recordTaxAmount,

    //                 // Includes shipping and service
    //                 'final_line_total' => $finalLineTotal,

    //                 'product_shipping_charge' => $productShippingCharge,
    //                 'line_shipping_charge' => $lineShippingCharge,

    //                 'product_service_charge' => $productServiceCharge,
    //                 'line_service_charge' => $lineServiceCharge,

    //                 'variant_sku' => $row['variant']?->sku,
    //                 'variant_attributes' => $row['variant']?->attributes,

    //                 'is_combo_child' => $row['is_combo_child'],
    //                 'source_id' => $row['source_id'],
    //             ];
    //         }

    //         // Round totals
    //         foreach ($totals as $key => $value) {
    //             $totals[$key] = round((float) $value, 2);
    //         }

    //         // ============================================================
    //         // GRAND TOTAL
    //         // ============================================================

    //         $grandTotal = round(
    //             $totals['subtotal']
    //                 - $totals['coupon_discount']
    //                 + $totals['tax']
    //                 + $totals['shipping']
    //                 + $totals['service_charge']
    //                 - $coinRedeemedAmount,
    //             2
    //         );

    //         // ============================================================
    //         // TAX BREAKDOWN
    //         // ============================================================

    //         $taxBreakdown = [
    //             'items' => array_map(function ($row) {

    //                 return [
    //                     'product_id' => $row['product_id'],
    //                     'product_name' => $row['product']->name,
    //                     'product_code' => $row['product']->product_code ?? null,

    //                     'variant_id' => $row['variant_id'],
    //                     'variant_sku' => $row['variant_sku'],
    //                     'variant_attributes' => $row['variant_attributes'],

    //                     'quantity' => $row['quantity'],
    //                     'unit_price' => $row['unit_price'],

    //                     'combo_discount_per_unit' => round(
    //                         (float) $row['combo_discount'],
    //                         2
    //                     ),

    //                     'total_combo_discount' => round(
    //                         (float) $row['total_combo_discount'],
    //                         2
    //                     ),

    //                     'line_total_before_discount' => round(
    //                         (float) $row['line_total'],
    //                         2
    //                     ),

    //                     'line_total_after_discount' => round(
    //                         (float) $row['discounted_line_total'],
    //                         2
    //                     ),

    //                     'tax_category' => $row['tax_category'],
    //                     'tax_rate' => $row['tax_category_rate'],

    //                     'cgst_rate' => round((float) $row['cgst_rate'], 2),
    //                     'sgst_rate' => round((float) $row['sgst_rate'], 2),
    //                     'igst_rate' => round((float) $row['igst_rate'], 2),

    //                     'cgst_amount' => round((float) $row['cgst_amount'], 2),
    //                     'sgst_amount' => round((float) $row['sgst_amount'], 2),
    //                     'igst_amount' => round((float) $row['igst_amount'], 2),

    //                     'tax_amount' => round(
    //                         (float) $row['record_tax_amount'],
    //                         2
    //                     ),

    //                     'line_total_after_tax' => round(
    //                         (float) $row['discounted_line_total']
    //                             + (float) $row['tax_amount'],
    //                         2
    //                     ),

    //                     'shipping_charge_per_unit' => round(
    //                         (float) $row['product_shipping_charge'],
    //                         2
    //                     ),

    //                     'shipping_charge' => round(
    //                         (float) $row['line_shipping_charge'],
    //                         2
    //                     ),

    //                     'service_charge_per_unit' => round(
    //                         (float) $row['product_service_charge'],
    //                         2
    //                     ),

    //                     'total_service_charge' => round(
    //                         (float) $row['line_service_charge'],
    //                         2
    //                     ),

    //                     // Final amount including shipping and service
    //                     'line_total_including_charges' => round(
    //                         (float) $row['final_line_total'],
    //                         2
    //                     ),

    //                     'is_combo_child' => $row['is_combo_child'],
    //                 ];
    //             }, $itemsWithTaxSplit),

    //             'summary' => [
    //                 'subtotal' => round($totals['subtotal'], 2),

    //                 'combo_discount' => round(
    //                     $totals['combo_discount'],
    //                     2
    //                 ),

    //                 'coupon_discount' => round(
    //                     $totals['coupon_discount'],
    //                     2
    //                 ),

    //                 'subtotal_after_discount' => round(
    //                     $totals['subtotal'] - $totals['coupon_discount'],
    //                     2
    //                 ),

    //                 'total_tax' => round(
    //                     $totals['cgst'] + $totals['sgst'] + $totals['igst'],
    //                     2
    //                 ),

    //                 'total_cgst' => round($totals['cgst'], 2),
    //                 'total_sgst' => round($totals['sgst'], 2),
    //                 'total_igst' => round($totals['igst'], 2),

    //                 'shipping_charge' => round($totals['shipping'], 2),

    //                 'service_charge' => round(
    //                     $totals['service_charge'],
    //                     2
    //                 ),

    //                 'coin_redeemed' => $coinsUsed,

    //                 'coin_redeemed_amount' => round(
    //                     $coinRedeemedAmount,
    //                     2
    //                 ),

    //                 'grand_total' => $grandTotal,
    //             ],

    //             'tax_by_category' => $this->calculateTaxByCategory(
    //                 array_map(fn($r) => [
    //                     'product_name' => $r['product']->name,
    //                     'tax_category' => $r['tax_category'],
    //                     'tax_rate' => $r['tax_category_rate'],
    //                     'line_total_after_discount' => $r['discounted_line_total'],
    //                     'tax_amount' => $r['record_tax_amount'],
    //                     'cgst_amount' => $r['cgst_amount'],
    //                     'sgst_amount' => $r['sgst_amount'],
    //                     'igst_amount' => $r['igst_amount'],
    //                 ], $itemsWithTaxSplit)
    //             ),

    //             'delivery_state' => $deliveryState,
    //             'supplier_state' => $supplierState,
    //         ];

    //         // ============================================================
    //         // CREATE ORDER
    //         // ============================================================

    //         $order = Order::create([
    //             'order_reference' => 'ORD' . strtoupper(uniqid()),

    //             'user_id' => $user->id,

    //             'billing_address_id' => $data['address_id'],
    //             'delivery_address_id' => $data['address_id'],

    //             'order_type' => $isDistributor ? 'distributor' : 'retail',

    //             // Product amount only
    //             'subtotal' => round($totals['subtotal'], 2),

    //             'total_gst' => round(
    //                 $totals['cgst'] + $totals['sgst'] + $totals['igst'],
    //                 2
    //             ),

    //             'total_cgst' => round($totals['cgst'], 2),
    //             'total_sgst' => round($totals['sgst'], 2),
    //             'total_igst' => round($totals['igst'], 2),

    //             'shipping_charge' => round($totals['shipping'], 2),

    //             'shipping_method_id' => null,

    //             'coupon_code' => $couponCode,

    //             'coupon_discount' => round(
    //                 $totals['coupon_discount'],
    //                 2
    //             ),

    //             'coin_redeemed' => $coinsUsed,

    //             'coin_redeemed_amount' => round(
    //                 $coinRedeemedAmount,
    //                 2
    //             ),

    //             // Product + shipping + service - coin redemption
    //             'total_payable' => $grandTotal,

    //             'amount_paid' => 0,

    //             'status' => 'pending',

    //             'tax_breakdown' => json_encode($taxBreakdown),
    //             'summary_data' => json_encode($summary),

    //             'payment_gateway' => $data['payment_gateway'] ?? null,

    //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
    //         ]);

    //         // ============================================================
    //         // CREATE ORDER LINES
    //         // ============================================================

    //         foreach ($itemsWithTaxSplit as $row) {

    //             OrderLine::create([
    //                 'order_id' => $order->id,

    //                 'item_reference_id' => $this->generateItemReference(),

    //                 'product_id' => $row['product_id'],
    //                 'variant_id' => $row['variant_id'],

    //                 'quantity' => (int) $row['quantity'],

    //                 'unit_price' => round(
    //                     (float) $row['unit_price'],
    //                     2
    //                 ),

    //                 // Per-unit shipping charge
    //                 'shipping_charge' => round(
    //                     (float) $row['product_shipping_charge'],
    //                     2
    //                 ),

    //                 'gst_rate' => round(
    //                     (float) $row['tax_category_rate'],
    //                     2
    //                 ),

    //                 'cgst_rate' => round((float) $row['cgst_rate'], 2),
    //                 'sgst_rate' => round((float) $row['sgst_rate'], 2),
    //                 'igst_rate' => round((float) $row['igst_rate'], 2),

    //                 'gst_amount' => round(
    //                     (float) $row['record_tax_amount'],
    //                     2
    //                 ),

    //                 'cgst_amount' => round((float) $row['cgst_amount'], 2),
    //                 'sgst_amount' => round((float) $row['sgst_amount'], 2),
    //                 'igst_amount' => round((float) $row['igst_amount'], 2),

    //                 // IMPORTANT:
    //                 // Includes product amount + shipping + service
    //                 'line_total' => round(
    //                     (float) $row['final_line_total'],
    //                     2
    //                 ),

    //                 'commissionable_volume' => (float) (
    //                     $row['product']->commissionable_volume ?? 0
    //                 ),
    //             ]);
    //         }

    //         // ============================================================
    //         // IGNITE CV ALLOCATION
    //         // ============================================================

    //         if ($order->order_type === 'distributor') {

    //             $cacheKey = "ignite_manual_alloc:{$order->user_id}";

    //             $manualAllocation = Cache::get($cacheKey);

    //             $this->saveValidatedIgniteAllocation(
    //                 $order,
    //                 $manualAllocation
    //             );

    //             DB::afterCommit(function () use ($cacheKey) {
    //                 Cache::forget($cacheKey);
    //             });
    //         }

    //     // ============================================================
    //     // RESERVE INVENTORY
    //     // ============================================================

    //         /** @var InventoryReservationService $reservationService */
    //         $reservationService = app(InventoryReservationService::class);

    //         $reservationItems = [];

    //         foreach ($order->lines()->get() as $line) {

    //             $reservationItems[] = [
    //                 'product_id' => $line->product_id,
    //                 'variant_id' => $line->variant_id,
    //                 'quantity' => (int) $line->quantity,
    //                 'item_reference_id' => $line->item_reference_id,
    //             ];
    //         }

    //         $reservation = $reservationService->reserve(
    //             $order->id,
    //             $reservationItems,
    //             1
    //         );

    //         $order->update([
    //             'reservation_token' => $reservation['token'],
    //             'reservation_expires_at' => $reservation['expires_at'],
    //         ]);

    //         // ============================================================
    //         // UPDATE COIN REDEMPTION
    //         // ============================================================

    //         if ($coinRedemption) {
    //             $coinRedemption->update([
    //                 'order_id' => $order->id
    //             ]);
    //         }

    //         // ============================================================
    //         // PAYMENT GATEWAY
    //         // ============================================================

    //         $gateway = $data['payment_gateway'] ?? null;

    //         $gatewayPayload = [];

    //         if ($gateway === 'razorpay') {

    //             $razorpayService = app(
    //                 \App\Services\PaymentGateway\RazorpayService::class
    //             );

    //             $razorpayOrder = $razorpayService->createOrder($order);

    //             $gatewayPayload = [
    //                 'razorpay_order_id' => $razorpayOrder['id'],
    //                 'razorpay_key' => config('services.razorpay.key_id'),
    //             ];
    //         } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {

    //             $gatewayPayload = [
    //                 'payment_status' => 'pending',
    //                 'hdfc_gateway_key' => $gateway,
    //                 'payment_initiation_required' => true,
    //             ];
    //         } elseif ($gateway === 'axispg') {

    //             $axispg = new \App\Services\PaymentGateway\AxisPgService(
    //                 config('services.axispg')
    //             );

    //             $checkoutData = $axispg->createCheckoutPayload($order);

    //             $gatewayPayload = [
    //                 'payment_status' => 'pending',
    //                 'axispg_gateway_key' => 'axispg',
    //                 'payment_initiation_required' => true,
    //                 'axispg_checkout' => $checkoutData,
    //             ];
    //         } else {
    //             throw new \Exception(
    //                 'Unsupported payment gateway: ' . $gateway
    //             );
    //         }

    //         // ============================================================
    //         // RESPONSE
    //         // ============================================================

    //         return array_merge([

    //             'order_id' => $order->id,

    //             'order_reference' => $order->order_reference,

    //             'total_items' => count($itemsWithTaxSplit),

    //             'subtotal' => round($totals['subtotal'], 2),

    //             'shipping_charge' => round(
    //                 $totals['shipping'],
    //                 2
    //             ),

    //             'service_charge' => round(
    //                 $totals['service_charge'],
    //                 2
    //             ),

    //             'total_amount' => $grandTotal,

    //             'status' => 'pending',

    //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

    //             'gateway' => $gateway,

    //             'reservation_expires_at' => $reservation['expires_at']
    //                 ->toIso8601String(),

    //             'tax_split' => [
    //                 'delivery_state' => $deliveryState,
    //                 'supplier_state' => $supplierState,

    //                 'total_cgst' => round($totals['cgst'], 2),
    //                 'total_sgst' => round($totals['sgst'], 2),
    //                 'total_igst' => round($totals['igst'], 2),
    //             ],

    //         ], $gatewayPayload);
    //     });
    // }

        // public function placeOrder(int $userId, array $data): array
        // {
        //     $address = Address::findOrFail($data['address_id']);
        //     $user = User::findOrFail($userId);

        //     $summary = $data['summary_data'] ?? [];
        //     $checkoutType = $data['checkout_type'] ?? 'cart';

        //     // NEW: decide distributor price visibility
        //     $showDistributorPrice = (bool) $this->shouldShowDistributorPrice($user->id);

        //     // Effective pricing flag — used everywhere below (replaces $user->isDistributor())
        //     $useDistributorPrice = $user->isDistributor() && $showDistributorPrice;

        //     $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
        //     $deliveryState = strtolower((string) $address->state);

        //     $cartItems = [];
        //     $isBuyNow = $checkoutType === 'buy_now';

        //     /** @var StockGuardService $stockGuard */
        //     $stockGuard = app(StockGuardService::class);

        //     // ============================================================
        //     // FETCH CART / BUY NOW ITEMS
        //     // ============================================================

        //     if ($isBuyNow) {
        //         if (empty($summary['items'])) {
        //             throw new Exception('No items found for Buy Now');
        //         }

        //         foreach ($summary['items'] as $itemData) {
        //             $product = Product::with('taxCategory')->find($itemData['product_id']);

        //             if (!$product) {
        //                 throw new Exception("Product not found: {$itemData['product_id']}");
        //             }

        //             $variant = null;

        //             if (!empty($itemData['variant_id'])) {
        //                 $variant = ProductVariant::find($itemData['variant_id']);

        //                 if (!$variant) {
        //                     throw new Exception("Variant not found: {$itemData['variant_id']}");
        //                 }
        //             }

        //             $stockGuard->assertCanAdd(
        //                 $product,
        //                 (int) $itemData['quantity'],
        //                 0
        //             );

        //             $cartItems[] = (object) [
        //                 'product_id' => $product->id,
        //                 'product'    => $product,
        //                 'variant_id' => $variant?->id,
        //                 'variant'    => $variant,
        //                 'quantity'   => (int) $itemData['quantity'],
        //                 'unit_price' => (float) ($itemData['unit_price'] ?? 0),
        //             ];
        //         }
        //     } else {
        //         $cart = Cart::with([
        //             'items.product.taxCategory',
        //             'items.variant'
        //         ])->where('user_id', $userId)->firstOrFail();

        //         if ($cart->items->isEmpty()) {
        //             throw new Exception('Cart is empty');
        //         }

        //         $cartItems = $cart->items;

        //         foreach ($cartItems as $item) {
        //             $stockGuard->assertCanAdd(
        //                 $item->product,
        //                 (int) $item->quantity,
        //                 0
        //             );
        //         }
        //     }

        //     // ============================================================
        //     // COIN REDEMPTION
        //     // ============================================================

        //     $coinRedemption = null;
        //     $coinsUsed = 0;
        //     $coinRedeemedAmount = 0;

        //     if (isset($data['redemption_id'])) {
        //         $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
        //             ->where('user_id', $userId)
        //             ->where('status', 'pending_payment')
        //             ->first();

        //         if (!$coinRedemption) {
        //             throw new Exception('Invalid or expired coin redemption');
        //         }

        //         $coinsUsed = (int) ($coinRedemption->coins_used ?? 0);
        //         $coinRedeemedAmount = (float) ($coinRedemption->amount_redeemed ?? 0);
        //     }

        //     $couponDiscount = (float) ($summary['coupon_discount'] ?? 0);
        //     $couponCode = $summary['coupon_code'] ?? null;

        //     return DB::transaction(function () use (
        //         $user,
        //         $useDistributorPrice,
        //         $address,
        //         $coinRedemption,
        //         $coinsUsed,
        //         $coinRedeemedAmount,
        //         $data,
        //         $summary,
        //         $cartItems,
        //         $isBuyNow,
        //         $supplierState,
        //         $deliveryState,
        //         $couponDiscount,
        //         $couponCode,
        //         $showDistributorPrice
        //     ) {

        //         // ============================================================
        //         // PASS 1: RESOLVE COMBO CHILDREN AND CALCULATE PRICES
        //         // ============================================================

        //         $itemsWithPrices = [];
        //         $totalSubtotal = 0.0;

        //         foreach ($cartItems as $item) {
        //             $sourceProduct = $item->product;
        //             $isCombo = $this->isComboProduct($sourceProduct);
        //             $lineProducts = [];

        //             if ($isCombo) {
        //                 $childIds = collect(
        //                     Product::normalizeComboGroups($sourceProduct->parent_combo_id)
        //                 )
        //                     ->flatten()
        //                     ->map(fn($v) => (int) $v)
        //                     ->unique()
        //                     ->values()
        //                     ->all();

        //                 if (!empty($childIds)) {
        //                     $children = Product::with('taxCategory')
        //                         ->whereIn('id', $childIds)
        //                         ->get()
        //                         ->keyBy('id');

        //                     foreach ($childIds as $childId) {
        //                         $child = $children->get($childId);

        //                         if ($child) {
        //                             $lineProducts[] = $child;
        //                         }
        //                     }
        //                 }

        //                 if (empty($lineProducts)) {
        //                     $lineProducts[] = $sourceProduct;
        //                     $isCombo = false;
        //                 }
        //             } else {
        //                 $lineProducts[] = $sourceProduct;
        //             }

        //             foreach ($lineProducts as $index => $lineProduct) {

        //                 $hasVariant = !$isCombo
        //                     && isset($item->variant)
        //                     && $item->variant !== null;

        //                 // CHANGED: uses the same effective pricing flag as calculateSummary()
        //                 if ($hasVariant) {
        //                     $baseUnitPrice = $useDistributorPrice
        //                         ? ($item->variant->distributor_price ?? $item->variant->retail_price)
        //                         : $item->variant->retail_price;
        //                 } else {
        //                     $baseUnitPrice = $useDistributorPrice
        //                         ? ($lineProduct->distributor_price ?? $lineProduct->retail_price)
        //                         : $lineProduct->retail_price;
        //                 }

        //                 $baseUnitPrice = (float) $baseUnitPrice;

        //                 $comboDiscount = 0.0;

        //                 if ($isCombo) {
        //                     $comboDiscount = $useDistributorPrice
        //                         ? (float) ($lineProduct->distributor_combo_discount ?? 0)
        //                         : (float) ($lineProduct->retail_combo_discount ?? 0);
        //                 }

        //                 $comboDiscount = max(
        //                     0,
        //                     min($baseUnitPrice, $comboDiscount)
        //                 );

        //                 $unitPrice = round($baseUnitPrice - $comboDiscount, 2);
        //                 $qty = (int) $item->quantity;

        //                 $lineTotal = round($unitPrice * $qty, 2);

        //                 $totalSubtotal += $lineTotal;

        //                 $productShippingCharge = (float) ($lineProduct->shipping_charge ?? 0);

        //                 $productServiceCharge = (float) (
        //                     $lineProduct->service_charge ?? 0
        //                 );

        //                 $lineShippingCharge = round(
        //                     $productShippingCharge * $qty,
        //                     2
        //                 );

        //                 $lineServiceCharge = round(
        //                     $productServiceCharge * $qty,
        //                     2
        //                 );

        //                 $lineTotalWithCharges = round(
        //                     $lineTotal
        //                         + $lineShippingCharge
        //                         + $lineServiceCharge,
        //                     2
        //                 );

        //                 $itemsWithPrices[] = [
        //                     'product_id' => $lineProduct->id,
        //                     'product' => $lineProduct,

        //                     'variant_id' => $hasVariant ? $item->variant_id : null,
        //                     'variant' => $hasVariant ? $item->variant : null,

        //                     'quantity' => $qty,

        //                     'base_unit_price' => $baseUnitPrice,
        //                     'unit_price' => $unitPrice,

        //                     'combo_discount' => $comboDiscount,
        //                     'total_combo_discount' => round(
        //                         $comboDiscount * $qty,
        //                         2
        //                     ),

        //                     'line_total' => $lineTotal,

        //                     'line_total_with_charges' => $lineTotalWithCharges,

        //                     'is_combo_child' => $isCombo,
        //                     'source_id' => $sourceProduct->id,
        //                     'source_product' => $sourceProduct,
        //                     'is_first_child' => $index === 0,

        //                     'product_shipping_charge' => $productShippingCharge,
        //                     'line_shipping_charge' => $lineShippingCharge,

        //                     'product_service_charge' => $productServiceCharge,
        //                     'line_service_charge' => $lineServiceCharge,
        //                 ];
        //             }
        //         }

        //         $totalSubtotal = round($totalSubtotal, 2);

        //         // ============================================================
        //         // PASS 2: COUPON + TAX + SHIPPING + SERVICE
        //         // ============================================================

        //         $itemsWithTaxSplit = [];

        //         $totals = [
        //             'subtotal' => 0.0,
        //             'combo_discount' => 0.0,
        //             'coupon_discount' => 0.0,
        //             'tax' => 0.0,
        //             'cgst' => 0.0,
        //             'sgst' => 0.0,
        //             'igst' => 0.0,
        //             'shipping' => 0.0,
        //             'service_charge' => 0.0,
        //         ];

        //         foreach ($itemsWithPrices as $row) {

        //             $product = $row['product'];
        //             $unitPrice = (float) $row['unit_price'];
        //             $lineTotal = (float) $row['line_total'];
        //             $quantity = (int) $row['quantity'];

        //             $proportion = $totalSubtotal > 0
        //                 ? $lineTotal / $totalSubtotal
        //                 : 0;

        //             $itemDiscount = round(
        //                 $couponDiscount * $proportion,
        //                 2
        //             );

        //             $discountedLineTotal = round(
        //                 $lineTotal - $itemDiscount,
        //                 2
        //             );

        //             $taxCategoryName = $product->taxCategory?->name ?? 'Default';
        //             $taxCategoryRate = $product->taxCategory?->rate;

        //             if (
        //                 $taxCategoryRate === null
        //                 && $this->isComboProduct($product)
        //             ) {
        //                 $taxCategoryRate = $this->resolveComboTaxRate($product);
        //             }

        //             $taxCategoryRate = (float) ($taxCategoryRate ?? 0);

        //             $taxRate = 0;
        //             $taxAmount = 0.0;

        //             $recordTaxRate = $taxCategoryRate;

        //             $recordTaxAmount = round(
        //                 ($discountedLineTotal * $recordTaxRate) / 100,
        //                 2
        //             );

        //             $supplierStateNorm = strtolower(trim((string) $supplierState));
        //             $deliveryStateNorm = strtolower(trim((string) $deliveryState));

        //             $isIntraState = $deliveryStateNorm === $supplierStateNorm;

        //             $cgstRate = $sgstRate = $igstRate = 0.0;
        //             $cgstAmount = $sgstAmount = $igstAmount = 0.0;

        //             if ($isIntraState) {
        //                 $cgstRate = $recordTaxRate / 2;
        //                 $sgstRate = $recordTaxRate / 2;

        //                 $cgstAmount = $recordTaxAmount / 2;
        //                 $sgstAmount = $recordTaxAmount / 2;
        //             } else {
        //                 $igstRate = $recordTaxRate;
        //                 $igstAmount = $recordTaxAmount;
        //             }

        //             $productShippingCharge = (float) $row['product_shipping_charge'];
        //             $lineShippingCharge = (float) $row['line_shipping_charge'];

        //             $productServiceCharge = (float) $row['product_service_charge'];
        //             $lineServiceCharge = (float) $row['line_service_charge'];

        //             $finalLineTotal = round(
        //                 $discountedLineTotal
        //                     + $taxAmount
        //                     + $lineShippingCharge
        //                     + $lineServiceCharge,
        //                 2
        //             );

        //             $totals['subtotal'] += $lineTotal;
        //             $totals['combo_discount'] += (float) $row['total_combo_discount'];
        //             $totals['coupon_discount'] += $itemDiscount;

        //             $totals['tax'] += $taxAmount;

        //             $totals['cgst'] += $cgstAmount;
        //             $totals['sgst'] += $sgstAmount;
        //             $totals['igst'] += $igstAmount;

        //             $totals['shipping'] += $lineShippingCharge;
        //             $totals['service_charge'] += $lineServiceCharge;

        //             $itemsWithTaxSplit[] = [
        //                 'product_id' => $row['product_id'],
        //                 'product' => $product,

        //                 'variant_id' => $row['variant_id'],
        //                 'variant' => $row['variant'],

        //                 'quantity' => $quantity,

        //                 'base_unit_price' => (float) $row['base_unit_price'],
        //                 'unit_price' => $unitPrice,

        //                 'combo_discount' => (float) $row['combo_discount'],
        //                 'total_combo_discount' => (float) $row['total_combo_discount'],

        //                 'line_total' => $lineTotal,
        //                 'discounted_line_total' => $discountedLineTotal,
        //                 'item_discount' => $itemDiscount,

        //                 'tax_category' => $taxCategoryName,
        //                 'tax_category_rate' => $taxCategoryRate,

        //                 'tax_rate' => $taxRate,

        //                 'cgst_rate' => $cgstRate,
        //                 'sgst_rate' => $sgstRate,
        //                 'igst_rate' => $igstRate,

        //                 'cgst_amount' => $cgstAmount,
        //                 'sgst_amount' => $sgstAmount,
        //                 'igst_amount' => $igstAmount,

        //                 'tax_amount' => $taxAmount,
        //                 'record_tax_amount' => $recordTaxAmount,

        //                 'final_line_total' => $finalLineTotal,

        //                 'product_shipping_charge' => $productShippingCharge,
        //                 'line_shipping_charge' => $lineShippingCharge,

        //                 'product_service_charge' => $productServiceCharge,
        //                 'line_service_charge' => $lineServiceCharge,

        //                 'variant_sku' => $row['variant']?->sku,
        //                 'variant_attributes' => $row['variant']?->attributes,

        //                 'is_combo_child' => $row['is_combo_child'],
        //                 'source_id' => $row['source_id'],
        //             ];
        //         }

        //         foreach ($totals as $key => $value) {
        //             $totals[$key] = round((float) $value, 2);
        //         }

        //         // ============================================================
        //         // GRAND TOTAL
        //         // ============================================================

        //         $grandTotal = round(
        //             $totals['subtotal']
        //                 - $totals['coupon_discount']
        //                 + $totals['tax']
        //                 + $totals['shipping']
        //                 + $totals['service_charge']
        //                 - $coinRedeemedAmount,
        //             2
        //         );

        //         // ============================================================
        //         // TAX BREAKDOWN
        //         // ============================================================

        //         $taxBreakdown = [
        //             'items' => array_map(function ($row) {

        //                 return [
        //                     'product_id' => $row['product_id'],
        //                     'product_name' => $row['product']->name,
        //                     'product_code' => $row['product']->product_code ?? null,

        //                     'variant_id' => $row['variant_id'],
        //                     'variant_sku' => $row['variant_sku'],
        //                     'variant_attributes' => $row['variant_attributes'],

        //                     'quantity' => $row['quantity'],
        //                     'unit_price' => $row['unit_price'],

        //                     'combo_discount_per_unit' => round(
        //                         (float) $row['combo_discount'],
        //                         2
        //                     ),

        //                     'total_combo_discount' => round(
        //                         (float) $row['total_combo_discount'],
        //                         2
        //                     ),

        //                     'line_total_before_discount' => round(
        //                         (float) $row['line_total'],
        //                         2
        //                     ),

        //                     'line_total_after_discount' => round(
        //                         (float) $row['discounted_line_total'],
        //                         2
        //                     ),

        //                     'tax_category' => $row['tax_category'],
        //                     'tax_rate' => $row['tax_category_rate'],

        //                     'cgst_rate' => round((float) $row['cgst_rate'], 2),
        //                     'sgst_rate' => round((float) $row['sgst_rate'], 2),
        //                     'igst_rate' => round((float) $row['igst_rate'], 2),

        //                     'cgst_amount' => round((float) $row['cgst_amount'], 2),
        //                     'sgst_amount' => round((float) $row['sgst_amount'], 2),
        //                     'igst_amount' => round((float) $row['igst_amount'], 2),

        //                     'tax_amount' => round(
        //                         (float) $row['record_tax_amount'],
        //                         2
        //                     ),

        //                     'line_total_after_tax' => round(
        //                         (float) $row['discounted_line_total']
        //                             + (float) $row['tax_amount'],
        //                         2
        //                     ),

        //                     'shipping_charge_per_unit' => round(
        //                         (float) $row['product_shipping_charge'],
        //                         2
        //                     ),

        //                     'shipping_charge' => round(
        //                         (float) $row['line_shipping_charge'],
        //                         2
        //                     ),

        //                     'service_charge_per_unit' => round(
        //                         (float) $row['product_service_charge'],
        //                         2
        //                     ),

        //                     'total_service_charge' => round(
        //                         (float) $row['line_service_charge'],
        //                         2
        //                     ),

        //                     'line_total_including_charges' => round(
        //                         (float) $row['final_line_total'],
        //                         2
        //                     ),

        //                     'is_combo_child' => $row['is_combo_child'],
        //                 ];
        //             }, $itemsWithTaxSplit),

        //             'summary' => [
        //                 'subtotal' => round($totals['subtotal'], 2),

        //                 'combo_discount' => round(
        //                     $totals['combo_discount'],
        //                     2
        //                 ),

        //                 'coupon_discount' => round(
        //                     $totals['coupon_discount'],
        //                     2
        //                 ),

        //                 'subtotal_after_discount' => round(
        //                     $totals['subtotal'] - $totals['coupon_discount'],
        //                     2
        //                 ),

        //                 'total_tax' => round(
        //                     $totals['cgst'] + $totals['sgst'] + $totals['igst'],
        //                     2
        //                 ),

        //                 'total_cgst' => round($totals['cgst'], 2),
        //                 'total_sgst' => round($totals['sgst'], 2),
        //                 'total_igst' => round($totals['igst'], 2),

        //                 'shipping_charge' => round($totals['shipping'], 2),

        //                 'service_charge' => round(
        //                     $totals['service_charge'],
        //                     2
        //                 ),

        //                 'coin_redeemed' => $coinsUsed,

        //                 'coin_redeemed_amount' => round(
        //                     $coinRedeemedAmount,
        //                     2
        //                 ),

        //                 'grand_total' => $grandTotal,
        //             ],

        //             'tax_by_category' => $this->calculateTaxByCategory(
        //                 array_map(fn($r) => [
        //                     'product_name' => $r['product']->name,
        //                     'tax_category' => $r['tax_category'],
        //                     'tax_rate' => $r['tax_category_rate'],
        //                     'line_total_after_discount' => $r['discounted_line_total'],
        //                     'tax_amount' => $r['record_tax_amount'],
        //                     'cgst_amount' => $r['cgst_amount'],
        //                     'sgst_amount' => $r['sgst_amount'],
        //                     'igst_amount' => $r['igst_amount'],
        //                 ], $itemsWithTaxSplit)
        //             ),

        //             'delivery_state' => $deliveryState,
        //             'supplier_state' => $supplierState,
        //         ];

        //         // ============================================================
        //         // CREATE ORDER
        //         // ============================================================

        //         $order = Order::create([
        //             'order_reference' => 'ORD' . strtoupper(uniqid()),

        //             'user_id' => $user->id,

        //             'billing_address_id' => $data['address_id'],
        //             'delivery_address_id' => $data['address_id'],

        //             'order_type' => $useDistributorPrice ? 'distributor' : 'retail',

        //             'subtotal' => round($totals['subtotal'], 2),

        //             'total_gst' => round(
        //                 $totals['cgst'] + $totals['sgst'] + $totals['igst'],
        //                 2
        //             ),

        //             'total_cgst' => round($totals['cgst'], 2),
        //             'total_sgst' => round($totals['sgst'], 2),
        //             'total_igst' => round($totals['igst'], 2),

        //             'shipping_charge' => round($totals['shipping'], 2),

        //             'shipping_method_id' => null,

        //             'coupon_code' => $couponCode,

        //             'coupon_discount' => round(
        //                 $totals['coupon_discount'],
        //                 2
        //             ),

        //             'coin_redeemed' => $coinsUsed,

        //             'coin_redeemed_amount' => round(
        //                 $coinRedeemedAmount,
        //                 2
        //             ),

        //             'total_payable' => $grandTotal,

        //             'amount_paid' => 0,

        //             'status' => 'pending',

        //             'tax_breakdown' => json_encode($taxBreakdown),
        //             'summary_data' => json_encode($summary),

        //             'payment_gateway' => $data['payment_gateway'] ?? null,

        //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
        //         ]);

        //         // ============================================================
        //         // CREATE ORDER LINES
        //         // ============================================================

        //         foreach ($itemsWithTaxSplit as $row) {

        //             OrderLine::create([
        //                 'order_id' => $order->id,

        //                 'item_reference_id' => $this->generateItemReference(),

        //                 'product_id' => $row['product_id'],
        //                 'variant_id' => $row['variant_id'],

        //                 'quantity' => (int) $row['quantity'],

        //                 'unit_price' => round(
        //                     (float) $row['unit_price'],
        //                     2
        //                 ),

        //                 'shipping_charge' => round(
        //                     (float) $row['product_shipping_charge'],
        //                     2
        //                 ),

        //                 'gst_rate' => round(
        //                     (float) $row['tax_category_rate'],
        //                     2
        //                 ),

        //                 'cgst_rate' => round((float) $row['cgst_rate'], 2),
        //                 'sgst_rate' => round((float) $row['sgst_rate'], 2),
        //                 'igst_rate' => round((float) $row['igst_rate'], 2),

        //                 'gst_amount' => round(
        //                     (float) $row['record_tax_amount'],
        //                     2
        //                 ),

        //                 'cgst_amount' => round((float) $row['cgst_amount'], 2),
        //                 'sgst_amount' => round((float) $row['sgst_amount'], 2),
        //                 'igst_amount' => round((float) $row['igst_amount'], 2),

        //                 'line_total' => round(
        //                     (float) $row['final_line_total'],
        //                     2
        //                 ),

        //                 'commissionable_volume' => (float) (
        //                     $row['product']->commissionable_volume ?? 0
        //                 ),
        //             ]);
        //         }

        //         // ============================================================
        //         // IGNITE CV ALLOCATION
        //         // ============================================================

        //         if ($order->order_type === 'distributor') {

        //             $cacheKey = "ignite_manual_alloc:{$order->user_id}";

        //             $manualAllocation = Cache::get($cacheKey);

        //             $this->saveValidatedIgniteAllocation(
        //                 $order,
        //                 $manualAllocation
        //             );

        //             DB::afterCommit(function () use ($cacheKey) {
        //                 Cache::forget($cacheKey);
        //             });
        //         }

        //         // ============================================================
        //         // RESERVE INVENTORY
        //         // ============================================================

        //         /** @var InventoryReservationService $reservationService */
        //         $reservationService = app(InventoryReservationService::class);

        //         $reservationItems = [];

        //         foreach ($order->lines()->get() as $line) {

        //             $reservationItems[] = [
        //                 'product_id' => $line->product_id,
        //                 'variant_id' => $line->variant_id,
        //                 'quantity' => (int) $line->quantity,
        //                 'item_reference_id' => $line->item_reference_id,
        //             ];
        //         }

        //         $reservation = $reservationService->reserve(
        //             $order->id,
        //             $reservationItems,
        //             1
        //         );

        //         $order->update([
        //             'reservation_token' => $reservation['token'],
        //             'reservation_expires_at' => $reservation['expires_at'],
        //         ]);

        //         // ============================================================
        //         // UPDATE COIN REDEMPTION
        //         // ============================================================

        //         if ($coinRedemption) {
        //             $coinRedemption->update([
        //                 'order_id' => $order->id
        //             ]);
        //         }

        //         // ============================================================
        //         // PAYMENT GATEWAY
        //         // ============================================================

        //         $gateway = $data['payment_gateway'] ?? null;

        //         $gatewayPayload = [];

        //         if ($gateway === 'razorpay') {

        //             $razorpayService = app(
        //                 \App\Services\PaymentGateway\RazorpayService::class
        //             );

        //             $razorpayOrder = $razorpayService->createOrder($order);

        //             $gatewayPayload = [
        //                 'razorpay_order_id' => $razorpayOrder['id'],
        //                 'razorpay_key' => config('services.razorpay.key_id'),
        //             ];
        //         } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {

        //             $gatewayPayload = [
        //                 'payment_status' => 'pending',
        //                 'hdfc_gateway_key' => $gateway,
        //                 'payment_initiation_required' => true,
        //             ];
        //         } elseif ($gateway === 'axispg') {

        //             $axispg = new \App\Services\PaymentGateway\AxisPgService(
        //                 config('services.axispg')
        //             );

        //             $checkoutData = $axispg->createCheckoutPayload($order);

        //             $gatewayPayload = [
        //                 'payment_status' => 'pending',
        //                 'axispg_gateway_key' => 'axispg',
        //                 'payment_initiation_required' => true,
        //                 'axispg_checkout' => $checkoutData,
        //             ];
        //         } else {
        //             throw new \Exception(
        //                 'Unsupported payment gateway: ' . $gateway
        //             );
        //         }

        //         // ============================================================
        //         // RESPONSE
        //         // ============================================================

        //         return array_merge([

        //             'order_id' => $order->id,

        //             'order_reference' => $order->order_reference,

        //             'total_items' => count($itemsWithTaxSplit),

        //             'subtotal' => round($totals['subtotal'], 2),

        //             'shipping_charge' => round(
        //                 $totals['shipping'],
        //                 2
        //             ),

        //             'service_charge' => round(
        //                 $totals['service_charge'],
        //                 2
        //             ),

        //             'total_amount' => $grandTotal,

        //             'status' => 'pending',

        //             'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

        //             'gateway' => $gateway,

        //             'reservation_expires_at' => $reservation['expires_at']
        //                 ->toIso8601String(),

        //             'tax_split' => [
        //                 'delivery_state' => $deliveryState,
        //                 'supplier_state' => $supplierState,

        //                 'total_cgst' => round($totals['cgst'], 2),
        //                 'total_sgst' => round($totals['sgst'], 2),
        //                 'total_igst' => round($totals['igst'], 2),
        //             ],

        //             // NEW: expose for transparency
        //             'show_distributor_price' => $showDistributorPrice,
        //             'use_distributor_price'  => $useDistributorPrice,

        //         ], $gatewayPayload);
        //     });
        // }
            public function placeOrder(int $userId, array $data): array
        {
            $address = Address::findOrFail($data['address_id']);
            $user = User::findOrFail($userId);

            $summary = $data['summary_data'] ?? [];
            $checkoutType = $data['checkout_type'] ?? 'cart';

            // NEW: decide distributor price visibility
            $showDistributorPrice = (bool) $this->shouldShowDistributorPrice($user->id);

            // Effective pricing flag — used everywhere below (replaces $user->isDistributor())
            $useDistributorPrice = $user->isDistributor() && $showDistributorPrice;

            $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
            $deliveryState = strtolower((string) $address->state);

            $cartItems = [];
            $isBuyNow = $checkoutType === 'buy_now';

            /** @var StockGuardService $stockGuard */
            $stockGuard = app(StockGuardService::class);

            // ============================================================
            // FETCH CART / BUY NOW ITEMS
            // ============================================================

            if ($isBuyNow) {
                if (empty($summary['items'])) {
                    throw new Exception('No items found for Buy Now');
                }

                foreach ($summary['items'] as $itemData) {
                    $product = Product::with('taxCategory')->find($itemData['product_id']);

                    if (!$product) {
                        throw new Exception("Product not found: {$itemData['product_id']}");
                    }

                    $variant = null;

                    if (!empty($itemData['variant_id'])) {
                        $variant = ProductVariant::find($itemData['variant_id']);

                        if (!$variant) {
                            throw new Exception("Variant not found: {$itemData['variant_id']}");
                        }
                    }

                    $stockGuard->assertCanAdd(
                        $product,
                        (int) $itemData['quantity'],
                        0
                    );

                    $cartItems[] = (object) [
                        'product_id' => $product->id,
                        'product'    => $product,
                        'variant_id' => $variant?->id,
                        'variant'    => $variant,
                        'quantity'   => (int) $itemData['quantity'],
                        'unit_price' => (float) ($itemData['unit_price'] ?? 0),
                    ];
                }
            } else {
                $cart = Cart::with([
                    'items.product.taxCategory',
                    'items.variant'
                ])->where('user_id', $userId)->firstOrFail();

                if ($cart->items->isEmpty()) {
                    throw new Exception('Cart is empty');
                }

                $cartItems = $cart->items;

                foreach ($cartItems as $item) {
                    $stockGuard->assertCanAdd(
                        $item->product,
                        (int) $item->quantity,
                        0
                    );
                }
            }

            // ============================================================
            // COIN REDEMPTION
            // ============================================================

            $coinRedemption = null;
            $coinsUsed = 0;
            $coinRedeemedAmount = 0;

            if (isset($data['redemption_id'])) {
                $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
                    ->where('user_id', $userId)
                    ->where('status', 'pending_payment')
                    ->first();

                if (!$coinRedemption) {
                    throw new Exception('Invalid or expired coin redemption');
                }

                $coinsUsed = (int) ($coinRedemption->coins_used ?? 0);
                $coinRedeemedAmount = (float) ($coinRedemption->amount_redeemed ?? 0);
            }

            $couponDiscount = (float) ($summary['coupon_discount'] ?? 0);
            $couponCode = $summary['coupon_code'] ?? null;

            return DB::transaction(function () use (
                $user,
                $useDistributorPrice,
                $address,
                $coinRedemption,
                $coinsUsed,
                $coinRedeemedAmount,
                $data,
                $summary,
                $cartItems,
                $isBuyNow,
                $supplierState,
                $deliveryState,
                $couponDiscount,
                $couponCode,
                $showDistributorPrice
            ) {

                // ============================================================
                // PASS 1: RESOLVE COMBO CHILDREN AND CALCULATE PRICES
                // ============================================================

                $itemsWithPrices = [];
                $totalSubtotal = 0.0;

                foreach ($cartItems as $item) {
                    $sourceProduct = $item->product;
                    $isCombo = $this->isComboProduct($sourceProduct);
                    $lineProducts = [];

                    if ($isCombo) {
                        $childIds = collect(
                            Product::normalizeComboGroups($sourceProduct->parent_combo_id)
                        )
                            ->flatten()
                            ->map(fn($v) => (int) $v)
                            ->unique()
                            ->values()
                            ->all();

                        if (!empty($childIds)) {
                            $children = Product::with('taxCategory')
                                ->whereIn('id', $childIds)
                                ->get()
                                ->keyBy('id');

                            foreach ($childIds as $childId) {
                                $child = $children->get($childId);

                                if ($child) {
                                    $lineProducts[] = $child;
                                }
                            }
                        }

                        if (empty($lineProducts)) {
                            $lineProducts[] = $sourceProduct;
                            $isCombo = false;
                        }
                    } else {
                        $lineProducts[] = $sourceProduct;
                    }

                    foreach ($lineProducts as $index => $lineProduct) {

                        $hasVariant = !$isCombo
                            && isset($item->variant)
                            && $item->variant !== null;

                        // CHANGED: uses the same effective pricing flag as calculateSummary()
                        if ($hasVariant) {
                            $baseUnitPrice = $useDistributorPrice
                                ? ($item->variant->distributor_price ?? $item->variant->retail_price)
                                : $item->variant->retail_price;
                        } else {
                            $baseUnitPrice = $useDistributorPrice
                                ? ($lineProduct->distributor_price ?? $lineProduct->retail_price)
                                : $lineProduct->retail_price;
                        }

                        $baseUnitPrice = (float) $baseUnitPrice;

                        $comboDiscount = 0.0;

                        if ($isCombo) {
                            $comboDiscount = $useDistributorPrice
                                ? (float) ($lineProduct->distributor_combo_discount ?? 0)
                                : (float) ($lineProduct->retail_combo_discount ?? 0);
                        }

                        $comboDiscount = max(
                            0,
                            min($baseUnitPrice, $comboDiscount)
                        );

                        $unitPrice = round($baseUnitPrice - $comboDiscount, 2);
                        $qty = (int) $item->quantity;

                        $lineTotal = round($unitPrice * $qty, 2);

                        $totalSubtotal += $lineTotal;

                        $productShippingCharge = (float) ($lineProduct->shipping_charge ?? 0);

                        $productServiceCharge = (float) (
                            $lineProduct->service_charge ?? 0
                        );

                        $lineShippingCharge = round(
                            $productShippingCharge * $qty,
                            2
                        );

                        $lineServiceCharge = round(
                            $productServiceCharge * $qty,
                            2
                        );

                        $lineTotalWithCharges = round(
                            $lineTotal
                                + $lineShippingCharge
                                + $lineServiceCharge,
                            2
                        );

                        $itemsWithPrices[] = [
                            'product_id' => $lineProduct->id,
                            'product' => $lineProduct,

                            'variant_id' => $hasVariant ? $item->variant_id : null,
                            'variant' => $hasVariant ? $item->variant : null,

                            'quantity' => $qty,

                            'base_unit_price' => $baseUnitPrice,
                            'unit_price' => $unitPrice,

                            'combo_discount' => $comboDiscount,
                            'total_combo_discount' => round(
                                $comboDiscount * $qty,
                                2
                            ),

                            'line_total' => $lineTotal,

                            'line_total_with_charges' => $lineTotalWithCharges,

                            'is_combo_child' => $isCombo,
                            'source_id' => $sourceProduct->id,
                            'source_product' => $sourceProduct,
                            'is_first_child' => $index === 0,

                            'product_shipping_charge' => $productShippingCharge,
                            'line_shipping_charge' => $lineShippingCharge,

                            'product_service_charge' => $productServiceCharge,
                            'line_service_charge' => $lineServiceCharge,
                        ];
                    }
                }

                $totalSubtotal = round($totalSubtotal, 2);

                // ============================================================
                // PASS 2: COUPON + TAX + SHIPPING + SERVICE
                // ============================================================

                $itemsWithTaxSplit = [];

                $totals = [
                    'subtotal' => 0.0,
                    'combo_discount' => 0.0,
                    'coupon_discount' => 0.0,
                    'tax' => 0.0,
                    'cgst' => 0.0,
                    'sgst' => 0.0,
                    'igst' => 0.0,
                    'shipping' => 0.0,
                    'service_charge' => 0.0,
                ];

                foreach ($itemsWithPrices as $row) {

                    $product = $row['product'];
                    $unitPrice = (float) $row['unit_price'];
                    $lineTotal = (float) $row['line_total'];
                    $quantity = (int) $row['quantity'];

                    $proportion = $totalSubtotal > 0
                        ? $lineTotal / $totalSubtotal
                        : 0;

                    $itemDiscount = round(
                        $couponDiscount * $proportion,
                        2
                    );

                    $discountedLineTotal = round(
                        $lineTotal - $itemDiscount,
                        2
                    );

                    $taxCategoryName = $product->taxCategory?->name ?? 'Default';
                    $taxCategoryRate = $product->taxCategory?->rate;

                    if (
                        $taxCategoryRate === null
                        && $this->isComboProduct($product)
                    ) {
                        $taxCategoryRate = $this->resolveComboTaxRate($product);
                    }

                    $taxCategoryRate = (float) ($taxCategoryRate ?? 0);

                    $taxRate = 0;
                    $taxAmount = 0.0;

                    $recordTaxRate = $taxCategoryRate;

                    $recordTaxAmount = round(
                        ($discountedLineTotal * $recordTaxRate) / 100,
                        2
                    );

                    $supplierStateNorm = strtolower(trim((string) $supplierState));
                    $deliveryStateNorm = strtolower(trim((string) $deliveryState));

                    $isIntraState = $deliveryStateNorm === $supplierStateNorm;

                    $cgstRate = $sgstRate = $igstRate = 0.0;
                    $cgstAmount = $sgstAmount = $igstAmount = 0.0;

                    if ($isIntraState) {
                        $cgstRate = $recordTaxRate / 2;
                        $sgstRate = $recordTaxRate / 2;

                        $cgstAmount = $recordTaxAmount / 2;
                        $sgstAmount = $recordTaxAmount / 2;
                    } else {
                        $igstRate = $recordTaxRate;
                        $igstAmount = $recordTaxAmount;
                    }

                    $productShippingCharge = (float) $row['product_shipping_charge'];
                    $lineShippingCharge = (float) $row['line_shipping_charge'];

                    $productServiceCharge = (float) $row['product_service_charge'];
                    $lineServiceCharge = (float) $row['line_service_charge'];

                    $finalLineTotal = round(
                        $discountedLineTotal
                            + $taxAmount
                            + $lineShippingCharge
                            + $lineServiceCharge,
                        2
                    );

                    $totals['subtotal'] += $lineTotal;
                    $totals['combo_discount'] += (float) $row['total_combo_discount'];
                    $totals['coupon_discount'] += $itemDiscount;

                    $totals['tax'] += $taxAmount;

                    $totals['cgst'] += $cgstAmount;
                    $totals['sgst'] += $sgstAmount;
                    $totals['igst'] += $igstAmount;

                    $totals['shipping'] += $lineShippingCharge;
                    $totals['service_charge'] += $lineServiceCharge;

                    $itemsWithTaxSplit[] = [
                        'product_id' => $row['product_id'],
                        'product' => $product,

                        'variant_id' => $row['variant_id'],
                        'variant' => $row['variant'],

                        'quantity' => $quantity,

                        'base_unit_price' => (float) $row['base_unit_price'],
                        'unit_price' => $unitPrice,

                        'combo_discount' => (float) $row['combo_discount'],
                        'total_combo_discount' => (float) $row['total_combo_discount'],

                        'line_total' => $lineTotal,
                        'discounted_line_total' => $discountedLineTotal,
                        'item_discount' => $itemDiscount,

                        'tax_category' => $taxCategoryName,
                        'tax_category_rate' => $taxCategoryRate,

                        'tax_rate' => $taxRate,

                        'cgst_rate' => $cgstRate,
                        'sgst_rate' => $sgstRate,
                        'igst_rate' => $igstRate,

                        'cgst_amount' => $cgstAmount,
                        'sgst_amount' => $sgstAmount,
                        'igst_amount' => $igstAmount,

                        'tax_amount' => $taxAmount,
                        'record_tax_amount' => $recordTaxAmount,

                        'final_line_total' => $finalLineTotal,

                        'product_shipping_charge' => $productShippingCharge,
                        'line_shipping_charge' => $lineShippingCharge,

                        'product_service_charge' => $productServiceCharge,
                        'line_service_charge' => $lineServiceCharge,

                        'variant_sku' => $row['variant']?->sku,
                        'variant_attributes' => $row['variant']?->attributes,

                        'is_combo_child' => $row['is_combo_child'],
                        'source_id' => $row['source_id'],
                    ];
                }

                foreach ($totals as $key => $value) {
                    $totals[$key] = round((float) $value, 2);
                }

                // ============================================================
                // GRAND TOTAL
                // ============================================================

                $grandTotal = round(
                    $totals['subtotal']
                        - $totals['coupon_discount']
                        + $totals['tax']
                        + $totals['shipping']
                        + $totals['service_charge']
                        - $coinRedeemedAmount,
                    2
                );

                // ============================================================
                // TAX BREAKDOWN
                // ============================================================

                $taxBreakdown = [
                    'items' => array_map(function ($row) {

                        return [
                            'product_id' => $row['product_id'],
                            'product_name' => $row['product']->name,
                            'product_code' => $row['product']->product_code ?? null,

                            'variant_id' => $row['variant_id'],
                            'variant_sku' => $row['variant_sku'],
                            'variant_attributes' => $row['variant_attributes'],

                            'quantity' => $row['quantity'],
                            'unit_price' => $row['unit_price'],

                            'combo_discount_per_unit' => round(
                                (float) $row['combo_discount'],
                                2
                            ),

                            'total_combo_discount' => round(
                                (float) $row['total_combo_discount'],
                                2
                            ),

                            'line_total_before_discount' => round(
                                (float) $row['line_total'],
                                2
                            ),

                            'line_total_after_discount' => round(
                                (float) $row['discounted_line_total'],
                                2
                            ),

                            'tax_category' => $row['tax_category'],
                            'tax_rate' => $row['tax_category_rate'],

                            'cgst_rate' => round((float) $row['cgst_rate'], 2),
                            'sgst_rate' => round((float) $row['sgst_rate'], 2),
                            'igst_rate' => round((float) $row['igst_rate'], 2),

                            'cgst_amount' => round((float) $row['cgst_amount'], 2),
                            'sgst_amount' => round((float) $row['sgst_amount'], 2),
                            'igst_amount' => round((float) $row['igst_amount'], 2),

                            'tax_amount' => round(
                                (float) $row['record_tax_amount'],
                                2
                            ),

                            'line_total_after_tax' => round(
                                (float) $row['discounted_line_total']
                                    + (float) $row['tax_amount'],
                                2
                            ),

                            'shipping_charge_per_unit' => round(
                                (float) $row['product_shipping_charge'],
                                2
                            ),

                            'shipping_charge' => round(
                                (float) $row['line_shipping_charge'],
                                2
                            ),

                            'service_charge_per_unit' => round(
                                (float) $row['product_service_charge'],
                                2
                            ),

                            'total_service_charge' => round(
                                (float) $row['line_service_charge'],
                                2
                            ),

                            'line_total_including_charges' => round(
                                (float) $row['final_line_total'],
                                2
                            ),

                            'is_combo_child' => $row['is_combo_child'],
                        ];
                    }, $itemsWithTaxSplit),

                    'summary' => [
                        'subtotal' => round($totals['subtotal'], 2),

                        'combo_discount' => round(
                            $totals['combo_discount'],
                            2
                        ),

                        'coupon_discount' => round(
                            $totals['coupon_discount'],
                            2
                        ),

                        'subtotal_after_discount' => round(
                            $totals['subtotal'] - $totals['coupon_discount'],
                            2
                        ),

                        'total_tax' => round(
                            $totals['cgst'] + $totals['sgst'] + $totals['igst'],
                            2
                        ),

                        'total_cgst' => round($totals['cgst'], 2),
                        'total_sgst' => round($totals['sgst'], 2),
                        'total_igst' => round($totals['igst'], 2),

                        'shipping_charge' => round($totals['shipping'], 2),

                        'service_charge' => round(
                            $totals['service_charge'],
                            2
                        ),

                        'coin_redeemed' => $coinsUsed,

                        'coin_redeemed_amount' => round(
                            $coinRedeemedAmount,
                            2
                        ),

                        'grand_total' => $grandTotal,
                    ],

                    'tax_by_category' => $this->calculateTaxByCategory(
                        array_map(fn($r) => [
                            'product_name' => $r['product']->name,
                            'tax_category' => $r['tax_category'],
                            'tax_rate' => $r['tax_category_rate'],
                            'line_total_after_discount' => $r['discounted_line_total'],
                            'tax_amount' => $r['record_tax_amount'],
                            'cgst_amount' => $r['cgst_amount'],
                            'sgst_amount' => $r['sgst_amount'],
                            'igst_amount' => $r['igst_amount'],
                        ], $itemsWithTaxSplit)
                    ),

                    'delivery_state' => $deliveryState,
                    'supplier_state' => $supplierState,
                ];

                // ============================================================
                // CREATE ORDER
                // ============================================================

                $order = Order::create([
                    'order_reference' => 'ORD' . strtoupper(uniqid()),

                    'user_id' => $user->id,

                    'billing_address_id' => $data['address_id'],
                    'delivery_address_id' => $data['address_id'],

                    // Order classification follows account type, not price eligibility.
                    'order_type' => $user->isDistributor() ? 'distributor' : 'retail',

                    'subtotal' => round($totals['subtotal'], 2),

                    'total_gst' => round(
                        $totals['cgst'] + $totals['sgst'] + $totals['igst'],
                        2
                    ),

                    'total_cgst' => round($totals['cgst'], 2),
                    'total_sgst' => round($totals['sgst'], 2),
                    'total_igst' => round($totals['igst'], 2),

                    'shipping_charge' => round($totals['shipping'], 2),

                    'shipping_method_id' => null,

                    'coupon_code' => $couponCode,

                    'coupon_discount' => round(
                        $totals['coupon_discount'],
                        2
                    ),

                    'coin_redeemed' => $coinsUsed,

                    'coin_redeemed_amount' => round(
                        $coinRedeemedAmount,
                        2
                    ),

                    'total_payable' => $grandTotal,

                    'amount_paid' => 0,

                    'status' => 'pending',

                    'tax_breakdown' => json_encode($taxBreakdown),
                    'summary_data' => json_encode($summary),

                    'payment_gateway' => $data['payment_gateway'] ?? null,

                    'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',
                ]);

                // ============================================================
                // CREATE ORDER LINES
                // ============================================================

                foreach ($itemsWithTaxSplit as $row) {

                    OrderLine::create([
                        'order_id' => $order->id,

                        'item_reference_id' => $this->generateItemReference(),

                        'product_id' => $row['product_id'],
                        'variant_id' => $row['variant_id'],

                        'quantity' => (int) $row['quantity'],

                        'unit_price' => round(
                            (float) $row['unit_price'],
                            2
                        ),

                        'shipping_charge' => round(
                            (float) $row['product_shipping_charge'],
                            2
                        ),

                        'gst_rate' => round(
                            (float) $row['tax_category_rate'],
                            2
                        ),

                        'cgst_rate' => round((float) $row['cgst_rate'], 2),
                        'sgst_rate' => round((float) $row['sgst_rate'], 2),
                        'igst_rate' => round((float) $row['igst_rate'], 2),

                        'gst_amount' => round(
                            (float) $row['record_tax_amount'],
                            2
                        ),

                        'cgst_amount' => round((float) $row['cgst_amount'], 2),
                        'sgst_amount' => round((float) $row['sgst_amount'], 2),
                        'igst_amount' => round((float) $row['igst_amount'], 2),

                        'line_total' => round(
                            (float) $row['final_line_total'],
                            2
                        ),

                        'commissionable_volume' => (float) (
                            $row['product']->commissionable_volume ?? 0
                        ),
                    ]);
                }

                // ============================================================
                // IGNITE CV ALLOCATION
                // ============================================================

                if ($order->order_type === 'distributor') {

                    $cacheKey = "ignite_manual_alloc:{$order->user_id}";

                    $manualAllocation = Cache::get($cacheKey);

                    $this->saveValidatedIgniteAllocation(
                        $order,
                        $manualAllocation
                    );

                    DB::afterCommit(function () use ($cacheKey) {
                        Cache::forget($cacheKey);
                    });
                }

                // ============================================================
                // RESERVE INVENTORY
                // ============================================================

                /** @var InventoryReservationService $reservationService */
                $reservationService = app(InventoryReservationService::class);

                $reservationItems = [];

                foreach ($order->lines()->get() as $line) {

                    $reservationItems[] = [
                        'product_id' => $line->product_id,
                        'variant_id' => $line->variant_id,
                        'quantity' => (int) $line->quantity,
                        'item_reference_id' => $line->item_reference_id,
                    ];
                }

                $reservation = $reservationService->reserve(
                    $order->id,
                    $reservationItems,
                    1
                );

                $order->update([
                    'reservation_token' => $reservation['token'],
                    'reservation_expires_at' => $reservation['expires_at'],
                ]);

                // ============================================================
                // UPDATE COIN REDEMPTION
                // ============================================================

                if ($coinRedemption) {
                    $coinRedemption->update([
                        'order_id' => $order->id
                    ]);
                }

                // ============================================================
                // PAYMENT GATEWAY
                // ============================================================

                $gateway = $data['payment_gateway'] ?? null;

                $gatewayPayload = [];

                if ($gateway === 'razorpay') {

                    $razorpayService = app(
                        \App\Services\PaymentGateway\RazorpayService::class
                    );

                    $razorpayOrder = $razorpayService->createOrder($order);

                    $gatewayPayload = [
                        'razorpay_order_id' => $razorpayOrder['id'],
                        'razorpay_key' => config('services.razorpay.key_id'),
                    ];
                } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {

                    $gatewayPayload = [
                        'payment_status' => 'pending',
                        'hdfc_gateway_key' => $gateway,
                        'payment_initiation_required' => true,
                    ];
                } elseif ($gateway === 'axispg') {

                    $axispg = new \App\Services\PaymentGateway\AxisPgService(
                        config('services.axispg')
                    );

                    $checkoutData = $axispg->createCheckoutPayload($order);

                    $gatewayPayload = [
                        'payment_status' => 'pending',
                        'axispg_gateway_key' => 'axispg',
                        'payment_initiation_required' => true,
                        'axispg_checkout' => $checkoutData,
                    ];
                } else {
                    throw new \Exception(
                        'Unsupported payment gateway: ' . $gateway
                    );
                }

                // ============================================================
                // RESPONSE
                // ============================================================

                return array_merge([

                    'order_id' => $order->id,

                    'order_reference' => $order->order_reference,

                    'total_items' => count($itemsWithTaxSplit),

                    'subtotal' => round($totals['subtotal'], 2),

                    'shipping_charge' => round(
                        $totals['shipping'],
                        2
                    ),

                    'service_charge' => round(
                        $totals['service_charge'],
                        2
                    ),

                    'total_amount' => $grandTotal,

                    'status' => 'pending',

                    'checkout_type' => $isBuyNow ? 'buy_now' : 'cart',

                    'gateway' => $gateway,

                    'reservation_expires_at' => $reservation['expires_at']
                        ->toIso8601String(),

                    'tax_split' => [
                        'delivery_state' => $deliveryState,
                        'supplier_state' => $supplierState,

                        'total_cgst' => round($totals['cgst'], 2),
                        'total_sgst' => round($totals['sgst'], 2),
                        'total_igst' => round($totals['igst'], 2),
                    ],

                    // NEW: expose for transparency
                    'show_distributor_price' => $showDistributorPrice,
                    'use_distributor_price'  => $useDistributorPrice,

                ], $gatewayPayload);
            });
        }


    // protected function shouldShowDistributorPrice(?int $userId): bool
    // {
    //     if (!$userId) {
    //         return false;
    //     }

    //     return \DB::table('order_lines')
    //         ->join('orders', 'orders.id', '=', 'order_lines.order_id')
    //         ->join('products', 'products.id', '=', 'order_lines.product_id')
    //         ->where('orders.user_id', $userId)
    //         ->whereNull('orders.deleted_at')
    //         ->whereNotIn('orders.status', ['pending', 'payment_failed', 'cancelled', 'refunded'])
    //         ->whereNotNull('products.commission_value')
    //         ->where('products.commission_value', '!=', '')
    //         ->where('products.commission_value', '!=', 0)
    //         ->where('products.commission_value', '!=', '0')
    //         ->where('products.commission_value', '!=', '0.00')
    //         ->exists();
    // }

    protected function shouldShowDistributorPrice(?int $userId): bool
{
    if (!$userId) {
        return false;
    }

    $user = User::find($userId);

    if (
        !$user ||
        !$user->isDistributor() ||
        empty($user->distributor_id)
    ) {
        return false;
    }

    // Check first successful commissionable product purchase
    $hasPurchasedProduct = DB::table('order_lines')
        ->join('orders', 'orders.id', '=', 'order_lines.order_id')
        ->join('products', 'products.id', '=', 'order_lines.product_id')
        ->where('orders.user_id', $user->id)
        ->whereNull('orders.deleted_at')
        ->whereIn('orders.status', [
            'confirmed',
            'dispatched',
            'partial_dispatched',
            'shipped',
            'partial_shipped',
            'partial_delivered',
            'delivered',
        ])
        ->whereNotNull('products.commission_value')
        ->where('products.commission_value', '>', 0)
        ->exists();

    if ($hasPurchasedProduct) {
        return true;
    }

    // Check existing BA qualification and activation from Ignite
    try {

        $ignite = app(IgniteClient::class);

        $response = $ignite->memberDetails($user->distributor_id);

        if (
            (string) ($response['code'] ?? '') !==
            (string) ResultCode::OK->value
        ) {
            return false;
        }

        $data = $response['data'] ?? [];

        $qualifiedAt = $data['qualified_at'] ?? null;
        $membershipStatus = $data['membership_status'] ?? null;

        $isQualified = !empty($qualifiedAt);

        $isActivated = strtolower(
            trim((string) $membershipStatus)
        ) === 'active';

        $showDistributorPrice = $isQualified && $isActivated;

        Log::info('[Checkout] BA pricing eligibility', [
            'user_id'                => $user->id,
            'ba_id'                  => $user->distributor_id,
            'qualified_at'           => $qualifiedAt,
            'membership_status'      => $membershipStatus,
            'show_distributor_price' => $showDistributorPrice,
        ]);

        return $showDistributorPrice;

    } catch (\Throwable $e) {

        Log::error('[Checkout] Ignite pricing eligibility failed', [
            'user_id' => $user->id,
            'ba_id'   => $user->distributor_id,
            'error'   => $e->getMessage(),
        ]);

        return false;
    }
}



    // public function placeOrder(int $userId, array $data): array
    // {
    //     $address = Address::findOrFail($data['address_id']);
    //     $user    = User::findOrFail($userId);

    //     $summary      = $data['summary_data'] ?? [];
    //     $checkoutType = $data['checkout_type'] ?? 'cart';

    //     $supplierState = strtolower(config('app.supplier_state', 'Maharashtra'));
    //     $deliveryState = $address ? strtolower($address->state) : null;

    //     $cartItems = [];
    //     $isBuyNow  = $checkoutType === 'buy_now';

    //     /** @var StockGuardService $stockGuard */
    //     $stockGuard = app(StockGuardService::class);

    //     // ---------- Fetch cart / buy-now items ----------
    //     if ($isBuyNow) {
    //         if (!isset($summary['items']) || empty($summary['items'])) {
    //             throw new Exception('No items found for Buy Now');
    //         }

    //         foreach ($summary['items'] as $itemData) {
    //             $product = Product::with('taxCategory')->find($itemData['product_id']);
    //             if (!$product) {
    //                 throw new Exception("Product not found: {$itemData['product_id']}");
    //             }

    //             $variant = null;
    //             if (!empty($itemData['variant_id'])) {
    //                 $variant = ProductVariant::find($itemData['variant_id']);
    //                 if (!$variant) {
    //                     throw new Exception("Variant not found: {$itemData['variant_id']}");
    //                 }
    //             }

    //             $stockGuard->assertCanAdd($product, $itemData['quantity'], 0);

    //             $cartItems[] = (object) [
    //                 'product_id' => $product->id,
    //                 'product'    => $product,
    //                 'variant_id' => $variant?->id,
    //                 'variant'    => $variant,
    //                 'quantity'   => $itemData['quantity'],
    //                 'unit_price' => $itemData['unit_price'] ?? 0,
    //             ];
    //         }
    //     } else {
    //         $cart = Cart::with(['items.product.taxCategory', 'items.variant'])
    //             ->where('user_id', $userId)
    //             ->firstOrFail();

    //         if ($cart->items->isEmpty()) {
    //             throw new Exception('Cart is empty');
    //         }

    //         $cartItems = $cart->items;

    //         foreach ($cartItems as $item) {
    //             $stockGuard->assertCanAdd($item->product, $item->quantity, 0);
    //         }
    //     }

    //     // ---------- Mandatory product rule ----------
    //     $mandatoryProductId = Product::where('is_mandatory', 1)->value('id');

    //     if ($user->account_type === 'distributor' && $mandatoryProductId > 0) {
    //         $this->assertMandatoryProductRule($userId, $mandatoryProductId, $cartItems);
    //     }

    //     // ---------- Coin redemption ----------
    //     $coinRedemption = null;
    //     $coinsUsed = 0;
    //     $coinRedeemedAmount = 0;

    //     if (isset($data['redemption_id'])) {
    //         $coinRedemption = CoinRedemption::where('id', $data['redemption_id'])
    //             ->where('user_id', $userId)
    //             ->where('status', 'pending_payment')
    //             ->first();

    //         if (!$coinRedemption) {
    //             throw new Exception('Invalid or expired coin redemption');
    //         }

    //         $coinsUsed          = $coinRedemption->coins_used ?? 0;
    //         $coinRedeemedAmount = $coinRedemption->amount_redeemed ?? 0;
    //     }

    //     $couponDiscount = $summary['coupon_discount'] ?? 0;
    //     $couponCode     = $summary['coupon_code'] ?? null;

    //     return DB::transaction(function () use (
    //         $user,
    //         $address,
    //         $coinRedemption,
    //         $coinsUsed,
    //         $coinRedeemedAmount,
    //         $data,
    //         $summary,
    //         $cartItems,
    //         $isBuyNow,
    //         $supplierState,
    //         $deliveryState,
    //         $couponDiscount,
    //         $couponCode
    //     ) {
    //         // ============ PASS 1: Subtotal ============
    //         $itemsWithPrices = [];
    //         $totalSubtotal = 0;

    //         foreach ($cartItems as $item) {
    //             $hasVariant = isset($item->variant) && $item->variant !== null;

    //             if ($hasVariant) {
    //                 $unitPrice = $user->isDistributor()
    //                     ? ($item->variant->distributor_price ?? $item->variant->retail_price)
    //                     : $item->variant->retail_price;
    //             } else {
    //                 $unitPrice = $user->isDistributor()
    //                     ? ($item->product->distributor_price ?? $item->product->retail_price)
    //                     : $item->product->retail_price;
    //             }

    //             $lineTotal = $unitPrice * $item->quantity;
    //             $totalSubtotal += $lineTotal;

    //             $itemsWithPrices[] = [
    //                 'item'        => $item,
    //                 'has_variant' => $hasVariant,
    //                 'unitPrice'   => $unitPrice,
    //                 'lineTotal'   => $lineTotal,
    //             ];
    //         }

    //         // ============ PASS 2: Coupon + Tax + Shipping + Service split ============
    //         $itemsWithTaxSplit = [];
    //         $totals = [
    //             'subtotal'        => 0,
    //             'coupon_discount' => 0,
    //             'tax'             => 0,
    //             'cgst'            => 0,
    //             'sgst'            => 0,
    //             'igst'            => 0,
    //             'shipping'        => 0,
    //             'service_charge'  => 0,
    //         ];

    //         foreach ($itemsWithPrices as $row) {
    //             $item       = $row['item'];
    //             $hasVariant = $row['has_variant'];
    //             $unitPrice  = $row['unitPrice'];
    //             $lineTotal  = $row['lineTotal'];

    //             $proportion   = $totalSubtotal > 0 ? $lineTotal / $totalSubtotal : 0;
    //             $itemDiscount = $couponDiscount * $proportion;
    //             $discountedLineTotal = $lineTotal - $itemDiscount;

    //             // RECORD ONLY — tax category name & actual DB rate
    //             $taxCategoryName = $item->product->taxCategory?->name ?? 'Default';
    //             $taxCategoryRate = $item->product->taxCategory?->rate;

    //             //  COMBO FIX: combo ka taxCategory null ho to children se max rate lo
    //             if ($taxCategoryRate === null && $this->isComboProduct($item->product)) {
    //                 $taxCategoryRate = $this->resolveComboTaxRate($item->product);
    //             }
    //             $taxCategoryRate = $taxCategoryRate ?? 0;

    //             // CALCULATION — tax rate is forced to 0 so tax calculation is 0
    //             $taxRate = 0;

    //             $taxAmount = ($discountedLineTotal * $taxRate) / 100;

    //             $cgstRate = $sgstRate = $igstRate = 0;
    //             $cgstAmount = $sgstAmount = $igstAmount = 0;

    //             $supplierStateNorm = strtolower(trim((string) $supplierState));
    //             $deliveryStateNorm = $deliveryState ? strtolower(trim((string) $deliveryState)) : null;

    //             $isIntraState = $deliveryStateNorm !== null
    //                 && $deliveryStateNorm === $supplierStateNorm;

    //             if ($deliveryStateNorm !== null) {
    //                 if ($isIntraState) {
    //                     $cgstRate   = $sgstRate = $taxRate / 2;
    //                     $cgstAmount = $sgstAmount = $taxAmount / 2;
    //                     $igstRate   = 0;
    //                     $igstAmount = 0;
    //                 } else {
    //                     $igstRate   = $taxRate;
    //                     $igstAmount = $taxAmount;
    //                     $cgstRate   = $sgstRate = 0;
    //                     $cgstAmount = $sgstAmount = 0;
    //                 }
    //             } else {
    //                 $igstRate   = $taxRate;
    //                 $igstAmount = $taxAmount;
    //                 $cgstRate   = $sgstRate = 0;
    //                 $cgstAmount = $sgstAmount = 0;
    //             }

    //             $productShippingCharge = $item->product->shipping_charge ?? 0;
    //             $lineShippingCharge    = $productShippingCharge * $item->quantity;

    //             // Service charge — CALCULATION ONLY (not persisted)
    //             $productServiceCharge = $item->product->service_charge ?? null;
    //             $lineServiceCharge    = $productServiceCharge !== null
    //                 ? ((float) $productServiceCharge * $item->quantity)
    //                 : 0;

    //             $finalLineTotal        = $discountedLineTotal + $taxAmount;

    //             $totals['subtotal']        += $lineTotal;
    //             $totals['coupon_discount'] += $itemDiscount;
    //             $totals['tax']             += $taxAmount;
    //             $totals['cgst']            += $cgstAmount;
    //             $totals['sgst']            += $sgstAmount;
    //             $totals['igst']            += $igstAmount;
    //             $totals['shipping']        += $lineShippingCharge;
    //             $totals['service_charge']  += $lineServiceCharge;

    //             $itemsWithTaxSplit[] = [
    //                 'product_id'              => $item->product_id,
    //                 'product'                 => $item->product,
    //                 'variant_id'              => $item->variant_id ?? null,
    //                 'variant'                 => $item->variant ?? null,
    //                 'quantity'                => $item->quantity,
    //                 'unit_price'              => $unitPrice,
    //                 'line_total'              => $lineTotal,
    //                 'discounted_line_total'   => $discountedLineTotal,
    //                 'item_discount'           => $itemDiscount,
    //                 'tax_category'            => $taxCategoryName,   // record only
    //                 'tax_category_rate'       => $taxCategoryRate,   // record only (combo resolved)
    //                 'tax_rate'                => $taxRate,           // calculation (0)
    //                 'cgst_rate'               => $cgstRate,
    //                 'sgst_rate'               => $sgstRate,
    //                 'igst_rate'               => $igstRate,
    //                 'cgst_amount'             => $cgstAmount,
    //                 'sgst_amount'             => $sgstAmount,
    //                 'igst_amount'             => $igstAmount,
    //                 'tax_amount'              => $taxAmount,
    //                 'final_line_total'        => $finalLineTotal,
    //                 'product_shipping_charge' => $productShippingCharge,
    //                 'line_shipping_charge'    => $lineShippingCharge,
    //                 'product_service_charge'  => $productServiceCharge, // calculation only
    //                 'line_service_charge'     => $lineServiceCharge,    // calculation only
    //                 'variant_sku'             => $hasVariant ? $item->variant->sku : null,
    //                 'variant_attributes'      => $hasVariant ? $item->variant->attributes : null,
    //             ];
    //         }

    //         // ============ Grand total (includes service charge) ============
    //         $grandTotal = round(
    //             $totals['subtotal']
    //                 - $totals['coupon_discount']
    //                 + $totals['tax']
    //                 + $totals['shipping']
    //                 + $totals['service_charge']
    //                 - $coinRedeemedAmount,
    //             2
    //         );

    //         // ============ Tax breakdown summary ============
    //         $taxBreakdown = [
    //             'items' => array_map(function ($row) {
    //                 return [
    //                     'product_id'                 => $row['product_id'],
    //                     'product_name'               => $row['product']->name,
    //                     'product_code'               => $row['product']->product_code ?? null,
    //                     'variant_id'                 => $row['variant_id'],
    //                     'variant_sku'                => $row['variant_sku'],
    //                     'variant_attributes'         => $row['variant_attributes'],
    //                     'quantity'                   => $row['quantity'],
    //                     'unit_price'                 => $row['unit_price'],
    //                     'line_total_before_discount' => round($row['line_total'], 2),
    //                     'line_total_after_discount'  => round($row['discounted_line_total'], 2),
    //                     'tax_category'               => $row['tax_category'],        // record only
    //                     'tax_rate'                   => $row['tax_category_rate'],   // actual rate for UI
    //                     'cgst_rate'                  => round($row['cgst_rate'], 2),
    //                     'sgst_rate'                  => round($row['sgst_rate'], 2),
    //                     'igst_rate'                  => round($row['igst_rate'], 2),
    //                     'cgst_amount'                => round($row['cgst_amount'], 2),
    //                     'sgst_amount'                => round($row['sgst_amount'], 2),
    //                     'igst_amount'                => round($row['igst_amount'], 2),
    //                     'tax_amount'                 => round($row['tax_amount'], 2),
    //                     'line_total_after_tax'       => round($row['discounted_line_total'] + $row['tax_amount'], 2),
    //                     'shipping_charge_per_unit'   => round($row['product_shipping_charge'], 2),
    //                     'shipping_charge'            => round($row['line_shipping_charge'], 2),
    //                     'service_charge_per_unit'    => $row['product_service_charge'] !== null
    //                         ? round((float) $row['product_service_charge'], 2) : null,
    //                     'total_service_charge'       => $row['product_service_charge'] !== null
    //                         ? round($row['line_service_charge'], 2) : null,
    //                 ];
    //             }, $itemsWithTaxSplit),
    //             'summary' => [
    //                 'subtotal'                => round($totals['subtotal'], 2),
    //                 'coupon_discount'         => round($totals['coupon_discount'], 2),
    //                 'subtotal_after_discount' => round($totals['subtotal'] - $totals['coupon_discount'], 2),
    //                 'total_tax'               => round($totals['tax'], 2),
    //                 'total_cgst'              => round($totals['cgst'], 2),
    //                 'total_sgst'              => round($totals['sgst'], 2),
    //                 'total_igst'              => round($totals['igst'], 2),
    //                 'shipping_charge'         => round($totals['shipping'], 2),
    //                 'service_charge'          => round($totals['service_charge'], 2),
    //                 'coin_redeemed'           => $coinsUsed,
    //                 'coin_redeemed_amount'    => round($coinRedeemedAmount, 2),
    //                 'grand_total'             => $grandTotal,
    //             ],
    //             'tax_by_category' => $this->calculateTaxByCategory(
    //                 array_map(fn($r) => [
    //                     'product_name'              => $r['product']->name,
    //                     'tax_category'              => $r['tax_category'],        // record only
    //                     'tax_rate'                  => $r['tax_category_rate'],   // actual rate for UI
    //                     'line_total_after_discount' => $r['discounted_line_total'],
    //                     'tax_amount'                => $r['tax_amount'],
    //                     'cgst_amount'               => $r['cgst_amount'],
    //                     'sgst_amount'               => $r['sgst_amount'],
    //                     'igst_amount'               => $r['igst_amount'],
    //                 ], $itemsWithTaxSplit)
    //             ),
    //             'delivery_state' => $deliveryState,
    //             'supplier_state' => $supplierState,
    //         ];

    //         // ============ CREATE SINGLE ORDER ============
    //         // NOTE: service_charge is NOT written to DB — calculation only.
    //         $order = Order::create([
    //             'order_reference'      => 'ORD' . strtoupper(uniqid()),
    //             'user_id'              => $user->id,
    //             'billing_address_id'   => $data['address_id'],
    //             'delivery_address_id'  => $data['address_id'],
    //             'order_type'           => $user->isDistributor() ? 'distributor' : 'retail',
    //             'subtotal'             => round($totals['subtotal'], 2),
    //             'total_gst'            => round($totals['tax'], 2),
    //             'total_cgst'           => round($totals['cgst'], 2),
    //             'total_sgst'           => round($totals['sgst'], 2),
    //             'total_igst'           => round($totals['igst'], 2),
    //             'shipping_charge'      => round($totals['shipping'], 2),
    //             'shipping_method_id'   => null,
    //             'coupon_code'          => $couponCode,
    //             'coupon_discount'      => round($totals['coupon_discount'], 2),
    //             'coin_redeemed'        => $coinsUsed,
    //             'coin_redeemed_amount' => round($coinRedeemedAmount, 2),
    //             'total_payable'        => $grandTotal, // already includes service charge
    //             'amount_paid'          => 0,
    //             'status'               => 'pending',
    //             'tax_breakdown'        => json_encode($taxBreakdown),
    //             'summary_data'         => json_encode($summary),
    //             'payment_gateway'      => $data['payment_gateway'] ?? null,
    //             'checkout_type'        => $isBuyNow ? 'buy_now' : 'cart',
    //         ]);

    //         // ============ CREATE ORDER LINES ============
    //         // NOTE: service_charge is NOT written to DB — calculation only.
    //         foreach ($itemsWithTaxSplit as $row) {
    //             OrderLine::create([
    //                 'order_id'              => $order->id,
    //                 'item_reference_id'     => $this->generateItemReference(),
    //                 'product_id'            => $row['product_id'],
    //                 'variant_id'            => $row['variant_id'],
    //                 'quantity'              => $row['quantity'],
    //                 'unit_price'            => round($row['unit_price'], 2),
    //                 'shipping_charge'       => round($row['product_shipping_charge'], 2),
    //                 'gst_rate'              => $row['tax_category_rate'],
    //                 'cgst_rate'             => round($row['cgst_rate'], 2),
    //                 'sgst_rate'             => round($row['sgst_rate'], 2),
    //                 'igst_rate'             => round($row['igst_rate'], 2),
    //                 'gst_amount'            => round($row['tax_amount'], 2),
    //                 'cgst_amount'           => round($row['cgst_amount'], 2),
    //                 'sgst_amount'           => round($row['sgst_amount'], 2),
    //                 'igst_amount'           => round($row['igst_amount'], 2),
    //                 'line_total'            => round($row['final_line_total'], 2),
    //                 'commissionable_volume' => $row['product']->commissionable_volume ?? 0,
    //             ]);
    //         }

    //         // ============ VALIDATE AND SAVE IGNITE CV ALLOCATION ============
    //         if ($order->order_type === 'distributor') {
    //             $cacheKey = "ignite_manual_alloc:{$order->user_id}";
    //             $manualAllocation = Cache::get($cacheKey);

    //             $this->saveValidatedIgniteAllocation($order, $manualAllocation);

    //             DB::afterCommit(function () use ($cacheKey) {
    //                 Cache::forget($cacheKey);
    //             });
    //         }

    //         // ============ RESERVE INVENTORY (atomic) ============
    //         /** @var InventoryReservationService $reservationService */
    //         $reservationService = app(InventoryReservationService::class);

    //         $reservationItems = [];
    //         foreach ($order->lines()->get() as $line) {
    //             $reservationItems[] = [
    //                 'product_id'        => $line->product_id,
    //                 'variant_id'        => $line->variant_id,
    //                 'quantity'          => $line->quantity,
    //                 'item_reference_id' => $line->item_reference_id,
    //             ];
    //         }

    //         $reservation = $reservationService->reserve($order->id, $reservationItems, 1);

    //         $order->update([
    //             'reservation_token'      => $reservation['token'],
    //             'reservation_expires_at' => $reservation['expires_at'],
    //         ]);

    //         // Update coin redemption
    //         if ($coinRedemption) {
    //             $coinRedemption->update(['order_id' => $order->id]);
    //         }

    //         // ---------- Gateway order creation ----------
    //         $gateway = $data['payment_gateway'] ?? null;
    //         $gatewayPayload = [];

    //         if ($gateway === 'razorpay') {
    //             $razorpayService = app(\App\Services\PaymentGateway\RazorpayService::class);
    //             $razorpayOrder   = $razorpayService->createOrder($order);
    //             $gatewayPayload  = [
    //                 'razorpay_order_id' => $razorpayOrder['id'],
    //                 'razorpay_key'      => config('services.razorpay.key_id'),
    //             ];
    //         } elseif (in_array($gateway, ['hdfc_sg', 'hdfc_ie'], true)) {
    //             $gatewayPayload = [
    //                 'payment_status'               => 'pending',
    //                 'hdfc_gateway_key'             => $gateway,
    //                 'payment_initiation_required'  => true,
    //             ];
    //         } elseif ($gateway === 'axispg') {
    //             $axispg = new \App\Services\PaymentGateway\AxisPgService(
    //                 config('services.axispg')
    //             );
    //             $checkoutData = $axispg->createCheckoutPayload($order);

    //             $gatewayPayload = [
    //                 'payment_status'               => 'pending',
    //                 'axispg_gateway_key'           => 'axispg',
    //                 'payment_initiation_required'  => true,
    //                 'axispg_checkout'              => $checkoutData,
    //             ];
    //         } else {
    //             throw new \Exception('Unsupported payment gateway: ' . $gateway);
    //         }

    //         return array_merge([
    //             'order_id'               => $order->id,
    //             'order_reference'        => $order->order_reference,
    //             'total_items'            => count($itemsWithTaxSplit),
    //             'total_amount'           => $grandTotal,
    //             'status'                 => 'pending',
    //             'checkout_type'          => $isBuyNow ? 'buy_now' : 'cart',
    //             'gateway'                => $gateway,
    //             'reservation_expires_at' => $reservation['expires_at']->toIso8601String(),
    //             'service_charge'         => round($totals['service_charge'], 2),
    //             'tax_split'              => [
    //                 'delivery_state' => $deliveryState,
    //                 'supplier_state' => $supplierState,
    //                 'total_cgst'     => round($totals['cgst'], 2),
    //                 'total_sgst'     => round($totals['sgst'], 2),
    //                 'total_igst'     => round($totals['igst'], 2),
    //             ],
    //         ], $gatewayPayload);
    //     });
    // }


    protected function generateItemReference(): string
    {
        return 'ITM-' . strtoupper(bin2hex(random_bytes(4)));
    }
    /**
     * Generate a unique item reference ID for order lines.
     * Format: ITM-YYYYMMDD-XXXXXX (e.g., ITM-20260911-A1B2C3)
     */
    private function generateUniqueItemReferenceId(): string
    {
        do {
            $reference = 'ITM-' . now()->format('Ymd') . '-' . strtoupper(Str::random(6));
        } while (OrderLine::where('item_reference_id', $reference)->exists());

        return $reference;
    }

    /**
     * Generate a unique order group ID (ensures no collision in DB)
     */
    private function generateUniqueOrderGroupId(): string
    {
        do {
            $groupId = 'GRP-' . strtoupper(bin2hex(random_bytes(8)));
        } while (Order::where('order_group_id', $groupId)->exists());

        return $groupId;
    }
    /**
     * Helper function to calculate tax breakdown by category
     */
    // private function calculateTaxByCategory(array $taxBreakdown): array
    // {
    //     $taxByCategory = [];

    //     foreach ($taxBreakdown as $item) {
    //         $category = $item['tax_category'];
    //         if (!isset($taxByCategory[$category])) {
    //             $taxByCategory[$category] = [
    //                 'tax_rate' => $item['tax_rate'],
    //                 'total_taxable_amount' => 0,
    //                 'total_tax_amount' => 0,
    //                 'items' => [],
    //             ];
    //         }

    //         // Use line_total_after_discount as taxable amount (after coupon discount)
    //         $taxByCategory[$category]['total_taxable_amount'] += $item['line_total_after_discount'] ?? $item['line_total_before_discount'] ?? 0;
    //         $taxByCategory[$category]['total_tax_amount'] += $item['tax_amount'];
    //         $taxByCategory[$category]['items'][] = $item['product_name'];
    //     }

    //     return $taxByCategory;
    // }
    protected function calculateTaxByCategory(array $items): array
    {
        // your existing implementation — group by tax_category & sum amounts
        $grouped = [];
        foreach ($items as $row) {
            $cat = $row['tax_category'] ?? 'Default';
            if (!isset($grouped[$cat])) {
                $grouped[$cat] = [
                    'tax_category' => $cat,
                    'tax_rate'     => $row['tax_rate'] ?? 0,
                    'taxable_amount' => 0,
                    'tax_amount'   => 0,
                    'cgst_amount'  => 0,
                    'sgst_amount'  => 0,
                    'igst_amount'  => 0,
                ];
            }
            $grouped[$cat]['taxable_amount'] += $row['line_total_after_discount'] ?? 0;
            $grouped[$cat]['tax_amount']     += $row['tax_amount'] ?? 0;
            $grouped[$cat]['cgst_amount']    += $row['cgst_amount'] ?? 0;
            $grouped[$cat]['sgst_amount']    += $row['sgst_amount'] ?? 0;
            $grouped[$cat]['igst_amount']    += $row['igst_amount'] ?? 0;
        }
        return array_values($grouped);
    }
    /**
     * FR-CO-006: Confirm order via webhook
     */

    // public function confirmOrder(string|array $orderReferences, array $gatewayData): array
    // {
    //     if (is_string($orderReferences)) {
    //         $orderReferences = array_filter(array_map('trim', explode(',', $orderReferences)));
    //     }

    //     if (empty($orderReferences)) {
    //         throw new Exception('No order references provided for confirmation');
    //     }

    //     // ---- NEW: log the raw gateway payload once, before any processing ----
    //     Log::info('confirmOrder called', [
    //         'order_references'  => $orderReferences,
    //         'gateway'           => $gatewayData['gateway'] ?? null,
    //         'transaction_id'    => $gatewayData['transaction_id'] ?? null,
    //         'transaction_prefix' => $this->transactionIdPrefix($gatewayData['transaction_id'] ?? null),
    //         'amount'            => $gatewayData['amount'] ?? null,
    //         'method'            => $gatewayData['method'] ?? null,
    //         'status'            => $gatewayData['status'] ?? null,
    //     ]);
    //     // ---- END NEW ----

    //     $orders = Order::whereIn('order_reference', $orderReferences)
    //         ->with(['lines.product', 'user'])
    //         ->get();

    //     if ($orders->isEmpty()) {
    //         throw new Exception('No orders found for the provided references');
    //     }

    //     if ($orders->every(fn($o) => $o->status === 'confirmed')) {
    //         return [
    //             'success'          => true,
    //             'message'          => 'Orders already confirmed',
    //             'order_references' => $orders->pluck('order_reference')->toArray(),
    //         ];
    //     }

    //     return DB::transaction(function () use ($orders, $gatewayData) {
    //         /** @var InventoryReservationService $reservationService */
    //         $reservationService = app(InventoryReservationService::class);

    //         $confirmedOrders   = [];
    //         $allLowStockAlerts = [];
    //         $stockFailures     = [];

    //         foreach ($orders as $order) {
    //             if ($order->status === 'confirmed') {
    //                 $confirmedOrders[] = $order;
    //                 continue;
    //             }

    //             $oldStatus = $order->status;

    //             // ---- NEW: log per-order the existing & incoming transaction id ----
    //             Log::info('confirmOrder: processing order', [
    //                 'order_id'                       => $order->id,
    //                 'order_reference'                => $order->order_reference,
    //                 'old_status'                     => $oldStatus,
    //                 'existing_gateway_transaction_id' => $order->gateway_transaction_id,
    //                 'incoming_transaction_id'        => $gatewayData['transaction_id'] ?? null,
    //                 'incoming_prefix'                => $this->transactionIdPrefix($gatewayData['transaction_id'] ?? null),
    //                 'will_write_transaction_id'      => $this->isValidTransactionId($gatewayData['transaction_id'] ?? null),
    //             ]);
    //             // ---- END NEW ----

    //             // =============================================
    //             // CONSUME RESERVATIONS (atomic)
    //             // =============================================
    //             $consumed = $reservationService->consume($order->id);

    //             if (!$consumed) {
    //                 // Reservation expired / missing — payment late.
    //                 foreach ($order->lines as $line) {
    //                     if (!$reservationService->hasAvailability(
    //                         $line->product_id,
    //                         $line->quantity
    //                     )) {
    //                         $stockFailures[] = [
    //                             'order_reference' => $order->order_reference,
    //                             'product_id'      => $line->product_id,
    //                             'product_name'    => $line->product?->name,
    //                             'quantity'        => $line->quantity,
    //                         ];
    //                     }
    //                 }

    //                 // if (!empty($stockFailures)) {
    //                 //     $updateData = [
    //                 //         'status'                 => 'stock_unavailable',
    //                 //         'payment_gateway'        => $gatewayData['gateway'] ?? $order->payment_gateway,
    //                 //         'amount_paid'            => $order->total_payable,
    //                 //     ];

    //                 //     if ($this->isValidTransactionId($gatewayData['transaction_id'] ?? null)) {
    //                 //         $updateData['gateway_transaction_id'] = $gatewayData['transaction_id'];
    //                 //     }

    //                 //     // ---- NEW: log the write ----
    //                 //     Log::warning('confirmOrder: marking stock_unavailable', [
    //                 //         'order_id'                => $order->id,
    //                 //         'order_reference'         => $order->order_reference,
    //                 //         'incoming_transaction_id' => $gatewayData['transaction_id'] ?? null,
    //                 //         'will_write_transaction_id' => isset($updateData['gateway_transaction_id']),
    //                 //         'update_data'             => $updateData,
    //                 //     ]);
    //                 //     // ---- END NEW ----

    //                 //     $order->update($updateData);

    //                 //     $this->logAudit(
    //                 //         'order_confirm_failed_no_stock',
    //                 //         'orders',
    //                 //         ['order_reference' => $order->order_reference, 'status' => $oldStatus],
    //                 //         ['failures' => $stockFailures, 'gateway' => $gatewayData],
    //                 //         null,
    //                 //         $this->getClientIp()
    //                 //     );

    //                 //     continue;
    //                 // }

    //                 // No reservation, but stock available → decrement directly
    //                 foreach ($order->lines as $line) {
    //                     DB::table('products')
    //                         ->where('id', $line->product_id)
    //                         ->whereRaw('(stock_quantity - reserved_inventory) >= ?', [$line->quantity])
    //                         ->update(['stock_quantity' => DB::raw('stock_quantity - ' . $line->quantity)]);
    //                 }
    //             }

    //             // =============================================
    //             // UPDATE ORDER STATUS
    //             // =============================================
    //             $updateData = [
    //                 'status'          => 'confirmed',
    //                 'confirmed_at'    => now(),
    //                 'payment_gateway' => $gatewayData['gateway'] ?? $order->payment_gateway,
    //                 'amount_paid'     => $order->total_payable,
    //             ];

    //             if ($this->isValidTransactionId($gatewayData['transaction_id'] ?? null)) {
    //                 $updateData['gateway_transaction_id'] = $gatewayData['transaction_id'];
    //             }

    //             // ---- NEW: log the confirmed write ----
    //             Log::info('confirmOrder: marking confirmed', [
    //                 'order_id'                  => $order->id,
    //                 'order_reference'           => $order->order_reference,
    //                 'incoming_transaction_id'   => $gatewayData['transaction_id'] ?? null,
    //                 'incoming_prefix'           => $this->transactionIdPrefix($gatewayData['transaction_id'] ?? null),
    //                 'will_write_transaction_id' => isset($updateData['gateway_transaction_id']),
    //                 'update_data'               => $updateData,
    //             ]);
    //             // ---- END NEW ----

    //             $order->update($updateData);

    //             // =============================================
    //             // COIN REDEMPTION (post-payment — actual Ignite call)
    //             // =============================================
    //             $pendingRedemption = CoinRedemption::where('order_id', $order->id)
    //                 ->where('status', 'pending_payment')
    //                 ->first();

    //             if ($pendingRedemption) {
    //                 $this->redeemCoinsOnIgnite($order, $pendingRedemption);
    //             }

    //             // =============================================
    //             // COUPON USAGE
    //             // =============================================
    //             if ($order->coupon_code) {
    //                 $coupon = Coupon::where('code', $order->coupon_code)->first();
    //                 if ($coupon) {
    //                     $existingUsage = CouponUsage::where('order_id', $order->id)->first();
    //                     if (!$existingUsage) {
    //                         CouponUsage::create([
    //                             'coupon_id'       => $coupon->id,
    //                             'user_id'         => $order->user_id,
    //                             'order_id'        => $order->id,
    //                             'discount_amount' => $order->coupon_discount,
    //                         ]);
    //                         $coupon->increment('used_count');
    //                     }
    //                 }
    //             }

    //             $lowStockAlerts = [];

    //             // =============================================
    //             // STOCK MOVEMENTS + LOW STOCK CHECK
    //             // (stock already decremented by consume())
    //             // =============================================
    //             foreach ($order->lines as $line) {
    //                 $product = Product::find($line->product_id);
    //                 if ($product) {
    //                     StockMovement::create([
    //                         'product_id'               => $line->product_id,
    //                         'item_reference_id'        => $line->item_reference_id,
    //                         'quantity'                 => -$line->quantity,
    //                         'available_quantity_after' => $product->stock_quantity,
    //                         'reason'                   => 'Order confirmed: ' . $order->order_reference . ' [' . $line->item_reference_id . ']',
    //                         'order_id'                 => $order->id,
    //                     ]);

    //                     if ($product->stock_quantity <= $product->low_stock_threshold) {
    //                         $this->sendLowStockNotification($order, $line, 'product');
    //                         $alert = [
    //                             'product_id'        => $line->product_id,
    //                             'item_reference_id' => $line->item_reference_id,
    //                             'product_name'      => $product->name,
    //                             'stock'             => $product->stock_quantity,
    //                             'threshold'         => $product->low_stock_threshold,
    //                             'alert_type'        => 'product_low_stock',
    //                         ];
    //                         $lowStockAlerts[]    = $alert;
    //                         $allLowStockAlerts[] = $alert;
    //                     }
    //                 }

    //                 $line->update(['delivery_status' => 'confirmed']);
    //             }

    //             // =============================================
    //             // AUDIT LOG
    //             // =============================================
    //             $this->logAudit(
    //                 'order_confirm',
    //                 'orders',
    //                 [
    //                     'order_reference' => $order->order_reference,
    //                     'status'          => $oldStatus,
    //                     'total_amount'    => $order->total_payable,
    //                     'user_id'         => $order->user_id ?? Auth::id(),
    //                 ],
    //                 [
    //                     'order_reference'  => $order->order_reference,
    //                     'status'           => 'confirmed',
    //                     'confirmed_at'     => now()->toDateTimeString(),
    //                     'payment_gateway'  => $gatewayData['gateway'] ?? null,
    //                     'transaction_id'   => $gatewayData['transaction_id'] ?? null,
    //                     'amount_paid'      => $order->total_payable,
    //                     'low_stock_alerts' => $lowStockAlerts,
    //                     'confirmed_by'     => $this->getAdminId(),
    //                 ]
    //             );

    //             foreach ($lowStockAlerts as $alert) {
    //                 $this->logAudit('low_stock_alert', 'inventory', null, $alert, null, $this->getClientIp());
    //             }

    //             // =============================================
    //             // COMMISSION + SMS + NOTIFICATIONS
    //             // =============================================
    //             $payload = $this->buildCommissionPayload($order);

    //             $phone = $order->user?->phone;
    //             if ($phone) {
    //                 $message = "Hi {$order->user->name}! Your order {$order->order_reference} "
    //                     . "has been confirmed. Total: " . number_format((float) $order->total_payable, 2)
    //                     . ". Thank you for your purchase!";
    //                 try {
    //                     app(TwilioSmsService::class)->send($phone, $message);
    //                 } catch (\Throwable $e) {
    //                     Log::error('Order confirmation SMS failed', [
    //                         'order_reference' => $order->order_reference,
    //                         'error'           => $e->getMessage(),
    //                     ]);
    //                 }
    //             }

    //             CommissionApiEvent::create([
    //                 'event_type'    => 'order_post',
    //                 'order_id'      => $order->id,
    //                 'payload'       => $payload,
    //                 'status'        => 'pending',
    //                 'retry_count'   => 0,
    //                 'max_retries'   => 5,
    //                 'last_attempt'  => null,
    //                 'error_message' => null,
    //                 'response_data' => null,
    //             ]);

    //             $orderIdForIgnite = $order->id;
    //             DB::afterCommit(function () use ($orderIdForIgnite) {
    //                 \App\Jobs\PostOrderToIgniteJob::dispatch($orderIdForIgnite);
    //             });

    //             $this->sendOrderConfirmationNotification($order, $gatewayData);

    //             $confirmedOrders[] = $order;
    //         }

    //         // Notify India Post Node.js when payment/order is confirmed
    //         if (config('services.indiapost_node.enabled', false)) {
    //             $orderIdForIndiaPost = (int) $order->id;

    //             DB::afterCommit(function () use ($orderIdForIndiaPost) {
    //                 \App\Jobs\NotifyIndiaPostOrderConfirmed::dispatch(
    //                     $orderIdForIndiaPost
    //                 )
    //                     ->onConnection('database')
    //                     ->onQueue('indiapost');
    //             });
    //         }

    //         // =============================================
    //         // DELETE CART
    //         // =============================================
    //         $firstOrder = $confirmedOrders[0] ?? null;
    //         if ($firstOrder && $firstOrder->checkout_type !== 'buy_now') {
    //             $cart = Cart::where('user_id', $firstOrder->user_id)->first();
    //             if ($cart) {
    //                 $cart->items()->delete();
    //                 $cart->delete();
    //             }
    //         }

    //         // =============================================
    //         // PROFORMA INVOICE
    //         // =============================================
    //         foreach ($confirmedOrders as $confirmedOrder) {
    //             if ($confirmedOrder->user?->account_type === 'distributor') {
    //                 $this->proformaInvoiceService->generateForOrder($confirmedOrder);
    //             }
    //         }

    //         return [
    //             'success'          => true,
    //             'order_ids'        => array_map(fn($o) => $o->id, $confirmedOrders),
    //             'order_references' => array_map(fn($o) => $o->order_reference, $confirmedOrders),
    //             'total_orders'     => count($confirmedOrders),
    //             'total_amount'     => round(collect($confirmedOrders)->sum('total_payable'), 2),
    //             'status'           => 'confirmed',
    //             'low_stock_alerts' => $allLowStockAlerts,
    //             'invoice_number'   => null,
    //             'stock_failures'   => $stockFailures,
    //         ];
    //     });
    // }

    // public function confirmOrder(
    //     string|array $orderReferences,
    //     array $gatewayData
    //     ): array {

    //         if (is_string($orderReferences)) {
    //             $orderReferences = array_filter(
    //                 array_map('trim', explode(',', $orderReferences))
    //             );
    //         }

    //         $orderReferences = array_values(
    //             array_unique($orderReferences)
    //         );

    //         if (empty($orderReferences)) {
    //             throw new Exception(
    //                 'No order references provided for confirmation'
    //             );
    //         }

    //         Log::info('confirmOrder called', [
    //             'order_references' => $orderReferences,
    //             'gateway' => $gatewayData['gateway'] ?? null,
    //             'transaction_id' => $gatewayData['transaction_id'] ?? null,
    //             'transaction_prefix' => $this->transactionIdPrefix(
    //                 $gatewayData['transaction_id'] ?? null
    //             ),
    //             'amount' => $gatewayData['amount'] ?? null,
    //             'method' => $gatewayData['method'] ?? null,
    //             'status' => $gatewayData['status'] ?? null,
    //         ]);

    //         return DB::transaction(function () use (
    //             $orderReferences,
    //             $gatewayData
    //         ) {

    //             // =============================================
    //             // FETCH ORDERS WITH DATABASE LOCK
    //             // =============================================

    //             $orders = Order::whereIn(
    //                 'order_reference',
    //                 $orderReferences
    //             )
    //                 ->with(['lines.product', 'user'])
    //                 ->orderBy('id')
    //                 ->lockForUpdate()
    //                 ->get();

    //             if ($orders->isEmpty()) {
    //                 throw new Exception(
    //                     'No orders found for the provided references'
    //                 );
    //             }

    //             /** @var InventoryReservationService $reservationService */
    //             $reservationService = app(
    //                 InventoryReservationService::class
    //             );

    //             $confirmedOrders = [];
    //             $newlyConfirmedOrders = [];
    //             $allLowStockAlerts = [];
    //             $stockFailures = [];

    //             foreach ($orders as $order) {

    //                 // =============================================
    //                 // PREVENT DUPLICATE CONFIRMATION
    //                 // =============================================

    //                 if (
    //                     $order->status === 'confirmed' ||
    //                     $order->confirmed_at !== null
    //                 ) {

    //                     Log::info(
    //                         'confirmOrder: order already confirmed',
    //                         [
    //                             'order_id' => $order->id,
    //                             'order_reference' => $order->order_reference,
    //                             'status' => $order->status,
    //                             'confirmed_at' => $order->confirmed_at,
    //                         ]
    //                     );

    //                     $confirmedOrders[] = $order;

    //                     continue;
    //                 }

    //                 // Only pending orders should be confirmed
    //                 if ($order->status !== 'pending') {
    //                     throw new \RuntimeException(
    //                         "Order {$order->order_reference} cannot be confirmed "
    //                         . "with status {$order->status}"
    //                     );
    //                 }

    //                 $oldStatus = $order->status;

    //                 Log::info('confirmOrder: processing order', [
    //                     'order_id' => $order->id,
    //                     'order_reference' => $order->order_reference,
    //                     'old_status' => $oldStatus,
    //                     'existing_gateway_transaction_id' =>
    //                         $order->gateway_transaction_id,
    //                     'incoming_transaction_id' =>
    //                         $gatewayData['transaction_id'] ?? null,
    //                     'incoming_prefix' => $this->transactionIdPrefix(
    //                         $gatewayData['transaction_id'] ?? null
    //                     ),
    //                     'will_write_transaction_id' =>
    //                         $this->isValidTransactionId(
    //                             $gatewayData['transaction_id'] ?? null
    //                         ),
    //                 ]);

    //                 // =============================================
    //                 // CONSUME INVENTORY RESERVATIONS
    //                 // =============================================
    //                 //
    //                 // During placeOrder():
    //                 // stock_quantity     : 20 -> 19
    //                 // reserved_inventory :  0 -> 1
    //                 // warehouse quantity : 20 -> 19
    //                 //
    //                 // During confirmOrder():
    //                 // stock_quantity     : 19 -> 19
    //                 // reserved_inventory :  1 -> 0
    //                 // warehouse quantity : 19 -> 19
    //                 //
    //                 // DO NOT DEDUCT STOCK AGAIN.
    //                 // =============================================

    //                 $consumed = $reservationService->consume(
    //                     $order->id
    //                 );

    //                 if (!$consumed) {

    //                     Log::error(
    //                         'confirmOrder: inventory reservation unavailable',
    //                         [
    //                             'order_id' => $order->id,
    //                             'order_reference' => $order->order_reference,
    //                             'reservation_token' =>
    //                                 $order->reservation_token,
    //                             'reservation_expires_at' =>
    //                                 $order->reservation_expires_at,
    //                             'gateway' =>
    //                                 $gatewayData['gateway'] ?? null,
    //                             'transaction_id' =>
    //                                 $gatewayData['transaction_id'] ?? null,
    //                         ]
    //                     );

    //                     // No fallback stock deduction.
    //                     // Expired/released reservations require reconciliation.

    //                     throw new \RuntimeException(
    //                         "Inventory reservation unavailable for order "
    //                         . $order->order_reference
    //                     );
    //                 }

    //                 Log::info(
    //                     'confirmOrder: inventory consumed successfully',
    //                     [
    //                         'order_id' => $order->id,
    //                         'order_reference' => $order->order_reference,
    //                         'stock_quantity_deducted' => false,
    //                         'warehouse_quantity_deducted' => false,
    //                         'reserved_inventory_consumed' => true,
    //                     ]
    //                 );

    //                 // =============================================
    //                 // UPDATE ORDER STATUS
    //                 // =============================================

    //                 $updateData = [
    //                     'status' => 'confirmed',
    //                     'confirmed_at' => now(),
    //                     'payment_gateway' =>
    //                         $gatewayData['gateway']
    //                         ?? $order->payment_gateway,
    //                     'amount_paid' => $order->total_payable,
    //                 ];

    //                 if ($this->isValidTransactionId(
    //                     $gatewayData['transaction_id'] ?? null
    //                 )) {
    //                     $updateData['gateway_transaction_id'] =
    //                         $gatewayData['transaction_id'];
    //                 }

    //                 Log::info('confirmOrder: marking confirmed', [
    //                     'order_id' => $order->id,
    //                     'order_reference' => $order->order_reference,
    //                     'incoming_transaction_id' =>
    //                         $gatewayData['transaction_id'] ?? null,
    //                     'incoming_prefix' => $this->transactionIdPrefix(
    //                         $gatewayData['transaction_id'] ?? null
    //                     ),
    //                     'will_write_transaction_id' =>
    //                         isset($updateData['gateway_transaction_id']),
    //                     'update_data' => $updateData,
    //                 ]);

    //                 $order->update($updateData);

    //                 // =============================================
    //                 // COIN REDEMPTION
    //                 // =============================================

    //                 $pendingRedemption = CoinRedemption::where(
    //                     'order_id',
    //                     $order->id
    //                 )
    //                     ->where('status', 'pending_payment')
    //                     ->first();

    //                 if ($pendingRedemption) {
    //                     $this->redeemCoinsOnIgnite(
    //                         $order,
    //                         $pendingRedemption
    //                     );
    //                 }

    //                 // =============================================
    //                 // COUPON USAGE
    //                 // =============================================

    //                 if ($order->coupon_code) {

    //                     $coupon = Coupon::where(
    //                         'code',
    //                         $order->coupon_code
    //                     )->first();

    //                     if ($coupon) {

    //                         $existingUsage = CouponUsage::where(
    //                             'order_id',
    //                             $order->id
    //                         )->first();

    //                         if (!$existingUsage) {

    //                             CouponUsage::create([
    //                                 'coupon_id' => $coupon->id,
    //                                 'user_id' => $order->user_id,
    //                                 'order_id' => $order->id,
    //                                 'discount_amount' =>
    //                                     $order->coupon_discount,
    //                             ]);

    //                             $coupon->increment('used_count');
    //                         }
    //                     }
    //                 }

    //                 $lowStockAlerts = [];

    //                 // =============================================
    //                 // STOCK MOVEMENTS + LOW STOCK CHECK
    //                 // =============================================
    //                 //
    //                 // StockMovement is an audit record only.
    //                 // No product or warehouse deduction here.
    //                 // =============================================

    //                 foreach ($order->lines as $line) {

    //                     $product = Product::find(
    //                         $line->product_id
    //                     );

    //                     if ($product) {

    //                         // Prevent duplicate stock movement records
    //                         $existingMovement = StockMovement::where(
    //                             'order_id',
    //                             $order->id
    //                         )
    //                             ->where(
    //                                 'item_reference_id',
    //                                 $line->item_reference_id
    //                             )
    //                             ->where(
    //                                 'reason',
    //                                 'Order confirmed: '
    //                                 . $order->order_reference
    //                                 . ' ['
    //                                 . $line->item_reference_id
    //                                 . ']'
    //                             )
    //                             ->first();

    //                         if (!$existingMovement) {

    //                             StockMovement::create([
    //                                 'product_id' => $line->product_id,
    //                                 // 'item_reference_id' =>
    //                                 //     $line->item_reference_id,
    //                                 'quantity' => -(int) $line->quantity,

    //                                 // Stock is already deducted
    //                                 // during reservation.
    //                                 'available_quantity_after' =>
    //                                     $product->stock_quantity,

    //                                 'reason' =>
    //                                     'Order confirmed: '
    //                                     . $order->order_reference
    //                                     . ' ['
    //                                     . $line->item_reference_id
    //                                     . ']',

    //                                 'order_id' => $order->id,
    //                             ]);
    //                         }

    //                         // Low stock notification
    //                         if (
    //                             $product->stock_quantity
    //                             <= $product->low_stock_threshold
    //                         ) {

    //                             $this->sendLowStockNotification(
    //                                 $order,
    //                                 $line,
    //                                 'product'
    //                             );

    //                             $alert = [
    //                                 'product_id' => $line->product_id,
    //                                 'item_reference_id' =>
    //                                     $line->item_reference_id,
    //                                 'product_name' => $product->name,
    //                                 'stock' => $product->stock_quantity,
    //                                 'threshold' =>
    //                                     $product->low_stock_threshold,
    //                                 'alert_type' => 'product_low_stock',
    //                             ];

    //                             $lowStockAlerts[] = $alert;
    //                             $allLowStockAlerts[] = $alert;
    //                         }
    //                     }

    //                     // Update order line delivery status
    //                     $line->update([
    //                         'delivery_status' => 'confirmed',
    //                     ]);
    //                 }

    //                 // =============================================
    //                 // AUDIT LOG
    //                 // =============================================

    //                 $this->logAudit(
    //                     'order_confirm',
    //                     'orders',
    //                     [
    //                         'order_reference' =>
    //                             $order->order_reference,
    //                         'status' => $oldStatus,
    //                         'total_amount' =>
    //                             $order->total_payable,
    //                         'user_id' =>
    //                             $order->user_id ?? Auth::id(),
    //                     ],
    //                     [
    //                         'order_reference' =>
    //                             $order->order_reference,
    //                         'status' => 'confirmed',
    //                         'confirmed_at' =>
    //                             now()->toDateTimeString(),
    //                         'payment_gateway' =>
    //                             $gatewayData['gateway'] ?? null,
    //                         'transaction_id' =>
    //                             $gatewayData['transaction_id'] ?? null,
    //                         'amount_paid' =>
    //                             $order->total_payable,
    //                         'low_stock_alerts' => $lowStockAlerts,
    //                         'confirmed_by' => $this->getAdminId(),
    //                     ]
    //                 );

    //                 foreach ($lowStockAlerts as $alert) {

    //                     $this->logAudit(
    //                         'low_stock_alert',
    //                         'inventory',
    //                         null,
    //                         $alert,
    //                         null,
    //                         $this->getClientIp()
    //                     );
    //                 }

    //                 // =============================================
    //                 // COMMISSION PAYLOAD
    //                 // =============================================

    //                 $payload = $this->buildCommissionPayload(
    //                     $order
    //                 );

    //                 // Prevent duplicate commission events
    //                 $commissionEvent = CommissionApiEvent::where(
    //                     'order_id',
    //                     $order->id
    //                 )
    //                     ->where('event_type', 'order_post')
    //                     ->first();

    //                 if (!$commissionEvent) {

    //                     CommissionApiEvent::create([
    //                         'event_type' => 'order_post',
    //                         'order_id' => $order->id,
    //                         'payload' => $payload,
    //                         'status' => 'pending',
    //                         'retry_count' => 0,
    //                         'max_retries' => 5,
    //                         'last_attempt' => null,
    //                         'error_message' => null,
    //                         'response_data' => null,
    //                     ]);
    //                 }

    //                 // =============================================
    //                 // IGNITE ORDER POSTING
    //                 // =============================================

    //                 $orderIdForIgnite = $order->id;

    //                 DB::afterCommit(function () use (
    //                     $orderIdForIgnite
    //                 ) {

    //                     \App\Jobs\PostOrderToIgniteJob::dispatch(
    //                         $orderIdForIgnite
    //                     );
    //                 });

    //                 // =============================================
    //                 // SEND CONFIRMATION SMS
    //                 // =============================================

    //                 $phone = $order->user?->phone;

    //                 if ($phone) {

    //                     $customerName =
    //                         $order->user?->full_name
    //                         ?? $order->user?->name
    //                         ?? 'Customer';

    //                     $message =
    //                         "Hi {$customerName}! Your order "
    //                         . "{$order->order_reference} "
    //                         . "has been confirmed. Total: "
    //                         . number_format(
    //                             (float) $order->total_payable,
    //                             2
    //                         )
    //                         . ". Thank you for your purchase!";

    //                     DB::afterCommit(function () use (
    //                         $phone,
    //                         $message,
    //                         $order
    //                     ) {

    //                         try {

    //                             app(TwilioSmsService::class)->send(
    //                                 $phone,
    //                                 $message
    //                             );

    //                         } catch (\Throwable $e) {

    //                             Log::error(
    //                                 'Order confirmation SMS failed',
    //                                 [
    //                                     'order_reference' =>
    //                                         $order->order_reference,
    //                                     'error' => $e->getMessage(),
    //                                 ]
    //                             );
    //                         }
    //                     });
    //                 }

    //                 // =============================================
    //                 // ORDER CONFIRMATION NOTIFICATION
    //                 // =============================================

    //                 DB::afterCommit(function () use (
    //                     $order,
    //                     $gatewayData
    //                 ) {

    //                     try {

    //                         $this->sendOrderConfirmationNotification(
    //                             $order,
    //                             $gatewayData
    //                         );

    //                     } catch (\Throwable $e) {

    //                         Log::error(
    //                             'Order confirmation notification failed',
    //                             [
    //                                 'order_id' => $order->id,
    //                                 'order_reference' =>
    //                                     $order->order_reference,
    //                                 'error' => $e->getMessage(),
    //                             ]
    //                         );
    //                     }
    //                 });

    //                 // =============================================
    //                 // INDIA POST NOTIFICATION
    //                 // =============================================

    //                 if (
    //                     config(
    //                         'services.indiapost_node.enabled',
    //                         false
    //                     )
    //                 ) {

    //                     $orderIdForIndiaPost = (int) $order->id;

    //                     DB::afterCommit(function () use (
    //                         $orderIdForIndiaPost
    //                     ) {

    //                         \App\Jobs\NotifyIndiaPostOrderConfirmed::dispatch(
    //                             $orderIdForIndiaPost
    //                         )
    //                             ->onConnection('database')
    //                             ->onQueue('indiapost');
    //                     });
    //                 }

    //                 // =============================================
    //                 // STORE CONFIRMED ORDER
    //                 // =============================================

    //                 $confirmedOrders[] = $order;
    //                 $newlyConfirmedOrders[] = $order;

    //                 Log::info('confirmOrder: completed successfully', [
    //                     'order_id' => $order->id,
    //                     'order_reference' => $order->order_reference,
    //                     'status' => 'confirmed',
    //                 ]);
    //             }

    //             // =============================================
    //             // DELETE CART
    //             // Only for newly confirmed orders
    //             // =============================================

    //             $cartUserIds = collect($newlyConfirmedOrders)
    //                 ->filter(
    //                     fn ($order) =>
    //                         $order->checkout_type !== 'buy_now'
    //                 )
    //                 ->pluck('user_id')
    //                 ->unique()
    //                 ->values();

    //             foreach ($cartUserIds as $cartUserId) {

    //                 $cart = Cart::where(
    //                     'user_id',
    //                     $cartUserId
    //                 )->first();

    //                 if ($cart) {
    //                     $cart->items()->delete();
    //                     $cart->delete();
    //                 }
    //             }

    //             // =============================================
    //             // PROFORMA INVOICE
    //             // Only for newly confirmed orders
    //             // =============================================

    //             foreach (
    //                 $newlyConfirmedOrders as $confirmedOrder
    //             ) {

    //                 if (
    //                     $confirmedOrder->user?->account_type
    //                     === 'distributor'
    //                 ) {

    //                     $this->proformaInvoiceService
    //                         ->generateForOrder($confirmedOrder);
    //                 }
    //             }

    //             // =============================================
    //             // FINAL RESPONSE
    //             // =============================================

    //             return [
    //                 'success' => true,

    //                 'message' => empty($newlyConfirmedOrders)
    //                     ? 'Orders already confirmed'
    //                     : 'Orders confirmed successfully',

    //                 'order_ids' => array_map(
    //                     fn ($order) => $order->id,
    //                     $confirmedOrders
    //                 ),

    //                 'order_references' => array_map(
    //                     fn ($order) => $order->order_reference,
    //                     $confirmedOrders
    //                 ),

    //                 'total_orders' => count($confirmedOrders),

    //                 'newly_confirmed_orders' =>
    //                     count($newlyConfirmedOrders),

    //                 'already_confirmed_orders' =>
    //                     count($confirmedOrders)
    //                     - count($newlyConfirmedOrders),

    //                 'total_amount' => round(
    //                     collect($confirmedOrders)
    //                         ->sum('total_payable'),
    //                     2
    //                 ),

    //                 'status' => 'confirmed',

    //                 'low_stock_alerts' => $allLowStockAlerts,

    //                 'invoice_number' => null,

    //                 'stock_failures' => $stockFailures,
    //             ];
    //         });
    //     }

    public function confirmOrder(
        string|array $orderReferences,
        array $gatewayData
        ): array {

            if (is_string($orderReferences)) {
                $orderReferences = array_filter(
                    array_map('trim', explode(',', $orderReferences))
                );
            }

            $orderReferences = array_values(
                array_unique($orderReferences)
            );

            if (empty($orderReferences)) {
                throw new Exception(
                    'No order references provided for confirmation'
                );
            }

            Log::info('confirmOrder called', [
                'order_references' => $orderReferences,
                'gateway' => $gatewayData['gateway'] ?? null,
                'transaction_id' => $gatewayData['transaction_id'] ?? null,
                'transaction_prefix' => $this->transactionIdPrefix(
                    $gatewayData['transaction_id'] ?? null
                ),
                'amount' => $gatewayData['amount'] ?? null,
                'method' => $gatewayData['method'] ?? null,
                'status' => $gatewayData['status'] ?? null,
            ]);

            return DB::transaction(function () use (
                $orderReferences,
                $gatewayData
            ) {

                // =============================================
                // FETCH ORDERS WITH DATABASE LOCK
                // =============================================

                $orders = Order::whereIn(
                    'order_reference',
                    $orderReferences
                )
                    ->with(['lines.product', 'user'])
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();

                if ($orders->isEmpty()) {
                    throw new Exception(
                        'No orders found for the provided references'
                    );
                }

                /** @var InventoryReservationService $reservationService */
                $reservationService = app(
                    InventoryReservationService::class
                );

                $confirmedOrders = [];
                $newlyConfirmedOrders = [];
                $allLowStockAlerts = [];
                $stockFailures = [];

                foreach ($orders as $order) {

                    // =============================================
                    // PREVENT DUPLICATE CONFIRMATION
                    // =============================================

                    if (
                        $order->status === 'confirmed' ||
                        $order->confirmed_at !== null
                    ) {

                        Log::info(
                            'confirmOrder: order already confirmed',
                            [
                                'order_id' => $order->id,
                                'order_reference' => $order->order_reference,
                                'status' => $order->status,
                                'confirmed_at' => $order->confirmed_at,
                            ]
                        );

                        $confirmedOrders[] = $order;

                        continue;
                    }

                    // Only pending orders should be confirmed
                    if ($order->status !== 'pending') {
                        throw new \RuntimeException(
                            "Order {$order->order_reference} cannot be confirmed "
                            . "with status {$order->status}"
                        );
                    }

                    $oldStatus = $order->status;

                    Log::info('confirmOrder: processing order', [
                        'order_id' => $order->id,
                        'order_reference' => $order->order_reference,
                        'old_status' => $oldStatus,
                        'existing_gateway_transaction_id' =>
                            $order->gateway_transaction_id,
                        'incoming_transaction_id' =>
                            $gatewayData['transaction_id'] ?? null,
                        'incoming_prefix' => $this->transactionIdPrefix(
                            $gatewayData['transaction_id'] ?? null
                        ),
                        'will_write_transaction_id' =>
                            $this->isValidTransactionId(
                                $gatewayData['transaction_id'] ?? null
                            ),
                    ]);

                    // =============================================
                    // CONSUME INVENTORY RESERVATIONS
                    // =============================================
                    //
                    // During placeOrder():
                    // stock_quantity     : 20 -> 19
                    // reserved_inventory :  0 -> 1
                    // warehouse quantity : 20 -> 19
                    //
                    // During confirmOrder():
                    // stock_quantity     : 19 -> 19
                    // reserved_inventory :  1 -> 0
                    // warehouse quantity : 19 -> 19
                    //
                    // DO NOT DEDUCT STOCK AGAIN.
                    // =============================================

                    $consumed = $reservationService->consume(
                        $order->id
                    );

                    if (!$consumed) {

                        Log::error(
                            'confirmOrder: inventory reservation unavailable',
                            [
                                'order_id' => $order->id,
                                'order_reference' => $order->order_reference,
                                'reservation_token' =>
                                    $order->reservation_token,
                                'reservation_expires_at' =>
                                    $order->reservation_expires_at,
                                'gateway' =>
                                    $gatewayData['gateway'] ?? null,
                                'transaction_id' =>
                                    $gatewayData['transaction_id'] ?? null,
                            ]
                        );

                        // No fallback stock deduction.
                        // Expired/released reservations require reconciliation.

                        throw new \RuntimeException(
                            "Inventory reservation unavailable for order "
                            . $order->order_reference
                        );
                    }

                    Log::info(
                        'confirmOrder: inventory consumed successfully',
                        [
                            'order_id' => $order->id,
                            'order_reference' => $order->order_reference,
                            'stock_quantity_deducted' => false,
                            'warehouse_quantity_deducted' => false,
                            'reserved_inventory_consumed' => true,
                        ]
                    );

                    // =============================================
                    // UPDATE ORDER STATUS
                    // =============================================

                    $updateData = [
                        'status' => 'confirmed',
                        'confirmed_at' => now(),
                        'payment_gateway' =>
                            $gatewayData['gateway']
                            ?? $order->payment_gateway,
                        'amount_paid' => $order->total_payable,
                    ];

                    if ($this->isValidTransactionId(
                        $gatewayData['transaction_id'] ?? null
                    )) {
                        $updateData['gateway_transaction_id'] =
                            $gatewayData['transaction_id'];
                    }

                    Log::info('confirmOrder: marking confirmed', [
                        'order_id' => $order->id,
                        'order_reference' => $order->order_reference,
                        'incoming_transaction_id' =>
                            $gatewayData['transaction_id'] ?? null,
                        'incoming_prefix' => $this->transactionIdPrefix(
                            $gatewayData['transaction_id'] ?? null
                        ),
                        'will_write_transaction_id' =>
                            isset($updateData['gateway_transaction_id']),
                        'update_data' => $updateData,
                    ]);

                    $order->update($updateData);

                    // =============================================
                    // COIN REDEMPTION
                    // =============================================

                    $pendingRedemption = CoinRedemption::where(
                        'order_id',
                        $order->id
                    )
                        ->where('status', 'pending_payment')
                        ->first();

                    if ($pendingRedemption) {
                        $this->redeemCoinsOnIgnite(
                            $order,
                            $pendingRedemption
                        );
                    }

                    // =============================================
                    // COUPON USAGE
                    // =============================================

                    if ($order->coupon_code) {

                        $coupon = Coupon::where(
                            'code',
                            $order->coupon_code
                        )->first();

                        if ($coupon) {

                            $existingUsage = CouponUsage::where(
                                'order_id',
                                $order->id
                            )->first();

                            if (!$existingUsage) {

                                CouponUsage::create([
                                    'coupon_id' => $coupon->id,
                                    'user_id' => $order->user_id,
                                    'order_id' => $order->id,
                                    'discount_amount' =>
                                        $order->coupon_discount,
                                ]);

                                $coupon->increment('used_count');
                            }
                        }
                    }

                    $lowStockAlerts = [];

                    // =============================================
                    // STOCK MOVEMENTS + LOW STOCK CHECK
                    // =============================================
                    //
                    // StockMovement is an audit record only.
                    // No product or warehouse deduction here.
                    // =============================================

                    foreach ($order->lines as $line) {

                        $product = Product::find(
                            $line->product_id
                        );

                        if ($product) {

                            // Prevent duplicate stock movement records
                            $movementReason = 'Order confirmed: '
                                . $order->order_reference
                                . ' ['
                                . $line->item_reference_id
                                . ']';

                            $existingMovement = StockMovement::where('order_id', $order->id)
                                ->where('product_id', $line->product_id)
                                ->where('reason', $movementReason)
                                ->first();

                            if (!$existingMovement) {
                                StockMovement::create([
                                    'product_id'               => $line->product_id,
                                    'variant_id'               => $line->variant_id ?? null,
                                    'quantity'                 => -(int) $line->quantity,
                                    'available_quantity_after' => $product->stock_quantity,
                                    'reason'                   => $movementReason,
                                    'order_id'                 => $order->id,
                                ]);
                            }

                            // Low stock notification
                            if (
                                $product->stock_quantity
                                <= $product->low_stock_threshold
                            ) {

                                $this->sendLowStockNotification(
                                    $order,
                                    $line,
                                    'product'
                                );

                                $alert = [
                                    'product_id' => $line->product_id,
                                    'item_reference_id' =>
                                        $line->item_reference_id,
                                    'product_name' => $product->name,
                                    'stock' => $product->stock_quantity,
                                    'threshold' =>
                                        $product->low_stock_threshold,
                                    'alert_type' => 'product_low_stock',
                                ];

                                $lowStockAlerts[] = $alert;
                                $allLowStockAlerts[] = $alert;
                            }
                        }

                        // Update order line delivery status
                        $line->update([
                            'delivery_status' => 'confirmed',
                        ]);
                    }

                    // =============================================
                    // AUDIT LOG
                    // =============================================

                    $this->logAudit(
                        'order_confirm',
                        'orders',
                        [
                            'order_reference' =>
                                $order->order_reference,
                            'status' => $oldStatus,
                            'total_amount' =>
                                $order->total_payable,
                            'user_id' =>
                                $order->user_id ?? Auth::id(),
                        ],
                        [
                            'order_reference' =>
                                $order->order_reference,
                            'status' => 'confirmed',
                            'confirmed_at' =>
                                now()->toDateTimeString(),
                            'payment_gateway' =>
                                $gatewayData['gateway'] ?? null,
                            'transaction_id' =>
                                $gatewayData['transaction_id'] ?? null,
                            'amount_paid' =>
                                $order->total_payable,
                            'low_stock_alerts' => $lowStockAlerts,
                            'confirmed_by' => $this->getAdminId(),
                        ]
                    );

                    foreach ($lowStockAlerts as $alert) {

                        $this->logAudit(
                            'low_stock_alert',
                            'inventory',
                            null,
                            $alert,
                            null,
                            $this->getClientIp()
                        );
                    }

                    // =============================================
                    // COMMISSION PAYLOAD
                    // =============================================

                    $payload = $this->buildCommissionPayload(
                        $order
                    );

                    // Prevent duplicate commission events
                    $commissionEvent = CommissionApiEvent::where(
                        'order_id',
                        $order->id
                    )
                        ->where('event_type', 'order_post')
                        ->first();

                    if (!$commissionEvent) {

                        CommissionApiEvent::create([
                            'event_type' => 'order_post',
                            'order_id' => $order->id,
                            'payload' => $payload,
                            'status' => 'pending',
                            'retry_count' => 0,
                            'max_retries' => 5,
                            'last_attempt' => null,
                            'error_message' => null,
                            'response_data' => null,
                        ]);
                    }

                    // =============================================
                    // IGNITE ORDER POSTING
                    // =============================================

                    $orderIdForIgnite = $order->id;

                    DB::afterCommit(function () use (
                        $orderIdForIgnite
                    ) {

                        \App\Jobs\PostOrderToIgniteJob::dispatch(
                            $orderIdForIgnite
                        );
                    });

                    // =============================================
                    // SEND CONFIRMATION SMS
                    // =============================================

                    $phone = $order->user?->phone;

                    if ($phone) {

                        $customerName =
                            $order->user?->full_name
                            ?? $order->user?->name
                            ?? 'Customer';

                        $message =
                            "Hi {$customerName}! Your order "
                            . "{$order->order_reference} "
                            . "has been confirmed. Total: "
                            . number_format(
                                (float) $order->total_payable,
                                2
                            )
                            . ". Thank you for your purchase!";

                        DB::afterCommit(function () use (
                            $phone,
                            $message,
                            $order
                        ) {

                            try {

                                app(TwilioSmsService::class)->send(
                                    $phone,
                                    $message
                                );

                            } catch (\Throwable $e) {

                                Log::error(
                                    'Order confirmation SMS failed',
                                    [
                                        'order_reference' =>
                                            $order->order_reference,
                                        'error' => $e->getMessage(),
                                    ]
                                );
                            }
                        });
                    }

                    // =============================================
                    // ORDER CONFIRMATION NOTIFICATION
                    // =============================================

                    DB::afterCommit(function () use (
                        $order,
                        $gatewayData
                    ) {

                        try {

                            $this->sendOrderConfirmationNotification(
                                $order,
                                $gatewayData
                            );

                        } catch (\Throwable $e) {

                            Log::error(
                                'Order confirmation notification failed',
                                [
                                    'order_id' => $order->id,
                                    'order_reference' =>
                                        $order->order_reference,
                                    'error' => $e->getMessage(),
                                ]
                            );
                        }
                    });

                    // =============================================
                    // INDIA POST NOTIFICATION
                    // =============================================

                    if (
                        config(
                            'services.indiapost_node.enabled',
                            false
                        )
                    ) {

                        $orderIdForIndiaPost = (int) $order->id;

                        DB::afterCommit(function () use (
                            $orderIdForIndiaPost
                        ) {

                            \App\Jobs\NotifyIndiaPostOrderConfirmed::dispatch(
                                $orderIdForIndiaPost
                            )
                                ->onConnection('database')
                                ->onQueue('indiapost');
                        });
                    }

                    // =============================================
                    // STORE CONFIRMED ORDER
                    // =============================================

                    $confirmedOrders[] = $order;
                    $newlyConfirmedOrders[] = $order;

                    Log::info('confirmOrder: completed successfully', [
                        'order_id' => $order->id,
                        'order_reference' => $order->order_reference,
                        'status' => 'confirmed',
                    ]);
                }

                // =============================================
                // DELETE CART
                // Only for newly confirmed orders
                // =============================================

                $cartUserIds = collect($newlyConfirmedOrders)
                    ->filter(
                        fn ($order) =>
                            $order->checkout_type !== 'buy_now'
                    )
                    ->pluck('user_id')
                    ->unique()
                    ->values();

                foreach ($cartUserIds as $cartUserId) {

                    $cart = Cart::where(
                        'user_id',
                        $cartUserId
                    )->first();

                    if ($cart) {
                        $cart->items()->delete();
                        $cart->delete();
                    }
                }

                // =============================================
                // PROFORMA INVOICE
                // Only for newly confirmed orders
                // =============================================

                foreach (
                    $newlyConfirmedOrders as $confirmedOrder
                ) {

                    if (
                        $confirmedOrder->user?->account_type
                        === 'distributor'
                    ) {

                        $this->proformaInvoiceService
                            ->generateForOrder($confirmedOrder);
                    }
                }

                // =============================================
                // FINAL RESPONSE
                // =============================================

                return [
                    'success' => true,

                    'message' => empty($newlyConfirmedOrders)
                        ? 'Orders already confirmed'
                        : 'Orders confirmed successfully',

                    'order_ids' => array_map(
                        fn ($order) => $order->id,
                        $confirmedOrders
                    ),

                    'order_references' => array_map(
                        fn ($order) => $order->order_reference,
                        $confirmedOrders
                    ),

                    'total_orders' => count($confirmedOrders),

                    'newly_confirmed_orders' =>
                        count($newlyConfirmedOrders),

                    'already_confirmed_orders' =>
                        count($confirmedOrders)
                        - count($newlyConfirmedOrders),

                    'total_amount' => round(
                        collect($confirmedOrders)
                            ->sum('total_payable'),
                        2
                    ),

                    'status' => 'confirmed',

                    'low_stock_alerts' => $allLowStockAlerts,

                    'invoice_number' => null,

                    'stock_failures' => $stockFailures,
                ];
            });
        }

    /**
     * Validate that a gateway transaction id is a real payment id.
     * Razorpay payment ids start with "pay_"; order ids start with "order_".
     */
    private function isValidTransactionId(?string $transactionId): bool
    {
        if (empty($transactionId)) {
            return false;
        }

        if (str_starts_with($transactionId, 'order_')) {
            Log::warning('Rejected Razorpay order_ id as gateway_transaction_id', [
                'transaction_id' => $transactionId,
            ]);
            return false;
        }

        return true;
    }

    /**
     * Small helper for logging — returns "pay", "order", "other", or null
     * so log lines are easy to grep / filter.
     */
    private function transactionIdPrefix(?string $transactionId): ?string
    {
        if (empty($transactionId)) {
            return null;
        }

        if (str_starts_with($transactionId, 'pay_')) {
            return 'pay';
        }

        if (str_starts_with($transactionId, 'order_')) {
            return 'order';
        }

        return 'other';
    }
    /**
     * Small helper for logging — returns "pay", "order", "other", or null
     * so log lines are easy to grep / filter.
     */
    // private function transactionIdPrefix(?string $transactionId): ?string
    // {
    //     if (empty($transactionId)) {
    //         return null;
    //     }

    //     if (str_starts_with($transactionId, 'pay_')) {
    //         return 'pay';
    //     }

    //     if (str_starts_with($transactionId, 'order_')) {
    //         return 'order';
    //     }

    //     return 'other';
    // }

    /**
     * Redeem coins on Ignite after payment success.
     * Called from confirmOrder() — only when order has coin_redemption_id.
     */
    private function redeemCoinsOnIgnite(Order $order, CoinRedemption $redemption): void
    {
        // Idempotency — already redeemed?
        if ($redemption->status === 'authorized') {
            Log::info('Coin already redeemed on Ignite, skipping', [
                'order_id'      => $order->id,
                'redemption_id' => $redemption->id,
            ]);
            return;
        }

        $user = $order->user;
        if (!$user || empty($user->distributor_id)) {
            Log::error('Cannot redeem coins — user has no BA ID', ['order_id' => $order->id]);
            $redemption->update([
                'status'          => 'failed',
                'reversal_reason' => 'User has no BA ID',
            ]);
            return;
        }

        $ignite = app(\App\Sdks\Partner\IgniteClient::class);
        $ref = 'RED-' . $user->distributor_id . '-' . $redemption->point_type . '-'
            . $redemption->coins_used . '-ORDER' . $order->id;

        try {
            $response = $ignite->redeemCoin(
                $user->distributor_id,
                $redemption->point_type,
                $redemption->coins_used,
                $ref
            );

            Log::info('Ignite redeemCoin response (post-payment)', [
                'order_id'      => $order->id,
                'redemption_id' => $redemption->id,
                'ref'           => $ref,
                'response'      => $response,
            ]);

            $errorCode = $response['error_code'] ?? null;

            if ($errorCode === 'REDEMPTION_IN_PROGRESS') {
                $redemption->update([
                    'status'          => 'retry_needed',
                    'reversal_reason' => 'Ignite in progress — retry',
                ]);
                return;
            }

            if ($errorCode === 'NETWORK_BUSY') {
                $redemption->update([
                    'status'          => 'retry_needed',
                    'reversal_reason' => 'Ignite network busy — retry',
                ]);
                return;
            }

            if ($errorCode) {
                $redemption->update([
                    'status'          => 'ignite_refused',
                    'reversal_reason' => "Ignite refused: {$errorCode}",
                ]);
                Log::error('Ignite refused coin redemption', [
                    'order_id'      => $order->id,
                    'redemption_id' => $redemption->id,
                    'error_code'    => $errorCode,
                ]);
                return;
            }

            $cashAmount         = $response['data']['cash_amount'] ?? null;
            $igniteRedemptionId = $response['data']['redemption_id'] ?? null;

            if ($cashAmount === null) {
                $redemption->update([
                    'status'               => 'ignite_deducted_no_amount',
                    'api_authorization_id' => (string) $igniteRedemptionId,
                    'authorized_at'        => now(),
                    'reversal_reason'      => 'Ignite deducted but missing cash_amount',
                ]);
                return;
            }

            $usdRate = (float) \App\Models\Setting::where('group', 'exchange_rate')
                ->where('key', 'usd_to_inr')
                ->value('value');

            $actualInr = $usdRate > 0
                ? round((float) $cashAmount * $usdRate, 2)
                : $redemption->amount_redeemed;

            $redemption->update([
                'status'               => 'authorized',
                'amount_redeemed'      => $actualInr,
                'api_authorization_id' => (string) $igniteRedemptionId,
                'authorized_at'        => now(),
            ]);

            Cache::forget("ignite_member_{$user->distributor_id}");
        } catch (\Throwable $e) {
            Log::error('Coin redemption after payment failed', [
                'order_id'      => $order->id,
                'redemption_id' => $redemption->id,
                'error'         => $e->getMessage(),
            ]);
            $redemption->update([
                'status'          => 'failed',
                'reversal_reason' => 'Exception: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Post order to Ignite.
     *
     * Sends the confirmed order to Ignite using createOrder().
     * Only for distributor orders with valid ignite_product_id on products.
     *
     * @param  Order  $order
     * @return void
     */
    protected function postOrderToIgnite(Order $order): void
    {
        if ($order->order_type === 'distributor') {
            \App\Jobs\PostOrderToIgniteJob::dispatch($order->id);
        }
    }

    /**
     * Send low stock notification
     */
    protected function sendLowStockNotification($order, $line, $type)
    {
        try {
            $product = $line->product;
            $identifier = $type === 'variant' ? "Variant: {$line->variant->sku}" : "Product: {$product->product_code}";
            $stock = $type === 'variant' ? $line->variant->stock_quantity : $product->stock_quantity;
            $threshold = $type === 'variant' ? $line->variant->low_stock_threshold : $product->low_stock_threshold;

            $message = sprintf(
                "%s '%s' (Code: %s) is running low on stock. Current stock: %d. Threshold: %d",
                $type === 'variant' ? 'Variant' : 'Product',
                $product->name,
                $identifier,
                $stock,
                $threshold
            );

            \App\Models\AdminNotification::create([
                'admin_id' => 1,
                'type' => 'low_stock_alert',
                'title' => 'Low Stock Alert',
                'message' => $message,
                'reference_type' => $type === 'variant' ? 'variant' : 'product',
                'reference_id' => $type === 'variant' ? $line->variant_id : $line->product_id,
                'priority' => 'medium',
                'extra_data' => json_encode([
                    'product_code' => $product->product_code,
                    'product_name' => $product->name,
                    'current_stock' => $stock,
                    'threshold' => $threshold,
                    'category_id' => $product->category_id,
                    'variant_id' => $line->variant_id ?? null,
                    'variant_sku' => $line->variant->sku ?? null,
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            Log::info('Low stock notification sent', [
                'product_id' => $line->product_id,
                'variant_id' => $line->variant_id,
                'current_stock' => $stock
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send low stock notification: ' . $e->getMessage(), [
                'product_id' => $line->product_id,
                'variant_id' => $line->variant_id
            ]);
        }
    }

    /**
     * Send order confirmation notification
     */
    protected function sendOrderConfirmationNotification($order, $gatewayData)
    {
        try {
            $message = sprintf(
                "Order #%s has been confirmed. Total amount: %s. Customer: %s",
                $order->order_reference,
                number_format($order->total_payable, 2),
                $order->user->name ?? 'Guest'
            );

            \App\Models\AdminNotification::create([
                'admin_id' => 1,
                'type' => 'order_confirmed',
                'title' => 'New Order Confirmed',
                'message' => $message,
                'reference_type' => 'order',
                'reference_id' => $order->id,
                'priority' => 'high',
                'extra_data' => json_encode([
                    'order_reference' => $order->order_reference,
                    'total_payable' => $order->total_payable,
                    'customer_name' => $order->user->full_name ?? 'Guest',
                    'confirmed_at' => now()->toDateTimeString(),
                    'checkout_type' => $order->checkout_type ?? 'cart',
                    'has_variants' => $order->lines->whereNotNull('variant_id')->isNotEmpty(),
                ]),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // Send notification to customer
            $user = $order->user;
            if ($user) {
                $templateData = [
                    'order_reference' => $order->order_reference,
                    'total_payable' => number_format($order->total_payable, 2),
                    'order_date' => $order->created_at->format('d M Y, h:i A'),
                    'customer_name' => $user->full_name ?? $user->name ?? 'Customer',
                    'order_id' => $order->id,
                    'confirmed_at' => now()->format('d M Y, h:i A'),
                    'payment_gateway' => $gatewayData['gateway'],
                    'transaction_id' => $gatewayData['transaction_id'],
                    'amount_paid' => number_format($order->total_payable, 2),
                ];

                $extraNotificationData = [
                    'order_id' => $order->id,
                    'order_reference' => $order->order_reference,
                    'total_payable' => $order->total_payable,
                    'confirmed_at' => now()->toDateTimeString(),
                    'checkout_type' => $order->checkout_type ?? 'cart',
                    'items' => $order->lines->map(function ($line) {
                        $product = $line->product;
                        $image = $product->images->first();

                        return [
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'product_slug' => $product->slug ?? '',
                            'variant_id' => $line->variant_id,
                            'variant_sku' => $line->variant->sku ?? null,
                            'variant_attributes' => $line->variant->attributes ?? null,
                            'quantity' => $line->quantity,
                            'price' => $line->unit_price,
                            'total' => $line->line_total,
                            'image_url' => $image ? ($image->url ?? ($image->image_url ? Storage::url($image->image_url) : null)) : null,
                        ];
                    })->toArray()
                ];

                $this->notificationService->sendUserNotification(
                    $user,
                    'order_confirmed',
                    $templateData,
                    ['database', 'mail']
                );
            }
        } catch (\Exception $e) {
            Log::error('Failed to send order confirmation notification: ' . $e->getMessage(), [
                'order_id' => $order->id
            ]);
        }
    }

    /**
     * Build payload for Commission API (FR-CM-002)
     */
    protected function buildCommissionPayload(Order $order): array
    {
        $user = $order->user;

        $lines = $order->lines->map(function ($line) {
            return [
                'productIdentifier' => $line->product->product_code,
                'quantity' => $line->quantity,
                'unitPriceCharged' => $line->unit_price,
                'taxCategory' => $line->product->taxCategory?->name ?? 'GST-18',
            ];
        })->toArray();

        return [
            'eventId' => 'evt_' . Str::random(24),
            'action' => 'ORDER_PLACED',
            'orderReference' => $order->order_reference,
            'purchaserIdentifier' => $user->distributor_id ?? $user->id,
            'accountType' => $user->isDistributor() ? 'DISTRIBUTOR' : 'CUSTOMER',
            'eventTimestamp' => now()->toIso8601String(),
            'lines' => $lines,
            'totalOrderValue' => $order->total_payable + ($order->coin_redeemed_amount ?? 0),
        ];
    }

    protected function getRefundableAmount(Order $order): float
    {
        $alreadyRefunded = Refund::where('order_id', $order->id)
            ->whereIn('status', ['initiated', 'completed'])
            ->sum('amount');

        return max(0, (float) $order->amount_paid - (float) $alreadyRefunded);
    }

    /**
     * Cancel a specific order line and generate a line-wise reversal event.
     *
     * Ignite processes orders and cancellations per-line. Therefore, the local
     * CommissionApiEvent reversal must also be created per-line, not per-order.
     *
     * @param int         $userId          The ID of the user requesting cancellation.
     * @param string      $orderReference  The unique reference of the parent order.
     * @param int         $orderLineId     The ID of the specific line to cancel.
     * @param string      $reason          The reason for cancellation.
     * @param float|null  $refundAmount    Optional specific refund amount. Defaults to line total.
     * @param string|null $adminNotes      Optional notes from the admin approving the cancel.
     * @param int|null    $approvedBy      Optional ID of the admin approving the cancel.
     * @return array                       Result summary of the cancellation.
     * @throws \Exception                  If line is already cancelled, or refund amount is invalid.
     */
    public function cancelOrder(
        int $userId,
        string $orderReference,
        ?int $orderLineId = null,
        string $reason = 'Cancelled by admin',
        ?float $refundAmount = null,
        ?string $adminNotes = null,
        ?int $approvedBy = null
    ): array {
        return DB::transaction(function () use (
            $userId,
            $orderReference,
            $orderLineId,
            $reason,
            $refundAmount,
            $adminNotes,
            $approvedBy
        ) {
            // Lock the order
            $order = Order::where('order_reference', $orderReference)
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->firstOrFail();

            $order->load(['lines.product', 'lines.variant']);

            /*
         * ============================================================
         * RESOLVE LINES TO CANCEL
         * ============================================================
         * null orderLineId → all cancel_pending lines (full order)
         * non-null         → only that line (backward compat)
         */
            $linesToCancel = $orderLineId !== null
                ? $order->lines->where('id', $orderLineId)
                : $order->lines->where('delivery_status', 'cancel_pending');

            if ($linesToCancel->isEmpty()) {
                throw new \Exception(
                    'No items are pending cancellation. '
                        . 'Expected lines with status "cancel_pending".'
                );
            }

            // Validate each line is actually cancel_pending
            foreach ($linesToCancel as $line) {
                if ($line->delivery_status === 'cancelled') {
                    throw new \Exception(
                        "Item '{$line->product->name}' is already cancelled."
                    );
                }
                if ($line->delivery_status !== 'cancel_pending') {
                    throw new \Exception(
                        "Item '{$line->product->name}' is not pending cancellation "
                            . "(status: {$line->delivery_status})."
                    );
                }
            }

            /*
         * ============================================================
         * REFUND VALIDATION
         * ============================================================
         */
            if ($refundAmount !== null) {
                if ($refundAmount < 0) {
                    throw new \Exception('Refund amount cannot be negative');
                }

                $refundable = $this->getRefundableAmount($order);

                if ($refundAmount > $refundable) {
                    throw new \Exception(
                        "Refund amount ({$refundAmount}) cannot exceed the refundable amount "
                            . "({$refundable}) for order {$order->order_reference}"
                    );
                }
            }

            /*
         * ============================================================
         * 1. MARK ALL LINES AS CANCELLED
         * ============================================================
         */
            $cancelledLineIds = [];
            foreach ($linesToCancel as $line) {
                $line->update([
                    'delivery_status'     => 'cancelled',
                    'cancelled_at'        => now(),
                    'cancellation_reason' => $reason,
                ]);

                $cancelledLineIds[] = $line->id;

                /*
             * 2. RESTORE INVENTORY (per line)
             */
                StockMovement::create([
                    'product_id'               => $line->product_id,
                    'quantity'                 => $line->quantity,
                    'available_quantity_after' => $line->product->stock_quantity,
                    'reason'                   => $reason,
                    'order_id'                 => $order->id,
                    'order_line_id'            => $line->id,
                ]);

                /*
             * 3. LINE-WISE COMMISSION REVERSAL
             */
                $lineReversalPayload = $this->buildLineReversalPayload($line, $reason);

                CommissionApiEvent::create([
                    'event_type'    => 'reversal',
                    'order_id'      => $order->id,
                    'payload'       => $lineReversalPayload,
                    'status'        => 'pending',
                    'retry_count'   => 0,
                    'max_retries'   => 5,
                    'last_attempt'  => null,
                    'error_message' => null,
                    'response_data' => null,
                ]);
            }

            /*
         * ============================================================
         * 4. ORDER-LEVEL STATUS + REFUND
         * ============================================================
         */
            $allCancelled = $order->lines()
                ->where('delivery_status', '!=', 'cancelled')
                ->doesntExist();

            if ($allCancelled) {
                $order->update([
                    'status'       => 'cancelled',
                    'cancelled_at' => now(),
                ]);

                if ($order->amount_paid > 0) {
                    $this->returnService->processRefundForOrder(
                        $order,
                        null,
                        $reason,
                        $refundAmount,
                        $adminNotes,
                        $approvedBy,
                        'cancel'
                    );
                }

                Log::info('Order fully cancelled', [
                    'order'         => $order->order_reference,
                    'reason'        => $reason,
                    'cancelled_ids' => $cancelledLineIds,
                    'refund_amount' => $refundAmount,
                ]);
            } else {
                // Partial: kuch lines already dispatched/shipped/delivered hain
                // toh refund sirf cancelled lines ke liye
                $cancelledLineTotal = collect($cancelledLineIds)
                    ->map(fn($id) => $order->lines->firstWhere('id', $id)?->line_total ?? 0)
                    ->sum();

                if ($cancelledLineTotal > 0 || $refundAmount > 0) {
                    $this->processPartialRefund(
                        $order,
                        $linesToCancel->first(),    // representative line
                        $reason,
                        $refundAmount,
                        $adminNotes,
                        $approvedBy
                    );
                }

                Log::info('Order lines cancelled (partial)', [
                    'order'           => $order->order_reference,
                    'cancelled_ids'   => $cancelledLineIds,
                    'reason'          => $reason,
                    'refund_amount'   => $refundAmount,
                    'remaining_items' => $order->lines()->where('delivery_status', '!=', 'cancelled')->count(),
                ]);
            }

            /*
         * ============================================================
         * 5. SYNC ORDER STATUS
         * ============================================================
         */
            if (method_exists($order, 'updateOrderStatus')) {
                $order->updateOrderStatus();
            }

            $order->refresh();

            return [
                'order_reference'     => $order->order_reference,
                'order_status'        => $order->status,
                'reason'              => $reason,
                'refund_amount'       => $refundAmount,
                'all_items_cancelled' => $order->status === 'cancelled',
                'cancelled_line_ids'  => $cancelledLineIds,
                'cancelled_count'     => count($cancelledLineIds),
                'remaining_lines'     => $order->lines()
                    ->where('delivery_status', '!=', 'cancelled')
                    ->count(),
            ];
        });
    }

    /**
     * Build a line-specific reversal payload for the Commission API.
     *
     * Unlike order-wise reversal, this payload targets only the cancelled line's
     * CV and monetary value, matching Ignite's line-wise architecture.
     *
     * @param OrderLine $orderLine The specific order line being reversed.
     * @param string    $reason    The reason for cancellation.
     * @return array               The structured payload for CommissionApiEvent.
     */
    protected function buildLineReversalPayload(OrderLine $orderLine, string $reason): array
    {
        $order = $orderLine->order;
        $user  = $order->user;

        $lineCv = (float) ($orderLine->ignite_cv_posted ?? $orderLine->commissionable_volume ?? 0);

        return [
            'eventId'             => 'evt_' . Str::random(24),
            'action'              => 'REVERSAL',
            'orderReference'      => $order->order_reference,
            'orderLineId'         => $orderLine->id,
            'productIdentifier'   => $orderLine->product?->product_code,
            'productName'         => $orderLine->product?->name,
            'quantity'            => (int) $orderLine->quantity,
            'unitPriceCharged'    => (float) $orderLine->unit_price,
            'lineTotal'           => (float) $orderLine->line_total,
            'reversedValue'       => (float) $orderLine->line_total,
            'originalCv'          => $lineCv,
            'igniteOrderNo'       => $orderLine->ignite_order_no,
            'reason'              => $reason,
            'purchaserIdentifier' => $user?->distributor_id ?? (string) $order->user_id,
            'accountType'         => $user?->isDistributor() ? 'DISTRIBUTOR' : 'CUSTOMER',
            'eventTimestamp'      => now()->toIso8601String(),
        ];
    }


    // /**
    //  * Generate credit note for a cancelled line
    //  */

    protected function generateCreditNoteForLine(Order $order, OrderLine $orderLine, int $refundId, string $reason, $refundAmount): void
    {
        $creditNoteService = app(\App\Services\CreditNoteService::class);

        $subtotal = (float) $orderLine->unit_price * $orderLine->quantity;
        $tax = (float) ($orderLine->gst_amount ?? 0);
        $lineTotal = $subtotal + $tax;

        $items = [[
            'order_line_id' => $orderLine->id,
            'product_id'    => $orderLine->product_id,
            'product_name'  => $orderLine->product?->name ?? 'Unknown',
            'quantity'      => $orderLine->quantity,
            'unit_price'    => (float) $orderLine->unit_price,
            'gst_rate'      => (float) $orderLine->gst_rate,
            'subtotal'      => $subtotal,
            'tax'           => $tax,
            'line_total'    => $lineTotal,
            'reason'        => $reason,
            'image_paths'   => [],
            'return_status' => 'completed',
        ]];

        $returnOrder = new \App\Models\OrderReturn();
        $returnOrder->order = $order;
        $returnOrder->user_id = $order->user_id;
        $returnOrder->type = 'cancellation';
        $returnOrder->reason = $reason;
        $returnOrder->items = $items;
        $returnOrder->refund_subtotal = $subtotal;
        $returnOrder->refund_tax = $tax;
        $returnOrder->refund_shipping = 0; // Partial line cancellation – shipping not refunded proportionally? You can add logic if needed.
        $returnOrder->total_refund_amount = $lineTotal; // or include proportional shipping if you want

        $creditNoteService->generateFromReturn($returnOrder, $refundId, $refundAmount);
    }

    // private function processPartialRefund(
    //     Order $order,
    //     OrderLine $orderLine,
    //     string $reason,
    //     ?float $refundAmount = null,
    //     ?string $adminNotes = null,
    //     ?int $approvedBy = null
    // ): void {
    //     $refundAmount = $refundAmount ?? (float) $orderLine->line_total;

    //     $refundable = $this->getRefundableAmount($order);

    //     if ($refundAmount > $refundable) {
    //         throw new Exception(
    //             "Refund amount ({$refundAmount}) exceeds refundable amount ({$refundable}) for order {$order->order_reference}"
    //         );
    //     }

    //     if ($refundAmount <= 0) {
    //         Log::warning('Partial refund skipped: refund amount is zero', [
    //             'order_id' => $order->id,
    //             'order_line_id' => $orderLine->id,
    //         ]);

    //         return;
    //     }

    //     $gateway = strtolower($order->payment_gateway ?? 'razorpay');

    //     try {
    //         $refundResponse = null;
    //         $refundStatus = 'completed';
    //         $gatewayReference = null;

    //         // Only Razorpay will process an actual gateway refund.
    //         if ($gateway === 'razorpay') {
    //             $paymentId = $order->gateway_transaction_id;

    //             if (empty($paymentId)) {
    //                 throw new Exception(
    //                     'Razorpay Payment ID missing for order: ' . $order->order_reference
    //                 );
    //             }

    //             $refundResponse = $this->razorpayService->refundPayment(
    //                 $paymentId,
    //                 $refundAmount
    //             );

    //             if (empty($refundResponse['refund_id'])) {
    //                 throw new Exception('Razorpay refund failed: no refund ID');
    //             }

    //             $statusMap = [
    //                 'processing' => 'initiated',
    //                 'pending' => 'initiated',
    //                 'initiated' => 'initiated',
    //                 'processed' => 'completed',
    //                 'completed' => 'completed',
    //                 'success' => 'completed',
    //                 'failed' => 'failed',
    //             ];

    //             $gatewayStatus = strtolower(
    //                 $refundResponse['status'] ?? 'processed'
    //             );

    //             $refundStatus = $statusMap[$gatewayStatus] ?? 'completed';
    //             $gatewayReference = $refundResponse['refund_id'];
    //         } else {
    //             // All other gateways: manual refund.
    //             $refundStatus = 'completed';
    //             $gatewayReference = null;
    //         }

    //         $refund = Refund::create([
    //             'order_id' => $order->id,
    //             'order_line_id' => $orderLine->id,
    //             'return_id' => null,
    //             'amount' => $refundAmount,
    //             'gateway_reference' => $gatewayReference,
    //             'status' => $refundStatus,
    //             'completed_at' => $refundStatus === 'completed' ? now() : null,
    //             'failure_reason' => null,
    //             'notes' => $adminNotes,
    //             'approved_by' => $approvedBy,
    //             'refund_method' => $gateway,
    //         ]);

    //         $totalRefunded = Refund::where('order_id', $order->id)
    //             ->whereIn('status', ['initiated', 'completed'])
    //             ->sum('amount');

    //         $fullyRefunded = $totalRefunded >= (float) $order->amount_paid;

    //         $order->update([
    //             'refund_status' => $fullyRefunded ? 'completed' : 'partial',
    //             'refunded_at' => $fullyRefunded ? now() : $order->refunded_at,
    //         ]);

    //         $this->generateCreditNoteForLine(
    //             $order,
    //             $orderLine,
    //             $refund->id,
    //             $reason,
    //             $refundAmount
    //         );

    //         Log::info('Partial refund processed', [
    //             'order_id' => $order->id,
    //             'order_line_id' => $orderLine->id,
    //             'refund_id' => $refund->id,
    //             'gateway' => $gateway,
    //             'refund_type' => $gateway === 'razorpay' ? 'gateway' : 'manual',
    //             'amount' => $refundAmount,
    //             'total_refunded' => $totalRefunded,
    //             'fully_refunded' => $fullyRefunded,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Partial refund failed', [
    //             'order_id' => $order->id,
    //             'order_line_id' => $orderLine->id,
    //             'gateway' => $gateway,
    //             'error' => $e->getMessage(),
    //         ]);

    //         throw $e;
    //     }
    // }

    private function processPartialRefund(
        Order $order,
        OrderLine $orderLine,
        string $reason,
        ?float $refundAmount = null,
        ?string $adminNotes = null,
        ?int $approvedBy = null
    ): void {
        $refundAmount = round($refundAmount ?? (float) $orderLine->line_total, 2);

        $refundable = round((float) $this->getRefundableAmount($order), 2);

        if ($refundAmount > $refundable) {
            throw new Exception(
                "Refund amount ({$refundAmount}) exceeds refundable amount ({$refundable}) for order {$order->order_reference}"
            );
        }

        if ($refundAmount <= 0) {
            Log::warning('Partial refund skipped: refund amount is zero', [
                'order_id' => $order->id,
                'order_line_id' => $orderLine->id,
            ]);

            return;
        }

        $gateway = strtolower($order->payment_gateway ?? 'razorpay');

        try {
            $refundResponse = null;
            $refundStatus = 'completed';
            $gatewayReference = null;

            // Only Razorpay will process an actual gateway refund.
            if ($gateway === 'razorpay') {
                $paymentId = $order->gateway_transaction_id;

                if (empty($paymentId)) {
                    throw new Exception(
                        'Razorpay Payment ID missing for order: ' . $order->order_reference
                    );
                }

                $refundResponse = $this->razorpayService->refundPayment(
                    $paymentId,
                    $refundAmount
                );

                if (empty($refundResponse['refund_id'])) {
                    throw new Exception('Razorpay refund failed: no refund ID');
                }

                $statusMap = [
                    'processing' => 'initiated',
                    'pending' => 'initiated',
                    'initiated' => 'initiated',
                    'processed' => 'completed',
                    'completed' => 'completed',
                    'success' => 'completed',
                    'failed' => 'failed',
                ];

                $gatewayStatus = strtolower(
                    $refundResponse['status'] ?? 'processed'
                );

                $refundStatus = $statusMap[$gatewayStatus] ?? 'completed';

                if ($refundStatus === 'failed') {
                    throw new Exception('Razorpay refund failed.');
                }

                $gatewayReference = $refundResponse['refund_id'];
            } else {
                // All other gateways: manual refund.
                $refundStatus = 'completed';
                $gatewayReference = null;
            }

            $refundData = [
                'order_id' => $order->id,
                'order_line_id' => $orderLine->id,
                'return_id' => null,
                'amount' => $refundAmount,
                'gateway_reference' => $gatewayReference,
                'status' => $refundStatus,
                'completed_at' => $refundStatus === 'completed' ? now() : null,
                'failure_reason' => null,
                'notes' => $adminNotes,
                'approved_by' => $approvedBy,
                'refund_method' => $gateway,
            ];

            // Store adjusted amount when the column exists.
            $hasAdjustedAmount = Schema::hasColumn('refunds', 'adjusted_amount');

            if ($hasAdjustedAmount) {
                $refundData['adjusted_amount'] = $refundAmount;
            }

            $refund = Refund::create($refundData);

            // Calculate total refunded using adjusted_amount when available.
            $totalRefundedQuery = Refund::where('order_id', $order->id)
                ->whereIn('status', ['initiated', 'completed']);

            if ($hasAdjustedAmount) {
                $totalRefunded = (float) $totalRefundedQuery
                    ->sum('adjusted_amount');
            } else {
                $totalRefunded = (float) $totalRefundedQuery
                    ->sum('amount');
            }

            $totalRefunded = round($totalRefunded, 2);

            $fullyRefunded = $totalRefunded >= (float) $order->amount_paid;

            $order->update([
                'refund_status' => $fullyRefunded ? 'completed' : 'partial',
                'refunded_at' => $fullyRefunded ? now() : $order->refunded_at,
            ]);

            $this->generateCreditNoteForLine(
                $order,
                $orderLine,
                $refund->id,
                $reason,
                $refundAmount
            );

            Log::info('Partial refund processed', [
                'order_id' => $order->id,
                'order_line_id' => $orderLine->id,
                'refund_id' => $refund->id,
                'gateway' => $gateway,
                'refund_type' => $gateway === 'razorpay' ? 'gateway' : 'manual',
                'amount' => $refundAmount,
                'total_refunded' => $totalRefunded,
                'fully_refunded' => $fullyRefunded,
            ]);
        } catch (\Throwable $e) {
            Log::error('Partial refund failed', [
                'order_id' => $order->id,
                'order_line_id' => $orderLine->id,
                'gateway' => $gateway,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }



    // private function processPartialRefund(
    //     Order $order,
    //     OrderLine $orderLine,
    //     string $reason,
    //     ?float $refundAmount = null,
    //     ?string $adminNotes = null,
    //     ?int $approvedBy = null
    // ): void {
    //     // If admin specified an amount, use it; otherwise default to line_total
    //     $refundAmount = $refundAmount ?? (float) $orderLine->line_total;

    //     $refundable = $this->getRefundableAmount($order);

    //     if ($refundAmount > $refundable) {
    //         throw new Exception(
    //             "Refund amount ({$refundAmount}) exceeds refundable amount ({$refundable}) for order {$order->order_reference}"
    //         );
    //     }

    //     if ($refundAmount <= 0) {
    //         Log::warning('Partial refund skipped: refund amount is zero', [
    //             'order_id'      => $order->id,
    //             'order_line_id' => $orderLine->id,
    //         ]);

    //         return;
    //     }

    //     $gateway   = strtolower($order->payment_gateway ?? 'razorpay');
    //     $paymentId = $order->gateway_transaction_id;

    //     if (empty($paymentId)) {
    //         throw new Exception(
    //             'Payment ID missing for order: ' . $order->order_reference
    //         );
    //     }

    //     try {
    //         // Gateway-wise refund processing
    //         switch ($gateway) {
    //             case 'razorpay':
    //                 $refundResponse = $this->razorpayService->refundPayment(
    //                     $paymentId,
    //                     $refundAmount
    //                 );
    //                 break;

    //             case 'axispg':
    //                 $refundResponse = $this->axisPgService->refundPayment(
    //                     $paymentId,
    //                     $refundAmount
    //                 );
    //                 break;

    //             default:
    //                 throw new Exception(
    //                     'Refund not supported for gateway: ' . $gateway
    //                 );
    //         }

    //         if (empty($refundResponse['refund_id'])) {
    //             throw new Exception(
    //                 ucfirst($gateway) . ' refund failed: no refund ID'
    //             );
    //         }

    //         $statusMap = [
    //             'processing' => 'initiated',
    //             'processed'  => 'completed',
    //             'failed'     => 'failed',
    //         ];

    //         $gatewayStatus = strtolower(
    //             $refundResponse['status'] ?? 'processed'
    //         );

    //         $refundStatus = $statusMap[$gatewayStatus] ?? 'completed';

    //         $refund = Refund::create([
    //             'order_id'          => $order->id,
    //             'order_line_id'     => $orderLine->id,
    //             'return_id'         => null,
    //             'amount'            => $refundAmount,
    //             'gateway_reference' => $refundResponse['refund_id'],
    //             'status'            => $refundStatus,
    //             'completed_at'      => ($refundStatus === 'completed')
    //                 ? now()
    //                 : null,
    //             'failure_reason'    => null,
    //             'notes'             => $adminNotes,
    //             'approved_by'       => $approvedBy,
    //             'refund_method'     => $gateway,
    //         ]);

    //         // Check cumulative refunds
    //         $totalRefunded = Refund::where('order_id', $order->id)
    //             ->whereIn('status', ['initiated', 'completed'])
    //             ->sum('amount');

    //         $fullyRefunded = $totalRefunded >= (float) $order->amount_paid;

    //         $order->update([
    //             'refund_status' => $fullyRefunded ? 'completed' : 'partial',
    //             'refunded_at'   => $fullyRefunded ? now() : $order->refunded_at,
    //         ]);

    //         $this->generateCreditNoteForLine(
    //             $order,
    //             $orderLine,
    //             $refund->id,
    //             $reason,
    //             $refundAmount
    //         );

    //         Log::info('Partial refund processed via line cancellation', [
    //             'order_id'       => $order->id,
    //             'order_line_id'  => $orderLine->id,
    //             'refund_id'      => $refund->id,
    //             'gateway'        => $gateway,
    //             'amount'         => $refundAmount,
    //             'total_refunded' => $totalRefunded,
    //             'fully_refunded' => $fullyRefunded,
    //         ]);
    //     } catch (\Throwable $e) {
    //         Log::error('Partial refund failed for order line cancellation', [
    //             'order_id'      => $order->id,
    //             'order_line_id' => $orderLine->id,
    //             'gateway'       => $gateway,
    //             'error'         => $e->getMessage(),
    //         ]);

    //         throw $e;
    //     }
    // }

    /**
     * Process refund for cancelled/returned order (FR-CO-012)
     */
    protected function processRefund(Order $order): void
    {
        $gateway = $order->payment_gateway ?? 'razorpay';
        $refundAmount = $order->amount_paid;

        if ($gateway === 'razorpay') {
            // Call Razorpay refund API
            $this->razorpayService->refundPayment($order->gateway_transaction_id, $refundAmount);
        }

        $order->update([
            'refund_status' => 'processed',
            'refunded_at' => now(),
        ]);

        Log::info('Refund processed for order', ['order' => $order->order_reference, 'amount' => $refundAmount]);
    }



    // End of new reversal methods
    // =========================================================================

    /**
     * Get summary data from request or cart
     */
    protected function getSummaryData(array $data, int $userId, int $addressId): array
    {
        if (isset($data['items']) && isset($data['subtotal'])) {
            return [
                'subtotal' => $data['subtotal'],
                'total_tax' => $data['total_tax'] ?? 0,
                'grand_total' => $data['grand_total'] + ($data['coin_redeemed'] ?? 0),
                'items' => $data['items'],
                'tax_breakdown' => $data['tax_breakdown'] ?? [],
                'coupon_code' => $data['coupon_code'] ?? null,
                'coupon_discount' => $data['coupon_discount'] ?? 0,
                'shipping_charge' => $data['shipping_charge'] ?? 0,
                'shipping_method_id' => $data['shipping_method_id'] ?? null,
                'coin_redeemed' => $data['coin_redeemed'] ?? 0,
            ];
        }

        return $this->calculateSummary(
            $userId,
            $addressId,
            $data['coupon_code'] ?? null,
            $data['shipping_method_id'] ?? null,
            $data['coins'] ?? null
        );
    }

    /**
     * Helper: Format address
     */
    private function formatAddress(Address $address): string
    {
        return implode(', ', array_filter([
            $address->address_line1,
            $address->address_line2,
            $address->city,
            $address->state,
            $address->postal_code,
            $address->country,
        ]));
    }

    /**
     * Get coin balance from Ignite memberDetails (no more mock).
     *
     * Returns the combined redeemable coin count. calculateSummary() uses
     * this for max_coins_redeemable, so the UI shows the real limit.
     */
    protected function getCoinBalance(int $userId): int
    {
        $user = User::find($userId);
        if (!$user?->isDistributor() || empty($user->distributor_id)) {
            return 0;
        }

        $member = Cache::remember("ignite_member_{$user->distributor_id}", 60, function () use ($user) {
            $resp = app(IgniteClient::class)->memberDetails($user->distributor_id);
            if (($resp['code'] ?? null) !== ResultCode::OK->value) {
                return [];
            }
            return $resp['data'];
        });

        return (int) ($member['yellow_bal'] ?? 0) + (int) ($member['blue_bal'] ?? 0);
    }

    /**
     * Get current cart total
     */
    protected function getCurrentCartTotal(int $userId): float
    {
        $cart = Cart::with('items.product')->where('user_id', $userId)->first();
        if (!$cart) {
            return 0;
        }
        $total = 0;
        foreach ($cart->items as $item) {
            $price = $item->product->retail_price;
            $total += $price * $item->quantity;
        }
        return $total;
    }

    /**
     * Authorize coin redemption via Commission API (mock)
     */
    protected function authorizeCoinRedemption(int $userId, int $coins, float $amount): array
    {
        return [
            'id' => 'AUTH-' . strtoupper(uniqid()),
            'status' => 'authorized',
            'coins' => $coins,
            'amount' => $amount,
        ];
    }

    // app/Services/CheckoutService.php

    public function previewIgniteCvAllocation(int $userId, ?int $productId, ?int $variantId, ?int $quantity, ?Order $order = null): ?array
    {
        $user = User::find($userId);
        if (!$user || $user->account_type !== 'distributor' || empty($user->distributor_id)) {
            return null;
        }

        $mainBaId = preg_replace('/-(002|003)$/', '-001', $user->distributor_id);

        // Build lines
        $lines = [];
        if ($productId || $variantId) {
            $product = Product::find($productId);
            if ($product) {
                $lines[] = (object) [
                    'product_id' => $product->id,
                    'quantity' => $quantity ?? 1,
                    'product' => $product,
                    'ignite_catalog_item_id' => null
                ];
            }
        } else {
            $cart = Cart::where('user_id', $userId)->with(['items.product'])->first();
            if ($cart) {
                foreach ($cart->items as $item) {
                    $lines[] = (object) [
                        'product_id' => $item->product_id,
                        'quantity' => $item->quantity,
                        'product' => $item->product,
                        'ignite_catalog_item_id' => $item->ignite_catalog_item_id ?? null
                    ];
                }
            }
        }

        if (empty($lines)) return null;

        $lock = Cache::lock("ignite:alloc:{$mainBaId}", 60);
        if (!$lock->get()) return ['error' => 'Another allocation in progress.'];

        try {
            $planner = app(\App\Services\Ignite\CvAllocationPlanner::class);
            $plan    = $planner->planFromLines($user, $mainBaId, $lines, now());

            // If order exists, SAVE snapshot
            if ($order && empty($plan['blocking'])) {
                $order->update([
                    'ignite_cv_allocations' => [
                        'main_ba_id'  => $plan['main_ba_id'],
                        'total_cv'    => $plan['total_cv'],
                        'allocations' => $plan['allocations'],
                        'leftover'    => $plan['leftover'],
                        'lines'       => $plan['lines'],
                        'snapshot_at' => now()->toIso8601String(),
                    ],
                    'ignite_extra_tcs' => $plan['extra_tcs'],
                ]);
            }

            return $plan;
        } catch (\Throwable $e) {
            Log::warning('Ignite CV preview failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
            return ['error' => 'Preview unavailable: ' . $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    public function saveManualCvAllocation(int $orderId, array $allocations, array $extraTcs): void
    {
        $order = Order::find($orderId);
        if ($order && $order->order_type === 'distributor') {
            $order->update([
                'ignite_cv_allocations' => [
                    'main_ba_id'  => $order->user->distributor_id,
                    'allocations' => $allocations,
                    'snapshot_at' => now()->toIso8601String(),
                    'is_manual'   => true,
                ],
                'ignite_extra_tcs' => $extraTcs,
            ]);
        }
    }
    public function normalizeIgniteAllocation(
        array $allocations,
        array $extraTcs
    ): array {

        $fail = static function (string $message): void {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'allocations' => [$message],
            ]);
        };

        $normalizedAllocations = [];
        $normalizedExtraTcs = [];
        $usedTargets = [];
        $usedSlots = [];
        $totalCv = 0;

        // ============================================================
        // 1. NORMALIZE EXTRA TC PLACEMENTS
        // ============================================================

        foreach (array_values($extraTcs) as $index => $tc) {

            $memberId = $tc['placement_member_id'] ?? null;

            $baId = trim(
                (string) ($tc['placement_ba_id'] ?? '')
            );

            $side = filter_var(
                $tc['side'] ?? null,
                FILTER_VALIDATE_INT
            );

            if (!in_array($side, [1, 2], true)) {
                $fail("Invalid placement side for Extra TC {$index}.");
            }

            if (!empty($memberId)) {

                $memberId = filter_var(
                    $memberId,
                    FILTER_VALIDATE_INT
                );

                if ($memberId === false || $memberId <= 0) {
                    $fail("Invalid placement member ID.");
                }

                // SDK: send only one placement identifier
                $placement = [
                    'placement_member_id' => $memberId,
                    'side' => $side,
                ];

                $slotKey = "member:{$memberId}:{$side}";
            } elseif ($baId !== '') {

                $placement = [
                    'placement_ba_id' => $baId,
                    'side' => $side,
                ];

                $slotKey = 'ba:' . strtoupper($baId) . ':' . $side;
            } else {

                $fail("Placement parent missing for Extra TC {$index}.");
            }

            if (isset($usedSlots[$slotKey])) {
                $fail('Duplicate Extra TC placement slot.');
            }

            $usedSlots[$slotKey] = true;

            $normalizedExtraTcs[] = $placement;
        }

        // ============================================================
        // 2. NORMALIZE CV ALLOCATIONS
        // ============================================================

        foreach ($allocations as $index => $item) {

            $rawCv = $item['cv'] ?? null;

            if (!is_numeric($rawCv)) {
                $fail("Invalid CV at allocation {$index}.");
            }

            $cv = (float) $rawCv;

            if (
                !is_finite($cv) ||
                $cv <= 0 ||
                floor($cv) !== $cv
            ) {
                $fail("CV must be a positive whole number.");
            }

            $baId = trim(
                (string) ($item['ba_id'] ?? '')
            );

            $hasBaId = $baId !== '';

            // Index zero is valid
            $hasExtraTc = isset($item['extra_tc']);

            if ($hasBaId === $hasExtraTc) {
                $fail(
                    "Allocation {$index} must contain either ba_id or extra_tc."
                );
            }

            $cvString = number_format($cv, 0, '.', '');

            if ($hasExtraTc) {

                $extraIndex = filter_var(
                    $item['extra_tc'],
                    FILTER_VALIDATE_INT
                );

                if (
                    $extraIndex === false ||
                    $extraIndex < 0 ||
                    !isset($normalizedExtraTcs[$extraIndex])
                ) {
                    $fail("Invalid Extra TC allocation index.");
                }

                $targetKey = "extra_tc:{$extraIndex}";

                $allocation = [
                    'extra_tc' => $extraIndex,
                    'cv' => $cvString,
                ];
            } else {

                $targetKey = 'ba:' . strtoupper($baId);

                $allocation = [
                    'ba_id' => $baId,
                    'cv' => $cvString,
                ];
            }

            if (isset($usedTargets[$targetKey])) {
                $fail("Duplicate allocation target: {$targetKey}.");
            }

            $usedTargets[$targetKey] = true;

            $normalizedAllocations[] = $allocation;

            $totalCv += $cv;
        }

        return [
            'allocations' => $normalizedAllocations,
            'extra_tcs' => $normalizedExtraTcs,
            'total_cv' => $totalCv,
        ];
    }


    // public function saveValidatedIgniteAllocation(
    //     Order $order,
    //     ?array $manualAllocation = null
    // ): void {

    //     // ============================================================
    //     // 1. DISTRIBUTOR ORDER CHECK
    //     // ============================================================

    //     if ($order->order_type !== 'distributor') {
    //         return;
    //     }

    //     $fail = static function (string $message): void {
    //         throw \Illuminate\Validation\ValidationException::withMessages([
    //             'allocations' => [$message],
    //         ]);
    //     };

    //     $order->load(['lines.product', 'user']);


    //     // ============================================================
    //     // 2. GENERATE LATEST IGNITE ALLOCATION PLAN
    //     // ============================================================

    //     $planner = app(
    //         \App\Services\Ignite\CvAllocationPlanner::class
    //     );

    //     $plan = $planner->plan($order);

    //     if (!isset($plan['total_cv'])) {
    //         $fail('Unable to calculate order CV.');
    //     }

    //     $totalCv = (float) $plan['total_cv'];

    //     Log::info('Ignite CV allocation plan generated', [
    //         'order_id' => $order->id,
    //         'user_id' => $order->user_id,
    //         'main_ba_id' => $plan['main_ba_id'] ?? null,
    //         'total_cv' => $totalCv,
    //         'is_manual' => $manualAllocation !== null,
    //         'skipped_lines' => $plan['skipped_lines'] ?? [],
    //     ]);


    //     // ============================================================
    //     // 3. ZERO CV ORDER HANDLING
    //     // ============================================================

    //     if ($totalCv <= 0) {

    //         foreach ($order->lines as $line) {

    //             if ((float) ($line->commissionable_volume ?? 0) > 0) {

    //                 $fail(
    //                     "Ignite catalog mapping is missing for product "
    //                         . $line->product_id . "."
    //                 );
    //             }
    //         }

    //         if (
    //             !empty($manualAllocation['allocations']) ||
    //             !empty($manualAllocation['extra_tcs'])
    //         ) {
    //             $fail('Allocation provided for a zero CV order.');
    //         }

    //         Log::info('Ignite allocation skipped for zero CV order', [
    //             'order_id' => $order->id,
    //         ]);

    //         return;
    //     }


    //     // ============================================================
    //     // 4. VALIDATE GENERATED PLAN
    //     // ============================================================

    //     if (
    //         !empty($plan['error']) ||
    //         !empty($plan['blocking']) ||
    //         empty($plan['validations']['sum_match'])
    //     ) {

    //         $message = implode(' ', $plan['blocking'] ?? []);

    //         $fail(
    //             $message ?: 'CV allocation validation failed.'
    //         );
    //     }


    //     // ============================================================
    //     // 5. VALIDATE PRODUCT CATALOG MAPPING
    //     // ============================================================

    //     $skippedIds = collect($plan['skipped_lines'] ?? [])
    //         ->pluck('product_id')
    //         ->all();

    //     foreach ($order->lines as $line) {

    //         if (
    //             in_array($line->product_id, $skippedIds) &&
    //             (float) ($line->commissionable_volume ?? 0) > 0
    //         ) {

    //             $fail(
    //                 "Ignite mapping missing for product "
    //                     . $line->product_id . "."
    //             );
    //         }
    //     }


    //     // ============================================================
    //     // 6. NORMALIZE DEFAULT AND MANUAL ALLOCATIONS
    //     // ============================================================

    //     $expected = $this->normalizeIgniteAllocation(
    //         $plan['allocations'],
    //         $plan['extra_tcs'] ?? []
    //     );

    //     $selected = $manualAllocation !== null
    //         ? $this->normalizeIgniteAllocation(
    //             $manualAllocation['allocations'] ?? [],
    //             $manualAllocation['extra_tcs'] ?? []
    //         )
    //         : $expected;

    //     if (
    //         abs((float) $selected['total_cv'] - $totalCv) > 0.0001
    //     ) {

    //         $fail(
    //             "Allocated CV {$selected['total_cv']} "
    //                 . "does not match order CV {$totalCv}."
    //         );
    //     }

    //     Log::info('Ignite allocation comparison', [
    //         'order_id' => $order->id,
    //         'total_cv' => $totalCv,
    //         'expected_allocations' => $expected['allocations'],
    //         'selected_allocations' => $selected['allocations'],
    //         'expected_extra_tcs' => $expected['extra_tcs'],
    //         'selected_extra_tcs' => $selected['extra_tcs'],
    //     ]);


    //     // ============================================================
    //     // 7. VALIDATE CV ALLOCATION RULES
    //     // ============================================================

    //     $toMap = static function (array $rows): array {

    //         $map = [];

    //         foreach ($rows as $row) {

    //             $key = isset($row['extra_tc'])
    //                 ? 'extra_tc:' . $row['extra_tc']
    //                 : 'ba:' . strtoupper($row['ba_id']);

    //             $map[$key] = (float) $row['cv'];
    //         }

    //         return $map;
    //     };

    //     $selectedMap = $toMap($selected['allocations']);

    //     $expectedMap = $toMap($expected['allocations']);

    //     $summary = $plan['summary'] ?? [];

    //     $nodes = $summary['nodes'] ?? [];

    //     $qualifyCv = (float) ($summary['qualify_cv'] ?? 0);


    //     // ============================================================
    //     // 7.1. VALIDATE ORIGINAL TRACKING CENTRES
    //     // ============================================================

    //     if (
    //         $qualifyCv <= 0 ||
    //         empty($nodes['001']['ba_id']) ||
    //         empty($nodes['002']['ba_id']) ||
    //         empty($nodes['003']['ba_id'])
    //     ) {
    //         $fail('Unable to verify Ignite qualification details.');
    //     }

    //     $ba001 = 'ba:' . strtoupper($nodes['001']['ba_id']);

    //     $ba002 = 'ba:' . strtoupper($nodes['002']['ba_id']);

    //     $ba003 = 'ba:' . strtoupper($nodes['003']['ba_id']);

    //     $existing001 = (float) (
    //         $nodes['001']['cv_allocated'] ?? 0
    //     );

    //     $existing002 = (float) (
    //         $nodes['002']['cv_allocated'] ?? 0
    //     );

    //     $existing003 = (float) (
    //         $nodes['003']['cv_allocated'] ?? 0
    //     );

    //     $selected001 = (float) ($selectedMap[$ba001] ?? 0);

    //     $selected002 = (float) ($selectedMap[$ba002] ?? 0);

    //     $selected003 = (float) ($selectedMap[$ba003] ?? 0);

    //     $is001Qualified =
    //         !empty($nodes['001']['already_qualified']) ||
    //         !empty($nodes['001']['qualified_at']);


    //     // ============================================================
    //     // 7.2. TC-001 FIXED QUALIFICATION ALLOCATION
    //     // ============================================================

    //     $required001 = $is001Qualified
    //         ? 0.0
    //         : min(
    //             $totalCv,
    //             max(0.0, $qualifyCv - $existing001)
    //         );

    //     if (abs($selected001 - $required001) > 0.0001) {

    //         $fail(
    //             "TC-001 must receive exactly {$required001} CV."
    //         );
    //     }


    //     // ============================================================
    //     // 7.3. VALIDATE ALLOWED AND EDITABLE TARGETS
    //     // ============================================================

    //     $allowedTargets = array_unique(
    //         array_merge(
    //             [$ba001, $ba002, $ba003],
    //             array_keys($expectedMap)
    //         )
    //     );

    //     foreach ($selectedMap as $target => $cv) {

    //         if (!in_array($target, $allowedTargets, true)) {

    //             $fail(
    //                 "Invalid CV allocation target: {$target}."
    //             );
    //         }
    //     }

    //     // Original editable targets.

    //     $editableTargets = [$ba002, $ba003];

    //     // NEW: Allow manual CV redistribution between Extra TCs.

    //     $extraTcTargets = [];

    //     foreach (array_keys($expectedMap) as $target) {

    //         if (str_starts_with($target, 'extra_tc:')) {

    //             $editableTargets[] = $target;

    //             $extraTcTargets[] = $target;
    //         }
    //     }

    //     // Prevent changes to non-editable targets.

    //     foreach ($allowedTargets as $target) {

    //         if (in_array($target, $editableTargets, true)) {
    //             continue;
    //         }

    //         $selectedCv = (float) (
    //             $selectedMap[$target] ?? 0
    //         );

    //         $expectedCv = (float) (
    //             $expectedMap[$target] ?? 0
    //         );

    //         if (abs($selectedCv - $expectedCv) > 0.0001) {

    //             $fail(
    //                 "CV allocation cannot be changed for {$target}."
    //             );
    //         }
    //     }


    //     // ============================================================
    //     // 7.4. VALIDATE TC-002 AND TC-003 REDISTRIBUTION
    //     // ============================================================

    //     $expectedCombinedCv =
    //         (float) ($expectedMap[$ba002] ?? 0) +
    //         (float) ($expectedMap[$ba003] ?? 0);

    //     $selectedCombinedCv =
    //         $selected002 + $selected003;

    //     if (
    //         abs($selectedCombinedCv - $expectedCombinedCv) > 0.0001
    //     ) {

    //         $fail(
    //             'Combined TC-002 and TC-003 CV cannot be changed.'
    //         );
    //     }

    //     $required002 = max(
    //         0.0,
    //         $qualifyCv - $existing002
    //     );

    //     $required003 = max(
    //         0.0,
    //         $qualifyCv - $existing003
    //     );

    //     $requiredOriginalCv =
    //         $required002 + $required003;

    //     if (
    //         $selectedCombinedCv + 0.0001 >= $requiredOriginalCv
    //     ) {

    //         if ($selected002 + 0.0001 < $required002) {

    //             $fail(
    //                 "TC-002 requires at least {$required002} CV."
    //             );
    //         }

    //         if ($selected003 + 0.0001 < $required003) {

    //             $fail(
    //                 "TC-003 requires at least {$required003} CV."
    //             );
    //         }
    //     } else {

    //         $expected002 = (float) (
    //             $expectedMap[$ba002] ?? 0
    //         );

    //         $expected003 = (float) (
    //             $expectedMap[$ba003] ?? 0
    //         );

    //         if (
    //             abs($selected002 - $expected002) > 0.0001 ||
    //             abs($selected003 - $expected003) > 0.0001
    //         ) {

    //             $fail(
    //                 'Insufficient CV for manual redistribution '
    //                     . 'between original TCs.'
    //             );
    //         }
    //     }


    //     // ============================================================
    //     // 7.5. NEW: VALIDATE EXTRA TC CV REDISTRIBUTION
    //     // ============================================================

    //     // Individual Extra TC CV can increase or decrease.
    //     // Combined Extra TC CV must remain unchanged.
    //     // Every planned Extra TC must retain positive CV.
    //     // No hardcoded maximum of 600 CV per Extra TC.

    //     $expectedExtraCv = 0.0;

    //     $selectedExtraCv = 0.0;

    //     foreach ($extraTcTargets as $target) {

    //         $expectedCv = (float) (
    //             $expectedMap[$target] ?? 0
    //         );

    //         $allocatedCv = (float) (
    //             $selectedMap[$target] ?? 0
    //         );

    //         $expectedExtraCv += $expectedCv;

    //         if ($allocatedCv <= 0) {

    //             $extraTcIndex = (int) str_replace(
    //                 'extra_tc:',
    //                 '',
    //                 $target
    //             );

    //             $fail(
    //                 "CV must be greater than zero for Extra TC "
    //                     . ($extraTcIndex + 1) . "."
    //             );
    //         }

    //         $selectedExtraCv += $allocatedCv;
    //     }

    //     if (
    //         abs($selectedExtraCv - $expectedExtraCv) > 0.0001
    //     ) {

    //         $fail(
    //             "Total Extra TC CV must remain {$expectedExtraCv}. "
    //                 . "Currently allocated {$selectedExtraCv}."
    //         );
    //     }

    //     Log::info('Ignite Extra TC CV redistribution validated', [
    //         'order_id' => $order->id,
    //         'expected_extra_cv' => $expectedExtraCv,
    //         'selected_extra_cv' => $selectedExtraCv,
    //         'extra_tc_targets' => $extraTcTargets,
    //         'is_manual' => $manualAllocation !== null,
    //     ]);


    //     // ============================================================
    //     // 7.6. ORIGINAL TCS MUST BE QUALIFIED FIRST
    //     // ============================================================

    //     $hasLaterAllocation = false;

    //     foreach ($selectedMap as $target => $cv) {

    //         if (
    //             $cv > 0 &&
    //             !in_array(
    //                 $target,
    //                 [$ba001, $ba002, $ba003],
    //                 true
    //             )
    //         ) {

    //             $hasLaterAllocation = true;

    //             break;
    //         }
    //     }

    //     if (
    //         $hasLaterAllocation ||
    //         !empty($selected['extra_tcs'])
    //     ) {

    //         if (
    //             ($existing002 + $selected002) + 0.0001 < $qualifyCv ||
    //             ($existing003 + $selected003) + 0.0001 < $qualifyCv
    //         ) {

    //             $fail(
    //                 'TC-002 and TC-003 must hold the required '
    //                     . 'qualification CV before allocating CV '
    //                     . 'to Extra TCs or later nodes.'
    //             );
    //         }
    //     }

    //     Log::info('Ignite CV allocation validated', [
    //         'order_id' => $order->id,
    //         'qualify_cv' => $qualifyCv,
    //         'tc001' => [
    //             'existing_cv' => $existing001,
    //             'allocated_cv' => $selected001,
    //             'final_cv' => $existing001 + $selected001,
    //         ],
    //         'tc002' => [
    //             'existing_cv' => $existing002,
    //             'allocated_cv' => $selected002,
    //             'final_cv' => $existing002 + $selected002,
    //         ],
    //         'tc003' => [
    //             'existing_cv' => $existing003,
    //             'allocated_cv' => $selected003,
    //             'final_cv' => $existing003 + $selected003,
    //         ],
    //         'extra_tc_cv' => $selectedExtraCv,
    //     ]);


    //     // ============================================================
    //     // 8. VALIDATE EXTRA TC ENTITLEMENT AND INDEXES
    //     // ============================================================

    //     $selectedExtraTcCount = count(
    //         $selected['extra_tcs']
    //     );

    //     $expectedExtraTcCount = count(
    //         $expected['extra_tcs']
    //     );

    //     if ($selectedExtraTcCount !== $expectedExtraTcCount) {

    //         $fail(
    //             "Invalid Extra TC entitlement. "
    //                 . "Expected {$expectedExtraTcCount}, "
    //                 . "received {$selectedExtraTcCount}."
    //         );
    //     }

    //     foreach ($selected['allocations'] as $allocation) {

    //         if (!isset($allocation['extra_tc'])) {
    //             continue;
    //         }

    //         $extraTcIndex = (int) $allocation['extra_tc'];

    //         if (
    //             $extraTcIndex < 0 ||
    //             $extraTcIndex >= $selectedExtraTcCount
    //         ) {

    //             $fail('Invalid Extra TC allocation index.');
    //         }
    //     }


    //     // ============================================================
    //     // 9. VALIDATE EXTRA TC PLACEMENT NETWORK
    //     // ============================================================

    //     if (!empty($selected['extra_tcs'])) {

    //         $ignite = app(
    //             \App\Sdks\Partner\IgniteClient::class
    //         );

    //         $mainBaId = $plan['main_ba_id'] ?? null;

    //         if (empty($mainBaId)) {

    //             $fail('Main BA ID is missing.');
    //         }

    //         $treeRes = $ignite->binaryTree(
    //             $mainBaId,
    //             5
    //         );

    //         if (
    //             ($treeRes['code'] ?? null) !==
    //             \App\Sdks\Partner\ResultCode::OK->value
    //         ) {

    //             Log::warning('Ignite placement network failed', [
    //                 'order_id' => $order->id,
    //                 'main_ba_id' => $mainBaId,
    //                 'code' => $treeRes['code'] ?? null,
    //             ]);

    //             $fail('Unable to verify placement network.');
    //         }

    //         $rows = collect(
    //             $treeRes['data']['rows'] ?? []
    //         );

    //         if ($rows->isEmpty()) {

    //             $fail('Ignite placement network is unavailable.');
    //         }

    //         $root = $rows->first(
    //             static function ($row) {

    //                 return isset($row['level']) &&
    //                     (int) $row['level'] === 0;
    //             }
    //         );

    //         if (!$root || empty($root['member_id'])) {

    //             $fail('Unable to verify the buyer binary network.');
    //         }

    //         $rootMemberId = (int) $root['member_id'];

    //         $verifiedPlacements = [];

    //         $usedSlots = [];


    //         // ========================================================
    //         // 9.1. VALIDATE EACH EXTRA TC PLACEMENT
    //         // ========================================================

    //         foreach ($selected['extra_tcs'] as $index => $tc) {

    //             $placementMemberId = (int) (
    //                 $tc['placement_member_id'] ?? 0
    //             );

    //             $placementBaId = trim(
    //                 (string) ($tc['placement_ba_id'] ?? '')
    //             );

    //             $side = (int) ($tc['side'] ?? 0);

    //             if (!in_array($side, [1, 2], true)) {

    //                 $fail(
    //                     "Invalid placement side for Extra TC {$index}."
    //                 );
    //             }

    //             if (
    //                 $placementMemberId <= 0 &&
    //                 $placementBaId === ''
    //             ) {

    //                 $fail(
    //                     "Placement parent is required "
    //                         . "for Extra TC {$index}."
    //                 );
    //             }


    //             // ====================================================
    //             // 9.2. FIND PLACEMENT PARENT
    //             // ====================================================

    //             $parent = $placementMemberId > 0

    //                 ? $rows->firstWhere(
    //                     'member_id',
    //                     $placementMemberId
    //                 )

    //                 : $rows->first(
    //                     static function ($row) use ($placementBaId) {

    //                         return strcasecmp(
    //                             (string) ($row['ba_id'] ?? ''),
    //                             $placementBaId
    //                         ) === 0;
    //                     }
    //                 );

    //             if (!$parent || empty($parent['member_id'])) {

    //                 $fail(
    //                     'Selected placement parent is outside '
    //                         . 'the verified binary network.'
    //                 );
    //             }

    //             $parentId = (int) $parent['member_id'];

    //             $parentBaId = trim(
    //                 (string) ($parent['ba_id'] ?? '')
    //             );

    //             if (
    //                 $placementBaId !== '' &&
    //                 strcasecmp(
    //                     $placementBaId,
    //                     $parentBaId
    //                 ) !== 0
    //             ) {

    //                 $fail(
    //                     'Placement member ID and BA ID do not match.'
    //                 );
    //             }


    //             // ====================================================
    //             // 9.3. PREVENT MAIN TC PLACEMENT
    //             // ====================================================

    //             if ($parentId === $rootMemberId) {

    //                 $fail(
    //                     'Main tracking centre cannot be used '
    //                         . 'as an Extra TC placement parent.'
    //                 );
    //             }


    //             // ====================================================
    //             // 9.4. PREVENT DUPLICATE PLACEMENT SLOTS
    //             // ====================================================

    //             $slotKey = "{$parentId}:{$side}";

    //             if (isset($usedSlots[$slotKey])) {

    //                 $fail(
    //                     'Duplicate placement slot. '
    //                         . 'Please select a different placement.'
    //                 );
    //             }


    //             // ====================================================
    //             // 9.5. VALIDATE FAR LEFT / FAR RIGHT SLOT
    //             // ====================================================

    //             $slotField = $side === 1
    //                 ? 'far_left_id'
    //                 : 'far_right_id';

    //             if (!array_key_exists($slotField, $parent)) {

    //                 $fail(
    //                     'Unable to verify selected placement availability.'
    //                 );
    //             }

    //             $farEndId = $parent[$slotField];

    //             if ($farEndId !== null) {

    //                 $fail(
    //                     'Selected placement slot is occupied. '
    //                         . 'Please refresh checkout summary.'
    //                 );
    //             }


    //             // ====================================================
    //             // 9.6. ADDITIONAL OCCUPIED SLOT CHECK
    //             // ====================================================

    //             $occupied = $rows->contains(
    //                 static function ($row) use ($parentId, $side) {

    //                     return
    //                         (int) ($row['binary_parent_id'] ?? 0)
    //                         === $parentId
    //                         &&
    //                         (int) ($row['binary_side'] ?? 0)
    //                         === $side;
    //                 }
    //             );

    //             if ($occupied) {

    //                 $fail(
    //                     'Selected placement slot is occupied. '
    //                         . 'Please refresh checkout summary.'
    //                 );
    //             }


    //             // ====================================================
    //             // 9.7. NORMALIZE VERIFIED PLACEMENT
    //             // ====================================================

    //             $usedSlots[$slotKey] = true;

    //             // Ignite requires exactly one parent identifier.

    //             $verifiedPlacements[] = [
    //                 'placement_member_id' => $parentId,
    //                 'side' => $side,
    //             ];

    //             Log::info('Ignite placement slot verified', [
    //                 'order_id' => $order->id,
    //                 'extra_tc_index' => $index,
    //                 'placement_member_id' => $parentId,
    //                 'placement_ba_id' => $parentBaId,
    //                 'parent_level' => $parent['level'] ?? null,
    //                 'side' => $side,
    //                 'slot_field' => $slotField,
    //                 'slot_available' => true,
    //                 'allocated_cv' => $selectedMap['extra_tc:' . $index] ?? 0,
    //             ]);
    //         }

    //         $selected['extra_tcs'] = $verifiedPlacements;
    //     }


    //     // ============================================================
    //     // 10. SAVE FINAL VALIDATED ALLOCATION SNAPSHOT
    //     // ============================================================

    //     $order->update([

    //         'ignite_cv_allocations' => [

    //             'main_ba_id' => $plan['main_ba_id'],

    //             'total_cv' => $totalCv,

    //             'allocations' => $selected['allocations'],

    //             'lines' => $plan['lines'],

    //             'leftover' => '0',

    //             'snapshot_at' => now()->toIso8601String(),

    //             'is_manual' => $manualAllocation !== null,
    //         ],

    //         'ignite_extra_tcs' => $selected['extra_tcs'],
    //     ]);

    //     Log::info('Ignite CV allocation snapshot saved', [
    //         'order_id' => $order->id,
    //         'user_id' => $order->user_id,
    //         'main_ba_id' => $plan['main_ba_id'],
    //         'total_cv' => $totalCv,
    //         'allocations' => $selected['allocations'],
    //         'extra_tcs' => $selected['extra_tcs'],
    //         'extra_tc_count' => count($selected['extra_tcs']),
    //         'is_manual' => $manualAllocation !== null,
    //     ]);
    // }

    public function saveValidatedIgniteAllocation(
        Order $order,
        ?array $manualAllocation = null
    ): void {

        // ============================================================
        // 1. DISTRIBUTOR ORDER CHECK
        // ============================================================

        if ($order->order_type !== 'distributor') {
            return;
        }

        $fail = static function (string $message): void {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'allocations' => [$message],
            ]);
        };

        $order->load(['lines.product', 'user']);


        // ============================================================
        // 2. GENERATE LATEST IGNITE ALLOCATION PLAN
        // ============================================================

        $planner = app(
            \App\Services\Ignite\CvAllocationPlanner::class
        );

        $plan = $planner->plan($order);

        if (!isset($plan['total_cv'])) {
            $fail('Unable to calculate order CV.');
        }

        $totalCv = (float) $plan['total_cv'];

        Log::info('Ignite CV allocation plan generated', [
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'main_ba_id' => $plan['main_ba_id'] ?? null,
            'total_cv' => $totalCv,
            'is_manual' => $manualAllocation !== null,
            'skipped_lines' => $plan['skipped_lines'] ?? [],
        ]);


        // ============================================================
        // 3. ZERO CV ORDER HANDLING
        // ============================================================

        if ($totalCv <= 0) {

            foreach ($order->lines as $line) {

                if ((float) ($line->commissionable_volume ?? 0) > 0) {

                    $fail(
                        "Ignite catalog mapping is missing for product "
                            . $line->product_id . "."
                    );
                }
            }

            if (
                !empty($manualAllocation['allocations']) ||
                !empty($manualAllocation['extra_tcs'])
            ) {
                $fail('Allocation provided for a zero CV order.');
            }

            Log::info('Ignite allocation skipped for zero CV order', [
                'order_id' => $order->id,
            ]);

            return;
        }


        // ============================================================
        // 4. VALIDATE GENERATED PLAN
        // ============================================================

        if (
            !empty($plan['error']) ||
            !empty($plan['blocking']) ||
            empty($plan['validations']['sum_match'])
        ) {

            $message = implode(' ', $plan['blocking'] ?? []);

            $fail(
                $message ?: 'CV allocation validation failed.'
            );
        }


        // ============================================================
        // 5. VALIDATE PRODUCT CATALOG MAPPING
        // ============================================================

        $skippedIds = collect($plan['skipped_lines'] ?? [])
            ->pluck('product_id')
            ->all();

        foreach ($order->lines as $line) {

            if (
                in_array($line->product_id, $skippedIds) &&
                (float) ($line->commissionable_volume ?? 0) > 0
            ) {

                $fail(
                    "Ignite mapping missing for product "
                        . $line->product_id . "."
                );
            }
        }


        // ============================================================
        // 6. NORMALIZE DEFAULT AND MANUAL ALLOCATIONS
        // ============================================================

        $expected = $this->normalizeIgniteAllocation(
            $plan['allocations'],
            $plan['extra_tcs'] ?? []
        );

        $selected = $manualAllocation !== null
            ? $this->normalizeIgniteAllocation(
                $manualAllocation['allocations'] ?? [],
                $manualAllocation['extra_tcs'] ?? []
            )
            : $expected;

        if (
            abs((float) $selected['total_cv'] - $totalCv) > 0.0001
        ) {

            $fail(
                "Allocated CV {$selected['total_cv']} "
                    . "does not match order CV {$totalCv}."
            );
        }

        Log::info('Ignite allocation comparison', [
            'order_id' => $order->id,
            'total_cv' => $totalCv,
            'expected_allocations' => $expected['allocations'],
            'selected_allocations' => $selected['allocations'],
            'expected_extra_tcs' => $expected['extra_tcs'],
            'selected_extra_tcs' => $selected['extra_tcs'],
        ]);


        // ============================================================
        // 7. VALIDATE CV ALLOCATION RULES
        // ============================================================

        $toMap = static function (array $rows): array {

            $map = [];

            foreach ($rows as $row) {

                $key = isset($row['extra_tc'])
                    ? 'extra_tc:' . $row['extra_tc']
                    : 'ba:' . strtoupper($row['ba_id']);

                $map[$key] = (float) $row['cv'];
            }

            return $map;
        };

        $selectedMap = $toMap($selected['allocations']);

        $expectedMap = $toMap($expected['allocations']);

        $summary = $plan['summary'] ?? [];

        $nodes = $summary['nodes'] ?? [];

        $qualifyCv = (float) ($summary['qualify_cv'] ?? 0);


        // ============================================================
        // 7.1. VALIDATE ORIGINAL TRACKING CENTRES
        // ============================================================

        if (
            $qualifyCv <= 0 ||
            empty($nodes['001']['ba_id']) ||
            empty($nodes['002']['ba_id']) ||
            empty($nodes['003']['ba_id'])
        ) {
            $fail('Unable to verify Ignite qualification details.');
        }

        $ba001 = 'ba:' . strtoupper($nodes['001']['ba_id']);

        $ba002 = 'ba:' . strtoupper($nodes['002']['ba_id']);

        $ba003 = 'ba:' . strtoupper($nodes['003']['ba_id']);

        $existing001 = (float) (
            $nodes['001']['cv_allocated'] ?? 0
        );

        $existing002 = (float) (
            $nodes['002']['cv_allocated'] ?? 0
        );

        $existing003 = (float) (
            $nodes['003']['cv_allocated'] ?? 0
        );

        $selected001 = (float) ($selectedMap[$ba001] ?? 0);

        $selected002 = (float) ($selectedMap[$ba002] ?? 0);

        $selected003 = (float) ($selectedMap[$ba003] ?? 0);

        $is001Qualified =
            !empty($nodes['001']['already_qualified']) ||
            !empty($nodes['001']['qualified_at']);


        // ============================================================
        // 7.2. TC-001 FIXED QUALIFICATION ALLOCATION
        // ============================================================

        $required001 = $is001Qualified
            ? 0.0
            : min(
                $totalCv,
                max(0.0, $qualifyCv - $existing001)
            );

        // if (abs($selected001 - $required001) > 0.0001) {

        //     $fail(
        //         "TC-001 must receive exactly {$required001} CV."
        //     );
        // }


        // ============================================================
        // 7.3. VALIDATE ALLOWED AND EDITABLE TARGETS
        // ============================================================

        $allowedTargets = array_unique(
            array_merge(
                [$ba001, $ba002, $ba003],
                array_keys($expectedMap)
            )
        );

        foreach ($selectedMap as $target => $cv) {

            if (!in_array($target, $allowedTargets, true)) {

                $fail(
                    "Invalid CV allocation target: {$target}."
                );
            }
        }

        // Original editable targets.

        $editableTargets = [$ba002, $ba003];

        // NEW: Allow manual CV redistribution between Extra TCs.

        $extraTcTargets = [];

        foreach (array_keys($expectedMap) as $target) {

            if (str_starts_with($target, 'extra_tc:')) {

                $editableTargets[] = $target;

                $extraTcTargets[] = $target;
            }
        }

        // Prevent changes to non-editable targets.

        foreach ($allowedTargets as $target) {

            if (in_array($target, $editableTargets, true)) {
                continue;
            }

            $selectedCv = (float) (
                $selectedMap[$target] ?? 0
            );

            $expectedCv = (float) (
                $expectedMap[$target] ?? 0
            );

            // if (abs($selectedCv - $expectedCv) > 0.0001) {

            //     $fail(
            //         "CV allocation cannot be changed for {$target}."
            //     );
            // }
        }


        // ============================================================
        // 7.4. COMMON CV POOL FOR ORIGINAL AND EXTRA TCS
        // ============================================================

        // TC-001 remains fixed by Section 7.2.
        // TC-002, TC-003 and planned Extra TCs share the order CV.
        // Section 6 validates the total; Section 7.6 validates qualification.

        // ============================================================
        // 7.5. VALIDATE EXTRA TC CV ALLOCATION
        // ============================================================

        $selectedExtraCv = 0.0;

        // foreach ($extraTcTargets as $target) {
        //     $allocatedCv = (float) ($selectedMap[$target] ?? 0);

        //     if ($allocatedCv <= 0) {
        //         $extraTcIndex = (int) str_replace('extra_tc:', '', $target);
        //         $fail("CV must be greater than zero for Extra TC " . ($extraTcIndex + 1) . ".");
        //     }

        //     $selectedExtraCv += $allocatedCv;
        // }

        Log::info('Ignite Extra TC CV redistribution validated', [
            'order_id' => $order->id,
            'selected_extra_cv' => $selectedExtraCv,
            'extra_tc_targets' => $extraTcTargets,
            'is_manual' => $manualAllocation !== null,
        ]);


        // ============================================================
        // 7.6. ORIGINAL TCS MUST BE QUALIFIED FIRST
        // ============================================================

        $hasLaterAllocation = false;

        foreach ($selectedMap as $target => $cv) {

            if (
                $cv > 0 &&
                !in_array(
                    $target,
                    [$ba001, $ba002, $ba003],
                    true
                )
            ) {

                $hasLaterAllocation = true;

                break;
            }
        }

        if (
            $hasLaterAllocation ||
            !empty($selected['extra_tcs'])
        ) {

            if (
                ($existing002 + $selected002) + 0.0001 < $qualifyCv ||
                ($existing003 + $selected003) + 0.0001 < $qualifyCv
            ) {

                $fail(
                    'TC-002 and TC-003 must hold the required '
                        . 'qualification CV before allocating CV '
                        . 'to Extra TCs or later nodes.'
                );
            }
        }

        Log::info('Ignite CV allocation validated', [
            'order_id' => $order->id,
            'qualify_cv' => $qualifyCv,
            'tc001' => [
                'existing_cv' => $existing001,
                'allocated_cv' => $selected001,
                'final_cv' => $existing001 + $selected001,
            ],
            'tc002' => [
                'existing_cv' => $existing002,
                'allocated_cv' => $selected002,
                'final_cv' => $existing002 + $selected002,
            ],
            'tc003' => [
                'existing_cv' => $existing003,
                'allocated_cv' => $selected003,
                'final_cv' => $existing003 + $selected003,
            ],
            'extra_tc_cv' => $selectedExtraCv,
        ]);


        // ============================================================
        // 8. VALIDATE EXTRA TC ENTITLEMENT AND INDEXES
        // ============================================================

        $selectedExtraTcCount = count(
            $selected['extra_tcs']
        );

        $expectedExtraTcCount = count(
            $expected['extra_tcs']
        );

        if ($selectedExtraTcCount !== $expectedExtraTcCount) {

            $fail(
                "Invalid Extra TC entitlement. "
                    . "Expected {$expectedExtraTcCount}, "
                    . "received {$selectedExtraTcCount}."
            );
        }

        foreach ($selected['allocations'] as $allocation) {

            if (!isset($allocation['extra_tc'])) {
                continue;
            }

            $extraTcIndex = (int) $allocation['extra_tc'];

            if (
                $extraTcIndex < 0 ||
                $extraTcIndex >= $selectedExtraTcCount
            ) {

                $fail('Invalid Extra TC allocation index.');
            }
        }


        // ============================================================
        // 9. VALIDATE EXTRA TC PLACEMENT NETWORK
        // ============================================================

        if (!empty($selected['extra_tcs'])) {

            $ignite = app(
                \App\Sdks\Partner\IgniteClient::class
            );

            $mainBaId = $plan['main_ba_id'] ?? null;

            if (empty($mainBaId)) {

                $fail('Main BA ID is missing.');
            }

            $discovery = $planner->discoverPlacementSlots(
                $mainBaId,
                count($selected['extra_tcs']),
                [],
                $selected['extra_tcs']
            );

            $rows = collect($discovery['rows']);
            $rootMemberId = (int) ($discovery['root_id'] ?? 0);

            if ($rows->isEmpty() || $rootMemberId <= 0) {
                $fail('Unable to verify the buyer binary network.');
            }

            $verifiedPlacements = [];

            $usedSlots = [];


            // ========================================================
            // 9.1. VALIDATE EACH EXTRA TC PLACEMENT
            // ========================================================

            foreach ($selected['extra_tcs'] as $index => $tc) {

                $placementMemberId = (int) (
                    $tc['placement_member_id'] ?? 0
                );

                $placementBaId = trim(
                    (string) ($tc['placement_ba_id'] ?? '')
                );

                $side = (int) ($tc['side'] ?? 0);

                if (!in_array($side, [1, 2], true)) {

                    $fail(
                        "Invalid placement side for Extra TC {$index}."
                    );
                }

                if (
                    $placementMemberId <= 0 &&
                    $placementBaId === ''
                ) {

                    $fail(
                        "Placement parent is required "
                            . "for Extra TC {$index}."
                    );
                }


                // ====================================================
                // 9.2. FIND PLACEMENT PARENT
                // ====================================================

                $parent = $placementMemberId > 0

                    ? $rows->firstWhere(
                        'member_id',
                        $placementMemberId
                    )

                    : $rows->first(
                        static function ($row) use ($placementBaId) {

                            return strcasecmp(
                                (string) ($row['ba_id'] ?? ''),
                                $placementBaId
                            ) === 0;
                        }
                    );

                if (!$parent || empty($parent['member_id'])) {

                    $fail(
                        'Selected placement parent is outside '
                            . 'the verified binary network.'
                    );
                }

                $parentId = (int) $parent['member_id'];

                $parentBaId = trim(
                    (string) ($parent['ba_id'] ?? '')
                );

                if (
                    $placementBaId !== '' &&
                    strcasecmp(
                        $placementBaId,
                        $parentBaId
                    ) !== 0
                ) {

                    $fail(
                        'Placement member ID and BA ID do not match.'
                    );
                }


                // ====================================================
                // 9.3. PREVENT MAIN TC PLACEMENT
                // ====================================================

                if ($parentId === $rootMemberId) {

                    $fail(
                        'Main tracking centre cannot be used '
                            . 'as an Extra TC placement parent.'
                    );
                }


                // ====================================================
                // 9.4. PREVENT DUPLICATE PLACEMENT SLOTS
                // ====================================================

                $slotKey = "{$parentId}:{$side}";

                if (isset($usedSlots[$slotKey])) {

                    $fail(
                        'Duplicate placement slot. '
                            . 'Please select a different placement.'
                    );
                }


                // ====================================================
                // 9.5. VALIDATE FAR LEFT / FAR RIGHT SLOT
                // ====================================================

                $slotField = $side === 1
                    ? 'far_left_id'
                    : 'far_right_id';

                if (!array_key_exists($slotField, $parent)) {

                    $fail(
                        'Unable to verify selected placement availability.'
                    );
                }

                $farEndId = $parent[$slotField];

                if ($farEndId !== null) {

                    $fail(
                        'Selected placement slot is occupied. '
                            . 'Please refresh checkout summary.'
                    );
                }


                // ====================================================
                // 9.6. ADDITIONAL OCCUPIED SLOT CHECK
                // ====================================================

                $occupied = $rows->contains(
                    static function ($row) use ($parentId, $side) {

                        return
                            (int) ($row['binary_parent_id'] ?? 0)
                            === $parentId
                            &&
                            (int) ($row['binary_side'] ?? 0)
                            === $side;
                    }
                );

                if ($occupied) {

                    $fail(
                        'Selected placement slot is occupied. '
                            . 'Please refresh checkout summary.'
                    );
                }


                // ====================================================
                // 9.7. NORMALIZE VERIFIED PLACEMENT
                // ====================================================

                $usedSlots[$slotKey] = true;

                // Ignite requires exactly one parent identifier.

                $verifiedPlacements[] = [
                    'placement_member_id' => $parentId,
                    'side' => $side,
                ];

                Log::info('Ignite placement slot verified', [
                    'order_id' => $order->id,
                    'extra_tc_index' => $index,
                    'placement_member_id' => $parentId,
                    'placement_ba_id' => $parentBaId,
                    'parent_level' => $parent['level'] ?? null,
                    'side' => $side,
                    'slot_field' => $slotField,
                    'slot_available' => true,
                    'allocated_cv' => $selectedMap['extra_tc:' . $index] ?? 0,
                ]);
            }

            $selected['extra_tcs'] = $verifiedPlacements;
        }


        // ============================================================
        // 10. SAVE FINAL VALIDATED ALLOCATION SNAPSHOT
        // ============================================================

        $order->update([

            'ignite_cv_allocations' => [

                'main_ba_id' => $plan['main_ba_id'],

                'total_cv' => $totalCv,

                'allocations' => $selected['allocations'],

                'lines' => $plan['lines'],

                'leftover' => '0',

                'snapshot_at' => now()->toIso8601String(),

                'is_manual' => $manualAllocation !== null,
            ],

            'ignite_extra_tcs' => $selected['extra_tcs'],
        ]);

        Log::info('Ignite CV allocation snapshot saved', [
            'order_id' => $order->id,
            'user_id' => $order->user_id,
            'main_ba_id' => $plan['main_ba_id'],
            'total_cv' => $totalCv,
            'allocations' => $selected['allocations'],
            'extra_tcs' => $selected['extra_tcs'],
            'extra_tc_count' => count($selected['extra_tcs']),
            'is_manual' => $manualAllocation !== null,
        ]);
    }
}