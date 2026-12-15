<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\Brand;
use App\Models\Category;
use App\Models\NotifyMe;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\Product;
use App\Models\ProductImage;
use Exception;

use App\Models\ProductReview;
use App\Models\ProductVariant;
use App\Models\Setting;
use Throwable;
use App\Models\User;
use Carbon\Carbon;
use App\Models\VariantImage;
use App\Models\Wishlist;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use App\Traits\AuditLogTrait;
use Illuminate\Support\Facades\Mail;
use App\Services\NotificationService;
// ============================================================
// IMPORTS FOR IMAGE OPTIMIZATION
// ============================================================
use Intervention\Image\ImageManager;
use Illuminate\Support\Facades\File;
// ============================================================

use App\Services\IgniteProductService;

class ProductController extends Controller
{
    use AuditLogTrait;

    protected NotificationService $notificationService;

    private ?ImageManager $imageManager = null;

    public function __construct(
        NotificationService $notificationService,
        protected IgniteProductService $igniteProduct,
    ) {
        $this->notificationService = $notificationService;
    }
    /**
     * Get user's wishlist product IDs
     */
    protected function getUserWishlistIds($userId = null)
    {
        if ($userId) {
            return Wishlist::where('user_id', $userId)
                ->pluck('product_id')
                ->toArray();
        }

        if (auth('sanctum')->check()) {
            return Wishlist::where('user_id', auth('sanctum')->id())
                ->pluck('product_id')
                ->toArray();
        }

        return [];
    }

    protected function getVariantStatus($variant)
    {
        if (!$variant->is_active) return 'inactive';
        if ($variant->stock_quantity <= 0) return 'out_of_stock';
        if ($variant->stock_quantity <= $variant->low_stock_threshold) return 'low_stock';
        return 'active';
    }

    public function swapImageOrder(Request $request, Product $product)
    {
        $request->validate([
            'image_id_1' => 'required|exists:product_images,id',
            'image_id_2' => 'required|exists:product_images,id',
        ]);

        if ($request->image_id_1 == $request->image_id_2) {
            return response()->json([
                'message' => 'Both image ids are same.',
            ], 422);
        }

        DB::beginTransaction();
        try {
            // Both images must belong to this product
            $image1 = $product->images()->where('id', $request->image_id_1)->first();
            $image2 = $product->images()->where('id', $request->image_id_2)->first();

            if (!$image1 || !$image2) {
                DB::rollBack();
                return response()->json([
                    'message' => 'One or both images do not belong to this product.',
                ], 422);
            }

            // Swap their sort_order
            $temp = $image1->sort_order;
            $image1->update(['sort_order' => $image2->sort_order]);
            $image2->update(['sort_order' => $temp]);

            DB::commit();

            // Reload with sorted images
            $product->load(['category', 'subcategory', 'taxCategory', 'images', 'variants.images']);

            $userId      = $request->query('user_id');
            $wishlistIds = $this->getUserWishlistIds($userId);

            return response()->json([
                'message' => 'Image order swapped successfully.',
                'data'    => $this->formatProduct($product, $wishlistIds),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to swap image order.',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    protected function getProductImageUrl($product)
    {
        // Check product images first
        $primaryImage = $product->images->where('is_primary', true)->first()
            ?? $product->images->first();

        if ($primaryImage) {
            return asset('storage/' . $primaryImage->image);
        }

        // Fallback to variant images
        $firstVariant = $product->variants->first();
        if ($firstVariant) {
            $variantImage = $firstVariant->images->where('is_primary', true)->first()
                ?? $firstVariant->images->first();
            if ($variantImage) {
                return asset('storage/' . $variantImage->image);
            }
        }



        return null;
    }
    /**
     * Batch-load combo children for all combo products on the current page.
     * Returns: [ parent_product_id => [ childPayload, childPayload, ... ] ]
     *
     * Avoids N+1 by doing ONE query for all child products across the page.
     */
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

    // public function setPrimaryProduct($productId)
    // {
    //     try {
    //         $product = Product::find($productId);

    //         if (!$product) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Product not found.',
    //             ], 404);
    //         }

    //         DB::transaction(function () use ($product) {

    //             // Find all products connected through product_variants.
    //             $connectedProductIds = DB::table('product_variants')
    //                 ->where(function ($query) use ($product) {
    //                     $query->where('parent_product_id', $product->id)
    //                         ->orWhere('product_id', $product->id);
    //                 })
    //                 ->get(['parent_product_id', 'product_id'])
    //                 ->flatMap(function ($variant) {
    //                     return [
    //                         $variant->parent_product_id,
    //                         $variant->product_id,
    //                     ];
    //                 })
    //                 ->filter()
    //                 ->unique()
    //                 ->values()
    //                 ->all();

    //             // Include the selected product.
    //             $connectedProductIds[] = $product->id;

    //             $connectedProductIds = array_values(
    //                 array_unique($connectedProductIds)
    //             );

    //             // Lock connected products and reset their primary status.
    //             Product::whereIn('id', $connectedProductIds)
    //                 ->lockForUpdate()
    //                 ->get();

    //             Product::whereIn('id', $connectedProductIds)
    //                 ->update(['is_primary' => false]);

    //             // Set only the selected product as primary.
    //             $product->is_primary = true;
    //             $product->save();
    //         });

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Product set as primary successfully.',
    //             'data' => [
    //                 'product_id' => $product->id,
    //                 'is_primary' => (bool) $product->fresh()->is_primary,
    //             ],
    //         ], 200);
    //     } catch (\Throwable $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Unable to set primary product.',
    //             'error' => $e->getMessage(),
    //         ], 500);
    //     }
    // }
    public function setPrimaryProduct(Request $request, $productId)
    {
        try {
            $request->validate([
                'is_primary' => 'required|boolean',
            ]);

            $product = Product::find($productId);

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found.',
                ], 404);
            }

            DB::transaction(function () use ($product, $request) {

                if ($request->boolean('is_primary')) {

                    $connectedProductIds = DB::table('product_variants')
                        ->where(function ($query) use ($product) {
                            $query->where('parent_product_id', $product->id)
                                ->orWhere('product_id', $product->id);
                        })
                        ->get(['parent_product_id', 'product_id'])
                        ->flatMap(function ($variant) {
                            return [
                                $variant->parent_product_id,
                                $variant->product_id,
                            ];
                        })
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                    $connectedProductIds[] = $product->id;

                    $connectedProductIds = array_unique($connectedProductIds);

                    Product::whereIn('id', $connectedProductIds)
                        ->lockForUpdate()
                        ->get();

                    Product::whereIn('id', $connectedProductIds)
                        ->update(['is_primary' => false]);

                    $product->is_primary = true;
                    $product->save();
                } else {
                    $product->is_primary = false;
                    $product->save();
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Product primary status updated successfully.',
                'data' => [
                    'product_id' => $product->id,
                    'is_primary' => (bool) $product->fresh()->is_primary,
                ],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to update primary product.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // public function index(Request $request)
    // {
    //     // ============================================================
    //     // DETECT LOGGED-IN USER / ACCOUNT TYPE
    //     // ============================================================

    //     $user = $request->user();

    //     $isDistributor = $user && $user->account_type === 'distributor';

    //     $priceColumn = $isDistributor
    //         ? 'distributor_price'
    //         : 'retail_price';


    //     // ============================================================
    //     // BASE QUERY
    //     // ============================================================

    //     $query = Product::with([
    //         'category',
    //         'subcategory',
    //         'taxCategory',
    //         'images',
    //         'variants.images',
    //         'variants.product.images',
    //         'brand',
    //     ])->whereHas('brand', function ($q) {
    //         $q->where('status', true);
    //     });


    //     // ============================================================
    //     // CATEGORY + SUBCATEGORY FILTER (OR'd together)
    //     // Returns products matching ANY of the category_ids
    //     // OR ANY of the subcategory_ids
    //     // ============================================================

    //     $categoryIds = [];
    //     $subcategoryIds = [];

    //     if ($request->has('category_ids') && $request->category_ids) {

    //         $categoryIds = is_array($request->category_ids)
    //             ? $request->category_ids
    //             : explode(',', $request->category_ids);

    //         $categoryIds = array_filter($categoryIds);
    //     }

    //     // Backward compatibility: single category_id
    //     if (
    //         $request->has('category_id') &&
    //         $request->category_id &&
    //         !$request->has('category_ids')
    //     ) {
    //         $categoryIds[] = $request->category_id;
    //     }

    //     if ($request->has('subcategory_ids') && $request->subcategory_ids) {

    //         $subcategoryIds = is_array($request->subcategory_ids)
    //             ? $request->subcategory_ids
    //             : explode(',', $request->subcategory_ids);

    //         $subcategoryIds = array_filter($subcategoryIds);
    //     }

    //     // Apply OR'd filter only if at least one is present
    //     if (!empty($categoryIds) || !empty($subcategoryIds)) {

    //         $query->where(function ($q) use ($categoryIds, $subcategoryIds) {

    //             if (!empty($categoryIds)) {
    //                 $q->whereIn('category_id', $categoryIds);
    //             }

    //             if (!empty($subcategoryIds)) {
    //                 if (!empty($categoryIds)) {
    //                     $q->orWhereIn('subcategory_id', $subcategoryIds);
    //                 } else {
    //                     $q->whereIn('subcategory_id', $subcategoryIds);
    //                 }
    //             }
    //         });
    //     }


    //     // ============================================================
    //     // BRAND FILTER
    //     // ============================================================

    //     if ($request->has('brand_ids') && $request->brand_ids) {

    //         $brandIds = is_array($request->brand_ids)
    //             ? $request->brand_ids
    //             : explode(',', $request->brand_ids);

    //         $brandIds = array_filter($brandIds);

    //         if (!empty($brandIds)) {
    //             $query->whereIn('brand_id', $brandIds);
    //         }
    //     }


    //     // ============================================================
    //     // PRICE FILTER
    //     // ============================================================

    //     if (
    //         $request->has('min_price') &&
    //         $request->min_price !== null &&
    //         $request->min_price !== '' &&
    //         is_numeric($request->min_price)
    //     ) {
    //         $query->where($priceColumn, '>=', $request->min_price);
    //     }

    //     if (
    //         $request->has('max_price') &&
    //         $request->max_price !== null &&
    //         $request->max_price !== '' &&
    //         is_numeric($request->max_price)
    //     ) {
    //         $query->where($priceColumn, '<=', $request->max_price);
    //     }


    //     // ============================================================
    //     // PUBLISHED STATUS FILTER
    //     // ============================================================

    //     if ($request->has('is_published')) {
    //         $query->where('is_published', $request->boolean('is_published'));
    //     }


    //     // ============================================================
    //     // STOCK STATUS FILTER
    //     // ============================================================

    //     if ($request->has('stock_status') && $request->stock_status) {

    //         $stockStatus = $request->stock_status;

    //         if (is_array($stockStatus)) {

    //             $query->where(function ($q) use ($stockStatus) {

    //                 if (in_array('in_stock', $stockStatus)) {
    //                     $q->orWhereColumn('stock_quantity', '>', 'low_stock_threshold');
    //                 }

    //                 if (in_array('low_stock', $stockStatus)) {
    //                     $q->orWhere(function ($subQuery) {
    //                         $subQuery
    //                             ->where('stock_quantity', '>', 0)
    //                             ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
    //                     });
    //                 }

    //                 if (in_array('out_of_stock', $stockStatus)) {
    //                     $q->orWhere('stock_quantity', '=', 0);
    //                 }
    //             });
    //         } else {

    //             switch ($stockStatus) {

    //                 case 'in_stock':
    //                     $query->whereColumn('stock_quantity', '>', 'low_stock_threshold');
    //                     break;

    //                 case 'low_stock':
    //                     $query->where('stock_quantity', '>', 0)
    //                         ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
    //                     break;

    //                 case 'out_of_stock':
    //                     $query->where('stock_quantity', '=', 0);
    //                     break;
    //             }
    //         }
    //     }


    //     // ============================================================
    //     // LEGACY STOCK FILTERS
    //     // ============================================================

    //     if ($request->has('in_stock') && $request->boolean('in_stock')) {
    //         $query->whereColumn('stock_quantity', '>', 'low_stock_threshold');
    //     }

    //     if ($request->has('low_stock') && $request->boolean('low_stock')) {
    //         $query->where('stock_quantity', '>', 0)
    //             ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
    //     }


    //     // ============================================================
    //     // NEW ARRIVALS
    //     // ============================================================

    //     if ($request->has('new-arrivals')) {
    //         $query->where('created_at', '>=', now()->subDays(30));
    //     }

    //     if (
    //         $request->has('new_arrival_days') &&
    //         is_numeric($request->new_arrival_days)
    //     ) {
    //         $days = (int) $request->new_arrival_days;

    //         if ($days > 0) {
    //             $query->where('created_at', '>=', now()->subDays($days));
    //         }
    //     }


    //     // ============================================================
    //     // SEARCH — EXACT NAME FIRST, ELSE SIMILAR
    //     // Includes: product name, code, slug, variant SKU,
    //     //           category title, subcategory name, brand title
    //     // ============================================================

    //     $searchActive = $request->has('search') && trim((string) $request->search) !== '';
    //     $search = $searchActive ? trim((string) $request->search) : null;

    //     $exactMatchApplied = false;

    //     if ($searchActive) {

    //         $normalizedSearch = mb_strtolower(preg_replace('/\s+/', ' ', trim($search)));

    //         // --------------------------------------------------------
    //         // STEP 1 — EXACT NAME MATCH
    //         // --------------------------------------------------------
    //         $exactQuery = clone $query;
    //         $exactQuery->whereRaw(
    //             "LOWER(TRIM(REGEXP_REPLACE(name, '\\s+', ' '))) = ?",
    //             [$normalizedSearch]
    //         );

    //         if ($exactQuery->exists()) {

    //             $query->whereRaw(
    //                 "LOWER(TRIM(REGEXP_REPLACE(name, '\\s+', ' '))) = ?",
    //                 [$normalizedSearch]
    //             );

    //             $exactMatchApplied = true;
    //         } else {

    //             // ----------------------------------------------------
    //             // STEP 2 — SIMILAR MATCH
    //             // Product name / code / slug / variant SKU
    //             // + Category title + Subcategory name + Brand title
    //             // ----------------------------------------------------
    //             $query->where(function ($q) use ($search) {

    //                 $q->where('name', 'LIKE', "{$search}%")
    //                     ->orWhere('name', 'LIKE', "%{$search}%")
    //                     ->orWhere('product_code', 'LIKE', "%{$search}%")
    //                     ->orWhere('slug', 'LIKE', "%{$search}%")
    //                     ->orWhereHas('variants', function ($vq) use ($search) {
    //                         $vq->where('sku', 'LIKE', "%{$search}%");
    //                     })
    //                     // Category title se match
    //                     ->orWhereHas('category', function ($cq) use ($search) {
    //                         $cq->where('title', 'LIKE', "%{$search}%");
    //                     })
    //                     // Subcategory name se match
    //                     ->orWhereHas('subcategory', function ($sq) use ($search) {
    //                         $sq->where('name', 'LIKE', "%{$search}%");
    //                     })
    //                     // Brand title se match
    //                     ->orWhereHas('brand', function ($bq) use ($search) {
    //                         $bq->where('title', 'LIKE', "%{$search}%");
    //                     });
    //             });

    //             $query->orderByRaw("
    //             CASE
    //                 WHEN name LIKE ? THEN 0
    //                 WHEN name LIKE ? THEN 1
    //                 ELSE 2
    //             END ASC
    //         ", [
    //                 $search . '%',
    //                 '%' . $search . '%',
    //             ]);

    //             $query->orderBy('id', 'desc');
    //         }
    //     }


    //     // ============================================================
    //     // SORT: SINGLE FIRST, COMBO LAST
    //     // ============================================================

    //     $query->orderByRaw("
    //     CASE
    //         WHEN product_type = 'single' THEN 1
    //         WHEN product_type = 'combo' THEN 2
    //         ELSE 3
    //     END ASC
    //  ");

    //     $sortParam = $request->get('sort');

    //     if ($sortParam === 'price-low') {

    //         $query->orderBy($priceColumn, 'asc')
    //             ->orderBy('id', 'asc');
    //     } elseif ($sortParam === 'price-high') {

    //         $query->orderBy($priceColumn, 'desc')
    //             ->orderBy('id', 'desc');
    //     } else {

    //         $sortField = $request->get('sort_by', 'created_at');
    //         $sortDirection = strtolower($request->get('sort_direction', 'desc'));

    //         $allowedSortFields = [
    //             'id',
    //             'name',
    //             'product_code',
    //             'retail_price',
    //             'distributor_price',
    //             'stock_quantity',
    //             'created_at',
    //             'updated_at',
    //         ];

    //         if (!in_array($sortField, $allowedSortFields)) {
    //             $sortField = 'created_at';
    //         }

    //         if (!in_array($sortDirection, ['asc', 'desc'])) {
    //             $sortDirection = 'desc';
    //         }

    //         if (
    //             $searchActive &&
    //             !$exactMatchApplied &&
    //             !$request->has('sort_by') &&
    //             !$request->has('sort_direction')
    //         ) {
    //             // Keep existing relevance ordering
    //         } else {

    //             $query->orderBy($sortField, $sortDirection);

    //             if ($sortField !== 'id') {
    //                 $query->orderBy('id', $sortDirection === 'asc' ? 'asc' : 'desc');
    //             }
    //         }
    //     }


    //     // ============================================================
    //     // PAGINATION
    //     // ============================================================

    //     $shouldPaginate = $request->has('page') || $request->has('per_page');

    //     if ($shouldPaginate) {

    //         $perPage = (int) $request->get('per_page', 12);

    //         if ($perPage < 1) {
    //             $perPage = 25;
    //         }

    //         if ($perPage > 100) {
    //             $perPage = 100;
    //         }

    //         $products = $query->paginate($perPage);
    //     } else {

    //         $products = $query->get();
    //     }


    //     // ============================================================
    //     // PRICE RANGE
    //     // ============================================================

    //     $priceRange = $this->getPriceRange($priceColumn);


    //     // ============================================================
    //     // WISHLIST
    //     // ============================================================

    //     $wishlistIds = $this->getUserWishlistIds();


    //     // ============================================================
    //     // STOCK MOVEMENT BREAKDOWN
    //     // ============================================================

    //     $productIds = $products->pluck('id')->toArray();

    //     $stockMovement = $this->buildStockMovementBreakdown($productIds);


    //     // ============================================================
    //     // PAGINATION META
    //     // ============================================================

    //     if ($shouldPaginate) {

    //         $pagination = [
    //             'total'        => $products->total(),
    //             'per_page'     => $products->perPage(),
    //             'current_page' => $products->currentPage(),
    //             'last_page'    => $products->lastPage(),
    //             'from'         => $products->firstItem(),
    //             'to'           => $products->lastItem(),
    //         ];
    //     } else {

    //         $pagination = [
    //             'total'        => $products->count(),
    //             'per_page'     => null,
    //             'current_page' => null,
    //             'last_page'    => null,
    //             'from'         => $products->count() > 0 ? 1 : null,
    //             'to'           => $products->count() > 0 ? $products->count() : null,
    //         ];
    //     }


    //     // ============================================================
    //     // RESPONSE
    //     // ============================================================

    //     $comboChildren = $this->buildComboChildrenMap($products);

    //     return response()->json([

    //         'data' => $this->formatProductCollection(
    //             $products,
    //             $wishlistIds,
    //             $isDistributor,
    //             $stockMovement,
    //             $comboChildren
    //         ),

    //         'pagination' => $pagination,

    //         'filters' => [
    //             'price_range' => $priceRange,
    //         ],

    //         'meta' => [
    //             'account_type'     => $isDistributor ? 'distributor' : 'retail',
    //             'price_column'     => $priceColumn,
    //             'sort'             => $sortParam,
    //             'search'           => $search,
    //             'exact_match'      => $exactMatchApplied,
    //             'paginated'        => $shouldPaginate,
    //         ],
    //     ]);
    // }

    // protected function formatProductCollection($products, $wishlistIds = [], $isDistributor = false, $stockMovement = [], $comboChildren = [])
    // {
    //     return $products->map(function ($product) use ($wishlistIds, $isDistributor, $stockMovement, $comboChildren) {

    //         $isWishlisted = in_array($product->id, $wishlistIds);
    //         $isActiveDeal = $product->isActiveDealOfTheDay();

    //         $averageRating = ProductReview::where('product_id', $product->id)
    //             ->where('status', 'approved')
    //             ->avg('rating');

    //         $totalReviews = ProductReview::where('product_id', $product->id)
    //             ->where('status', 'approved')
    //             ->count();

    //         $primaryImage = $product->images->where('is_primary', true)->first()
    //             ?? $product->images->first();

    //         // Effective price based on user type
    //         $effectivePrice = $isDistributor
    //             ? $product->distributor_price
    //             : $product->retail_price;

    //         $effectiveMrp = $isDistributor
    //             ? $product->distributor_mrp
    //             : $product->retail_mrp;

    //         // Stock movement breakdown
    //         $initialStock = (int) ($product->initial_stock ?? 0);
    //         $restock = (int) ($product->total_added_quantity ?? 0);
    //         $totalStock = $initialStock + $restock;

    //         $reserved = (int) ($stockMovement[$product->id]['reserved_stock'] ?? 0);
    //         $sold = (int) ($stockMovement[$product->id]['stock_sold'] ?? 0);
    //         $returned = (int) ($stockMovement[$product->id]['customer_returns'] ?? 0);
    //         $cancelled = (int) ($stockMovement[$product->id]['cancelled_orders'] ?? 0);
    //         $availableStock = (int) $product->stock_quantity;

    //         $calculatedAvailable = $totalStock - $reserved - $sold + $returned + $cancelled;

    //         return [
    //             'id' => $product->id,
    //             'is_primary' => $product->is_primary ?? null,
    //             'is_mandatory' => $product->is_mandatory ?? null,
    //             'ignite_product_id' => $product->ignite_product_id ?? null,
    //             'is_best_seller' => $product->is_best_seller ?? null,
    //             'distributor_combo_discount' => $product->distributor_combo_discount ?? '0',
    //             'retail_combo_discount' => $product->retail_combo_discount ?? '0',
    //             'green_coin' => $product->green_coin ?? 0,
    //             'blue_coin' => $product->blue_coin ?? 0,
    //             'product_code' => $product->product_code,
    //             'hsn_code' => $product->hsn_code,
    //             'allowed_purchsed' => $product->allowed_purchsed,
    //             'service_charge' => $product->service_charge,
    //             'shipping_charge' => $product->shipping_charge,
    //             'name' => $product->name,
    //             'brand_id' => $product->brand_id ?? null,
    //             'commission_value' => $product->commission_value ?? null,
    //             'manufacturer' => $product->manufacturer ?? null,
    //             'marketed_by' => $product->marketed_by ?? null,

    //             'brand_name' => $product->brand?->title,
    //             'brand_logo' => $product->brand?->logo
    //                 ? asset('storage/' . $product->brand->logo)
    //                 : null,
    //             'brand_banner' => $product->brand?->banner
    //                 ? asset('storage/' . $product->brand->banner)
    //                 : null,

    //             'slug' => $product->slug,
    //             'description' => $product->description,
    //             'specification' => $product->specification,
    //             'category_id' => $product->category_id,
    //             'created_at' => $product->created_at,

    //             'category' => $product->category ? [
    //                 'id' => $product->category->id,
    //                 'name' => $product->category->title,
    //                 'slug' => $product->category->slug,
    //             ] : null,

    //             'tax_category_id' => $product->tax_category_id,

    //             'tax_category' => $product->taxCategory ? [
    //                 'id' => $product->taxCategory->id,
    //                 'name' => $product->taxCategory->name,
    //                 'rate' => $product->taxCategory->rate,
    //             ] : null,

    //             'subcategory_id' => $product->subcategory_id,

    //             'subcategory' => $product->subcategory ? [
    //                 'id' => $product->subcategory->id,
    //                 'category_id' => $product->subcategory->category_id,
    //                 'name' => $product->subcategory->name,
    //                 'slug' => $product->subcategory->slug,
    //             ] : null,

    //             // Retail pricing
    //             'retail_mrp' => $product->retail_mrp  + $product->shipping_charge,
    //             'retail_price' => $product->retail_price + $product->shipping_charge,
    //             'retail_discount_percentage' => $product->retail_mrp > 0
    //                 ? round(
    //                     (($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100,
    //                     2
    //                 )
    //                 : 0,

    //             // Distributor pricing
    //             'distributor_mrp' => $product->distributor_mrp  + $product->shipping_charge,
    //             'distributor_price' => $product->distributor_price + $product->shipping_charge,

    //             // Effective pricing
    //             'effective_price' => $effectivePrice,
    //             'effective_mrp' => $effectiveMrp,
    //             'price_for' => $isDistributor ? 'distributor' : 'retail',

    //             // Deal of the day
    //             'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,

    //             'is_active_deal' => (
    //                 $product->is_deal_of_the_day &&
    //                 $product->deal_of_the_day_starts_at &&
    //                 $product->deal_of_the_day_ends_at &&
    //                 now()->between(
    //                     $product->deal_of_the_day_starts_at,
    //                     $product->deal_of_the_day_ends_at
    //                 )
    //             ),

    //             'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
    //             'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),
    //             'sale_type' => $product->sale_type,

    //             // Stock
    //             'stock_quantity' => (int) $product->stock_quantity,
    //             'initial_stock' => (int) $product->initial_stock,
    //             'restock' => (int) $product->total_added_quantity,
    //             'low_stock_threshold' => (int) $product->low_stock_threshold,
    //             'stock_status' => $this->getProductStatus($product),
    //             'is_published' => (bool) $product->is_published,
    //             'is_trending' => (bool) $product->is_trending,
    //             'trending_sort_order' => (int) $product->trending_sort_order,
    //             'is_wishlisted' => $isWishlisted,

    //             // Stock movement breakdown
    //             'stock_movement' => [
    //                 'initial_stock' => $initialStock,
    //                 'restock' => $restock,
    //                 'reserved_stock' => $reserved,
    //                 'stock_sold' => $sold,
    //                 'customer_returns' => $returned,
    //                 'cancelled_orders' => $cancelled,
    //                 'available_stock' => $availableStock,
    //             ],

    //             // Reviews
    //             'reviews_summary' => [
    //                 'average_rating' => round((float) ($averageRating ?? 0), 1),
    //                 'total_reviews' => $totalReviews,
    //             ],

    //             // Product images
    //             'images' => $product->images->map(function ($image) {
    //                 return [
    //                     'id' => $image->id,
    //                     'image_url' => asset('storage/' . $image->image),
    //                     'sort_order' => $image->sort_order,
    //                 ];
    //             })->values()->toArray(),

    //             // Variants: return the linked product's actual details
    //             'variants' => $product->variants->map(function ($variant) {

    //                 $variantProduct = $variant->product;

    //                 // Skip associations where the linked product no longer exists
    //                 if (!$variantProduct) {
    //                     return null;
    //                 }

    //                 // Get the linked product's primary image
    //                 $variantProductImage = $variantProduct->images
    //                     ->where('is_primary', true)
    //                     ->first()
    //                     ?? $variantProduct->images->first();

    //                 // Keep variant association details and return actual product details
    //                 return [
    //                     // Actual linked product details
    //                     'id' => $variantProduct->id,
    //                     'name' => $variantProduct->name,
    //                     'slug' => $variantProduct->slug,
    //                     'product_code' => $variantProduct->product_code,

    //                     'image' => $variantProductImage
    //                         ? asset('storage/' . $variantProductImage->image)
    //                         : null,

    //                     // Product variant association details
    //                     'product_variant_id' => $variant->id,
    //                     'parent_product_id' => $variant->parent_product_id,
    //                     'product_id' => $variant->product_id,
    //                     'hax_color' => $variant->hax_color,
    //                 ];
    //             })->filter()->values()->toArray(),
    //             'product_type' => $product->product_type ?? 'single',
    //             'combo_products' => ($product->product_type ?? 'single') === 'combo'
    //                 ? ($comboChildren[$product->id] ?? [])
    //                 : [],
    //         ];
    //     })->values()->toArray();
    // }

    protected function shouldShowDistributorPrice(?int $userId): bool
    {
        if (!$userId) {
            return false;
        }

        return DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->join('products', 'products.id', '=', 'order_lines.product_id')
            ->where('orders.user_id', $userId)
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', ['pending', 'payment_failed', 'cancelled', 'refunded'])
            ->whereNotNull('products.commission_value')
            ->where('products.commission_value', '!=', '')
            ->where('products.commission_value', '!=', 0)
            ->where('products.commission_value', '!=', '0')
            ->where('products.commission_value', '!=', '0.00')
            ->exists();
    }

    public function index(Request $request)
    {
        // ============================================================
        // DETECT LOGGED-IN USER / ACCOUNT TYPE
        // ============================================================

        $user = $request->user();

        $isDistributor = $user && $user->account_type === 'distributor';

        $priceColumn = $isDistributor
            ? 'distributor_price'
            : 'retail_price';

        // NEW: Decide whether distributor price should be shown
        $showDistributorPrice = $this->shouldShowDistributorPrice($user?->id ?? null);


        // ============================================================
        // BASE QUERY
        // ============================================================

        $query = Product::with([
            'category',
            'subcategory',
            'taxCategory',
            'images',
            'variants.images',
            'variants.product.images',
            'brand',
        ])->whereHas('brand', function ($q) {
            $q->where('status', true);
        });


        // ============================================================
        // CATEGORY + SUBCATEGORY FILTER (OR'd together)
        // ============================================================

        $categoryIds = [];
        $subcategoryIds = [];

        if ($request->has('category_ids') && $request->category_ids) {
            $categoryIds = is_array($request->category_ids)
                ? $request->category_ids
                : explode(',', $request->category_ids);
            $categoryIds = array_filter($categoryIds);
        }

        if (
            $request->has('category_id') &&
            $request->category_id &&
            !$request->has('category_ids')
        ) {
            $categoryIds[] = $request->category_id;
        }

        if ($request->has('subcategory_ids') && $request->subcategory_ids) {
            $subcategoryIds = is_array($request->subcategory_ids)
                ? $request->subcategory_ids
                : explode(',', $request->subcategory_ids);
            $subcategoryIds = array_filter($subcategoryIds);
        }

        if (!empty($categoryIds) || !empty($subcategoryIds)) {
            $query->where(function ($q) use ($categoryIds, $subcategoryIds) {
                if (!empty($categoryIds)) {
                    $q->whereIn('category_id', $categoryIds);
                }
                if (!empty($subcategoryIds)) {
                    if (!empty($categoryIds)) {
                        $q->orWhereIn('subcategory_id', $subcategoryIds);
                    } else {
                        $q->whereIn('subcategory_id', $subcategoryIds);
                    }
                }
            });
        }


        // ============================================================
        // BRAND FILTER
        // ============================================================

        if ($request->has('brand_ids') && $request->brand_ids) {
            $brandIds = is_array($request->brand_ids)
                ? $request->brand_ids
                : explode(',', $request->brand_ids);
            $brandIds = array_filter($brandIds);

            if (!empty($brandIds)) {
                $query->whereIn('brand_id', $brandIds);
            }
        }


        // ============================================================
        // PRICE FILTER
        // ============================================================

        if (
            $request->has('min_price') &&
            $request->min_price !== null &&
            $request->min_price !== '' &&
            is_numeric($request->min_price)
        ) {
            $query->where($priceColumn, '>=', $request->min_price);
        }

        if (
            $request->has('max_price') &&
            $request->max_price !== null &&
            $request->max_price !== '' &&
            is_numeric($request->max_price)
        ) {
            $query->where($priceColumn, '<=', $request->max_price);
        }


        // ============================================================
        // PUBLISHED STATUS FILTER
        // ============================================================

        if ($request->has('is_published')) {
            $query->where('is_published', $request->boolean('is_published'));
        }


        // ============================================================
        // STOCK STATUS FILTER
        // ============================================================

        if ($request->has('stock_status') && $request->stock_status) {
            $stockStatus = $request->stock_status;

            if (is_array($stockStatus)) {
                $query->where(function ($q) use ($stockStatus) {
                    if (in_array('in_stock', $stockStatus)) {
                        $q->orWhereColumn('stock_quantity', '>', 'low_stock_threshold');
                    }
                    if (in_array('low_stock', $stockStatus)) {
                        $q->orWhere(function ($subQuery) {
                            $subQuery
                                ->where('stock_quantity', '>', 0)
                                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
                        });
                    }
                    if (in_array('out_of_stock', $stockStatus)) {
                        $q->orWhere('stock_quantity', '=', 0);
                    }
                });
            } else {
                switch ($stockStatus) {
                    case 'in_stock':
                        $query->whereColumn('stock_quantity', '>', 'low_stock_threshold');
                        break;
                    case 'low_stock':
                        $query->where('stock_quantity', '>', 0)
                            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
                        break;
                    case 'out_of_stock':
                        $query->where('stock_quantity', '=', 0);
                        break;
                }
            }
        }


        // ============================================================
        // LEGACY STOCK FILTERS
        // ============================================================

        if ($request->has('in_stock') && $request->boolean('in_stock')) {
            $query->whereColumn('stock_quantity', '>', 'low_stock_threshold');
        }

        if ($request->has('low_stock') && $request->boolean('low_stock')) {
            $query->where('stock_quantity', '>', 0)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
        }


        // ============================================================
        // NEW ARRIVALS
        // ============================================================

        if ($request->has('new-arrivals')) {
            $query->where('created_at', '>=', now()->subDays(30));
        }

        if (
            $request->has('new_arrival_days') &&
            is_numeric($request->new_arrival_days)
        ) {
            $days = (int) $request->new_arrival_days;
            if ($days > 0) {
                $query->where('created_at', '>=', now()->subDays($days));
            }
        }


        // ============================================================
        // SEARCH — EXACT NAME FIRST, ELSE SIMILAR
        // ============================================================

        $searchActive = $request->has('search') && trim((string) $request->search) !== '';
        $search = $searchActive ? trim((string) $request->search) : null;

        $exactMatchApplied = false;

        if ($searchActive) {
            $normalizedSearch = mb_strtolower(preg_replace('/\s+/', ' ', trim($search)));

            // STEP 1 — EXACT NAME MATCH
            $exactQuery = clone $query;
            $exactQuery->whereRaw(
                "LOWER(TRIM(REGEXP_REPLACE(name, '\\s+', ' '))) = ?",
                [$normalizedSearch]
            );

            if ($exactQuery->exists()) {
                $query->whereRaw(
                    "LOWER(TRIM(REGEXP_REPLACE(name, '\\s+', ' '))) = ?",
                    [$normalizedSearch]
                );
                $exactMatchApplied = true;
            } else {
                // STEP 2 — SIMILAR MATCH
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'LIKE', "{$search}%")
                        ->orWhere('name', 'LIKE', "%{$search}%")
                        ->orWhere('product_code', 'LIKE', "%{$search}%")
                        ->orWhere('slug', 'LIKE', "%{$search}%")
                        ->orWhereHas('variants', function ($vq) use ($search) {
                            $vq->where('sku', 'LIKE', "%{$search}%");
                        })
                        ->orWhereHas('category', function ($cq) use ($search) {
                            $cq->where('title', 'LIKE', "%{$search}%");
                        })
                        ->orWhereHas('subcategory', function ($sq) use ($search) {
                            $sq->where('name', 'LIKE', "%{$search}%");
                        })
                        ->orWhereHas('brand', function ($bq) use ($search) {
                            $bq->where('title', 'LIKE', "%{$search}%");
                        });
                });

                $query->orderByRaw("
                CASE
                    WHEN name LIKE ? THEN 0
                    WHEN name LIKE ? THEN 1
                    ELSE 2
                END ASC
            ", [
                    $search . '%',
                    '%' . $search . '%',
                ]);

                $query->orderBy('id', 'desc');
            }
        }


        // ============================================================
        // SORT: SINGLE FIRST, COMBO LAST
        // ============================================================

        $query->orderByRaw("
        CASE
            WHEN product_type = 'single' THEN 1
            WHEN product_type = 'combo' THEN 2
            ELSE 3
        END ASC
    ");

        $sortParam = $request->get('sort');

        if ($sortParam === 'price-low') {
            $query->orderBy($priceColumn, 'asc')
                ->orderBy('id', 'asc');
        } elseif ($sortParam === 'price-high') {
            $query->orderBy($priceColumn, 'desc')
                ->orderBy('id', 'desc');
        } else {
            $sortField = $request->get('sort_by', 'created_at');
            $sortDirection = strtolower($request->get('sort_direction', 'desc'));

            $allowedSortFields = [
                'id',
                'name',
                'product_code',
                'retail_price',
                'distributor_price',
                'stock_quantity',
                'created_at',
                'updated_at',
            ];

            if (!in_array($sortField, $allowedSortFields)) {
                $sortField = 'created_at';
            }
            if (!in_array($sortDirection, ['asc', 'desc'])) {
                $sortDirection = 'desc';
            }

            if (
                $searchActive &&
                !$exactMatchApplied &&
                !$request->has('sort_by') &&
                !$request->has('sort_direction')
            ) {
                // Keep existing relevance ordering
            } else {
                $query->orderBy($sortField, $sortDirection);
                if ($sortField !== 'id') {
                    $query->orderBy('id', $sortDirection === 'asc' ? 'asc' : 'desc');
                }
            }
        }


        // ============================================================
        // PAGINATION
        // ============================================================

        $shouldPaginate = $request->has('page') || $request->has('per_page');

        if ($shouldPaginate) {
            $perPage = (int) $request->get('per_page', 12);
            if ($perPage < 1) {
                $perPage = 25;
            }
            if ($perPage > 100) {
                $perPage = 100;
            }
            $products = $query->paginate($perPage);
        } else {
            $products = $query->get();
        }


        // ============================================================
        // PRICE RANGE
        // ============================================================

        $priceRange = $this->getPriceRange($priceColumn);


        // ============================================================
        // WISHLIST
        // ============================================================

        $wishlistIds = $this->getUserWishlistIds();


        // ============================================================
        // STOCK MOVEMENT BREAKDOWN
        // ============================================================

        $productIds = $products->pluck('id')->toArray();
        $stockMovement = $this->buildStockMovementBreakdown($productIds);


        // ============================================================
        // PAGINATION META
        // ============================================================

        if ($shouldPaginate) {
            $pagination = [
                'total'        => $products->total(),
                'per_page'     => $products->perPage(),
                'current_page' => $products->currentPage(),
                'last_page'    => $products->lastPage(),
                'from'         => $products->firstItem(),
                'to'           => $products->lastItem(),
            ];
        } else {
            $pagination = [
                'total'        => $products->count(),
                'per_page'     => null,
                'current_page' => null,
                'last_page'    => null,
                'from'         => $products->count() > 0 ? 1 : null,
                'to'           => $products->count() > 0 ? $products->count() : null,
            ];
        }


        // ============================================================
        // RESPONSE
        // ============================================================

        $comboChildren = $this->buildComboChildrenMap($products);

        return response()->json([

            'data' => $this->formatProductCollection(
                $products,
                $wishlistIds,
                $isDistributor,
                $stockMovement,
                $comboChildren,
                $showDistributorPrice          // <-- NEW
            ),

            'pagination' => $pagination,

            'filters' => [
                'price_range' => $priceRange,
            ],

            'meta' => [
                'account_type'           => $isDistributor ? 'distributor' : 'retail',
                'price_column'           => $priceColumn,
                'sort'                   => $sortParam,
                'search'                 => $search,
                'exact_match'            => $exactMatchApplied,
                'paginated'              => $shouldPaginate,
                'show_distributor_price' => $showDistributorPrice,   // <-- NEW
            ],
        ]);
    }
    protected function formatProductCollection(
        $products,
        $wishlistIds = [],
        $isDistributor = false,
        $stockMovement = [],
        $comboChildren = [],
        $showDistributorPrice = false          // <-- NEW (default false = first-time safe)
    ) {
        return $products->map(function ($product) use (
            $wishlistIds,
            $isDistributor,
            $stockMovement,
            $comboChildren,
            $showDistributorPrice
        ) {

            $isWishlisted = in_array($product->id, $wishlistIds);
            $isActiveDeal = $product->isActiveDealOfTheDay();

            $averageRating = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->avg('rating');

            $totalReviews = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->count();

            $primaryImage = $product->images->where('is_primary', true)->first()
                ?? $product->images->first();

            // Effective price based on user type
            $effectivePrice = $isDistributor
                ? $product->distributor_price
                : $product->retail_price;

            $effectiveMrp = $isDistributor
                ? $product->distributor_mrp
                : $product->retail_mrp;

            // Stock movement breakdown
            $initialStock = (int) ($product->initial_stock ?? 0);
            $restock = (int) ($product->total_added_quantity ?? 0);
            $totalStock = $initialStock + $restock;

            $reserved = (int) ($stockMovement[$product->id]['reserved_stock'] ?? 0);
            $sold = (int) ($stockMovement[$product->id]['stock_sold'] ?? 0);
            $returned = (int) ($stockMovement[$product->id]['customer_returns'] ?? 0);
            $cancelled = (int) ($stockMovement[$product->id]['cancelled_orders'] ?? 0);
            $availableStock = (int) $product->stock_quantity;

            $calculatedAvailable = $totalStock - $reserved - $sold + $returned + $cancelled;

            return [
                'id' => $product->id,
                'is_primary' => $product->is_primary ?? null,
                'is_mandatory' => $product->is_mandatory ?? null,
                'ignite_product_id' => $product->ignite_product_id ?? null,
                'is_best_seller' => $product->is_best_seller ?? null,
                'distributor_combo_discount' => $product->distributor_combo_discount ?? '0',
                'retail_combo_discount' => $product->retail_combo_discount ?? '0',
                'green_coin' => $product->green_coin ?? 0,
                'blue_coin' => $product->blue_coin ?? 0,
                'product_code' => $product->product_code,
                'hsn_code' => $product->hsn_code,
                'allowed_purchsed' => $product->allowed_purchsed,
                'service_charge' => $product->service_charge,
                'shipping_charge' => $product->shipping_charge,
                'name' => $product->name,
                'brand_id' => $product->brand_id ?? null,
                'commission_value' => $product->commission_value ?? null,
                'manufacturer' => $product->manufacturer ?? null,
                'marketed_by' => $product->marketed_by ?? null,

                'brand_name' => $product->brand?->title,
                'brand_logo' => $product->brand?->logo
                    ? asset('storage/' . $product->brand->logo)
                    : null,
                'brand_banner' => $product->brand?->banner
                    ? asset('storage/' . $product->brand->banner)
                    : null,

                'slug' => $product->slug,
                'description' => $product->description,
                'specification' => $product->specification,
                'category_id' => $product->category_id,
                'created_at' => $product->created_at,

                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->title,
                    'slug' => $product->category->slug,
                ] : null,

                'tax_category_id' => $product->tax_category_id,

                'tax_category' => $product->taxCategory ? [
                    'id' => $product->taxCategory->id,
                    'name' => $product->taxCategory->name,
                    'rate' => $product->taxCategory->rate,
                ] : null,

                'subcategory_id' => $product->subcategory_id,

                'subcategory' => $product->subcategory ? [
                    'id' => $product->subcategory->id,
                    'category_id' => $product->subcategory->category_id,
                    'name' => $product->subcategory->name,
                    'slug' => $product->subcategory->slug,
                ] : null,

                // Retail pricing
                'retail_mrp' => $product->retail_mrp  + $product->shipping_charge,
                'retail_price' => $product->retail_price + $product->shipping_charge,
                'retail_discount_percentage' => $product->retail_mrp > 0
                    ? round(
                        (($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100,
                        2
                    )
                    : 0,

                // Distributor pricing
                'distributor_mrp' => $product->distributor_mrp  + $product->shipping_charge,
                'distributor_price' => $product->distributor_price + $product->shipping_charge,

                // Effective pricing
                'effective_price' => $effectivePrice,
                'effective_mrp' => $effectiveMrp,
                'price_for' => $isDistributor ? 'distributor' : 'retail',

                // NEW: per-product visibility flag
                'show_distributor_price' => $showDistributorPrice,

                // Deal of the day
                'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,

                'is_active_deal' => (
                    $product->is_deal_of_the_day &&
                    $product->deal_of_the_day_starts_at &&
                    $product->deal_of_the_day_ends_at &&
                    now()->between(
                        $product->deal_of_the_day_starts_at,
                        $product->deal_of_the_day_ends_at
                    )
                ),

                'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),
                'sale_type' => $product->sale_type,

                // Stock
                'stock_quantity' => (int) $product->stock_quantity,
                'initial_stock' => (int) $product->initial_stock,
                'restock' => (int) $product->total_added_quantity,
                'low_stock_threshold' => (int) $product->low_stock_threshold,
                'stock_status' => $this->getProductStatus($product),
                'is_published' => (bool) $product->is_published,
                'is_trending' => (bool) $product->is_trending,
                'trending_sort_order' => (int) $product->trending_sort_order,
                'is_wishlisted' => $isWishlisted,

                // Stock movement breakdown
                'stock_movement' => [
                    'initial_stock' => $initialStock,
                    'restock' => $restock,
                    'reserved_stock' => $reserved,
                    'stock_sold' => $sold,
                    'customer_returns' => $returned,
                    'cancelled_orders' => $cancelled,
                    'available_stock' => $availableStock,
                ],

                // Reviews
                'reviews_summary' => [
                    'average_rating' => round((float) ($averageRating ?? 0), 1),
                    'total_reviews' => $totalReviews,
                ],

                // Product images
                'images' => $product->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        'sort_order' => $image->sort_order,
                    ];
                })->values()->toArray(),

                // Variants
                'variants' => $product->variants->map(function ($variant) {

                    $variantProduct = $variant->product;

                    if (!$variantProduct) {
                        return null;
                    }

                    $variantProductImage = $variantProduct->images
                        ->where('is_primary', true)
                        ->first()
                        ?? $variantProduct->images->first();

                    return [
                        'id' => $variantProduct->id,
                        'name' => $variantProduct->name,
                        'slug' => $variantProduct->slug,
                        'product_code' => $variantProduct->product_code,

                        'image' => $variantProductImage
                            ? asset('storage/' . $variantProductImage->image)
                            : null,

                        'product_variant_id' => $variant->id,
                        'parent_product_id' => $variant->parent_product_id,
                        'product_id' => $variant->product_id,
                        'hax_color' => $variant->hax_color,
                    ];
                })->filter()->values()->toArray(),
                'product_type' => $product->product_type ?? 'single',
                'combo_products' => ($product->product_type ?? 'single') === 'combo'
                    ? ($comboChildren[$product->id] ?? [])
                    : [],
            ];
        })->values()->toArray();
    }



    public function show(Product $product)
    {
        $product->load(['category', 'subcategory', 'taxCategory', 'images', 'variants.images']);

        $userId = request()->query('user_id');
        $wishlistIds = $this->getUserWishlistIds($userId);

        return response()->json($this->formatProduct($product, $wishlistIds));
    }

    // public function showBySlug($slug)
    // {
    //     $product = Product::with([
    //         'category',
    //         'subCategory',
    //         'taxCategory',
    //         'images',
    //         'variants.images',
    //         'variants.product.images',
    //     ])
    //         ->where('slug', $slug)
    //         ->firstOrFail();

    //     $userId = request()->query('user_id');
    //     $wishlistIds = $this->getUserWishlistIds($userId);

    //     $selectedVariantId = request()->query('variant_id');
    //     $selectedAttributes = request()->query('attributes');

    //     $selectedVariant = null;
    //     $isVariantSelected = false;

    //     if ($selectedVariantId) {
    //         $selectedVariant = $product->variants
    //             ->firstWhere('id', $selectedVariantId);

    //         if ($selectedVariant) {
    //             $isVariantSelected = true;
    //         }
    //     }

    //     if (!$selectedVariant && $selectedAttributes) {
    //         $attributes = is_string($selectedAttributes)
    //             ? json_decode($selectedAttributes, true)
    //             : $selectedAttributes;

    //         if (is_array($attributes)) {
    //             $selectedVariant = $product->variants->first(
    //                 function ($variant) use ($attributes) {
    //                     $variantAttributes = $variant->attributes ?? [];

    //                     foreach ($attributes as $key => $value) {
    //                         if (
    //                             !isset($variantAttributes[$key]) ||
    //                             $variantAttributes[$key] != $value
    //                         ) {
    //                             return false;
    //                         }
    //                     }

    //                     return true;
    //                 }
    //             );

    //             if ($selectedVariant) {
    //                 $isVariantSelected = true;
    //             }
    //         }
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Reviews
    //     |--------------------------------------------------------------------------
    //     */

    //     $reviews = ProductReview::with([
    //         'user' => function ($query) {
    //             $query->select(
    //                 'id',
    //                 'full_name',
    //                 'email',
    //                 'profile_picture'
    //             );
    //         },
    //         'images',
    //         'orderLine.order' => function ($query) {
    //             $query->select('id', 'order_reference');
    //         },
    //     ])
    //         ->where('product_id', $product->id)
    //         ->where('status', 'approved')
    //         ->orderBy('created_at', 'desc')
    //         ->get();

    //     $approvedReviews = ProductReview::where('product_id', $product->id)
    //         ->where('status', 'approved');

    //     $averageRating = (clone $approvedReviews)->avg('rating');
    //     $totalReviews = (clone $approvedReviews)->count();

    //     $ratingDistribution = [
    //         1 => (clone $approvedReviews)->where('rating', 1)->count(),
    //         2 => (clone $approvedReviews)->where('rating', 2)->count(),
    //         3 => (clone $approvedReviews)->where('rating', 3)->count(),
    //         4 => (clone $approvedReviews)->where('rating', 4)->count(),
    //         5 => (clone $approvedReviews)->where('rating', 5)->count(),
    //     ];

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Product Attributes
    //     |--------------------------------------------------------------------------
    //     */

    //     $productAttributes = $this->getProductAttributes($product->variants);

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Format Linked Product Variants
    //     |--------------------------------------------------------------------------
    //     |
    //     | Data comes from product_variants table and its linked products.
    //     |
    //     */

    //     $formattedVariants = $product->variants
    //         ->map(function ($productVariant) {
    //             $variantProduct = $productVariant->product;

    //             if (!$variantProduct) {
    //                 return null;
    //             }

    //             $primaryImage = $variantProduct->images
    //                 ->firstWhere('is_primary', true)
    //                 ?? $variantProduct->images->first();

    //             return [
    //                 'id' => $variantProduct->id,
    //                 'name' => $variantProduct->name,
    //                 'slug' => $variantProduct->slug,
    //                 'product_code' => $variantProduct->product_code,

    //                 'image' => $primaryImage
    //                     ? asset('storage/' . ltrim($primaryImage->image, '/'))
    //                     : null,

    //                 'product_variant_id' => $productVariant->id,
    //                 'parent_product_id' => $productVariant->parent_product_id,
    //                 'product_id' => $productVariant->product_id,
    //                 'hax_color' => $productVariant->hax_color,
    //             ];
    //         })
    //         ->filter()
    //         ->values()
    //         ->toArray();

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Selected Variant
    //     |--------------------------------------------------------------------------
    //     */

    //     if ($isVariantSelected && $selectedVariant) {
    //         $primaryImage = $selectedVariant->images
    //             ->firstWhere('is_primary', true)
    //             ?? $selectedVariant->images->first();

    //         if (!$primaryImage) {
    //             $primaryImage = $product->images
    //                 ->firstWhere('is_primary', true)
    //                 ?? $product->images->first();
    //         }

    //         $formattedProduct = [
    //             'id' => $product->id,
    //             'product_code' => $product->product_code,
    //             'is_mandatory' => $product->is_mandatory,
    //             'ignite_product_id' => $product->ignite_product_id,
    //             'green_coin' => $product->green_coin ?? 0,
    //             'blue_coin' => $product->blue_coin ?? 0,
    //             'service_charge' => $product->service_charge,
    //             'is_best_seller' => $product->is_best_seller,
    //             'commission_value' => $product->commission_value,
    //             'allowed_purchsed' => $product->allowed_purchsed,
    //             'name' => $product->name,
    //             'slug' => $product->slug,
    //             'description' => $product->description,
    //             'specification' => $product->specification,
    //             'hsn_code' => $product->hsn_code,
    //             'uom' => $product->uom,
    //             'manufacturer' => $product->manufacturer ?? null,
    //             'marketed_by' => $product->marketed_by ?? null,
    //             'brand_id' => $product->brand_id ?? null,
    //             'category_id' => $product->category_id,

    //             'category' => $product->category
    //                 ? [
    //                     'id' => $product->category->id,
    //                     'name' => $product->category->title,
    //                     'slug' => $product->category->slug,
    //                     'description' => $product->category->description,
    //                 ]
    //                 : null,

    //             'tax_category_id' => $product->tax_category_id,

    //             'tax_category' => $product->taxCategory
    //                 ? [
    //                     'id' => $product->taxCategory->id,
    //                     'name' => $product->taxCategory->name,
    //                     'rate' => $product->taxCategory->rate,
    //                 ]
    //                 : null,

    //             'subcategory_id' => $product->subcategory_id,

    //             'subcategory' => $product->subCategory
    //                 ? [
    //                     'id' => $product->subCategory->id,
    //                     'category_id' => $product->subCategory->category_id,
    //                     'name' => $product->subCategory->name,
    //                     'slug' => $product->subCategory->slug,
    //                 ]
    //                 : null,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Retail Pricing
    //         |--------------------------------------------------------------------------
    //         */

    //             'retail_mrp' => $selectedVariant->retail_mrp,
    //             // 'retail_price' => $selectedVariant->retail_price,
    //             'retail_price' => $selectedVariant->retail_price + $product->shipping_charge,
    //             'retail_discount_type' => $selectedVariant->retail_discount_type,
    //             'retail_discount_value' => $selectedVariant->retail_discount_value,

    //             'retail_discount_amount' =>
    //             $selectedVariant->retail_mrp - $selectedVariant->retail_price,

    //             'retail_discount_percentage' => $selectedVariant->retail_mrp > 0
    //                 ? round(
    //                     (
    //                         ($selectedVariant->retail_mrp - $selectedVariant->retail_price)
    //                         / $selectedVariant->retail_mrp
    //                     ) * 100,
    //                     2
    //                 )
    //                 : 0,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Distributor Pricing
    //         |--------------------------------------------------------------------------
    //         */

    //             'distributor_mrp' => $selectedVariant->distributor_mrp,
    //             // 'distributor_price' => $selectedVariant->distributor_price,
    //             'distributor_price' => $selectedVariant->distributor_price !== null
    //                 ? $product->distributor_price + $product->shipping_charge
    //                 : null,
    //             'distributor_discount_type' => $selectedVariant->distributor_discount_type,
    //             'distributor_discount_value' => $selectedVariant->distributor_discount_value,

    //             'distributor_discount_amount' =>
    //             $selectedVariant->distributor_mrp !== null
    //                 && $selectedVariant->distributor_price !== null
    //                 ? $selectedVariant->distributor_mrp - $selectedVariant->distributor_price
    //                 : null,

    //             'distributor_discount_percentage' =>
    //             $selectedVariant->distributor_mrp !== null
    //                 && $selectedVariant->distributor_price !== null
    //                 && $selectedVariant->distributor_mrp > 0
    //                 ? round(
    //                     (
    //                         (
    //                             $selectedVariant->distributor_mrp
    //                             - $selectedVariant->distributor_price
    //                         ) / $selectedVariant->distributor_mrp
    //                     ) * 100,
    //                     2
    //                 )
    //                 : null,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Stock
    //         |--------------------------------------------------------------------------
    //         */

    //             'stock_quantity' => (int) $selectedVariant->stock_quantity,
    //             'low_stock_threshold' => (int) $selectedVariant->low_stock_threshold,
    //             'status' => $this->getVariantStatus($selectedVariant),

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Product Flags
    //         |--------------------------------------------------------------------------
    //         */

    //             'is_published' => (bool) $product->is_published,
    //             'is_trending' => (bool) $product->is_trending,
    //             'trending_sort_order' => (int) $product->trending_sort_order,
    //             'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
    //             'is_active_deal' => $product->isActiveDealOfTheDay(),

    //             'deal_of_the_day_starts_at' =>
    //             $product->deal_of_the_day_starts_at?->toISOString(),

    //             'deal_of_the_day_ends_at' =>
    //             $product->deal_of_the_day_ends_at?->toISOString(),

    //             'sale_type' => $product->sale_type,

    //             'is_wishlisted' => in_array($product->id, $wishlistIds),

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Images
    //         |--------------------------------------------------------------------------
    //         */

    //             'images' => (
    //                 $selectedVariant->images->isNotEmpty()
    //                 ? $selectedVariant->images
    //                 : $product->images
    //             )
    //                 ->map(function ($image) {
    //                     return [
    //                         'id' => $image->id,
    //                         'image' => $image->image,
    //                         'image_url' => asset('storage/' . ltrim($image->image, '/')),
    //                         'sort_order' => $image->sort_order,
    //                         'is_primary' => (bool) $image->is_primary,
    //                     ];
    //                 })
    //                 ->values()
    //                 ->toArray(),

    //             'primary_image' => $primaryImage?->image,

    //             'primary_image_url' => $primaryImage
    //                 ? asset('storage/' . ltrim($primaryImage->image, '/'))
    //                 : null,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Existing Attribute-Based Selected Variant
    //         |--------------------------------------------------------------------------
    //         */

    //             'selected_variant' => $this->formatSingleVariant($selectedVariant),
    //             'selected_variant_id' => $selectedVariant->id,
    //             'selected_variant_sku' => $selectedVariant->sku,
    //             'selected_attributes' => $selectedVariant->attributes,

    //             'available_attributes' => $productAttributes,

    //             /*
    //         |--------------------------------------------------------------------------
    //         | Linked Product Variants
    //         |--------------------------------------------------------------------------
    //         */

    //             'variants' => $formattedVariants,
    //             'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
    //             'combo_products' => $this->isComboProduct($product)
    //                 ? $this->formatComboChildren($product)
    //                 : [],

    //             'created_at' => $product->created_at?->toISOString(),
    //             'updated_at' => $product->updated_at?->toISOString(),
    //         ];
    //     } else {
    //         /*
    //     |--------------------------------------------------------------------------
    //     | No Attribute-Based Variant Selected
    //     |--------------------------------------------------------------------------
    //     */

    //         $formattedProduct = $this->formatProduct(
    //             $product,
    //             $wishlistIds
    //         );

    //         $formattedProduct['available_attributes'] = $productAttributes;

    //         // Return product_variants table data instead of variants.images data.
    //         $formattedProduct['variants'] = $formattedVariants;
    //     }

    //     /*
    //     |--------------------------------------------------------------------------
    //     | Reviews + Summary
    //     |--------------------------------------------------------------------------
    //     */

    //     $formattedProduct['reviews'] = [
    //         'summary' => [
    //             'average_rating' => $averageRating !== null
    //                 ? round($averageRating, 1)
    //                 : 0,

    //             'total_reviews' => $totalReviews,
    //             'rating_distribution' => $ratingDistribution,
    //         ],

    //         'data' => $reviews->map(function ($review) {
    //             return [
    //                 'id' => $review->id,
    //                 'rating' => $review->rating,
    //                 'review_text' => $review->review_text,

    //                 'user' => [
    //                     'id' => $review->user?->id,
    //                     'full_name' => $review->user?->full_name,

    //                     'profile_picture' => $review->user?->profile_picture
    //                         ? asset('storage/' . ltrim($review->user->profile_picture, '/'))
    //                         : null,
    //                 ],

    //                 'order_line_id' => $review->order_line_id,

    //                 'order_id' => $review->orderLine?->order?->id
    //                     ?? $review->order_id,

    //                 'order_reference' =>
    //                 $review->orderLine?->order?->order_reference,

    //                 'created_at' => $review->created_at
    //                     ? $review->created_at->format('M d, Y')
    //                     : null,

    //                 'updated_at' => $review->updated_at
    //                     ? $review->updated_at->format('M d, Y')
    //                     : null,

    //                 'is_verified_purchase' => $this->isVerifiedPurchase(
    //                     $review->order_id
    //                 ),

    //                 'images' => $review->images
    //                     ->map(function ($image) {
    //                         return [
    //                             'id' => $image->id,
    //                             'image_url' => $image->image_url,
    //                             'sort_order' => $image->sort_order,
    //                         ];
    //                     })
    //                     ->values()
    //                     ->toArray(),
    //             ];
    //         })
    //             ->values()
    //             ->toArray(),
    //     ];

    //     return response()->json($formattedProduct);
    // }

    public function showBySlug($slug)
    {
        $product = Product::with([
            'category',
            'subCategory',
            'taxCategory',
            'images',
            'variants.images',
            'variants.product.images',
        ])
            ->where('slug', $slug)
            ->firstOrFail();

        $userId = request()->query('user_id');
        $wishlistIds = $this->getUserWishlistIds($userId);

        $selectedVariantId = request()->query('variant_id');
        $selectedAttributes = request()->query('attributes');

        $selectedVariant = null;
        $isVariantSelected = false;

        if ($selectedVariantId) {
            $selectedVariant = $product->variants->firstWhere('id', $selectedVariantId);
            if ($selectedVariant) {
                $isVariantSelected = true;
            }
        }

        if (!$selectedVariant && $selectedAttributes) {
            $attributes = is_string($selectedAttributes)
                ? json_decode($selectedAttributes, true)
                : $selectedAttributes;

            if (is_array($attributes)) {
                $selectedVariant = $product->variants->first(
                    function ($variant) use ($attributes) {
                        $variantAttributes = $variant->attributes ?? [];
                        foreach ($attributes as $key => $value) {
                            if (
                                !isset($variantAttributes[$key]) ||
                                $variantAttributes[$key] != $value
                            ) {
                                return false;
                            }
                        }
                        return true;
                    }
                );

                if ($selectedVariant) {
                    $isVariantSelected = true;
                }
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Reviews
    |--------------------------------------------------------------------------
    */

        $reviews = ProductReview::with([
            'user' => function ($query) {
                $query->select('id', 'full_name', 'email', 'profile_picture');
            },
            'images',
            'orderLine.order' => function ($query) {
                $query->select('id', 'order_reference');
            },
        ])
            ->where('product_id', $product->id)
            ->where('status', 'approved')
            ->orderBy('created_at', 'desc')
            ->get();

        $approvedReviews = ProductReview::where('product_id', $product->id)
            ->where('status', 'approved');

        $averageRating = (clone $approvedReviews)->avg('rating');
        $totalReviews = (clone $approvedReviews)->count();

        $ratingDistribution = [
            1 => (clone $approvedReviews)->where('rating', 1)->count(),
            2 => (clone $approvedReviews)->where('rating', 2)->count(),
            3 => (clone $approvedReviews)->where('rating', 3)->count(),
            4 => (clone $approvedReviews)->where('rating', 4)->count(),
            5 => (clone $approvedReviews)->where('rating', 5)->count(),
        ];

        $productAttributes = $this->getProductAttributes($product->variants);

        /*
    |--------------------------------------------------------------------------
    | Linked Product Variants
    |--------------------------------------------------------------------------
    */

        $formattedVariants = $product->variants
            ->map(function ($productVariant) {
                $variantProduct = $productVariant->product;
                if (!$variantProduct) {
                    return null;
                }
                $primaryImage = $variantProduct->images
                    ->firstWhere('is_primary', true)
                    ?? $variantProduct->images->first();

                return [
                    'id' => $variantProduct->id,
                    'name' => $variantProduct->name,
                    'slug' => $variantProduct->slug,
                    'product_code' => $variantProduct->product_code,
                    'image' => $primaryImage
                        ? asset('storage/' . ltrim($primaryImage->image, '/'))
                        : null,
                    'product_variant_id' => $productVariant->id,
                    'parent_product_id' => $productVariant->parent_product_id,
                    'product_id' => $productVariant->product_id,
                    'hax_color' => $productVariant->hax_color,
                ];
            })
            ->filter()
            ->values()
            ->toArray();

        /*
    |--------------------------------------------------------------------------
    | Shipping charge — resolved once
    |--------------------------------------------------------------------------
    */
        $shipping = (float) ($product->shipping_charge ?? 0);

        /*
    |--------------------------------------------------------------------------
    | Variant Selected
    |--------------------------------------------------------------------------
    */

        if ($isVariantSelected && $selectedVariant) {

            $primaryImage = $selectedVariant->images
                ->firstWhere('is_primary', true)
                ?? $selectedVariant->images->first();

            if (!$primaryImage) {
                $primaryImage = $product->images
                    ->firstWhere('is_primary', true)
                    ?? $product->images->first();
            }

            //  Base prices from variant (without shipping, used for discount math)
            $retailBaseMrp    = (float) ($selectedVariant->retail_mrp ?? 0);
            $retailBase       = (float) ($selectedVariant->retail_price ?? 0);
            $distributorBaseMrp = $selectedVariant->distributor_mrp !== null
                ? (float) $selectedVariant->distributor_mrp : null;
            $distributorBase  = $selectedVariant->distributor_price !== null
                ? (float) $selectedVariant->distributor_price : null;

            //  Final prices = base + shipping
            $retailMrp        = $retailBaseMrp + $shipping;
            $retailPrice      = $retailBase + $shipping;

            $distributorMrp   = $distributorBaseMrp !== null
                ? $distributorBaseMrp + $shipping
                : null;
            $distributorPrice = $distributorBase !== null
                ? $distributorBase + $shipping
                : null;

            $formattedProduct = [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'is_mandatory' => $product->is_mandatory,
                'ignite_product_id' => $product->ignite_product_id,
                'green_coin' => $product->green_coin ?? 0,
                'blue_coin' => $product->blue_coin ?? 0,
                'service_charge' => $product->service_charge,
                'shipping_charge' => $shipping,
                'is_best_seller' => $product->is_best_seller,
                'commission_value' => $product->commission_value,
                'allowed_purchsed' => $product->allowed_purchsed,
                'name' => $product->name,
                'slug' => $product->slug,
                'description' => $product->description,
                'specification' => $product->specification,
                'hsn_code' => $product->hsn_code,
                'uom' => $product->uom,
                'manufacturer' => $product->manufacturer ?? null,
                'marketed_by' => $product->marketed_by ?? null,
                'brand_id' => $product->brand_id ?? null,
                'category_id' => $product->category_id,

                'category' => $product->category
                    ? [
                        'id' => $product->category->id,
                        'name' => $product->category->title,
                        'slug' => $product->category->slug,
                        'description' => $product->category->description,
                    ]
                    : null,

                'tax_category_id' => $product->tax_category_id,

                'tax_category' => $product->taxCategory
                    ? [
                        'id' => $product->taxCategory->id,
                        'name' => $product->taxCategory->name,
                        'rate' => $product->taxCategory->rate,
                    ]
                    : null,

                'subcategory_id' => $product->subcategory_id,

                'subcategory' => $product->subCategory
                    ? [
                        'id' => $product->subCategory->id,
                        'category_id' => $product->subCategory->category_id,
                        'name' => $product->subCategory->name,
                        'slug' => $product->subCategory->slug,
                    ]
                    : null,

                /*
        |------------------------------------------------------------------
        | Retail Pricing (MRP and Price include shipping)
        |------------------------------------------------------------------
        */
                'retail_mrp' => $retailMrp,       //  MRP + shipping
                'retail_price' => $retailPrice,   //  Base + shipping
                'retail_discount_type' => $selectedVariant->retail_discount_type,
                'retail_discount_value' => $selectedVariant->retail_discount_value,

                // Discount amounts use the base prices (no shipping) to keep math accurate
                'retail_discount_amount' => $retailBaseMrp > 0
                    ? $retailBaseMrp - $retailBase
                    : 0,

                'retail_discount_percentage' => $retailBaseMrp > 0
                    ? round((($retailBaseMrp - $retailBase) / $retailBaseMrp) * 100, 2)
                    : 0,

                /*
        |------------------------------------------------------------------
        | Distributor Pricing (MRP and Price include shipping)
        |------------------------------------------------------------------
        */
                'distributor_mrp' => $distributorMrp,          //  MRP + shipping
                'distributor_price' => $distributorPrice,      //  Base + shipping
                'distributor_discount_type' => $selectedVariant->distributor_discount_type,
                'distributor_discount_value' => $selectedVariant->distributor_discount_value,

                // Discount amounts use the base prices (no shipping) to keep math accurate
                'distributor_discount_amount' => ($distributorBaseMrp !== null && $distributorBase !== null)
                    ? $distributorBaseMrp - $distributorBase
                    : null,

                'distributor_discount_percentage' => ($distributorBaseMrp !== null && $distributorBase !== null && $distributorBaseMrp > 0)
                    ? round((($distributorBaseMrp - $distributorBase) / $distributorBaseMrp) * 100, 2)
                    : null,

                /*
        |------------------------------------------------------------------
        | Stock
        |------------------------------------------------------------------
        */
                'stock_quantity' => (int) $selectedVariant->stock_quantity,
                'low_stock_threshold' => (int) $selectedVariant->low_stock_threshold,
                'status' => $this->getVariantStatus($selectedVariant),

                /*
        |------------------------------------------------------------------
        | Product Flags
        |------------------------------------------------------------------
        */
                'is_published' => (bool) $product->is_published,
                'is_trending' => (bool) $product->is_trending,
                'trending_sort_order' => (int) $product->trending_sort_order,
                'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
                'is_active_deal' => $product->isActiveDealOfTheDay(),

                'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                'deal_of_the_day_ends_at'   => $product->deal_of_the_day_ends_at?->toISOString(),

                'sale_type' => $product->sale_type,
                'is_wishlisted' => in_array($product->id, $wishlistIds),

                /*
        |------------------------------------------------------------------
        | Images
        |------------------------------------------------------------------
        */
                'images' => (
                    $selectedVariant->images->isNotEmpty()
                    ? $selectedVariant->images
                    : $product->images
                )
                    ->map(function ($image) {
                        return [
                            'id' => $image->id,
                            'image' => $image->image,
                            'image_url' => asset('storage/' . ltrim($image->image, '/')),
                            'sort_order' => $image->sort_order,
                            'is_primary' => (bool) $image->is_primary,
                        ];
                    })
                    ->values()
                    ->toArray(),

                'primary_image' => $primaryImage?->image,
                'primary_image_url' => $primaryImage
                    ? asset('storage/' . ltrim($primaryImage->image, '/'))
                    : null,

                /*
        |------------------------------------------------------------------
        | Selected Variant
        |------------------------------------------------------------------
        */
                'selected_variant' => $this->formatSingleVariant($selectedVariant),
                'selected_variant_id' => $selectedVariant->id,
                'selected_variant_sku' => $selectedVariant->sku,
                'selected_attributes' => $selectedVariant->attributes,
                'available_attributes' => $productAttributes,

                /*
        |------------------------------------------------------------------
        | Linked Variants / Combo
        |------------------------------------------------------------------
        */
                'variants' => $formattedVariants,
                'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
                'combo_products' => $this->isComboProduct($product)
                    ? $this->formatComboChildren($product)
                    : [],

                'created_at' => $product->created_at?->toISOString(),
                'updated_at' => $product->updated_at?->toISOString(),
            ];
        } else {

            /*
    |----------------------------------------------------------------------
    | No variant selected → product-level
    |----------------------------------------------------------------------
    */

            $formattedProduct = $this->formatProduct($product, $wishlistIds);
            $formattedProduct['available_attributes'] = $productAttributes;
            $formattedProduct['variants'] = $formattedVariants;

            /*
    |----------------------------------------------------------------------
    |  Enforce shipping charge in product-level prices too
    |----------------------------------------------------------------------
    */
            $retailBaseMrp = (float) ($product->retail_mrp ?? 0);
            $retailBase    = (float) ($product->retail_price ?? 0);

            $formattedProduct['shipping_charge'] = $shipping;

            //  Add shipping to both MRP and Price
            $formattedProduct['retail_mrp']   = $retailBaseMrp + $shipping;
            $formattedProduct['retail_price'] = $retailBase + $shipping;

            // Discount math stays based on base prices
            $formattedProduct['retail_discount_amount'] = $retailBaseMrp > 0
                ? $retailBaseMrp - $retailBase : 0;

            $formattedProduct['retail_discount_percentage'] = $retailBaseMrp > 0
                ? round((($retailBaseMrp - $retailBase) / $retailBaseMrp) * 100, 2) : 0;

            if ($product->distributor_price !== null) {
                $distBaseMrp = $product->distributor_mrp !== null ? (float) $product->distributor_mrp : null;
                $distBase    = (float) $product->distributor_price;

                //  Add shipping to both MRP and Price
                $formattedProduct['distributor_mrp']   = $distBaseMrp !== null ? $distBaseMrp + $shipping : null;
                $formattedProduct['distributor_price'] = $distBase + $shipping;

                // Discount math stays based on base prices
                $formattedProduct['distributor_discount_amount'] =
                    ($distBaseMrp !== null) ? $distBaseMrp - $distBase : null;

                $formattedProduct['distributor_discount_percentage'] =
                    ($distBaseMrp !== null && $distBaseMrp > 0)
                    ? round((($distBaseMrp - $distBase) / $distBaseMrp) * 100, 2)
                    : null;
            }
        }

        /*
    |--------------------------------------------------------------------------
    | Reviews + Summary
    |--------------------------------------------------------------------------
    */

        $formattedProduct['reviews'] = [
            'summary' => [
                'average_rating' => $averageRating !== null ? round($averageRating, 1) : 0,
                'total_reviews' => $totalReviews,
                'rating_distribution' => $ratingDistribution,
            ],
            'data' => $reviews->map(function ($review) {
                return [
                    'id' => $review->id,
                    'rating' => $review->rating,
                    'review_text' => $review->review_text,
                    'user' => [
                        'id' => $review->user?->id,
                        'full_name' => $review->user?->full_name,
                        'profile_picture' => $review->user?->profile_picture
                            ? asset('storage/' . ltrim($review->user->profile_picture, '/'))
                            : null,
                    ],
                    'order_line_id' => $review->order_line_id,
                    'order_id' => $review->orderLine?->order?->id ?? $review->order_id,
                    'order_reference' => $review->orderLine?->order?->order_reference,
                    'created_at' => $review->created_at ? $review->created_at->format('M d, Y') : null,
                    'updated_at' => $review->updated_at ? $review->updated_at->format('M d, Y') : null,
                    'is_verified_purchase' => $this->isVerifiedPurchase($review->order_id),
                    'images' => $review->images->map(function ($image) {
                        return [
                            'id' => $image->id,
                            'image_url' => $image->image_url,
                            'sort_order' => $image->sort_order,
                        ];
                    })->values()->toArray(),
                ];
            })->values()->toArray(),
        ];

        return response()->json($formattedProduct);
    }
    protected function formatSingleVariant($variant)
    {
        $primaryImage = $variant->images->where('is_primary', true)->first()
            ?? $variant->images->first();

        return [
            'id' => $variant->id,
            'sku' => $variant->sku,
            'attributes' => $variant->attributes,

            'retail_mrp' => $variant->retail_mrp,
            'retail_price' => $variant->retail_price,
            'retail_discount_type' => $variant->retail_discount_type,
            'retail_discount_value' => $variant->retail_discount_value,

            'retail_discount_amount' => $variant->retail_mrp - $variant->retail_price,

            'retail_discount_percentage' => $variant->retail_mrp > 0
                ? round(
                    (($variant->retail_mrp - $variant->retail_price) / $variant->retail_mrp) * 100,
                    2
                )
                : 0,

            'distributor_mrp' => $variant->distributor_mrp,
            'distributor_price' => $variant->distributor_price,
            'distributor_discount_type' => $variant->distributor_discount_type,
            'distributor_discount_value' => $variant->distributor_discount_value,

            'distributor_discount_amount' => $variant->distributor_mrp !== null
                && $variant->distributor_price !== null
                ? $variant->distributor_mrp - $variant->distributor_price
                : null,

            'distributor_discount_percentage' => $variant->distributor_mrp !== null
                && $variant->distributor_price !== null
                && $variant->distributor_mrp > 0
                ? round(
                    (($variant->distributor_mrp - $variant->distributor_price) / $variant->distributor_mrp) * 100,
                    2
                )
                : null,

            'stock_quantity' => (int) $variant->stock_quantity,
            'low_stock_threshold' => (int) $variant->low_stock_threshold,
            'stock_status' => $this->getVariantStatus($variant),
            'sort_order' => (int) $variant->sort_order,
            'is_active' => (bool) $variant->is_active,

            'images' => $variant->images->map(function ($image) {
                return [
                    'id' => $image->id,
                    'image' => $image->image,
                    'image_url' => asset('storage/' . ltrim($image->image, '/')),
                    'sort_order' => $image->sort_order,
                    // 'is_primary' => (bool) $image->is_primary,
                ];
            })->values()->toArray(),

            'primary_image' => $primaryImage?->image,

            'primary_image_url' => $primaryImage
                ? asset('storage/' . ltrim($primaryImage->image, '/'))
                : null,

            'created_at' => $variant->created_at?->toISOString(),
            'updated_at' => $variant->updated_at?->toISOString(),
        ];
    }

    protected function formatVariants($variants, $productId, $wishlistIds = [])
    {
        return $variants->map(function ($variant) {

            $variantProduct = $variant->product;

            if (!$variantProduct) {
                return null;
            }

            $primaryImage = $variantProduct->images
                ->where('is_primary', true)
                ->first()
                ?? $variantProduct->images->first();

            return [
                'id' => $variantProduct->id,
                'name' => $variantProduct->name,
                'slug' => $variantProduct->slug,
                'product_code' => $variantProduct->product_code,

                'image' => $primaryImage
                    ? asset('storage/' . ltrim($primaryImage->image, '/'))
                    : null,

                'product_variant_id' => $variant->id,
                'parent_product_id' => $variant->parent_product_id,
                'product_id' => $variant->product_id,
                'hax_color' => $variant->hax_color,
            ];
        })
            ->filter()
            ->values()
            ->toArray();
    }

    protected function formatProduct($product, $wishlistIds = [])
    {
        $isWishlisted = in_array($product->id, $wishlistIds);
        $isActiveDeal = $product->isActiveDealOfTheDay();

        // Sort images by sort_order
        $sortedImages = $product->images->sortBy('sort_order');

        $primaryImage = $sortedImages->where('is_primary', true)->first()
            ?? $sortedImages->first();

        return [
            'id' => $product->id,
            'product_code' => $product->product_code,
            'is_mandatory' => $product->is_mandatory,
            'ignite_product_id' => $product->ignite_product_id,
            'is_best_seller' => $product->is_best_seller,
            'service_charge' => $product->service_charge,
            'allowed_purchsed' => $product->allowed_purchsed,
            'retail_combo_discount' => $product->retail_combo_discount,
            'distributor_combo_discount' => $product->distributor_combo_discount,
            'name' => $product->name,
            'green_coin' => $product->green_coin ?? 0,
            'blue_coin' => $product->blue_coin ?? 0,
            'slug' => $product->slug,
            'commission_value' => $product->commission_value,
            'description' => $product->description,
            'specification' => $product->specification,
            'shipping_charge' => $product->shipping_charge,
            'hsn_code' => $product->hsn_code,
            'uom' => $product->uom,
            'manufacturer' => $product->manufacturer ?? null,
            'marketed_by' => $product->marketed_by ?? null,
            'category_id' => $product->category_id,

            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->title,
                'slug' => $product->category->slug,
                'description' => $product->category->description,
            ] : null,

            'brand_id' => $product->brand_id,

            'brand' => $product->brand ? [
                'id' => $product->brand->id,
                'name' => $product->brand->title,
                'slug' => $product->brand->discount_percentage,
            ] : null,

            'tax_category_id' => $product->tax_category_id,

            'tax_category' => $product->taxCategory ? [
                'id' => $product->taxCategory->id,
                'name' => $product->taxCategory->name,
                'rate' => $product->taxCategory->rate,
            ] : null,

            'subcategory_id' => $product->subcategory_id ?? null,

            'subcategory' => $product->subcategory ? [
                'id' => $product->subcategory->id,
                'category_id' => $product->subcategory->category_id,
                'name' => $product->subcategory->name,
                'slug' => $product->subcategory->slug,
            ] : null,

            // Retail pricing
            'retail_mrp' => $product->retail_mrp,
            'retail_price' => $product->retail_price,
            'retail_discount_type' => $product->retail_discount_type,
            'retail_discount_value' => $product->retail_discount_value,

            'retail_discount_amount' =>
            $product->retail_mrp - $product->retail_price,

            'retail_discount_percentage' => $product->retail_mrp > 0
                ? round(
                    (($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100,
                    2
                )
                : 0,

            // Distributor pricing
            'distributor_mrp' => $product->distributor_mrp,
            'distributor_price' => $product->distributor_price,
            'distributor_discount_type' => $product->distributor_discount_type,
            'distributor_discount_value' => $product->distributor_discount_value,

            'distributor_discount_amount' =>
            $product->distributor_mrp && $product->distributor_price
                ? $product->distributor_mrp - $product->distributor_price
                : null,

            'distributor_discount_percentage' =>
            $product->distributor_mrp &&
                $product->distributor_price &&
                $product->distributor_mrp > 0
                ? round(
                    (($product->distributor_mrp - $product->distributor_price) / $product->distributor_mrp) * 100,
                    2
                )
                : null,

            'stock_quantity' => (int) $product->stock_quantity,
            'manual_stock_adjustment' => (int) $product->manual_stock_adjustment,
            'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
            'initial_stock' => (int) $product->initial_stock,
            'total_added_quantity' => (int) $product->total_added_quantity,
            'low_stock_threshold' => (int) $product->low_stock_threshold,

            'is_published' => (bool) $product->is_published,
            'is_trending' => (bool) $product->is_trending,
            'trending_sort_order' => (int) $product->trending_sort_order,
            'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
            'is_active_deal' => $isActiveDeal,

            'deal_of_the_day_starts_at' =>
            $product->deal_of_the_day_starts_at?->toISOString(),

            'deal_of_the_day_ends_at' =>
            $product->deal_of_the_day_ends_at?->toISOString(),

            'sale_type' => $product->sale_type,
            'status' => $this->getProductStatus($product),
            'is_wishlisted' => $isWishlisted,

            // Product Images
            'images' => $sortedImages->map(function ($image) {
                return [
                    'id' => $image->id,
                    'product_id' => $image->product_id,
                    'image' => $image->image,
                    'image_url' => asset('storage/' . ltrim($image->image, '/')),
                    'sort_order' => (int) $image->sort_order,
                    // 'is_primary' => (bool) $image->is_primary,
                    'created_at' => $image->created_at?->toISOString(),
                    'updated_at' => $image->updated_at?->toISOString(),
                ];
            })->values()->toArray(),

            'primary_image' => $primaryImage?->image,

            'primary_image_url' => $primaryImage
                ? asset('storage/' . ltrim($primaryImage->image, '/'))
                : null,
            // Linked product variants from product_variants table
            'variants' => $this->formatVariants(
                $product->variants,
                $product->id,
                $wishlistIds
            ),
            'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
            'combo_products' => $this->isComboProduct($product)
                ? $this->formatComboChildren($product)
                : [],


            'created_at' => $product->created_at?->toISOString(),
            'updated_at' => $product->updated_at?->toISOString(),
        ];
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
                'shipping_charge'   => $child->shipping_charge,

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

    protected function buildStockMovementBreakdown(array $productIds): array
    {
        if (empty($productIds)) {
            return [];
        }

        // ------------------------------------------------------------
        // STATUS BUCKETS
        // ------------------------------------------------------------
        $reservedStatuses = [
            'confirmed',
            'shipped',
            'dispatched',
            'cancel_pending',
            'cancel_rejected',
            'undelivered',
        ];

        $soldStatuses = [
            'delivered',
            'return_initiated',
            'return_pending',
            'return_approved',
            'return_rejected',
            'replacement_pending',
            'replacement_approved',
            'replacement_rejected',
            'replaced',
            'buyback_pending',
            'buyback_approved',
            'buyback_rejected',
            'buyback_cancelled',
        ];

        $returnedStatuses = [
            'return_received',
            'returned',
            'refunded',
            'buyback_refunded',
        ];

        $cancelledStatuses = [
            'cancelled',
        ];

        // ------------------------------------------------------------
        // RESERVED STOCK
        // Order confirmed but not yet delivered
        // ------------------------------------------------------------
        $reservedRows = DB::table('order_lines')
            ->join('orders', 'order_lines.order_id', '=', 'orders.id')
            ->whereIn('order_lines.product_id', $productIds)
            ->whereNull('orders.deleted_at')
            ->where('order_lines.is_replacement', false)
            ->whereIn('order_lines.delivery_status', $reservedStatuses)
            ->groupBy('order_lines.product_id')
            ->selectRaw('order_lines.product_id, COALESCE(SUM(order_lines.quantity), 0) as total_reserved')
            ->pluck('total_reserved', 'product_id')
            ->toArray();

        // ------------------------------------------------------------
        // SOLD STOCK
        // Delivered / return-process / replacement / buyback
        // ------------------------------------------------------------
        $soldRows = DB::table('order_lines')
            ->join('orders', 'order_lines.order_id', '=', 'orders.id')
            ->whereIn('order_lines.product_id', $productIds)
            ->whereNull('orders.deleted_at')
            ->where('order_lines.is_replacement', false)
            ->whereIn('order_lines.delivery_status', $soldStatuses)
            ->groupBy('order_lines.product_id')
            ->selectRaw('order_lines.product_id, COALESCE(SUM(order_lines.quantity), 0) as total_sold')
            ->pluck('total_sold', 'product_id')
            ->toArray();

        // ------------------------------------------------------------
        // CUSTOMER RETURNS
        // Only those order_lines that have a returns record
        // with returns.status NOT IN (pending, cancelled, rejected)
        // ------------------------------------------------------------
        $returnRows = DB::table('order_lines')
            ->join('orders', 'order_lines.order_id', '=', 'orders.id')
            ->join('returns', 'returns.order_line_id', '=', 'order_lines.id')
            ->whereIn('order_lines.product_id', $productIds)
            ->whereNull('orders.deleted_at')
            ->whereNull('returns.deleted_at')
            ->where('order_lines.is_replacement', false)
            ->whereNotIn('returns.status', ['pending', 'cancelled', 'rejected'])
            ->groupBy('order_lines.product_id')
            ->selectRaw('order_lines.product_id, COALESCE(SUM(order_lines.returned_quantity), 0) as total_returned')
            ->pluck('total_returned', 'product_id')
            ->toArray();

        // ------------------------------------------------------------
        // CANCELLED ORDERS
        // ------------------------------------------------------------
        $cancelledRows = DB::table('order_lines')
            ->join('orders', 'order_lines.order_id', '=', 'orders.id')
            ->whereIn('order_lines.product_id', $productIds)
            ->whereNull('orders.deleted_at')
            ->where('order_lines.is_replacement', false)
            ->whereIn('order_lines.delivery_status', $cancelledStatuses)
            ->groupBy('order_lines.product_id')
            ->selectRaw('order_lines.product_id, COALESCE(SUM(order_lines.quantity), 0) as total_cancelled')
            ->pluck('total_cancelled', 'product_id')
            ->toArray();

        // ------------------------------------------------------------
        // MERGE
        // ------------------------------------------------------------
        $result = [];

        foreach ($productIds as $id) {
            $result[$id] = [
                'reserved_stock'   => (int) ($reservedRows[$id] ?? 0),
                'stock_sold'       => (int) ($soldRows[$id] ?? 0),
                'customer_returns' => (int) ($returnRows[$id] ?? 0),
                'cancelled_orders' => (int) ($cancelledRows[$id] ?? 0),
            ];
        }

        return $result;
    }

    /**
     * Get variants summary (min/max prices)
     */
    protected function getVariantsSummary($variants)
    {
        if ($variants->isEmpty()) {
            return null;
        }

        $activeVariants = $variants->where('is_active', true);

        return [
            'count' => $activeVariants->count(),
            'min_retail_mrp' => $activeVariants->min('retail_mrp'),
            'min_retail_price' => $activeVariants->min('retail_price'),
            'max_retail_mrp' => $activeVariants->max('retail_mrp'),
            'max_retail_price' => $activeVariants->max('retail_price'),
            'min_distributor_price' => $activeVariants->min('distributor_price'),
            'min_distributor_mrp' => $activeVariants->min('distributor_mrp'),
            'max_distributor_price' => $activeVariants->max('distributor_price'),
            'max_distributor_mrp' => $activeVariants->max('distributor_mrp'),
            'attributes' => $this->getVariantAttributes($activeVariants),
        ];
    }

    /**
     * Get unique attribute keys from variants
     */
    protected function getVariantAttributes($variants)
    {
        $attributes = [];

        foreach ($variants as $variant) {
            // Check if attributes exist and is not empty
            if (!empty($variant->attributes)) {
                // Get attributes and decode if it's a string
                $variantAttributes = $variant->attributes;

                // If it's a string, decode it to array
                if (is_string($variantAttributes)) {
                    $variantAttributes = json_decode($variantAttributes, true);
                }

                // Skip if it's not an array after decoding
                if (!is_array($variantAttributes) || empty($variantAttributes)) {
                    continue;
                }

                // Now loop through the attributes
                foreach ($variantAttributes as $key => $value) {
                    if (!isset($attributes[$key])) {
                        $attributes[$key] = [];
                    }
                    if (!in_array($value, $attributes[$key])) {
                        $attributes[$key][] = $value;
                    }
                }
            }
        }

        return $attributes;
    }

    /**
     * Store a new product with variants
     */

    protected function isPromotionalEvent(string $eventType): bool
    {
        return in_array($eventType, [
            'product_added',
            'new_product',
        ]);
    }


    /**
     * Decode a product's parent_combo_id into an int[] — handles NULL, JSON string,
     * already-decoded array, and legacy single-int values.
     */
    protected function decodeParentComboIds($raw): array
    {
        return \App\Models\Product::normalizeComboGroups($raw);
    }

    protected function mergeComboGroups(array $existingGroups, array $groupsToAdd): array
    {
        foreach ($groupsToAdd as $newGroup) {
            $newGroup = array_values(array_map('intval', (array) $newGroup));
            sort($newGroup);
            if (empty($newGroup)) continue;

            $exists = false;
            foreach ($existingGroups as $eg) {
                $egSorted = $eg;
                sort($egSorted);
                if ($egSorted === $newGroup) {
                    $exists = true;
                    break;
                }
            }
            if (!$exists) $existingGroups[] = $newGroup;
        }
        return array_values($existingGroups);
    }

    protected function removeIdsFromComboGroups(array $groups, array $idsToRemove): array
    {
        $idsToRemove = array_map('intval', $idsToRemove);
        $result = [];
        foreach ($groups as $group) {
            $filtered = array_values(array_filter($group, fn($id) => !in_array((int) $id, $idsToRemove, true)));
            if (!empty($filtered)) $result[] = $filtered;
        }
        return $result;
    }

    /**
     * One-off cleanup: for each product, drop entries from its own parent_combo_id
     * that point to products which themselves declare this product as their child.
     * (i.e., remove reverse-writes left by the old buggy logic)
     */
    protected function purgeReverseComboEntries(Product $product): void
    {
        $groups = $this->decodeParentComboIds($product->parent_combo_id);
        if (empty($groups)) {
            return;
        }

        // child ids that truly belong to this product per its own groups
        $myChildIds = collect($groups)->flatten()->map(fn($v) => (int) $v)->unique()->all();

        // For each group member, if that member's parent_combo_id contains THIS product's id
        // → that member is actually a PARENT of this product, not a child. Skip it.
        $filteredGroups = [];
        foreach ($groups as $group) {
            $kept = [];
            foreach ($group as $childId) {
                $child = Product::find($childId);
                if (!$child) continue;

                $childGroups = $this->decodeParentComboIds($child->parent_combo_id);
                $childChildIds = collect($childGroups)->flatten()->map(fn($v) => (int) $v)->all();

                // If the "child" actually contains THIS product as its child → skip (reverse write)
                if (in_array((int) $product->id, $childChildIds, true)) {
                    continue;
                }
                $kept[] = (int) $childId;
            }
            if (!empty($kept)) $filteredGroups[] = $kept;
        }

        if ($filteredGroups !== $groups) {
            $product->parent_combo_id = $filteredGroups;
            $product->saveQuietly();
        }
    }

    private function validateIgniteProductIdUniqueness($igniteProductId, $ignoreProductId = null)
    {
        if ($igniteProductId === null || $igniteProductId === '') {
            return null; // handled by 'required' rule
        }

        $query = Product::where('ignite_product_id', $igniteProductId);

        if ($ignoreProductId !== null) {
            $query->where('id', '!=', $ignoreProductId);
        }

        if ($query->exists()) {
            return response()->json([
                'errors' => [
                    'ignite_product_id' => [
                        'The ignite product id has already been taken.'
                    ]
                ]
            ], 422);
        }

        return null;
    }

    // public function store(Request $request)
    // {
    //     $validator = Validator::make($request->all(), [
    //         'product_code' => ['required', 'string', 'max:255', Rule::unique('products')],
    //         'name' => ['required', 'string', 'max:255'],
    //         'slug' => ['nullable', 'string', 'max:255', Rule::unique('products')],
    //         'description' => ['nullable', 'string'],
    //         'specification' => ['nullable', 'string'],
    //         'ignite_product_id' => ['required'],
    //         'brand_id' => ['nullable'],
    //         'service_charge' => ['nullable'],
    //         'marketed_by' => ['nullable'],
    //         'manufacturer' => ['nullable'],
    //         'hsn_code' => ['nullable', 'string', 'max:50'],
    //         'uom' => ['nullable', 'string', 'max:50'],
    //         'category_id' => ['required', 'exists:categories,id'],
    //         'subcategory_id' => ['required', 'exists:subcategories,id'],
    //         // 'tax_category_id' => ['nullable', 'exists:tax_categories,id'],
    //         'tax_category_id' => [
    //             'nullable',
    //             'exists:tax_categories,id',
    //             Rule::requiredIf(fn() => $request->input('product_type') == 'single'),
    //         ],
    //         'product_type' => ['required', 'string', 'in:single,combo'],
    //         'retail_mrp' => ['required', 'numeric', 'min:0'],
    //         'retail_discount_type' => ['nullable', 'in:percentage,fixed'],
    //         'retail_discount_value' => ['nullable', 'numeric', 'min:0'],
    //         'distributor_mrp' => ['nullable', 'numeric', 'min:0'],
    //         'distributor_discount_type' => ['nullable', 'in:percentage,fixed'],
    //         'distributor_discount_value' => ['nullable', 'numeric', 'min:0'],
    //         'stock_quantity' => ['nullable', 'integer', 'min:0'],
    //         'shipping_charge' => ['required', 'min:0'],
    //         'total_added_quantity' => ['nullable', 'min:0'],
    //         'commission_value' => ['required', 'integer', 'min:0'],
    //         'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
    //         'is_published' => ['nullable', 'boolean'],
    //         'is_trending' => ['nullable', 'boolean'],
    //         'trending_sort_order' => ['nullable', 'integer', 'min:0'],
    //         'sale_type' => ['nullable', 'string', 'in:today_best,limited'],
    //         'product_images' => ['nullable', 'array'],
    //         'product_images.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif'],
    //         'product_images.*.sort_order' => ['nullable', 'integer'],
    //         'product_images.*.is_primary' => ['nullable', 'boolean'],

    //         'variants' => ['nullable', 'array', 'min:1'],
    //         'variants.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
    //         'variants.*.hax_color' => ['required', 'string', 'max:50'],

    //         'combo_product_ids' => [
    //             'nullable',
    //             'array',
    //             Rule::requiredIf(fn() => $request->input('product_type') === 'combo'),
    //             'min:1',
    //         ],
    //         'combo_product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json(['errors' => $validator->errors()], 422);
    //     }


    //     if ($duplicate = $this->validateIgniteProductIdUniqueness(
    //         $request->input('ignite_product_id')
    //     )) {
    //         return $duplicate;
    //     }

    //     DB::beginTransaction();
    //     try {
    //         $validated = $validator->validated();
    //         if ($validated['product_type'] === 'combo') {
    //             $validated['tax_category_id'] = null;
    //         }

    //         $productData = collect($validated)
    //             ->except(['product_images', 'variants', 'combo_product_ids'])
    //             ->toArray();

    //         if (empty($productData['brand_id'])) {
    //             $productData['brand_id'] = 1;
    //         }

    //         $productData['retail_price'] = $this->calculatePrice(
    //             $productData['retail_mrp'],
    //             $productData['retail_discount_type'] ?? null,
    //             $productData['retail_discount_value'] ?? null
    //         );

    //         if (!empty($productData['distributor_mrp'])) {
    //             $productData['distributor_price'] = $this->calculatePrice(
    //                 $productData['distributor_mrp'],
    //                 $productData['distributor_discount_type'] ?? null,
    //                 $productData['distributor_discount_value'] ?? null
    //             );
    //         } else {
    //             $productData['distributor_price'] = null;
    //             $productData['distributor_mrp'] = null;
    //             $productData['distributor_discount_type'] = null;
    //             $productData['distributor_discount_value'] = null;
    //         }

    //         if (empty($productData['slug'])) {
    //             $productData['slug'] = Str::slug($productData['name']);
    //         }
    //         $productData['slug'] = $this->generateUniqueSlug($productData['slug']);

    //         $productData['is_published'] = $productData['is_published'] ?? false;
    //         $productData['low_stock_threshold'] = $productData['low_stock_threshold'] ?? 5;
    //         $productData['stock_quantity'] = $productData['stock_quantity'] ?? 0;
    //         $productData['total_added_quantity'] = $productData['stock_quantity'];
    //         $productData['shipping_charge'] = $productData['shipping_charge'] ?? 0;
    //         $productData['manufacturer'] = $productData['manufacturer'] ?? 'IndieKonnect';
    //         $productData['marketed_by'] = $productData['marketed_by'] ?? 'IndieKonnect';
    //         $productData['service_charge'] = $productData['service_charge'] ?? 0;
    //         $productData['commission_value'] = $productData['commission_value'] ?? 0;

    //         unset($productData['parent_combo_id']);
    //         $productData['parent_combo_id'] = [];

    //         $product = Product::create($productData);

    //         $this->handleProductImages($request, $product);

    //         /* VARIANTS */
    //         $variantDetails = [];
    //         if (!empty($validated['variants'])) {
    //             $invalidProductIds = collect($validated['variants'])
    //                 ->pluck('product_id')
    //                 ->filter(fn($pid) => (int) $pid === (int) $product->id)
    //                 ->values()->all();

    //             if (!empty($invalidProductIds)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['variants' => ['A product cannot be attached as a variant to itself.']],
    //                 ], 422);
    //             }

    //             foreach ($validated['variants'] as $variantRow) {
    //                 $variant = ProductVariant::create([
    //                     'parent_product_id' => $product->id,
    //                     'product_id'        => $variantRow['product_id'],
    //                     'hax_color'         => $variantRow['hax_color'],
    //                 ]);
    //                 $variantDetails[] = [
    //                     'id'                => $variant->id,
    //                     'parent_product_id' => $variant->parent_product_id,
    //                     'product_id'        => $variant->product_id,
    //                     'hax_color'         => $variant->hax_color,
    //                 ];
    //             }
    //         }

    //         /*
    //     |--------------------------------------------------------------------------
    //     | COMBO GROUPS — CREATE
    //     |--------------------------------------------------------------------------
    //     | parent_combo_id on this product = [[childA,childB],[childE,childF], ...]
    //     | Children NEVER store reverse data. To find a child's parents, query
    //     | products WHERE JSON_CONTAINS(parent_combo_id, childId).
    //     |--------------------------------------------------------------------------
    //     */
    //         $comboDetails = [];

    //         if (!empty($validated['combo_product_ids'])) {
    //             $comboIds = array_values(array_map('intval', $validated['combo_product_ids']));

    //             if (in_array((int) $product->id, $comboIds, true)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['combo_product_ids' => ['A product cannot be added as a combo child to itself.']],
    //                 ], 422);
    //             }

    //             $childProducts = Product::whereIn('id', $comboIds)
    //                 ->whereNull('deleted_at')
    //                 ->lockForUpdate()
    //                 ->get();

    //             if ($childProducts->count() !== count($comboIds)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['combo_product_ids' => ['One or more combo products are unavailable.']],
    //                 ], 422);
    //             }

    //             Log::info('[combo][store] ADD group request', [
    //                 'parent_product_id' => $product->id,
    //                 'requested'         => $comboIds,
    //                 'found_children'    => $childProducts->pluck('id')->all(),
    //             ]);

    //             // ONLY write to the parent.
    //             $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
    //             $parentGroupsAfter  = $this->mergeComboGroups($parentGroupsBefore, [$comboIds]);

    //             $product->parent_combo_id = $parentGroupsAfter;
    //             $product->save();

    //             Log::info('[combo][store] PARENT groups updated', [
    //                 'parent_product_id' => $product->id,
    //                 'before'            => $parentGroupsBefore,
    //                 'after'             => $parentGroupsAfter,
    //             ]);

    //             foreach ($childProducts as $child) {
    //                 $comboDetails[] = [
    //                     'parent_product_id' => $product->id,
    //                     'child_product_id'  => (int) $child->id,
    //                 ];
    //             }
    //         }

    //         DB::commit();
    //         $product->load(['category', 'taxCategory', 'images']);

    //         /* Notifications (unchanged) */
    //         try {
    //             $users = User::whereHas('notificationSettings', function ($query) {
    //                 $query->where('promotional_emails', true);
    //             })->get();

    //             foreach ($users as $user) {
    //                 $templateData = [
    //                     'product_name' => $product->name,
    //                     'product_code' => $product->product_code,
    //                     'product_slug' => $product->slug,
    //                     'retail_price' => number_format($product->retail_price, 2),
    //                     'product_id'   => $product->id,
    //                     'category_name' => $product->category?->name ?? '',
    //                     'customer_name' => $user->full_name ?? $user->name ?? 'Customer',
    //                 ];

    //                 $this->notificationService->sendUserNotification(
    //                     $user,
    //                     'product_added',
    //                     $templateData,
    //                     ['mail']
    //                 );
    //             }
    //         } catch (\Throwable $e) {
    //             Log::error('Failed to send new product promotional notifications', [
    //                 'product_id' => $product->id,
    //                 'error'      => $e->getMessage(),
    //             ]);
    //         }

    //         $this->logAudit(
    //             'product_create',
    //             'catalogue',
    //             null,
    //             [
    //                 'product_id'           => $product->id,
    //                 'product_code'         => $product->product_code,
    //                 'name'                 => $product->name,
    //                 'slug'                 => $product->slug,
    //                 'category_id'          => $product->category_id,
    //                 'category_name'        => $product->category?->name,
    //                 'tax_category_id'      => $product->tax_category_id,
    //                 'retail_mrp'           => $product->retail_mrp,
    //                 'retail_price'         => $product->retail_price,
    //                 'distributor_mrp'      => $product->distributor_mrp,
    //                 'distributor_price'    => $product->distributor_price,
    //                 'stock_quantity'       => $product->stock_quantity,
    //                 'low_stock_threshold'  => $product->low_stock_threshold,
    //                 'is_published'         => $product->is_published,
    //                 'is_trending'          => $product->is_trending,
    //                 'sale_type'            => $product->sale_type,
    //                 'has_variants'         => !empty($variantDetails),
    //                 'variants_count'       => count($variantDetails),
    //                 'variants'             => $variantDetails,
    //                 'has_combo'            => !empty($comboDetails),
    //                 'combo_count'          => count($comboDetails),
    //                 'combo_products'       => $comboDetails,
    //                 'created_by'           => $this->getAdminId(),
    //                 'created_at'           => now()->toDateTimeString(),
    //             ]
    //         );

    //         $response = $this->formatProduct($product);
    //         if (is_array($response)) {
    //             $parentGroups = $this->decodeParentComboIds($product->parent_combo_id);
    //             $response['combo_debug'] = [
    //                 'parent_product_id' => $product->id,
    //                 'requested'         => $validated['combo_product_ids'] ?? [],
    //                 'results'           => $comboDetails,
    //                 'parent_groups'     => $parentGroups,
    //                 'current_children'  => collect($parentGroups)->flatten()->unique()->map(fn($v) => (int) $v)->values()->all(),
    //             ];
    //         }

    //         return response()->json($response, 201);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         Log::error('Product creation failed:', [
    //             'error' => $e->getMessage(),
    //             'trace' => $e->getTraceAsString(),
    //         ]);
    //         return response()->json([
    //             'message' => 'Failed to create product',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_code' => ['required', 'string', 'max:255', Rule::unique('products')],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('products')],
            'description' => ['nullable', 'string'],
            'specification' => ['nullable', 'string'],
            'brand_id' => ['nullable'],
            'service_charge' => ['nullable'],
            'marketed_by' => ['nullable'],
            'manufacturer' => ['nullable'],
            'retail_combo_discount' => ['nullable'],
            'distributor_combo_discount' => ['nullable'],
            'hsn_code' => ['nullable', 'string', 'max:50'],
            'uom' => ['nullable', 'string', 'max:50'],
            'category_id' => ['required', 'exists:categories,id'],
            'subcategory_id' => ['required', 'exists:subcategories,id'],
            'tax_category_id' => [
                'nullable',
                'exists:tax_categories,id',
                Rule::requiredIf(fn() => $request->input('product_type') == 'single'),
            ],
            'product_type' => ['required', 'string', 'in:single,combo'],
            'retail_mrp' => ['required', 'numeric', 'min:0'],
            'retail_discount_type' => ['nullable', 'in:percentage,fixed'],
            // 'retail_discount_value' => ['nullable', 'numeric', 'min:0'],
            'distributor_mrp' => ['nullable', 'numeric', 'min:0'],
            'distributor_discount_type' => ['nullable', 'in:percentage,fixed'],
            // 'distributor_discount_value' => ['nullable', 'numeric', 'min:0'],
            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'shipping_charge' => ['required', 'min:0'],
            'total_added_quantity' => ['nullable', 'min:0'],
            'commission_value' => ['required', 'integer', 'min:0'],
            'green_coin' => ['nullable', 'numeric', 'min:0'],
            'blue_coin'  => ['nullable', 'numeric', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'is_published' => ['nullable', 'boolean'],
            'is_trending' => ['nullable', 'boolean'],
            'trending_sort_order' => ['nullable', 'integer', 'min:0'],
            'sale_type' => ['nullable', 'string', 'in:today_best,limited'],
            'product_images' => ['nullable', 'array'],
            'product_images.*.image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif'],
            'product_images.*.sort_order' => ['nullable', 'integer'],
            'product_images.*.is_primary' => ['nullable', 'boolean'],

            'variants' => ['nullable', 'array', 'min:1'],
            'variants.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'variants.*.hax_color' => ['required', 'string', 'max:50'],

            'combo_product_ids' => [
                'nullable',
                'array',
                Rule::requiredIf(fn() => $request->input('product_type') === 'combo'),
                'min:1',
            ],
            'combo_product_ids.*' => ['integer', 'distinct', 'exists:products,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        DB::beginTransaction();
        try {
            $validated = $validator->validated();

            // Ignite product_id is assigned BY Ignite on createProduct — never from user input.
            unset($validated['ignite_product_id']);

            if ($validated['product_type'] === 'combo') {
                $validated['tax_category_id'] = null;
            }

            $productData = collect($validated)
                ->except(['product_images', 'variants', 'combo_product_ids'])
                ->toArray();

            // SDK comment #1: partner_product_ref is the primary mapping key on Ignite.
            // We use product_code as partner_product_ref, so mirror it locally.
            $productData['partner_product_ref'] = $productData['product_code'];

            if (empty($productData['brand_id'])) {
                $productData['brand_id'] = 1;
            }

            $productData['retail_price'] = $this->calculatePrice(
                $productData['retail_mrp'],
                $productData['retail_discount_type'] ?? null,
                $productData['retail_discount_value'] ?? null
            );

            if (!empty($productData['distributor_mrp'])) {
                $productData['distributor_price'] = $this->calculatePrice(
                    $productData['distributor_mrp'],
                    $productData['distributor_discount_type'] ?? null,
                    $productData['distributor_discount_value'] ?? null
                );
            } else {
                $productData['distributor_price'] = null;
                $productData['distributor_mrp'] = null;
                $productData['distributor_discount_type'] = null;
                $productData['distributor_discount_value'] = null;
            }

            if (empty($productData['slug'])) {
                $productData['slug'] = Str::slug($productData['name']);
            }
            $productData['slug'] = $this->generateUniqueSlug($productData['slug']);

            $productData['is_published'] = $productData['is_published'] ?? false;
            $productData['low_stock_threshold'] = $productData['low_stock_threshold'] ?? 5;
            $productData['stock_quantity'] = $productData['stock_quantity'] ?? 0;
            $productData['total_added_quantity'] = $productData['stock_quantity'];
            $productData['shipping_charge'] = $productData['shipping_charge'] ?? 0;
            $productData['manufacturer'] = $productData['manufacturer'] ?? 'IndieKonnect';
            $productData['marketed_by'] = $productData['marketed_by'] ?? 'IndieKonnect';
            $productData['service_charge'] = $productData['service_charge'] ?? 0;
            $productData['commission_value'] = $productData['commission_value'] ?? 0;
            $productData['green_coin'] = $productData['green_coin'] ?? 0;
            $productData['blue_coin']  = $productData['blue_coin'] ?? 0;
            $productData['distributor_combo_discount']  = $productData['distributor_combo_discount'] ?? 0;
            $productData['retail_combo_discount']  = $productData['retail_combo_discount'] ?? 0;

            unset($productData['parent_combo_id']);
            $productData['parent_combo_id'] = [];

            $product = Product::create($productData);

            $this->handleProductImages($request, $product);

            /* VARIANTS */
            $variantDetails = [];
            if (!empty($validated['variants'])) {
                $invalidProductIds = collect($validated['variants'])
                    ->pluck('product_id')
                    ->filter(fn($pid) => (int) $pid === (int) $product->id)
                    ->values()->all();

                if (!empty($invalidProductIds)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['variants' => ['A product cannot be attached as a variant to itself.']],
                    ], 422);
                }

                foreach ($validated['variants'] as $variantRow) {
                    $variant = ProductVariant::create([
                        'parent_product_id' => $product->id,
                        'product_id'        => $variantRow['product_id'],
                        'hax_color'         => $variantRow['hax_color'],
                    ]);
                    $variantDetails[] = [
                        'id'                => $variant->id,
                        'parent_product_id' => $variant->parent_product_id,
                        'product_id'        => $variant->product_id,
                        'hax_color'         => $variant->hax_color,
                    ];
                }
            }

            /* COMBO GROUPS — CREATE */
            $comboDetails = [];

            if (!empty($validated['combo_product_ids'])) {
                $comboIds = array_values(array_map('intval', $validated['combo_product_ids']));

                if (in_array((int) $product->id, $comboIds, true)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['combo_product_ids' => ['A product cannot be added as a combo child to itself.']],
                    ], 422);
                }

                $childProducts = Product::whereIn('id', $comboIds)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                if ($childProducts->count() !== count($comboIds)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['combo_product_ids' => ['One or more combo products are unavailable.']],
                    ], 422);
                }

                Log::info('[combo][store] ADD group request', [
                    'parent_product_id' => $product->id,
                    'requested'         => $comboIds,
                    'found_children'    => $childProducts->pluck('id')->all(),
                ]);

                $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
                $parentGroupsAfter  = $this->mergeComboGroups($parentGroupsBefore, [$comboIds]);

                $product->parent_combo_id = $parentGroupsAfter;
                $product->save();

                Log::info('[combo][store] PARENT groups updated', [
                    'parent_product_id' => $product->id,
                    'before'            => $parentGroupsBefore,
                    'after'             => $parentGroupsAfter,
                ]);

                foreach ($childProducts as $child) {
                    $comboDetails[] = [
                        'parent_product_id' => $product->id,
                        'child_product_id'  => (int) $child->id,
                    ];
                }
            }

            DB::commit();
            $product->load(['category', 'taxCategory', 'images']);

            // ============================================================
            // IGNITE SYNC — product record + catalog pricing
            // Runs OUTSIDE the DB transaction: a local commit is never
            // rolled back by an Ignite failure.
            // ============================================================
            Log::info('[ignite][store] starting sync', [
                'product_id'   => $product->id,
                'product_code' => $product->product_code,
            ]);

            $igniteSync = $this->igniteProduct->syncProduct($product);

            Log::info('[ignite][store] sync result', [
                'product_id'   => $product->id,
                'product_code' => $product->product_code,
                'ignite_sync'  => $igniteSync,
            ]);
            // ============================================================

            /* Notifications */
            try {
                $users = User::whereHas('notificationSettings', function ($query) {
                    $query->where('promotional_emails', true);
                })->get();

                foreach ($users as $user) {
                    $templateData = [
                        'product_name' => $product->name,
                        'product_code' => $product->product_code,
                        'product_slug' => $product->slug,
                        'retail_price' => number_format($product->retail_price, 2),
                        'product_id'   => $product->id,
                        'category_name' => $product->category?->name ?? '',
                        'customer_name' => $user->full_name ?? $user->name ?? 'Customer',
                    ];

                    $this->notificationService->sendUserNotification(
                        $user,
                        'product_added',
                        $templateData,
                        ['mail']
                    );
                }
            } catch (\Throwable $e) {
                Log::error('Failed to send new product promotional notifications', [
                    'product_id' => $product->id,
                    'error'      => $e->getMessage(),
                ]);
            }

            $this->logAudit(
                'product_create',
                'catalogue',
                null,
                [
                    'product_id'           => $product->id,
                    'product_code'         => $product->product_code,
                    'partner_product_ref'  => $product->partner_product_ref,
                    'name'                 => $product->name,
                    'slug'                 => $product->slug,
                    'category_id'          => $product->category_id,
                    'category_name'        => $product->category?->name,
                    'tax_category_id'      => $product->tax_category_id,
                    'retail_mrp'           => $product->retail_mrp,
                    'retail_price'         => $product->retail_price,
                    'distributor_mrp'      => $product->distributor_mrp,
                    'distributor_price'    => $product->distributor_price,
                    'stock_quantity'       => $product->stock_quantity,
                    'low_stock_threshold'  => $product->low_stock_threshold,
                    'is_published'         => $product->is_published,
                    'is_trending'          => $product->is_trending,
                    'sale_type'            => $product->sale_type,
                    'has_variants'         => !empty($variantDetails),
                    'variants_count'       => count($variantDetails),
                    'variants'             => $variantDetails,
                    'has_combo'            => !empty($comboDetails),
                    'combo_count'          => count($comboDetails),
                    'combo_products'       => $comboDetails,
                    'ignite_sync'          => $igniteSync,
                    'created_by'           => $this->getAdminId(),
                    'created_at'           => now()->toDateTimeString(),
                ]
            );

            $response = $this->formatProduct($product);
            if (is_array($response)) {
                $parentGroups = $this->decodeParentComboIds($product->parent_combo_id);
                $response['combo_debug'] = [
                    'parent_product_id' => $product->id,
                    'requested'         => $validated['combo_product_ids'] ?? [],
                    'results'           => $comboDetails,
                    'parent_groups'     => $parentGroups,
                    'current_children'  => collect($parentGroups)->flatten()->unique()->map(fn($v) => (int) $v)->values()->all(),
                ];
                $response['ignite_sync'] = $igniteSync;
            }

            return response()->json($response, 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Product creation failed:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'message' => 'Failed to create product',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Generic image quality — no category, no config
     * Primary  = 100%
     * Gallery  = 95%
     */
    private function getImageQuality(bool $isPrimary = false): int
    {
        return $isPrimary ? 95 : 90;
    }

    /**
     * Universal image optimizer
     * - No color profile touch (brightness fix)
     * - No resize (HD preserved)
     * - WebP encode (fast loading)
     *
     * @return string relative path e.g. "products/xxx.webp"
     */
    private function optimizeAndSaveImage(
        \Illuminate\Http\UploadedFile $imageFile,
        string $folder,
        int $quality = 95
    ): string {
        Log::info('Image debug', [
            'original_name'  => $imageFile->getClientOriginalName(),
            'original_ext'   => $imageFile->getClientOriginalExtension(),
            'mime_type'      => $imageFile->getMimeType(),
            'size_bytes'     => $imageFile->getSize(),
            'real_path'      => $imageFile->getRealPath(),
            'path_exists'    => file_exists($imageFile->getRealPath()),
            'is_valid'       => $imageFile->isValid(),
            'error_code'     => $imageFile->getError(),
            'error_message'  => $imageFile->getErrorMessage(),
        ]);

        gc_collect_cycles();

        $manager = $this->getImageManager();

        $uploadDir = public_path("storage/{$folder}/");
        if (!File::exists($uploadDir)) {
            File::makeDirectory($uploadDir, 0755, true);
        }

        $image = $manager->read($imageFile->getRealPath());

        if ($image->width() > 2400 || $image->height() > 2400) {
            $image->scaleDown(width: 2400, height: 2400);
        }

        $encoded  = $image->toWebp($quality);
        $fileName = time() . '_' . uniqid() . '.webp';
        $fullPath = $uploadDir . $fileName;
        $encoded->save($fullPath);

        return "{$folder}/{$fileName}";
    }

    /**
     * Lazy singleton ImageManager
     */
    private function getImageManager(): ImageManager
    {
        if ($this->imageManager === null) {
            $driver = extension_loaded('imagick')
                ? new \Intervention\Image\Drivers\Imagick\Driver()
                : new \Intervention\Image\Drivers\Gd\Driver();

            $this->imageManager = new ImageManager($driver);
        }

        return $this->imageManager;
    }

    /**
     * Handle variant images with proper file uploads
     */
    protected function handleVariantImages($request, $variant, $variantImages, int $variantIndex = 0)
    {
        $imageCount = 0;
        $hasPrimary = false;

        if (empty($variantImages)) {
            return;
        }

        foreach ($variantImages as $imageData) {

            // Safety: agar $imageData UploadedFile hai toh normalize karo
            if ($imageData instanceof \Illuminate\Http\UploadedFile) {
                $imageData = ['image' => $imageData];
            }

            // Safety: skip agar array nahi hai
            if (!is_array($imageData)) {
                $imageCount++;
                continue;
            }

            //  Sahi file path — variant index + image count
            $imageFile = $request->file("variants.{$variantIndex}.images.{$imageCount}.image");

            // -------- URL-based image fallback --------
            if (!$imageFile && isset($imageData['image_url'])) {
                $isPrimary = $imageData['is_primary'] ?? false;
                if (!$hasPrimary && $imageCount === 0) {
                    $isPrimary = true;
                }

                VariantImage::create([
                    'variant_id' => $variant->id,
                    'image'      => $imageData['image_url'],
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? $imageCount,
                ]);

                if ($isPrimary) $hasPrimary = true;
                $imageCount++;
                continue;
            }

            if (!$imageFile || !$imageFile->isValid()) {
                $imageCount++;
                continue;
            }

            // -------- Primary flag --------
            $isPrimary = $imageData['is_primary'] ?? false;
            if (!$hasPrimary && $imageCount === 0) {
                $isPrimary = true;
            }

            // -------- Generic quality --------
            $quality = $this->getImageQuality($isPrimary);

            try {
                $relativePath = $this->optimizeAndSaveImage(
                    $imageFile,
                    'variant-images',
                    $quality
                );

                VariantImage::create([
                    'variant_id' => $variant->id,
                    'image'      => $relativePath,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? $imageCount,
                ]);

                if ($isPrimary) $hasPrimary = true;
            } catch (\Exception $e) {
                Log::error('Variant image optimization failed (store)', [
                    'variant_id' => $variant->id,
                    'error'      => $e->getMessage(),
                ]);

                // Fallback: store original
                $path = $imageFile->store('variant-images', 'public');
                VariantImage::create([
                    'variant_id' => $variant->id,
                    'image'      => $path,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? $imageCount,
                ]);
                if ($isPrimary) $hasPrimary = true;
            }

            $imageCount++;
        }

        // Ensure primary exists
        if (!$hasPrimary && $imageCount > 0) {
            $firstImage = VariantImage::where('variant_id', $variant->id)
                ->orderBy('sort_order')
                ->first();
            if ($firstImage) {
                $firstImage->update(['is_primary' => true]);
            }
        }
    }

    /**
     * Handle product images
     */
    protected function handleProductImages($request, $product)
    {
        $productImages = $request->input('product_images', []);
        $imageCount = 0;
        $hasPrimary = false;

        if (empty($productImages)) {
            return;
        }

        foreach ($productImages as $index => $imageData) {
            $imageFile = $request->file("product_images.{$index}.image");

            if (!$imageFile || !$imageFile->isValid()) {
                continue;
            }

            // Primary flag
            $isPrimary = false;
            if (isset($imageData['is_primary'])) {
                $isPrimary = (bool) $imageData['is_primary'];
            } elseif (!$hasPrimary && $imageCount === 0) {
                $isPrimary = true;
            }

            // Generic quality
            $quality = $this->getImageQuality($isPrimary);

            try {
                $relativePath = $this->optimizeAndSaveImage(
                    $imageFile,
                    'products',
                    $quality
                );

                ProductImage::create([
                    'product_id' => $product->id,
                    'image'      => $relativePath,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? $imageCount,
                ]);

                if ($isPrimary) {
                    $hasPrimary = true;
                }
            } catch (\Exception $e) {
                Log::error('Product image optimization failed', [
                    'product_id' => $product->id,
                    'error' => $e->getMessage(),
                ]);

                // Fallback: store original
                $path = $imageFile->store('products', 'public');
                ProductImage::create([
                    'product_id' => $product->id,
                    'image'      => $path,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? $imageCount,
                ]);
                if ($isPrimary) {
                    $hasPrimary = true;
                }
            }

            $imageCount++;
        }

        // Ensure primary exists
        if (!$hasPrimary && $imageCount > 0) {
            $firstImage = ProductImage::where('product_id', $product->id)
                ->orderBy('sort_order')
                ->first();
            if ($firstImage) {
                $firstImage->update(['is_primary' => true]);
            }
        }
    }

    public function updateTrendingStatus(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'is_trending' => 'required|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $product = Product::findOrFail($id);

            $product->update([
                'is_trending' => (bool) $request->is_trending,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Product trending status updated successfully.',
                'data' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'is_trending' => (bool) $product->is_trending,
                ],
            ], 200);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {

            return response()->json([
                'success' => false,
                'message' => 'Product not found.',
            ], 404);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Failed to update trending status.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Create a product variant
     */

    public function createVariant(Request $request)
    {
        // 1. Validation
        try {
            $validated = $request->validate([
                'parent_product_id' => 'required|integer|exists:products,id',

                'product_id' => [
                    'required',
                    'integer',
                    'different:parent_product_id',
                    'exists:products,id',
                ],

                'hax_color' => 'required|string|max:50',

                'images' => 'nullable|array|max:20',

                'images.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $e->errors(),
            ], 422);
        }

        // 2. Normalize uploaded images
        $images = $request->file('images') ?? [];

        if (!is_array($images)) {
            $images = [$images];
        }

        $images = array_values(array_filter($images));

        $uploadedPaths = [];

        try {
            // 3. Create variant and images in a transaction
            $variant = DB::transaction(function () use (
                $validated,
                $images,
                &$uploadedPaths
            ) {
                $variant = ProductVariant::create([
                    'parent_product_id' => $validated['parent_product_id'],
                    'product_id'        => $validated['product_id'],
                    'hax_color'         => $validated['hax_color'],
                ]);

                foreach ($images as $index => $image) {
                    $path = $image->store('variant-images', 'public');

                    if (!$path) {
                        throw new \RuntimeException('Unable to upload variant image.');
                    }

                    $uploadedPaths[] = $path;

                    VariantImage::create([
                        'variant_id' => $variant->id,
                        'image'      => $path,
                        'sort_order' => $index + 1,
                        'is_primary' => $index === 0,
                    ]);
                }

                return $variant;
            });
        } catch (\Throwable $e) {
            // Delete uploaded files if database operation fails
            foreach ($uploadedPaths as $path) {
                Storage::disk('public')->delete($path);
            }

            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Unable to attach product as a variant.',
            ], 500);
        }

        // 4. Prepare response
        try {
            $variant->load('images');

            $variant->images->transform(function ($image) {
                $image->image_url = asset('storage/' . $image->image);

                return $image;
            });
        } catch (\Throwable $e) {
            report($e);

            return response()->json([
                'success' => true,
                'message' => 'Product attached as a variant successfully.',
                'data' => $variant,
            ], 201);
        }

        return response()->json([
            'success' => true,
            'message' => 'Product attached as a variant successfully.',
            'data' => $variant,
        ], 201);
    }


    /**
     * Update a product with variants
     */

    // public function update(Request $request, $id)
    // {
    //     $product = Product::where('id', $id)->first();
    //     if (!$product) {
    //         return response()->json(['message' => 'Product not found'], 422);
    //     }

    //     $validator = Validator::make($request->all(), [
    //         'product_code' => ['sometimes', 'required', 'string', 'max:255'],
    //         'name' => ['sometimes', 'required', 'string', 'max:255'],
    //         'slug' => ['nullable', 'string', 'max:255', Rule::unique('products')->ignore($product->id)],
    //         'description' => ['nullable', 'string'],
    //         'specification' => ['nullable', 'string'],
    //         'brand_id' => ['nullable'],
    //         'service_charge' => ['nullable'],
    //         'hsn_code' => ['nullable', 'string', 'max:50'],
    //         'uom' => ['nullable', 'string', 'max:50'],
    //         'category_id' => ['sometimes', 'required', 'exists:categories,id'],
    //         'retail_combo_discount' => ['nullable'],
    //         'distributor_combo_discount' => ['nullable'],
    //         'product_type' => ['sometimes', 'required', 'string', 'in:single,combo'],
    //         'tax_category_id' => [
    //             'nullable',
    //             'exists:tax_categories,id',
    //             Rule::requiredIf(fn() => $request->input('product_type', $product->product_type) === 'single'),
    //         ],

    //         'subcategory_id' => ['nullable', 'exists:subcategories,id'],

    //         'retail_mrp' => ['sometimes', 'required', 'numeric', 'min:0'],
    //         'retail_discount_type' => ['nullable', 'in:percentage,fixed'],
    //         // 'retail_discount_value' => ['nullable', 'numeric', 'min:0'],
    //         'marketed_by' => ['nullable'],
    //         'manufacturer' => ['nullable'],

    //         'distributor_mrp' => ['nullable', 'numeric', 'min:0'],
    //         'distributor_discount_type' => ['nullable', 'in:percentage,fixed'],
    //         // 'distributor_discount_value' => ['nullable', 'numeric', 'min:0'],

    //         'stock_quantity' => ['nullable', 'integer', 'min:0'],
    //         'total_added_quantity' => ['nullable', 'integer', 'min:0'],
    //         'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
    //         'shipping_charge' => ['nullable', 'min:0'],
    //         'commission_value' => ['nullable', 'min:0'],
    //         'green_coin' => ['nullable', 'numeric', 'min:0'],
    //         'blue_coin'  => ['nullable', 'numeric', 'min:0'],

    //         'manual_stock_adjustment' => ['nullable', 'integer', 'min:0'],
    //         'manual_stock_adjustment_operation' => ['nullable', 'in:add,subtract', 'required_with:manual_stock_adjustment'],
    //         'reason_for_stock_adjustment' => ['nullable', 'string', 'max:2000'],

    //         'is_published' => ['sometimes', 'boolean'],
    //         'is_trending' => ['sometimes', 'boolean'],
    //         'trending_sort_order' => ['nullable', 'integer', 'min:0'],
    //         'sale_type' => ['nullable', 'string', 'in:today_best,limited'],

    //         'product_images' => ['nullable', 'array'],
    //         'product_images.*.image' => ['nullable', 'mimes:jpg,jpeg,png,webp,avif'],
    //         'product_images.*.sort_order' => ['nullable', 'integer'],
    //         'product_images.*.is_primary' => ['nullable', 'boolean'],

    //         'remove_images' => ['nullable', 'array'],
    //         'remove_images.*' => ['exists:product_images,id'],

    //         'variants' => ['nullable', 'array', 'min:1'],
    //         'variants.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
    //         'variants.*.hax_color' => ['required', 'string', 'max:50'],

    //         // Loosened — we handle existence in code with logging
    //         'remove_variants' => ['nullable', 'array'],
    //         'remove_variants.*' => ['nullable', 'integer'],

    //         'combo_product_ids' => ['nullable', 'array'],
    //         'combo_product_ids.*' => ['integer', 'distinct', 'exists:products,id'],

    //         'remove_combo_product_ids' => ['nullable', 'array'],
    //         'remove_combo_product_ids.*' => ['integer', 'exists:products,id'],
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json(['errors' => $validator->errors()], 422);
    //     }

    //     // SDK comment #1: partner_product_ref is immutable on Ignite.
    //     if (
    //         $request->filled('product_code')
    //         && $request->input('product_code') !== $product->product_code
    //         && !empty($product->ignite_product_id)
    //     ) {
    //         return response()->json([
    //             'message' => 'Validation failed',
    //             'errors'  => [
    //                 'product_code' => [
    //                     'product_code cannot be changed once the product is synced to Ignite. Create a new product instead.',
    //                 ],
    //             ],
    //         ], 422);
    //     }

    //     DB::beginTransaction();
    //     try {
    //         $validated = $validator->validated();

    //         // Ignite product_id is assigned by Ignite — never persisted from user input.
    //         unset($validated['ignite_product_id']);

    //         // Determine effective product type (request value or existing DB value)
    //         $effectiveType = $validated['product_type'] ?? $product->product_type;

    //         // Force tax_category_id = null for combo type
    //         if ($effectiveType === 'combo') {
    //             $validated['tax_category_id'] = null;
    //         }

    //         $oldValues = [
    //             'product_id' => $product->id,
    //             'product_code' => $product->product_code,
    //             'partner_product_ref' => $product->partner_product_ref,
    //             'name' => $product->name,
    //             'slug' => $product->slug,
    //             'product_type' => $product->product_type,
    //             'brand_id' => $product->brand_id,
    //             'category_id' => $product->category_id,
    //             'distributor_combo_discount' => $product->distributor_combo_discount,
    //             'retail_combo_discount' => $product->retail_combo_discount,
    //             'tax_category_id' => $product->tax_category_id,
    //             'subcategory_id' => $product->subcategory_id,
    //             'ignite_product_id' => $product->ignite_product_id,
    //             'retail_mrp' => $product->retail_mrp,
    //             'retail_price' => $product->retail_price,
    //             'retail_discount_type' => $product->retail_discount_type,
    //             'distributor_mrp' => $product->distributor_mrp,
    //             'manufacturer' => $product->manufacturer,
    //             'marketed_by' => $product->marketed_by,
    //             'distributor_price' => $product->distributor_price,
    //             'distributor_discount_type' => $product->distributor_discount_type,
    //             'stock_quantity' => $product->stock_quantity,
    //             'initial_stock' => $product->initial_stock,
    //             'total_added_quantity' => $product->total_added_quantity,
    //             'manual_stock_adjustment' => $product->manual_stock_adjustment,
    //             'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
    //             'low_stock_threshold' => $product->low_stock_threshold,
    //             'shipping_charge' => $product->shipping_charge,
    //             'service_charge' => $product->service_charge,
    //             'commission_value' => $product->commission_value,
    //             'is_published' => $product->is_published,
    //             'is_trending' => $product->is_trending,
    //             'sale_type' => $product->sale_type,
    //             'description' => $product->description,
    //             'specification' => $product->specification,
    //             'hsn_code' => $product->hsn_code,
    //             'uom' => $product->uom,
    //             'combo_groups' => $this->decodeParentComboIds($product->parent_combo_id),
    //         ];

    //         /* MANUAL STOCK ADJUSTMENT */
    //         $adjustmentOld = null;
    //         $adjustmentNew = null;
    //         $adjustmentApplied = false;

    //         if (
    //             array_key_exists('manual_stock_adjustment', $validated)
    //             && $validated['manual_stock_adjustment'] !== null
    //             && (int) $validated['manual_stock_adjustment'] > 0
    //         ) {
    //             try {
    //                 [$adjustmentOld, $adjustmentNew] = $this->applyManualStockAdjustment(
    //                     $product,
    //                     (int) $validated['manual_stock_adjustment'],
    //                     $validated['manual_stock_adjustment_operation'] ?? 'subtract',
    //                     $validated['reason_for_stock_adjustment'] ?? null
    //                 );
    //                 $adjustmentApplied = true;
    //                 $product->refresh();
    //             } catch (\Exception $e) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => $e->getMessage(),
    //                     'errors'  => ['manual_stock_adjustment' => [$e->getMessage()]],
    //                 ], 422);
    //             }
    //         }

    //         /* PRODUCT DATA UPDATE */
    //         $productData = collect($validated)
    //             ->except([
    //                 'product_code',          // immutable after sync — see check above
    //                 'product_images',
    //                 'remove_images',
    //                 'variants',
    //                 'remove_variants',
    //                 'combo_product_ids',
    //                 'remove_combo_product_ids',
    //                 'total_added_quantity',
    //                 'manual_stock_adjustment',
    //                 'manual_stock_adjustment_operation',
    //                 'reason_for_stock_adjustment',
    //                 'parent_combo_id',
    //             ])
    //             ->toArray();

    //         // ============================================================
    //         //  FIX: Backfill partner_product_ref if missing (legacy products)
    //         // ============================================================
    //         if (empty($product->partner_product_ref) && !empty($product->product_code)) {
    //             $productData['partner_product_ref'] = $product->product_code;

    //             Log::info('[ignite][update] backfilling partner_product_ref', [
    //                 'product_id' => $product->id,
    //                 'product_code' => $product->product_code,
    //             ]);
    //         }
    //         // ============================================================

    //         if ($request->has('is_trending')) {
    //             $isTrending = $request->input('is_trending');
    //             if (
    //                 $isTrending === '0' || $isTrending === 0 ||
    //                 $isTrending === false || $isTrending === 'false'
    //             ) {
    //                 unset($productData['is_trending']);
    //             }
    //         }

    //         if (array_key_exists('is_published', $productData)) {
    //             $productData['is_published'] = filter_var($productData['is_published'], FILTER_VALIDATE_BOOLEAN);
    //         }
    //         if (array_key_exists('is_trending', $productData)) {
    //             $productData['is_trending'] = filter_var($productData['is_trending'], FILTER_VALIDATE_BOOLEAN);
    //         }
    //         if (array_key_exists('brand_id', $productData) && empty($productData['brand_id'])) {
    //             $productData['brand_id'] = 1;
    //         }

    //         if (array_key_exists('retail_mrp', $productData)) {
    //             $productData['retail_price'] = $this->calculatePrice(
    //                 $productData['retail_mrp'],
    //                 $productData['retail_discount_type'] ?? null,
    //                 $productData['retail_discount_value'] ?? null
    //             );
    //         }

    //         if (
    //             array_key_exists('distributor_mrp', $productData)
    //             && $productData['distributor_mrp'] !== null
    //             && $productData['distributor_mrp'] !== ''
    //         ) {
    //             $productData['distributor_price'] = $this->calculatePrice(
    //                 $productData['distributor_mrp'],
    //                 $productData['distributor_discount_type'] ?? null,
    //                 $productData['distributor_discount_value'] ?? null
    //             );
    //         } elseif (
    //             array_key_exists('distributor_mrp', $productData)
    //             && ($productData['distributor_mrp'] === null || $productData['distributor_mrp'] === '')
    //         ) {
    //             $productData['distributor_price'] = null;
    //             $productData['distributor_mrp'] = null;
    //             $productData['distributor_discount_type'] = null;
    //             $productData['distributor_discount_value'] = null;
    //         }

    //         if (
    //             array_key_exists('slug', $productData)
    //             || array_key_exists('name', $productData)
    //         ) {
    //             if (empty($productData['slug']) && array_key_exists('name', $productData)) {
    //                 $productData['slug'] = Str::slug($productData['name']);
    //             }
    //             if (
    //                 array_key_exists('slug', $productData)
    //                 && $productData['slug'] !== $product->slug
    //             ) {
    //                 $productData['slug'] = $this->generateUniqueSlug(
    //                     $productData['slug'],
    //                     $product->id
    //                 );
    //             }
    //         }

    //         /* FORCE tax_category_id = null for combo (even if not in request) */
    //         if ($effectiveType === 'combo') {
    //             $productData['tax_category_id'] = null;
    //         }

    //         /* When switching combo -> single, clear parent_combo_id */
    //         if ($effectiveType === 'single' && $product->product_type === 'combo') {
    //             $productData['parent_combo_id'] = [];
    //         }

    //         $oldProductStock = $product->stock_quantity;

    //         if (array_key_exists('stock_quantity', $validated)) {
    //             $newStock = (int) $validated['stock_quantity'];
    //             $oldStock = (int) $product->stock_quantity;
    //             $diff = $newStock - $oldStock;
    //             if ($diff > 0) {
    //                 $productData['total_added_quantity'] =
    //                     (int) $product->total_added_quantity + $diff;
    //             }
    //             $productData['stock_quantity'] = $newStock;
    //         }

    //         if (!empty($productData)) {
    //             $product->update($productData);
    //         }

    //         $this->handleProductImageUpdates($request, $product);

    //         // ============================================================
    //         // REMOVE VARIANTS — runs FIRST, force-delete
    //         // ============================================================
    //         $removedVariantIds = [];

    //         if (!empty($validated['remove_variants'])) {

    //             $idsToRemove = array_values(array_filter(
    //                 array_map('intval', $validated['remove_variants'])
    //             ));

    //             Log::info('[variants][remove] incoming', [
    //                 'parent_product_id' => $product->id,
    //                 'ids'               => $idsToRemove,
    //                 'before_count'      => ProductVariant::where('parent_product_id', $product->id)->count(),
    //             ]);

    //             // Try pivot id match first
    //             $pivotMatches = ProductVariant::where('parent_product_id', $product->id)
    //                 ->whereIn('id', $idsToRemove)
    //                 ->pluck('id')
    //                 ->toArray();

    //             $finalIdsToDelete = $pivotMatches;

    //             // Fallback: treat as product_id
    //             if (empty($pivotMatches)) {
    //                 $fallbackMatches = ProductVariant::where('parent_product_id', $product->id)
    //                     ->whereIn('product_id', $idsToRemove)
    //                     ->pluck('id')
    //                     ->toArray();

    //                 if (!empty($fallbackMatches)) {
    //                     $finalIdsToDelete = $fallbackMatches;
    //                     Log::info('[variants][remove] fallback to product_id match', [
    //                         'parent_product_id' => $product->id,
    //                         'received_ids'      => $idsToRemove,
    //                         'matched_pivot_ids' => $fallbackMatches,
    //                     ]);
    //                 }
    //             }

    //             if (!empty($finalIdsToDelete)) {
    //                 $deletedCount = ProductVariant::where('parent_product_id', $product->id)
    //                     ->whereIn('id', $finalIdsToDelete)
    //                     ->forceDelete();

    //                 $removedVariantIds = $finalIdsToDelete;

    //                 Log::info('[variants][remove] deleted', [
    //                     'parent_product_id' => $product->id,
    //                     'ids'               => $finalIdsToDelete,
    //                     'deleted_count'     => $deletedCount,
    //                 ]);
    //             } else {
    //                 Log::warning('[variants][remove] NO MATCH', [
    //                     'parent_product_id' => $product->id,
    //                     'received_ids'      => $idsToRemove,
    //                 ]);
    //             }
    //         }

    //         // ============================================================
    //         // ADD VARIANTS — skip removed ones, re-query fresh state
    //         // ============================================================
    //         $variantDetails = [];

    //         if (!empty($validated['variants'])) {

    //             $invalidProductIds = collect($validated['variants'])
    //                 ->pluck('product_id')
    //                 ->filter(fn($pid) => (int) $pid === (int) $product->id)
    //                 ->values()->all();

    //             if (!empty($invalidProductIds)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['variants' => ['A product cannot be attached as a variant to itself.']],
    //                 ], 422);
    //             }

    //             $existingProductIds = ProductVariant::where('parent_product_id', $product->id)
    //                 ->pluck('product_id')
    //                 ->map(fn($v) => (int) $v)
    //                 ->all();

    //             foreach ($validated['variants'] as $variantRow) {

    //                 // Skip if just removed
    //                 if (in_array((int) $variantRow['product_id'], $removedVariantIds, true)) {
    //                     continue;
    //                 }

    //                 // Skip if already exists
    //                 if (in_array((int) $variantRow['product_id'], $existingProductIds, true)) {
    //                     continue;
    //                 }

    //                 $variant = ProductVariant::create([
    //                     'parent_product_id' => $product->id,
    //                     'product_id'        => $variantRow['product_id'],
    //                     'hax_color'         => $variantRow['hax_color'],
    //                 ]);

    //                 $variantDetails[] = [
    //                     'id'                => $variant->id,
    //                     'parent_product_id' => $variant->parent_product_id,
    //                     'product_id'        => $variant->product_id,
    //                     'hax_color'         => $variant->hax_color,
    //                 ];
    //             }
    //         }

    //         /* COMBO GROUPS — REMOVE */
    //         $removedComboIds = [];

    //         if (!empty($validated['remove_combo_product_ids'])) {
    //             $removeIds = array_values(array_map('intval', $validated['remove_combo_product_ids']));

    //             $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
    //             $parentGroupsAfter  = $this->removeIdsFromComboGroups($parentGroupsBefore, $removeIds);

    //             if ($parentGroupsBefore !== $parentGroupsAfter) {
    //                 $product->parent_combo_id = $parentGroupsAfter;
    //                 $product->save();
    //                 $removedComboIds = $removeIds;
    //             }

    //             Log::info('[combo][update] REMOVED ids from groups', [
    //                 'parent_product_id'    => $product->id,
    //                 'removed'              => $removedComboIds,
    //                 'parent_groups_before' => $parentGroupsBefore,
    //                 'parent_groups_after'  => $parentGroupsAfter,
    //             ]);
    //         }

    //         /* COMBO GROUPS — ADD (as a NEW group) */
    //         $addedComboIds = [];

    //         if (!empty($validated['combo_product_ids'])) {
    //             $comboIds = array_values(array_map('intval', $validated['combo_product_ids']));

    //             if (in_array((int) $product->id, $comboIds, true)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['combo_product_ids' => ['A product cannot be added as a combo child to itself.']],
    //                 ], 422);
    //             }

    //             $children = Product::whereIn('id', $comboIds)
    //                 ->whereNull('deleted_at')
    //                 ->lockForUpdate()
    //                 ->get();

    //             if ($children->count() !== count($comboIds)) {
    //                 DB::rollBack();
    //                 return response()->json([
    //                     'message' => 'Validation failed',
    //                     'errors'  => ['combo_product_ids' => ['One or more combo products are unavailable.']],
    //                 ], 422);
    //             }

    //             $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
    //             $parentGroupsAfter  = $this->mergeComboGroups($parentGroupsBefore, [$comboIds]);

    //             if ($parentGroupsBefore !== $parentGroupsAfter) {
    //                 $product->parent_combo_id = $parentGroupsAfter;
    //                 $product->save();
    //                 $addedComboIds = $comboIds;
    //             }

    //             Log::info('[combo][update] ADDED new group', [
    //                 'parent_product_id'    => $product->id,
    //                 'group'                => $comboIds,
    //                 'parent_groups_before' => $parentGroupsBefore,
    //                 'parent_groups_after'  => $parentGroupsAfter,
    //             ]);
    //         }

    //         /* BACK IN STOCK */
    //         if (array_key_exists('stock_quantity', $validated)) {
    //             if ($oldProductStock == 0 && $product->stock_quantity > 0) {
    //                 $this->sendBackInStockNotifications($product->id, null);
    //             }
    //         }

    //         DB::commit();

    //         $product->load(['category', 'taxCategory', 'images']);
    //         $product->refresh();

    //         // ============================================================
    //         // IGNITE SYNC — product record + catalog pricing
    //         // Runs OUTSIDE the DB transaction.
    //         // ============================================================
    //         Log::info('[ignite][update] starting sync', [
    //             'product_id'         => $product->id,
    //             'product_code'       => $product->product_code,
    //             'partner_product_ref' => $product->partner_product_ref,
    //             'ignite_product_id'  => $product->ignite_product_id,
    //         ]);

    //         $igniteSync = $this->igniteProduct->syncProduct($product);

    //         Log::info('[ignite][update] sync result', [
    //             'product_id'   => $product->id,
    //             'product_code' => $product->product_code,
    //             'ignite_sync'  => $igniteSync,
    //         ]);
    //         // ============================================================

    //         $finalParentGroups  = $this->decodeParentComboIds($product->parent_combo_id);
    //         $finalComboChildIds = collect($finalParentGroups)
    //             ->flatten()->unique()->map(fn($v) => (int) $v)->values()->all();

    //         $newValues = [
    //             'product_id' => $product->id,
    //             'product_code' => $product->product_code,
    //             'partner_product_ref' => $product->partner_product_ref,
    //             'name' => $product->name,
    //             'slug' => $product->slug,
    //             'product_type' => $product->product_type,
    //             'brand_id' => $product->brand_id,
    //             'category_id' => $product->category_id,
    //             'category_name' => $product->category?->name,
    //             'tax_category_id' => $product->tax_category_id,
    //             'subcategory_id' => $product->subcategory_id,
    //             'ignite_product_id' => $product->ignite_product_id,
    //             'retail_mrp' => $product->retail_mrp,
    //             'retail_price' => $product->retail_price,
    //             'retail_discount_type' => $product->retail_discount_type,
    //             'manufacturer' => $product->manufacturer,
    //             'marketed_by' => $product->marketed_by,
    //             'distributor_mrp' => $product->distributor_mrp,
    //             'distributor_price' => $product->distributor_price,
    //             'distributor_combo_discount' => $product->distributor_combo_discount,
    //             'retail_combo_discount' => $product->retail_combo_discount,
    //             'distributor_discount_type' => $product->distributor_discount_type,
    //             'stock_quantity' => $product->stock_quantity,
    //             'service_charge' => $product->service_charge,
    //             'initial_stock' => $product->initial_stock,
    //             'total_added_quantity' => $product->total_added_quantity,
    //             'manual_stock_adjustment' => $product->manual_stock_adjustment,
    //             'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
    //             'low_stock_threshold' => $product->low_stock_threshold,
    //             'shipping_charge' => $product->shipping_charge,
    //             'commission_value' => $product->commission_value,
    //             'is_published' => $product->is_published,
    //             'is_trending' => $product->is_trending,
    //             'trending_sort_order' => $product->trending_sort_order,
    //             'sale_type' => $product->sale_type,
    //             'description' => $product->description,
    //             'specification' => $product->specification,
    //             'hsn_code' => $product->hsn_code,
    //             'uom' => $product->uom,
    //             'has_variants' => !empty($variantDetails),
    //             'variants_count' => count($variantDetails),
    //             'variants' => $variantDetails,
    //             'removed_variants' => $removedVariantIds,
    //             'combo_groups' => $finalParentGroups,
    //             'combo_products' => [
    //                 'groups'  => $finalParentGroups,
    //                 'current' => $finalComboChildIds,
    //                 'added'   => $addedComboIds,
    //                 'removed' => $removedComboIds,
    //             ],
    //             'manual_stock_adjustment_applied'   => $adjustmentApplied,
    //             'manual_stock_adjustment_old'       => $adjustmentOld,
    //             'manual_stock_adjustment_new'       => $adjustmentNew,
    //             'manual_stock_adjustment_operation' => $validated['manual_stock_adjustment_operation'] ?? null,
    //             'ignite_sync'                       => $igniteSync,
    //             'updated_by' => $this->getAdminId(),
    //             'updated_at' => now()->toDateTimeString(),
    //         ];

    //         $this->logAudit('product_update', 'catalogue', $oldValues, $newValues);

    //         $response = $this->formatProduct($product);
    //         if (is_array($response)) {
    //             $response['combo_debug'] = [
    //                 'parent_product_id' => $product->id,
    //                 'requested_add'     => $validated['combo_product_ids'] ?? [],
    //                 'requested_remove'  => $validated['remove_combo_product_ids'] ?? [],
    //                 'added'             => $addedComboIds,
    //                 'removed'           => $removedComboIds,
    //                 'parent_groups'     => $finalParentGroups,
    //                 'current_children'  => $finalComboChildIds,
    //             ];
    //             $response['removed_variants'] = $removedVariantIds;
    //             $response['ignite_sync'] = $igniteSync;
    //         }

    //         return response()->json($response);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         Log::error('Failed to update product:', [
    //             'error' => $e->getMessage(),
    //             'trace' => $e->getTraceAsString(),
    //         ]);
    //         return response()->json([
    //             'message' => 'Failed to update product',
    //             'error'   => $e->getMessage(),
    //         ], 500);
    //     }
    // }

    public function update(Request $request, $id)
    {
        $product = Product::where('id', $id)->first();
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 422);
        }

        $validator = Validator::make($request->all(), [
            'product_code' => ['sometimes', 'required', 'string', 'max:255'],
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', Rule::unique('products')->ignore($product->id)],
            'description' => ['nullable', 'string'],
            'specification' => ['nullable', 'string'],
            'brand_id' => ['nullable'],
            'service_charge' => ['nullable'],
            'hsn_code' => ['nullable', 'string', 'max:50'],
            'uom' => ['nullable', 'string', 'max:50'],
            'category_id' => ['sometimes', 'required', 'exists:categories,id'],
            'retail_combo_discount' => ['nullable'],
            'distributor_combo_discount' => ['nullable'],
            'product_type' => ['sometimes', 'required', 'string', 'in:single,combo'],
            'tax_category_id' => [
                'nullable',
                'exists:tax_categories,id',
                Rule::requiredIf(fn() => $request->input('product_type', $product->product_type) === 'single'),
            ],

            'subcategory_id' => ['nullable', 'exists:subcategories,id'],

            'retail_mrp' => ['sometimes', 'required', 'numeric', 'min:0'],
            'retail_discount_type' => ['nullable', 'in:percentage,fixed'],
            // 'retail_discount_value' => ['nullable', 'numeric', 'min:0'],
            'marketed_by' => ['nullable'],
            'manufacturer' => ['nullable'],

            'distributor_mrp' => ['nullable', 'numeric', 'min:0'],
            'distributor_discount_type' => ['nullable', 'in:percentage,fixed'],
            // 'distributor_discount_value' => ['nullable', 'numeric', 'min:0'],

            'stock_quantity' => ['nullable', 'integer', 'min:0'],
            'total_added_quantity' => ['nullable', 'integer', 'min:0'],
            'low_stock_threshold' => ['nullable', 'integer', 'min:0'],
            'shipping_charge' => ['nullable', 'min:0'],
            'commission_value' => ['nullable', 'min:0'],
            'green_coin' => ['nullable', 'numeric', 'min:0'],
            'blue_coin'  => ['nullable', 'numeric', 'min:0'],

            'manual_stock_adjustment' => ['nullable', 'integer', 'min:0'],
            'manual_stock_adjustment_operation' => ['nullable', 'in:add,subtract', 'required_with:manual_stock_adjustment'],
            'reason_for_stock_adjustment' => ['nullable', 'string', 'max:2000'],

            'is_published' => ['sometimes', 'boolean'],
            'is_trending' => ['sometimes', 'boolean'],
            'trending_sort_order' => ['nullable', 'integer', 'min:0'],
            'sale_type' => ['nullable', 'string', 'in:today_best,limited'],

            'product_images' => ['nullable', 'array'],
            'product_images.*.image' => ['nullable', 'mimes:jpg,jpeg,png,webp,avif'],
            'product_images.*.sort_order' => ['nullable', 'integer'],
            'product_images.*.is_primary' => ['nullable', 'boolean'],

            'remove_images' => ['nullable', 'array'],
            'remove_images.*' => ['exists:product_images,id'],

            'variants' => ['nullable', 'array', 'min:1'],
            'variants.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'],
            'variants.*.hax_color' => ['required', 'string', 'max:50'],

            // Loosened — we handle existence in code with logging
            'remove_variants' => ['nullable', 'array'],
            'remove_variants.*' => ['nullable', 'integer'],

            'combo_product_ids' => ['nullable', 'array'],
            'combo_product_ids.*' => ['integer', 'distinct', 'exists:products,id'],

            'remove_combo_product_ids' => ['nullable', 'array'],
            'remove_combo_product_ids.*' => ['integer', 'exists:products,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        // SDK comment #1: partner_product_ref is immutable on Ignite.
        if (
            $request->filled('product_code')
            && $request->input('product_code') !== $product->product_code
            && !empty($product->ignite_product_id)
        ) {
            return response()->json([
                'message' => 'Validation failed',
                'errors'  => [
                    'product_code' => [
                        'product_code cannot be changed once the product is synced to Ignite. Create a new product instead.',
                    ],
                ],
            ], 422);
        }

        DB::beginTransaction();
        try {
            $validated = $validator->validated();

            // Ignite product_id is assigned by Ignite — never persisted from user input.
            unset($validated['ignite_product_id']);

            // Determine effective product type (request value or existing DB value)
            $effectiveType = $validated['product_type'] ?? $product->product_type;

            // Force tax_category_id = null for combo type
            if ($effectiveType === 'combo') {
                $validated['tax_category_id'] = null;
            }

            // Snapshot the persisted Ignite fields before any local changes.
            $oldIgniteSnapshot = $this->igniteProduct->getSyncSnapshot($product);

            $oldValues = [
                'product_id' => $product->id,
                'product_code' => $product->product_code,
                'partner_product_ref' => $product->partner_product_ref,
                'name' => $product->name,
                'slug' => $product->slug,
                'product_type' => $product->product_type,
                'brand_id' => $product->brand_id,
                'category_id' => $product->category_id,
                'distributor_combo_discount' => $product->distributor_combo_discount,
                'retail_combo_discount' => $product->retail_combo_discount,
                'tax_category_id' => $product->tax_category_id,
                'subcategory_id' => $product->subcategory_id,
                'ignite_product_id' => $product->ignite_product_id,
                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price,
                'retail_discount_type' => $product->retail_discount_type,
                'distributor_mrp' => $product->distributor_mrp,
                'manufacturer' => $product->manufacturer,
                'marketed_by' => $product->marketed_by,
                'distributor_price' => $product->distributor_price,
                'distributor_discount_type' => $product->distributor_discount_type,
                'stock_quantity' => $product->stock_quantity,
                'initial_stock' => $product->initial_stock,
                'total_added_quantity' => $product->total_added_quantity,
                'manual_stock_adjustment' => $product->manual_stock_adjustment,
                'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
                'low_stock_threshold' => $product->low_stock_threshold,
                'shipping_charge' => $product->shipping_charge,
                'service_charge' => $product->service_charge,
                'commission_value' => $product->commission_value,
                'is_published' => $product->is_published,
                'is_trending' => $product->is_trending,
                'sale_type' => $product->sale_type,
                'description' => $product->description,
                'specification' => $product->specification,
                'hsn_code' => $product->hsn_code,
                'uom' => $product->uom,
                'combo_groups' => $this->decodeParentComboIds($product->parent_combo_id),
            ];

            /* MANUAL STOCK ADJUSTMENT */
            $adjustmentOld = null;
            $adjustmentNew = null;
            $adjustmentApplied = false;

            if (
                array_key_exists('manual_stock_adjustment', $validated)
                && $validated['manual_stock_adjustment'] !== null
                && (int) $validated['manual_stock_adjustment'] > 0
            ) {
                try {
                    [$adjustmentOld, $adjustmentNew] = $this->applyManualStockAdjustment(
                        $product,
                        (int) $validated['manual_stock_adjustment'],
                        $validated['manual_stock_adjustment_operation'] ?? 'subtract',
                        $validated['reason_for_stock_adjustment'] ?? null
                    );
                    $adjustmentApplied = true;
                    $product->refresh();
                } catch (\Exception $e) {
                    DB::rollBack();
                    return response()->json([
                        'message' => $e->getMessage(),
                        'errors'  => ['manual_stock_adjustment' => [$e->getMessage()]],
                    ], 422);
                }
            }

            /* PRODUCT DATA UPDATE */
            $productData = collect($validated)
                ->except([
                    'product_code',          // immutable after sync — see check above
                    'product_images',
                    'remove_images',
                    'variants',
                    'remove_variants',
                    'combo_product_ids',
                    'remove_combo_product_ids',
                    'total_added_quantity',
                    'manual_stock_adjustment',
                    'manual_stock_adjustment_operation',
                    'reason_for_stock_adjustment',
                    'parent_combo_id',
                ])
                ->toArray();

            // ============================================================
            //  FIX: Backfill partner_product_ref if missing (legacy products)
            // ============================================================
            if (empty($product->partner_product_ref) && !empty($product->product_code)) {
                $productData['partner_product_ref'] = $product->product_code;

                Log::info('[ignite][update] backfilling partner_product_ref', [
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                ]);
            }
            // ============================================================

            if ($request->has('is_trending')) {
                $isTrending = $request->input('is_trending');
                if (
                    $isTrending === '0' || $isTrending === 0 ||
                    $isTrending === false || $isTrending === 'false'
                ) {
                    unset($productData['is_trending']);
                }
            }

            if (array_key_exists('is_published', $productData)) {
                $productData['is_published'] = filter_var($productData['is_published'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('is_trending', $productData)) {
                $productData['is_trending'] = filter_var($productData['is_trending'], FILTER_VALIDATE_BOOLEAN);
            }
            if (array_key_exists('brand_id', $productData) && empty($productData['brand_id'])) {
                $productData['brand_id'] = 1;
            }

            // The image editor can resubmit the whole product form.
            // Preserve stored prices when the pricing inputs are unchanged.
            $retailPricingChanged = array_key_exists('retail_mrp', $productData)
                && (
                    $product->retail_mrp === null
                    || (float) $productData['retail_mrp'] !== (float) $product->retail_mrp
                    || (array_key_exists('retail_discount_type', $productData)
                        && $productData['retail_discount_type'] !== $product->retail_discount_type)
                );

            $distributorPricingChanged = array_key_exists('distributor_mrp', $productData)
                && (
                    $product->distributor_mrp === null
                    || (float) $productData['distributor_mrp'] !== (float) $product->distributor_mrp
                    || (array_key_exists('distributor_discount_type', $productData)
                        && $productData['distributor_discount_type'] !== $product->distributor_discount_type)
                );

            if ($retailPricingChanged) {
                $productData['retail_price'] = $this->calculatePrice(
                    $productData['retail_mrp'],
                    $productData['retail_discount_type'] ?? null,
                    $productData['retail_discount_value'] ?? null
                );
            }

            if (
                $distributorPricingChanged
                && $productData['distributor_mrp'] !== null
                && $productData['distributor_mrp'] !== ''
            ) {
                $productData['distributor_price'] = $this->calculatePrice(
                    $productData['distributor_mrp'],
                    $productData['distributor_discount_type'] ?? null,
                    $productData['distributor_discount_value'] ?? null
                );
            } elseif (
                array_key_exists('distributor_mrp', $productData)
                && ($productData['distributor_mrp'] === null || $productData['distributor_mrp'] === '')
                && $product->distributor_mrp !== null
            ) {
                $productData['distributor_price'] = null;
                $productData['distributor_mrp'] = null;
                $productData['distributor_discount_type'] = null;
                $productData['distributor_discount_value'] = null;
            }

            if (
                array_key_exists('slug', $productData)
                || array_key_exists('name', $productData)
            ) {
                if (empty($productData['slug']) && array_key_exists('name', $productData)) {
                    $productData['slug'] = Str::slug($productData['name']);
                }
                if (
                    array_key_exists('slug', $productData)
                    && $productData['slug'] !== $product->slug
                ) {
                    $productData['slug'] = $this->generateUniqueSlug(
                        $productData['slug'],
                        $product->id
                    );
                }
            }

            /* FORCE tax_category_id = null for combo (even if not in request) */
            if ($effectiveType === 'combo') {
                $productData['tax_category_id'] = null;
            }

            /* When switching combo -> single, clear parent_combo_id */
            if ($effectiveType === 'single' && $product->product_type === 'combo') {
                $productData['parent_combo_id'] = [];
            }

            $oldProductStock = $product->stock_quantity;

            if (array_key_exists('stock_quantity', $validated)) {
                $newStock = (int) $validated['stock_quantity'];
                $oldStock = (int) $product->stock_quantity;
                $diff = $newStock - $oldStock;
                if ($diff > 0) {
                    $productData['total_added_quantity'] =
                        (int) $product->total_added_quantity + $diff;
                }
                $productData['stock_quantity'] = $newStock;
            }

            if (!empty($productData)) {
                $product->update($productData);
            }

            $this->handleProductImageUpdates($request, $product);

            // ============================================================
            // REMOVE VARIANTS — runs FIRST, force-delete
            // ============================================================
            $removedVariantIds = [];

            if (!empty($validated['remove_variants'])) {

                $idsToRemove = array_values(array_filter(
                    array_map('intval', $validated['remove_variants'])
                ));

                Log::info('[variants][remove] incoming', [
                    'parent_product_id' => $product->id,
                    'ids'               => $idsToRemove,
                    'before_count'      => ProductVariant::where('parent_product_id', $product->id)->count(),
                ]);

                // Try pivot id match first
                $pivotMatches = ProductVariant::where('parent_product_id', $product->id)
                    ->whereIn('id', $idsToRemove)
                    ->pluck('id')
                    ->toArray();

                $finalIdsToDelete = $pivotMatches;

                // Fallback: treat as product_id
                if (empty($pivotMatches)) {
                    $fallbackMatches = ProductVariant::where('parent_product_id', $product->id)
                        ->whereIn('product_id', $idsToRemove)
                        ->pluck('id')
                        ->toArray();

                    if (!empty($fallbackMatches)) {
                        $finalIdsToDelete = $fallbackMatches;
                        Log::info('[variants][remove] fallback to product_id match', [
                            'parent_product_id' => $product->id,
                            'received_ids'      => $idsToRemove,
                            'matched_pivot_ids' => $fallbackMatches,
                        ]);
                    }
                }

                if (!empty($finalIdsToDelete)) {
                    $deletedCount = ProductVariant::where('parent_product_id', $product->id)
                        ->whereIn('id', $finalIdsToDelete)
                        ->forceDelete();

                    $removedVariantIds = $finalIdsToDelete;

                    Log::info('[variants][remove] deleted', [
                        'parent_product_id' => $product->id,
                        'ids'               => $finalIdsToDelete,
                        'deleted_count'     => $deletedCount,
                    ]);
                } else {
                    Log::warning('[variants][remove] NO MATCH', [
                        'parent_product_id' => $product->id,
                        'received_ids'      => $idsToRemove,
                    ]);
                }
            }

            // ============================================================
            // ADD VARIANTS — skip removed ones, re-query fresh state
            // ============================================================
            $variantDetails = [];

            if (!empty($validated['variants'])) {

                $invalidProductIds = collect($validated['variants'])
                    ->pluck('product_id')
                    ->filter(fn($pid) => (int) $pid === (int) $product->id)
                    ->values()->all();

                if (!empty($invalidProductIds)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['variants' => ['A product cannot be attached as a variant to itself.']],
                    ], 422);
                }

                $existingProductIds = ProductVariant::where('parent_product_id', $product->id)
                    ->pluck('product_id')
                    ->map(fn($v) => (int) $v)
                    ->all();

                foreach ($validated['variants'] as $variantRow) {

                    // Skip if just removed
                    if (in_array((int) $variantRow['product_id'], $removedVariantIds, true)) {
                        continue;
                    }

                    // Skip if already exists
                    if (in_array((int) $variantRow['product_id'], $existingProductIds, true)) {
                        continue;
                    }

                    $variant = ProductVariant::create([
                        'parent_product_id' => $product->id,
                        'product_id'        => $variantRow['product_id'],
                        'hax_color'         => $variantRow['hax_color'],
                    ]);

                    $variantDetails[] = [
                        'id'                => $variant->id,
                        'parent_product_id' => $variant->parent_product_id,
                        'product_id'        => $variant->product_id,
                        'hax_color'         => $variant->hax_color,
                    ];
                }
            }

            /* COMBO GROUPS — REMOVE */
            $removedComboIds = [];

            if (!empty($validated['remove_combo_product_ids'])) {
                $removeIds = array_values(array_map('intval', $validated['remove_combo_product_ids']));

                $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
                $parentGroupsAfter  = $this->removeIdsFromComboGroups($parentGroupsBefore, $removeIds);

                if ($parentGroupsBefore !== $parentGroupsAfter) {
                    $product->parent_combo_id = $parentGroupsAfter;
                    $product->save();
                    $removedComboIds = $removeIds;
                }

                Log::info('[combo][update] REMOVED ids from groups', [
                    'parent_product_id'    => $product->id,
                    'removed'              => $removedComboIds,
                    'parent_groups_before' => $parentGroupsBefore,
                    'parent_groups_after'  => $parentGroupsAfter,
                ]);
            }

            /* COMBO GROUPS — ADD (as a NEW group) */
            $addedComboIds = [];

            if (!empty($validated['combo_product_ids'])) {
                $comboIds = array_values(array_map('intval', $validated['combo_product_ids']));

                if (in_array((int) $product->id, $comboIds, true)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['combo_product_ids' => ['A product cannot be added as a combo child to itself.']],
                    ], 422);
                }

                $children = Product::whereIn('id', $comboIds)
                    ->whereNull('deleted_at')
                    ->lockForUpdate()
                    ->get();

                if ($children->count() !== count($comboIds)) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Validation failed',
                        'errors'  => ['combo_product_ids' => ['One or more combo products are unavailable.']],
                    ], 422);
                }

                $parentGroupsBefore = $this->decodeParentComboIds($product->parent_combo_id);
                $parentGroupsAfter  = $this->mergeComboGroups($parentGroupsBefore, [$comboIds]);

                if ($parentGroupsBefore !== $parentGroupsAfter) {
                    $product->parent_combo_id = $parentGroupsAfter;
                    $product->save();
                    $addedComboIds = $comboIds;
                }

                Log::info('[combo][update] ADDED new group', [
                    'parent_product_id'    => $product->id,
                    'group'                => $comboIds,
                    'parent_groups_before' => $parentGroupsBefore,
                    'parent_groups_after'  => $parentGroupsAfter,
                ]);
            }

            /* BACK IN STOCK */
            if (array_key_exists('stock_quantity', $validated)) {
                if ($oldProductStock == 0 && $product->stock_quantity > 0) {
                    $this->sendBackInStockNotifications($product->id, null);
                }
            }

            // Read the final persisted values before committing this update.
            $product->refresh();
            $newIgniteSnapshot = $this->igniteProduct->getSyncSnapshot($product);

            $changedProductFields = [];
            $changedCatalogFields = [];

            foreach ($newIgniteSnapshot['product'] as $field => $value) {
                if ($value !== $oldIgniteSnapshot['product'][$field]) {
                    $changedProductFields[] = $field;
                }
            }

            foreach ($newIgniteSnapshot['catalog'] as $field => $value) {
                if ($value !== $oldIgniteSnapshot['catalog'][$field]) {
                    $changedCatalogFields[] = $field;
                }
            }

            DB::commit();

            $product->load(['category', 'taxCategory', 'images']);

            // IGNITE SYNC — only the changed payload group; outside transaction.
            $shouldSyncProduct = !empty($changedProductFields);
            $shouldSyncCatalog = !empty($changedCatalogFields);

            $igniteSync = [
                'product' => 'skipped',
                'catalog' => 'skipped',
                'catalog_request_id' => null,
            ];

            if ($shouldSyncProduct || $shouldSyncCatalog) {
                Log::info('[ignite][update] starting sync', [
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'partner_product_ref' => $product->partner_product_ref,
                    'ignite_product_id' => $product->ignite_product_id,
                    'changed_product_fields' => $changedProductFields,
                    'changed_catalog_fields' => $changedCatalogFields,
                ]);

                $igniteSync = $this->igniteProduct->syncProduct(
                    $product,
                    $shouldSyncProduct,
                    $shouldSyncCatalog
                );

                Log::info('[ignite][update] sync result', [
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'ignite_sync' => $igniteSync,
                ]);
            } else {
                Log::info('[ignite][update] sync skipped', [
                    'product_id' => $product->id,
                    'product_code' => $product->product_code,
                    'reason' => 'No Ignite-related values changed.',
                ]);
            }

            $finalParentGroups  = $this->decodeParentComboIds($product->parent_combo_id);
            $finalComboChildIds = collect($finalParentGroups)
                ->flatten()->unique()->map(fn($v) => (int) $v)->values()->all();

            $newValues = [
                'product_id' => $product->id,
                'product_code' => $product->product_code,
                'partner_product_ref' => $product->partner_product_ref,
                'name' => $product->name,
                'slug' => $product->slug,
                'product_type' => $product->product_type,
                'brand_id' => $product->brand_id,
                'category_id' => $product->category_id,
                'category_name' => $product->category?->name,
                'tax_category_id' => $product->tax_category_id,
                'subcategory_id' => $product->subcategory_id,
                'ignite_product_id' => $product->ignite_product_id,
                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price,
                'retail_discount_type' => $product->retail_discount_type,
                'manufacturer' => $product->manufacturer,
                'marketed_by' => $product->marketed_by,
                'distributor_mrp' => $product->distributor_mrp,
                'distributor_price' => $product->distributor_price,
                'distributor_combo_discount' => $product->distributor_combo_discount,
                'retail_combo_discount' => $product->retail_combo_discount,
                'distributor_discount_type' => $product->distributor_discount_type,
                'stock_quantity' => $product->stock_quantity,
                'service_charge' => $product->service_charge,
                'initial_stock' => $product->initial_stock,
                'total_added_quantity' => $product->total_added_quantity,
                'manual_stock_adjustment' => $product->manual_stock_adjustment,
                'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
                'low_stock_threshold' => $product->low_stock_threshold,
                'shipping_charge' => $product->shipping_charge,
                'commission_value' => $product->commission_value,
                'is_published' => $product->is_published,
                'is_trending' => $product->is_trending,
                'trending_sort_order' => $product->trending_sort_order,
                'sale_type' => $product->sale_type,
                'description' => $product->description,
                'specification' => $product->specification,
                'hsn_code' => $product->hsn_code,
                'uom' => $product->uom,
                'has_variants' => !empty($variantDetails),
                'variants_count' => count($variantDetails),
                'variants' => $variantDetails,
                'removed_variants' => $removedVariantIds,
                'combo_groups' => $finalParentGroups,
                'combo_products' => [
                    'groups'  => $finalParentGroups,
                    'current' => $finalComboChildIds,
                    'added'   => $addedComboIds,
                    'removed' => $removedComboIds,
                ],
                'manual_stock_adjustment_applied'   => $adjustmentApplied,
                'manual_stock_adjustment_old'       => $adjustmentOld,
                'manual_stock_adjustment_new'       => $adjustmentNew,
                'manual_stock_adjustment_operation' => $validated['manual_stock_adjustment_operation'] ?? null,
                'ignite_sync'                       => $igniteSync,
                'updated_by' => $this->getAdminId(),
                'updated_at' => now()->toDateTimeString(),
            ];

            $this->logAudit('product_update', 'catalogue', $oldValues, $newValues);

            $response = $this->formatProduct($product);
            if (is_array($response)) {
                $response['combo_debug'] = [
                    'parent_product_id' => $product->id,
                    'requested_add'     => $validated['combo_product_ids'] ?? [],
                    'requested_remove'  => $validated['remove_combo_product_ids'] ?? [],
                    'added'             => $addedComboIds,
                    'removed'           => $removedComboIds,
                    'parent_groups'     => $finalParentGroups,
                    'current_children'  => $finalComboChildIds,
                ];
                $response['removed_variants'] = $removedVariantIds;
                $response['ignite_sync'] = $igniteSync;
            }

            return response()->json($response);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to update product:', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'message' => 'Failed to update product',
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    private function handleVariantUpdates(Product $product, Request $request, array $validated): int
    {
        $totalStock = 0;
        $variants = $validated['variants'] ?? [];

        // Get uploaded files from request
        $allFiles = $request->allFiles();

        foreach ($variants as $index => $variantData) {

            /*
            |--------------------------------------------------------------------------
            | Get Existing Variant
            |--------------------------------------------------------------------------
            */

            $variantId = $variantData['id'] ?? null;

            if ($variantId) {
                $variant = ProductVariant::where('id', $variantId)
                    ->where('product_id', $product->id)
                    ->first();

                if (!$variant) {
                    continue;
                }
            } else {
                /*
                |--------------------------------------------------------------------------
                | Create New Variant
                |--------------------------------------------------------------------------
                */
                $variant = new ProductVariant();
                $variant->product_id = $product->id;
            }

            /*
            |--------------------------------------------------------------------------
            | Basic Fields
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('sku', $variantData)) {
                $variant->sku = $variantData['sku'];
            }

            if (array_key_exists('attributes', $variantData)) {
                $attributes = $variantData['attributes'];
                if (is_string($attributes)) {
                    $attributes = json_decode($attributes, true);
                }
                $variant->attributes = $attributes;
            }

            /*
            |--------------------------------------------------------------------------
            | RETAIL MRP
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('retail_mrp', $variantData)) {
                $variant->retail_mrp = $variantData['retail_mrp'];
                $variant->retail_discount_type = $variantData['retail_discount_type'] ?? null;
                $variant->retail_discount_value = $variantData['retail_discount_value'] ?? null;

                if ($variant->retail_mrp !== null) {
                    $variant->retail_price = $this->calculatePrice(
                        $variant->retail_mrp,
                        $variant->retail_discount_type,
                        $variant->retail_discount_value
                    );
                } else {
                    $variant->retail_price = null;
                }
            } elseif (!$variant->exists) {
                $variant->retail_mrp = null;
                $variant->retail_price = null;
                $variant->retail_discount_type = null;
                $variant->retail_discount_value = null;
            }

            /*
            |--------------------------------------------------------------------------
            | Retail Discount Fields
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('retail_discount_type', $variantData)) {
                $variant->retail_discount_type = $variantData['retail_discount_type'];
            }

            if (array_key_exists('retail_discount_value', $variantData)) {
                $variant->retail_discount_value = $variantData['retail_discount_value'];
            }

            /*
            |--------------------------------------------------------------------------
            | Recalculate Retail Price
            |--------------------------------------------------------------------------
            */

            if (
                $variant->retail_mrp !== null &&
                (
                    array_key_exists('retail_discount_type', $variantData) ||
                    array_key_exists('retail_discount_value', $variantData) ||
                    array_key_exists('retail_mrp', $variantData)
                )
            ) {
                $variant->retail_price = $this->calculatePrice(
                    $variant->retail_mrp,
                    $variant->retail_discount_type,
                    $variant->retail_discount_value
                );
            }

            /*
            |--------------------------------------------------------------------------
            | DISTRIBUTOR MRP
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('distributor_mrp', $variantData)) {
                $distributorMrp = $variantData['distributor_mrp'];

                if ($distributorMrp !== null && $distributorMrp !== '') {
                    $variant->distributor_mrp = $distributorMrp;

                    if (array_key_exists('distributor_discount_type', $variantData)) {
                        $variant->distributor_discount_type = $variantData['distributor_discount_type'];
                    }

                    if (array_key_exists('distributor_discount_value', $variantData)) {
                        $variant->distributor_discount_value = $variantData['distributor_discount_value'];
                    }

                    $variant->distributor_price = $this->calculatePrice(
                        $variant->distributor_mrp,
                        $variant->distributor_discount_type,
                        $variant->distributor_discount_value
                    );
                } else {
                    $variant->distributor_mrp = null;
                    $variant->distributor_price = null;
                    $variant->distributor_discount_type = null;
                    $variant->distributor_discount_value = null;
                }
            } else {
                if (array_key_exists('distributor_discount_type', $variantData)) {
                    $variant->distributor_discount_type = $variantData['distributor_discount_type'];
                }

                if (array_key_exists('distributor_discount_value', $variantData)) {
                    $variant->distributor_discount_value = $variantData['distributor_discount_value'];
                }

                if (
                    $variant->distributor_mrp !== null &&
                    (
                        array_key_exists('distributor_discount_type', $variantData) ||
                        array_key_exists('distributor_discount_value', $variantData)
                    )
                ) {
                    $variant->distributor_price = $this->calculatePrice(
                        $variant->distributor_mrp,
                        $variant->distributor_discount_type,
                        $variant->distributor_discount_value
                    );
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Stock
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('stock_quantity', $variantData)) {
                $variant->stock_quantity = $variantData['stock_quantity'] ?? 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Low Stock Threshold
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('low_stock_threshold', $variantData)) {
                $variant->low_stock_threshold = $variantData['low_stock_threshold'] ?? 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Sort Order
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('sort_order', $variantData)) {
                $variant->sort_order = $variantData['sort_order'] ?? 0;
            }

            /*
            |--------------------------------------------------------------------------
            | Active Status
            |--------------------------------------------------------------------------
            */

            if (array_key_exists('is_active', $variantData)) {
                $variant->is_active = $variantData['is_active'];
            }

            /*
            |--------------------------------------------------------------------------
            | Save Variant First
            |--------------------------------------------------------------------------
            */

            $variant->save();

            /*
            |--------------------------------------------------------------------------
            | HANDLE VARIANT IMAGES
            |--------------------------------------------------------------------------
            | Important: Process images after variant is saved (has ID)
            */

            // Get images for this specific variant from the request files
            $variantImages = $this->getVariantImagesFromRequest($request, $index);

            // Also check if images are in validated data
            if (array_key_exists('images', $variantData) && is_array($variantData['images'])) {
                // Merge validated data images with uploaded files
                $variantImages = array_merge($variantImages, $variantData['images']);
            }

            // Process images
            if (!empty($variantImages)) {
                $this->handleVariantImageUpdates($variant, $variantImages);
            }

            // Handle variant image removals
            if (array_key_exists('remove_images', $variantData) && is_array($variantData['remove_images'])) {
                VariantImage::where('variant_id', $variant->id)
                    ->whereIn('id', $variantData['remove_images'])
                    ->delete();
            }

            /*
            |--------------------------------------------------------------------------
            | Total Stock
            |--------------------------------------------------------------------------
            */

            $totalStock += (int) ($variant->stock_quantity ?? 0);
        }

        return $totalStock;
    }

    protected function applyManualStockAdjustment(
        Product $product,
        int $qty,
        string $operation,
        ?string $reason = null
    ): array {
        $oldSnapshot = [
            'stock_quantity'          => (int) $product->stock_quantity,
            'initial_stock'           => (int) ($product->initial_stock ?? 0),
            'total_added_quantity'    => (int) ($product->total_added_quantity ?? 0),
            'manual_stock_adjustment' => (int) ($product->manual_stock_adjustment ?? 0),
        ];

        if ($qty <= 0) {
            return [$oldSnapshot, $oldSnapshot];
        }

        if ($operation === 'subtract') {

            // Safety: stock_quantity negative na ho
            if ($oldSnapshot['stock_quantity'] < $qty) {
                throw new \Exception(
                    "Manual stock adjustment exceeds current stock_quantity ({$oldSnapshot['stock_quantity']}). Cannot subtract {$qty}."
                );
            }

            // Safety: initial_stock negative na ho
            if ($oldSnapshot['initial_stock'] < $qty) {
                throw new \Exception(
                    "Manual stock adjustment exceeds initial_stock ({$oldSnapshot['initial_stock']}). Cannot subtract {$qty}."
                );
            }

            // Safety: total_added_quantity negative na ho
            if ($oldSnapshot['total_added_quantity'] < $qty) {
                throw new \Exception(
                    "Manual stock adjustment exceeds total_added_quantity ({$oldSnapshot['total_added_quantity']}). Cannot subtract {$qty}."
                );
            }

            $product->stock_quantity       = $oldSnapshot['stock_quantity'] - $qty;
            $product->initial_stock        = $oldSnapshot['initial_stock'] - $qty;
            $product->total_added_quantity = $oldSnapshot['total_added_quantity'] - $qty;

            $product->manual_stock_adjustment =
                (int) ($product->manual_stock_adjustment ?? 0) - $qty;
        } elseif ($operation === 'add') {

            $product->stock_quantity       = $oldSnapshot['stock_quantity'] + $qty;
            $product->initial_stock        = $oldSnapshot['initial_stock'] + $qty;
            $product->total_added_quantity = $oldSnapshot['total_added_quantity'] + $qty;

            $product->manual_stock_adjustment =
                (int) ($product->manual_stock_adjustment ?? 0) + $qty;
        } else {
            throw new \Exception("Invalid manual stock adjustment operation: {$operation}");
        }

        if ($reason !== null) {
            $product->reason_for_stock_adjustment = $reason;
        }

        $product->save();

        $newSnapshot = [
            'stock_quantity'          => (int) $product->stock_quantity,
            'initial_stock'           => (int) $product->initial_stock,
            'total_added_quantity'    => (int) $product->total_added_quantity,
            'manual_stock_adjustment' => (int) $product->manual_stock_adjustment,
        ];

        return [$oldSnapshot, $newSnapshot];
    }


    /**
     * Get variant images from the request files
     */
    private function getVariantImagesFromRequest(Request $request, int $variantIndex): array
    {
        $variantImages = [];
        $allFiles = $request->allFiles();

        // Check for images in variants.*.images.*.image format
        if (isset($allFiles['variants'][$variantIndex]['images'])) {
            $uploadedImages = $allFiles['variants'][$variantIndex]['images'];

            // Handle multiple images
            foreach ($uploadedImages as $imageIndex => $file) {
                if ($file instanceof \Illuminate\Http\UploadedFile) {
                    // Get the associated data from input
                    $imageData = $request->input("variants.{$variantIndex}.images.{$imageIndex}", []);

                    $variantImages[] = [
                        'image' => $file,
                        'sort_order' => $imageData['sort_order'] ?? ($imageIndex + 1),
                        'is_primary' => $imageData['is_primary'] ?? ($imageIndex === 0 ? 1 : 0),
                    ];
                }
            }
        }

        // Check for single image upload (if only one image per variant is allowed)
        if (empty($variantImages) && isset($allFiles['variants'][$variantIndex]['image'])) {
            $file = $allFiles['variants'][$variantIndex]['image'];
            if ($file instanceof \Illuminate\Http\UploadedFile) {
                $imageData = $request->input("variants.{$variantIndex}", []);
                $variantImages[] = [
                    'image' => $file,
                    'sort_order' => $imageData['sort_order'] ?? 1,
                    'is_primary' => $imageData['is_primary'] ?? 1,
                ];
            }
        }

        return $variantImages;
    }

    private function handleVariantImageUpdates(ProductVariant $variant, array $images): void
    {
        foreach ($images as $imageData) {
            if (!isset($imageData['image'])) {
                continue;
            }

            $uploadedFile = $imageData['image'];

            if (!$uploadedFile instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }

            $isPrimary = $imageData['is_primary'] ?? false;
            $quality = $this->getImageQuality($isPrimary);

            try {
                $relativePath = $this->optimizeAndSaveImage(
                    $uploadedFile,
                    'variant-images',
                    $quality
                );

                $variantImage = VariantImage::create([
                    'variant_id' => $variant->id,
                    'image'      => $relativePath,
                    'sort_order' => $imageData['sort_order'] ?? 0,
                    'is_primary' => $isPrimary,
                ]);

                if ($variantImage->is_primary) {
                    VariantImage::where('variant_id', $variant->id)
                        ->where('id', '!=', $variantImage->id)
                        ->update(['is_primary' => false]);
                }
            } catch (\Exception $e) {
                Log::error('Variant image optimization failed', [
                    'variant_id' => $variant->id,
                    'error' => $e->getMessage(),
                ]);

                $path = $uploadedFile->store('variant-images', 'public');
                VariantImage::create([
                    'variant_id' => $variant->id,
                    'image'      => $path,
                    'sort_order' => $imageData['sort_order'] ?? 0,
                    'is_primary' => $isPrimary,
                ]);
            }
        }
    }

    /**
     * Handle product image updates
     */
    protected function handleProductImageUpdates($request, $product)
    {
        // Remove images (same as before)
        $removeImages = $request->input('remove_images', []);
        if (!empty($removeImages)) {
            $imagesToRemove = ProductImage::whereIn('id', $removeImages)
                ->where('product_id', $product->id)
                ->get();

            foreach ($imagesToRemove as $image) {
                if (Storage::disk('public')->exists($image->image)) {
                    Storage::disk('public')->delete($image->image);
                }
                $image->delete();
            }
        }

        // Add new images
        $productImages = $request->input('product_images', []);
        if (empty($productImages)) {
            return;
        }

        $existingCount = $product->images()->count();
        $hasPrimary    = $product->images()->where('is_primary', true)->exists();
        $imageCount    = 0;

        foreach ($productImages as $index => $imageData) {
            $imageFile = $request->file("product_images.{$index}.image");

            if (!$imageFile || !$imageFile->isValid()) {
                continue;
            }

            // Primary flag
            $isPrimary = false;
            if (isset($imageData['is_primary'])) {
                $isPrimary = (bool) $imageData['is_primary'];
            } elseif (!$hasPrimary && $imageCount === 0) {
                $isPrimary = true;
            }

            // Generic quality
            $quality = $this->getImageQuality($isPrimary);

            try {
                $relativePath = $this->optimizeAndSaveImage(
                    $imageFile,
                    'products',
                    $quality
                );

                ProductImage::create([
                    'product_id' => $product->id,
                    'image'      => $relativePath,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? ($existingCount + $imageCount),
                ]);

                if ($isPrimary) $hasPrimary = true;
            } catch (\Exception $e) {
                Log::error('Product image optimization failed, saved original', [
                    'product_id' => $product->id,
                    'error' => $e->getMessage(),
                ]);

                $extension = strtolower($imageFile->getClientOriginalExtension() ?: 'jpg');
                $fileName  = time() . '_' . uniqid() . '.' . $extension;
                $imageFile->move(public_path('storage/products/'), $fileName);
                $relativePath = 'products/' . $fileName;

                ProductImage::create([
                    'product_id' => $product->id,
                    'image'      => $relativePath,
                    'is_primary' => $isPrimary,
                    'sort_order' => $imageData['sort_order'] ?? ($existingCount + $imageCount),
                ]);
                if ($isPrimary) $hasPrimary = true;
            }

            $imageCount++;
        }

        // Ensure primary exists
        if (!$hasPrimary && $imageCount > 0) {
            $firstImage = ProductImage::where('product_id', $product->id)
                ->orderBy('sort_order')
                ->first();
            if ($firstImage) {
                $firstImage->update(['is_primary' => true]);
            }
        }
    }



    // protected function getPriceRange()
    // {
    //     $minPrice = Product::min('retail_price');
    //     $maxPrice = Product::max('retail_price');

    //     return [
    //         'min' => $minPrice ? (float) $minPrice : 0,
    //         'max' => $maxPrice ? (float) $maxPrice : 0,
    //     ];
    // }

    protected function getPriceRange($column = 'retail_price')
    {
        // Sirf valid columns allow karo
        $allowed = ['retail_price', 'distributor_price'];
        if (!in_array($column, $allowed)) {
            $column = 'retail_price';
        }

        $range = Product::whereHas('brand', function ($q) {
            $q->where('status', true);
        })
            ->selectRaw("MIN({$column}) as min_price, MAX({$column}) as max_price")
            ->first();

        return [
            'min' => $range->min_price ?? 0,
            'max' => $range->max_price ?? 0,
        ];
    }

    protected function calculatePrice($mrp, $discountType = null, $discountValue = null)
    {
        if (empty($discountType) || empty($discountValue) || $discountValue <= 0) {
            return $mrp;
        }

        if ($discountType === 'percentage') {
            $discountAmount = ($mrp * $discountValue) / 100;
            $finalPrice = $mrp - $discountAmount;
        } elseif ($discountType === 'fixed') {
            $finalPrice = $mrp - $discountValue;
        } else {
            return $mrp;
        }

        return max(0, $finalPrice);
    }

    protected function getProductStatus($product)
    {
        if (!$product->is_published) return 'draft';
        if ($product->stock_quantity <= 0) return 'out_of_stock';
        if ($product->stock_quantity <= $product->low_stock_threshold) return 'low_stock';
        return 'active';
    }

    protected function generateUniqueSlug($slug, $ignoreId = null)
    {
        $originalSlug = $slug;
        $count = 1;

        while (Product::where('slug', $slug)
            ->when($ignoreId, function ($query) use ($ignoreId) {
                return $query->where('id', '!=', $ignoreId);
            })
            ->exists()
        ) {
            $slug = $originalSlug . '-' . $count;
            $count++;
        }

        return $slug;
    }

    private function isVerifiedPurchase($orderId)
    {
        if (!$orderId) {
            return false;
        }

        $order = Order::find($orderId);
        return $order && $order->status === 'delivered';
    }

    public function productsByCategory(Request $request, $categoryId)
    {
        $limit = $request->get('limit', 20);
        $excludeId = $request->get('exclude_product_id');

        $query = Product::with(['category', 'images'])
            ->where('category_id', $categoryId)
            ->where('is_published', true);

        // Exclude specific product if needed
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        // Optional: Exclude out of stock products
        if ($request->get('exclude_out_of_stock', false)) {
            $query->where('stock_quantity', '>', 0);
        }

        // Sort options
        $sortBy = $request->get('sort_by', 'created_at');
        $sortDirection = $request->get('sort_direction', 'desc');

        $allowedSortFields = ['id', 'name', 'retail_price', 'stock_quantity', 'created_at', 'updated_at'];
        if (in_array($sortBy, $allowedSortFields)) {
            $query->orderBy($sortBy, $sortDirection);
        }

        $products = $query->limit($limit)->get();

        // Get wishlist IDs for authenticated user
        $userId = $request->query('user_id');
        $wishlistIds = $this->getUserWishlistIds($userId);

        return response()->json([
            'category_id' => (int) $categoryId,
            'total' => $products->count(),
            'data' => $this->formatProductCollection($products, $wishlistIds),
        ]);
    }

    public function productsByBrand(Request $request, $brandId)
    {
        $limit = $request->get('limit', 20);
        $excludeId = $request->get('exclude_product_id');

        $query = Product::with(['brand', 'images', 'variants.images', 'category', 'taxCategory'])
            ->where('brand_id', $brandId)
            ->where('is_published', true);

        // Exclude specific product if needed
        if ($excludeId) {
            $query->where('id', '!=', $excludeId);
        }

        // Exclude out of stock products
        if ($request->get('exclude_out_of_stock', false)) {
            $query->where('stock_quantity', '>', 0);
        }

        // New Arrivals filter
        // Products created within the last 30 days
        if ($request->get('new_arrivals', false)) {
            $query->where('created_at', '>=', now()->subDays(30));
        }

        // Sort options
        $sortBy = $request->get('sort_by', 'created_at');
        $sortDirection = $request->get('sort_direction', 'desc');

        $allowedSortFields = [
            'id',
            'name',
            'retail_price',
            'stock_quantity',
            'created_at',
            'updated_at'
        ];

        if (in_array($sortBy, $allowedSortFields)) {
            $query->orderBy($sortBy, $sortDirection);
        }

        $products = $query->limit($limit)->get();

        // Get wishlist IDs for authenticated user
        $userId = $request->query('user_id');
        $wishlistIds = $this->getUserWishlistIds($userId);

        // Format products manually with brand details inside each product
        $formattedProducts = $products->map(function ($product) use ($wishlistIds) {
            $isWishlisted = in_array($product->id, $wishlistIds);
            $isActiveDeal = $product->isActiveDealOfTheDay();

            // Get product reviews
            $averageRating = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->avg('rating');

            $totalReviews = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->count();

            $primaryImage = $product->images->where('is_primary', true)->first()
                ?? $product->images->first();

            return [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'name' => $product->name,
                'slug' => $product->slug,


                // Brand details inside each product
                'brand' => [
                    'id' => $product->brand?->id,
                    'title' => $product->brand?->title,
                    'discount_percentage' => $product->brand?->discount_percentage,
                    'logo' => $product->brand?->logo
                        ? asset('storage/' . $product->brand->logo)
                        : null,
                    'banner' => $product->brand?->banner
                        ? asset('storage/' . $product->brand->banner)
                        : null,
                ],



                // Pricing
                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price,
                'retail_discount_percentage' => $product->retail_mrp > 0
                    ? round((($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100, 2)
                    : 0,

                'distributor_mrp' => $product->distributor_mrp,
                'distributor_price' => $product->distributor_price,

                // Deal of the day
                'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
                'is_active_deal' => $isActiveDeal,
                'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),
                'sale_type' => $product->sale_type,

                // Stock
                'stock_quantity' => (int) $product->stock_quantity,
                'low_stock_threshold' => (int) $product->low_stock_threshold,
                'stock_status' => $this->getProductStatus($product),
                'is_published' => (bool) $product->is_published,
                'is_trending' => (bool) $product->is_trending,
                'trending_sort_order' => (int) $product->trending_sort_order,
                'is_wishlisted' => $isWishlisted,

                // Reviews Summary
                'reviews_summary' => [
                    'average_rating' => round($averageRating, 1),
                    'total_reviews' => $totalReviews,
                ],

                // Images
                'images' => $product->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        // 'is_primary' => (bool) $image->is_primary,
                        'sort_order' => $image->sort_order,
                    ];
                })->values()->toArray(),
                'primary_image_url' => $primaryImage ? asset('storage/' . $primaryImage->image) : null,

                // Variants
                'variants' => $product->variants->map(function ($variant) {
                    $primaryVariantImage = $variant->images->where('is_primary', true)->first()
                        ?? $variant->images->first();

                    $attributes = $variant->attributes;
                    if (is_string($attributes)) {
                        $attributes = json_decode($attributes, true);
                    }

                    return [
                        'id' => $variant->id,
                        'product_id' => $variant->product_id,
                        'sku' => $variant->sku,
                        'attributes' => $attributes,
                        'retail_price' => $variant->retail_price,
                        'retail_mrp' => $variant->retail_mrp,
                        'retail_discount_type' => $variant->retail_discount_type,
                        'retail_discount_value' => $variant->retail_discount_value,
                        'distributor_price' => $variant->distributor_price,
                        'distributor_mrp' => $variant->distributor_mrp,
                        'distributor_discount_type' => $variant->distributor_discount_type,
                        'distributor_discount_value' => $variant->distributor_discount_value,
                        'stock_quantity' => (int) $variant->stock_quantity,
                        'low_stock_threshold' => (int) $variant->low_stock_threshold,
                        'sort_order' => (int) $variant->sort_order,
                        'is_active' => (bool) $variant->is_active,
                        'images' => $variant->images->map(function ($image) {
                            return [
                                'id' => $image->id,
                                'variant_id' => $image->variant_id,
                                'image_url' => asset('storage/' . $image->image),
                                'sort_order' => $image->sort_order,
                                // 'is_primary' => (bool) $image->is_primary,
                            ];
                        })->values()->toArray(),
                        'primary_image_url' => $primaryVariantImage ? asset('storage/' . $primaryVariantImage->image) : null,
                    ];
                })->values()->toArray(),
            ];
        })->values()->toArray();

        return response()->json([
            'total' => $products->count(),
            'data' => $formattedProducts,
        ]);
    }

    /**
     * Delete multiple images from a product
     */
    public function deleteImages(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'image_ids' => ['required', 'array'],
            'image_ids.*' => ['exists:product_images,id'],
            'variant_image_ids' => ['nullable', 'array'],
            'variant_image_ids.*' => ['exists:variant_images,id'],
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $product = Product::where('id', $id)->first();

        if (!$product) {
            return response()->json([
                'message' => 'No product found'
            ], 404);
        }

        DB::beginTransaction();
        try {
            // Delete product images
            if ($request->has('image_ids')) {
                $imagesToDelete = ProductImage::whereIn('id', $request->image_ids)
                    ->where('product_id', $product->id)
                    ->get();

                if ($imagesToDelete->isNotEmpty()) {
                    $deletedPrimary = $imagesToDelete->contains('is_primary', true);

                    // Delete image files and database records
                    foreach ($imagesToDelete as $image) {
                        if (Storage::disk('public')->exists($image->image)) {
                            Storage::disk('public')->delete($image->image);
                        }
                        $image->delete();
                    }

                    // If primary image was deleted, set a new primary image
                    if ($deletedPrimary) {
                        $remainingImage = ProductImage::where('product_id', $product->id)
                            ->orderBy('sort_order')
                            ->first();

                        if ($remainingImage) {
                            $remainingImage->update(['is_primary' => true]);
                        }
                    }
                }
            }

            // Delete variant images
            if ($request->has('variant_image_ids')) {
                $variantImagesToDelete = VariantImage::whereIn('id', $request->variant_image_ids)
                    ->whereHas('variant', function ($query) use ($product) {
                        $query->where('product_id', $product->id);
                    })
                    ->get();

                foreach ($variantImagesToDelete as $image) {
                    if (Storage::disk('public')->exists($image->image)) {
                        Storage::disk('public')->delete($image->image);
                    }
                    $image->delete();
                }
            }

            DB::commit();

            // Reload product with images and variants
            $product->load(['category', 'taxCategory', 'images', 'variants.images']);

            return response()->json([
                'message' => 'Images deleted successfully',
                'data' => $this->formatProduct($product)
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to delete images',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete a single image from a product or variant
     */
    public function deleteImage(Request $request, $productId, $imageId)
    {
        $product = Product::where('id', $productId)->first();

        if (!$product) {
            return response()->json([
                'message' => 'Product not found'
            ], 404);
        }

        $type = $request->get('type', 'product'); // 'product' or 'variant'

        DB::beginTransaction();
        try {
            if ($type === 'variant') {
                // Delete variant image
                $image = VariantImage::where('id', $imageId)
                    ->whereHas('variant', function ($query) use ($product) {
                        $query->where('product_id', $product->id);
                    })
                    ->first();

                if (!$image) {
                    return response()->json([
                        'message' => 'Variant image not found for this product'
                    ], 404);
                }

                if (Storage::disk('public')->exists($image->image)) {
                    Storage::disk('public')->delete($image->image);
                }

                $image->delete();
            } else {
                // Delete product image
                $image = ProductImage::where('id', $imageId)
                    ->where('product_id', $product->id)
                    ->first();

                if (!$image) {
                    return response()->json([
                        'message' => 'Image not found for this product'
                    ], 404);
                }

                $wasPrimary = $image->is_primary;

                if (Storage::disk('public')->exists($image->image)) {
                    Storage::disk('public')->delete($image->image);
                }

                $image->delete();

                // If deleted image was primary, set a new primary image
                if ($wasPrimary) {
                    $remainingImage = ProductImage::where('product_id', $product->id)
                        ->orderBy('sort_order')
                        ->first();

                    if ($remainingImage) {
                        $remainingImage->update(['is_primary' => true]);
                    }
                }
            }

            DB::commit();

            $product->load(['category', 'taxCategory', 'images', 'variants.images']);

            return response()->json([
                'message' => 'Image deleted successfully',
                'data' => $this->formatProduct($product)
            ], 200);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'message' => 'Failed to delete image',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get trending products
     */
    public function trending()
    {
        $products = Product::with(['brand', 'subCategory', 'images', 'variants.images'])
            ->where('is_published', true)
            ->where('is_trending', true)
            ->whereHas('brand', function ($q) {
                $q->where('status', true);
            })
            ->orderBy('trending_sort_order', 'asc')
            ->get();

        $data = $products->map(function ($product) {
            // Get reviews for trending products
            $averageRating = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->avg('rating');

            $totalReviews = ProductReview::where('product_id', $product->id)
                ->where('status', 'approved')
                ->count();

            $primaryImage = $product->images->where('is_primary', true)->first()
                ?? $product->images->first();

            // Get variant summary
            $variantsSummary = $this->getVariantsSummary($product->variants);

            return [
                'id' => $product->id,
                'name' => $product->name,
                'slug' => $product->slug,
                'description' => $product->description,
                'product_code' => $product->product_code,
                'category_id' => $product->category_id,
                'tax_category_id' => $product->tax_category_id,
                'brand_id' => $product->brand_id,

                // Brand information
                'brand' => $product->brand ? [
                    'id' => $product->brand->id,
                    'title' => $product->brand->title,
                    'logo' => $product->brand->logo_url,
                    'discount_percentage' => $product->brand->discount_percentage,
                ] : null,

                'subcategory_id ' => $product->subcategory_id,
                'subcategory' => $product->subcategory ? [
                    'id' => $product->subcategory->id,
                    'category_id' => $product->subcategory->category_id,
                    'name' => $product->subcategory->name,
                    'slug' => $product->subcategory->slug,
                ] : null,

                // Retail pricing
                'retail_price' => $product->retail_price,
                'retail_mrp' => $product->retail_mrp,
                'retail_discount_type' => $product->retail_discount_type,
                'retail_discount_value' => $product->retail_discount_value,
                'retail_discount_percentage' => $product->retail_mrp > 0
                    ? round((($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100, 2)
                    : 0,

                // Distributor pricing
                'distributor_price' => $product->distributor_price,
                'distributor_mrp' => $product->distributor_mrp,
                'distributor_discount_type' => $product->distributor_discount_type,
                'distributor_discount_value' => $product->distributor_discount_value,

                // Stock
                'stock_quantity' => (int) $product->stock_quantity,
                'stock_status' => $this->getProductStatus($product),

                // Review Summary
                'reviews' => [
                    'average_rating' => round($averageRating, 1),
                    'total_reviews' => $totalReviews,
                ],

                // Variants summary
                'variants_summary' => $variantsSummary,

                // Images
                'images' => $product->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        // 'is_primary' => (bool) $image->is_primary,
                        'sort_order' => $image->sort_order,
                    ];
                })->values()->toArray(),
                'primary_image_url' => $primaryImage ? asset('storage/' . $primaryImage->image) : null,

                'is_trending' => (bool) $product->is_trending,
                'trending_sort_order' => (int) $product->trending_sort_order,
            ];
        });

        return response()->json([
            'success' => true,
            'message' => 'Trending products retrieved successfully.',
            'data' => $data,
        ]);
    }

    /**
     * Get product sections (new arrivals, best sellers, best offers) with variants
     */
    // public function getProductSections(Request $request)
    // {
    //     //  FIX: Use Auth user's account_type instead of request query
    //     $userId = $request->query('user_id');

    //     $user = $userId ? User::find($userId) : null;

    //     $userType = ($user && $user->account_type === 'distributor')
    //         ? 'distributor'
    //         : 'customer';

    //     // 1. NEW ARRIVALS - Products created within last 30 days
    //     $newArrivals = Product::with([
    //         'category',
    //         'subcategory',
    //         'brand',
    //         'taxCategory',
    //         'images',
    //         'variants.images'
    //     ])
    //         ->where('is_published', true)
    //         ->where('created_at', '>=', now()->subDays(30))
    //         ->orderBy('created_at', 'desc')
    //         ->limit(10)
    //         ->get();

    //     // 2. BEST SELLERS
    //     $bestSellerIds = DB::table('products')
    //         ->where('is_best_seller', 1)
    //         ->where('is_published', 1)
    //         ->orderBy('id', 'DESC')
    //         ->limit(25)
    //         ->pluck('id')
    //         ->toArray();

    //     $bestSellers = Product::with([
    //         'category',
    //         'subcategory',
    //         'brand',
    //         'taxCategory',
    //         'images',
    //         'variants.images'
    //     ])
    //         ->whereIn('id', $bestSellerIds)
    //         ->where('is_published', true)
    //         ->get();

    //     // If no best sellers found, get default products
    //     if ($bestSellers->isEmpty()) {
    //         $bestSellers = Product::with([
    //             'category',
    //             'subcategory',
    //             'brand',
    //             'taxCategory',
    //             'images',
    //             'variants.images'
    //         ])
    //             ->where('is_published', true)
    //             ->limit(8)
    //             ->get();
    //     }

    //     // 3. BEST OFFERS
    //     $bestOffers = Product::with([
    //         'category',
    //         'subcategory',
    //         'brand',
    //         'taxCategory',
    //         'images',
    //         'variants.images'
    //     ])
    //         ->where('is_published', true)
    //         ->where(function ($query) use ($userType) {
    //             if ($userType === 'distributor') {
    //                 $query->whereNotNull('distributor_discount_value')
    //                     ->where('distributor_discount_value', '>=', 0);
    //             } else {
    //                 $query->whereNotNull('retail_discount_value')
    //                     ->where('retail_discount_value', '>=', 0);
    //             }
    //         })
    //         ->orderBy('created_at', 'desc')
    //         ->limit(10)
    //         ->get();

    //     // ============================================================
    //     // COMBO CHILDREN
    //     // ============================================================
    //     $allProductsForCombo = collect()
    //         ->merge($newArrivals)
    //         ->merge($bestSellers)
    //         ->merge($bestOffers)
    //         ->unique('id')
    //         ->values();

    //     $comboChildren = $this->buildComboChildrenMap($allProductsForCombo);

    //     // Wishlist
    //     $userId = $request->query('user_id') ?? ($user ? $user->id : null);
    //     $wishlistIds = [];
    //     if ($userId) {
    //         $wishlistIds = DB::table('wishlists')
    //             ->where('user_id', $userId)
    //             ->pluck('product_id')
    //             ->toArray();
    //     }

    //     // Format function for products
    //     $formatProducts = function ($products, $wishlistIds, $sectionType, $comboChildren) use ($userType) {
    //         return $products->map(function ($product) use ($wishlistIds, $sectionType, $userType, $comboChildren) {

    //             $isWishlisted = in_array($product->id, $wishlistIds);

    //             //  FIX: Resolve shipping charge properly
    //             $shipping = (float) ($product->shipping_charge ?? 0);

    //             //  FIX: Trust the DB prices directly (no double-discounting)
    //             if ($userType === 'distributor') {
    //                 // $originalPrice = (float) ($product->distributor_mrp ?? $product->retail_mrp ?? 0);
    //                 // $basePrice = (float) ($product->distributor_price ?? $product->retail_price ?? 0);
    //                 $originalPrice = (float) ($product->retail_price ?? $product->retail_price ?? 0);
    //                 $basePrice = (float) ($product->distributor_price ?? $product->distributor_price ?? 0);
    //             } else {
    //                 $originalPrice = (float) ($product->retail_mrp ?? 0);
    //                 $basePrice = (float) ($product->retail_price ?? 0);
    //             }

    //             // Current price includes shipping
    //             $currentPrice = $basePrice;
    //             // $currentPrice = $basePrice + $shipping;

    //             //  FIX: Discounted price matches current price (since retail_price is already discounted in DB).
    //             $discountedPrice = $currentPrice;

    //             //  FIX: Calculate discount % based on MRP vs Base Price (not shipping-inflated price)
    //             $discountPercentage = 0;
    //             if ($originalPrice > $basePrice && $originalPrice > 0) {
    //                 $discountPercentage = round((($originalPrice - $basePrice) / $originalPrice) * 100);
    //             }

    //             $hasDiscount = $originalPrice > $basePrice;

    //             // Reviews
    //             $averageRating = ProductReview::where('product_id', $product->id)
    //                 ->where('status', 'approved')
    //                 ->avg('rating');

    //             $totalReviews = ProductReview::where('product_id', $product->id)
    //                 ->where('status', 'approved')
    //                 ->count();

    //             // Order count
    //             $orderCount = DB::table('order_lines')
    //                 ->where('product_id', $product->id)
    //                 ->count();

    //             $variantsSummary = $this->getVariantsSummary($product->variants);

    //             $primaryImage = $product->images->where('is_primary', true)->first()
    //                 ?? $product->images->first();

    //             return [
    //                 'id' => $product->id,
    //                 'name' => $product->name,
    //                 'slug' => $product->slug,
    //                 'description' => $product->description,
    //                 'product_code' => $product->product_code,

    //                 'brand_id' => $product->brand_id,
    //                 'allowed_purchsed' => $product->allowed_purchsed,
    //                 'brand' => $product->brand ? [
    //                     'id' => $product->brand->id,
    //                     'name' => $product->brand->title,
    //                     'slug' => $product->brand->slug,
    //                 ] : null,

    //                 'category' => $product->category ? [
    //                     'id' => $product->category->id,
    //                     'name' => $product->category->title,
    //                     'slug' => $product->category->slug,
    //                 ] : null,

    //                 'subcategory_id' => $product->subcategory_id,
    //                 'subcategory' => $product->subcategory ? [
    //                     'id' => $product->subcategory->id,
    //                     'category_id' => $product->subcategory->category_id,
    //                     'name' => $product->subcategory->name,
    //                     'slug' => $product->subcategory->slug,
    //                 ] : null,

    //                 //  Prices
    //                 'original_price' => $originalPrice,
    //                 'current_price' => $currentPrice,
    //                 'discounted_price' => $discountedPrice,
    //                 'discount_percentage' => $discountPercentage,
    //                 'has_discount' => $hasDiscount,

    //                 'stock_quantity' => (int) $product->stock_quantity,
    //                 'stock_status' => $this->getProductStatus($product),
    //                 'is_published' => (bool) $product->is_published,
    //                 'is_trending' => (bool) $product->is_trending,
    //                 'is_wishlisted' => $isWishlisted,

    //                 'is_new_arrival' => $sectionType === 'new_arrivals',
    //                 'is_best_seller' => $sectionType === 'best_sellers',
    //                 'is_best_offer' => $sectionType === 'best_offers',

    //                 'order_count' => $orderCount,
    //                 'variants_summary' => $variantsSummary,

    //                 'reviews_summary' => [
    //                     'average_rating' => round((float) $averageRating, 1),
    //                     'total_reviews' => (int) $totalReviews,
    //                 ],

    //                 'primary_image_url' => $primaryImage
    //                     ? asset('storage/' . $primaryImage->image)
    //                     : null,

    //                 'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
    //                 'combo_products' => $this->isComboProduct($product)
    //                     ? ($comboChildren[$product->id] ?? [])
    //                     : [],
    //             ];
    //         })->values()->toArray();
    //     };

    //     $newArrivalsFormatted = $formatProducts($newArrivals, $wishlistIds, 'new_arrivals', $comboChildren);
    //     $bestSellersFormatted = $formatProducts($bestSellers, $wishlistIds, 'best_sellers', $comboChildren);
    //     $bestOffersFormatted  = $formatProducts($bestOffers,  $wishlistIds, 'best_offers',  $comboChildren);

    //     return response()->json([
    //         'status' => 'success',
    //         'message' => 'Products sections retrieved successfully',
    //         'user_type' => $userType, // This will now reliably reflect the logged-in user's role
    //         'data' => [
    //             'new_arrivals' => [
    //                 'title' => 'New Arrivals',
    //                 'count' => count($newArrivalsFormatted),
    //                 'products' => $newArrivalsFormatted,
    //             ],
    //             'best_sellers' => [
    //                 'title' => 'Best Sellers',
    //                 'count' => count($bestSellersFormatted),
    //                 'products' => $bestSellersFormatted,
    //             ],
    //             'best_offers' => [
    //                 'title' => 'Best Offers',
    //                 'count' => count($bestOffersFormatted),
    //                 'products' => $bestOffersFormatted,
    //             ],
    //         ],
    //     ]);
    // }


    public function getProductSections(Request $request)
    {
        // FIX: Use Auth user's account_type instead of request query
        $userId = $request->query('user_id');

        $user = $userId ? User::find($userId) : null;

        $userType = ($user && $user->account_type === 'distributor')
            ? 'distributor'
            : 'customer';

        // NEW: Check if distributor price should be shown
        $showDistributorPrice = $this->shouldShowDistributorPrice($user?->id ?? null);

        // Effective distributor status (True sirf tab jab distributor ho AUR condition true ho)
        $useDistributorPrice = ($userType === 'distributor' && $showDistributorPrice);

        // 1. NEW ARRIVALS - Products created within last 30 days
        $newArrivals = Product::with([
            'category',
            'subcategory',
            'brand',
            'taxCategory',
            'images',
            'variants.images'
        ])
            ->where('is_published', true)
            ->where('created_at', '>=', now()->subDays(30))
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // 2. BEST SELLERS
        $bestSellerIds = DB::table('products')
            ->where('is_best_seller', 1)
            ->where('is_published', 1)
            ->orderBy('id', 'DESC')
            ->limit(25)
            ->pluck('id')
            ->toArray();

        $bestSellers = Product::with([
            'category',
            'subcategory',
            'brand',
            'taxCategory',
            'images',
            'variants.images'
        ])
            ->whereIn('id', $bestSellerIds)
            ->where('is_published', true)
            ->get();

        // If no best sellers found, get default products
        if ($bestSellers->isEmpty()) {
            $bestSellers = Product::with([
                'category',
                'subcategory',
                'brand',
                'taxCategory',
                'images',
                'variants.images'
            ])
                ->where('is_published', true)
                ->limit(8)
                ->get();
        }

        // 3. BEST OFFERS
        $bestOffers = Product::with([
            'category',
            'subcategory',
            'brand',
            'taxCategory',
            'images',
            'variants.images'
        ])
            ->where('is_published', true)
            ->where(function ($query) use ($useDistributorPrice) {
                if ($useDistributorPrice) {
                    $query->whereNotNull('distributor_discount_value')
                        ->where('distributor_discount_value', '>=', 0);
                } else {
                    $query->whereNotNull('retail_discount_value')
                        ->where('retail_discount_value', '>=', 0);
                }
            })
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get();

        // ============================================================
        // COMBO CHILDREN
        // ============================================================
        $allProductsForCombo = collect()
            ->merge($newArrivals)
            ->merge($bestSellers)
            ->merge($bestOffers)
            ->unique('id')
            ->values();

        $comboChildren = $this->buildComboChildrenMap($allProductsForCombo);

        // Wishlist
        $userId = $request->query('user_id') ?? ($user ? $user->id : null);
        $wishlistIds = [];
        if ($userId) {
            $wishlistIds = DB::table('wishlists')
                ->where('user_id', $userId)
                ->pluck('product_id')
                ->toArray();
        }

        // Format function for products
        $formatProducts = function ($products, $wishlistIds, $sectionType, $comboChildren) use ($useDistributorPrice, $showDistributorPrice) {
            return $products->map(function ($product) use ($wishlistIds, $sectionType, $useDistributorPrice, $showDistributorPrice, $comboChildren) {

                $isWishlisted = in_array($product->id, $wishlistIds);

                // FIX: Resolve shipping charge properly
                $shipping = (float) ($product->shipping_charge ?? 0);

                // FIX: Trust the DB prices directly (no double-discounting)
                // Yahan $useDistributorPrice use kiya hai instead of $userType === 'distributor'
                if ($useDistributorPrice) {
                    $originalPrice = (float) ($product->distributor_mrp ?? $product->retail_price ?? 0);
                    $basePrice = (float) ($product->distributor_price ?? $product->retail_price ?? 0);
                } else {
                    $originalPrice = (float) ($product->retail_mrp ?? 0);
                    $basePrice = (float) ($product->retail_price ?? 0);
                }

                // Current price includes shipping
                $currentPrice = $basePrice;
                // $currentPrice = $basePrice + $shipping;

                // FIX: Discounted price matches current price (since retail_price is already discounted in DB).
                $discountedPrice = $currentPrice;

                // FIX: Calculate discount % based on MRP vs Base Price (not shipping-inflated price)
                $discountPercentage = 0;
                if ($originalPrice > $basePrice && $originalPrice > 0) {
                    $discountPercentage = round((($originalPrice - $basePrice) / $originalPrice) * 100);
                }

                $hasDiscount = $originalPrice > $basePrice;

                // Reviews
                $averageRating = ProductReview::where('product_id', $product->id)
                    ->where('status', 'approved')
                    ->avg('rating');

                $totalReviews = ProductReview::where('product_id', $product->id)
                    ->where('status', 'approved')
                    ->count();

                // Order count
                $orderCount = DB::table('order_lines')
                    ->where('product_id', $product->id)
                    ->count();

                $variantsSummary = $this->getVariantsSummary($product->variants);

                $primaryImage = $product->images->where('is_primary', true)->first()
                    ?? $product->images->first();

                return [
                    'id' => $product->id,
                    'name' => $product->name,
                    'slug' => $product->slug,
                    'description' => $product->description,
                    'product_code' => $product->product_code,

                    'brand_id' => $product->brand_id,
                    'allowed_purchsed' => $product->allowed_purchsed,
                    'brand' => $product->brand ? [
                        'id' => $product->brand->id,
                        'name' => $product->brand->title,
                        'slug' => $product->brand->slug,
                    ] : null,

                    'category' => $product->category ? [
                        'id' => $product->category->id,
                        'name' => $product->category->title,
                        'slug' => $product->category->slug,
                    ] : null,

                    'subcategory_id' => $product->subcategory_id,
                    'subcategory' => $product->subcategory ? [
                        'id' => $product->subcategory->id,
                        'category_id' => $product->subcategory->category_id,
                        'name' => $product->subcategory->name,
                        'slug' => $product->subcategory->slug,
                    ] : null,

                    // Prices (Used $useDistributorPrice based logic above)
                    'original_price' => $originalPrice,
                    'current_price' => $currentPrice,
                    'discounted_price' => $discountedPrice,
                    'discount_percentage' => $discountPercentage,
                    'has_discount' => $hasDiscount,

                    'stock_quantity' => (int) $product->stock_quantity,
                    'stock_status' => $this->getProductStatus($product),
                    'is_published' => (bool) $product->is_published,
                    'is_trending' => (bool) $product->is_trending,
                    'is_wishlisted' => $isWishlisted,

                    'is_new_arrival' => $sectionType === 'new_arrivals',
                    'is_best_seller' => $sectionType === 'best_sellers',
                    'is_best_offer' => $sectionType === 'best_offers',

                    'order_count' => $orderCount,
                    'variants_summary' => $variantsSummary,

                    'reviews_summary' => [
                        'average_rating' => round((float) $averageRating, 1),
                        'total_reviews' => (int) $totalReviews,
                    ],

                    'primary_image_url' => $primaryImage
                        ? asset('storage/' . $primaryImage->image)
                        : null,

                    'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
                    'combo_products' => $this->isComboProduct($product)
                        ? ($comboChildren[$product->id] ?? [])
                        : [],
                ];
            })->values()->toArray();
        };

        $newArrivalsFormatted = $formatProducts($newArrivals, $wishlistIds, 'new_arrivals', $comboChildren);
        $bestSellersFormatted = $formatProducts($bestSellers, $wishlistIds, 'best_sellers', $comboChildren);
        $bestOffersFormatted  = $formatProducts($bestOffers,  $wishlistIds, 'best_offers',  $comboChildren);

        return response()->json([
            'status' => 'success',
            'message' => 'Products sections retrieved successfully',
            'user_type' => $userType, // Distributor h ya customer
            'show_distributor_price' => $showDistributorPrice, // Frontend ke liye meta flag
            'data' => [
                'new_arrivals' => [
                    'title' => 'New Arrivals',
                    'count' => count($newArrivalsFormatted),
                    'products' => $newArrivalsFormatted,
                ],
                'best_sellers' => [
                    'title' => 'Best Sellers',
                    'count' => count($bestSellersFormatted),
                    'products' => $bestSellersFormatted,
                ],
                'best_offers' => [
                    'title' => 'Best Offers',
                    'count' => count($bestOffersFormatted),
                    'products' => $bestOffersFormatted,
                ],
            ],
        ]);
    }

    /**
     * Generate product link (supports both product and variant)
     */
    public function generateProductLink(Request $request, $id)
    {
        $product = Product::find($id);

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found'
            ], 404);
        }

        // Generate slug if not exists
        if (empty($product->slug)) {
            $product->slug = $this->generateSlug($product->name, $product->id);
            $product->save();
        }

        $frontendUrl = rtrim(env('FRONTEND_URL'), '/');

        // Base product URL
        $url = $frontendUrl . "/product/{$product->slug}";

        // Optional variant
        $variantId = $request->query('variant_id');

        if ($variantId) {
            $variant = ProductVariant::where('id', $variantId)
                ->where('product_id', $product->id)
                ->first();

            if (!$variant) {
                return response()->json([
                    'success' => false,
                    'message' => 'Variant not found for this product'
                ], 404);
            }

            $url .= '?variant_id=' . $variant->id;
        }

        return response()->json([
            'success' => true,
            'data' => [
                'product_id' => $product->id,
                'variant_id' => $variantId ? (int) $variantId : null,
                'url' => $url,
            ]
        ]);
    }

    /**
     * Get product by slug (for frontend routing) with variants
     */
    public function getProductBySlug($slug)
    {
        $product = Product::where('slug', $slug)
            ->with(['category', 'subCategory', 'images', 'taxCategory', 'variants.images'])
            ->first();
        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found'
            ], 404);
        }

        // Get variant if specified in query params
        $variantId = request()->query('variant_id');
        $selectedVariant = null;

        if ($variantId) {
            $selectedVariant = $product->variants->where('id', $variantId)->first();
        }

        // If no variant specified but product has variants, get the first active one
        if (!$selectedVariant && $product->variants->isNotEmpty()) {
            $selectedVariant = $product->variants->where('is_active', true)->first();
        }

        // Get wishlist status
        $userId = request()->query('user_id');
        $wishlistIds = [];
        if ($userId) {
            $wishlistIds = DB::table('wishlists')
                ->where('user_id', $userId)
                ->pluck('product_id')
                ->toArray();
        }

        $isWishlisted = in_array($product->id, $wishlistIds);

        $primaryImage = $product->images->where('is_primary', true)->first()
            ?? $product->images->first();

        $response = [
            'success' => true,
            'data' => [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'service_charge' => $product->service_charge,
                'name' => $product->name,
                'green_coin' => $product->green_coin ?? 0,
                'blue_coin' => $product->blue_coin ?? 0,
                'is_mandatory' => $product->is_mandatory,
                'slug' => $product->slug,
                'description' => $product->description,
                'allowed_purchsed' => $product->allowed_purchsed,
                'specification' => $product->specification,
                'hsn_code' => $product->hsn_code,
                'uom' => $product->uom,
                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->title,
                    'slug' => $product->category->slug,
                ] : null,
                'tax_category' => $product->taxCategory ? [
                    'id' => $product->taxCategory->id,
                    'name' => $product->taxCategory->name,
                    'rate' => $product->taxCategory->rate,
                ] : null,
                'manufacturer' => $product->manufacturer ?? null,
                'marketed_by' => $product->marketed_by ?? null,
                'subcategory_id ' => $product->subcategory_id,
                'subcategory' => $product->subcategory ? [
                    'id' => $product->subcategory->id,
                    'category_id' => $product->subcategory->category_id,
                    'name' => $product->subcategory->name,
                    'slug' => $product->subcategory->slug,
                ] : null,

                // Product level pricing
                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price + $product->shipping_charge,
                'retail_discount_percentage' => $product->retail_mrp > 0
                    ? round((($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100, 2)
                    : 0,

                'distributor_mrp' => $product->distributor_mrp,
                'distributor_price' => $product->distributor_price + $product->shipping_charge,

                'stock_quantity' => (int) $product->stock_quantity,
                'low_stock_threshold' => (int) $product->low_stock_threshold,
                'stock_status' => $this->getProductStatus($product),

                'is_published' => (bool) $product->is_published,
                'is_trending' => (bool) $product->is_trending,
                'is_wishlisted' => $isWishlisted,

                // Images
                'images' => $product->images->map(function ($image) {
                    return [
                        'id' => $image->id,
                        'image_url' => asset('storage/' . $image->image),
                        // 'is_primary' => (bool) $image->is_primary,
                        'sort_order' => $image->sort_order,
                    ];
                })->values()->toArray(),
                // 'primary_image_url' => $primaryImage ? asset('storage/' . $primaryImage->image) : null,

                // All variants
                'variants' => $this->formatVariants($product->variants, $product->id, $wishlistIds),
                'product_type' => $this->isComboProduct($product) ? 'combo' : 'single',
                'combo_products' => $this->isComboProduct($product)
                    ? $this->formatComboChildren($product)
                    : [],

                // Selected variant (if any)
            ]
        ];

        return response()->json($response);
    }

    private function getProductAttributes($variants)
    {
        $attributes = [];

        foreach ($variants as $variant) {

            $variantAttributes = $variant->attributes ?? [];

            // Decode JSON if required
            if (is_string($variantAttributes)) {
                $variantAttributes = json_decode($variantAttributes, true);
            }

            if (!is_array($variantAttributes) || empty($variantAttributes)) {
                continue;
            }

            foreach ($variantAttributes as $key => $value) {

                if (!isset($attributes[$key])) {
                    $attributes[$key] = [];
                }

                /*
                 * If value is comma-separated:
                 * "18,24" => ["18", "24"]
                 */
                if (is_string($value) && str_contains($value, ',')) {
                    $values = array_map(
                        'trim',
                        explode(',', $value)
                    );
                } else {
                    $values = [$value];
                }

                foreach ($values as $singleValue) {

                    if (
                        $singleValue !== '' &&
                        !in_array($singleValue, $attributes[$key], true)
                    ) {
                        $attributes[$key][] = $singleValue;
                    }
                }
            }
        }

        return $attributes;
    }





    /**
     * Generate URL-friendly slug
     */
    private function generateSlug($name, $id = null)
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9-]/', '-', $slug);
        $slug = preg_replace('/-+/', '-', $slug);

        if ($id) {
            $slug = $slug . '-' . $id;
        }

        return $slug;
    }

    /**
     * ============================================================
     * OUTBOUND API METHODS
     * For external systems (Commission System)
     * ============================================================
     */

    /**
     * Get products for external systems.
     * Supports pagination, last_sync marker, and filters.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function externalIndex(Request $request)
    {
        $perPage = (int) $request->input('per_page', 50);
        $perPage = min($perPage, 100);

        $lastSync = $request->input('last_sync');

        $query = Product::with(['category', 'taxCategory', 'images'])
            ->where('is_published', true);

        // If last_sync provided, only get updated after that time
        if ($lastSync) {
            $query->where('updated_at', '>', $lastSync);
        }

        $products = $query->orderBy('updated_at', 'desc')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => $products->items()->map(function ($product) {
                return [
                    'id' => $product->id,
                    'product_code' => $product->product_code,
                    'hsn_code' => $product->hsn_code,
                    'name' => $product->name,
                    'description' => $product->description,
                    'specification' => $product->specification,
                    'category' => [
                        'id' => $product->category->id ?? null,
                        'name' => $product->category->title ?? null,
                    ],
                    'tax_category' => [
                        'id' => $product->taxCategory->id ?? null,
                        'name' => $product->taxCategory->name ?? null,
                        'rate' => (float) ($product->taxCategory->rate ?? 0),
                    ],
                    'pricing' => [
                        'retail_price' => (float) $product->retail_price,
                        'retail_mrp' => (float) $product->retail_mrp,
                        'retail_discount_type' => $product->retail_discount_type,
                        'retail_discount_value' => (float) $product->retail_discount_value,
                        'distributor_price' => (float) $product->distributor_price,
                        'distributor_mrp' => (float) $product->distributor_mrp,
                        'distributor_discount_type' => $product->distributor_discount_type,
                        'distributor_discount_value' => (float) $product->distributor_discount_value,
                    ],
                    'stock' => [
                        'quantity' => $product->stock_quantity,
                        'low_stock_threshold' => $product->low_stock_threshold,
                    ],
                    'images' => $product->images->map(function ($image) {
                        return [
                            'id' => $image->id,
                            'url' => asset('storage/' . $image->image),
                            // 'is_primary' => (bool) $image->is_primary,
                            'sort_order' => $image->sort_order,
                        ];
                    }),
                    'status' => [
                        'is_published' => (bool) $product->is_published,
                        'is_trending' => (bool) $product->is_trending,
                        'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
                        'deal_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                        'deal_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),
                    ],
                    'created_at' => $product->created_at->toISOString(),
                    'updated_at' => $product->updated_at->toISOString(),
                ];
            }),
            'meta' => [
                'total' => $products->total(),
                'per_page' => $products->perPage(),
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'last_sync_marker' => $products->items()->isNotEmpty()
                    ? $products->items()->first()->updated_at->toISOString()
                    : null,
            ],
        ]);
    }

    /**
     * Get single product by ID or product_code for external systems.
     *
     * @param Request $request
     * @param string $identifier
     * @return JsonResponse
     */
    public function externalShow(Request $request, string $identifier)
    {
        $product = Product::with(['category', 'taxCategory', 'images'])
            ->where(function ($query) use ($identifier) {
                $query->where('id', $identifier)
                    ->orWhere('product_code', $identifier);
            })
            ->where('is_published', true)
            ->first();

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found.'
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => $product,
        ]);
    }

    // public function markAsDealOfTheDay(Request $request, $id)
    // {
    //     $request->validate([
    //         'sale_type'    => 'required|string',
    //     ]);
    //     $product = Product::find($id);
    //     if (!$product) {
    //         return response()->json(['message' => 'Product not found'], 404);
    //     }

    //     $validator = Validator::make($request->all(), [
    //         'starts_at' => ['nullable', 'date'],
    //         'ends_at' => ['nullable', 'date', 'after:starts_at'],
    //     ]);

    //     if ($validator->fails()) {
    //         return response()->json(['errors' => $validator->errors()], 422);
    //     }

    //     DB::beginTransaction();
    //     try {
    //         $product->update([
    //             'is_deal_of_the_day' => true,
    //             'deal_of_the_day_starts_at' => $request->starts_at ?? now(),
    //             'deal_of_the_day_ends_at' => $request->ends_at ?? now()->addHours(24),
    //             'sale_type' => $request->sale_type,
    //         ]);

    //         DB::commit();
    //         $product->load(['category', 'taxCategory', 'images']);

    //         return response()->json([
    //             'message' => 'Product marked as deal of the day successfully',
    //             'product' => $this->formatProduct($product)
    //         ]);
    //     } catch (\Exception $e) {
    //         DB::rollBack();
    //         Log::error('Failed to mark product as deal of the day:', [
    //             'error' => $e->getMessage()
    //         ]);
    //         return response()->json([
    //             'message' => 'Failed to mark product as deal of the day',
    //             'error' => $e->getMessage()
    //         ], 500);
    //     }
    // }


    public function markAsDealOfTheDay(Request $request, $id)
    {
        $request->validate([
            'sale_type' => 'nullable|string',
            'starts_at' => 'nullable|date',
            'ends_at' => 'nullable|date|after:starts_at',
        ]);

        $product = Product::find($id);

        if (!$product) {
            return response()->json([
                'message' => 'Product not found',
            ], 404);
        }

        DB::beginTransaction();

        try {
            // Toggle deal status
            $isDealOfTheDay = !$product->is_deal_of_the_day;

            if ($isDealOfTheDay) {
                $startsAt = $request->starts_at
                    ? \Carbon\Carbon::parse($request->starts_at)
                    : now();

                $endsAt = $request->ends_at
                    ? \Carbon\Carbon::parse($request->ends_at)
                    : $startsAt->copy()->addHours(24);

                if ($endsAt->lessThanOrEqualTo($startsAt)) {
                    DB::rollBack();

                    return response()->json([
                        'message' => 'The end time must be after the start time.',
                    ], 422);
                }

                $product->update([
                    'is_deal_of_the_day' => true,
                    'deal_of_the_day_starts_at' => $startsAt,
                    'deal_of_the_day_ends_at' => $endsAt,
                    'sale_type' => $request->input('sale_type', 'today_best'),
                ]);
            } else {
                // Disable deal
                $product->update([
                    'is_deal_of_the_day' => false,
                    'sale_type' => 'today_best',
                ]);
            }

            DB::commit();

            $product->refresh()->load([
                'category',
                'taxCategory',
                'images',
            ]);

            $isActiveDeal = (
                (bool) $product->is_deal_of_the_day &&
                $product->deal_of_the_day_starts_at &&
                $product->deal_of_the_day_ends_at &&
                now()->between(
                    $product->deal_of_the_day_starts_at,
                    $product->deal_of_the_day_ends_at
                )
            );

            return response()->json([
                'message' => $isDealOfTheDay
                    ? 'Product marked as deal of the day successfully'
                    : 'Deal of the day disabled successfully',

                'product' => $this->formatProduct($product),

                'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
                'is_active_deal' => (bool) $isActiveDeal,
                'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),
            ]);
        } catch (\Exception $e) {
            DB::rollBack();

            Log::error('Failed to toggle deal of the day:', [
                'product_id' => $id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'message' => 'Failed to toggle deal of the day',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    //   public function createVariant(Request $request, $parent_product_id)
    // {
    //     // Merge route parameter into the request so it can be validated.
    //     dd($parent_product_id);
    //     $request->merge([
    //         'parent_product_id' => $parent_product_id,
    //     ]);

    //     // -----------------------------------------------------------------
    //     // 1. Validation
    //     // -----------------------------------------------------------------
    //     try {
    //         $validated = $request->validate([
    //             'parent_product_id' => 'required|integer|exists:products,id',
    //             'product_id'        => [
    //                 'required',
    //                 'integer',
    //                 'different:parent_product_id',
    //                 'exists:products,id',
    //                 'unique:product_variants,variant_product_id',
    //             ],
    //             'hax_color'         => 'required|string|max:50',
    //             'images'            => 'nullable|array|max:20',
    //             'images.*'          => 'required|image|mimes:jpg,jpeg,png,webp|max:5120',
    //         ]);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Validation failed.',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     }

    //     // -----------------------------------------------------------------
    //     // 2. Normalize uploaded files
    //     // -----------------------------------------------------------------
    //     $images = $request->file('images') ?? [];

    //     if (! is_array($images)) {
    //         $images = [$images];
    //     }

    //     // Filter out any null entries (defensive).
    //     $images = array_values(array_filter($images));

    //     $uploadedPaths = [];
    //     $variant       = null;

    //     // -----------------------------------------------------------------
    //     // 3. Transaction — create variant + images
    //     //    Any failure here MUST be rolled back and files cleaned up.
    //     // -----------------------------------------------------------------
    //     try {
    //         $variant = DB::transaction(function () use ($validated, $images, &$uploadedPaths) {
    //             $variant = ProductVariant::create([
    //                 'parent_product_id'         => $validated['parent_product_id'],
    //                 'product_id' => $validated['product_id'],
    //                 'hax_color'          => $validated['hax_color'],
    //             ]);

    //             foreach ($images as $index => $image) {
    //                 $path            = $image->store('variant-images', 'public');
    //                 $uploadedPaths[] = $path;

    //                 VariantImage::create([
    //                     'variant_id' => $variant->id,
    //                     'image'      => $path,
    //                     'sort_order' => $index + 1,
    //                     'is_primary' => $index === 0,
    //                 ]);
    //             }

    //             return $variant;
    //         });
    //     } catch (Throwable $e) {
    //         // Transaction failed → safe to delete all files we uploaded.
    //         foreach ($uploadedPaths as $path) {
    //             Storage::disk('public')->delete($path);
    //         }

    //         report($e);

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Unable to attach product as a variant.',
    //         ], 500);
    //     }

    //     // -----------------------------------------------------------------
    //     // 4. Post-commit work (DB is committed — DO NOT delete files here)
    //     // -----------------------------------------------------------------
    //     try {
    //         $variant->load('images');

    //         $variant->images->transform(function ($image) {
    //             $image->image_url = asset('storage/' . $image->image);
    //             return $image;
    //         });
    //     } catch (Throwable $e) {
    //         // The variant was created successfully, but we couldn't build
    //         // the response payload. Log it, but still return success.
    //         report($e);

    //         return response()->json([
    //             'success' => true,
    //             'message' => 'Product attached as a variant successfully, but response enrichment failed.',
    //             'data'    => $variant,
    //         ], 201);
    //     }

    //     return response()->json([
    //         'success' => true,
    //         'message' => 'Product attached as a variant successfully.',
    //         'data'    => $variant,
    //     ], 201);
    // }

    // public function getDealOfTheDayProducts($wishlistIds = [])
    // {
    //     $now = now();

    //     $products = Product::with([
    //         'category',
    //         'taxCategory',
    //         'images',
    //         'variants.images',
    //     ])
    //         ->where('is_deal_of_the_day', true)
    //         ->where('is_published', true)
    //         ->where('stock_quantity', '>', 0)
    //         ->whereNotNull('deal_of_the_day_starts_at')
    //         ->whereNotNull('deal_of_the_day_ends_at')
    //         ->where('deal_of_the_day_starts_at', '<=', $now)
    //         ->where('deal_of_the_day_ends_at', '>=', $now)
    //         ->orderBy('trending_sort_order')
    //         ->get();

    //     return $products->map(function ($product) use ($wishlistIds, $now) {

    //         // Get product image or fallback to variant image
    //         $primaryImage = $product->images
    //             ->where('is_primary', true)
    //             ->first() ?? $product->images->first();

    //         if (!$primaryImage) {
    //             $firstVariant = $product->variants->first();

    //             if ($firstVariant) {
    //                 $variantImage = $firstVariant->images
    //                     ->where('is_primary', true)
    //                     ->first() ?? $firstVariant->images->first();

    //                 if ($variantImage) {
    //                     $primaryImage = (object) [
    //                         'image' => $variantImage->image,
    //                         'is_primary' => $variantImage->is_primary,
    //                         'sort_order' => $variantImage->sort_order,
    //                     ];
    //                 }
    //             }
    //         }

    //         $isActiveDeal = (
    //             (bool) $product->is_deal_of_the_day
    //             && $product->deal_of_the_day_starts_at
    //             && $product->deal_of_the_day_ends_at
    //             && $now->between(
    //                 $product->deal_of_the_day_starts_at,
    //                 $product->deal_of_the_day_ends_at
    //             )
    //         );

    //         return [
    //             'id' => $product->id,
    //             'product_code' => $product->product_code,
    //             'name' => $product->name,
    //             'slug' => $product->slug,
    //             'description' => $product->description,

    //             // Category details
    //             'category' => $product->category ? [
    //                 'id' => $product->category->id,
    //                 'name' => $product->category->title,
    //                 'slug' => $product->category->slug,
    //                 'description' => $product->category->description,
    //             ] : null,

    //             // Deal status
    //             'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
    //             'is_active_deal' => (bool) $isActiveDeal,
    //             'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
    //             'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),

    //             // Retail pricing
    //             'retail_mrp' => $product->retail_mrp,
    //             'retail_price' => $product->retail_price,
    //             'retail_discount_type' => $product->retail_discount_type,
    //             'retail_discount_value' => $product->retail_discount_value,
    //             'retail_discount_amount' => $product->retail_mrp - $product->retail_price,
    //             'retail_discount_percentage' => $product->retail_mrp > 0
    //                 ? round(
    //                     (($product->retail_mrp - $product->retail_price)
    //                         / $product->retail_mrp) * 100,
    //                     2
    //                 )
    //                 : 0,

    //             // Distributor pricing
    //             'distributor_mrp' => $product->distributor_mrp,
    //             'distributor_price' => $product->distributor_price,
    //             'distributor_discount_type' => $product->distributor_discount_type,
    //             'distributor_discount_value' => $product->distributor_discount_value,
    //             'distributor_discount_amount' => $product->distributor_mrp !== null
    //                 && $product->distributor_price !== null
    //                 ? $product->distributor_mrp - $product->distributor_price
    //                 : null,
    //             'distributor_discount_percentage' => $product->distributor_mrp !== null
    //                 && $product->distributor_price !== null
    //                 && $product->distributor_mrp > 0
    //                 ? round(
    //                     (($product->distributor_mrp - $product->distributor_price)
    //                         / $product->distributor_mrp) * 100,
    //                     2
    //                 )
    //                 : null,

    //             // Stock and status
    //             'stock_quantity' => (int) $product->stock_quantity,
    //             'stock_status' => $this->getProductStatus($product),
    //             'is_published' => (bool) $product->is_published,

    //             // Product or variant image
    //             'image' => $primaryImage ? [
    //                 'id' => $primaryImage->id ?? null,
    //                 'image_url' => asset('storage/' . $primaryImage->image),
    //                 'is_primary' => (bool) ($primaryImage->is_primary ?? false),
    //             ] : null,

    //             'primary_image_url' => $primaryImage
    //                 ? asset('storage/' . $primaryImage->image)
    //                 : null,
    //         ];
    //     })->values()->toArray();
    // }
    // public function getDealOfTheDayProducts($wishlistIds = [])
    // {
    //     $now = now();

    //     $baseQuery = Product::with([
    //         'category',
    //         'taxCategory',
    //         'images',
    //         'variants.images',
    //     ])
    //         ->where('is_published', true)
    //         ->where('stock_quantity', '>', 0);

    //     /*
    // |--------------------------------------------------------------------------
    // | 1. Get active admin-configured Deal of the Day products
    // |--------------------------------------------------------------------------
    // */
    //     $products = (clone $baseQuery)
    //         ->where('is_deal_of_the_day', true)
    //         ->whereNotNull('deal_of_the_day_starts_at')
    //         ->whereNotNull('deal_of_the_day_ends_at')
    //         ->where('deal_of_the_day_starts_at', '<=', $now)
    //         ->where('deal_of_the_day_ends_at', '>=', $now)
    //         ->orderBy('trending_sort_order')
    //         ->get();

    //     /*
    // |--------------------------------------------------------------------------
    // | 2. If no active deal exists, get the top 2 highest-discount products
    // |--------------------------------------------------------------------------
    // */
    //     if ($products->isEmpty()) {
    //         $products = (clone $baseQuery)
    //             ->whereNotNull('retail_mrp')
    //             ->whereNotNull('retail_price')
    //             ->where('retail_mrp', '>', 0)
    //             ->whereColumn('retail_price', '<', 'retail_mrp')
    //             ->orderByRaw(
    //                 '((retail_mrp - retail_price) / retail_mrp) DESC'
    //             )
    //             ->orderBy('id', 'DESC')
    //             ->limit(2)
    //             ->get();
    //     }

    //     /*
    // |--------------------------------------------------------------------------
    // | 3. Format products response
    // |--------------------------------------------------------------------------
    // */
    //     return $products->map(function ($product) use ($wishlistIds, $now) {

    //         // Get primary product image, or fallback to first product image.
    //         $primaryImage = $product->images
    //             ->where('is_primary', true)
    //             ->first() ?? $product->images->first();

    //         // If product has no image, use the first variant's image.
    //         if (!$primaryImage) {
    //             $firstVariant = $product->variants->first();

    //             if ($firstVariant) {
    //                 $variantImage = $firstVariant->images
    //                     ->where('is_primary', true)
    //                     ->first() ?? $firstVariant->images->first();

    //                 if ($variantImage) {
    //                     $primaryImage = (object) [
    //                         'id' => null,
    //                         'image' => $variantImage->image,
    //                         'is_primary' => $variantImage->is_primary,
    //                         'sort_order' => $variantImage->sort_order,
    //                     ];
    //                 }
    //             }
    //         }

    //         $isActiveDeal = (
    //             (bool) $product->is_deal_of_the_day
    //             && $product->deal_of_the_day_starts_at
    //             && $product->deal_of_the_day_ends_at
    //             && $now->between(
    //                 $product->deal_of_the_day_starts_at,
    //                 $product->deal_of_the_day_ends_at
    //             )
    //         );

    //         // Calculate retail discount safely.
    //         $retailMrp = (float) ($product->retail_mrp ?? 0);
    //         $retailPrice = (float) ($product->retail_price ?? 0);

    //         $retailDiscountAmount = $retailMrp - $retailPrice;

    //         $retailDiscountPercentage = $retailMrp > 0
    //             ? round(($retailDiscountAmount / $retailMrp) * 100, 2)
    //             : 0;

    //         // Calculate distributor discount safely.
    //         $distributorMrp = $product->distributor_mrp;
    //         $distributorPrice = $product->distributor_price;

    //         $distributorDiscountAmount = (
    //             $distributorMrp !== null && $distributorPrice !== null
    //         )
    //             ? (float) $distributorMrp - (float) $distributorPrice
    //             : null;

    //         $distributorDiscountPercentage = (
    //             $distributorMrp !== null
    //             && $distributorPrice !== null
    //             && (float) $distributorMrp > 0
    //         )
    //             ? round(
    //                 (
    //                     ((float) $distributorMrp - (float) $distributorPrice)
    //                     / (float) $distributorMrp
    //                 ) * 100,
    //                 2
    //             )
    //             : null;

    //         return [
    //             'id' => $product->id,
    //             'product_code' => $product->product_code,
    //             'name' => $product->name,
    //             'slug' => $product->slug,
    //             'description' => $product->description,
    //             'allowed_purchsed' => $product->allowed_purchsed,

    //             // Category details
    //             'category' => $product->category ? [
    //                 'id' => $product->category->id,
    //                 'name' => $product->category->title,
    //                 'slug' => $product->category->slug,
    //                 'description' => $product->category->description,
    //             ] : null,

    //             // Deal status
    //             'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
    //             'is_active_deal' => (bool) $isActiveDeal,

    //             // True when the product is returned by the automatic fallback.
    //             'is_default_deal' => !(bool) $isActiveDeal,

    //             'deal_of_the_day_starts_at' =>
    //             $product->deal_of_the_day_starts_at?->toISOString(),

    //             'deal_of_the_day_ends_at' =>
    //             $product->deal_of_the_day_ends_at?->toISOString(),

    //             // Retail pricing
    //             'retail_mrp' => $product->retail_mrp,
    //             'retail_price' => $product->retail_price,
    //             'retail_discount_type' => $product->retail_discount_type,
    //             'retail_discount_value' => $product->retail_discount_value,
    //             'retail_discount_amount' => round($retailDiscountAmount, 2),
    //             'retail_discount_percentage' => $retailDiscountPercentage,

    //             // Distributor pricing
    //             'distributor_mrp' => $product->distributor_mrp,
    //             'distributor_price' => $product->distributor_price,
    //             'distributor_discount_type' =>
    //             $product->distributor_discount_type,

    //             'distributor_discount_value' =>
    //             $product->distributor_discount_value,

    //             'distributor_discount_amount' =>
    //             $distributorDiscountAmount !== null
    //                 ? round($distributorDiscountAmount, 2)
    //                 : null,

    //             'distributor_discount_percentage' =>
    //             $distributorDiscountPercentage,

    //             // Stock and status
    //             'stock_quantity' => (int) $product->stock_quantity,
    //             'stock_status' => $this->getProductStatus($product),
    //             'is_published' => (bool) $product->is_published,

    //             // Product or variant image
    //             'image' => $primaryImage ? [
    //                 'id' => $primaryImage->id ?? null,
    //                 'image_url' => asset('storage/' . $primaryImage->image),
    //                 'is_primary' => (bool) ($primaryImage->is_primary ?? false),
    //             ] : null,

    //             'primary_image_url' => $primaryImage
    //                 ? asset('storage/' . $primaryImage->image)
    //                 : null,
    //         ];
    //     })->values()->toArray();
    // }

    public function getDealOfTheDayProducts($wishlistIds = [])
    {
        $now = now();

        $baseQuery = Product::with([
            'category',
            'taxCategory',
            'images',
            'variants.images',
        ])
            ->where('is_published', true)
            ->where('stock_quantity', '>', 0);

        /*
    |--------------------------------------------------------------------------
    | 1. Get active admin-configured Deal of the Day products
    |--------------------------------------------------------------------------
    */
        $products = (clone $baseQuery)
            ->where('is_deal_of_the_day', true)
            ->whereNotNull('deal_of_the_day_starts_at')
            ->whereNotNull('deal_of_the_day_ends_at')
            ->where('deal_of_the_day_starts_at', '<=', $now)
            ->where('deal_of_the_day_ends_at', '>=', $now)
            ->orderBy('trending_sort_order')
            ->get();

        /*
    |--------------------------------------------------------------------------
    | 2. If no active deal exists, get top 2 discounted products
    |    based on customer/distributor pricing
    |--------------------------------------------------------------------------
    */
        if ($products->isEmpty()) {

            $isDistributor = auth()->user()?->account_type === 'distributor';

            $mrpColumn = $isDistributor
                ? 'distributor_mrp'
                : 'retail_mrp';

            $priceColumn = $isDistributor
                ? 'distributor_price'
                : 'retail_price';

            /*
        |--------------------------------------------------------------------------
        | 2.1 Get products with the highest discount percentage
        |--------------------------------------------------------------------------
        */
            $products = (clone $baseQuery)
                ->whereNotNull($mrpColumn)
                ->whereNotNull($priceColumn)
                ->where($mrpColumn, '>', 0)
                ->whereColumn($priceColumn, '<', $mrpColumn)
                ->orderByRaw(
                    "(($mrpColumn - $priceColumn) / $mrpColumn) DESC"
                )
                ->orderBy('id', 'DESC')
                ->limit(2)
                ->get();

            /*
        |--------------------------------------------------------------------------
        | 2.2 If no discounted products exist, get highest-priced products
        |--------------------------------------------------------------------------
        */
            if ($products->isEmpty()) {

                $products = (clone $baseQuery)
                    ->whereNotNull($priceColumn)
                    ->orderBy($priceColumn, 'DESC')
                    ->orderBy('id', 'DESC')
                    ->limit(2)
                    ->get();
            }
        }

        /*
    |--------------------------------------------------------------------------
    | 3. Format products response
    |--------------------------------------------------------------------------
    */
        return $products->map(function ($product) use ($wishlistIds, $now) {

            // Get primary product image, or fallback to first product image.
            $primaryImage = $product->images
                ->where('is_primary', true)
                ->first() ?? $product->images->first();

            // If product has no image, use the first variant's image.
            if (!$primaryImage) {
                $firstVariant = $product->variants->first();

                if ($firstVariant) {
                    $variantImage = $firstVariant->images
                        ->where('is_primary', true)
                        ->first() ?? $firstVariant->images->first();

                    if ($variantImage) {
                        $primaryImage = (object) [
                            'id' => null,
                            'image' => $variantImage->image,
                            'is_primary' => $variantImage->is_primary,
                            'sort_order' => $variantImage->sort_order,
                        ];
                    }
                }
            }

            $isActiveDeal = (
                (bool) $product->is_deal_of_the_day
                && $product->deal_of_the_day_starts_at
                && $product->deal_of_the_day_ends_at
                && $now->between(
                    $product->deal_of_the_day_starts_at,
                    $product->deal_of_the_day_ends_at
                )
            );

            // Calculate retail discount safely.
            $retailMrp = (float) ($product->retail_mrp ?? 0);
            $retailPrice = (float) ($product->retail_price ?? 0);

            $retailDiscountAmount = $retailMrp - $retailPrice;

            $retailDiscountPercentage = $retailMrp > 0
                ? round(($retailDiscountAmount / $retailMrp) * 100, 2)
                : 0;

            // Calculate distributor discount safely.
            $distributorMrp = $product->distributor_mrp;
            $distributorPrice = $product->distributor_price;

            $distributorDiscountAmount = (
                $distributorMrp !== null && $distributorPrice !== null
            )
                ? (float) $distributorMrp - (float) $distributorPrice
                : null;

            $distributorDiscountPercentage = (
                $distributorMrp !== null
                && $distributorPrice !== null
                && (float) $distributorMrp > 0
            )
                ? round(
                    (
                        ((float) $distributorMrp - (float) $distributorPrice)
                        / (float) $distributorMrp
                    ) * 100,
                    2
                )
                : null;

            return [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'name' => $product->name,
                'slug' => $product->slug,
                'description' => $product->description,
                'allowed_purchsed' => $product->allowed_purchsed,

                // Category details
                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->title,
                    'slug' => $product->category->slug,
                    'description' => $product->category->description,
                ] : null,

                // Deal status
                'is_deal_of_the_day' => (bool) $product->is_deal_of_the_day,
                'is_active_deal' => (bool) $isActiveDeal,

                // True when product is returned by automatic fallback.
                'is_default_deal' => !(bool) $isActiveDeal,

                'deal_of_the_day_starts_at' =>
                $product->deal_of_the_day_starts_at?->toISOString(),

                'deal_of_the_day_ends_at' =>
                $product->deal_of_the_day_ends_at?->toISOString(),

                // Retail pricing
                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price,
                'retail_discount_type' => $product->retail_discount_type,
                'retail_discount_value' => $product->retail_discount_value,
                'retail_discount_amount' => round($retailDiscountAmount, 2),
                'retail_discount_percentage' => $retailDiscountPercentage,

                // Distributor pricing
                'distributor_mrp' => $product->distributor_mrp,
                'distributor_price' => $product->distributor_price,
                'distributor_discount_type' =>
                $product->distributor_discount_type,

                'distributor_discount_value' =>
                $product->distributor_discount_value,

                'distributor_discount_amount' =>
                $distributorDiscountAmount !== null
                    ? round($distributorDiscountAmount, 2)
                    : null,

                'distributor_discount_percentage' =>
                $distributorDiscountPercentage,

                // Stock and status
                'stock_quantity' => (int) $product->stock_quantity,
                'stock_status' => $this->getProductStatus($product),
                'is_published' => (bool) $product->is_published,

                // Product or variant image
                'image' => $primaryImage ? [
                    'id' => $primaryImage->id ?? null,
                    'image_url' => asset('storage/' . $primaryImage->image),
                    'is_primary' => (bool) ($primaryImage->is_primary ?? false),
                ] : null,

                'primary_image_url' => $primaryImage
                    ? asset('storage/' . $primaryImage->image)
                    : null,
            ];
        })->values()->toArray();
    }



    public function removeDealOfTheDay($id)
    {
        $product = Product::find($id);
        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        DB::beginTransaction();
        try {
            $product->update([
                'is_deal_of_the_day' => false,
                'deal_of_the_day_starts_at' => null,
                'deal_of_the_day_ends_at' => null,
            ]);

            DB::commit();
            $product->load(['category', 'taxCategory', 'images']);

            return response()->json([
                'message' => 'Product removed from deal of the day successfully',
                'product' => $this->formatProduct($product)
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Failed to remove product from deal of the day:', [
                'error' => $e->getMessage()
            ]);
            return response()->json([
                'message' => 'Failed to remove product from deal of the day',
                'error' => $e->getMessage()
            ], 500);
        }
    }

    public function getTopDiscountedProducts(Request $request)
    {
        $limit = $request->get('limit', 10);
        $type = $request->get('type', 'all');
        $now = now();

        $products = Product::with(['category', 'images', 'variants.images'])
            ->where('is_published', true)
            ->where('sale_type', 'limited')
            ->where(function ($query) use ($now) {
                $query->where(function ($q) use ($now) {
                    $q->whereNull('deal_of_the_day_starts_at')
                        ->orWhere('deal_of_the_day_starts_at', '<=', $now);
                })->where(function ($q) use ($now) {
                    $q->whereNull('deal_of_the_day_ends_at')
                        ->orWhere('deal_of_the_day_ends_at', '>=', $now);
                });
            })
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('retail_mrp', '>', 0)
                        ->whereColumn('retail_price', '<', 'retail_mrp');
                })->orWhere(function ($q) {
                    $q->where('distributor_mrp', '>', 0)
                        ->whereColumn('distributor_price', '<', 'distributor_mrp');
                });
            })
            ->get();

        // Calculate discount percentages and sort
        $productsWithDiscounts = $products->map(function ($product) use ($type) {
            $retailDiscount = $this->calculateDiscountPercentage($product, 'retail');
            $distributorDiscount = $this->calculateDiscountPercentage($product, 'distributor');

            $maxDiscount = max($retailDiscount, $distributorDiscount);

            $discountType = 'none';
            if ($retailDiscount > 0 && $distributorDiscount > 0) {
                $discountType = 'both';
            } elseif ($retailDiscount > 0) {
                $discountType = 'retail';
            } elseif ($distributorDiscount > 0) {
                $discountType = 'distributor';
            }

            return [
                'product' => $product,
                'retail_discount' => $retailDiscount,
                'distributor_discount' => $distributorDiscount,
                'max_discount' => $maxDiscount,
                'discount_type' => $discountType,
            ];
        });

        // Filter by type
        if ($type === 'retail') {
            $productsWithDiscounts = $productsWithDiscounts->filter(function ($item) {
                return $item['retail_discount'] > 0;
            });
        } elseif ($type === 'distributor') {
            $productsWithDiscounts = $productsWithDiscounts->filter(function ($item) {
                return $item['distributor_discount'] > 0;
            });
        }

        // Sort and limit
        $productsWithDiscounts = $productsWithDiscounts->sortByDesc('max_discount')
            ->values()
            ->take($limit);

        // Format response
        $formattedProducts = $productsWithDiscounts->map(function ($item) {
            $product = $item['product'];

            // Get image URL with fallback to variant
            $imageUrl = null;
            $primaryImage = $product->images->where('is_primary', true)->first()
                ?? $product->images->first();

            if ($primaryImage) {
                $imageUrl = asset('storage/' . $primaryImage->image);
            } else {
                $firstVariant = $product->variants->first();
                if ($firstVariant) {
                    $variantImage = $firstVariant->images->where('is_primary', true)->first()
                        ?? $firstVariant->images->first();
                    if ($variantImage) {
                        $imageUrl = asset('storage/' . $variantImage->image);
                    }
                }
            }

            return [
                'id' => $product->id,
                'product_code' => $product->product_code,
                'name' => $product->name,
                'slug' => $product->slug,

                'category' => $product->category ? [
                    'id' => $product->category->id,
                    'name' => $product->category->title,
                ] : null,

                'is_deal_of_the_day' => true,
                'is_active_deal' => $product->isActiveDealOfTheDay(),
                'deal_of_the_day_starts_at' => $product->deal_of_the_day_starts_at?->toISOString(),
                'deal_of_the_day_ends_at' => $product->deal_of_the_day_ends_at?->toISOString(),

                'retail_mrp' => $product->retail_mrp,
                'retail_price' => $product->retail_price,
                'retail_discount_percentage' => $item['retail_discount'],
                'retail_discount_amount' => (float) $product->retail_mrp - (float) $product->retail_price,

                'distributor_mrp' => $product->distributor_mrp,
                'distributor_price' => $product->distributor_price,
                'distributor_discount_percentage' => $item['distributor_discount'],
                'distributor_discount_amount' => $product->distributor_mrp && $product->distributor_price
                    ? (float) $product->distributor_mrp - (float) $product->distributor_price
                    : 0,

                'image_url' => $imageUrl,
            ];
        });

        return response()->json([
            'data' => $formattedProducts,
            'meta' => [
                'total' => $formattedProducts->count(),
                'limit' => $limit,
                'type' => $type,
            ]
        ]);
    }

    protected function calculateDiscountPercentage($product, $type = 'retail')
    {
        if ($type === 'retail') {
            if ($product->retail_mrp > 0 && $product->retail_price < $product->retail_mrp) {
                return round((($product->retail_mrp - $product->retail_price) / $product->retail_mrp) * 100, 2);
            }
            return 0;
        } elseif ($type === 'distributor') {
            if ($product->distributor_mrp > 0 && $product->distributor_price < $product->distributor_mrp) {
                return round((($product->distributor_mrp - $product->distributor_price) / $product->distributor_mrp) * 100, 2);
            }
            return 0;
        }
        return 0;
    }



    private function sendBackInStockNotifications($productId = null, $variantId = null)
    {
        try {
            $query = NotifyMe::where('notified', false);

            if ($variantId) {
                $query->where('variant_id', $variantId);
            } elseif ($productId) {
                $query->where('product_id', $productId)->whereNull('variant_id');
            }

            $notifications = $query->get();

            foreach ($notifications as $notification) {
                // Send email
                // Mail::send('emails.back_in_stock', [
                //     'user' => $notification->user,
                //     'product' => $notification->product,
                //     'variant' => $notification->variant
                // ], function ($message) use ($notification) {
                //     $message->to($notification->user->email)
                //         ->subject('Item is Back in Stock!');
                // });
                Mail::mailer('mailgun')->send('emails.back_in_stock', [
                    'user' => $notification->user,
                    'product' => $notification->product,
                    'variant' => $notification->variant
                ], function ($message) use ($notification) {
                    $message->to($notification->user->email)
                        ->subject('Item is Back in Stock!');
                });

                // Mark as notified
                $notification->update(['notified' => true]);
            }

            Log::info("Sent " . count($notifications) . " back in stock notifications");
        } catch (\Exception $e) {
            Log::error("Failed to send back in stock notifications: " . $e->getMessage());
        }
    }

    // public function updateStock(Request $request)
    // {
    //     try {
    //         $validator = \Illuminate\Support\Facades\Validator::make(
    //             $request->all(),
    //             [
    //                 'product_id' => 'required|exists:products,id',

    //                 // Variants array (optional - only when updating variants)
    //                 'variants' => 'nullable|array',
    //                 'variants.*.id' => 'required_with:variants|exists:product_variants,id',
    //                 'variants.*.stock_quantity' => 'required_with:variants|integer|min:0',

    //                 // Direct stock update (optional - can update parent product directly)
    //                 'stock_quantity' => 'nullable|integer|min:0',

    //                 // Operation type
    //                 'operation' => 'nullable|in:set,add,subtract',
    //             ],
    //             [
    //                 'product_id.required' => 'Product ID is required',
    //                 'product_id.exists' => 'Product not found',
    //                 'variants.*.id.exists' => 'One or more variants not found',
    //                 'variants.*.stock_quantity.min' => 'Variant stock cannot be negative',
    //                 'stock_quantity.min' => 'Stock quantity cannot be negative',
    //                 'operation.in' => 'Operation must be set, add, or subtract',
    //             ]
    //         );

    //         if ($validator->fails()) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Validation failed',
    //                 'errors' => $validator->errors()
    //             ], 422);
    //         }

    //         $validated = $validator->validated();

    //         $productId = $validated['product_id'];

    //         $product = Product::findOrFail($productId);

    //         DB::beginTransaction();

    //         // ============================================================
    //         // CASE 1: UPDATE VARIANTS
    //         // ============================================================

    //         if (isset($validated['variants']) && !empty($validated['variants'])) {

    //             // Operation is required for variants
    //             if (!isset($validated['operation'])) {
    //                 DB::rollBack();

    //                 return response()->json([
    //                     'success' => false,
    //                     'message' => 'Operation is required when updating variants'
    //                 ], 400);
    //             }

    //             $operation = $validated['operation'];

    //             $variantsData = $validated['variants'];

    //             $updatedVariants = [];

    //             $totalVariants = count($variantsData);

    //             // Verify all variants belong to this product
    //             $variantIds = collect($variantsData)
    //                 ->pluck('id')
    //                 ->toArray();

    //             $existingVariants = ProductVariant::whereIn('id', $variantIds)
    //                 ->where('product_id', $productId)
    //                 ->get()
    //                 ->keyBy('id');

    //             if ($existingVariants->count() != $totalVariants) {
    //                 DB::rollBack();

    //                 return response()->json([
    //                     'success' => false,
    //                     'message' => 'One or more variants do not belong to this product'
    //                 ], 400);
    //             }

    //             /*
    //          * Keep track of how much stock was actually added.
    //          *
    //          * Example:
    //          * Variant 1 -> add 10
    //          * Variant 2 -> add 20
    //          *
    //          * totalAddedQuantity = 30
    //          */
    //             $totalAddedQuantity = 0;

    //             // Update each variant
    //             foreach ($variantsData as $variantData) {

    //                 $variant = $existingVariants[$variantData['id']];

    //                 $oldStock = $variant->stock_quantity;

    //                 $quantity = $variantData['stock_quantity'];

    //                 // Apply operation
    //                 switch ($operation) {

    //                     case 'set':

    //                         $newStock = $quantity;

    //                         break;

    //                     case 'add':

    //                         $newStock = $oldStock + $quantity;

    //                         // Track only added quantity
    //                         $totalAddedQuantity += $quantity;

    //                         break;

    //                     case 'subtract':

    //                         $newStock = $oldStock - $quantity;

    //                         break;

    //                     default:

    //                         DB::rollBack();

    //                         return response()->json([
    //                             'success' => false,
    //                             'message' => 'Invalid operation type'
    //                         ], 400);
    //                 }

    //                 // Validate stock is not negative
    //                 if ($newStock < 0) {

    //                     DB::rollBack();

    //                     return response()->json([
    //                         'success' => false,
    //                         'message' => "Stock cannot be negative for variant ID {$variantData['id']}. Current: {$oldStock}, Operation: {$operation}, Quantity: {$quantity}"
    //                     ], 400);
    //                 }

    //                 // Update variant stock
    //                 $variant->stock_quantity = $newStock;

    //                 $variant->save();

    //                 $updatedVariants[] = [
    //                     'id' => $variant->id,
    //                     'sku' => $variant->sku,
    //                     'attributes' => $variant->attributes,
    //                     'old_stock' => $oldStock,
    //                     'operation' => $operation,
    //                     'quantity' => $quantity,
    //                     'new_stock' => $newStock,
    //                 ];
    //             }

    //             // ============================================================
    //             // UPDATE PARENT PRODUCT STOCK
    //             // ============================================================

    //             // Existing function updates product stock based on variants
    //             $totalStock = $this->updateProductStock($productId);

    //             $product->refresh();

    //             // ============================================================
    //             // UPDATE TOTAL ADDED QUANTITY
    //             // ============================================================

    //             if ($operation === 'add' && $totalAddedQuantity > 0) {

    //                 $product->total_added_quantity =
    //                     ($product->total_added_quantity ?? 0) + $totalAddedQuantity;

    //                 $product->save();
    //             }

    //             $product->refresh();

    //             $result = $this->bulkUpdateVariantsWithOperation(
    //                 $variantsData,
    //                 $operation
    //             );

    //             DB::commit();

    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'Variant stocks updated successfully',

    //                 'data' => [
    //                     'product' => [
    //                         'id' => $product->id,
    //                         'name' => $product->name,
    //                         'total_stock' => $totalStock,
    //                         'total_added_quantity' => $product->total_added_quantity,
    //                         'has_variants' => true,
    //                     ],

    //                     'total_updated' => $totalVariants,

    //                     'operation' => $operation,

    //                     'updated_variants' => $updatedVariants,
    //                 ],

    //                 'timestamp' => now()->toISOString()
    //             ]);
    //         }

    //         // ============================================================
    //         // CASE 2: UPDATE PARENT PRODUCT STOCK
    //         // ============================================================

    //         if (!isset($validated['stock_quantity'])) {

    //             DB::rollBack();

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Stock quantity is required when not updating variants'
    //             ], 400);
    //         }

    //         $oldStock = $product->stock_quantity;

    //         $quantity = $validated['stock_quantity'];

    //         $operation = $validated['operation'] ?? 'set';

    //         // Apply operation
    //         switch ($operation) {

    //             case 'add':

    //                 $newStock = $oldStock + $quantity;

    //                 break;

    //             case 'subtract':

    //                 $newStock = $oldStock - $quantity;

    //                 break;

    //             case 'set':

    //             default:

    //                 $newStock = $quantity;

    //                 break;
    //         }

    //         // Validate negative stock
    //         if ($newStock < 0) {

    //             DB::rollBack();

    //             return response()->json([
    //                 'success' => false,
    //                 'message' => "Stock cannot be negative. Current: {$oldStock}, New: {$newStock}"
    //             ], 400);
    //         }

    //         // ============================================================
    //         // UPDATE PRODUCT STOCK
    //         // ============================================================

    //         $product->stock_quantity = $newStock;

    //         // ============================================================
    //         // UPDATE TOTAL ADDED QUANTITY
    //         // ============================================================

    //         /*
    //      * Only "add" operation increases total_added_quantity.
    //      *
    //      * Example:
    //      * Current stock = 100
    //      * Add 20
    //      *
    //      * stock_quantity = 120
    //      * total_added_quantity = previous total + 20
    //      */
    //         if ($operation === 'add') {

    //             $product->total_added_quantity =
    //                 ($product->total_added_quantity ?? 0) + $quantity;
    //         }

    //         $product->save();

    //         // Back in stock notification
    //         if ($oldStock == 0 && $newStock > 0) {
    //             $this->sendBackInStockNotifications($productId, null);
    //         }

    //         // If product has variants
    //         if ($product->variants()->count() > 0) {

    //             // For now, parent product stock is updated independently.
    //             // Variants remain unchanged.
    //         }

    //         DB::commit();

    //         return response()->json([
    //             'success' => true,

    //             'message' => 'Product stock updated successfully',

    //             'data' => [
    //                 'product' => [
    //                     'id' => $product->id,

    //                     'name' => $product->name,

    //                     'old_stock' => $oldStock,

    //                     'new_stock' => $newStock,

    //                     'total_added_quantity' => $product->total_added_quantity,

    //                     'operation' => $operation,

    //                     'has_variants' => $product->variants()->count() > 0,
    //                 ]
    //             ],

    //             'timestamp' => now()->toISOString()
    //         ]);
    //     } catch (\Exception $e) {

    //         DB::rollBack();

    //         Log::error('Stock update failed: ' . $e->getMessage(), [
    //             'trace' => $e->getTraceAsString(),
    //             'request' => $request->all()
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Failed to update stock',
    //             'error' => config('app.debug')
    //                 ? $e->getMessage()
    //                 : 'Internal server error'
    //         ], 500);
    //     }
    // }
    public function updateStock(Request $request)
    {
        try {
            $validator = \Illuminate\Support\Facades\Validator::make(
                $request->all(),
                [
                    'product_id' => 'required|exists:products,id',

                    // Variants array (optional - only when updating variants)
                    'variants' => 'nullable|array',
                    'variants.*.id' => 'required_with:variants|exists:product_variants,id',
                    'variants.*.stock_quantity' => 'required_with:variants|integer|min:0',

                    // Direct stock update (optional - can update parent product directly)
                    'stock_quantity' => 'nullable|integer|min:0',

                    // Operation type
                    'operation' => 'nullable|in:set,add,subtract',

                    // ============================================================
                    // MANUAL STOCK ADJUSTMENT (operation-based)
                    // ============================================================
                    'manual_stock_adjustment' => 'nullable|integer|min:0',
                    'manual_stock_adjustment_operation' => 'nullable|in:add,subtract|required_with:manual_stock_adjustment',
                    'reason_for_stock_adjustment' => 'nullable|string|max:2000',
                ],
                [
                    'product_id.required' => 'Product ID is required',
                    'product_id.exists' => 'Product not found',
                    'variants.*.id.exists' => 'One or more variants not found',
                    'variants.*.stock_quantity.min' => 'Variant stock cannot be negative',
                    'stock_quantity.min' => 'Stock quantity cannot be negative',
                    'operation.in' => 'Operation must be set, add, or subtract',
                    'manual_stock_adjustment_operation.in' => 'Manual adjustment operation must be add or subtract',
                    'manual_stock_adjustment_operation.required_with' => 'Manual adjustment operation is required when adjustment quantity is provided',
                ]
            );

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }

            $validated = $validator->validated();

            $productId = $validated['product_id'];

            $product = Product::findOrFail($productId);

            DB::beginTransaction();

            // ============================================================
            // MANUAL STOCK ADJUSTMENT (operation-based) — applied first
            // ============================================================
            $adjustmentOld = null;
            $adjustmentNew = null;
            $adjustmentApplied = false;

            if (
                array_key_exists('manual_stock_adjustment', $validated)
                && $validated['manual_stock_adjustment'] !== null
                && (int) $validated['manual_stock_adjustment'] > 0
            ) {
                try {
                    [$adjustmentOld, $adjustmentNew] = $this->applyManualStockAdjustment(
                        $product,
                        (int) $validated['manual_stock_adjustment'],
                        $validated['manual_stock_adjustment_operation'] ?? 'subtract',
                        $validated['reason_for_stock_adjustment'] ?? null
                    );
                    $adjustmentApplied = true;

                    $product->refresh();
                } catch (\Exception $e) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => $e->getMessage(),
                        'errors' => [
                            'manual_stock_adjustment' => [$e->getMessage()]
                        ]
                    ], 422);
                }
            }

            // ============================================================
            // CASE 1: UPDATE VARIANTS
            // ============================================================

            if (isset($validated['variants']) && !empty($validated['variants'])) {

                // Operation is required for variants
                if (!isset($validated['operation'])) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'Operation is required when updating variants'
                    ], 400);
                }

                $operation = $validated['operation'];

                $variantsData = $validated['variants'];

                $updatedVariants = [];

                $totalVariants = count($variantsData);

                // Verify all variants belong to this product
                $variantIds = collect($variantsData)
                    ->pluck('id')
                    ->toArray();

                $existingVariants = ProductVariant::whereIn('id', $variantIds)
                    ->where('product_id', $productId)
                    ->get()
                    ->keyBy('id');

                if ($existingVariants->count() != $totalVariants) {
                    DB::rollBack();

                    return response()->json([
                        'success' => false,
                        'message' => 'One or more variants do not belong to this product'
                    ], 400);
                }

                $totalAddedQuantity = 0;

                // Update each variant
                foreach ($variantsData as $variantData) {

                    $variant = $existingVariants[$variantData['id']];

                    $oldStock = $variant->stock_quantity;

                    $quantity = $variantData['stock_quantity'];

                    // Apply operation
                    switch ($operation) {

                        case 'set':

                            $newStock = $quantity;

                            if ($quantity > $oldStock) {
                                $totalAddedQuantity += ($quantity - $oldStock);
                            }

                            break;

                        case 'add':

                            $newStock = $oldStock + $quantity;

                            $totalAddedQuantity += $quantity;

                            break;

                        case 'subtract':

                            $newStock = $oldStock - $quantity;

                            break;

                        default:

                            DB::rollBack();

                            return response()->json([
                                'success' => false,
                                'message' => 'Invalid operation type'
                            ], 400);
                    }

                    // Validate stock is not negative
                    if ($newStock < 0) {

                        DB::rollBack();

                        return response()->json([
                            'success' => false,
                            'message' => "Stock cannot be negative for variant ID {$variantData['id']}. Current: {$oldStock}, Operation: {$operation}, Quantity: {$quantity}"
                        ], 400);
                    }

                    // Update variant stock
                    $variant->stock_quantity = $newStock;

                    // Update variant total_added_quantity when adding
                    if ($operation === 'add' && $quantity > 0) {
                        $variant->total_added_quantity =
                            (int) ($variant->total_added_quantity ?? 0) + $quantity;
                    } elseif ($operation === 'set' && $quantity > $oldStock) {
                        $variant->total_added_quantity =
                            (int) ($variant->total_added_quantity ?? 0) + ($quantity - $oldStock);
                    }

                    $variant->save();

                    $updatedVariants[] = [
                        'id' => $variant->id,
                        'sku' => $variant->sku,
                        'attributes' => $variant->attributes,
                        'old_stock' => $oldStock,
                        'operation' => $operation,
                        'quantity' => $quantity,
                        'new_stock' => $newStock,
                        'total_added_quantity' => (int) $variant->total_added_quantity,
                    ];
                }

                // ============================================================
                // UPDATE PARENT PRODUCT STOCK
                // ============================================================

                $totalStock = $this->updateProductStock($productId);

                $product->refresh();

                // ============================================================
                // UPDATE TOTAL ADDED QUANTITY (PRODUCT LEVEL)
                // ============================================================

                if ($totalAddedQuantity > 0) {
                    $product->total_added_quantity =
                        (int) ($product->total_added_quantity ?? 0) + $totalAddedQuantity;

                    $product->save();
                }

                $product->refresh();

                DB::commit();

                return response()->json([
                    'success' => true,
                    'message' => 'Variant stocks updated successfully',

                    'data' => [
                        'product' => [
                            'id' => $product->id,
                            'name' => $product->name,
                            'total_stock' => $totalStock,
                            'total_added_quantity' => (int) $product->total_added_quantity,
                            'manual_stock_adjustment' => (int) $product->manual_stock_adjustment,
                            'has_variants' => true,
                        ],

                        'manual_stock_adjustment' => [
                            'applied' => $adjustmentApplied,
                            'old' => $adjustmentOld,
                            'new' => $adjustmentNew,
                            'operation' => $validated['manual_stock_adjustment_operation'] ?? null,
                        ],

                        'total_updated' => $totalVariants,

                        'operation' => $operation,

                        'updated_variants' => $updatedVariants,
                    ],

                    'timestamp' => now()->toISOString()
                ]);
            }

            // ============================================================
            // CASE 2: UPDATE PARENT PRODUCT STOCK
            // ============================================================

            // If only manual adjustment was intended (no stock_quantity provided)
            if (!isset($validated['stock_quantity'])) {

                if ($adjustmentApplied) {
                    DB::commit();
                    $product->refresh();

                    return response()->json([
                        'success' => true,
                        'message' => 'Manual stock adjustment applied successfully',

                        'data' => [
                            'product' => [
                                'id' => $product->id,
                                'name' => $product->name,
                                'stock_quantity' => (int) $product->stock_quantity,
                                'initial_stock' => (int) $product->initial_stock,
                                'total_added_quantity' => (int) $product->total_added_quantity,
                                'manual_stock_adjustment' => (int) $product->manual_stock_adjustment,
                                'reason_for_stock_adjustment' => $product->reason_for_stock_adjustment,
                                'has_variants' => $product->variants()->count() > 0,
                            ],
                            'manual_stock_adjustment' => [
                                'applied' => $adjustmentApplied,
                                'old' => $adjustmentOld,
                                'new' => $adjustmentNew,
                                'operation' => $validated['manual_stock_adjustment_operation'] ?? null,
                            ],
                        ],

                        'timestamp' => now()->toISOString()
                    ]);
                }

                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Stock quantity is required when not updating variants'
                ], 400);
            }

            $oldStock = $product->stock_quantity;

            $quantity = $validated['stock_quantity'];

            $operation = $validated['operation'] ?? 'set';

            // Apply operation
            switch ($operation) {

                case 'add':

                    $newStock = $oldStock + $quantity;

                    break;

                case 'subtract':

                    $newStock = $oldStock - $quantity;

                    break;

                case 'set':

                default:

                    $newStock = $quantity;

                    break;
            }

            // Validate negative stock
            if ($newStock < 0) {

                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => "Stock cannot be negative. Current: {$oldStock}, New: {$newStock}"
                ], 400);
            }

            // ============================================================
            // UPDATE PRODUCT STOCK
            // ============================================================

            $product->stock_quantity = $newStock;

            // ============================================================
            // UPDATE TOTAL ADDED QUANTITY
            // ============================================================

            if ($operation === 'add') {
                $product->total_added_quantity =
                    (int) ($product->total_added_quantity ?? 0) + $quantity;
            } elseif ($operation === 'set' && $quantity > $oldStock) {
                $product->total_added_quantity =
                    (int) ($product->total_added_quantity ?? 0) + ($quantity - $oldStock);
            }

            $product->save();

            // Back in stock notification
            if ($oldStock == 0 && $newStock > 0) {
                $this->sendBackInStockNotifications($productId, null);
            }

            DB::commit();

            $product->refresh();

            return response()->json([
                'success' => true,

                'message' => 'Product stock updated successfully',

                'data' => [
                    'product' => [
                        'id' => $product->id,

                        'name' => $product->name,

                        'old_stock' => $oldStock,

                        'new_stock' => $newStock,

                        'total_added_quantity' => (int) $product->total_added_quantity,

                        'manual_stock_adjustment' => (int) $product->manual_stock_adjustment,

                        'operation' => $operation,

                        'has_variants' => $product->variants()->count() > 0,
                    ],

                    'manual_stock_adjustment' => [
                        'applied' => $adjustmentApplied,
                        'old' => $adjustmentOld,
                        'new' => $adjustmentNew,
                        'operation' => $validated['manual_stock_adjustment_operation'] ?? null,
                    ],
                ],

                'timestamp' => now()->toISOString()
            ]);
        } catch (\Exception $e) {

            DB::rollBack();

            Log::error('Stock update failed: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'request' => $request->all()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update stock',
                'error' => config('app.debug')
                    ? $e->getMessage()
                    : 'Internal server error'
            ], 500);
        }
    }
    // private function updateProductStock($productId): int
    // {
    //     $product = Product::findOrFail($productId);

    //     $totalStock = ProductVariant::where('product_id', $productId)
    //         ->whereNull('deleted_at')
    //         ->sum('stock_quantity');

    //     $product->stock_quantity = $totalStock;
    //     $product->save();

    //     return $totalStock;
    // }

    private function updateProductStock($productId)
    {
        $product = Product::findOrFail($productId);

        $oldStock = $product->stock_quantity;

        $totalStock = ProductVariant::where('product_id', $productId)
            ->whereNull('deleted_at')
            ->sum('stock_quantity');

        $product->stock_quantity = $totalStock;
        $product->save();

        // === CHECK IF STOCK BECAME AVAILABLE (WAS 0, NOW > 0) ===
        if ($oldStock == 0 && $totalStock > 0) {
            $this->sendBackInStockNotifications($productId, null);
        }

        return $totalStock;
    }

    private function bulkUpdateVariantsWithOperation(array $variantsData, string $operation): array
    {
        $updatedVariants = [];
        $productIds = [];
        $totalVariants = count($variantsData);
        $restockedVariants = [];

        foreach ($variantsData as $index => $variantData) {
            $variant = ProductVariant::find($variantData['id']);
            if (!$variant) {
                throw new \Exception("Variant with ID {$variantData['id']} not found");
            }

            $oldStock = $variant->stock_quantity;
            $quantity = $variantData['stock_quantity'];

            // Apply operation
            switch ($operation) {
                case 'set':
                    $newStock = $quantity;
                    break;
                case 'add':
                    $newStock = $oldStock + $quantity;
                    break;
                case 'subtract':
                    $newStock = $oldStock - $quantity;
                    break;
                default:
                    throw new \Exception('Invalid operation type');
            }

            if ($newStock < 0) {
                throw new \Exception("Stock cannot be negative for variant {$variantData['id']}. Current: {$oldStock}, Operation: {$operation}, Quantity: {$quantity}");
            }

            $variant->stock_quantity = $newStock;
            $variant->save();

            // Track which variants became available
            if ($oldStock == 0 && $newStock > 0) {
                $restockedVariants[] = $variant->id;
            }

            $updatedVariants[] = [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'attributes' => $variant->attributes,
                'old_stock' => $oldStock,
                'operation' => $operation,
                'quantity' => $quantity,
                'new_stock' => $newStock,
            ];

            $productIds[] = $variant->product_id;
        }

        // Update all affected products
        $productIds = array_unique($productIds);
        $updatedProducts = [];
        $restockedProducts = [];

        foreach ($productIds as $productId) {
            $product = Product::find($productId);
            if ($product) {
                $oldProductStock = $product->stock_quantity;
                $totalStock = $this->updateProductStock($productId);

                // Check if product became available
                if ($oldProductStock == 0 && $totalStock > 0) {
                    $restockedProducts[] = $productId;
                }

                $updatedProducts[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'total_stock' => $totalStock,
                ];
            }
        }

        // Send notifications for restocked variants
        foreach ($restockedVariants as $variantId) {
            $this->sendBackInStockNotifications(null, $variantId);
        }

        // Send notifications for restocked products (if not already sent via variants)
        foreach ($restockedProducts as $productId) {
            // Check if notifications already sent via variant
            $variantNotified = false;
            foreach ($restockedVariants as $variantId) {
                $variant = ProductVariant::find($variantId);
                if ($variant && $variant->product_id == $productId) {
                    $variantNotified = true;
                    break;
                }
            }

            if (!$variantNotified) {
                $this->sendBackInStockNotifications($productId, null);
            }
        }

        return [
            'total_updated' => $totalVariants,
            'operation' => $operation,
            'updated_variants' => $updatedVariants,
            'updated_products' => $updatedProducts,
        ];
    }

    private function bulkUpdateVariants(array $variantsData): array
    {
        $updatedVariants = [];
        $productIds = [];
        $totalVariants = count($variantsData);
        $restockedVariants = [];

        foreach ($variantsData as $index => $variantData) {
            $variant = ProductVariant::find($variantData['id']);
            if (!$variant) {
                throw new \Exception("Variant with ID {$variantData['id']} not found");
            }

            if ($variantData['stock_quantity'] < 0) {
                throw new \Exception("Stock cannot be negative for variant {$variantData['id']}");
            }

            $oldStock = $variant->stock_quantity;
            $variant->stock_quantity = $variantData['stock_quantity'];
            $variant->save();

            // Track which variants became available
            if ($oldStock == 0 && $variant->stock_quantity > 0) {
                $restockedVariants[] = $variant->id;
            }

            $updatedVariants[] = [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'attributes' => $variant->attributes,
                'old_stock' => $oldStock,
                'new_stock' => $variant->stock_quantity,
            ];

            $productIds[] = $variant->product_id;
        }

        // Update all affected products
        $productIds = array_unique($productIds);
        $updatedProducts = [];
        $restockedProducts = [];

        foreach ($productIds as $productId) {
            $product = Product::find($productId);
            if ($product) {
                $oldProductStock = $product->stock_quantity;
                $totalStock = $this->updateProductStock($productId);

                if ($oldProductStock == 0 && $totalStock > 0) {
                    $restockedProducts[] = $productId;
                }

                $updatedProducts[] = [
                    'id' => $product->id,
                    'name' => $product->name,
                    'total_stock' => $totalStock,
                ];
            }
        }

        // Send notifications
        foreach ($restockedVariants as $variantId) {
            $this->sendBackInStockNotifications(null, $variantId);
        }

        foreach ($restockedProducts as $productId) {
            $variantNotified = false;
            foreach ($restockedVariants as $variantId) {
                $variant = ProductVariant::find($variantId);
                if ($variant && $variant->product_id == $productId) {
                    $variantNotified = true;
                    break;
                }
            }

            if (!$variantNotified) {
                $this->sendBackInStockNotifications($productId, null);
            }
        }

        return [
            'total_updated' => $totalVariants,
            'updated_variants' => $updatedVariants,
            'updated_products' => $updatedProducts,
        ];
    }

    private function getStockSummary($productId)
    {
        try {
            $product = Product::with(['variants' => function ($query) {
                $query->whereNull('deleted_at');
            }])->findOrFail($productId);

            $variantStock = $product->variants->map(function ($variant) {
                return [
                    'variant_id' => $variant->id,
                    'sku' => $variant->sku,
                    'attributes' => $variant->attributes,
                    'stock_quantity' => $variant->stock_quantity,
                    'low_stock_threshold' => $variant->low_stock_threshold,
                    'is_low_stock' => $variant->stock_quantity <= ($variant->low_stock_threshold ?? 0),
                ];
            });

            return response()->json([
                'success' => true,
                'data' => [
                    'product' => [
                        'id' => $product->id,
                        'name' => $product->name,
                        'product_code' => $product->product_code,
                        'total_stock' => $product->stock_quantity,
                        'low_stock_threshold' => $product->low_stock_threshold,
                        'is_low_stock' => $product->stock_quantity <= ($product->low_stock_threshold ?? 0),
                        'total_variants' => $product->variants->count(),
                        'variants' => $variantStock,
                    ]
                ]
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to get stock summary: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to get stock summary',
                'error' => config('app.debug') ? $e->getMessage() : 'Internal server error'
            ], 500);
        }
    }

    private function adjustVariantStock($variantId, $adjustment): array
    {
        $variant = ProductVariant::findOrFail($variantId);

        $oldStock = $variant->stock_quantity;
        $newStock = $oldStock + $adjustment;

        // Validate stock is not negative
        if ($newStock < 0) {
            throw new \Exception('Stock cannot be negative. Current stock: ' . $oldStock . ', Adjustment: ' . $adjustment);
        }

        $variant->stock_quantity = $newStock;
        $variant->save();

        // Update parent product
        $product = $variant->product;
        $productTotalStock = $this->updateProductStock($product->id);

        return [
            'variant' => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'attributes' => $variant->attributes,
                'old_stock' => $oldStock,
                'adjustment' => $adjustment,
                'new_stock' => $newStock,
            ],
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'total_stock' => $productTotalStock,
            ]
        ];
    }

    private function successResponse(string $message, array $data)
    {
        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'timestamp' => now()->toISOString()
        ]);
    }

    public function notifyMe(Request $request)
    {
        $request->validate([
            'product_id' => 'required|exists:products,id',
            'variant_id' => 'nullable|exists:product_variants,id'
        ]);

        $userId = auth()->id();

        if (!$userId) {
            return response()->json([
                'success' => false,
                'message' => 'Please login first'
            ], 401);
        }

        // Check if already requested
        $exists = NotifyMe::where('user_id', $userId)
            ->where('product_id', $request->product_id)
            ->when($request->variant_id, function ($q) use ($request) {
                return $q->where('variant_id', $request->variant_id);
            })
            ->where('notified', false)
            ->exists();

        if ($exists) {
            return response()->json([
                'success' => false,
                'message' => 'You already requested notification for this item'
            ], 400);
        }

        // Create entry
        NotifyMe::create([
            'user_id' => $userId,
            'product_id' => $request->product_id,
            'variant_id' => $request->variant_id,
            'notified' => false
        ]);

        return response()->json([
            'success' => true,
            'message' => 'We will notify you when item is back in stock'
        ]);
    }

    private function updateSingleVariant($variantId, $stockQuantity)
    {
        $variant = ProductVariant::findOrFail($variantId);

        // Validate stock is not negative
        if ($stockQuantity < 0) {
            throw new \Exception('Stock quantity cannot be negative');
        }

        $variant->stock_quantity = $stockQuantity;
        $variant->save();

        // Update parent product
        $product = $variant->product;
        $productTotalStock = $this->updateProductStock($product->id);

        return [
            'variant' => [
                'id' => $variant->id,
                'sku' => $variant->sku,
                'attributes' => $variant->attributes,
                'old_stock' => $variant->getOriginal('stock_quantity'),
                'new_stock' => $variant->stock_quantity,
            ],
            'product' => [
                'id' => $product->id,
                'name' => $product->name,
                'total_stock' => $productTotalStock,
            ]
        ];
    }

    // public function globalSearch(Request $request)
    // {
    //     $request->validate([
    //         'search' => 'required|string|min:2',
    //         'per_page' => 'nullable|integer|min:1|max:100'
    //     ]);

    //     $searchTerm = $request->search;
    //     $perPage = $request->per_page ?? 20;

    //     // Search Products with image from product_images table
    //     $products = Product::where('name', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('slug', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('description', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('product_code', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('hsn_code', 'LIKE', "%{$searchTerm}%")
    //         ->select('id', 'name')
    //         ->with(['images' => function ($query) {
    //             $query->where('is_primary', true)
    //                 ->select('product_id', 'image');
    //         }])
    //         ->paginate($perPage, ['*'], 'products_page');

    //     // Transform products to include full image URL
    //     $products->getCollection()->transform(function ($product) {
    //         return [
    //             'id' => $product->id,
    //             'name' => $product->name,
    //             'image' => $product->images->first()
    //                 ? url('/storage/' . $product->images->first()->image)
    //                 : null,
    //         ];
    //     });

    //     // Search Admins
    //     $admins = Admin::where('name', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('email', 'LIKE', "%{$searchTerm}%")
    //         ->select('id', 'name', 'email', 'profile_image')
    //         ->paginate($perPage, ['*'], 'admins_page');

    //     // Transform admins to include full image URL
    //     $admins->getCollection()->transform(function ($admin) {
    //         return [
    //             'id' => $admin->id,
    //             'name' => $admin->name,
    //             'email' => $admin->email,
    //             'profile_image' => $admin->profile_image
    //                 ? url('storage/' . $admin->profile_image)
    //                 : null,
    //         ];
    //     });

    //     // Search Users
    //     $users = User::where('full_name', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('email', 'LIKE', "%{$searchTerm}%")
    //         ->orWhere('phone', 'LIKE', "%{$searchTerm}%")
    //         ->where('is_registered', true)
    //         ->select('id', 'full_name as name', 'email', 'profile_picture')
    //         ->paginate($perPage, ['*'], 'users_page');

    //     // Transform users to include full image URL
    //     $users->getCollection()->transform(function ($user) {
    //         return [
    //             'id' => $user->id,
    //             'name' => $user->name,
    //             'email' => $user->email,
    //             'profile_picture' => $user->profile_picture
    //                 ? url('storage/' . $user->profile_picture)
    //                 : null,
    //         ];
    //     });

    //     return response()->json([
    //         'success' => true,
    //         'data' => [
    //             'products' => $products->items(),
    //             'admins' => $admins->items(),
    //             'users' => $users->items(),
    //             'total_results' => $products->total() + $admins->total() + $users->total()
    //         ]
    //     ]);
    // }
    public function globalSearch(Request $request)
    {
        $request->validate([
            'search'    => 'required|string|min:2',
            'per_page'  => 'nullable|integer|min:1|max:100',
        ]);

        $searchTerm = $request->search;
        $perPage    = $request->per_page ?? 20;

        // ---------------- Products ----------------
        $products = Product::where('name', 'LIKE', "%{$searchTerm}%")
            ->orWhere('slug', 'LIKE', "%{$searchTerm}%")
            ->orWhere('description', 'LIKE', "%{$searchTerm}%")
            ->orWhere('product_code', 'LIKE', "%{$searchTerm}%")
            ->orWhere('hsn_code', 'LIKE', "%{$searchTerm}%")
            ->select('id', 'name')
            ->with(['images' => function ($query) {
                $query->where('is_primary', true)
                    ->select('product_id', 'image');
            }])
            ->paginate($perPage, ['*'], 'products_page');

        $products->getCollection()->transform(function ($product) {
            return [
                'id'    => $product->id,
                'name'  => $product->name,
                'image' => $product->images->first()
                    ? url('/storage/' . $product->images->first()->image)
                    : null,
            ];
        });

        // ---------------- Admins ----------------
        $admins = Admin::where('name', 'LIKE', "%{$searchTerm}%")
            ->orWhere('email', 'LIKE', "%{$searchTerm}%")
            ->select('id', 'name', 'email', 'profile_image')
            ->paginate($perPage, ['*'], 'admins_page');

        $admins->getCollection()->transform(function ($admin) {
            return [
                'id'            => $admin->id,
                'name'          => $admin->name,
                'email'         => $admin->email,
                'profile_image' => $admin->profile_image
                    ? url('storage/' . $admin->profile_image)
                    : null,
            ];
        });

        // ---------------- Users ----------------
        $users = User::where(function ($query) use ($searchTerm) {
            $query->where('full_name', 'LIKE', "%{$searchTerm}%")
                ->orWhere('email', 'LIKE', "%{$searchTerm}%")
                ->orWhere('phone', 'LIKE', "%{$searchTerm}%")
                ->orWhere('distributor_id', 'LIKE', "%{$searchTerm}%");
        })
            ->where('is_registered', true)
            ->select(
                'id',
                'full_name as name',
                'email',
                'profile_picture',
                'distributor_id'
            )
            ->paginate($perPage, ['*'], 'users_page');

        $users->getCollection()->transform(function ($user) {
            return [
                'id'              => $user->id,
                'name'            => $user->name,
                'email'           => $user->email,
                'ba_id'           => $user->distributor_id,
                'profile_picture' => $user->profile_picture
                    ? url('storage/' . $user->profile_picture)
                    : null,
            ];
        });

        // ---------------- Orders (with lines / items) ----------------
        $orders = Order::query()
            ->select(
                'orders.id',
                'orders.order_reference',
                'orders.user_id',
                'orders.created_at'
            )
            ->with([
                // Shipping details (tracking number, courier, etc.)
                'shippingDetails:id,order_id,courier_tracking_number,courier_company,status',

                // User info for email & phone
                'user:id,full_name,email,phone',

                // Order lines (items) — pick only needed columns + nested product/variant
                'lines:id,order_id,product_id,variant_id,item_reference_id,quantity,unit_price,line_total,delivery_status,return_status,ignite_order_no',
                'lines.product:id,name',
                'lines.product.images' => function ($q) {
                    $q->where('is_primary', true)->select('product_id', 'image');
                },
                'lines.variant:id,product_id,name,sku',
            ])
            ->where(function ($query) use ($searchTerm) {
                $query->where('orders.order_reference', 'LIKE', "%{$searchTerm}%")

                    ->orWhereHas('user', function ($u) use ($searchTerm) {
                        $u->where('email', 'LIKE', "%{$searchTerm}%");
                    })

                    ->orWhereHas('user', function ($u) use ($searchTerm) {
                        $u->where('phone', 'LIKE', "%{$searchTerm}%");
                    })

                    ->orWhereHas('shippingDetails', function ($s) use ($searchTerm) {
                        $s->where('courier_tracking_number', 'LIKE', "%{$searchTerm}%");
                    })

                    // Bonus: also match the order line's item_reference_id
                    ->orWhereHas('lines', function ($l) use ($searchTerm) {
                        $l->where('item_reference_id', 'LIKE', "%{$searchTerm}%");
                    });
            })
            ->orderByDesc('orders.created_at')
            ->paginate($perPage, ['*'], 'orders_page');

        // Transform orders — now each order carries its lines
        $orders->getCollection()->transform(function ($order) {
            $trackingNumbers = $order->shippingDetails
                ->pluck('courier_tracking_number')
                ->filter()
                ->unique()
                ->values();

            $lines = $order->lines->map(function ($line) {
                $primaryImage = optional($line->product->images->first())->image;

                return [
                    'id'                   => $line->id,
                    'item_reference_id'    => $line->item_reference_id,
                    'ignite_order_no'      => $line->ignite_order_no,
                    'product_id'           => $line->product_id,
                    'product_name'         => optional($line->product)->name,
                    'product_image'        => $primaryImage
                        ? url('/storage/' . $primaryImage)
                        : null,
                    'variant_id'           => $line->variant_id,
                    'variant_name'         => optional($line->variant)->name,
                    'variant_sku'          => optional($line->variant)->sku,
                    'quantity'             => (int) $line->quantity,
                    'unit_price'           => $line->unit_price,
                    'line_total'           => $line->line_total,
                    'delivery_status'      => $line->delivery_status,
                    'return_status'        => $line->return_status,
                ];
            })->values();

            return [
                'id'              => $order->id,
                'master_order_id' => $order->order_reference,
                'email'           => optional($order->user)->email,
                'phone'           => optional($order->user)->phone,
                'tracking_number' => $trackingNumbers->isNotEmpty()
                    ? $trackingNumbers->implode(', ')
                    : null,
                'created_at'      => $order->created_at,
                'lines'           => $lines,

            ];
        });

        // ---------------- Response ----------------
        return response()->json([
            'success' => true,
            'data'    => [
                'products'      => $products->items(),
                'admins'        => $admins->items(),
                'users'         => $users->items(),
                'orders'        => $orders->items(),
                'total_results' => $products->total()
                    + $admins->total()
                    + $users->total()
                    + $orders->total(),
            ],
        ]);
    }
    public function togglePublished(Request $request, Product $product)
    {
        try {
            $validator = Validator::make($request->all(), [
                'is_published' => ['required', 'boolean'],
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $product->is_published = $request->boolean('is_published');
            $product->save();

            return response()->json([
                'success' => true,
                'message' => $product->is_published
                    ? 'Product published successfully'
                    : 'Product unpublished successfully',
                'data' => [
                    'id' => $product->id,
                    'is_published' => (bool) $product->is_published,
                ],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update product publish status',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function availableProducts(Request $request)
    {
        $request->validate([
            'combo_size'    => 'required|integer|min:2|max:10',
            'exclude_ids'   => 'array',
            'exclude_ids.*' => 'integer|exists:products,id',
        ]);

        $excludeIds = $request->input('exclude_ids', []);

        $products = Product::query()
            ->whereNull('deleted_at')
            ->whereHas('brand', fn($q) => $q->where('status', true))
            ->when(!empty($excludeIds), fn($q) => $q->whereNotIn('id', $excludeIds))
            ->select('id', 'name', 'product_code', 'retail_price', 'retail_mrp', 'stock_quantity')
            ->orderBy('name')
            ->get();

        return response()->json([
            'status'     => true,
            'combo_size' => (int) $request->combo_size,
            'remaining'  => $request->combo_size - count($excludeIds),
            'products'   => $products,
        ]);
    }

    /**
     * Step 2: Combo create
     * POST /admin/combo/create
     * Body: { "product_ids": [1, 2] }
     */
    public function createCombo(Request $request, $parent_product_id)
    {
        $request->validate([
            'product_ids'   => 'required|array|min:1',
            'product_ids.*' => 'required|integer|distinct|exists:products,id',
        ], [
            'product_ids.required'   => 'Please select at least one product.',
            'product_ids.array'      => 'Product IDs must be provided as an array.',
            'product_ids.min'        => 'At least one product is required.',
            'product_ids.*.integer'  => 'Each product ID must be a valid integer.',
            'product_ids.*.distinct' => 'Duplicate product IDs are not allowed.',
            'product_ids.*.exists'   => 'One or more selected products do not exist.',
        ]);

        DB::beginTransaction();

        try {

            // 1. Find parent product
            $parent = Product::whereNull('deleted_at')
                ->lockForUpdate()
                ->find($parent_product_id);

            if (!$parent) {
                return response()->json([
                    'status' => false,
                    'message' => 'Parent product not found.',
                ], 404);
            }

            $productIds = array_map('intval', $request->product_ids);

            // Parent cannot be its own child
            if (in_array((int) $parent_product_id, $productIds, true)) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'Parent product cannot be added to itself.',
                ], 422);
            }

            // 2. Fetch selected products
            $products = Product::whereIn('id', $productIds)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->get();

            if ($products->count() !== count($productIds)) {
                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'One or more products are unavailable.',
                ], 422);
            }

            // 3. Check if products are already assigned
            $alreadyAssigned = $products->filter(function ($product) {
                return !is_null($product->parent_combo_id);
            });

            if ($alreadyAssigned->isNotEmpty()) {

                DB::rollBack();

                return response()->json([
                    'status' => false,
                    'message' => 'Some products are already assigned to another combo.',
                    'products' => $alreadyAssigned->map(function ($product) {
                        return [
                            'id' => $product->id,
                            'name' => $product->name,
                            'parent_combo_id' => $product->parent_combo_id,
                        ];
                    })->values(),
                ], 422);
            }

            // 4. Assign parent ID to selected products
            Product::whereIn('id', $productIds)->update([
                'parent_combo_id' => $parent->id,
                'updated_at' => now(),
            ]);

            DB::commit();

            return response()->json([
                'status' => true,
                'message' => 'Combo products assigned successfully.',
                'parent_product' => $parent->fresh(),
                'products' => Product::whereIn('id', $productIds)->get(),
            ], 200);
        } catch (\Throwable $e) {

            DB::rollBack();

            return response()->json([
                'status' => false,
                'message' => 'Failed to assign combo products.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Saare combos list karo (parent_combo_id ke hisaab se grouped)
     * GET /admin/combos
     */
    public function listCombos(Request $request)
    {
        // ============================================================
        // DETECT LOGGED-IN USER / ACCOUNT TYPE
        // ============================================================

        $user = $request->user();

        $isDistributor = $user && $user->account_type === 'distributor';

        $priceColumn = $isDistributor
            ? 'distributor_price'
            : 'retail_price';


        // ============================================================
        // BUILD UNIQUE COMBO SIGNATURES
        // ============================================================

        // Fetch all products that are part of at least one combo
        $allComboProducts = Product::whereNull('deleted_at')
            ->whereNotNull('parent_combo_id')
            ->whereHas('brand', fn($q) => $q->where('status', true))
            ->get(['id', 'parent_combo_id']);

        // Collect unique combos
        $comboMap = []; // signature => array of product ids

        foreach ($allComboProducts as $p) {

            $parentCombos = $p->parent_combo_id ?? [];

            if (!is_array($parentCombos)) {
                continue;
            }

            foreach ($parentCombos as $combo) {

                if (!is_array($combo)) {
                    continue;
                }

                $sorted = collect($combo)
                    ->map(fn($id) => (int) $id)
                    ->sort()
                    ->values()
                    ->toArray();

                $signature = implode('-', $sorted);

                if (!isset($comboMap[$signature])) {
                    $comboMap[$signature] = $sorted;
                }
            }
        }


        // ============================================================
        // COLLECT ALL PRODUCT IDS THAT BELONG TO ANY COMBO
        // ============================================================

        $allIds = collect($comboMap)->flatten()->unique()->values()->toArray();


        // ============================================================
        // FETCH PRODUCTS WITH RELATIONSHIPS
        // ============================================================

        $products = Product::with([
            'category',
            'subcategory',
            'taxCategory',
            'images',
            'variants.images',
            'brand',
        ])
            ->whereIn('id', $allIds)
            ->whereNull('deleted_at')
            ->whereHas('brand', fn($q) => $q->where('status', true))
            ->get()
            ->keyBy('id');


        // ============================================================
        // WISHLIST
        // ============================================================

        $wishlistIds = $this->getUserWishlistIds();


        // ============================================================
        // BUILD COMBO COLLECTION (with filters applied per combo)
        // ============================================================

        $combos = collect($comboMap)->map(function ($ids, $signature) use (
            $products,
            $wishlistIds,
            $isDistributor
        ) {

            // Products belonging to this combo (order preserved by signature)
            $comboProducts = collect($ids)
                ->map(fn($id) => $products->get($id))
                ->filter()
                ->values();

            if ($comboProducts->isEmpty()) {
                return null;
            }

            // Format via existing helper
            $formatted = $this->formatProductCollection(
                $comboProducts,
                $wishlistIds,
                $isDistributor
            );

            // First product = parent (for display)
            $parentId = $comboProducts->first()->id;

            return [
                'combo_id'   => $signature,
                'parent_id'  => $parentId,
                'combo_size' => $comboProducts->count(),
                'products'   => collect($formatted)->map(function ($item) use ($parentId) {
                    $item['is_parent'] = ($item['id'] == $parentId);
                    return $item;
                })->values()->toArray(),
            ];
        })->filter()->values();


        // ============================================================
        // APPLY REQUEST FILTERS (search, category, price, etc.)
        // ============================================================

        // SEARCH — combo ke kisi bhi product ke name/code pe
        if ($request->has('search') && $request->search) {

            $search = strtolower(trim($request->search));

            $combos = $combos->filter(function ($combo) use ($search) {
                foreach ($combo['products'] as $p) {
                    if (
                        str_contains(strtolower($p['name'] ?? ''), $search) ||
                        str_contains(strtolower($p['product_code'] ?? ''), $search) ||
                        str_contains(strtolower($p['slug'] ?? ''), $search)
                    ) {
                        return true;
                    }
                }
                return false;
            })->values();
        }

        // CATEGORY
        if ($request->has('category_ids') && $request->category_ids) {
            $catIds = array_filter(
                is_array($request->category_ids)
                    ? $request->category_ids
                    : explode(',', $request->category_ids)
            );
            if (!empty($catIds)) {
                $combos = $combos->filter(function ($combo) use ($catIds) {
                    foreach ($combo['products'] as $p) {
                        if (in_array($p['category_id'], $catIds)) {
                            return true;
                        }
                    }
                    return false;
                })->values();
            }
        }

        // COMBO SIZE
        if ($request->has('combo_size') && is_numeric($request->combo_size)) {
            $size = (int) $request->combo_size;
            $combos = $combos->filter(fn($c) => $c['combo_size'] == $size)->values();
        }

        // SORT BY PRICE (uses parent price)
        $sortParam = $request->get('sort');

        if ($sortParam === 'price-low') {
            $combos = $combos->sortBy(function ($combo) use ($priceColumn) {
                return $combo['products'][0][$priceColumn] ?? 0;
            })->values();
        } elseif ($sortParam === 'price-high') {
            $combos = $combos->sortByDesc(function ($combo) use ($priceColumn) {
                return $combo['products'][0][$priceColumn] ?? 0;
            })->values();
        }


        // ============================================================
        // MANUAL PAGINATION
        // ============================================================

        $perPage = (int) $request->get('per_page', 25);
        if ($perPage < 1) $perPage = 25;
        if ($perPage > 100) $perPage = 100;

        $currentPage = (int) $request->get('page', 1);
        $total       = $combos->count();
        $lastPage    = max(1, (int) ceil($total / $perPage));
        $offset      = ($currentPage - 1) * $perPage;

        $paginated = $combos->slice($offset, $perPage)->values();


        // ============================================================
        // PRICE RANGE
        // ============================================================

        $priceRange = $this->getPriceRange($priceColumn);


        // ============================================================
        // RESPONSE
        // ============================================================

        return response()->json([

            'data' => $paginated,

            'pagination' => [
                'total'        => $total,
                'per_page'     => $perPage,
                'current_page' => $currentPage,
                'last_page'    => $lastPage,
                'from'         => $total ? $offset + 1 : null,
                'to'           => $total ? min($offset + $perPage, $total) : null,
            ],

            'filters' => [
                'price_range' => $priceRange,
            ],

            'meta' => [
                'account_type' => $isDistributor ? 'distributor' : 'retail',
                'price_column' => $priceColumn,
                'sort'         => $sortParam,
            ],
        ]);
    }

    public function upload(Request $request)
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ]);

        $file = $request->file('file');
        $handle = fopen($file->getRealPath(), 'r');

        if (!$handle) {
            return response()->json([
                'message' => 'Unable to read CSV file.'
            ], 422);
        }

        /*
        |--------------------------------------------------------------------------
        | Detect CSV Header
        |--------------------------------------------------------------------------
        |
        | Supports both:
        |
        | 1. Header directly in first row
        | 2. Banner/title in first row + header in second row
        |
        |--------------------------------------------------------------------------
        */

        $firstRow = fgetcsv($handle);

        if (!$firstRow) {
            fclose($handle);

            return response()->json([
                'message' => 'CSV file is empty.'
            ], 422);
        }

        $firstRowNormalized = array_map(function ($header) {
            return $this->normalizeKey($header);
        }, $firstRow);

        /*
        |--------------------------------------------------------------------------
        | Check whether first row is actual header
        |--------------------------------------------------------------------------
        */

        if (
            in_array('product_code', $firstRowNormalized) &&
            in_array('product_name', $firstRowNormalized)
        ) {
            // First row itself is the header
            $header = $firstRowNormalized;

            // Data starts from row 2
            $rowNum = 1;
        } else {

            // First row was banner/title
            $headerRow = fgetcsv($handle);

            if (!$headerRow) {
                fclose($handle);

                return response()->json([
                    'message' => 'CSV header row not found.'
                ], 422);
            }

            $header = array_map(function ($header) {
                return $this->normalizeKey($header);
            }, $headerRow);

            // Data starts from row 3
            $rowNum = 2;
        }

        /*
        |--------------------------------------------------------------------------
        | Validate Required Headers
        |--------------------------------------------------------------------------
        */

        if (
            !in_array('product_code', $header) ||
            !in_array('product_name', $header)
        ) {
            fclose($handle);

            return response()->json([
                'message' => 'CSV must contain product_code and product_name columns.',
                'headers' => $header,
            ], 422);
        }

        $inserted = 0;
        $updated = 0;
        $skipped = [];

        DB::beginTransaction();

        try {

            while (($row = fgetcsv($handle)) !== false) {

                $rowNum++;

                /*
            |--------------------------------------------------------------------------
            | Skip completely empty rows
            |--------------------------------------------------------------------------
            */

                if (
                    count(
                        array_filter(
                            $row,
                            fn($v) => trim((string) $v) !== ''
                        )
                    ) === 0
                ) {
                    continue;
                }

                /*
            |--------------------------------------------------------------------------
            | Create associative array
            |--------------------------------------------------------------------------
            */

                $data = [];

                foreach ($header as $i => $key) {
                    $data[$key] = isset($row[$i])
                        ? trim((string) $row[$i])
                        : null;
                }

                /*
            |--------------------------------------------------------------------------
            | Required Fields
            |--------------------------------------------------------------------------
            */

                $productCode = trim(
                    (string) ($data['product_code'] ?? '')
                );

                $name = trim(
                    (string) ($data['product_name'] ?? '')
                );

                if ($productCode === '' || $name === '') {

                    $skipped[] = [
                        'row' => $rowNum,
                        'reason' => 'Missing product code or product name',
                        'product_code' => $productCode,
                        'product_name' => $name,
                    ];

                    continue;
                }

                /*
            |--------------------------------------------------------------------------
            | Brand
            |--------------------------------------------------------------------------
            */

                $brandId = null;

                $brandName = trim(
                    (string) ($data['brand'] ?? '')
                );

                if ($brandName !== '') {

                    $brand = Brand::firstOrCreate(
                        [
                            'title' => $brandName
                        ],
                        [
                            'title' => $brandName,
                            'slug' => Str::slug($brandName),
                        ]
                    );

                    $brandId = $brand->id;
                }

                /*
            |--------------------------------------------------------------------------
            | Category
            |--------------------------------------------------------------------------
            */

                $categoryId = null;

                $categoryName = trim(
                    (string) ($data['category'] ?? '')
                );

                if ($categoryName !== '') {

                    $category = Category::firstOrCreate(
                        [
                            'title' => $categoryName
                        ],
                        [
                            'title' => $categoryName,
                            'slug' => Str::slug($categoryName),
                        ]
                    );

                    $categoryId = $category->id;
                }

                /*
            |--------------------------------------------------------------------------
            | Prices
            |--------------------------------------------------------------------------
            */

                $retailPrice = $this->parseMoney(
                    $data['selling_mrp_with_gst'] ?? null
                );

                $distributorPrice = $this->parseMoney(
                    $data['ba_price_with_gst'] ?? null
                );

                /*
            |--------------------------------------------------------------------------
            | Shipping
            |--------------------------------------------------------------------------
            */

                $shippingCharge = $this->parseMoney(
                    $data['sh'] ?? null
                );

                /*
            |--------------------------------------------------------------------------
            | GST
            |--------------------------------------------------------------------------
            */

                $gst = $this->parsePercentage(
                    $data['gst'] ?? null
                );

                /*
            |--------------------------------------------------------------------------
            | Specification
            |--------------------------------------------------------------------------
            */

                $specifications = [];

                foreach (
                    [
                        'key_spec_1',
                        'key_spec_2',
                        'key_spec_3'
                    ] as $specKey
                ) {

                    if (
                        isset($data[$specKey]) &&
                        trim((string) $data[$specKey]) !== ''
                    ) {
                        $specifications[] = trim(
                            $data[$specKey]
                        );
                    }
                }

                $specification = !empty($specifications)
                    ? implode("\n", $specifications)
                    : null;

                /*
            |--------------------------------------------------------------------------
            | Description
            |--------------------------------------------------------------------------
            */

                $description = trim(
                    (string) (
                        $data['product_story_description'] ?? ''
                    )
                );

                /*
            |--------------------------------------------------------------------------
            | UOM
            |--------------------------------------------------------------------------
            |
            | CSV already contains safe values such as:
            | Piece / Set / No.
            |
            | If you want fixed UOM = 1, keep this as 1.
            |--------------------------------------------------------------------------
            */

                $uom = '1';

                /*
            |--------------------------------------------------------------------------
            | Slug
            |--------------------------------------------------------------------------
            */

                $slug = Str::slug(
                    $name . '-' . $productCode
                );

                /*
            |--------------------------------------------------------------------------
            | Product Data
            |--------------------------------------------------------------------------
            */

                $productData = [

                    'product_code' => $productCode,

                    'parent_combo_id' => null,

                    'hsn_code' => null,

                    'uom' => $uom,

                    'name' => $name,

                    'slug' => $slug,

                    'commission_value' => $this->parseMoney(
                        $data['cv'] ?? null
                    ),

                    'description' => $description ?: null,

                    'specification' => $specification,

                    'category_id' => $categoryId,

                    'subcategory_id' => null,

                    'brand_id' => $brandId,

                    'tax_category_id' => null,

                    /*
                |--------------------------------------------------------------------------
                | Retail
                |--------------------------------------------------------------------------
                */

                    'retail_price' => $retailPrice,

                    'retail_mrp' => $retailPrice,

                    'retail_discount_type' => null,

                    'retail_discount_value' => 0,

                    /*
                |--------------------------------------------------------------------------
                | Distributor
                |--------------------------------------------------------------------------
                */

                    'distributor_price' => $distributorPrice,

                    'distributor_mrp' => $distributorPrice,

                    'distributor_discount_type' => null,

                    'distributor_discount_value' => 0,

                    /*
                |--------------------------------------------------------------------------
                | Stock
                |--------------------------------------------------------------------------
                */

                    'stock_quantity' => 0,

                    'shipping_charge' => $shippingCharge ?? 0,

                    'low_stock_threshold' => 5,

                    /*
                |--------------------------------------------------------------------------
                | Status
                |--------------------------------------------------------------------------
                */

                    'is_published' => 1,

                    'sale_type' => 'today_best',

                    'is_trending' => 1,

                    'trending_sort_order' => 1,

                    'is_deal_of_the_day' => 0,

                    'deal_of_the_day_starts_at' => null,

                    'deal_of_the_day_ends_at' => null,
                ];

                /*
            |--------------------------------------------------------------------------
            | Insert / Update
            |--------------------------------------------------------------------------
            */

                $product = Product::where(
                    'product_code',
                    $productCode
                )->first();

                if ($product) {

                    $product->update($productData);

                    $updated++;
                } else {

                    Product::create($productData);

                    $inserted++;
                }
            }

            fclose($handle);

            DB::commit();
        } catch (\Throwable $e) {

            if (is_resource($handle)) {
                fclose($handle);
            }

            DB::rollBack();

            Log::error('CSV product upload failed', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);

            return response()->json([
                'message' => 'Upload failed.',
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ], 500);
        }

        return response()->json([
            'message' => 'CSV processed successfully.',
            'inserted' => $inserted,
            'updated' => $updated,
            'skipped' => $skipped,
            'total_skipped' => count($skipped),
        ], 201);
    }

    private function normalizeKey(string $key): string
    {
        $key = trim($key);
        $key = strtolower($key);

        $key = preg_replace('/[^a-z0-9]+/', '_', $key);

        $key = trim($key, '_');

        return match (true) {

            str_contains($key, 'selling') &&
                str_contains($key, 'mrp')
            => 'selling_mrp_with_gst',

            str_contains($key, 'ba_price')
            => 'ba_price_with_gst',

            $key === 's_h'
            => 'sh',

            str_contains($key, 'product_story')
            => 'product_story_description',

            default
            => $key,
        };
    }


    /**
     * Parse money.
     *
     * Examples:
     * 58,360.00 -> 58360
     * ₹ 58360 -> 58360
     * 750 -> 750
     */
    private function parseMoney($value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $clean = preg_replace(
            '/[^0-9.\-]/',
            '',
            (string) $value
        );

        return $clean === ''
            ? null
            : (float) $clean;
    }


    /**
     * Parse percentage.
     *
     * Examples:
     * 3% -> 3
     * 18% -> 18
     * 3 -> 3
     */
    private function parsePercentage($value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $clean = preg_replace(
            '/[^0-9.\-]/',
            '',
            (string) $value
        );

        return $clean === ''
            ? null
            : (float) $clean;
    }

    // ----------------------Sales report-----------------------
    public function salesReport(Request $request)
    {
        // Default period = weekly (last 7 days)
        $period = $request->input('period', 'weekly');

        if (!in_array($period, ['weekly', 'monthly', 'six_months', 'yearly'])) {
            $period = 'weekly';
        }

        [$startDate, $endDate, $groupBy, $labelFormat] = $this->resolvePeriod($period, $request);

        $chart = in_array($period, ['yearly', 'six_months'], true)
            ? $this->getChartDataNested($startDate, $endDate)
            : $this->getChartData($startDate, $endDate, $groupBy, $labelFormat);

        $data = [
            'period'                 => $period,
            'from_date'              => $startDate->toDateString(),
            'to_date'                => $endDate->toDateString(),
            'summary'                => $this->getSummary($startDate, $endDate),
            'chart'                  => $chart,

            // NEW: Category wise Weekly matrix
            'category_weekly_sales'  => $this->getCategoryWiseWeeklyReport($startDate, $endDate, $period),

            'top_products'           => $this->getTopProducts($startDate, $endDate),
            'top_distributors'       => $this->getTopDistributors($startDate, $endDate),
            'payment_breakdown'      => $this->getPaymentBreakdown($startDate, $endDate),
            'return_refund_summary'  => $this->getReturnRefundSummary($startDate, $endDate),
        ];

        return response()->json([
            'status'  => true,
            'message' => 'Sales report fetched successfully',
            'data'    => $data,
        ]);
    }

    /**
     * Image format: Category-wise weekly sales, returns & CV matrix
     */
    private function getCategoryWiseWeeklyReport(Carbon $start, Carbon $end, string $period): array
    {
        // 1. Define Week Labels & Boundaries based on period
        $weekMap = [];
        $cursor = $start->copy();

        if ($period === 'weekly') {
            // For weekly, columns = last 7 days (e.g., Mon, Tue, Wed...)
            while ($cursor->lte($end)) {
                $key = $cursor->format('Y-m-d');
                $weekMap[$key] = $cursor->format('D (d M)');
                $cursor->addDay();
            }
        } else {
            // For monthly/yearly, columns = Week 38, Week 37... (using weekOfYear)
            while ($cursor->lte($end)) {
                $weekNo = $cursor->weekOfYear;
                $key = $cursor->format('Y-') . $weekNo;
                $weekMap[$key] = 'Week ' . $weekNo;
                $cursor->addWeek()->startOfWeek();
            }
        }

        // Ensure chronological sorting (Descending as per image: 38, 37, 36...)
        $weekMap = array_reverse($weekMap, true);

        // 2. Fetch Categories (USING 'title' instead of 'name')
        $categories = \DB::table('categories')->select('id', 'title')->get();

        // 3. Init Matrix Data structure
        $matrix = [
            'sales' => [],
            'returns' => [],
            'cv' => [],
            'total_sales' => array_fill_keys(array_keys($weekMap), 0),
            'total_returns' => array_fill_keys(array_keys($weekMap), 0),
            'total_cv' => array_fill_keys(array_keys($weekMap), 0),
            'net_sales' => array_fill_keys(array_keys($weekMap), 0),
        ];

        foreach ($categories as $cat) {
            $matrix['sales'][$cat->id] = [
                'category_title' => $cat->title, // CHANGED to title
                'weeks' => array_fill_keys(array_keys($weekMap), 0)
            ];
            $matrix['returns'][$cat->id] = [
                'category_title' => $cat->title, // CHANGED to title
                'weeks' => array_fill_keys(array_keys($weekMap), 0)
            ];
            $matrix['cv'][$cat->id] = [
                'category_title' => $cat->title, // CHANGED to title
                'weeks' => array_fill_keys(array_keys($weekMap), 0)
            ];
        }

        // 4. Fetch Sales & Returns Data from order_lines
        $reportData = \DB::table('order_lines')
            ->join('orders', 'order_lines.order_id', '=', 'orders.id')
            ->join('products', 'order_lines.product_id', '=', 'products.id')
            ->whereBetween('order_lines.created_at', [$start, $end])
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', ['cancelled', 'failed'])
            ->select(
                'order_lines.created_at',
                'products.category_id',
                \DB::raw('SUM(order_lines.line_total) as total_sales'),
                \DB::raw('SUM(order_lines.commissionable_volume) as total_cv'),
                // Return value calculation: returned_qty * unit_price
                \DB::raw('SUM(order_lines.returned_quantity * order_lines.unit_price) as total_returns')
            )
            ->groupBy('order_lines.created_at', 'products.category_id')
            ->get();

        // 5. Populate Matrix
        foreach ($reportData as $row) {
            $date = Carbon::parse($row->created_at);

            // Determine Column Key based on period
            $colKey = ($period === 'weekly')
                ? $date->format('Y-m-d')
                : $date->format('Y-') . $date->weekOfYear;

            if (isset($weekMap[$colKey]) && isset($matrix['sales'][$row->category_id])) {

                // Sales
                $sales = round($row->total_sales, 2);
                $matrix['sales'][$row->category_id]['weeks'][$colKey] += $sales;
                $matrix['total_sales'][$colKey] += $sales;

                // Returns (kept negative as per image)
                $returns = round($row->total_returns, 2);
                $matrix['returns'][$row->category_id]['weeks'][$colKey] -= $returns;
                $matrix['total_returns'][$colKey] -= $returns;

                // CV
                $cv = round($row->total_cv, 2);
                $matrix['cv'][$row->category_id]['weeks'][$colKey] += $cv;
                $matrix['total_cv'][$colKey] += $cv;
            }
        }

        // 6. Calculate Net Sales (Sales - Returns)
        foreach ($weekMap as $key => $label) {
            // Since returns are already negative, we can just add them
            $matrix['net_sales'][$key] = round($matrix['total_sales'][$key] + $matrix['total_returns'][$key], 2);
        }

        // 7. Format Response for Frontend Table
        return [
            // 'columns' => $weekMap,
            'sales_by_category' => array_values($matrix['sales']),
            'returns_by_category' => array_values($matrix['returns']),
            'cv_by_category' => array_values($matrix['cv']),
            'totals' => [
                'total_sales' => $matrix['total_sales'],
                'total_returns' => $matrix['total_returns'],
                'total_cv' => $matrix['total_cv'],
                'net_sales' => $matrix['net_sales'],
            ]
        ];
    }

    /**
     * Generates the "Sales Month Calendar" format.
     * Year -> Sales Month (5, 6, 7...) -> Sales Week (16, 17, 18...)
     */
    public function getSalesMonthCalendar(Request $request)
    {
        $year = (int) $request->input('year', Carbon::now()->year);

        // Base start date for the calendar (e.g., 18 APR 2026 as per image)
        $calendarStart = Carbon::create($year, 4, 18)->startOfDay(); // 18 APR
        $calendarEnd   = Carbon::create($year, 12, 31)->endOfDay();  // 31 DEC

        $salesMonths   = [];
        $currentWeekNo = 16; // Starting week number as per image

        // Custom month ranges (as per image)
        $monthRanges = [
            5  => ['start' => "{$year}-04-18", 'end' => "{$year}-05-22"],
            6  => ['start' => "{$year}-05-23", 'end' => "{$year}-06-26"],
            7  => ['start' => "{$year}-06-27", 'end' => "{$year}-07-24"],
            8  => ['start' => "{$year}-07-25", 'end' => "{$year}-08-21"],
            9  => ['start' => "{$year}-08-22", 'end' => "{$year}-09-25"],
            10 => ['start' => "{$year}-09-26", 'end' => "{$year}-10-23"],
            11 => ['start' => "{$year}-10-24", 'end' => "{$year}-11-27"],
            12 => ['start' => "{$year}-11-28", 'end' => "{$year}-12-31"],
        ];

        foreach ($monthRanges as $monthNo => $range) {
            $monthStart = Carbon::parse($range['start'])->startOfDay();
            $monthEnd   = Carbon::parse($range['end'])->endOfDay();

            $weeks     = [];
            $weekStart = $monthStart->copy();

            while ($weekStart->lte($monthEnd)) {
                $weekEnd = $weekStart->copy()->addDays(6)->endOfDay();

                if ($weekEnd->gt($monthEnd)) {
                    $weekEnd = $monthEnd->copy();
                }

                $payoutDate = $weekEnd->copy()->addDays(8)->format('d M Y');

                if ($monthNo == 5) {
                    $rankBasis = 'DEFAULT LAUNCH RANK';
                } else {
                    $rankBasis = 'SALES FROM WEEK ' . $currentWeekNo . ' TO ' . ($currentWeekNo + 2);
                }

                $weeks[] = [
                    'week_no'           => $currentWeekNo,
                    'start_date'        => $weekStart->format('d M Y'),
                    'end_date'          => $weekEnd->format('d M Y'),
                    'commission_payout' => $payoutDate,
                    'rank_basis'        => $rankBasis,
                ];

                $currentWeekNo++;
                $weekStart = $weekEnd->copy()->addDay()->startOfDay();
            }

            $salesMonths[] = [
                'sales_month' => $monthNo,
                'month_name'  => $monthStart->format('F'),
                'weeks'       => $weeks,
            ];
        }

        return response()->json([
            'status'  => true,
            'message' => 'Sales month calendar fetched successfully',
            'data'    => [
                'year'         => $year,
                'sales_months' => $salesMonths,
            ],
        ]);
    }

    /**
     * Resolve period -> [start, end, groupBy, labelFormat]
     */
    private function resolvePeriod(string $period, Request $request): array
    {
        $now = Carbon::now();

        // Custom range if provided
        if ($request->filled('from_date') && $request->filled('to_date')) {
            $start = Carbon::parse($request->from_date)->startOfDay();
            $end   = Carbon::parse($request->to_date)->endOfDay();
        } else {
            switch ($period) {
                case 'weekly': // last 7 days (DEFAULT)
                    $start = $now->copy()->subDays(6)->startOfDay();
                    $end   = $now->copy()->endOfDay();
                    break;

                case 'monthly': // current month
                    $start = $now->copy()->startOfMonth()->startOfDay();
                    $end   = $now->copy()->endOfMonth()->endOfDay();
                    break;

                case 'six_months': // last 6 months
                    $start = $now->copy()->subMonths(5)->startOfMonth()->startOfDay();
                    $end   = $now->copy()->endOfMonth()->endOfDay();
                    break;

                case 'yearly': // current year
                    $start = $now->copy()->startOfYear()->startOfDay();
                    $end   = $now->copy()->endOfYear()->endOfDay();
                    break;

                default: // fallback = last 7 days
                    $start  = $now->copy()->subDays(6)->startOfDay();
                    $end    = $now->copy()->endOfDay();
                    $period = 'weekly';
            }
        }

        // Grouping strategy
        switch ($period) {
            case 'weekly':
                $groupBy     = 'date';
                $labelFormat = 'D';
                break;

            case 'monthly':
                $groupBy     = 'week';
                $labelFormat = 'Week';
                break;

            case 'six_months':
                $groupBy     = 'month';
                $labelFormat = 'M Y';
                break;

            case 'yearly':
                $groupBy     = 'month';
                $labelFormat = 'M';
                break;

            default:
                $groupBy     = 'date';
                $labelFormat = 'Y-m-d';
        }

        return [$start, $end, $groupBy, $labelFormat];
    }

    /**
     * Overall summary
     */
    private function getSummary(Carbon $start, Carbon $end): array
    {
        $orderQuery = Order::whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at');

        $validOrders = (clone $orderQuery)->whereNotIn('status', ['cancelled', 'failed']);

        $totalOrders     = (clone $orderQuery)->count();
        $totalRevenue    = (clone $validOrders)->sum('total_payable');
        $totalGst        = (clone $validOrders)->sum('total_gst');
        $totalShipping   = (clone $validOrders)->sum('shipping_charge');
        $totalCouponDisc = (clone $validOrders)->sum('coupon_discount');
        $totalCommission = (clone $validOrders)->sum('commissionable_volume');

        $totalItems = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNotIn('status', ['cancelled', 'failed']);
        })
            ->sum('quantity');

        $aov = $totalOrders > 0 ? round($totalRevenue / max($totalOrders, 1), 2) : 0;

        return [
            'total_orders'                => $totalOrders,
            'total_items_sold'            => (int) $totalItems,
            'total_revenue'               => round($totalRevenue ?? 0, 2),
            'total_gst_collected'         => round($totalGst ?? 0, 2),
            'total_shipping_charge'       => round($totalShipping ?? 0, 2),
            'total_coupon_discount'       => round($totalCouponDisc ?? 0, 2),
            'total_commissionable_volume' => round($totalCommission ?? 0, 2),
            'average_order_value'         => $aov,
        ];
    }

    /**
     * Flat chart (weekly / monthly).
     * For yearly & six_months we use getChartDataNested() instead.
     */
    private function getChartData(Carbon $start, Carbon $end, string $groupBy, string $labelFormat): array
    {
        $orders = Order::whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['cancelled', 'failed'])
            ->select('id', 'created_at', 'total_payable', 'total_gst')
            ->get();

        $lines = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNotIn('status', ['cancelled', 'failed']);
        })
            ->select('id', 'order_id', 'quantity')
            ->get();

        $buckets        = [];
        $orderBucketMap = [];

        foreach ($orders as $order) {
            $key = $this->bucketKey($order->created_at, $groupBy, $labelFormat);
            $orderBucketMap[$order->id] = $key;

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'label'    => $key,
                    'orders'   => 0,
                    'revenue'  => 0,
                    'gst'      => 0,
                    'items'    => 0,
                    'sort_key' => $this->bucketSortKey($order->created_at, $groupBy),
                ];
            }
            $buckets[$key]['orders']++;
            $buckets[$key]['revenue'] += $order->total_payable;
            $buckets[$key]['gst']     += $order->total_gst;
        }

        foreach ($lines as $line) {
            if (!isset($orderBucketMap[$line->order_id])) continue;
            $key = $orderBucketMap[$line->order_id];
            if (isset($buckets[$key])) {
                $buckets[$key]['items'] += $line->quantity;
            }
        }

        $buckets = $this->fillEmptyBuckets($buckets, $start, $end, $groupBy, $labelFormat);

        uasort($buckets, fn($a, $b) => $a['sort_key'] <=> $b['sort_key']);

        return array_values(array_map(function ($b) {
            unset($b['sort_key']);
            $b['revenue'] = round($b['revenue'], 2);
            $b['gst']     = round($b['gst'], 2);
            return $b;
        }, $buckets));
    }

    /**
     * NESTED chart: Year -> Month -> Week (for yearly / six_months)
     */
    /**
     * NESTED chart: Year -> Month -> Week -> Day
     * Used for yearly / six_months
     */
    private function getChartDataNested(Carbon $start, Carbon $end): array
    {
        // 1. Fetch orders once
        $orders = Order::whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at')
            ->whereNotIn('status', ['cancelled', 'failed'])
            ->select('id', 'created_at', 'total_payable', 'total_gst')
            ->get();

        $lines = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNotIn('status', ['cancelled', 'failed']);
        })
            ->select('id', 'order_id', 'quantity')
            ->get();

        // 2. Build nested buckets keyed by date string (Y-m-d)
        //    dayKey => ['orders','revenue','gst','items']
        $orderDayMap = []; // order_id => 'Y-m-d'
        $days        = [];

        foreach ($orders as $order) {
            $dayKey = $order->created_at->format('Y-m-d');
            $orderDayMap[$order->id] = $dayKey;

            if (!isset($days[$dayKey])) {
                $days[$dayKey] = ['orders' => 0, 'revenue' => 0, 'gst' => 0, 'items' => 0];
            }
            $days[$dayKey]['orders']  += 1;
            $days[$dayKey]['revenue'] += $order->total_payable;
            $days[$dayKey]['gst']     += $order->total_gst;
        }

        foreach ($lines as $line) {
            if (!isset($orderDayMap[$line->order_id])) continue;
            $dayKey = $orderDayMap[$line->order_id];
            $days[$dayKey]['items'] += $line->quantity;
        }

        // 3. Build month -> week -> day skeleton for full range
        $result = [];
        $cursor = $start->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $monthKey = $cursor->format('Y-m');           // e.g. 2026-01
            $monthLbl = $cursor->format('M');             // Jan

            // init month
            if (!isset($result[$monthKey])) {
                $result[$monthKey] = [
                    'label'   => $monthLbl,
                    'orders'  => 0,
                    'revenue' => 0,
                    'gst'     => 0,
                    'items'   => 0,
                    'weeks'   => [],
                ];
            }

            // week no = ceil(day / 7) -> 1..5
            $weekNo   = (int) ceil($cursor->day / 7);
            $weekKey  = 'Week ' . $weekNo;

            if (!isset($result[$monthKey]['weeks'][$weekKey])) {
                $result[$monthKey]['weeks'][$weekKey] = [
                    'label'   => $weekKey,
                    'orders'  => 0,
                    'revenue' => 0,
                    'gst'     => 0,
                    'items'   => 0,
                    'days'    => [],
                ];
            }

            // day entry
            $dayKey = $cursor->format('Y-m-d');
            $d      = $days[$dayKey] ?? ['orders' => 0, 'revenue' => 0, 'gst' => 0, 'items' => 0];

            $result[$monthKey]['weeks'][$weekKey]['days'][$dayKey] = [
                'label'        => $cursor->format('D'),        // Mon, Tue...
                'date'         => $dayKey,                      // 2026-10-06
                'display_date' => $cursor->format('d M Y'),     // 06 Oct 2026
                'orders'       => $d['orders'],
                'revenue'      => round($d['revenue'], 2),
                'gst'          => round($d['gst'], 2),
                'items'        => $d['items'],
            ];

            // roll-up into week + month
            $result[$monthKey]['weeks'][$weekKey]['orders']  += $d['orders'];
            $result[$monthKey]['weeks'][$weekKey]['revenue'] += $d['revenue'];
            $result[$monthKey]['weeks'][$weekKey]['gst']     += $d['gst'];
            $result[$monthKey]['weeks'][$weekKey]['items']   += $d['items'];

            $result[$monthKey]['orders']  += $d['orders'];
            $result[$monthKey]['revenue'] += $d['revenue'];
            $result[$monthKey]['gst']     += $d['gst'];
            $result[$monthKey]['items']   += $d['items'];

            $cursor->addDay();
        }

        // 4. Normalize: sort, round, unwrap associative keys -> arrays
        $months = [];
        foreach ($result as $m) {
            $weeks = [];
            foreach ($m['weeks'] as $w) {
                // days already inserted in chronological order
                $w['days']    = array_values($w['days']);
                $w['revenue'] = round($w['revenue'], 2);
                $w['gst']     = round($w['gst'], 2);
                $weeks[]      = $w;
            }
            // sort weeks numerically
            usort($weeks, function ($a, $b) {
                return (int) filter_var($a['label'], FILTER_SANITIZE_NUMBER_INT)
                    <=> (int) filter_var($b['label'], FILTER_SANITIZE_NUMBER_INT);
            });

            $m['weeks']   = $weeks;
            $m['revenue'] = round($m['revenue'], 2);
            $m['gst']     = round($m['gst'], 2);
            $months[]     = $m;
        }

        return $months;
    }

    /**
     * Helper: bucket key for flat chart
     */
    private function bucketKey(Carbon $date, string $groupBy, string $labelFormat): string
    {
        switch ($groupBy) {
            case 'date':
                return $date->format('D');
            case 'week':
                return 'Week ' . ceil($date->day / 7);
            case 'month':
                return $date->format($labelFormat);
            default:
                return $date->format('Y-m-d');
        }
    }

    /**
     * Helper: sort key for flat chart
     */
    private function bucketSortKey(Carbon $date, string $groupBy): string
    {
        switch ($groupBy) {
            case 'date':
                return $date->format('Y-m-d');
            case 'week':
                return $date->format('Y-m') . '-' . str_pad(ceil($date->day / 7), 2, '0', STR_PAD_LEFT);
            case 'month':
                return $date->format('Y-m');
            default:
                return $date->format('Y-m-d');
        }
    }

    /**
     * Helper: fill empty buckets for flat chart
     */
    private function fillEmptyBuckets(array $buckets, Carbon $start, Carbon $end, string $groupBy, string $labelFormat): array
    {
        if ($groupBy === 'date') {
            $cursor = $start->copy();
            while ($cursor->lte($end)) {
                $key = $cursor->format('D');
                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'label'    => $key,
                        'orders'   => 0,
                        'revenue'  => 0,
                        'gst'      => 0,
                        'items'    => 0,
                        'sort_key' => $cursor->format('Y-m-d'),
                    ];
                }
                $cursor->addDay();
            }
        } elseif ($groupBy === 'week') {
            $temp   = $start->copy()->startOfMonth();
            $weekNo = 1;
            while ($temp->lte($end)) {
                $key = 'Week ' . $weekNo;
                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'label'    => $key,
                        'orders'   => 0,
                        'revenue'  => 0,
                        'gst'      => 0,
                        'items'    => 0,
                        'sort_key' => $temp->format('Y-m') . '-' . str_pad($weekNo, 2, '0', STR_PAD_LEFT),
                    ];
                }
                $temp->addDays(7);
                $weekNo++;
            }
        } elseif ($groupBy === 'month') {
            $temp = $start->copy()->startOfMonth();
            while ($temp->lte($end)) {
                $key = $temp->format($labelFormat);
                if (!isset($buckets[$key])) {
                    $buckets[$key] = [
                        'label'    => $key,
                        'orders'   => 0,
                        'revenue'  => 0,
                        'gst'      => 0,
                        'items'    => 0,
                        'sort_key' => $temp->format('Y-m'),
                    ];
                }
                $temp->addMonth();
            }
        }

        return $buckets;
    }

    // ------------------------------------------------------------------
    // Existing helper methods (unchanged) — just ensure they exist
    // ------------------------------------------------------------------





    // private function getTopProducts(Carbon $start, Carbon $end, int $limit = 10): array
    // {
    //     return OrderLine::whereHas('order', function ($q) use ($start, $end) {
    //         $q->whereBetween('created_at', [$start, $end])
    //             ->whereNotIn('status', ['cancelled', 'failed']);
    //     })
    //         ->select(
    //             'product_id',
    //             DB::raw('SUM(quantity) as total_qty'),
    //             DB::raw('SUM(line_total) as total_revenue')
    //         )
    //         ->groupBy('product_id')
    //         ->orderByDesc('total_qty')
    //         ->limit($limit)
    //         ->with('product:id,name,product_code,slug,retail_price')
    //         ->get()
    //         ->map(fn($row) => [
    //             'product_id'    => $row->product_id,
    //             'name'          => $row->product->name ?? 'N/A',
    //             'product_code'  => $row->product->product_code ?? null,
    //             'slug'          => $row->product->slug ?? null,
    //             'total_qty'     => (int) $row->total_qty,
    //             'total_revenue' => round($row->total_revenue, 2),
    //         ])
    //         ->toArray();
    // }
    private function getTopProducts(Carbon $start, Carbon $end, int $limit = 10): array
    {
        return OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNotIn('status', ['cancelled', 'failed', 'payment_failed', 'pending']);
        })
            ->select(
                'product_id',
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('SUM(line_total) as total_revenue')
            )
            ->groupBy('product_id')
            ->orderByDesc('total_qty')
            // ->limit($limit)
            ->with([
                'product:id,name,product_code,slug,retail_price',
                'product.images'
            ])
            ->get()
            ->map(function ($row) {

                $productImage = $row->product?->images?->first()?->image;

                return [
                    'product_id'    => $row->product_id,
                    'name'          => $row->product?->name ?? 'N/A',
                    'product_code'  => $row->product?->product_code ?? null,
                    'slug'          => $row->product?->slug ?? null,
                    'image'         => !empty($productImage)
                        ? asset('storage/' . ltrim($productImage, '/'))
                        : null,
                    'total_qty'     => (int) $row->total_qty,
                    'total_revenue' => round((float) $row->total_revenue, 2),
                ];
            })
            ->toArray();
    }


    private function getOrderStatusBreakdown(Carbon $start, Carbon $end): array
    {
        // Order-line level breakdown (delivery_status based)
        $deliveryBreakdown = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNull('deleted_at');
        })
            ->select(
                'delivery_status',
                DB::raw('COUNT(*) as line_count'),
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('SUM(line_total) as total_amount')
            )
            ->groupBy('delivery_status')
            ->get()
            ->map(fn($row) => [
                'delivery_status' => $row->delivery_status ?? 'pending',
                'line_count'      => (int) $row->line_count,
                'total_qty'       => (int) $row->total_qty,
                'total_amount'    => round($row->total_amount ?? 0, 2),
            ])
            ->toArray();

        // Order-line level breakdown (return_status based)
        $returnBreakdown = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNull('deleted_at');
        })
            ->select(
                'return_status',
                DB::raw('COUNT(*) as line_count'),
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('SUM(line_total) as total_amount')
            )
            ->groupBy('return_status')
            ->get()
            ->map(fn($row) => [
                'return_status' => $row->return_status ?? 'none',
                'line_count'    => (int) $row->line_count,
                'total_qty'     => (int) $row->total_qty,
                'total_amount'  => round($row->total_amount ?? 0, 2),
            ])
            ->toArray();

        // Order-line level breakdown (cancellation based)
        $cancelBreakdown = OrderLine::whereHas('order', function ($q) use ($start, $end) {
            $q->whereBetween('created_at', [$start, $end])
                ->whereNull('deleted_at');
        })
            ->select(
                DB::raw("CASE
                WHEN cancelled_at IS NOT NULL THEN 'cancelled'
                ELSE 'active'
            END as cancel_state"),
                DB::raw('COUNT(*) as line_count'),
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('SUM(line_total) as total_amount')
            )
            ->groupBy('cancel_state')
            ->get()
            ->map(fn($row) => [
                'cancel_state' => $row->cancel_state,
                'line_count'   => (int) $row->line_count,
                'total_qty'    => (int) $row->total_qty,
                'total_amount' => round($row->total_amount ?? 0, 2),
            ])
            ->toArray();

        return [
            'by_delivery_status' => $deliveryBreakdown,
            'by_return_status'   => $returnBreakdown,
            'by_cancellation'    => $cancelBreakdown,
        ];
    }

    private function getTopDistributors(Carbon $start, Carbon $end, int $limit = 10): array
    {
        return Order::whereBetween('orders.created_at', [$start, $end])
            ->whereNull('orders.deleted_at')
            ->whereNotIn('orders.status', ['cancelled', 'failed'])
            ->join('users', 'users.id', '=', 'orders.user_id')
            ->select(
                'orders.user_id',
                'users.full_name',
                'users.email',
                DB::raw('COUNT(orders.id) as total_orders'),
                DB::raw('SUM(orders.total_payable) as total_revenue')
            )
            ->groupBy('orders.user_id', 'users.full_name', 'users.email')
            ->orderByDesc('total_revenue')
            ->limit($limit)
            ->get()
            ->map(fn($row) => [
                'user_id'       => $row->user_id,
                'name'          => $row->full_name,
                'email'         => $row->email,
                'total_orders'  => (int) $row->total_orders,
                'total_revenue' => round($row->total_revenue, 2),
            ])
            ->toArray();
    }

    private function getPaymentBreakdown(Carbon $start, Carbon $end): array
    {
        return Order::whereBetween('created_at', [$start, $end])
            ->whereNotIn('status', ['cancelled', 'failed'])
            ->select(
                'payment_gateway',
                DB::raw('COUNT(*) as count'),
                DB::raw('SUM(amount_paid) as amount')
            )
            ->groupBy('payment_gateway')
            ->get()
            ->map(fn($row) => [
                'payment_gateway' => $row->payment_gateway ?? 'unknown',
                'count'           => (int) $row->count,
                'amount'          => round($row->amount ?? 0, 2),
            ])
            ->toArray();
    }

    private function getReturnRefundSummary(Carbon $start, Carbon $end): array
    {
        $totalReturns = DB::table('returns')
            ->whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at')
            ->count();

        $approvedReturns = DB::table('returns')
            ->whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at')
            ->whereIn('status', ['approved', 'completed'])
            ->count();

        $totalRefundAmount = DB::table('refunds')
            ->whereBetween('created_at', [$start, $end])
            ->whereIn('status', ['completed', 'success'])
            ->sum('amount');

        $reversedCv = DB::table('returns')
            ->whereBetween('created_at', [$start, $end])
            ->whereNull('deleted_at')
            ->sum('total_cv_reversed');

        return [
            'total_return_requests' => $totalReturns,
            'approved_returns'      => $approvedReturns,
            'total_refund_amount'   => round($totalRefundAmount ?? 0, 2),
            'total_cv_reversed'     => round($reversedCv ?? 0, 2),
        ];
    }

    public function toggleBestSeller(Request $request, $id)
    {
        $validated = $request->validate([
            'is_best_seller' => 'required|in:0,1',
        ]);

        $product = Product::find($id);

        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Product not found.',
            ], 404);
        }

        $product->is_best_seller = (int) $validated['is_best_seller'];
        $product->save();

        return response()->json([
            'success' => true,
            'message' => $product->is_best_seller
                ? 'Product marked as best seller successfully.'
                : 'Product removed from best sellers successfully.',
            'data' => [
                'id' => $product->id,
                'name' => $product->name,
                'product_code' => $product->product_code,
                'is_best_seller' => (int) $product->is_best_seller,
            ],
        ], 200);
    }

    public function getStock($id)
    {
        try {
            $product = \App\Models\Product::select('id', 'stock_quantity')->find($id);

            if (!$product) {
                return response()->json([
                    'success' => false,
                    'message' => 'Product not found.',
                ], 404);
            }

            $stockQuantity = (int) $product->stock_quantity;

            return response()->json([
                'success' => true,
                'data' => [
                    'product_id' => $product->id,
                    'stock_quantity' => $stockQuantity,
                    'available' => $stockQuantity > 0,
                ],
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function mandatoryProduct()
    {
        $product = Product::with('images', 'category', 'subcategory', 'brand', 'taxCategory')
            ->where('is_mandatory', 1)
            ->first();

        $product->each(function ($item) {
            $item->images->each(function ($image) {
                $image->image_url = asset('storage/' . $image->image);
            });
        });

        return response()->json([
            'success' => true,
            'message' => 'Data fetched successfully',
            'data'   => $product
        ]);
    }

    public function checkCartStock($id)
    {
        try {
            $cart = \App\Models\Cart::with('items')->find($id);

            if (!$cart) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cart not found.',
                ], 404);
            }

            $items = $cart->items;

            if ($items->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cart is empty.',
                ], 422);
            }

            $result          = [];
            $allAvailable    = true;
            $availableCount  = 0;
            $unavailableCount = 0;

            foreach ($items as $item) {
                $requestedQty = (int) $item->quantity;

                // ---------- Variant item ----------
                if (!empty($item->variant_id)) {
                    $variant = \App\Models\ProductVariant::select('id', 'product_id', 'stock_quantity')
                        ->find($item->variant_id);

                    if (!$variant) {
                        $allAvailable = false;
                        $unavailableCount++;
                        $result[] = [
                            'cart_item_id'       => $item->id,
                            'product_id'         => $item->product_id,
                            'variant_id'         => $item->variant_id,
                            'requested_quantity' => $requestedQty,
                            'stock_quantity'     => 0,
                            'available'          => false,
                            'status'             => 'not_found',
                            'message'            => 'Variant not found.',
                        ];
                        continue;
                    }

                    $stock       = (int) $variant->stock_quantity;
                    $isAvailable = $stock > 0 && $stock >= $requestedQty;

                    $isAvailable ? $availableCount++ : $unavailableCount++;
                    if (!$isAvailable) {
                        $allAvailable = false;
                    }

                    $result[] = [
                        'cart_item_id'       => $item->id,
                        'product_id'         => $variant->product_id,
                        'variant_id'         => $variant->id,
                        'requested_quantity' => $requestedQty,
                        'stock_quantity'     => $stock,
                        'available'          => $isAvailable,
                        'status'             => $isAvailable ? 'available' : 'out_of_stock',
                    ];
                    continue;
                }

                // ---------- Simple product ----------
                $product = \App\Models\Product::select('id', 'stock_quantity')
                    ->find($item->product_id);

                if (!$product) {
                    $allAvailable = false;
                    $unavailableCount++;
                    $result[] = [
                        'cart_item_id'       => $item->id,
                        'product_id'         => $item->product_id,
                        'variant_id'         => null,
                        'requested_quantity' => $requestedQty,
                        'stock_quantity'     => 0,
                        'available'          => false,
                        'status'             => 'not_found',
                        'message'            => 'Product not found.',
                    ];
                    continue;
                }

                $stock       = (int) $product->stock_quantity;
                $isAvailable = $stock > 0 && $stock >= $requestedQty;

                $isAvailable ? $availableCount++ : $unavailableCount++;
                if (!$isAvailable) {
                    $allAvailable = false;
                }

                $result[] = [
                    'cart_item_id'       => $item->id,
                    'product_id'         => $product->id,
                    'variant_id'         => null,
                    'requested_quantity' => $requestedQty,
                    'stock_quantity'     => $stock,
                    'available'          => $isAvailable,
                    'status'             => $isAvailable ? 'available' : 'out_of_stock',
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'cart_id'            => $cart->id,
                    'all_available'      => $allAvailable,
                    'total_items'        => $items->count(),
                    'available_items'    => $availableCount,
                    'unavailable_items'  => $unavailableCount,
                    'items'              => $result,
                ],
                'message' => $allAvailable
                    ? 'All items are available.'
                    : 'Some items are unavailable. Please update your cart.',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function toggleMandatory(Request $request, $id)
    {
        try {
            $result = DB::transaction(function () use ($id) {

                // Lock product records to prevent concurrent updates
                $products = Product::query()
                    ->lockForUpdate()
                    ->get();

                $product = $products->firstWhere('id', $id);

                if (!$product) {
                    return [
                        'status' => false,
                        'code' => 404,
                        'message' => 'Product not found.',
                    ];
                }

                // If the same product is already mandatory, turn it OFF
                if ($product->is_mandatory) {

                    $product->update([
                        'is_mandatory' => false
                    ]);

                    return [
                        'status' => true,
                        'code' => 200,
                        'message' => 'Mandatory status removed from this product.',
                        'data' => [
                            'product_id' => $product->id,
                            'is_mandatory' => false,
                        ],
                    ];
                }

                // Find previous mandatory product
                $previousProduct = $products->firstWhere('is_mandatory', true);

                // Remove previous mandatory status
                if ($previousProduct) {
                    $previousProduct->update([
                        'is_mandatory' => false
                    ]);
                }

                // Set new mandatory product
                $product->update([
                    'is_mandatory' => true
                ]);

                return [
                    'status' => true,
                    'code' => 200,
                    'message' => $previousProduct
                        ? 'Previous mandatory product has been removed and the new product has been set as mandatory.'
                        : 'Product has been set as mandatory.',
                    'data' => [
                        'product_id' => $product->id,
                        'is_mandatory' => true,
                        'previous_product' => $previousProduct ? [
                            'id' => $previousProduct->id,
                            'name' => $previousProduct->name,
                        ] : null,
                    ],
                ];
            });

            return response()->json(
                collect($result)->except('code')->all(),
                $result['code']
            );
        } catch (\Throwable $e) {

            \Log::error('Toggle mandatory product error: ' . $e->getMessage());

            return response()->json([
                'status' => false,
                'message' => 'Something went wrong.',
            ], 500);
        }
    }

    public function catalogue(Request $request)
    {
        // 1. Base Query (Eager load relationships)
        $query = Product::with([
            'brand',
            'category',
            'subcategory',
            'images' => function ($q) {
                $q->limit(4);
            }
        ])->whereHas('brand', function ($q) {
            $q->where('status', true);
        });

        // 2. Apply Filters
        // Category filter
        if ($request->has('category_ids') && $request->category_ids) {
            $categoryIds = is_array($request->category_ids)
                ? $request->category_ids
                : explode(',', $request->category_ids);

            $query->whereIn('category_id', array_filter($categoryIds));
        }

        // Subcategory filter
        if ($request->has('subcategory_ids') && $request->subcategory_ids) {
            $subcategoryIds = is_array($request->subcategory_ids)
                ? $request->subcategory_ids
                : explode(',', $request->subcategory_ids);

            $query->whereIn('subcategory_id', array_filter($subcategoryIds));
        }

        // Brand filter
        if ($request->has('brand_ids') && $request->brand_ids) {
            $brandIds = is_array($request->brand_ids)
                ? $request->brand_ids
                : explode(',', $request->brand_ids);

            $query->whereIn('brand_id', array_filter($brandIds));
        }

        // Search filter
        if ($request->has('search') && trim($request->search) !== '') {
            $search = trim($request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'LIKE', "%{$search}%")
                    ->orWhere('product_code', 'LIKE', "%{$search}%")
                    ->orWhere('slug', 'LIKE', "%{$search}%");
            });
        }

        // Sort by distributor price
        $sortParam = $request->get('sort');
        if ($sortParam === 'price-low') {
            $query->orderBy('distributor_price', 'asc');
        } elseif ($sortParam === 'price-high') {
            $query->orderBy('distributor_price', 'asc');
        } else {
            $query->orderBy('created_at', 'asc');
        }

        // 3. Fetch Products
        $products = $query->get();

        // 4. Format & Group by Category -> Brand
        $groupedData = $products->groupBy(function ($product) {
            // Primary Group: Category ID
            return $product->category_id ?? 0;
        })->map(function ($categoryProducts, $categoryId) {

            $firstProduct = $categoryProducts->first();
            $category = $firstProduct->category;

            // Secondary Group: Brand ID
            $brands = $categoryProducts->groupBy(function ($product) {
                return $product->brand_id ?? 0;
            })->map(function ($brandProducts, $brandId) {

                $firstBrandProduct = $brandProducts->first();
                $brand = $firstBrandProduct->brand;

                return [
                    'brand_id'    => $brandId,
                    'brand_title' => $brand ? $brand->title : 'Unknown Brand',
                    'brand_logo'  => $brand && $brand->logo
                        ? asset('storage/' . $brand->logo)
                        : null,

                    'products' => $brandProducts->map(function ($product) {
                        return [
                            'id'              => $product->id,
                            'name'            => $product->name,
                            'slug'            => $product->slug,
                            'product_code'    => $product->product_code,
                            'description'     => $product->description,

                            // Subcategory Data
                            'subcategory_name' => $product->subcategory?->name,

                            // Distributor Pricing Only
                            'distributor_price' => $product->distributor_price,
                            'distributor_mrp'   => $product->distributor_mrp,

                            // Images (Max 4)
                            'images' => $product->images->map(function ($image) {
                                return [
                                    'id'         => $image->id,
                                    'image_url'  => asset('storage/' . $image->image),
                                    'is_primary' => (bool) $image->is_primary,
                                ];
                            })->values()->toArray(),
                        ];
                    })->values()->toArray(),
                ];
            })->values()->toArray();

            return [
                'category_id'    => $categoryId,
                'category_title' => $category ? $category->title : 'Uncategorized',
                'category_logo'  => $category && $category->image
                    ? asset('storage/categories/' . $category->image)
                    : null,
                'brands'         => $brands,
            ];
        })->values()->toArray();

        // 5. Get Settings (About Konnecto)
        $aboutSetting = Setting::where('key', 'about_konnecto')->first();
        $aboutKonnecto = $aboutSetting ? $aboutSetting->value : null;

        // 6. Return Response
        return response()->json([
            'success'        => true,
            'total_categories' => count($groupedData),
            'data'           => $groupedData, // Grouped: Category -> Brand -> Products
            'settings'       => [
                'about_konnecto' => $aboutKonnecto
            ]
        ]);
    }

    public function updatePurchasePermission(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'product_ids' => 'required|array|min:1',
            'product_ids.*' => 'required|integer|distinct|exists:products,id',
            'allowed_purchsed' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed.',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {

            DB::beginTransaction();

            Product::whereIn('id', $request->product_ids)
                ->update([
                    'allowed_purchsed' => $request->allowed_purchsed,
                    'updated_at' => now(),
                ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => $request->allowed_purchsed
                    ? 'Selected products are now allowed for purchase.'
                    : 'Purchase permission removed from selected products.',
                'data' => [
                    'product_ids' => $request->product_ids,
                    'allowed_purchsed' => (bool) $request->allowed_purchsed,
                    'updated_count' => count($request->product_ids),
                ],
            ], 200);
        } catch (\Exception $e) {

            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Something went wrong.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
