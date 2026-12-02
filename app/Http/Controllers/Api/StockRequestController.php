<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\Configuration;
use App\Models\StockRequest;
use App\Models\StockRequestItem;
use App\Models\User;
use App\Services\ItemQuantityNotes;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class StockRequestController extends Controller
{
    /**
     * Agent submits a stock request.
     * POST /api/stock-requests
     * Body: { notes: string, items: [{ item_no, description, unit, requested_qty, quantity_notes? }] }
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'notes'                       => 'nullable|string|max:500',
            'items'                       => 'required|array|min:1',
            'items.*.item_no'             => 'required|string|max:50',
            'items.*.description'         => 'nullable|string|max:255',
            'items.*.unit'                => 'nullable|string|max:20',
            'items.*.requested_qty'       => 'required|numeric|min:0.0001',
            ...ItemQuantityNotes::rules('items.*.quantity_notes'),
        ]);
        $validator->after(function ($validator) use ($request) {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }
            foreach ($request->input('items') as $index => $item) {
                ItemQuantityNotes::validateItem($validator, "items.$index.quantity_notes", $item['quantity_notes'] ?? [], (float) $item['requested_qty']);
            }
        });
        $validated = $validator->validate();

        $user = $request->user();
        $stockRequest = DB::transaction(function () use ($validated, $user) {
            $createdRequest = StockRequest::create([
                'user_id' => $user->id,
                'status'  => 'pending',
                'notes'   => $validated['notes'] ?? null,
            ]);

            foreach ($validated['items'] as $item) {
                StockRequestItem::create([
                    'stock_request_id' => $createdRequest->id,
                    'item_no'          => $item['item_no'],
                    'description'      => $item['description'] ?? null,
                    'unit'             => $item['unit'] ?? null,
                    'requested_qty'    => $item['requested_qty'],
                    ...(!empty($item['quantity_notes']) ? ['quantity_notes' => ItemQuantityNotes::normalize($item['quantity_notes'])] : []),
                ]);
            }

            return $createdRequest;
        });

        $stockRequest->load(['items', 'user']);

        $notificationRecipients = $this->resolveStockRequestNotificationRecipients();
        $this->createStockRequestNotifications($notificationRecipients, $stockRequest, $user);
        $this->sendStockRequestSubmittedEmails($notificationRecipients, $stockRequest, $user);

        return response()->json([
            'error'   => false,
            'message' => 'Stock request submitted successfully.',
            'data'    => $stockRequest,
        ], 201);
    }

    private function resolveStockRequestNotificationRecipients()
    {
        return User::query()
            ->select('id', 'name', 'username', 'email')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where(function ($query) {
                $query->where(function ($kbsQuery) {
                    $kbsQuery->where('username', 'KBS')
                        ->orWhere('email', 'KBS@kanesan.my');
                })->orWhereHas('roles', function ($roleQuery) {
                    $roleQuery->where('roles.role_id', 'admin');
                });
            })
            ->get();
    }

    private function createStockRequestNotifications($recipients, StockRequest $stockRequest, User $submittedBy): void
    {
        if ($recipients->isEmpty()) {
            return;
        }

        $submitterName = $submittedBy->name ?: ($submittedBy->username ?: ('User #' . $submittedBy->id));
        $title = 'New Stock Request Submitted';
        $message = 'Stock request #' . $stockRequest->id . ' submitted by ' . $submitterName . '.';

        foreach ($recipients as $recipient) {
            AppNotification::create([
                'user_id' => $recipient->id,
                'stock_request_id' => $stockRequest->id,
                'type' => 'stock_request_submitted',
                'title' => $title,
                'message' => $message,
                'data' => [
                    'stock_request_id' => $stockRequest->id,
                    'submitted_by_id' => $submittedBy->id,
                    'submitted_by_name' => $submitterName,
                    'status' => $stockRequest->status,
                    'items_count' => $stockRequest->items->count(),
                ],
                'is_read' => false,
            ]);
        }
    }

    private function sendStockRequestSubmittedEmails($recipients, StockRequest $stockRequest, User $submittedBy): void
    {
        $configuredEmails = Configuration::getEmailList('STOCK_REQUEST_EMAIL');

        if ($configuredEmails->isNotEmpty()) {
            $emails = $configuredEmails;
        } else {
            $emails = $recipients->pluck('email')->filter()->unique()->values();
            $fallbackAdminEmail = config('app.admin_email');
            if (!empty($fallbackAdminEmail)) {
                $emails->push($fallbackAdminEmail);
                $emails = $emails->unique()->values();
            }
        }

        if ($emails->isEmpty()) {
            return;
        }

        foreach ($emails as $email) {
            try {
                Mail::send('emails.stock-request-submitted', [
                    'stockRequest' => $stockRequest,
                    'submittedBy' => $submittedBy,
                ], function ($message) use ($email, $stockRequest) {
                    $message
                        ->to($email)
                        ->subject('New Stock Request #' . $stockRequest->id . ' Submitted');
                });
            } catch (\Throwable $e) {
                Log::error('Failed to send stock request submission email.', [
                    'stock_request_id' => $stockRequest->id,
                    'email' => $email,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Agent views their own stock requests.
     * GET /api/stock-requests
     */
    public function index(Request $request)
    {
        $query = StockRequest::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        // Older app versions expect the full list for their pending-stock calculation.
        if (!$request->boolean('paginate')) {
            return response()->json(['error' => false, 'data' => $query->with('items')->get()]);
        }

        $filters = $request->validate([
            'from_date' => 'nullable|date_format:Y-m-d',
            'to_date' => 'nullable|date_format:Y-m-d',
            'item' => 'nullable|string|max:100',
            'cursor' => 'nullable|string|max:500',
        ]);

        $to = CarbonImmutable::parse($filters['to_date'] ?? 'today')->startOfDay();
        $from = isset($filters['from_date'])
            ? CarbonImmutable::parse($filters['from_date'])->startOfDay()
            : $to->subMonthsNoOverflow(3);
        if ($from->isAfter($to)) {
            throw ValidationException::withMessages(['from_date' => 'The start date must be on or before the end date.']);
        }

        $query->where('created_at', '>=', $from)->where('created_at', '<', $to->addDay());
        $item = trim($filters['item'] ?? '');
        if ($item !== '') {
            $pattern = '%' . strtr($item, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $query->withWhereHas('items', fn ($items) => $items->where(fn ($match) => $match
                ->whereRaw("item_no LIKE ? ESCAPE '!'", [$pattern])
                ->orWhereRaw("description LIKE ? ESCAPE '!'", [$pattern])));
        } else {
            $query->with('items');
        }

        $cursor = isset($filters['cursor']) ? $this->stockRequestCursor($filters['cursor']) : null;
        $page = $query->cursorPaginate(20, ['*'], 'cursor', $cursor);

        return response()->json([
            'error' => false,
            'data' => $page->items(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ]);
    }

    private function stockRequestCursor(string $encoded): Cursor
    {
        $cursor = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '', true);
        $validator = Validator::make(is_array($cursor) ? $cursor : [], [
            'created_at' => 'required|date_format:Y-m-d H:i:s',
            'id' => 'required|integer|min:1',
            '_pointsToNextItems' => 'required|boolean',
        ]);
        if ($validator->fails()) {
            throw ValidationException::withMessages(['cursor' => 'This page is no longer available. Refresh the request history.']);
        }

        return new Cursor($validator->safe()->only(['created_at', 'id']), true);
    }

    public function pendingQuantities(Request $request)
    {
        $quantities = StockRequestItem::query()
            ->select('item_no')
            ->selectRaw('SUM(requested_qty) AS requested_qty')
            ->whereHas('stockRequest', fn ($requests) => $requests
                ->where('user_id', $request->user()->id)
                ->where('status', 'pending'))
            ->groupBy('item_no')
            ->get();

        return response()->json(['error' => false, 'data' => $quantities]);
    }

    /**
     * Agent views a single stock request.
     * GET /api/stock-requests/{id}
     */
    public function show(Request $request, $id)
    {
        $user = $request->user();

        $stockRequest = StockRequest::with('items')
            ->where('user_id', $user->id)
            ->findOrFail($id);

        return response()->json([
            'error' => false,
            'data'  => $stockRequest,
        ]);
    }
}
