<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Customer; // To fetch customer details if needed
use App\Models\Icitem;  // To fetch product details from icitem table (actual inventory data)
use App\Services\OrderItemQuantityNotes;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OrderItemController extends Controller
{
    /**
     * Display a listing of the orders.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        // Basic index, can be expanded with pagination, filtering by customer, date range etc.
        $orders = OrderItem // Eager load items and customer
            ::orderBy('order_date', 'desc')
            ->paginate($request->input('per_page', 15));

        return makeResponse(200, 'Orders retrieved successfully.', $orders);
    }

    /**
     * Store a newly created order in storage.
     *
     * @bodyParam customer_id string required The ID of the customer. Example: "1"
     * @bodyParam customer_name string required The name of the customer. Example: "AHS3185 S02 KANESAN"
     * @bodyParam order_date string nullable The date of the order (YYYY-MM-DD HH:MM:SS). Defaults to now. Example: "2025-05-20 10:00:00"
     * @bodyParam remarks string nullable Any remarks for the order.
     * @bodyParam items array required An array of order items.
     * @bodyParam items.*.product_no string required The ITEMNO of the product from icitem table. Example: "AK1K"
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
        return $this->saveOrderItem($request);
    }

    public function update(Request $request, $id)
    {
        return $this->saveOrderItem($request, $id);
    }


    public function saveOrderItem(Request $request, $id = null)
    {
        // First, check if item exists in icitem table (case-insensitive check)
        $productNo = $request->input('product_no');
        $icitem = null;
        if ($productNo) {
            // Try exact match first using ITEMNO (primary key)
            $icitem = Icitem::find($productNo);
            // If not found, try case-insensitive match
            if (!$icitem) {
                $icitem = Icitem::whereRaw('LOWER(ITEMNO) = LOWER(?)', [$productNo])->first();
            }
        }

        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,id',
            'product_no' => [
                'required',
                'string',
                function ($attribute, $value, $fail) use ($icitem) {
                    if (!$icitem) {
                        $fail('The selected product no is invalid.');
                    }
                },
            ],
            'quantity' => 'required|numeric|min:0.01',
            'unit_price' => 'required|numeric|min:0',
            'discount' => 'nullable|numeric|min:0',
            ...OrderItemQuantityNotes::rules('quantity_notes'),
        ]);

        if ($validator->fails()) {
            return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
        }

        DB::beginTransaction();
        try {
            $orderItem = $id ? OrderItem::lockForUpdate()->findOrFail($id) : null;
            $savedNotes = $orderItem?->quantity_notes ?? [];
            $notes = $request->input('quantity_notes', $savedNotes);

            if ($request->has('quantity_notes') && ($notes || $savedNotes) && !$request->user()?->hasRole('admin')) {
                DB::rollBack();
                return makeResponse(403, 'Only administrators can change item quantity notes.');
            }
            OrderItemQuantityNotes::validateItem($validator, 'quantity_notes', $notes, (float) $request->input('quantity'));
            if ($validator->errors()->isNotEmpty()) {
                DB::rollBack();
                return makeResponse(422, 'Validation errors.', ['errors' => $validator->errors()]);
            }

            $orderData = $request->only([
                'order_id',
                'product_no', // Changed from product_id
                'quantity',
                'unit_price',
                'discount', // Item-level discount
                'item_group',
                'is_free_good',
                'is_trade_return',
                'trade_return_is_good',
            ]);
            if ($request->has('quantity_notes')) {
                $orderData['quantity_notes'] = OrderItemQuantityNotes::normalize($notes);
            }

            $order_id = $orderData['order_id'];
            $order = Order::find($order_id);
            
            if (!$order) {
                DB::rollBack();
                return makeResponse(404, 'Order not found.');
            }

            // Check if this is a trade return item
            $isTradeReturn = $orderData['is_trade_return'] ?? false;
            
            // Determine which order to add the item to
            $targetOrder = $order;
            
            if ($isTradeReturn && $order->type === 'INV') {
                // Trade return item should go to CN order, not INV order
                // Check if CN order already exists for this invoice
                $cnOrder = Order::where('credit_invoice_no', $order->reference_no)
                    ->where('type', 'CN')
                    ->first();
                
                if (!$cnOrder) {
                    // Create CN order for this invoice
                    $cnOrderData = [
                        'type' => 'CN',
                        'branch_id' => $order->branch_id,
                        'customer_id' => $order->customer_id,
                        'customer_code' => $order->customer_code,
                        'customer_name' => $order->customer_name,
                        'order_date' => $order->order_date,
                        'status' => $order->status,
                        'agent_no' => $order->agent_no,
                        'tax1_percentage' => $order->tax1_percentage ?? 0,
                        'discount' => 0, // CN orders typically don't have order-level discount
                        'remarks' => $order->remarks,
                        'credit_invoice_no' => $order->reference_no, // Link to INV order
                        'created_by' => $order->created_by,
                    ];
                    
                    $cnOrder = Order::create($cnOrderData);
                    $cnOrder->reference_no = $cnOrder->getReferenceNo();
                    $cnOrder->save();
                }
                
                $targetOrder = $cnOrder;
            }

            // Calculate item count for the target order
            $item_count = DB::table('order_items')
                ->where('order_id', $targetOrder->id)
                ->count() + 1;

            $orderData['reference_no'] = $targetOrder->reference_no;
            $orderData['order_id'] = $targetOrder->id;
            $orderData['item_count'] = $item_count;
            $orderData['unique_key'] = $targetOrder->reference_no . '|' . $item_count;


            $orderData['order_date'] = $orderData['order_date'] ?? now();
            $orderData['branch_id'] = $orderData['branch_id'] ?? 0;
            $orderData['type'] = $orderData['type'] ?? 'SO';

            // Use Icitem from icitem table (actual inventory data)
            // Use the item found during validation to ensure consistency
            $orderData['product_no'] = $icitem->ITEMNO;
            $orderData['product_name'] = $icitem->DESP ?? 'Unknown Product';
            $orderData['sku_code'] = $icitem->ITEMNO; // Use ITEMNO as SKU
            $orderData['description'] = $icitem->DESP ?? 'Unknown Product'; // Use DESP from icitem table

            // Calculate amount and handle unit price for free goods
            $isFreeGood = $orderData['is_free_good'] ?? false;
            if ($isFreeGood) {
                // If it's a free good, use the product's price and ignore user input
                $orderData['unit_price'] = $icitem->PRICE ?? $icitem->UCOST ?? 0;
                $orderData['amount'] = 0;
            } else {
                $discount = isset($orderData['discount']) ? (float)$orderData['discount'] : 0.0;
                $orderData['amount'] = ($orderData['quantity'] * $orderData['unit_price']) - $discount;
                // Ensure amount doesn't go negative
                if ($orderData['amount'] < 0) {
                    $orderData['amount'] = 0;
                }
            }
            
            // Trade return items in CN orders should not be marked as is_trade_return
            // They're already in a CN order, so the flag is not needed
            if ($targetOrder->type === 'CN') {
                $orderData['is_trade_return'] = false;
            }
            
            $orderData['updated_at'] = timestamp();

            if ($orderItem) {
                // ✅ Update mode
                $orderItem->fill($orderData)->save();
            } else {
                // ✅ Create mode
                $orderItem = OrderItem::create($orderData);
                $orderItem->save();
            }

            // Recalculate the target order (INV or CN)
            $targetOrder->calculate();
            $targetOrder->save();
            
            // Also recalculate the original INV order if item was added to CN
            if ($targetOrder->id !== $order->id) {
                $order->calculate();
                $order->save();
            }

            DB::commit();

            return makeResponse($id ? 200 : 201, $id ? 'Order item updated successfully.' : 'Order item created successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Order save failed: ' . $e->getMessage());
            return makeResponse(500, 'Failed to save order.', ['error' => $e->getMessage()]);
        }
    }


    /**
     * Display the specified order.
     *
     * @param  \App\Models\Order  $order
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(Order $order)
    {
        // Load items and customer relationship for detailed view
        // Note: items now reference icitem table via product_no (ITEMNO)
        $order->load('items', 'customer');
        return makeResponse(200, 'Order item retrieved successfully.', $order);
    }



    public function destroy($itemId)
    {
        try {
            DB::beginTransaction();

            $item = OrderItem::findOrFail($itemId);
            $order = $item->order;

            $item->delete();

            // Optional: recalculate order total
            $order->calculate();
            $order->save();

            DB::commit();
            return makeResponse(200, 'Order item deleted successfully.');
        } catch (\Exception $e) {
            DB::rollBack();
            \Log::error('Failed to delete order item: ' . $e->getMessage());
            return makeResponse(500, 'Failed to delete order item.', ['error' => $e->getMessage()]);
        }
    }


    
}
