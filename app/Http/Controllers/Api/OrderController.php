<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Customer; // To fetch customer details if needed
use App\Models\Product;  // To fetch product details if needed
use App\Models\Icitem;
use App\Services\OrderItemQuantityNotes;
use App\Services\StockService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;

class OrderController extends Controller
{
    /**
     * Display a listing of the orders.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        $user = auth()->user();

        // Retrieve all filter parameters from the request
        $agentNo = $request->input('agent_no'); // agent_no filter for assigned customers
        $customerId = $request->input('customer_id');
        $customerCode = $request->input('customer_code');
        $customerName = $request->input('customer_name');
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $orderType = $request->input('order_type');
        $paginate = $request->input('paginate');

        if($paginate === null){
            $paginate = true;
        }
        if($paginate == 'false') $paginate = false;
        if($paginate == 'true') $paginate = true;

        // Start building the query
        $orders = Order::with('items.item', 'customer');

        // Filter by user's assigned customers (unless KBS user or admin role)
        if ($user && !hasFullAccess()) {
            $orders->whereHas('customer', function ($query) use ($user) {
                $query->whereIn('agent_no', [$user->name]);
            });
        }
        if($agentNo){
            $orders->where('orders.agent_no', 'like', $agentNo);
        }

        // --- Apply filters conditionally ---

        // Filter by customer name (search in both name and company_name)
        if ($customerName) {
            $orders->whereHas('customer', function ($query) use ($customerName) {
                $query->where(function ($q) use ($customerName) {
                    $q->where('name', 'like', "%{$customerName}%")
                      ->orWhere('company_name', 'like', "%{$customerName}%");
                });
            });

        }

        if($customerCode){
            $orders->where('customer_code', 'like', "{$customerCode}");
        }

        if($customerId){
            $orders->where('customer_id', 'like', "{$customerId}");
        }

        // Filter by date range
        if ($startDate) {
            // Assuming your order_date is a DateTime column
            $orders->whereDate('order_date', '>=', $startDate);
        }

        if ($endDate) {
            $orders->whereDate('order_date', '<=', $endDate);
        }

        // Filter by order type
        // If called from /api/invoices route, default to 'INV' type
        if (request()->is('api/invoices*')) {
            $orderType = $orderType ?? 'INV';
        }

        if ($orderType) {
            // The Flutter app sends a comma-separated string, so we need to split it
            $types = explode(',', $orderType);

            // Filter by order types (INV, CN, SO, etc.)
            // Note: 'TR' type is deprecated - use 'CN' (Credit Note) instead
            // Remove 'TR' if present and map to 'CN'
            $types = array_map(function($type) {
                return $type === 'TR' ? 'CN' : $type;
            }, $types);
            $types = array_unique($types);

            $orders->whereIn('type', $types);
        }

        // Order the results
        $orders->orderByRaw('DATE_FORMAT(order_date, "%Y-%m-%d") DESC');
        $orders->orderBy('id', 'desc');

        // Paginate the results
        if($paginate){
            $orders = $orders->paginate($request->input('per_page', 15));
            $ordersCollection = $orders->getCollection();
        }else{
            $orders = $orders->get();
            $ordersCollection = $orders;
        }

        // Calculate adjusted net amount for INV orders (deduct linked CN totals)
        foreach ($ordersCollection as $order) {
            if ($order->type === 'INV') {
                // Get linked CN orders for this invoice
                /* $linkedCNs = Order::where('credit_invoice_no', $order->reference_no)
                    ->where('type', 'CN')
                    ->with('items')
                    ->get();

                // Calculate total from linked CN orders
                $cnTotal = 0.0;
                foreach ($linkedCNs as $cnOrder) {
                    foreach ($cnOrder->items as $item) {
                        $cnTotal += ($item->quantity * $item->unit_price);
                    }
                }

                // Calculate adjusted net amount (original net_amount - CN total)
                $adjustedNetAmount = ($order->net_amount ?? 0.0) - $cnTotal; */

                $adjustedNetAmount = 0.0;
                foreach ($order->items as $item) {
                    // Use is_free_good (snake_case) — the correct Eloquent model property
                    if (!$item->is_free_good) {
                        $adjustedNetAmount += ($item->amount ?? 0.0);
                    }
                }

                // Add adjusted_net_amount to the order data
                $order->setAttribute('adjusted_net_amount', $adjustedNetAmount);
            } else {
                // For non-INV orders, adjusted_net_amount is the same as net_amount
                $order->setAttribute('adjusted_net_amount', $order->net_amount ?? 0.0);
            }
            $order->setAttribute('with_credit_note', $order->with_credit_note);
            $order->setAttribute('with_receipt', $order->with_receipt);
        }

        return makeResponse(200, 'Orders retrieved successfully.', $orders);
    }

    /**
     * Store a newly created order in storage.
     *
     * @bodyParam customer_id string required The ID of the customer. Example: "1"
     * @bodyParam customer_name string required The name of the customer. Example: "AHS3185 S02 KANESAN"
     * @bodyParam remarks string nullable Any remarks for the order.
     * @bodyParam items array required An array of order items.
     * @bodyParam items.*.product_id string required The ID of the product. Example: "p1" (or integer ID from your products table)
     * @bodyParam items.*.quantity float required The quantity of the product. Example: 2
     * @bodyParam items.*.unit_price float required The unit price of the product. Example: 10.00
     * @bodyParam items.*.discount float nullable The discount for this item. Example: 1.00
     * @bodyParam items.*.is_free_good boolean nullable Is this a free good? Example: false
     * @bodyParam items.*.is_trade_return boolean nullable Is this a trade return? Example: false
     * @bodyParam items.*.trade_return_is_good boolean nullable If trade return, is it good condition? Example: true
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function store(Request $request)
    {
        return $this->saveOrder($request);
    }

    public function update(Request $request, $id)
    {
        return $this->saveOrder($request, $id);
    }


    public function saveOrder(Request $request, $id = null)
    {
        $validator = Validator::make($request->all(), [
            // 'type' => 'required',
            'customer_id' => 'required|exists:customers,id',
            'remarks' => 'nullable|string',
            // 'items' => 'required|array|min:1',
            // 'items.*.product_id' => 'required|exists:product,id',
            // 'items.*.quantity' => 'required|numeric|min:0',
            // 'items.*.unit_price' => 'required|numeric|min:0',
            // 'items.*.discount' => 'nullable|numeric|min:0',
            // 'items.*.is_free_good' => 'sometimes|boolean',
            // 'items.*.is_trade_return' => 'sometimes|boolean',
            // 'items.*.trade_return_is_good' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }

        DB::beginTransaction();
        try {
            $orderData = $request->only([
                'branch_id',
                'customer_id',
                'remarks',
                'tax1_percentage',
                'discount'
            ]);

            // Only set order_date when creating new orders, not when updating
            // Preserve original order_date when updating
            if (!$id) {
                $orderData['order_date'] = now();
            }
            $orderData['branch_id'] = $orderData['branch_id'] ?? 0;
            // If called from /api/invoices route, default to 'INV', otherwise use request or default to INV
            if (request()->is('api/invoices*')) {
                $orderData['type'] = $request->input('type', 'INV');
            } else {
                $orderData['type'] = $request->input('type', 'INV');
            }

            $customer = Customer::find($orderData['customer_id']);
            if (!$customer) {
                DB::rollBack();
                return makeResponse(404, 'Customer not found with ID: ' . $orderData['customer_id']);
            }

            $orderData['customer_code'] = $customer->customer_code;
            // Use company_name if available, otherwise use name field
            $orderData['customer_name'] = $customer->company_name ?? $customer->name ?? 'N/A';

            // Handle agent_no: KBS users can set/update it, others default to their name
            $user = auth()->user();
            if ($user) {
                $isKBS = ($user->username === 'KBS' || $user->email === 'KBS@kanesan.my');

                if ($isKBS && $request->has('agent_no') && $request->input('agent_no') !== null) {
                    // KBS user: use agent_no from request if provided (can be empty string to clear)
                    $orderData['agent_no'] = $request->input('agent_no');
                } elseif (!$isKBS) {
                    // Non-KBS: always default to user's name
                    $orderData['agent_no'] = $user->name ?? $user->username ?? null;
                } elseif ($isKBS && !$id) {
                    // KBS in create mode without agent_no: default to user's name
                    $orderData['agent_no'] = $user->name ?? $user->username ?? null;
                }
                // For KBS in update mode without agent_no: don't set it, keep existing value
            }

            $orderData['status'] = 'pending';

            // Initialize stock service
            $stockService = new StockService();

            if ($id) {
                // ✅ Update mode - reverse existing stock movements first
                $order = Order::with('items.item')->findOrFail($id);

                // Reverse existing stock movements before updating
                $stockService->reverseOrderMovements($order);

                // Delete old items
                $order->items()->delete();

                $order->fill($orderData)->save();
            } else {
                // ✅ Create mode
                $order = Order::create($orderData);
                $order->reference_no = $order->getReferenceNo();
                $order->save();
            }

            // Get agent_no for stock validation
            $agentNo = $order->agent_no;
            if (!$agentNo) {
                DB::rollBack();
                return makeResponse(422, 'Agent number is required for stock management.', null);
            }

            // ==============================================================================
            // DEPRECATED: Items processing is now handled via createInvoiceWithItems endpoint
            // The following code is commented out to prevent confusion, as the Product model
            // no longer maps to an existing 'products' table, and the mobile app no longer
            // sends items through this endpoint.
            // ==============================================================================
            /*
            $items = $request->input('items') ?? [];

            // Separate regular items from trade return items
            $regularItems = [];
            $tradeReturnItems = [];

            foreach ($items as $itemData) {
                if ($itemData['is_trade_return'] ?? false) {
                    $tradeReturnItems[] = $itemData;
                } else {
                    $regularItems[] = $itemData;
                }
            }

            // Helper function to get product by product_no or ITEMNO from Icitem
            $getProduct = function($itemData) {
                $pNo = $itemData['product_no'] ?? $itemData['product_id'] ?? null;
                if ($pNo) {
                    $item = \App\Models\Icitem::find($pNo);
                    if (!$item) {
                        $item = \App\Models\Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$pNo])->first();
                    }
                    if ($item) {
                        return (object) [
                            'id'           => null,
                            'product_no'   => $item->ITEMNO,
                            'product_name' => $item->NAME ?? $item->ITEMNO,
                            'price'        => (float) ($item->PRICE ?? 0),
                            'unit'         => $item->UNIT,
                        ];
                    }
                }
                return null;
            };

            // Prepare items for stock validation (for INV orders - regular items only)
            if ($orderData['type'] === 'INV' && !empty($regularItems)) {
                $itemsForValidation = [];
                foreach ($regularItems as $itemData) {
                    $product = $getProduct($itemData);
                    if (!$product) {
                        continue;
                    }
                    $itemsForValidation[] = [
                        'product_no' => $product->product_no,
                        'quantity' => $itemData['quantity'] ?? 0,
                        'is_trade_return' => false,
                    ];
                }

                // Validate stock availability for INV orders
                if (!empty($itemsForValidation)) {
                    $stockValidation = $stockService->validateOrderStock($agentNo, $itemsForValidation);
                    if (!$stockValidation['valid']) {
                        DB::rollBack();
                        return makeResponse(422, 'Stock validation failed.', ['errors' => $stockValidation['errors']]);
                    }
                }
            }

            // Create INV order with regular items only (even if no regular items, create empty INV for CN to link to)
            $invOrder = $order;
            $invReferenceNo = $order->reference_no;
            $invItemCount = 1;

            // Add regular items to INV order
            foreach ($regularItems as $itemData) {
                $product = $getProduct($itemData);
                if (!$product) {
                    DB::rollBack();
                    $productId = $itemData['product_id'] ?? $itemData['product_no'] ?? 'unknown';
                    return makeResponse(400, 'Invalid product ID or product_no: ' . $productId);
                }

                $unitPrice = $itemData['unit_price'] ?? $product->price;
                $quantity = $itemData['quantity'];
                $discount = $itemData['discount'] ?? 0;
                $unique_key = "$invReferenceNo|$invItemCount";

                $icitemObj = \App\Models\Icitem::find($product->product_no);
                if (!$icitemObj) {
                    $icitemObj = \App\Models\Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$product->product_no])->first();
                }

                $orderItem = $invOrder->items()->create([
                    'unique_key' => $unique_key,
                    'reference_no' => $invReferenceNo,
                    'order_id' => $invOrder->id,
                    'item_count' => $invItemCount,
                    'product_id' => $product->id,
                    'product_no' => $product->product_no,
                    'product_name' => $product->product_name,
                    'description' => $product->product_name,
                    'sku_code' => $product->sku_code,
                    'unit' => $icitemObj ? $icitemObj->UNIT : null,
                    'quantity' => $quantity,
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'is_free_good' => $itemData['is_free_good'] ?? false,
                    'is_trade_return' => false, // Regular items are not trade returns
                    'trade_return_is_good' => true,
                    'item_group' => $itemData['item_group'] ?? null,
                ]);
                $orderItem->calculate();
                $orderItem->save();
                $invItemCount++;
            }

            $invOrder->calculate();
            $invOrder->save();

            // Reload INV order with items for stock movement recording
            $invOrder->load('items');

            // Record stock movements for the INV order
            $stockService->recordOrderMovements($invOrder);

            // Create CN order for trade return items if any exist
            $cnOrder = null;
            if (!empty($tradeReturnItems)) {
                // Create CN order
                $cnOrderData = $orderData;
                $cnOrderData['type'] = 'CN';
                $cnOrderData['credit_invoice_no'] = $invOrder->reference_no; // Link to INV order

                $cnOrder = Order::create($cnOrderData);
                $cnOrder->reference_no = $cnOrder->getReferenceNo();
                $cnOrder->save();

                // Add trade return items to CN order
                $cnReferenceNo = $cnOrder->reference_no;
                $cnItemCount = 1;

                foreach ($tradeReturnItems as $itemData) {
                    $product = $getProduct($itemData);
                    if (!$product) {
                        DB::rollBack();
                        $productId = $itemData['product_id'] ?? $itemData['product_no'] ?? 'unknown';
                        return makeResponse(400, 'Invalid product ID or product_no: ' . $productId);
                    }

                    $unitPrice = $itemData['unit_price'] ?? $product->price;
                    $quantity = $itemData['quantity'];
                    $discount = $itemData['discount'] ?? 0;
                    $unique_key = "$cnReferenceNo|$cnItemCount";

                    $icitemObj = \App\Models\Icitem::find($product->product_no);
                    if (!$icitemObj) {
                        $icitemObj = \App\Models\Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$product->product_no])->first();
                    }

                    $orderItem = $cnOrder->items()->create([
                        'unique_key' => $unique_key,
                        'reference_no' => $cnReferenceNo,
                        'order_id' => $cnOrder->id,
                        'item_count' => $cnItemCount,
                        'product_id' => $product->id,
                        'product_no' => $product->product_no,
                        'product_name' => $product->product_name,
                        'description' => $product->product_name,
                        'sku_code' => $product->sku_code,
                        'unit' => $icitemObj ? $icitemObj->UNIT : null,
                        'quantity' => $quantity,
                        'unit_price' => $unitPrice,
                        'discount' => $discount,
                        'is_free_good' => $itemData['is_free_good'] ?? false,
                        'is_trade_return' => false, // CN items are not marked as trade return anymore
                        'trade_return_is_good' => $itemData['trade_return_is_good'] ?? true,
                        'item_group' => $itemData['item_group'] ?? null,
                    ]);
                    $orderItem->calculate();
                    $orderItem->save();
                    $cnItemCount++;
                }

                $cnOrder->calculate();
                $cnOrder->save();

                // Reload CN order with items for stock movement recording
                $cnOrder->load('items');

                // Record stock movements for the CN order
                $stockService->recordOrderMovements($cnOrder);
            }
            */


            DB::commit();

            // Return INV order with items, and include CN order if created
            $invOrder->load('items.item', 'customer');

            // Prepare response data - return INV order as main data
            // Frontend can fetch CN order separately using credit_invoice_no if needed
            // For now, just return the INV order (CN order is already created and linked)
            $responseData = $invOrder;

            return makeResponse($id ? 200 : 201, $id ? 'Order updated successfully.' : 'Order created successfully.', $responseData);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Order save failed: ' . $e->getMessage());
            return makeResponse(500, 'Failed to save order.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Create invoice (INV order) with items in a single transaction.
     * This is a new endpoint that creates the invoice and all items at once,
     * optimized for the order form page.
     *
     * @bodyParam branch_id integer required The branch ID. Example: 1
     * @bodyParam customer_id integer required The customer ID. Example: 1
     * @bodyParam remarks string nullable Any remarks for the order.
     * @bodyParam discount float nullable Order-level discount. Example: 10.00
     * @bodyParam tax1_percentage float nullable Tax percentage. Example: 6.00
     * @bodyParam agent_no string nullable Agent number (KBS users can set, others default to username).
     * @bodyParam order_date string nullable Order date (YYYY-MM-DD HH:MM:SS). Defaults to now.
     * @bodyParam items array required Array of invoice items.
     * @bodyParam items.*.product_no string required The product number. Example: "AK1K"
     * @bodyParam items.*.quantity float required The quantity. Example: 2
     * @bodyParam items.*.unit_price float required The unit price. Example: 10.00
     * @bodyParam items.*.discount float nullable Item-level discount. Example: 1.00
     * @bodyParam items.*.is_free_good boolean nullable Is this a free good? Example: false
     * @bodyParam items.*.item_group string nullable Item group.
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function createInvoiceWithItems(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_id' => 'required|exists:customers,id',
            'items' => 'required|array|min:1',
            'items.*.product_no' => 'required|string',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'items.*.unit_price' => 'required|numeric|min:0',
            'items.*.discount' => 'nullable|numeric|min:0',
            'items.*.is_free_good' => 'nullable|boolean',
            'items.*.item_group' => 'nullable|string',
            ...OrderItemQuantityNotes::rules('items.*.quantity_notes'),
        ]);

        if ($validator->fails()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }

        $items = $request->input('items');
        foreach ($items as $index => $item) {
            $notes = $item['quantity_notes'] ?? [];
            OrderItemQuantityNotes::validateItem($validator, "items.$index.quantity_notes", $notes, (float) $item['quantity']);
        }
        if ($validator->errors()->isNotEmpty()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }
        if (array_filter(array_column($items, 'quantity_notes')) && !$request->user()?->hasRole('admin')) {
            return makeResponse(403, 'Only administrators can add item quantity notes.');
        }

        DB::beginTransaction();
        try {
            $orderData = $request->only([
                'branch_id',
                'customer_id',
                'remarks',
                'tax1_percentage',
                'discount'
            ]);

            $orderData['order_date'] = $request->input('order_date') ?: now();
            $orderData['branch_id'] = $orderData['branch_id'] ?? 0;
            $orderData['type'] = 'INV'; // Always INV for invoices

            $customer = Customer::find($orderData['customer_id']);
            if (!$customer) {
                DB::rollBack();
                return makeResponse(404, 'Customer not found with ID: ' . $orderData['customer_id']);
            }

            $orderData['customer_code'] = $customer->customer_code;
            $orderData['customer_name'] = $customer->company_name ?? $customer->name ?? 'N/A';

            // Handle agent_no: KBS users can set/update it, others default to their name
            $user = auth()->user();
            if ($user) {
                $isKBS = ($user->username === 'KBS' || $user->email === 'KBS@kanesan.my');

                if ($isKBS && $request->has('agent_no') && $request->input('agent_no') !== null) {
                    $orderData['agent_no'] = $request->input('agent_no');
                } else {
                    // Non-KBS or KBS without agent_no: default to user's name
                    $orderData['agent_no'] = $user->name ?? $user->username ?? null;
                }
            }

            $orderData['status'] = 'pending';

            // Create the invoice order
            $order = Order::create($orderData);
            $order->reference_no = $order->getReferenceNo();
            $order->save();

            // Get agent_no for stock validation
            $agentNo = $order->agent_no;
            if (!$agentNo) {
                DB::rollBack();
                return makeResponse(422, 'Agent number is required for stock management.', null);
            }

            // Initialize stock service
            $stockService = new StockService();

            // Helper function to get product by product_no from icitem table (following existing pattern)
            $getIcitem = function($itemData) {
                $productNo = $itemData['product_no'] ?? null;
                if (!$productNo) {
                    return null;
                }
                // Try exact match first using ITEMNO (primary key)
                $icitem = Icitem::find($productNo);
                // If not found, try case-insensitive match
                if (!$icitem) {
                    $icitem = Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$productNo])->first();
                }
                return $icitem;
            };

            // Separate regular items from trade return items (following store method pattern)
            $regularItems = [];
            $tradeReturnItems = [];

            foreach ($items as $itemData) {
                if ($itemData['is_trade_return'] ?? false) {
                    $tradeReturnItems[] = $itemData;
                } else {
                    $regularItems[] = $itemData;
                }
            }

            // Validate stock availability (only for regular items in INV orders)
            if (!empty($regularItems)) {
                $itemsForValidation = [];
                foreach ($regularItems as $itemData) {
                    $icitem = $getIcitem($itemData);
                    if (!$icitem) {
                        continue;
                    }
                    $itemsForValidation[] = [
                        'product_no' => $icitem->ITEMNO,
                        'quantity' => $itemData['quantity'] ?? 0,
                        'is_trade_return' => false,
                    ];
                }

                if (!empty($itemsForValidation)) {
                    $stockValidation = $stockService->validateOrderStock($agentNo, $itemsForValidation);
                    if (!$stockValidation['valid']) {
                        DB::rollBack();
                        return makeResponse(422, 'Stock validation failed.', ['errors' => $stockValidation['errors']]);
                    }
                }
            }

            // Add regular items to INV order (trade returns go to CN order)
            $referenceNo = $order->reference_no;
            $itemCount = 1;

            foreach ($regularItems as $itemData) {
                $icitem = $getIcitem($itemData);
                if (!$icitem) {
                    DB::rollBack();
                    $productNo = $itemData['product_no'] ?? 'unknown';
                    return makeResponse(400, 'Invalid product_no: ' . $productNo);
                }

                $isFreeGood = $itemData['is_free_good'] ?? false;
                // If it's a free good, use the product's price and ignore user input
                $unitPrice = $isFreeGood ? ($icitem->PRICE ?? 0) : ($itemData['unit_price'] ?? $icitem->PRICE ?? 0);
                $quantity = $itemData['quantity'];
                $discount = $itemData['discount'] ?? 0;
                $unique_key = "$referenceNo|$itemCount";

                $orderItem = $order->items()->create([
                    'unique_key' => $unique_key,
                    'reference_no' => $referenceNo,
                    'order_id' => $order->id,
                    'item_count' => $itemCount,
                    'product_no' => $icitem->ITEMNO,
                    'product_name' => $icitem->DESP ?? 'Unknown Product',
                    'description' => $icitem->DESP ?? 'Unknown Product',
                    'sku_code' => $icitem->ITEMNO, // Use ITEMNO as SKU
                    'unit' => $icitem->UNIT ?? null,
                    'quantity' => $quantity,
                    'quantity_notes' => OrderItemQuantityNotes::normalize($itemData['quantity_notes'] ?? []),
                    'unit_price' => $unitPrice,
                    'discount' => $discount,
                    'is_free_good' => $isFreeGood,
                    'is_trade_return' => false, // Regular items are not trade returns
                    'trade_return_is_good' => true,
                    'item_group' => $itemData['item_group'] ?? null,
                ]);
                $orderItem->calculate();
                $orderItem->save();
                $itemCount++;
            }

            // Calculate INV order totals
            $order->calculate();
            $order->save();

            // Reload order with items for stock movement recording
            $order->load('items');

            // Record stock movements for the INV order
            $stockService->recordOrderMovements($order);

            // Create CN order for trade return items if any exist
            $cnOrder = null;
            if (!empty($tradeReturnItems)) {
                // Create CN order
                $cnOrderData = $orderData;
                $cnOrderData['type'] = 'CN';
                $cnOrderData['credit_invoice_no'] = $order->reference_no; // Link to INV order

                $cnOrder = Order::create($cnOrderData);
                $cnOrder->reference_no = $cnOrder->getReferenceNo();
                $cnOrder->save();

                // Add trade return items to CN order
                $cnReferenceNo = $cnOrder->reference_no;
                $cnItemCount = 1;

                foreach ($tradeReturnItems as $itemData) {
                    $icitem = $getIcitem($itemData);
                    if (!$icitem) {
                        DB::rollBack();
                        $productNo = $itemData['product_no'] ?? 'unknown';
                        return makeResponse(400, 'Invalid product_no: ' . $productNo);
                    }

                    $isFreeGood = $itemData['is_free_good'] ?? false;
                    // If it's a free good, use the product's price and ignore user input
                    $unitPrice = $isFreeGood ? ($icitem->PRICE ?? 0) : ($itemData['unit_price'] ?? $icitem->PRICE ?? 0);
                    $quantity = $itemData['quantity'];
                    $discount = $itemData['discount'] ?? 0;
                    $unique_key = "$cnReferenceNo|$cnItemCount";

                    $orderItem = $cnOrder->items()->create([
                        'unique_key' => $unique_key,
                        'reference_no' => $cnReferenceNo,
                        'order_id' => $cnOrder->id,
                        'item_count' => $cnItemCount,
                        'product_no' => $icitem->ITEMNO,
                        'product_name' => $icitem->DESP ?? 'Unknown Product',
                        'description' => $icitem->DESP ?? 'Unknown Product',
                        'sku_code' => $icitem->ITEMNO, // Use ITEMNO as SKU
                        'unit' => $icitem->UNIT ?? null,
                        'quantity' => $quantity,
                        'quantity_notes' => OrderItemQuantityNotes::normalize($itemData['quantity_notes'] ?? []),
                        'unit_price' => $unitPrice,
                        'discount' => $discount,
                        'is_free_good' => $isFreeGood,
                        'is_trade_return' => false, // CN items are not marked as trade return anymore
                        'trade_return_is_good' => $itemData['trade_return_is_good'] ?? true,
                        'item_group' => $itemData['item_group'] ?? null,
                    ]);
                    $orderItem->calculate();
                    $orderItem->save();
                    $cnItemCount++;
                }

                $cnOrder->calculate();
                $cnOrder->save();

                // Reload CN order with items for stock movement recording
                $cnOrder->load('items');

                // Record stock movements for the CN order
                $stockService->recordOrderMovements($cnOrder);
            }

            DB::commit();

            // Return order with items and customer (following saveOrder pattern)
            $order->load('items.item', 'customer');

            // NO NEED THIS
            // If only trade returns exist (INV has 0 items but CN was created), return CN order instead
            // if (empty($regularItems) && !empty($tradeReturnItems) && $cnOrder) {
            //     $cnOrder->load('items.item', 'customer');
            //     return makeResponse(201, 'Credit note created successfully with items.', $cnOrder);
            // }

            // Return INV order (frontend will call _fetchOrder() to get linked_credit_notes)
            return makeResponse(201, 'Invoice created successfully with items.', $order);
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Invoice creation with items failed: ' . $e->getMessage());
            return makeResponse(500, 'Failed to create invoice.', ['error' => $e->getMessage()]);
        }
    }


    /**
     * Display the specified order.
     *
     * @param  \App\Models\Order  $order
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        $user = auth()->user();

        // Try to find by reference_no first (for invoice lookups), then by ID
        $order = Order::where('reference_no', $id)
            ->orWhere('id', $id)
            ->first();

        if (!$order) {
            return makeResponse(404, 'Order/Invoice not found.', null);
        }

        // Check if user has access to this order's customer
        if (!$this->userHasAccessToCustomer($user, $order->customer)) {
            return makeResponse(403, 'Access denied. You do not have permission to view this order.', null);
        }

        // Load items and customer (removed 'items.order' — handled below to avoid N+1)
        $order->load('items.item', 'customer');

        $linkedCreditNotes = [];
        if ($order->type === 'INV') {
            Log::info("Fetching linked credit notes (CN & CN2) for invoice: {$order->reference_no}");
            $linkedCNOrders = Order::where('credit_invoice_no', $order->reference_no)
                ->whereIn('type', ['CN', 'CN2'])
                ->with('items.item', 'customer')
                ->get();

            // Pre-compute linked_credit_note_count, credited_quantity, credited_amount per product_no
            if ($linkedCNOrders->isNotEmpty()) {
                $cnReferenceNos = $linkedCNOrders->pluck('reference_no');
                $cnItemAgg = OrderItem::whereIn('reference_no', $cnReferenceNos)
                    ->selectRaw('product_no, COUNT(*) as cnt, SUM(quantity) as credited_qty, SUM(amount) as credited_amt')
                    ->groupBy('product_no')
                    ->get()
                    ->keyBy('product_no');
            } else {
                $cnItemAgg = collect();
            }

            // Set pre-computed values on each INV item (bypasses the accessor)
            foreach ($order->items as $item) {
                $agg = $cnItemAgg->get($item->product_no);
                $cnt = (int) ($agg ? $agg->cnt : 0);
                $creditedQty = (float) ($agg ? $agg->credited_qty : 0);
                $creditedAmt = (float) ($agg ? $agg->credited_amt : 0);

                $origQty = (float) ($item->quantity ?? 0);
                $origAmt = (float) ($item->amount ?? ($origQty * ($item->unit_price ?? 0)));

                $remainingQty = max(0, $origQty - $creditedQty);
                $remainingAmt = max(0, $origAmt - $creditedAmt);

                $item->setAttribute('linked_credit_note_count', $cnt);
                $item->setAttribute('credited_quantity', $creditedQty);
                $item->setAttribute('credited_amount', $creditedAmt);
                $item->setAttribute('remaining_quantity', $remainingQty);
                $item->setAttribute('remaining_amount', $remainingAmt);
            }

            // Pre-set count=0 and default remaining attributes on CN/CN2 items
            foreach ($linkedCNOrders as $cnOrder) {
                foreach ($cnOrder->items as $item) {
                    $item->setAttribute('linked_credit_note_count', 0);
                    $item->setAttribute('credited_quantity', 0.0);
                    $item->setAttribute('credited_amount', 0.0);
                    $item->setAttribute('remaining_quantity', (float) ($item->quantity ?? 0));
                    $item->setAttribute('remaining_amount', (float) ($item->amount ?? 0));
                }
            }

            $linkedCreditNotes = $linkedCNOrders->toArray();
        } else {
            // Non-INV orders: set default remaining attributes
            foreach ($order->items as $item) {
                $origQty = (float) ($item->quantity ?? 0);
                $origAmt = (float) ($item->amount ?? ($origQty * ($item->unit_price ?? 0)));

                $item->setAttribute('linked_credit_note_count', 0);
                $item->setAttribute('credited_quantity', 0.0);
                $item->setAttribute('credited_amount', 0.0);
                $item->setAttribute('remaining_quantity', $origQty);
                $item->setAttribute('remaining_amount', $origAmt);
            }
        }

        $responseData = $order->toArray();
        if (!empty($linkedCreditNotes)) {
            $responseData['linked_credit_notes'] = $linkedCreditNotes;
        }

        return makeResponse(200, 'Order retrieved successfully.', $responseData);
    }


    public function deleteOrder($id)
    {
        $user = auth()->user();

        try {
            DB::beginTransaction();

            $order = Order::with('items.item', 'customer')->findOrFail($id);

            // Check if user has access to this order's customer
            if (!$this->userHasAccessToCustomer($user, $order->customer)) {
                return makeResponse(403, 'Access denied. You do not have permission to delete this order.', null);
            }

            // Reverse stock movements before deleting
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            // Delete all items
            $order->items()->delete();

            // Delete the order itself
            $order->delete();

            DB::commit();
            return makeResponse(200, 'Order deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to delete order: ' . $e->getMessage());
            return makeResponse(500, 'Failed to delete order.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Check if user has access to a specific customer
     *
     * @param  \App\Models\User|null  $user
     * @param  \App\Models\Customer  $customer
     * @return bool
     */
    private function userHasAccessToCustomer($user, Customer $customer)
    {
        // KBS user or admin role has full access to all customers
        if ($user && hasFullAccess()) {
            return true;
        }

        // Check if user is assigned to this customer
        if ($user && $user->customers()->where('customers.id', $customer->id)->exists()) {
            return true;
        }

        return false;
    }

    /**
     * Get outstanding invoices (orders with type='INV') for a specific customer with calculated balances.
     *
     * This endpoint returns unpaid or partially paid invoices with:
     * - Outstanding balance (net_amount - total_payments)
     * - Total payments made from receipt_order table
     * - Simple, flat structure for easy frontend consumption
     *
     * Query parameters:
     * - customer_code: Customer code (required)
     * - include_paid: Set to 'true' to include fully paid invoices (default: false)
     *
     * @param  \Illuminate\Http\Request  $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOutstandingInvoices(Request $request)
    {
        $user = auth()->user();
        $customerCode = $request->query('customer_code');
        $includePaid = $request->query('include_paid', 'false') === 'true';

        if (!$customerCode) {
            return makeResponse(400, 'customer_code parameter is required', null);
        }

        \Log::info("Fetching invoices for customer: {$customerCode}, include_paid: " . ($includePaid ? 'yes' : 'no'));

        // Find customer
        $customer = Customer::where('customer_code', $customerCode)->first();

        if (!$customer) {
            \Log::warning("Customer not found: {$customerCode}");
            return makeResponse(404, 'Customer not found', null);
        }

        \Log::info("Customer found: {$customer->name} (ID: {$customer->id})");

        // Check if user has access to this customer (unless KBS user or admin role)
        if ($user && !hasFullAccess()) {
            $hasAccess = $user->customers()->where('customers.id', $customer->id)->exists();
            if (!$hasAccess) {
                \Log::warning("User {$user->id} denied access to customer {$customerCode}");
                return makeResponse(403, 'Access denied to this customer', null);
            }
        }

        // Build query to get invoices (orders with type='INV') with payment calculations
        // Using receipt_orders table with order_refno field
        $query = Order::select([
                'orders.*',
                // Calculate total payments made for this invoice from receipt_orders table
                DB::raw('COALESCE((
                    SELECT SUM(receipt_orders.amount_applied)
                    FROM receipt_orders
                    INNER JOIN receipts ON receipt_orders.receipt_id = receipts.id
                    WHERE receipt_orders.order_refno COLLATE utf8mb4_unicode_ci = orders.reference_no COLLATE utf8mb4_unicode_ci
                    AND receipts.deleted_at IS NULL
                ), 0) as total_payments')
            ])
            ->where('orders.customer_code', $customerCode)
            ->where('orders.type', 'INV');

        // Only filter out fully paid invoices if include_paid is false
        if (!$includePaid) {
            // Outstanding definition: total_payments < net_amount
            // Show invoices where total payments < net_amount (allowing 0.01 tolerance for floating point)
            $query->whereRaw('COALESCE((
                SELECT SUM(receipt_orders.amount_applied)
                FROM receipt_orders
                INNER JOIN receipts ON receipt_orders.receipt_id = receipts.id
                WHERE receipt_orders.order_refno COLLATE utf8mb4_unicode_ci = orders.reference_no COLLATE utf8mb4_unicode_ci
                AND receipts.deleted_at IS NULL
            ), 0) < (COALESCE(orders.net_amount, orders.grand_amount, 0) - 0.01)');
        }

        $invoices = $query->with(['customer'])
            ->orderBy('order_date', 'desc')
            ->get();

        \Log::info("Found {$invoices->count()} invoices for customer {$customerCode}");

        // Calculate outstanding balance for each invoice and format response
        $formattedInvoices = $invoices->map(function ($invoice) {
            $totalPayments = (float) ($invoice->total_payments ?? 0);

            // Get invoice amounts
            $netAmount = (float) ($invoice->net_amount ?? 0);
            $grandAmount = (float) ($invoice->grand_amount ?? 0);
            $grossAmount = (float) ($invoice->gross_amount ?? 0);
            $tax1 = (float) ($invoice->tax1 ?? 0);

            // Deduct linked credit notes (CN orders) from invoice amounts
            $linkedCNs = Order::where('credit_invoice_no', $invoice->reference_no)
                ->where('type', 'CN')
                ->get();

            $cnTotal = 0.0;
            foreach ($linkedCNs as $cnOrder) {
                $cnTotal += (float) ($cnOrder->net_amount ?? 0);
            }

            // Adjust amounts by deducting linked CN totals
            $adjustedNetAmount = max(0, $netAmount - $cnTotal);
            $adjustedGrandAmount = max(0, $grandAmount - $cnTotal);
            $adjustedGrossAmount = max(0, $grossAmount - $cnTotal);

            // Outstanding balance = adjusted invoice amount - payments made
            $outstandingBalance = max(0, $adjustedNetAmount - $totalPayments);

            return [
                'id' => $invoice->id,
                'reference_no' => $invoice->reference_no,
                'type' => $invoice->type,
                'customer_id' => $invoice->customer_id,
                'customer_name' => $invoice->customer_name ?? 'N/A',
                'customer_code' => $invoice->customer_code,
                'order_date' => $invoice->order_date ? $invoice->order_date->toDateString() : null,
                'net_amount' => $adjustedNetAmount, // Adjusted amount (deducted linked CN totals)
                'grand_amount' => $adjustedGrandAmount, // Adjusted amount (deducted linked CN totals)
                'gross_amount' => $adjustedGrossAmount, // Adjusted amount (deducted linked CN totals)
                'tax1' => $tax1,
                'remarks' => $invoice->remarks ?? '',
                'status' => $invoice->status ?? 'pending',
                'total_payments' => $totalPayments,
                'outstanding_balance' => $outstandingBalance,
                // items excluded for cleaner JSON and better performance
                // customer excluded as customer info is already in invoice (customer_name, customer_code)
            ];
        });

        // Calculate total outstanding balance
        $totalOutstanding = $formattedInvoices->sum('outstanding_balance');

        \Log::info("Total outstanding for customer {$customerCode}: {$totalOutstanding}");

        return makeResponse(200, 'Outstanding invoices retrieved successfully', [
            'invoices' => $formattedInvoices->values(),
            'total_outstanding' => $totalOutstanding,
            'customer_code' => $customerCode,
            'customer_name' => $customer->name,
            'invoice_count' => $formattedInvoices->count(),
        ]);
    }

    // ==========================================================================
    // CN2 — Manual Credit Notes (app-only, NOT synced to UBS)
    // ==========================================================================

    /**
     * List CN2 credit notes.
     * Agents see only their own CN2 orders; KBS/admin see all.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getCreditNotes(Request $request)
    {
        $user = auth()->user();

        $query = Order::with(['customer', 'items.item'])
            ->where('type', 'CN2')
            ->orderBy('created_at', 'desc');

        // Non-admin agents can only see their own credit notes
        if ($user && !hasFullAccess()) {
            $query->where('agent_no', $user->name);
        }

        // Optional customer code filter
        if ($request->has('customer_code')) {
            $query->where('customer_code', $request->input('customer_code'));
        }

        $creditNotes = $query->get()->map(function ($order) {
            return [
                'id'                 => $order->id,
                'reference_no'       => $order->reference_no,
                'credit_invoice_no'  => $order->credit_invoice_no,
                'customer_id'        => $order->customer_id,
                'customer_code'      => $order->customer_code,
                'customer_name'      => $order->customer_name,
                'amount'             => (float) ($order->net_amount ?? 0),
                'remarks'            => $order->remarks ?? '',
                'order_date'         => $order->order_date
                    ? $order->order_date->toIso8601String()
                    : null,
                'agent_no'           => $order->agent_no,
                'status'             => $order->status,
                'items'              => $order->items,
            ];
        });

        return makeResponse(200, 'CN2 credit notes retrieved successfully.', $creditNotes);
    }

    /**
     * Create a CN2 (manual) credit note linked to an existing unpaid invoice.
     * CN2 orders are app-only and must NOT be synced to UBS.
     *
     * @bodyParam customer_code string required  Customer code (e.g. AHS3185)
     * @bodyParam credit_invoice_no string required  Reference number of the linked INV order
     * @bodyParam amount        float  optional  Amount to deduct from the invoice (calculated from items if omitted)
     * @bodyParam remarks       string nullable  Optional remarks
     * @bodyParam items         array  optional  Line items for the credit note
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function createCreditNote(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'customer_code'      => 'required|string|exists:customers,customer_code',
            'credit_invoice_no'  => 'required|string',
            'amount'             => 'nullable|numeric|min:0.01',
            'remarks'            => 'nullable|string|max:500',
            'items'              => 'nullable|array',
            'items.*.product_no' => 'required_with:items|string',
            'items.*.quantity'   => 'required_with:items|numeric|min:0.01',
            'items.*.unit_price' => 'required_with:items|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }

        // Look up customer by code
        $customer = Customer::where('customer_code', $request->input('customer_code'))->first();

        if (!$customer) {
            return makeResponse(404, 'Customer not found with code: ' . $request->input('customer_code'));
        }

        // Verify the linked invoice exists and belongs to the same customer
        $linkedInvoice = Order::where('reference_no', $request->input('credit_invoice_no'))
            ->where('type', 'INV')
            ->where('customer_code', $customer->customer_code)
            ->first();

        if (!$linkedInvoice) {
            return makeResponse(404, 'Linked invoice not found or does not belong to this customer.');
        }

        $itemsInput = $request->input('items', []);

        // Double deduction validation for items
        if (!empty($itemsInput)) {
            $invItems = OrderItem::where('reference_no', $linkedInvoice->reference_no)->get()->keyBy('product_no');

            $existingCnRefNos = Order::where('credit_invoice_no', $linkedInvoice->reference_no)
                ->whereIn('type', ['CN', 'CN2'])
                ->pluck('reference_no');

            $creditedPerProduct = OrderItem::whereIn('reference_no', $existingCnRefNos)
                ->selectRaw('product_no, SUM(quantity) as credited_qty, SUM(amount) as credited_amt')
                ->groupBy('product_no')
                ->get()
                ->keyBy('product_no');

            // Aggregate requested quantity and amount by product_no
            $aggregatedRequests = [];
            foreach ($itemsInput as $it) {
                $pNo = $it['product_no'] ?? '';
                if (empty($pNo)) continue;
                $qty = (float) ($it['quantity'] ?? 0);
                $price = (float) ($it['unit_price'] ?? 0);
                $amt = isset($it['amount']) ? (float) $it['amount'] : ($qty * $price);
                
                if (!isset($aggregatedRequests[$pNo])) {
                    $aggregatedRequests[$pNo] = [
                        'quantity' => 0.0,
                        'amount' => 0.0,
                    ];
                }
                $aggregatedRequests[$pNo]['quantity'] += $qty;
                $aggregatedRequests[$pNo]['amount'] += $amt;
            }

            foreach ($aggregatedRequests as $pNo => $req) {
                $reqQty = $req['quantity'];
                $reqAmt = $req['amount'];

                $invItem = $invItems->get($pNo);
                if ($invItem) {
                    $origQty = (float) ($invItem->quantity ?? 0);
                    $origAmt = (float) ($invItem->amount ?? ($origQty * ($invItem->unit_price ?? 0)));
                    $creditedInfo = $creditedPerProduct->get($pNo);
                    $alreadyCreditedQty = (float) ($creditedInfo ? $creditedInfo->credited_qty : 0);
                    $alreadyCreditedAmt = (float) ($creditedInfo ? $creditedInfo->credited_amt : 0);

                    $remainingQty = max(0, $origQty - $alreadyCreditedQty);
                    $remainingAmt = max(0, $origAmt - $alreadyCreditedAmt);

                    if ($reqQty > ($remainingQty + 0.01)) {
                        return makeResponse(422, "Requested credit quantity ({$reqQty}) for item {$pNo} exceeds available remaining quantity ({$remainingQty}).");
                    }
                    if ($reqAmt > ($remainingAmt + 0.01)) {
                        return makeResponse(422, "Requested credit amount (RM " . number_format($reqAmt, 2) . ") for item {$pNo} exceeds available remaining amount (RM " . number_format($remainingAmt, 2) . ").");
                    }
                }
            }
        }

        // Calculate amount if items provided, or use provided amount
        $calculatedAmount = 0;
        if (!empty($itemsInput)) {
            foreach ($itemsInput as $it) {
                $q = (float) ($it['quantity'] ?? 0);
                $p = (float) ($it['unit_price'] ?? 0);
                $calculatedAmount += isset($it['amount']) ? (float) $it['amount'] : ($q * $p);
            }
        }

        $amount = $request->has('amount') && (float) $request->input('amount') > 0
            ? (float) $request->input('amount')
            : ($calculatedAmount > 0 ? $calculatedAmount : 0.0);

        DB::beginTransaction();
        try {
            $user = auth()->user();
            $agentNo = $linkedInvoice->agent_no;

            $order = Order::create([
                'type'              => 'CN2',
                'customer_id'       => $customer->id,
                'customer_code'     => $customer->customer_code,
                'customer_name'     => $customer->company_name ?? $customer->name ?? 'N/A',
                'credit_invoice_no' => $request->input('credit_invoice_no'),
                'order_date'        => now(),
                'status'            => 'pending',
                'agent_no'          => $agentNo,
                'gross_amount'      => $amount,
                'net_amount'        => $amount,
                'grand_amount'      => $amount,
                'tax1'              => 0,
                'tax1_percentage'   => 0,
                'discount'          => 0,
                'remarks'           => $request->input('remarks', ''),
                'created_by'        => $user?->id,
                'updated_by'        => $user?->id,
                'branch_id'         => 0,
            ]);

            // Generate CN2 reference number (CN200001 format)
            $order->reference_no = $order->getReferenceNo();
            $order->save();

            // Create OrderItem records if items were provided
            if (!empty($itemsInput)) {
                $itemCount = 1;
                foreach ($itemsInput as $itemData) {
                    $uniqueKey = $order->reference_no . '|' . $itemCount;
                    $qty = (float) ($itemData['quantity'] ?? 0);
                    $price = (float) ($itemData['unit_price'] ?? 0);
                    $lineAmt = isset($itemData['amount']) ? (float) $itemData['amount'] : ($qty * $price);
                    $productNo = $itemData['product_no'] ?? '';
                    $productName = $itemData['product_name'] ?? $itemData['description'] ?? 'N/A';

                    $icitemObj = \App\Models\Icitem::find($productNo);
                    if (!$icitemObj && !empty($productNo)) {
                        $icitemObj = \App\Models\Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$productNo])->first();
                    }
                    if ($icitemObj && (empty($productName) || $productName === 'N/A')) {
                        $productName = $icitemObj->NAME ?? $productName;
                    }
                    $productId = null;

                    $order->items()->create([
                        'unique_key'           => $uniqueKey,
                        'reference_no'         => $order->reference_no,
                        'order_id'             => $order->id,
                        'item_count'           => $itemCount,
                        'product_id'           => $productId,
                        'product_no'           => $productNo,
                        'product_name'         => $productName,
                        'description'          => $productName,
                        'sku_code'             => $itemData['sku_code'] ?? null,
                        'unit'                 => $itemData['unit'] ?? ($icitemObj ? $icitemObj->UNIT : null),
                        'quantity'             => $qty,
                        'unit_price'           => $price,
                        'discount'             => 0,
                        'amount'               => $lineAmt,
                        'is_free_good'         => false,
                        'is_trade_return'      => isset($itemData['is_trade_return']) ? (bool) $itemData['is_trade_return'] : true,
                        'trade_return_is_good' => isset($itemData['trade_return_is_good']) ? (bool) $itemData['trade_return_is_good'] : true,
                    ]);
                    $itemCount++;
                }
            }

            // Record stock movements in item_transactions audit log
            if (!empty($itemsInput)) {
                $stockService = new StockService();
                $stockService->recordOrderMovements($order);
            }

            DB::commit();

            $order->load('items.item');

            return makeResponse(201, 'CN2 credit note created successfully.', [
                'id'                => $order->id,
                'reference_no'      => $order->reference_no,
                'credit_invoice_no' => $order->credit_invoice_no,
                'customer_code'     => $order->customer_code,
                'customer_name'     => $order->customer_name,
                'amount'            => $amount,
                'remarks'           => $order->remarks,
                'order_date'        => $order->order_date->toIso8601String(),
                'items'             => $order->items,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('createCreditNote error: ' . $e->getMessage());
            return makeResponse(500, 'Failed to create credit note: ' . $e->getMessage());
        }
    }

    /**
     * Update a CN2 (manual) credit note.
     * Amount, remarks, and items can be updated.
     *
     * @param int $id The order ID
     * @return \Illuminate\Http\JsonResponse
     */
    public function updateCreditNote(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'amount'             => 'nullable|numeric|min:0.01',
            'remarks'            => 'nullable|string|max:500',
            'items'              => 'nullable|array',
            'items.*.product_no' => 'required_with:items|string',
            'items.*.quantity'   => 'required_with:items|numeric|min:0.01',
            'items.*.unit_price' => 'required_with:items|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }

        $order = Order::where('id', $id)->where('type', 'CN2')->first();

        if (!$order) {
            return makeResponse(404, 'Credit note not found.');
        }

        $itemsInput = $request->input('items', []);

        // Double deduction validation for items (excluding this order being updated)
        if (!empty($itemsInput) && $order->credit_invoice_no) {
            $invItems = OrderItem::where('reference_no', $order->credit_invoice_no)->get()->keyBy('product_no');

            $existingCnRefNos = Order::where('credit_invoice_no', $order->credit_invoice_no)
                ->whereIn('type', ['CN', 'CN2'])
                ->where('id', '!=', $order->id)
                ->pluck('reference_no');

            $creditedPerProduct = OrderItem::whereIn('reference_no', $existingCnRefNos)
                ->selectRaw('product_no, SUM(quantity) as credited_qty, SUM(amount) as credited_amt')
                ->groupBy('product_no')
                ->get()
                ->keyBy('product_no');

            // Aggregate requested quantity and amount by product_no
            $aggregatedRequests = [];
            foreach ($itemsInput as $it) {
                $pNo = $it['product_no'] ?? '';
                if (empty($pNo)) continue;
                $qty = (float) ($it['quantity'] ?? 0);
                $price = (float) ($it['unit_price'] ?? 0);
                $amt = isset($it['amount']) ? (float) $it['amount'] : ($qty * $price);
                
                if (!isset($aggregatedRequests[$pNo])) {
                    $aggregatedRequests[$pNo] = [
                        'quantity' => 0.0,
                        'amount' => 0.0,
                    ];
                }
                $aggregatedRequests[$pNo]['quantity'] += $qty;
                $aggregatedRequests[$pNo]['amount'] += $amt;
            }

            foreach ($aggregatedRequests as $pNo => $req) {
                $reqQty = $req['quantity'];
                $reqAmt = $req['amount'];

                $invItem = $invItems->get($pNo);
                if ($invItem) {
                    $origQty = (float) ($invItem->quantity ?? 0);
                    $origAmt = (float) ($invItem->amount ?? ($origQty * ($invItem->unit_price ?? 0)));
                    $creditedInfo = $creditedPerProduct->get($pNo);
                    $alreadyCreditedQty = (float) ($creditedInfo ? $creditedInfo->credited_qty : 0);
                    $alreadyCreditedAmt = (float) ($creditedInfo ? $creditedInfo->credited_amt : 0);

                    $remainingQty = max(0, $origQty - $alreadyCreditedQty);
                    $remainingAmt = max(0, $origAmt - $alreadyCreditedAmt);

                    if ($reqQty > ($remainingQty + 0.01)) {
                        return makeResponse(422, "Requested credit quantity ({$reqQty}) for item {$pNo} exceeds available remaining quantity ({$remainingQty}).");
                    }
                    if ($reqAmt > ($remainingAmt + 0.01)) {
                        return makeResponse(422, "Requested credit amount (RM " . number_format($reqAmt, 2) . ") for item {$pNo} exceeds available remaining amount (RM " . number_format($remainingAmt, 2) . ").");
                    }
                }
            }
        }

        $calculatedAmount = 0;
        if (!empty($itemsInput)) {
            foreach ($itemsInput as $it) {
                $q = (float) ($it['quantity'] ?? 0);
                $p = (float) ($it['unit_price'] ?? 0);
                $calculatedAmount += isset($it['amount']) ? (float) $it['amount'] : ($q * $p);
            }
        }

        $amount = $request->has('amount') && (float) $request->input('amount') > 0
            ? (float) $request->input('amount')
            : ($calculatedAmount > 0 ? $calculatedAmount : (float) $order->net_amount);

        DB::beginTransaction();
        try {
            $user = auth()->user();

            $order->update([
                'gross_amount' => $amount,
                'net_amount'   => $amount,
                'grand_amount' => $amount,
                'remarks'      => $request->input('remarks', $order->remarks),
                'updated_by'   => $user?->id,
            ]);

            // Re-create items if provided
            if ($request->has('items')) {
                OrderItem::where('reference_no', $order->reference_no)->delete();

                $itemCount = 1;
                foreach ($itemsInput as $itemData) {
                    $uniqueKey = $order->reference_no . '|' . $itemCount;
                    $qty = (float) ($itemData['quantity'] ?? 0);
                    $price = (float) ($itemData['unit_price'] ?? 0);
                    $lineAmt = isset($itemData['amount']) ? (float) $itemData['amount'] : ($qty * $price);
                    $productNo = $itemData['product_no'] ?? '';
                    $productName = $itemData['product_name'] ?? $itemData['description'] ?? 'N/A';

                    $icitemObj = \App\Models\Icitem::find($productNo);
                    if (!$icitemObj && !empty($productNo)) {
                        $icitemObj = \App\Models\Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$productNo])->first();
                    }
                    if ($icitemObj && (empty($productName) || $productName === 'N/A')) {
                        $productName = $icitemObj->NAME ?? $productName;
                    }
                    $productId = null;

                    $order->items()->create([
                        'unique_key'           => $uniqueKey,
                        'reference_no'         => $order->reference_no,
                        'order_id'             => $order->id,
                        'item_count'           => $itemCount,
                        'product_id'           => $productId,
                        'product_no'           => $productNo,
                        'product_name'         => $productName,
                        'description'          => $productName,
                        'sku_code'             => $itemData['sku_code'] ?? null,
                        'unit'                 => $itemData['unit'] ?? ($icitemObj ? $icitemObj->UNIT : null),
                        'quantity'             => $qty,
                        'unit_price'           => $price,
                        'discount'             => 0,
                        'amount'               => $lineAmt,
                        'is_free_good'         => false,
                        'is_trade_return'      => isset($itemData['is_trade_return']) ? (bool) $itemData['is_trade_return'] : true,
                        'trade_return_is_good' => isset($itemData['trade_return_is_good']) ? (bool) $itemData['trade_return_is_good'] : true,
                    ]);
                    $itemCount++;
                }
            }

            // Update stock movements in item_transactions audit log
            if (!empty($itemsInput)) {
                $stockService = new StockService();
                $stockService->reverseOrderMovements($order);
                $stockService->recordOrderMovements($order);
            }

            DB::commit();

            $order->load('items.item');

            return makeResponse(200, 'CN2 credit note updated successfully.', [
                'id'                => $order->id,
                'reference_no'      => $order->reference_no,
                'credit_invoice_no' => $order->credit_invoice_no,
                'customer_code'     => $order->customer_code,
                'customer_name'     => $order->customer_name,
                'amount'            => $amount,
                'remarks'           => $order->remarks,
                'order_date'        => $order->order_date ? ($order->order_date instanceof \Carbon\Carbon ? $order->order_date->toIso8601String() : $order->order_date) : null,
                'items'             => $order->items,
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('updateCreditNote error: ' . $e->getMessage());
            return makeResponse(500, 'Failed to update credit note: ' . $e->getMessage());
        }
    }
}

