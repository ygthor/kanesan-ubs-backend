<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DoChangeLog;
use App\Models\Icitem;
use App\Models\Order;
use App\Models\User;
use App\Services\StockService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DoManagementController extends Controller
{
    /**
     * Check if user is admin.
     */
    private function checkAccess()
    {
        $user = auth()->user();
        if (!$user || !$user->hasRole('admin')) {
            abort(403, 'Unauthorized access. DO Management is only available for administrators.');
        }
    }

    /**
     * Display a listing of DO orders with filters.
     */
    public function index(Request $request)
    {
        $this->checkAccess();

        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $referenceNo = $request->input('reference_no');
        $agentNo = $request->input('agent_no');
        $sort = $request->input('sort', 'order_date');
        $direction = strtolower($request->input('direction', 'desc'));

        $allowedSorts = [
            'reference_no' => 'reference_no',
            'order_date' => 'order_date',
            'agent_no' => 'agent_no',
        ];
        if (!array_key_exists($sort, $allowedSorts)) {
            $sort = 'order_date';
        }
        if (!in_array($direction, ['asc', 'desc'])) {
            $direction = 'desc';
        }

        $query = Order::where('type', 'DO');

        if ($fromDate && $toDate) {
            $fromDateForQuery = strlen($fromDate) === 10 ? $fromDate . ' 00:00:00' : $fromDate;
            $toDateForQuery = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;
            $query->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery]);
        } elseif ($fromDate) {
            $fromDateForQuery = strlen($fromDate) === 10 ? $fromDate . ' 00:00:00' : $fromDate;
            $query->where('order_date', '>=', $fromDateForQuery);
        } elseif ($toDate) {
            $toDateForQuery = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;
            $query->where('order_date', '<=', $toDateForQuery);
        }

        if ($referenceNo) {
            $query->where('reference_no', 'like', '%' . $referenceNo . '%');
        }

        if ($agentNo) {
            $query->where('agent_no', 'like', '%' . $agentNo . '%');
        }

        $orders = $query
            ->orderBy($allowedSorts[$sort], $direction)
            ->orderBy('id', 'desc')
            ->paginate(50)
            ->withQueryString();

        return view('admin.do.index', compact(
            'orders',
            'fromDate',
            'toDate',
            'referenceNo',
            'agentNo',
            'sort',
            'direction'
        ));
    }

    /**
     * Show the form for creating a new DO.
     */
    public function create()
    {
        $this->checkAccess();

        [$agents, $icitems] = $this->getFormLookups();

        return view('admin.do.create', compact('agents', 'icitems'));
    }

    /**
     * Store a newly created DO in storage.
     */
    public function store(Request $request)
    {
        $this->checkAccess();

        $validated = $this->validateDoRequest($request);

        DB::beginTransaction();
        try {
            $user = auth()->user();
            $actor = $user->name ?? $user->username ?? null;

            $order = new Order();
            $order->type = 'DO';
            $order->branch_id = 0;
            $order->status = 'pending';
            $order->order_date = Carbon::parse($validated['order_date']);
            $order->agent_no = $validated['agent_no'];
            $order->remarks = $validated['remarks'] ?? null;
            $order->discount = 0;
            $order->tax1_percentage = 0;
            $order->created_by = $actor;
            $order->updated_by = $actor;

            $customRef = trim((string) ($validated['reference_no'] ?? ''));
            $order->reference_no = $customRef !== '' ? $customRef : $order->getReferenceNo();
            $order->save();

            $this->syncOrderItems($order, $validated['items'] ?? []);

            $order->load('items');
            $order->calculate();
            $order->save();

            (new StockService())->recordOrderMovements($order);

            DB::commit();

            return redirect()
                ->route('admin.do.index')
                ->with('success', "DO {$order->reference_no} created successfully.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()
                ->withInput()
                ->with('error', 'Failed to create DO: ' . $e->getMessage());
        }
    }

    /**
     * Display the specified DO.
     */
    public function show($id)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $icitems = Icitem::active()
            ->select('ITEMNO', 'DESP', 'UNIT', 'PRICE')
            ->orderBy('ITEMNO', 'asc')
            ->get();

        return view('admin.do.show', compact('order', 'icitems'));
    }

    /**
     * Show the form for editing the specified DO.
     */
    public function edit($id)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        [$agents, $icitems] = $this->getFormLookups();

        return view('admin.do.edit', compact('order', 'agents', 'icitems'));
    }

    /**
     * Update the specified DO in storage.
     */
    public function update(Request $request, $id)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $validated = $this->validateDoRequest($request, $order->id);

        $oldData = [
            'reference_no' => $order->reference_no,
            'order_date' => $order->order_date ? Carbon::parse($order->order_date)->toDateTimeString() : null,
            'agent_no' => $order->agent_no,
            'remarks' => $order->remarks,
            'items' => $order->items->map(function ($i) {
                return [
                    'id' => $i->id,
                    'product_no' => $i->product_no,
                    'product_name' => $i->product_name ?: ($i->description ?: ($i->item->DESP ?? null)),
                    'unit' => $i->unit,
                    'quantity' => (float) $i->quantity,
                ];
            })->values()->all(),
        ];

        DB::beginTransaction();
        try {
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            $order->items()->delete();

            $user = auth()->user();
            $actor = $user->name ?? $user->username ?? null;

            $order->type = 'DO';
            $order->reference_no = trim((string) $validated['reference_no']);
            $order->order_date = Carbon::parse($validated['order_date']);
            $order->agent_no = $validated['agent_no'];
            $order->remarks = $validated['remarks'] ?? null;
            $order->discount = 0;
            $order->tax1_percentage = 0;
            $order->updated_by = $actor;
            $order->save();

            $this->syncOrderItems($order, $validated['items'] ?? []);

            $order->load('items');
            $order->calculate();
            $order->save();

            $stockService->recordOrderMovements($order);

            $changeRemark = trim((string) ($validated['change_remark'] ?? ''));
            $this->recordChangeLog(
                $order,
                'updated',
                $changeRemark !== '' ? $changeRemark : "Updated DO {$order->reference_no}",
                $oldData
            );

            DB::commit();

            return redirect()
                ->route('admin.do.index')
                ->with('success', "DO {$order->reference_no} updated successfully.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()
                ->withInput()
                ->with('error', 'Failed to update DO: ' . $e->getMessage());
        }
    }

    /**
     * Add a single item inside the specified DO.
     */
    public function storeItem(Request $request, $id)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $validated = $request->validate([
            'product_no' => 'required|string|exists:icitem,ITEMNO',
            'quantity' => 'required|numeric|min:0.01',
            'remark' => 'nullable|string|max:1000',
        ]);

        DB::beginTransaction();
        try {
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            $icitem = Icitem::findOrFail($validated['product_no']);
            $nextItemCount = ((int) $order->items()->max('item_count')) + 1;
            $referenceNo = $order->reference_no;

            $orderItem = $order->items()->create([
                'unique_key' => "{$referenceNo}|{$nextItemCount}",
                'reference_no' => $referenceNo,
                'order_id' => $order->id,
                'item_count' => $nextItemCount,
                'product_no' => $icitem->ITEMNO,
                'product_name' => $icitem->DESP ?? $icitem->ITEMNO,
                'description' => $icitem->DESP ?? $icitem->ITEMNO,
                'sku_code' => $icitem->ITEMNO,
                'unit' => $icitem->UNIT ?? null,
                'quantity' => (float) $validated['quantity'],
                'unit_price' => (float) ($icitem->PRICE ?? 0),
                'discount' => 0,
                'is_free_good' => false,
                'is_trade_return' => false,
                'trade_return_is_good' => true,
            ]);
            $orderItem->calculate();
            $orderItem->save();

            $order->load('items');
            $order->calculate();
            $order->save();

            $stockService->recordOrderMovements($order);

            $remark = trim((string) ($validated['remark'] ?? ''));
            $this->recordChangeLog(
                $order,
                'item_added',
                $remark !== '' ? $remark : "Added item {$icitem->ITEMNO} (Qty: {$validated['quantity']})"
            );

            DB::commit();

            return redirect()
                ->route('admin.do.show', $order->id)
                ->with('success', "Item {$icitem->ITEMNO} added to DO {$order->reference_no}.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', 'Failed to add DO item: ' . $e->getMessage());
        }
    }

    /**
     * Update a single item inside the specified DO.
     */
    public function updateItem(Request $request, $id, $itemId)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $item = $order->items()->where('id', $itemId)->firstOrFail();

        $validated = $request->validate([
            'product_no' => 'required|string|exists:icitem,ITEMNO',
            'quantity' => 'required|numeric|min:0.01',
            'remark' => 'nullable|string|max:1000',
        ]);

        $oldData = [
            'id' => $item->id,
            'product_no' => $item->product_no,
            'product_name' => $item->product_name ?: ($item->description ?: ($item->item->DESP ?? null)),
            'unit' => $item->unit,
            'quantity' => (float) $item->quantity,
        ];

        DB::beginTransaction();
        try {
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            $icitem = Icitem::findOrFail($validated['product_no']);
            $item->product_no = $icitem->ITEMNO;
            $item->product_name = $icitem->DESP ?? $icitem->ITEMNO;
            $item->description = $icitem->DESP ?? $icitem->ITEMNO;
            $item->sku_code = $icitem->ITEMNO;
            $item->unit = $icitem->UNIT ?? null;
            $item->quantity = (float) $validated['quantity'];
            $item->unit_price = (float) ($icitem->PRICE ?? 0);
            $item->calculate();
            $item->save();

            $order->load('items');
            $order->calculate();
            $order->save();

            $stockService->recordOrderMovements($order);

            $remark = trim((string) ($validated['remark'] ?? ''));
            $this->recordChangeLog(
                $order,
                'item_updated',
                $remark !== '' ? $remark : "Updated item {$item->product_no} (Qty: {$validated['quantity']})",
                $oldData
            );

            DB::commit();

            return redirect()
                ->route('admin.do.show', $order->id)
                ->with('success', "Item {$item->product_no} updated in DO {$order->reference_no}.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', 'Failed to update DO item: ' . $e->getMessage());
        }
    }

    /**
     * Remove multiple selected items inside the specified DO.
     */
    public function destroyItems(Request $request, $id)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $validated = $request->validate([
            'item_ids' => 'required|array|min:1',
            'item_ids.*' => 'integer',
            'remark' => 'nullable|string|max:1000',
        ]);

        DB::beginTransaction();
        try {
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            $itemsToDelete = $order->items()->with('item')->whereIn('id', $validated['item_ids'])->get();
            $deletedProductNos = $itemsToDelete->pluck('product_no')->filter()->values()->all();
            $oldData = [
                'deleted_items' => $itemsToDelete->map(function ($i) {
                    return [
                        'id' => $i->id,
                        'product_no' => $i->product_no,
                        'product_name' => $i->product_name ?: ($i->description ?: ($i->item->DESP ?? null)),
                        'unit' => $i->unit,
                        'quantity' => (float) $i->quantity,
                    ];
                })->values()->all(),
            ];
            $deletedCount = $order->items()
                ->whereIn('id', $validated['item_ids'])
                ->delete();

            $order->load('items');
            $order->calculate();
            $order->save();

            $stockService->recordOrderMovements($order);

            $remark = trim((string) ($validated['remark'] ?? ''));
            $defaultSummary = "Deleted {$deletedCount} item(s)" . (!empty($deletedProductNos) ? ': ' . implode(', ', $deletedProductNos) : '');
            $this->recordChangeLog(
                $order,
                'items_deleted',
                $remark !== '' ? $remark : $defaultSummary,
                $oldData
            );

            DB::commit();

            return redirect()
                ->route('admin.do.show', $order->id)
                ->with('success', "{$deletedCount} item(s) deleted from DO {$order->reference_no}.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', 'Failed to delete DO items: ' . $e->getMessage());
        }
    }

    /**
     * Remove an item inside the specified DO.
     */
    public function destroyItem($id, $itemId)
    {
        $this->checkAccess();

        $order = Order::with(['items.item', 'changeLogs' => function ($q) {
            $q->latest();
        }])
            ->where('type', 'DO')
            ->findOrFail($id);

        $item = $order->items()->where('id', $itemId)->firstOrFail();

        DB::beginTransaction();
        try {
            $stockService = new StockService();
            $stockService->reverseOrderMovements($order);

            $productNo = $item->product_no;
            $item->delete();

            $order->load('items');
            $order->calculate();
            $order->save();

            $stockService->recordOrderMovements($order);

            DB::commit();

            return redirect()
                ->route('admin.do.show', $order->id)
                ->with('success', "Item {$productNo} deleted from DO {$order->reference_no}.");
        } catch (\Exception $e) {
            DB::rollBack();

            return back()->with('error', 'Failed to delete DO item: ' . $e->getMessage());
        }
    }

    /**
     * Validate DO create/update request.
     */
    private function validateDoRequest(Request $request, ?int $ignoreOrderId = null): array
    {
        $refRule = $ignoreOrderId
            ? 'required|string|max:255|unique:orders,reference_no,' . $ignoreOrderId
            : 'nullable|string|max:255|unique:orders,reference_no';

        return $request->validate([
            'reference_no' => $refRule,
            'order_date' => 'required|date',
            'agent_no' => 'required|string|max:255',
            'remarks' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.product_no' => 'required|string|exists:icitem,ITEMNO',
            'items.*.quantity' => 'required|numeric|min:0.01',
            'change_remark' => 'nullable|string|max:1000',
        ]);
    }

    /**
     * Record an admin change remark log for a DO.
     */
    private function recordChangeLog(Order $order, string $action, string $remark, ?array $oldData = null): void
    {
        $user = auth()->user();

        DoChangeLog::create([
            'order_id' => $order->id,
            'reference_no' => $order->reference_no,
            'action' => $action,
            'remark' => $remark,
            'old_data' => $oldData,
            'created_by' => $user?->id,
            'created_by_name' => $user ? ($user->name ?? $user->username ?? null) : null,
        ]);
    }

    /**
     * Persist order items for a DO order.
     */
    private function syncOrderItems(Order $order, array $items): void
    {
        $itemCount = 1;
        $referenceNo = $order->reference_no;

        foreach ($items as $itemData) {
            $icitem = Icitem::findOrFail($itemData['product_no']);
            $unitPrice = (float) ($icitem->PRICE ?? 0);
            $quantity = (float) $itemData['quantity'];

            $orderItem = $order->items()->create([
                'unique_key' => "{$referenceNo}|{$itemCount}",
                'reference_no' => $referenceNo,
                'order_id' => $order->id,
                'item_count' => $itemCount,
                'product_no' => $icitem->ITEMNO,
                'product_name' => $icitem->DESP ?? $icitem->ITEMNO,
                'description' => $icitem->DESP ?? $icitem->ITEMNO,
                'sku_code' => $icitem->ITEMNO,
                'unit' => $icitem->UNIT ?? null,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'discount' => 0,
                'is_free_good' => false,
                'is_trade_return' => false,
                'trade_return_is_good' => true,
            ]);
            $orderItem->calculate();
            $orderItem->save();

            $itemCount++;
        }
    }

    /**
     * Load agents, customers, and active items for create/edit forms.
     */
    private function getFormLookups(): array
    {
        $agents = User::select('id', 'name', 'username', 'email')
            ->where(function ($query) {
                $query->where('username', '!=', 'KBS')
                    ->where('email', '!=', 'KBS@kanesan.my');
            })
            ->orderBy('name', 'asc')
            ->get()
            ->filter(function ($user) {
                return !$user->hasRole('admin');
            })
            ->values();

        $icitems = Icitem::active()
            ->select('ITEMNO', 'DESP', 'UNIT', 'PRICE')
            ->orderBy('ITEMNO', 'asc')
            ->get();

        return [$agents, $icitems];
    }
}
