<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderLine;
use App\Models\OrderReturn;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Services\ReturnService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;
use Exception;
use Illuminate\Support\Facades\Log;
use App\Traits\AuditLogTrait;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;

class ReturnController extends Controller
{
    use AuditLogTrait;

    protected ReturnService $returnService;

    public function __construct(ReturnService $returnService)
    {
        $this->returnService = $returnService;
    }

    public function getRefundableAmount(Order $order): float
    {
        $alreadyRefunded = Refund::where('order_id', $order->id)
            ->whereIn('status', ['initiated', 'completed'])
            ->sum('amount');

        return max(0, (float) $order->amount_paid - (float) $alreadyRefunded);
    }

    /**
     * Get return eligibility for an order
     * GET /api/returns/eligibility
     */
    public function eligibility(Request $request): JsonResponse
    {
        try {
            $validated = $request->validate([
                'order_reference' => 'required|string|exists:orders,order_reference',
            ]);

            $result = $this->returnService->getReturnEligibility(
                auth()->id(),
                $validated['order_reference']
            );

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters provided',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Initiate a return request
     * POST /api/returns/initiate
     */


    // public function initiate(Request $request): JsonResponse
    // {
    //     try {
    //         $validated = $request->validate([
    //             'order_reference' => 'required|string|exists:orders,order_reference',
    //             'tracking_id'     => 'nullable|string|max:100',
    //             'courier'         => 'nullable|string|max:100',
    //             'return_reason'   => 'nullable|string|max:1000',

    //             // Order-level general images only
    //             'return_images'   => 'nullable|array|max:10',
    //             'return_images.*' => 'image|max:5120',
    //         ]);

    //         // Load order + lines
    //         $order = Order::where('order_reference', $validated['order_reference'])
    //             ->where('user_id', auth()->id())
    //             ->with('lines.product')
    //             ->firstOrFail();

    //         // Non-returnable check (any line)
    //         $nonReturnable = $order->lines->filter(fn($l) => !$l->is_returnable);
    //         if ($nonReturnable->isNotEmpty()) {
    //             $names = $nonReturnable->map(fn($l) => $l->product->name ?? "Line #{$l->id}")->implode(', ');
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => "Return is not allowed for: {$names}",
    //             ], 403);
    //         }

    //         // Store general images
    //         $generalPaths = $this->processReturnImages($validated)['general_image_paths'] ?? [];

    //         $result = $this->returnService->initiateReturn(
    //             auth()->id(),
    //             $validated['order_reference'],
    //             $validated['tracking_id'] ?? null,
    //             $validated['courier'] ?? null,
    //             $validated['return_reason'] ?? null,
    //             $generalPaths
    //         );

    //         return response()->json($result);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid parameters provided.',
    //             'errors'  => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }

    public function initiate(Request $request): JsonResponse
    {
        // dd($request->all());
        try {
            $validated = $request->validate([
                'order_reference'          => 'required|string|exists:orders,order_reference',
                'tracking_id'              => 'nullable|string|max:100',
                'courier'                  => 'nullable|string|max:100',
                'return_reason'            => 'nullable|string|max:1000',

                // General order-level uploaded images
                'return_images'             => 'nullable|array|max:10',
                'return_images.*'           => 'image|max:5120',

                // Optional already-uploaded general image paths
                'general_image_paths'       => 'nullable|array|max:10',
                'general_image_paths.*'     => 'nullable|string',

                // Return items
                'items'                     => 'nullable|array',
                'items.*.order_line_id'     => 'nullable|integer',
                'items.*.quantity'          => 'nullable|integer|min:1',
                'items.*.reason'            => 'nullable|string|max:1000',

                // Newly uploaded item images
                'items.*.images'            => 'nullable|array|max:10',
                'items.*.images.*'          => 'image|max:5120',

                // Already-uploaded item image paths
                'items.*.image_paths'       => 'nullable|array|max:10',
                'items.*.image_paths.*'     => 'nullable|string',
            ]);

            $order = Order::where('order_reference', $validated['order_reference'])
                ->where('user_id', auth()->id())
                ->with('lines.product')
                ->firstOrFail();

            // Non-returnable check
            $nonReturnable = $order->lines->filter(fn($line) => !$line->is_returnable);

            if ($nonReturnable->isNotEmpty()) {
                $names = $nonReturnable
                    ->map(fn($line) => $line->product->name ?? "Line #{$line->id}")
                    ->implode(', ');

                return response()->json([
                    'success' => false,
                    'message' => "Return is not allowed for: {$names}",
                ], 403);
            }

            /*
         * =====================================================
         * 1. PROCESS GENERAL IMAGES
         * =====================================================
         */

            $generalImagePaths = $validated['general_image_paths'] ?? [];

            foreach ($request->file('return_images', []) as $file) {
                if ($file && $file->isValid()) {
                    $generalImagePaths[] = $file->store('returns/general', 'public');
                }
            }

            $generalImagePaths = array_values(array_filter(
                $generalImagePaths,
                fn($path) => is_string($path) && $path !== ''
            ));

            /*
         * =====================================================
         * 2. PROCESS ITEM IMAGES AND REASONS
         * =====================================================
         */

            $requestItems = $validated['items'] ?? [];

            foreach ($requestItems as $index => &$item) {
                $imagePaths = $item['image_paths'] ?? [];

                // Store newly uploaded item images
                foreach ($request->file("items.{$index}.images", []) as $file) {
                    if ($file && $file->isValid()) {
                        $imagePaths[] = $file->store('returns/items', 'public');
                    }
                }

                $item['image_paths'] = array_values(array_filter(
                    $imagePaths,
                    fn($path) => is_string($path) && $path !== ''
                ));

                $item['reason'] = $item['reason'] ?? null;

                unset($item['images']);
            }

            unset($item);

            /*
         * =====================================================
         * 3. BUILD COMPLETE PAYLOAD
         * =====================================================
         */

            $payload = [
                'order_reference'    => $validated['order_reference'],
                'tracking_id'        => $validated['tracking_id'] ?? null,
                'courier'            => $validated['courier'] ?? null,
                'return_reason'      => $validated['return_reason'] ?? null,
                'items'              => $requestItems,
                'general_image_paths' => $generalImagePaths,
            ];

            /*
         * =====================================================
         * 4. INITIATE RETURN
         * =====================================================
         */

            $result = $this->returnService->initiateReturn(
                auth()->id(),
                $payload['order_reference'],
                $payload['tracking_id'],
                $payload['courier'],
                $payload['return_reason'],
                $payload
            );

            return response()->json($result);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters provided.',
                'errors'  => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }


    public function cancel(int $returnId)
    {
        try {
            $result = $this->returnService->cancelReturn(
                auth()->id(),
                $returnId
            );

            return response()->json($result);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Process and store return images.
     */
    // private function processReturnImages(array $data): array
    // {
    //     /*
    //      * General images.
    //      */
    //     $generalImagePaths = [];

    //     if (
    //         isset($data['return_images']) &&
    //         is_array($data['return_images'])
    //     ) {
    //         foreach ($data['return_images'] as $image) {

    //             if (!$image) {
    //                 continue;
    //             }

    //             $path = $image->store(
    //                 'returns/general',
    //                 'public'
    //             );

    //             $generalImagePaths[] = $path;
    //         }
    //     }

    //     /*
    //      * Store item-specific images.
    //      */
    //     if (
    //         isset($data['items']) &&
    //         is_array($data['items'])
    //     ) {
    //         foreach ($data['items'] as $index => $item) {

    //             $itemImagePaths = [];

    //             if (
    //                 isset($item['images']) &&
    //                 is_array($item['images'])
    //             ) {
    //                 foreach ($item['images'] as $image) {

    //                     if (!$image) {
    //                         continue;
    //                     }

    //                     $path = $image->store(
    //                         'returns/items',
    //                         'public'
    //                     );

    //                     $itemImagePaths[] = $path;
    //                 }
    //             }

    //             /*
    //              * Replace uploaded files with paths.
    //              */
    //             $data['items'][$index]['image_paths'] = $itemImagePaths;

    //             /*
    //              * Never send UploadedFile objects to service.
    //              */
    //             unset($data['items'][$index]['images']);
    //         }
    //     }

    //     /*
    //      * Remove original return_images UploadedFile array.
    //      */
    //     unset($data['return_images']);

    //     /*
    //      * Always send an array.
    //      */
    //     $data['general_image_paths'] = $generalImagePaths;

    //     return $data;
    // }

    /**
     * Store uploaded return images and return the enriched payload.
     *
     * Returns $data with:
     *   - $data['general_image_paths']       : array<int, string>
     *   - $data['items'][i]['image_paths']   : array<int, string>
     *   - $data['items'][i]['images']        : unset
     *   - $data['return_images']             : unset
     */
    private function processReturnImages(array $data): array
    {
        /*
     * 1) General (order-level) images
     */
        $generalImagePaths = [];

        if (isset($data['return_images']) && is_array($data['return_images'])) {
            foreach ($data['return_images'] as $image) {
                if (!$image instanceof \Illuminate\Http\UploadedFile) {
                    continue;
                }
                $generalImagePaths[] = $image->store('returns/general', 'public');
            }
        }

        /*
     * 2) Per-line item images
     */
        if (isset($data['items']) && is_array($data['items'])) {
            foreach ($data['items'] as $index => $item) {

                $itemImagePaths = [];

                if (isset($item['images']) && is_array($item['images'])) {
                    foreach ($item['images'] as $image) {
                        if (!$image instanceof \Illuminate\Http\UploadedFile) {
                            continue;
                        }
                        $itemImagePaths[] = $image->store('returns/items', 'public');
                    }
                }

                $data['items'][$index]['image_paths'] = $itemImagePaths;
                unset($data['items'][$index]['images']);
            }
        }

        unset($data['return_images']);

        $data['general_image_paths'] = $generalImagePaths;

        return $data;
    }

    /**
     * Get user's return history
     * GET /api/returns/my-returns
     */
    public function myReturns(Request $request): JsonResponse
    {
        try {
            $returns = $this->returnService->getUserReturns(auth()->id());

            return response()->json([
                'success' => true,
                'data' => $returns,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Get single return details for user
     * GET /api/returns/{id}
     */
    public function show(int $returnId): JsonResponse
    {
        try {
            $return = $this->returnService->getUserReturn(auth()->id(), $returnId);

            if (!$return) {
                return response()->json([
                    'success' => false,
                    'message' => 'Return not found',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $return,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    // =========================================================================
    // ADMIN ROUTES (protected by admin middleware)
    // =========================================================================

    /**
     * Admin: Get all return requests
     * GET /api/admin/returns
     */
    public function adminIndex(Request $request): JsonResponse
    {
        try {
            $status = $request->query('status');
            $result = $this->returnService->getReturnsForAdmin($status);

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Admin: Get single return details
     * GET /api/admin/returns/{id}
     */
    public function adminShow(int $returnId): JsonResponse
    {
        try {
            $return = $this->returnService->getReturnForAdmin($returnId);

            return response()->json([
                'success' => true,
                'data' => $return,
            ]);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Admin: Approve return request
     * POST /api/admin/returns/{id}/approve
     */

    // public function adminApprove(Request $request, int $returnId): JsonResponse
    // {
    //     try {
    //         $validated = $request->validate([
    //             'admin_notes' => 'nullable|string|max:500',
    //         ]);

    //         // Get return before approval for audit
    //         $return = OrderReturn::with('order')->find($returnId);
    //         $oldStatus = $return?->status;
    //         $oldRefundStatus = $return?->refund_status;

    //         $result = $this->returnService->approveReturn(
    //             $returnId,
    //             auth()->id(),
    //             $validated['admin_notes'] ?? null
    //         );

    //         // Log return approval
    //         $this->logAudit(
    //             'return_approve',
    //             'returns',
    //             [
    //                 'return_id' => $returnId,
    //                 'status' => $oldStatus,
    //                 'refund_status' => $oldRefundStatus,
    //                 'order_id' => $return?->order_id,
    //                 'order_reference' => $return?->order?->order_reference,
    //                 'amount' => $return?->total_refund_amount,
    //                 'items' => $return?->items,
    //             ],
    //             [
    //                 'return_id' => $returnId,
    //                 'status' => 'approved',
    //                 'refund_status' => 'approved',
    //                 'approved_by' => auth()->id(),
    //                 'approved_at' => now()->toDateTimeString(),
    //                 'admin_notes' => $validated['admin_notes'] ?? null,
    //                 'order_id' => $return?->order_id,
    //                 'order_reference' => $return?->order?->order_reference,
    //                 'return_amount' => $return?->total_refund_amount,
    //             ]
    //         );

    //         return response()->json($result);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid parameters provided',
    //             'errors' => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }
    public function adminApprove(Request $request, int $returnId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'admin_notes' => 'nullable|string|max:500',
            ]);

            // Get return before approval for audit
            $return = OrderReturn::with('order')->find($returnId);
            $oldStatus = $return?->status;
            $oldRefundStatus = $return?->refund_status;

            $result = $this->returnService->approveReturn(
                $returnId,
                auth()->id(),
                $validated['admin_notes'] ?? null
            );

            if ($return && $return->order) {
                $return->order->update([
                    'status'        => 'return_approved',
                ]);
            }

            $this->logAudit(
                'return_approve',
                'returns',
                [
                    'return_id' => $returnId,
                    'status' => $oldStatus,
                    'refund_status' => $oldRefundStatus,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'amount' => $return?->total_refund_amount,
                    'items' => $return?->items,
                ],
                [
                    'return_id' => $returnId,
                    'status' => 'approved',
                    'refund_status' => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now()->toDateTimeString(),
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'return_amount' => $return?->total_refund_amount,
                ]
            );

            return response()->json($result);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters provided',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }
    /**
     * Admin: Reject return request
     * POST /api/admin/returns/{id}/reject
     */

    // public function adminReject(Request $request, int $returnId): JsonResponse
    // {
    //     try {
    //         $validated = $request->validate([
    //             'rejection_reason' => 'required|string|max:500',
    //         ]);

    //         // Get return before rejection for audit
    //         $return = OrderReturn::with('order')->find($returnId);
    //         $oldStatus = $return?->status;

    //         $result = $this->returnService->rejectReturn(
    //             $returnId,
    //             auth()->id(),
    //             $validated['rejection_reason']
    //         );

    //         // Log return rejection
    //         $this->logAudit(
    //             'return_reject',
    //             'returns',
    //             [
    //                 'return_id' => $returnId,
    //                 'status' => $oldStatus,
    //                 'order_id' => $return?->order_id,
    //                 'order_reference' => $return?->order?->order_reference,
    //                 'amount' => $return?->total_refund_amount,
    //                 'items' => $return?->items,
    //             ],
    //             [
    //                 'return_id' => $returnId,
    //                 'status' => 'rejected',
    //                 'rejected_by' => auth()->id(),
    //                 'rejected_at' => now()->toDateTimeString(),
    //                 'rejection_reason' => $validated['rejection_reason'],
    //                 'order_id' => $return?->order_id,
    //                 'order_reference' => $return?->order?->order_reference,
    //                 'return_amount' => $return?->total_refund_amount,
    //             ]
    //         );

    //         return response()->json($result);
    //     } catch (ValidationException $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => 'Invalid parameters provided',
    //             'errors' => $e->errors(),
    //         ], 422);
    //     } catch (Exception $e) {
    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }
    public function adminReject(Request $request, int $returnId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'rejection_reason' => 'required|string|max:500',
            ]);

            // Get return before rejection for audit
            $return = OrderReturn::with('order')->find($returnId);
            $oldStatus = $return?->status;

            $result = $this->returnService->rejectReturn(
                $returnId,
                auth()->id(),
                $validated['rejection_reason']
            );

            //  ORDER STATUS — pura order return_rejected
            if ($return && $return->order) {
                $return->order->update([
                    'status'        => 'return_rejected',
                ]);
            }

            $this->logAudit(
                'return_reject',
                'returns',
                [
                    'return_id' => $returnId,
                    'status' => $oldStatus,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'amount' => $return?->total_refund_amount,
                    'items' => $return?->items,
                ],
                [
                    'return_id' => $returnId,
                    'status' => 'rejected',
                    'rejected_by' => auth()->id(),
                    'rejected_at' => now()->toDateTimeString(),
                    'rejection_reason' => $validated['rejection_reason'],
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'return_amount' => $return?->total_refund_amount,
                ]
            );

            return response()->json($result);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid parameters provided',
                'errors' => $e->errors(),
            ], 422);
        } catch (Exception $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Admin: Mark return as received
     * POST /api/admin/returns/{id}/received
     */

    // public function adminMarkReceived(Request $request, int $returnId): JsonResponse
    // {
    //     try {
    //         $request->validate([
    //             'admin_notes' => 'nullable|string|max:500',
    //         ]);

    //         // Refund amount & resolution are NOT handled here anymore.
    //         // This endpoint only confirms physical receipt of the returned item(s).
    //         // Admin will be prompted for "Resolution" (refund / replacement)
    //         // when they hit the "Complete" endpoint.

    //         $result = $this->returnService->markReturnReceived($returnId);

    //         return response()->json($result, 200);
    //     } catch (\Throwable $e) {
    //         Log::error('Admin mark return received failed', [
    //             'return_id' => $returnId,
    //             'error'     => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }
    public function adminMarkReceived(Request $request, int $returnId): JsonResponse
    {
        try {
            $request->validate([
                'admin_notes' => 'nullable|string|max:500',
            ]);

            $result = $this->returnService->markReturnReceived($returnId);

            $return = OrderReturn::with('order')->find($returnId);
            if ($return && $return->order) {
                $return->order->update([
                    'status'        => 'return_received',
                ]);
            }

            return response()->json($result, 200);
        } catch (\Throwable $e) {
            Log::error('Admin mark return received failed', [
                'return_id' => $returnId,
                'error'     => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Admin: Complete return
     * POST /api/admin/returns/{id}/complete
     */

    public function adminComplete(Request $request, int $returnId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'resolution'    => 'required|in:refund,replacement',
                'refund_amount' => 'nullable|numeric|min:0',
                'admin_notes'   => 'nullable|string|max:500',
            ]);

            $refundAmount = $request->filled('refund_amount')
                ? (float) $request->refund_amount
                : null;

            // Pre-validate refund amount ONLY when resolution = refund
            if ($validated['resolution'] === 'refund' && $refundAmount !== null) {
                $returnOrder = OrderReturn::with('order')->findOrFail($returnId);
                $order = $returnOrder->order;

                if ($order) {
                    $refundable = $this->returnService->getRefundableAmount($order);

                    if ($refundAmount > $refundable) {
                        return response()->json([
                            'success' => false,
                            'message' => "Refund amount ({$refundAmount}) cannot exceed the refundable amount ({$refundable}).",
                        ], 422);
                    }
                }
            }

            $result = $this->returnService->completeReturn(
                $returnId,
                $validated['resolution'],
                $refundAmount,
                $validated['admin_notes'] ?? null,
                auth()->id(),
            );

            $return = OrderReturn::with('order')->find($returnId);
            if ($return && $return->order) {
                if ($validated['resolution'] === 'refund') {
                    $return->order->update([
                        'status'        => 'refunded',
                        'return_status' => 'returned',
                    ]);
                } else {
                    // replacement
                    $return->order->update([
                        'status'        => 'replaced',
                        'return_status' => 'returned',
                    ]);
                }
            }

            return response()->json($result, 200);
        } catch (\Throwable $e) {
            Log::error('Admin complete return failed', [
                'return_id' => $returnId,
                'error'     => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    protected function sendReturnSms(?int $userId, string $message, array $context = []): void
    {
        if (!$userId) return;

        $phone = User::find($userId)?->phone;

        if (!$phone) return;

        try {
            app(\App\Services\TwilioSmsService::class)->send($phone, $message);
        } catch (\Throwable $e) {
            Log::error('Return SMS failed', array_merge($context, [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]));
        }
    }

    /**
     * Admin: Approve Cooling-Off Withdrawal
     * POST /api/admin/cooling-off/{returnId}/approve
     */
    // public function approveCoolingOff(Request $request, int $returnId): JsonResponse
    // {
    //     try {
    //         $validated = $request->validate([
    //             'admin_notes' => 'nullable|string|max:500',
    //         ]);

    //         $result = $this->returnService->approveCoolingOff(
    //             $returnId,
    //             auth()->id(),
    //             $validated['admin_notes'] ?? null
    //         );

    //         return response()->json($result);
    //     } catch (\Exception $e) {
    //         Log::error('Cooling-off approval failed', [
    //             'return_id' => $returnId,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }
    public function approveCoolingOff(Request $request, int $returnId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'admin_notes' => 'nullable|string|max:500',
            ]);

            // Get cooling-off request before approval for audit
            $return = OrderReturn::with('order')->where('type', 'cooling_off')->find($returnId);
            $oldStatus = $return?->status;
            $oldRefundStatus = $return?->refund_status;

            $result = $this->returnService->approveCoolingOff(
                $returnId,
                auth()->id(),
                $validated['admin_notes'] ?? null
            );

            // Log cooling-off approval
            $this->logAudit(
                'cooling_off_approve',
                'compliance',
                [
                    'cooling_off_id' => $returnId,
                    'status' => $oldStatus,
                    'refund_status' => $oldRefundStatus,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'user_id' => $return?->user_id,
                    'amount' => $return?->total_refund_amount,
                    'items' => $return?->items,
                    'window_days' => $return?->extra_data['buyback_window_days'] ?? null,
                    'days_since_purchase' => $return?->extra_data['days_since_purchase'] ?? null,
                ],
                [
                    'cooling_off_id' => $returnId,
                    'status' => 'approved',
                    'refund_status' => 'approved',
                    'approved_by' => auth()->id(),
                    'approved_at' => now()->toDateTimeString(),
                    'admin_notes' => $validated['admin_notes'] ?? null,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'approved_amount' => $return?->total_refund_amount,
                    'window_days' => $return?->extra_data['buyback_window_days'] ?? 30,
                ]
            );

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Cooling-off approval failed', [
                'return_id' => $returnId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    /**
     * Admin: Reject Cooling-Off Withdrawal
     * POST /api/admin/cooling-off/{returnId}/reject
     */
    // public function rejectCoolingOff(Request $request, int $returnId): JsonResponse
    // {
    //     try {
    //         $validated = $request->validate([
    //             'rejection_reason' => 'required|string|max:500',
    //         ]);

    //         $result = $this->returnService->rejectCoolingOff(
    //             $returnId,
    //             auth()->id(),
    //             $validated['rejection_reason']
    //         );

    //         return response()->json($result);
    //     } catch (\Exception $e) {
    //         Log::error('Cooling-off rejection failed', [
    //             'return_id' => $returnId,
    //             'error' => $e->getMessage(),
    //         ]);

    //         return response()->json([
    //             'success' => false,
    //             'message' => $e->getMessage(),
    //         ], 400);
    //     }
    // }

    public function rejectCoolingOff(Request $request, int $returnId): JsonResponse
    {
        try {
            $validated = $request->validate([
                'rejection_reason' => 'required|string|max:500',
            ]);

            // Get cooling-off request before rejection for audit
            $return = OrderReturn::with('order')->where('type', 'cooling_off')->find($returnId);
            $oldStatus = $return?->status;

            $result = $this->returnService->rejectCoolingOff(
                $returnId,
                auth()->id(),
                $validated['rejection_reason']
            );

            // Log cooling-off rejection
            $this->logAudit(
                'cooling_off_reject',
                'compliance',
                [
                    'cooling_off_id' => $returnId,
                    'status' => $oldStatus,
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'user_id' => $return?->user_id,
                    'amount' => $return?->total_refund_amount,
                    'items' => $return?->items,
                    'window_days' => $return?->extra_data['buyback_window_days'] ?? null,
                    'days_since_purchase' => $return?->extra_data['days_since_purchase'] ?? null,
                ],
                [
                    'cooling_off_id' => $returnId,
                    'status' => 'rejected',
                    'rejected_by' => auth()->id(),
                    'rejected_at' => now()->toDateTimeString(),
                    'rejection_reason' => $validated['rejection_reason'],
                    'order_id' => $return?->order_id,
                    'order_reference' => $return?->order?->order_reference,
                    'return_amount' => 0,
                    'window_expired' => true,
                ]
            );

            return response()->json($result);
        } catch (\Exception $e) {
            Log::error('Cooling-off rejection failed', [
                'return_id' => $returnId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}
