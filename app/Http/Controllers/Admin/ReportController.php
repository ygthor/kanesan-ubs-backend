<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Customer;
use App\Models\Receipt;
use App\Models\User;
use App\Models\Territory;
use App\Models\Icitem;
use App\Services\BusinessReportService;
use App\Services\StockService;
use App\Services\PDF\ReportPDF;
use App\Exports\GroupProductSalesByYearExport;
use App\Exports\GroupProductSalesByAgentExport;
use App\Exports\StockBalanceSheetExport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class ReportController extends Controller
{
    /**
     * Check if user is admin or KBS
     */
    private function checkAccess()
    {
        $user = auth()->user();
        if (!$user || (!$user->hasRole('admin') && $user->username !== 'KBS' && $user->email !== 'KBS@kanesan.my')) {
            abort(403, 'Unauthorized access. Reports are only available for administrators and KBS users.');
        }
    }

    /**
     * Reports Index - List all available reports
     */
    public function index()
    {
        $this->checkAccess();

        $reports = [
            [
                'name' => 'Sales Report',
                'description' => 'Display INV & CN Orders & Receipt with sales summary and collection summary',
                'route' => route('admin.reports.sales'),
                'icon' => 'fas fa-chart-line',
            ],
            [
                'name' => 'Item Sales Report',
                'description' => 'Display sales and return details for a single product',
                'route' => route('admin.reports.item-sales'),
                'icon' => 'fas fa-box',
            ],
            [
                'name' => 'Transaction Report',
                'description' => 'Display all orders (INV, DO, CN) with transaction details',
                'route' => route('admin.reports.transactions'),
                'icon' => 'fas fa-exchange-alt',
            ],
            [
                'name' => 'Customer Report',
                'description' => 'Display all customers with their details',
                'route' => route('admin.reports.customers'),
                'icon' => 'fas fa-users',
            ],
            [
                'name' => 'Receipt Report',
                'description' => 'Display all receipts with payment details',
                'route' => route('admin.reports.receipts'),
                'icon' => 'fas fa-receipt',
            ],
            [
                'name' => 'CN2 Credit Notes Report',
                'description' => 'Display all CN2 (manual) credit notes created in the app with filtering options',
                'route' => route('admin.reports.credit-notes'),
                'icon' => 'fas fa-file-invoice',
            ],
            [
                'name' => 'Customer Statement',
                'description' => 'Display customer statements (Receipts - INV + CN) with P&L detail and print option',
                'route' => route('admin.reports.customer-balance'),
                'icon' => 'fas fa-balance-scale',
            ],
            [
                'name' => 'Group Product Sales Report By Year',
                'description' => 'Grouped product sales with monthly quantity columns',
                'route' => route('admin.reports.group-product-sales-year'),
                'icon' => 'fas fa-calendar-alt',
            ],
            [
                'name' => 'Group Product Sales Report By Agent',
                'description' => 'Grouped product sales with agent quantity columns',
                'route' => route('admin.reports.group-product-sales-agent'),
                'icon' => 'fas fa-user-friends',
            ],
            [
                'name' => 'Stock Balance Sheet',
                'description' => 'Compare current stock with the physical lorry count by agent and item group.',
                'route' => route('admin.reports.stock-balance-sheet'),
                'icon' => 'fas fa-clipboard-list',
            ],
        ];

        return view('admin.reports.index', compact('reports'));
    }

    public function stockBalanceSheet(Request $request, StockService $stockService)
    {
        $this->checkAccess();

        return view('admin.reports.stock-balance-sheet', $this->stockBalanceSheetData($request, $stockService) + [
            'groups' => $this->getItemGroups(),
        ]);
    }

    public function exportStockBalanceSheet(Request $request, StockService $stockService)
    {
        $this->checkAccess();

        $report = $this->stockBalanceSheetData($request, $stockService, requireAgent: true);

        return Excel::download(new StockBalanceSheetExport($report), 'stock-balance-sheet.xlsx');
    }

    public function exportStockBalanceSheetPdf(Request $request, StockService $stockService)
    {
        $this->checkAccess();

        $report = $this->stockBalanceSheetData($request, $stockService, requireAgent: true);
        $agentCode = $report['agent']->username ?: $report['agent']->name;
        $filename = 'stock_balance_sheet_' . preg_replace('/[^A-Za-z0-9_-]+/', '_', $agentCode) . '_' . now()->format('Ymd_His') . '.pdf';

        $pdf = new ReportPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->printedAt = $report['printedAt'];
        $pdf->SetCreator('KBS System');
        $pdf->SetAuthor(auth()->user()->name ?? 'System');
        $pdf->SetTitle('Stock Balance Sheet - ' . $agentCode);
        $pdf->SetMargins(7, 7, 7);
        $pdf->SetAutoPageBreak(false, 10);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->AddPage();

        $this->renderStockBalanceSheetPdfCells($pdf, $report);

        return response($pdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    private function renderStockBalanceSheetPdfCells(\TCPDF $pdf, array $report): void
    {
        $agentCode = $report['agent']->username ?: $report['agent']->name;
        $groupLabel = $report['group'] !== '' ? $report['group'] : 'All groups';
        $colW = [
            'code' => 25.0,
            'description' => 96.0,
            'group' => 25.0,
            'current' => 25.0,
            'lorry' => 25.0,
        ];
        $tableWidth = array_sum($colW);
        $pageBottom = $pdf->getPageHeight() - 11.0;

        $drawPageHeader = function () use ($pdf, $agentCode, $groupLabel, $colW, $tableWidth): void {
            $pdf->SetDrawColor(71, 85, 105);
            $pdf->SetLineWidth(0.2);

            $pdf->SetTextColor(30, 41, 59);
            $pdf->SetFont('helvetica', 'B', 11);
            $pdf->Cell($tableWidth / 2, 5.5, 'STOCK BALANCE SHEET - ' . $agentCode, 0, 0, 'L');
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell($tableWidth / 2, 5.5, 'Group: ' . $groupLabel . '   |   Date: ' . now()->format('d/m/Y'), 0, 1, 'R');
            $pdf->Ln(1.2);

            $pdf->SetFillColor(43, 138, 226);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFont('helvetica', 'B', 8.5);
            $pdf->Cell($colW['code'], 6.2, 'Item Code', 1, 0, 'L', true);
            $pdf->Cell($colW['description'], 6.2, 'Description', 1, 0, 'L', true);
            $pdf->Cell($colW['group'], 6.2, 'Group', 1, 0, 'L', true);
            $pdf->Cell($colW['current'], 6.2, 'Current Stock', 1, 0, 'C', true);
            $pdf->Cell($colW['lorry'], 6.2, 'Lorry Stock', 1, 1, 'C', true);

            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetFont('helvetica', 'B', 8);
        };

        $drawPageHeader();

        $rows = $report['rows'];
        if ($rows->isEmpty()) {
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->Cell($tableWidth, 6.5, 'No active items match this item group.', 1, 1, 'L');
            return;
        }

        $previousGroup = null;
        $sepHeight = 4.8;
        $baseRowHeight = 5.2;

        foreach ($rows as $row) {
            $description = (string) $row['description'];
            $descLines = max(1, (int) $pdf->getNumLines($description, $colW['description'] - 1.5));
            $rowHeight = max($baseRowHeight, ($descLines * 3.8) + 1.4);

            $needsSeparator = $previousGroup !== null && $row['group'] !== $previousGroup;

            if ($needsSeparator) {
                if ($pdf->GetY() + $sepHeight + $rowHeight > $pageBottom) {
                    $pdf->AddPage();
                    $drawPageHeader();
                } else {
                    $pdf->Cell($colW['code'], $sepHeight, '', 1, 0, 'L');
                    $pdf->Cell($colW['description'], $sepHeight, '', 1, 0, 'L');
                    $pdf->Cell($colW['group'], $sepHeight, '', 1, 0, 'L');
                    $pdf->Cell($colW['current'], $sepHeight, '', 1, 0, 'C');
                    $pdf->Cell($colW['lorry'], $sepHeight, '', 1, 1, 'C');
                }
            } elseif ($pdf->GetY() + $rowHeight > $pageBottom) {
                $pdf->AddPage();
                $drawPageHeader();
            }

            $stockFormatted = rtrim(rtrim(number_format((float) $row['current_stock'], 4), '0'), '.');
            $x = $pdf->GetX();
            $y = $pdf->GetY();

            $pdf->Cell($colW['code'], $rowHeight, (string) $row['code'], 1, 0, 'L', false, '', 1);
            $pdf->MultiCell($colW['description'], $rowHeight, $description, 1, 'L', false, 0, '', '', true, 0, false, true, $rowHeight, 'M');
            $pdf->SetXY($x + $colW['code'] + $colW['description'], $y);
            $pdf->Cell($colW['group'], $rowHeight, (string) $row['group'], 1, 0, 'L', false, '', 1);
            $pdf->Cell($colW['current'], $rowHeight, $stockFormatted, 1, 0, 'C', false, '', 1);
            $pdf->Cell($colW['lorry'], $rowHeight, '', 1, 1, 'C');

            $previousGroup = $row['group'];
        }
    }

    private function stockBalanceSheetData(Request $request, StockService $stockService, bool $requireAgent = false): array
    {
        $filters = $request->validate([
            'agent_no' => ($requireAgent ? 'required' : 'nullable') . '|string|max:255',
            'group' => 'nullable|string|max:255',
        ]);
        $selectedAgent = $filters['agent_no'] ?? '';
        $group = $filters['group'] ?? '';
        $agents = $this->getAgents();
        $agent = null;
        $rows = collect();

        if ($selectedAgent !== '') {
            $agent = $agents->firstWhere('username', $selectedAgent) ?? $agents->firstWhere('name', $selectedAgent);
            if (!$agent) {
                throw ValidationException::withMessages(['agent_no' => 'Select an available agent.']);
            }

            $stock = $stockService->getAgentStockSummaryKeyed($agent->name ?: $agent->username);
            $rows = Icitem::active()
                ->whereNotNull('GROUP')
                ->whereRaw("TRIM(`GROUP`) != ''")
                ->when($group !== '', fn ($query) => $query->where('GROUP', $group))
                ->orderBy('GROUP')
                ->orderBy('ITEMNO')
                ->get(['ITEMNO', 'DESP', 'GROUP'])
                ->map(fn ($item) => [
                    'code' => $item->ITEMNO,
                    'description' => $item->DESP ?? '',
                    'group' => $item->GROUP ?? '',
                    'current_stock' => $stockService->getStockFromKeyedSummary($stock, $item->ITEMNO)['available'],
                ]);
        }

        return [
            'agents' => $agents,
            'agent' => $agent,
            'group' => $group,
            'rows' => $rows,
            'printedAt' => now()->format('d/m/Y H:i:s') . ' MYT',
        ];
    }

    /**
     * Group Product Sales Report By Year (Preview)
     */
    public function groupProductSalesByYearReport(Request $request)
    {
        $this->checkAccess();

        $filters = $this->resolveYearMonthFilters($request);
        $filters['agent_no'] = $request->input('agent_no');
        $filters['product_search'] = trim((string) $request->input('product_search', ''));
        $filters['group'] = trim((string) $request->input('group', ''));

        $report = $this->buildGroupProductSalesByYearData($filters);
        $agents = $this->getAgents();
        $groups = $this->getItemGroups();

        return view('admin.reports.group-product-sales-year-report', array_merge($report, [
            'filters' => $filters,
            'agents' => $agents,
            'groups' => $groups,
        ]));
    }

    /**
     * Group Product Sales Report By Agent (Preview)
     */
    public function groupProductSalesByAgentReport(Request $request)
    {
        $this->checkAccess();

        $fromInput = trim((string) $request->input('from_date', ''));
        $toInput = trim((string) $request->input('to_date', ''));
        $hasPresetParam = $request->has('date_preset');
        $requestedPreset = trim((string) $request->input('date_preset', 'this_month'));

        // Backward compatibility: old links without date_preset but with explicit dates.
        if (!$hasPresetParam && ($fromInput !== '' || $toInput !== '')) {
            $fromDate = $fromInput !== '' ? $fromInput : null;
            $toDate = $toInput !== '' ? $toInput : null;
            $datePreset = 'custom';
        } elseif ($requestedPreset === 'all') {
            // No date filter
            $fromDate = null;
            $toDate = null;
            $datePreset = 'all';
        } elseif ($requestedPreset === 'custom') {
            $fromDate = $fromInput !== '' ? $fromInput : null;
            $toDate = $toInput !== '' ? $toInput : null;
            $datePreset = 'custom';
        } else {
            [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
                $requestedPreset,
                $request->input('from_date'),
                $request->input('to_date')
            );
        }

        $filters = [
            'date_preset' => $datePreset,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'agent_no' => trim((string) $request->input('agent_no', '')),
            'product_search' => trim((string) $request->input('product_search', '')),
            'group' => trim((string) $request->input('group', '')),
            'period_label' => $this->getAgentPeriodLabel($datePreset, $fromDate, $toDate),
        ];

        $report = $this->buildGroupProductSalesByAgentData($filters);
        $agents = $this->getAgents();
        $groups = $this->getItemGroups();

        return view('admin.reports.group-product-sales-agent-report', array_merge($report, [
            'filters' => $filters,
            'agents' => $agents,
            'groups' => $groups,
        ]));
    }

    /**
     * Group Product Sales Report By Year (PDF - Landscape)
     */
    public function exportGroupProductSalesByYearPdf(Request $request)
    {
        $this->checkAccess();

        $filters = $this->resolveYearMonthFilters($request);
        $filters['agent_no'] = $request->input('agent_no');
        $filters['product_search'] = trim((string) $request->input('product_search', ''));
        $filters['group'] = trim((string) $request->input('group', ''));

        $report = $this->buildGroupProductSalesByYearData($filters);

        $printedAt = now()->format('Y-m-d H:i:s');
        $filename = 'group_product_sales_by_year_' . ($filters['period_key'] ?? $filters['year']) . '_' . now()->format('Ymd_His') . '.pdf';
        $pdf = new ReportPDF('L', 'mm', 'A1', true, 'UTF-8', false);
        $pdf->printedAt = $printedAt;
        $pdf->SetCreator('KBS System');
        $pdf->SetAuthor(auth()->user()->name ?? 'System');
        $pdf->SetTitle('Group Product Sales Report By Year');
        $pdf->SetMargins(4, 4, 4);
        $pdf->SetAutoPageBreak(true, 9);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->AddPage();
        $this->renderGroupProductSalesByYearPdfCells($pdf, $report, $filters);

        return response($pdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Group Product Sales Report By Year (Excel)
     */
    public function exportGroupProductSalesByYearExcel(Request $request)
    {
        $this->checkAccess();

        $filters = $this->resolveYearMonthFilters($request);
        $filters['agent_no'] = $request->input('agent_no');
        $filters['product_search'] = trim((string) $request->input('product_search', ''));
        $filters['group'] = trim((string) $request->input('group', ''));

        $report = $this->buildGroupProductSalesByYearData($filters);
        $filename = 'group_product_sales_by_year_' . ($filters['period_key'] ?? $filters['year']) . '_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new GroupProductSalesByYearExport(array_merge($report, ['filters' => $filters])), $filename);
    }

    /**
     * Group Product Sales Report By Agent (PDF - Portrait)
     */
    public function exportGroupProductSalesByAgentPdf(Request $request)
    {
        $this->checkAccess();

        [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
            $request->input('date_preset', 'this_month'),
            $request->input('from_date'),
            $request->input('to_date')
        );

        $filters = [
            'date_preset' => $datePreset,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'agent_no' => trim((string) $request->input('agent_no', '')),
            'product_search' => trim((string) $request->input('product_search', '')),
            'group' => trim((string) $request->input('group', '')),
            'period_label' => $this->getAgentPeriodLabel($datePreset, $fromDate, $toDate),
        ];

        $report = $this->buildGroupProductSalesByAgentData($filters);

        $printedAt = now()->format('Y-m-d H:i:s');
        $filename = 'group_product_sales_by_agent_' . now()->format('Ymd_His') . '.pdf';
        $pdf = new ReportPDF('P', 'mm', 'A3', true, 'UTF-8', false);
        $pdf->printedAt = $printedAt;
        $pdf->SetCreator('KBS System');
        $pdf->SetAuthor(auth()->user()->name ?? 'System');
        $pdf->SetTitle('Group Product Sales Report By Agent');
        $pdf->SetMargins(8, 4, 8);
        $pdf->SetAutoPageBreak(true, 9);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->AddPage();
        $this->renderGroupProductSalesByAgentPdfCells($pdf, $report, $filters);

        return response($pdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Group Product Sales Report By Agent (Excel)
     */
    public function exportGroupProductSalesByAgentExcel(Request $request)
    {
        $this->checkAccess();

        [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
            $request->input('date_preset', 'this_month'),
            $request->input('from_date'),
            $request->input('to_date')
        );

        $filters = [
            'date_preset' => $datePreset,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'agent_no' => trim((string) $request->input('agent_no', '')),
            'product_search' => trim((string) $request->input('product_search', '')),
            'group' => trim((string) $request->input('group', '')),
            'period_label' => $this->getAgentPeriodLabel($datePreset, $fromDate, $toDate),
        ];

        $report = $this->buildGroupProductSalesByAgentData($filters);
        $filename = 'group_product_sales_by_agent_' . now()->format('Ymd_His') . '.xlsx';

        return Excel::download(new GroupProductSalesByAgentExport(array_merge($report, ['filters' => $filters])), $filename);
    }

    /**
     * Sales Report - Display orders where type='INV' OR type='CN'
     */
    public function salesReport(Request $request)
    {
        $this->checkAccess();

        [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
            $request->input('date_preset', 'this_month'),
            $request->input('from_date'),
            $request->input('to_date')
        );
        $customerId = $request->input('customer_id');
        $agentNo = $request->input('agent_no');
        $customerSearch = $request->input('customer_search');

        $query = Order::whereIn('type', ['INV', 'CN', 'CN2']);

        // Apply date filter only if provided
        if ($fromDate && $toDate) {
            // Ensure dates include full time range for database query
            $fromDateTime = $fromDate;
            $toDateTime = $toDate;
            if (strlen($fromDate) == 10) {
                $fromDateTime = $fromDate . ' 00:00:00';
            }
            if (strlen($toDate) == 10) {
                $toDateTime = $toDate . ' 23:59:59';
            }
            $query->whereBetween('order_date', [$fromDateTime, $toDateTime]);
        }

        // Filter by customer_id
        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        // Filter by agent_no
        if ($agentNo) {
            $query->where('agent_no', $agentNo);
        }

        // Filter by customer search
        if ($customerSearch) {
            $query->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customer_name', 'like', "%{$customerSearch}%");
            });
        }

        $orders = $query->with('customer')->orderBy('order_date', 'desc')->get();

        // Fetch receipts with same filters
        $receiptQuery = Receipt::whereNull('deleted_at');

        // Apply date filter only if provided
        if ($fromDate && $toDate) {
            $receiptCalcFromDate = $fromDate;
            $receiptCalcToDate = $toDate;
            if (strlen($receiptCalcFromDate) == 10) {
                $receiptCalcFromDate .= ' 00:00:00';
            }
            if (strlen($receiptCalcToDate) == 10) {
                $receiptCalcToDate .= ' 23:59:59';
            }
            $receiptQuery->whereBetween('receipt_date', [$receiptCalcFromDate, $receiptCalcToDate]);
        }

        // Filter by customer_id
        if ($customerId) {
            $receiptQuery->where('customer_id', $customerId);
        }

        // Filter by agent_no (through customer)
        if ($agentNo) {
            $receiptQuery->whereHas('customer', function ($q) use ($agentNo) {
                $q->where('agent_no', $agentNo);
            });
        }

        // Filter by customer search
        if ($customerSearch) {
            $receiptQuery->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customer_name', 'like', "%{$customerSearch}%");
            });
        }

        $receipts = $receiptQuery->with('customer')->orderBy('receipt_date', 'desc')->get();

        // Calculate summary totals
        // Prepare date variables for calculations
        $calcFromDate = $fromDate;
        $calcToDate = $toDate;
        if ($calcFromDate && $calcToDate) {
            if (strlen($calcFromDate) == 10) {
                $calcFromDate .= ' 00:00:00';
            }
            if (strlen($calcToDate) == 10) {
                $calcToDate .= ' 23:59:59';
            }
        }

        // CA Sales = INV orders with customer_type 'Cash' or 'Cash Sales'
        $caSales = Order::whereIn('type', ['INV'])
            ->join('customers', 'orders.customer_id', '=', 'customers.id')
            ->where(function ($q) {
                $q->whereIn('customers.customer_type', ['Cash', 'Cash Sales', 'CASH']);
            });

        // Apply same filters as main query
        if ($calcFromDate && $calcToDate) {
            $caSales->whereBetween('orders.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $caSales->where('orders.customer_id', $customerId);
        }
        if ($agentNo) {
            $caSales->where('orders.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $caSales->where(function ($q) use ($customerSearch) {
                $q->where('customers.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.name', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.company_name', 'like', "%{$customerSearch}%");
            });
        }
        $caSalesTotal = $caSales->sum('orders.net_amount') ?? 0;

        // CR Sales = INV orders with customer_type 'CREDITOR' or 'Creditor'
        $crSales = Order::whereIn('type', ['INV'])
            ->join('customers', 'orders.customer_id', '=', 'customers.id')
            ->where(function ($q) {
                $q->whereIn('customers.customer_type', ['CREDITOR', 'Creditor']);
            });

        // Apply same filters as main query
        if ($calcFromDate && $calcToDate) {
            $crSales->whereBetween('orders.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $crSales->where('orders.customer_id', $customerId);
        }
        if ($agentNo) {
            $crSales->where('orders.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $crSales->where(function ($q) use ($customerSearch) {
                $q->where('customers.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.name', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.company_name', 'like', "%{$customerSearch}%");
            });
        }
        $crSalesTotal = $crSales->sum('orders.net_amount') ?? 0;

        // Return = CN & CN2 orders (all CN/CN2 orders are returns)
        $returns = OrderItem::leftJoin('orders', 'order_items.reference_no', '=', 'orders.reference_no');
        $returns->whereIn('type', ['CN', 'CN2']);

        // Apply same filters as main query
        if ($calcFromDate && $calcToDate) {
            $returns->whereBetween('order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $returns->where('customer_id', $customerId);
        }
        if ($agentNo) {
            $returns->where('agent_no', $agentNo);
        }
        if ($customerSearch) {
            $returns->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customer_name', 'like', "%{$customerSearch}%");
            });
        }
        $returns->SelectRaw('
            SUM(IF(trade_return_is_good = 1 AND COALESCE(is_free_good, 0) = 0, amount, 0)) as return_good,
            SUM(IF(trade_return_is_good = 0 AND COALESCE(is_free_good, 0) = 0, amount, 0)) as return_bad,
            SUM(IF(trade_return_is_good = 1 AND COALESCE(is_free_good, 0) = 0, 1, 0)) as return_good_count,
            SUM(IF(trade_return_is_good = 0 AND COALESCE(is_free_good, 0) = 0, 1, 0)) as return_bad_count,
            SUM(IF(COALESCE(is_free_good, 0) = 0, amount, 0)) as total_amount
        ');
        $returns = $returns->first();

        $returnsTotal = $returns->total_amount ?? 0;
        $returnsGood = $returns->return_good ?? 0;
        $returnsBad = $returns->return_bad ?? 0;

        // Calculate totals
        $totalSales = $caSalesTotal + $crSalesTotal;
        $nettSales = $totalSales - $returnsTotal;

        // Calculate receipt collections by payment type
        $receiptCalcFromDate = $fromDate;
        $receiptCalcToDate = $toDate;
        if ($receiptCalcFromDate && $receiptCalcToDate) {
            if (strlen($receiptCalcFromDate) == 10) {
                $receiptCalcFromDate .= ' 00:00:00';
            }
            if (strlen($receiptCalcToDate) == 10) {
                $receiptCalcToDate .= ' 23:59:59';
            }
        }

        // Helper function to build receipt query with filters
        $buildReceiptQuery = function () use ($receiptCalcFromDate, $receiptCalcToDate, $customerId, $agentNo, $customerSearch) {
            $query = Receipt::whereNull('deleted_at');

            if ($receiptCalcFromDate && $receiptCalcToDate) {
                $query->whereBetween('receipt_date', [$receiptCalcFromDate, $receiptCalcToDate]);
            }
            if ($customerId) {
                $query->where('customer_id', $customerId);
            }
            if ($agentNo) {
                $query->whereHas('customer', function ($q) use ($agentNo) {
                    $q->where('agent_no', $agentNo);
                });
            }
            if ($customerSearch) {
                $query->where(function ($q) use ($customerSearch) {
                    $q->where('customer_code', 'like', "%{$customerSearch}%")
                        ->orWhere('customer_name', 'like', "%{$customerSearch}%");
                });
            }

            return $query;
        };

        // Get collections by payment type
        $cashCollection = $buildReceiptQuery()->where('payment_type', 'CASH')->sum('paid_amount') ?? 0;
        $ewalletCollection = $buildReceiptQuery()->where('payment_type', 'E-WALLET')->sum('paid_amount') ?? 0;
        $onlineTransferCollection = $buildReceiptQuery()->where('payment_type', 'ONLINE TRANSFER')->sum('paid_amount') ?? 0;
        $cardCollection = $buildReceiptQuery()->where('payment_type', 'CARD')->sum('paid_amount') ?? 0;
        $chequeCollection = $buildReceiptQuery()->where('payment_type', 'CHEQUE')->sum('paid_amount') ?? 0;
        $pdChequeCollection = $buildReceiptQuery()->where('payment_type', 'PD CHEQUE')->sum('paid_amount') ?? 0;

        $totalCollectionByPaymentType = $cashCollection + $ewalletCollection + $onlineTransferCollection + $cardCollection + $chequeCollection + $pdChequeCollection;

        // --- Collections by Customer Type (for verification) ---
        // This matches the API/mobile app calculation logic

        // CA Collection: All receipts from Cash customers (regardless of payment type)
        $caCollectionQuery = Receipt::whereNull('deleted_at')
            ->join('customers', 'receipts.customer_id', '=', 'customers.id')
            ->whereIn('customers.customer_type', ['Cash', 'CASH']);

        if ($receiptCalcFromDate && $receiptCalcToDate) {
            $caCollectionQuery->whereBetween('receipts.receipt_date', [$receiptCalcFromDate, $receiptCalcToDate]);
        }
        if ($customerId) {
            $caCollectionQuery->where('receipts.customer_id', $customerId);
        }
        if ($agentNo) {
            $caCollectionQuery->where('customers.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $caCollectionQuery->where(function ($q) use ($customerSearch) {
                $q->where('customers.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.name', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.company_name', 'like', "%{$customerSearch}%");
            });
        }
        $caCollection = $caCollectionQuery->sum('receipts.paid_amount') ?? 0;

        // Negative CASH invoices: linked CN/CN2 total exceeds invoice net amount
        $cnTotalsSubQuery = Order::from('orders as cn')
            ->select('cn.credit_invoice_no', DB::raw('SUM(cn.net_amount) as total_cn_amount'))
            ->whereIn('cn.type', ['CN', 'CN2'])
            ->groupBy('cn.credit_invoice_no');

        $negativeCashOrderQuery = Order::from('orders as inv')
            ->join('customers', 'inv.customer_id', '=', 'customers.id')
            ->leftJoinSub($cnTotalsSubQuery, 'cn_totals', function ($join) {
                $join->on('inv.reference_no', '=', 'cn_totals.credit_invoice_no');
            })
            ->where('inv.type', 'INV')
            ->where('inv.net_amount', '>', 0)
            ->whereIn('customers.customer_type', ['Cash', 'CASH']);

        if ($calcFromDate && $calcToDate) {
            $negativeCashOrderQuery->whereBetween('inv.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $negativeCashOrderQuery->where('inv.customer_id', $customerId);
        }
        if ($agentNo) {
            $negativeCashOrderQuery->where('inv.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $negativeCashOrderQuery->where(function ($q) use ($customerSearch) {
                $q->where('customers.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.name', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.company_name', 'like', "%{$customerSearch}%");
            });
        }

        $totalNegativeCashOrder = $negativeCashOrderQuery
            ->selectRaw('SUM(CASE WHEN (COALESCE(inv.net_amount, 0) - COALESCE(cn_totals.total_cn_amount, 0)) < 0 THEN ABS(COALESCE(inv.net_amount, 0) - COALESCE(cn_totals.total_cn_amount, 0)) ELSE 0 END) as total_negative_cash_order')
            ->value('total_negative_cash_order') ?? 0;

        // CR Collection: All receipts from CREDITOR customers (regardless of payment type)
        $crCollectionQuery = Receipt::whereNull('deleted_at')
            ->join('customers', 'receipts.customer_id', '=', 'customers.id')
            ->whereIn('customers.customer_type', ['CREDITOR', 'Creditor']);

        if ($receiptCalcFromDate && $receiptCalcToDate) {
            $crCollectionQuery->whereBetween('receipts.receipt_date', [$receiptCalcFromDate, $receiptCalcToDate]);
        }
        if ($customerId) {
            $crCollectionQuery->where('receipts.customer_id', $customerId);
        }
        if ($agentNo) {
            $crCollectionQuery->where('customers.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $crCollectionQuery->where(function ($q) use ($customerSearch) {
                $q->where('customers.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.name', 'like', "%{$customerSearch}%")
                    ->orWhere('customers.company_name', 'like', "%{$customerSearch}%");
            });
        }
        $crCollection = $crCollectionQuery->sum('receipts.paid_amount') ?? 0;

        $BusinessReportService = new BusinessReportService();
        $returnsInfo = $BusinessReportService->getTradeReturns([
            'from_date' => $calcFromDate,
            'to_date' => $calcToDate,
            'agent_no' => $agentNo,
            'customer_id' => $customerId,
            'customer_search' => $customerSearch,
        ]);

        $caReturns = $returnsInfo['Cash_withoutInv'] + $returnsInfo['Cash_withInv'];
        $caReturnWithoutInv = $returnsInfo['Cash_withoutInv'];
        $crReturns = 0; // CUSTOMER SAID CR NO NEED RETURN FOR COLLECTION DEDUCTION

        // Calculate nett collections (matching API logic)
        // Receipts (paid_amount) already reflect net collected cash for linked returns (Cash_withInv).
        // Only standalone cash returns without invoice (Cash_withoutInv) need to be deducted from CA collection.
        $caCollectionNett = $caCollection - $caReturnWithoutInv - $totalNegativeCashOrder;
        $crCollectionNett = $crCollection - $crReturns;
        $totalCollectionByCustomerType = $caCollectionNett + $crCollectionNett;

        // Account Balance = Nett Sales - Total Collection (by customer type)
        $accountBalance = $nettSales - $totalCollectionByCustomerType;

        // Discount breakdown (order-level + item-level) by order
        $discountRowsQuery = DB::table('orders as o')
            ->leftJoin('order_items as oi', 'o.reference_no', '=', 'oi.reference_no')
            ->whereIn('o.type', ['INV', 'CN']);

        if ($calcFromDate && $calcToDate) {
            $discountRowsQuery->whereBetween('o.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $discountRowsQuery->where('o.customer_id', $customerId);
        }
        if ($agentNo) {
            $discountRowsQuery->where('o.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $discountRowsQuery->where(function ($q) use ($customerSearch) {
                $q->where('o.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('o.customer_name', 'like', "%{$customerSearch}%");
            });
        }

        $discountRows = $discountRowsQuery
            ->selectRaw("
                o.reference_no,
                o.order_date,
                o.type,
                o.customer_code,
                o.customer_name,
                COALESCE(NULLIF(TRIM(o.agent_no), ''), 'N/A') as agent_no,
                COALESCE(o.discount, 0) as order_discount,
                SUM(COALESCE(oi.discount, 0)) as item_discount,
                (COALESCE(o.discount, 0) + SUM(COALESCE(oi.discount, 0))) as total_discount
            ")
            ->groupBy(
                'o.reference_no',
                'o.order_date',
                'o.type',
                'o.customer_code',
                'o.customer_name',
                'o.agent_no',
                'o.discount'
            )
            ->orderByDesc('o.order_date')
            ->get();

        $orderLevelDiscountTotal = (float) $discountRows->sum('order_discount');
        $itemLevelDiscountTotal = (float) $discountRows->sum('item_discount');
        $discountGrandTotal = (float) $discountRows->sum('total_discount');

        // Comparable metric for Group Product Sales Year "Month Discount (RM)"
        // That report uses item-level discount from INV orders only.
        $itemLevelInvDiscountQuery = DB::table('orders as o')
            ->join('order_items as oi', 'o.reference_no', '=', 'oi.reference_no')
            ->where('o.type', 'INV');

        if ($calcFromDate && $calcToDate) {
            $itemLevelInvDiscountQuery->whereBetween('o.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $itemLevelInvDiscountQuery->where('o.customer_id', $customerId);
        }
        if ($agentNo) {
            $itemLevelInvDiscountQuery->where('o.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $itemLevelInvDiscountQuery->where(function ($q) use ($customerSearch) {
                $q->where('o.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('o.customer_name', 'like', "%{$customerSearch}%");
            });
        }
        $itemLevelInvDiscountTotal = (float) ($itemLevelInvDiscountQuery->sum(DB::raw('COALESCE(oi.discount, 0)')) ?? 0);

        $itemLevelCnDiscountQuery = DB::table('orders as o')
            ->join('order_items as oi', 'o.reference_no', '=', 'oi.reference_no')
            ->where('o.type', 'CN');

        if ($calcFromDate && $calcToDate) {
            $itemLevelCnDiscountQuery->whereBetween('o.order_date', [$calcFromDate, $calcToDate]);
        }
        if ($customerId) {
            $itemLevelCnDiscountQuery->where('o.customer_id', $customerId);
        }
        if ($agentNo) {
            $itemLevelCnDiscountQuery->where('o.agent_no', $agentNo);
        }
        if ($customerSearch) {
            $itemLevelCnDiscountQuery->where(function ($q) use ($customerSearch) {
                $q->where('o.customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('o.customer_name', 'like', "%{$customerSearch}%");
            });
        }
        $itemLevelCnDiscountTotal = (float) ($itemLevelCnDiscountQuery->sum(DB::raw('COALESCE(oi.discount, 0)')) ?? 0);

        // Get agents for filter dropdown
        $agents = $this->getAgents();
        request()->flash();

        return view('admin.reports.sales-report', compact(
            'orders',
            'receipts',
            'fromDate',
            'toDate',
            'datePreset',
            'customerId',
            'agentNo',
            'customerSearch',
            'agents',
            'caSalesTotal',
            'crSalesTotal',
            'returnsTotal',
            'returnsGood',
            'returnsBad',
            'totalSales',
            'nettSales',
            'cashCollection',
            'ewalletCollection',
            'onlineTransferCollection',
            'cardCollection',
            'chequeCollection',
            'pdChequeCollection',
            'totalCollectionByPaymentType',
            'caCollection',
            'crCollection',
            'caReturns',
            'caReturnWithoutInv',
            'crReturns',
            'totalNegativeCashOrder',
            'caCollectionNett',
            'crCollectionNett',
            'totalCollectionByCustomerType',
            'accountBalance',
            'returnsInfo',
            'discountRows',
            'orderLevelDiscountTotal',
            'itemLevelDiscountTotal',
            'discountGrandTotal',
            'itemLevelInvDiscountTotal',
            'itemLevelCnDiscountTotal'
        ));
    }

    /**
     * Item Sales Report - Single product sales and returns
     */
    public function itemSalesReport(Request $request)
    {
        $this->checkAccess();

        [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
            $request->input('date_preset', 'this_month'),
            $request->input('from_date'),
            $request->input('to_date')
        );

        $productNo = trim((string) $request->input('product_no', ''));
        $agentNo = trim((string) $request->input('agent_no', ''));
        $sortBy = trim((string) $request->input('sort_by', 'product_no'));
        $sortDir = strtolower(trim((string) $request->input('sort_dir', 'asc'))) === 'desc' ? 'desc' : 'asc';
        $agents = $this->getAgents();

        $selectedProduct = null;
        if ($productNo !== '') {
            $selectedProduct = DB::table('icitem as i')
                ->selectRaw("
                    i.ITEMNO as item_code,
                    COALESCE(NULLIF(i.DESP, ''), i.ITEMNO) as item_description,
                    COALESCE(i.`GROUP`, '') as item_group
                ")
                ->where('i.ITEMNO', $productNo)
                ->first();
        }

        $fromDateTime = strlen($fromDate) === 10 ? $fromDate . ' 00:00:00' : $fromDate;
        $toDateTime = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;

        $query = DB::table('order_items as oi')
            ->join('orders as o', 'o.reference_no', '=', 'oi.reference_no')
            ->leftJoin('icitem as i', function ($join) {
                $join->whereRaw('i.ITEMNO COLLATE utf8mb4_unicode_ci = oi.product_no COLLATE utf8mb4_unicode_ci');
            })
            ->whereIn('o.type', ['INV', 'CN'])
            ->where(function ($q) {
                $q->where('o.type', 'INV')
                    ->orWhere(function ($q2) {
                        $q2->where('o.type', 'CN')
                            ->where('o.created_at', '>', '2025-12-14 23:59:59');
                    });
            })
            ->whereBetween('o.order_date', [$fromDateTime, $toDateTime]);

        if ($productNo !== '') {
            $query->whereRaw(
                'oi.product_no COLLATE utf8mb4_unicode_ci = CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci',
                [$productNo]
            );
        }

        if ($agentNo !== '') {
            $query->where('o.agent_no', $agentNo);
        }

        $rows = $query
            ->selectRaw("
                oi.product_no as product_no,
                COALESCE(NULLIF(i.DESP COLLATE utf8mb4_unicode_ci, ''), NULLIF(oi.product_name, ''), oi.product_no) as product_description,
                SUM(IF(o.type = 'INV', COALESCE(oi.quantity, 0), 0)) as inv_qty,
                SUM(IF(o.type = 'CN', COALESCE(oi.quantity, 0), 0)) as cn_qty,
                SUM(IF(o.type = 'INV' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0)) as inv_amount,
                SUM(IF(o.type = 'CN' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0)) as cn_amount,
                SUM(COALESCE(oi.discount, 0)) as discount_total
            ")
            ->groupBy('oi.product_no')
            ->groupByRaw("COALESCE(NULLIF(i.DESP COLLATE utf8mb4_unicode_ci, ''), NULLIF(oi.product_name, ''), oi.product_no)");

        $allowedSort = [
            'product_no',
            'product_description',
            'inv_qty',
            'cn_qty',
            'net_qty',
            'inv_amount',
            'cn_amount',
            'discount_total',
            'net_amount',
        ];
        if (!in_array($sortBy, $allowedSort, true)) {
            $sortBy = 'product_no';
        }

        switch ($sortBy) {
            case 'product_description':
                $rows->orderByRaw("COALESCE(NULLIF(i.DESP COLLATE utf8mb4_unicode_ci, ''), NULLIF(oi.product_name, ''), oi.product_no) {$sortDir}");
                break;
            case 'inv_qty':
                $rows->orderByRaw("SUM(IF(o.type = 'INV', COALESCE(oi.quantity, 0), 0)) {$sortDir}");
                break;
            case 'cn_qty':
                $rows->orderByRaw("SUM(IF(o.type = 'CN', COALESCE(oi.quantity, 0), 0)) {$sortDir}");
                break;
            case 'net_qty':
                $rows->orderByRaw("(SUM(IF(o.type = 'INV', COALESCE(oi.quantity, 0), 0)) - SUM(IF(o.type = 'CN', COALESCE(oi.quantity, 0), 0))) {$sortDir}");
                break;
            case 'inv_amount':
                $rows->orderByRaw("SUM(IF(o.type = 'INV' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0)) {$sortDir}");
                break;
            case 'cn_amount':
                $rows->orderByRaw("SUM(IF(o.type = 'CN' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0)) {$sortDir}");
                break;
            case 'discount_total':
                $rows->orderByRaw("SUM(COALESCE(oi.discount, 0)) {$sortDir}");
                break;
            case 'net_amount':
                $rows->orderByRaw("(SUM(IF(o.type = 'INV' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0)) - SUM(IF(o.type = 'CN' AND COALESCE(oi.is_free_good, 0) = 0, COALESCE(oi.amount, 0), 0))) {$sortDir}");
                break;
            case 'product_no':
            default:
                $rows->orderBy("oi.product_no", $sortDir);
                break;
        }

        $rows = $rows->get();

        $invQty = (float) $rows->sum('inv_qty');
        $cnQty = (float) $rows->sum('cn_qty');
        $invAmount = (float) $rows->sum('inv_amount');
        $cnAmount = (float) $rows->sum('cn_amount');
        $discountTotal = (float) $rows->sum('discount_total');

        $summary = [
            'inv_qty' => $invQty,
            'cn_qty' => $cnQty,
            'net_qty' => $invQty - $cnQty,
            'inv_amount' => $invAmount,
            'cn_amount' => $cnAmount,
            'net_amount' => $invAmount - $cnAmount,
            'discount_total' => $discountTotal,
        ];

        return view('admin.reports.item-sales-report', compact(
            'rows',
            'summary',
            'fromDate',
            'toDate',
            'datePreset',
            'productNo',
            'selectedProduct',
            'agentNo',
            'agents',
            'sortBy',
            'sortDir'
        ));
    }

    /**
     * Transaction Report - Display all orders (all types)
     */
    public function transactionReport(Request $request)
    {
        $this->checkAccess();

        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');
        $customerId = $request->input('customer_id');
        $agentNo = $request->input('agent_no');
        $customerSearch = $request->input('customer_search');
        $type = $request->input('type'); // Optional type filter

        $query = Order::query();

        // Apply date filter only if provided
        if ($fromDate && $toDate) {
            // Ensure dates include full time range
            $fromDateTime = $fromDate;
            $toDateTime = $toDate;
            if (strlen($fromDateTime) == 10) {
                $fromDateTime .= ' 00:00:00';
            }
            if (strlen($toDateTime) == 10) {
                $toDateTime .= ' 23:59:59';
            }
            $query->whereBetween('order_date', [$fromDateTime, $toDateTime]);
        }

        // Filter by type if provided
        if ($type) {
            $query->where('type', $type);
        }

        // Filter by customer_id
        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        // Filter by agent_no
        if ($agentNo) {
            $query->where('agent_no', $agentNo);
        }

        // Filter by customer search
        if ($customerSearch) {
            $query->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customer_name', 'like', "%{$customerSearch}%");
            });
        }

        $orders = $query->with('customer')->orderBy('order_date', 'desc')->get();

        // Get agents for filter dropdown
        $agents = $this->getAgents();

        return view('admin.reports.transaction-report', compact('orders', 'fromDate', 'toDate', 'customerId', 'agentNo', 'customerSearch', 'type', 'agents'));
    }

    /**
     * Customer Report - Display all customers
     */
    public function customerReport(Request $request)
    {
        $this->checkAccess();

        $customerSearch = $request->input('customer_search');
        $customerType = $request->input('customer_type');
        $territoryId = $request->input('territory_id');
        $agentNo = $request->input('agent_no');

        $query = Customer::query();

        // Filter by customer search (supports wildcards: * = any, ? = single)
        if ($customerSearch) {
            $pattern = trim($customerSearch);
            $pattern = str_replace(['*', '?'], ['%', '_'], $pattern);
            if (strpos($pattern, '%') === false && strpos($pattern, '_') === false) {
                $pattern = '%' . $pattern . '%';
            }
            $query->where(function ($q) use ($pattern) {
                $q->where('customer_code', 'like', $pattern)
                    ->orWhere('name', 'like', $pattern)
                    ->orWhere('company_name', 'like', $pattern);
            });
        }

        // Filter by customer type
        if ($customerType) {
            $query->where('customer_type', $customerType);
        }

        // Filter by territory (territory is stored as area code string)
        if ($territoryId) {
            $territory = \App\Models\Territory::find($territoryId);
            if ($territory) {
                $query->where('territory', $territory->area);
            }
        }

        // Filter by agent_no
        if ($agentNo) {
            $query->where('agent_no', $agentNo);
        }

        $customers = $query->orderBy('customer_code', 'asc')->get();

        // Get agents for filter dropdown
        $agents = $this->getAgents();

        return view('admin.reports.customer-report', compact('customers', 'customerSearch', 'customerType', 'territoryId', 'agentNo', 'agents'));
    }

    /**
     * Update modification date (updated_at) for selected customers to trigger sync.
     */
    public function updateCustomerModificationDate(Request $request)
    {
        $this->checkAccess();

        $customerIds = $request->input('customer_ids', []);

        if (empty($customerIds)) {
            return response()->json([
                'success' => false,
                'message' => 'No customers selected.'
            ], 400);
        }

        try {
            $updatedCustomers = Customer::whereIn('id', $customerIds)
                ->update(['updated_at' => now()]);

            return response()->json([
                'success' => true,
                'message' => "Successfully updated modification date for {$updatedCustomers} customer(s).",
                'updated_customers' => $updatedCustomers,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error updating customers: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Receipt Report - Display all receipts
     */
    public function receiptReport(Request $request)
    {
        $this->checkAccess();

        $fromDateTime = $request->input('from_date');
        $toDateTime = $request->input('to_date');
        $fromDate = $fromDateTime;
        $toDate = $toDateTime;
        $customerId = $request->input('customer_id');
        $agentNo = $request->input('agent_no');
        $customerSearch = $request->input('customer_search');
        $paymentType = $request->input('payment_type');
        $customerType = $request->input('customer_type');

        $query = Receipt::whereNull('deleted_at');

        // Apply date filter only if provided
        if ($fromDateTime && $toDateTime) {
            // Ensure dates include full time range
            $fromDateForQuery = $fromDateTime;
            $toDateForQuery = $toDateTime;
            if (strlen($fromDateForQuery) == 10) {
                $fromDateForQuery .= ' 00:00:00';
            }
            if (strlen($toDateForQuery) == 10) {
                $toDateForQuery .= ' 23:59:59';
            }
            $query->whereBetween('receipt_date', [$fromDateForQuery, $toDateForQuery]);
        }

        // Filter by customer_id
        if ($customerId) {
            $query->where('customer_id', $customerId);
        }

        // Filter by payment type (from receipts table, not customer)
        if ($paymentType) {
            $query->where('payment_type', $paymentType);
        }

        // Filter by customer type (through customer)
        if ($customerType) {
            $query->whereHas('customer', function ($q) use ($customerType) {
                if ($customerType === 'Cash') {
                    $q->whereIn('customer_type', ['Cash', 'CASH']);
                } elseif ($customerType === 'CREDITOR') {
                    $q->whereIn('customer_type', ['CREDITOR', 'Creditor']);
                } elseif ($customerType === 'Cash Sales') {
                    $q->whereIn('customer_type', ['Cash Sales', 'CASH SALES']);
                } else {
                    $q->where('customer_type', $customerType);
                }
            });
        }

        // Filter by agent_no (through customer)
        if ($agentNo) {
            $query->whereHas('customer', function ($q) use ($agentNo) {
                $q->where('agent_no', $agentNo);
            });
        }

        // Filter by customer search
        if ($customerSearch) {
            $query->whereHas('customer', function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('name', 'like', "%{$customerSearch}%")
                    ->orWhere('company_name', 'like', "%{$customerSearch}%");
            });
        }

        // Get receipts with customer relationship - payment_type comes from receipts table
        $receipts = $query->with('customer')->orderBy('receipt_date', 'desc')->get();

        // Get agents for filter dropdown
        $agents = $this->getAgents();

        return view('admin.reports.receipt-report', compact('receipts', 'fromDate', 'toDate', 'customerId', 'agentNo', 'customerSearch', 'paymentType', 'customerType', 'agents'));
    }

    /**
     * CN2 Credit Note Report - Display all manual credit notes
     */
    public function creditNoteReport(Request $request)
    {
        $this->checkAccess();

        $fromDateTime = $request->input('from_date');
        $toDateTime = $request->input('to_date');
        $fromDate = $fromDateTime;
        $toDate = $toDateTime;
        $agentNo = $request->input('agent_no');
        $customerSearch = $request->input('customer_search');
        $status = $request->input('status');

        $query = Order::where('type', 'CN2');

        // Apply date filter only if provided
        if ($fromDateTime && $toDateTime) {
            $fromDateForQuery = $fromDateTime;
            $toDateForQuery = $toDateTime;
            if (strlen($fromDateForQuery) == 10) {
                $fromDateForQuery .= ' 00:00:00';
            }
            if (strlen($toDateForQuery) == 10) {
                $toDateForQuery .= ' 23:59:59';
            }
            $query->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery]);
        }

        // Filter by agent_no
        if ($agentNo) {
            $query->where('agent_no', $agentNo);
        }

        // Filter by status
        if ($status) {
            $query->where('status', $status);
        }

        // Filter by customer search
        if ($customerSearch) {
            $query->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('customer_name', 'like', "%{$customerSearch}%");
            });
        }

        $creditNotes = $query->with('customer')->orderBy('order_date', 'desc')->get();

        // Get agents for filter dropdown
        $agents = $this->getAgents();

        return view('admin.reports.credit-note-report', compact('creditNotes', 'fromDate', 'toDate', 'agentNo', 'customerSearch', 'status', 'agents'));
    }

    /**
     * Customer Balance Report - Receipts - (INV + CN) = Outstanding Balance
     */
    public function customerBalanceReport(Request $request)
    {
        $this->checkAccess();

        $fromDate = $request->input('from_date'); // Optional
        $toDate = $request->input('to_date'); // Optional
        $customerId = $request->input('customer_id');
        $agentNo = $request->input('agent_no');
        $customerSearch = $request->input('customer_search');

        // Set default dates if not provided
        if (!$fromDate) {
            $fromDate = date('Y-01-01');
        }
        if (!$toDate) {
            $toDate = date('Y-m-d');
        }

        // Ensure dates include full time range for queries
        $fromDateForQuery = $fromDate;
        $toDateForQuery = $toDate;
        if (strlen($fromDateForQuery) == 10) {
            $fromDateForQuery .= ' 00:00:00';
        }
        if (strlen($toDateForQuery) == 10) {
            $toDateForQuery .= ' 23:59:59';
        }

        // Get all customers (or filtered)
        $customerQuery = Customer::query();

        if ($customerId) {
            $customerQuery->where('id', $customerId);
        }

        if ($customerSearch) {
            $customerQuery->where(function ($q) use ($customerSearch) {
                $q->where('customer_code', 'like', "%{$customerSearch}%")
                    ->orWhere('name', 'like', "%{$customerSearch}%")
                    ->orWhere('company_name', 'like', "%{$customerSearch}%");
            });
        }

        if ($agentNo) {
            $customerQuery->where('agent_no', $agentNo);
        }

        $customers = $customerQuery->orderBy('customer_code', 'asc')->get();

        // Calculate balance for each customer
        $customerBalances = [];
        foreach ($customers as $customer) {
            // Total Receipts
            $totalReceipts = Receipt::where('customer_id', $customer->id)
                ->whereNull('deleted_at')
                ->whereBetween('receipt_date', [$fromDateForQuery, $toDateForQuery])
                ->sum('paid_amount');

            // Total INV (Debit)
            $totalInv = Order::where('customer_id', $customer->id)
                ->where('type', 'INV')
                ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
                ->sum('net_amount');

            // Total CN (Credit - reduces debt)
            $totalCn = Order::where('customer_id', $customer->id)
                ->where('type', 'CN')
                ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
                ->sum('net_amount');

            // Balance = Receipts - (INV - CN)
            // CN reduces debt, so: Receipts - INV + CN
            $balance = $totalReceipts - $totalInv + $totalCn;

            $customerBalances[] = [
                'customer' => $customer,
                'total_receipts' => $totalReceipts,
                'total_inv' => $totalInv,
                'total_cn' => $totalCn,
                'balance' => $balance,
            ];
        }

        // Get agents for filter dropdown
        $agents = $this->getAgents();

        return view('admin.reports.customer-statement', compact('customerBalances', 'fromDate', 'toDate', 'customerId', 'agentNo', 'customerSearch', 'agents'));
    }

    /**
     * Get customer balance detail (P&L data) for modal
     */
    public function getCustomerBalanceDetail(Request $request, $customerId)
    {
        $this->checkAccess();

        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // Set default dates if not provided
        if (!$fromDate) {
            $fromDate = date('Y-01-01');
        }
        if (!$toDate) {
            $toDate = date('Y-m-d');
        }

        // Ensure dates include full time range for queries
        $fromDateForQuery = $fromDate;
        $toDateForQuery = $toDate;
        if (strlen($fromDateForQuery) == 10) {
            $fromDateForQuery .= ' 00:00:00';
        }
        if (strlen($toDateForQuery) == 10) {
            $toDateForQuery .= ' 23:59:59';
        }

        $customer = Customer::findOrFail($customerId);

        // Get all receipts
        $receipts = Receipt::where('customer_id', $customerId)
            ->whereNull('deleted_at')
            ->whereBetween('receipt_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('receipt_date', 'asc')
            ->get();

        // Get all INV orders
        $invOrders = Order::where('customer_id', $customerId)
            ->where('type', 'INV')
            ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('order_date', 'asc')
            ->get();

        // Get all CN orders
        $cnOrders = Order::where('customer_id', $customerId)
            ->where('type', 'CN')
            ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('order_date', 'asc')
            ->get();

        // Build P&L data
        $plData = [];

        // Add receipts (Credit)
        foreach ($receipts as $receipt) {
            $plData[] = [
                'description' => 'RECEIPT ' . $receipt->receipt_no,
                'date' => $receipt->receipt_date,
                'credit' => $receipt->paid_amount,
                'debit' => 0,
                'type' => 'receipt',
            ];
        }

        // Add INV orders (Debit)
        foreach ($invOrders as $order) {
            $plData[] = [
                'description' => 'INV' . $order->reference_no,
                'date' => $order->order_date,
                'credit' => 0,
                'debit' => $order->net_amount,
                'type' => 'inv',
            ];
        }

        // Add CN orders (Credit - reduces debt)
        foreach ($cnOrders as $order) {
            $plData[] = [
                'description' => 'CN' . $order->reference_no,
                'date' => $order->order_date,
                'credit' => $order->net_amount,
                'debit' => 0,
                'type' => 'cn',
            ];
        }

        // Sort by date
        usort($plData, function ($a, $b) {
            return strtotime($a['date']) - strtotime($b['date']);
        });

        // Calculate totals
        $totalCredit = collect($plData)->sum('credit');
        $totalDebit = collect($plData)->sum('debit');
        $balance = $totalCredit - $totalDebit;

        return response()->json([
            'customer' => $customer,
            'pl_data' => $plData,
            'total_credit' => $totalCredit,
            'total_debit' => $totalDebit,
            'balance' => $balance,
        ]);
    }

    /**
     * Export customer balance details (P&L data) to PDF
     */
    public function exportCustomerBalanceDetailPdf(Request $request, $customerId)
    {
        $this->checkAccess();

        $fromDate = $request->input('from_date');
        $toDate = $request->input('to_date');

        // Set default dates if not provided
        if (!$fromDate) {
            $fromDate = date('Y-01-01');
        }
        if (!$toDate) {
            $toDate = date('Y-m-d');
        }

        // Ensure dates include full time range for queries
        $fromDateForQuery = $fromDate;
        $toDateForQuery = $toDate;
        if (strlen($fromDateForQuery) == 10) {
            $fromDateForQuery .= ' 00:00:00';
        }
        if (strlen($toDateForQuery) == 10) {
            $toDateForQuery .= ' 23:59:59';
        }

        $customer = Customer::findOrFail($customerId);

        // Get all receipts
        $receipts = Receipt::where('customer_id', $customerId)
            ->whereNull('deleted_at')
            ->whereBetween('receipt_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('receipt_date', 'asc')
            ->get();

        // Get all INV orders
        $invOrders = Order::where('customer_id', $customerId)
            ->where('type', 'INV')
            ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('order_date', 'asc')
            ->get();

        // Get all CN orders
        $cnOrders = Order::where('customer_id', $customerId)
            ->where('type', 'CN')
            ->whereBetween('order_date', [$fromDateForQuery, $toDateForQuery])
            ->orderBy('order_date', 'asc')
            ->get();

        // Build P&L data
        $plData = [];

        // Add receipts (Credit)
        foreach ($receipts as $receipt) {
            $plData[] = [
                'description' => 'RECEIPT ' . $receipt->receipt_no,
                'date' => $receipt->receipt_date,
                'credit' => $receipt->paid_amount,
                'debit' => 0,
                'type' => 'receipt',
            ];
        }

        // Add INV orders (Debit)
        foreach ($invOrders as $order) {
            $plData[] = [
                'description' => 'INV' . $order->reference_no,
                'date' => $order->order_date,
                'credit' => 0,
                'debit' => $order->net_amount,
                'type' => 'inv',
            ];
        }

        // Add CN orders (Credit - reduces debt)
        foreach ($cnOrders as $order) {
            $plData[] = [
                'description' => 'CN' . $order->reference_no,
                'date' => $order->order_date,
                'credit' => $order->net_amount,
                'debit' => 0,
                'type' => 'cn',
            ];
        }

        // Sort by date
        usort($plData, function ($a, $b) {
            return strtotime($a['date']) - strtotime($b['date']);
        });

        // Calculate totals
        $totalCredit = collect($plData)->sum('credit');
        $totalDebit = collect($plData)->sum('debit');
        $balance = $totalCredit - $totalDebit;

        // Generate filename
        $filename = 'customer_statement_' . preg_replace('/[^a-zA-Z0-9_-]/', '_', $customer->customer_code) . '_' . now()->format('Ymd_His') . '.pdf';
        $printedAt = now()->format('Y-m-d H:i:s');

        // Render PDF HTML view
        $html = view('pdf.customer-statement', compact(
            'customer',
            'plData',
            'fromDate',
            'toDate',
            'totalCredit',
            'totalDebit',
            'balance'
        ))->render();

        // Create PDF instance
        $pdf = new \App\Services\PDF\ReportPDF('P', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->printedAt = $printedAt;
        
        $pdf->SetCreator('KBS System');
        $pdf->SetAuthor(auth()->user()->name ?? 'System');
        $pdf->SetTitle('Customer Statement - ' . $customer->name);
        
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);

        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(true, 10);

        $pdf->AddPage();
        $pdf->writeHTML($html, true, false, true, false, '');

        // Output to inline PDF
        return response($pdf->Output($filename, 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
        ]);
    }

    /**
     * Get order detail with items for modal (web route)
     */
    public function getOrderDetail($id)
    {
        $this->checkAccess();

        // Try to find by reference_no first, then by ID
        $order = Order::where('reference_no', $id)
            ->orWhere('id', $id)
            ->with('items.item', 'customer')
            ->first();

        if (!$order) {
            return response()->json(['error' => true, 'message' => 'Order not found.'], 404);
        }

        return response()->json([
            'error' => false,
            'data' => $order->toArray()
        ]);
    }

    private function buildGroupProductSalesByYearData(array $filters): array
    {
        $fromDate = (string) ($filters['from_date'] ?? now()->startOfMonth()->toDateString());
        $toDate = (string) ($filters['to_date'] ?? now()->toDateString());
        $startDate = strlen($fromDate) === 10 ? $fromDate . ' 00:00:00' : $fromDate;
        $endDate = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;
        $periodStart = Carbon::parse($fromDate)->startOfMonth();
        $periodEnd = Carbon::parse($toDate)->startOfMonth();

        // 1) Base list: include all products from master item table
        $baseItemsQuery = DB::table('icitem as i')
            ->selectRaw("
                COALESCE(i.`GROUP` COLLATE utf8mb4_unicode_ci, '') as item_group,
                i.ITEMNO COLLATE utf8mb4_unicode_ci as item_code,
                COALESCE(NULLIF(i.DESP COLLATE utf8mb4_unicode_ci, ''), i.ITEMNO COLLATE utf8mb4_unicode_ci) as item_description
            ")
            ->whereNotNull('i.GROUP')
            ->whereRaw("TRIM(i.`GROUP`) != ''");

        if (!empty($filters['group'])) {
            $baseItemsQuery->whereRaw(
                "COALESCE(i.`GROUP` COLLATE utf8mb4_unicode_ci, '') = CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci",
                [$filters['group']]
            );
        }
        if (!empty($filters['product_search'])) {
            $search = $filters['product_search'];
            $baseItemsQuery->where(function ($q) use ($search) {
                $q->whereRaw("i.ITEMNO COLLATE utf8mb4_unicode_ci LIKE CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci", ["%{$search}%"])
                    ->orWhereRaw("COALESCE(i.DESP, '') COLLATE utf8mb4_unicode_ci LIKE CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci", ["%{$search}%"]);
            });
        }

        $baseItems = $baseItemsQuery
            ->orderByRaw("COALESCE(i.`GROUP`, '')")
            ->orderBy('i.ITEMNO')
            ->get();

        // 2) Sales qty aggregated by product + month
        $aggQuery = DB::table('order_items as oi')
            ->join('orders as o', 'o.reference_no', '=', 'oi.reference_no')
            ->whereIn('o.type', ['INV', 'CN'])
            ->where(function ($q) {
                $q->where('o.type', 'INV')
                    ->orWhere(function ($q2) {
                        $q2->where('o.type', 'CN')
                            ->where('o.created_at', '>', '2025-12-14 23:59:59');
                    });
            })
            ->whereBetween('o.order_date', [$startDate, $endDate]);

        if (!empty($filters['agent_no'])) {
            $aggQuery->where('o.agent_no', $filters['agent_no']);
        }

        $rows = $aggQuery
            ->selectRaw("
                oi.product_no as item_code,
                DATE_FORMAT(o.order_date, '%Y-%m') as month_key,
                SUM(IF(o.type = 'INV', COALESCE(oi.quantity, 0), 0)) as sales_qty,
                SUM(IF(o.type = 'INV', COALESCE(oi.discount, 0), 0)) as sales_discount,
                SUM(IF(o.type = 'CN' AND COALESCE(oi.trade_return_is_good, 1) = 1, COALESCE(oi.quantity, 0), 0)) as rg_qty,
                SUM(IF(o.type = 'CN' AND COALESCE(oi.trade_return_is_good, 1) = 0, COALESCE(oi.quantity, 0), 0)) as rb_qty
            ")
            ->groupBy('oi.product_no')
            ->groupByRaw("DATE_FORMAT(o.order_date, '%Y-%m')")
            ->get();

        $months = [];
        $cursor = $periodStart->copy();
        while ($cursor->lte($periodEnd)) {
            $monthKey = $cursor->format('Y-m');
            $monthLabel = $periodStart->year === $periodEnd->year
                ? strtoupper($cursor->format('M'))
                : strtoupper($cursor->format('M y'));
            $months[$monthKey] = $monthLabel;
            $cursor->addMonthNoOverflow();
        }
        $monthKeys = array_keys($months);

        $items = [];
        $itemKeyByCode = [];
        $monthTotals = array_fill_keys($monthKeys, 0);
        $monthDiscountTotals = array_fill_keys($monthKeys, 0);
        $monthTotalsBreakdown = array_fill_keys($monthKeys, ['sales' => 0.0, 'rg' => 0.0, 'rb' => 0.0]);

        foreach ($baseItems as $baseItem) {
            $itemKey = $baseItem->item_group . '|' . $baseItem->item_code;
            $items[$itemKey] = [
                'item_group' => $baseItem->item_group,
                'item_code' => $baseItem->item_code,
                'item_description' => $baseItem->item_description,
                'months' => array_fill_keys($monthKeys, 0),
                'month_breakdown' => array_fill_keys($monthKeys, ['sales' => 0.0, 'rg' => 0.0, 'rb' => 0.0]),
                'total' => 0,
                'total_sales' => 0,
                'total_rg' => 0,
                'total_rb' => 0,
                'discount_total' => 0,
            ];
            $itemKeyByCode[(string) $baseItem->item_code] = $itemKey;
        }

        foreach ($rows as $row) {
            $code = (string) $row->item_code;
            if (!isset($itemKeyByCode[$code])) {
                continue;
            }
            $itemKey = $itemKeyByCode[$code];
            $monthKey = (string) $row->month_key;
            if (!isset($months[$monthKey])) {
                continue;
            }
            $salesQty = (float) ($row->sales_qty ?? 0);
            $salesDiscount = (float) ($row->sales_discount ?? 0);
            $rgQty = (float) ($row->rg_qty ?? 0);
            $rbQty = (float) ($row->rb_qty ?? 0);

            $items[$itemKey]['month_breakdown'][$monthKey]['sales'] += $salesQty;
            $items[$itemKey]['month_breakdown'][$monthKey]['rg'] += $rgQty;
            $items[$itemKey]['month_breakdown'][$monthKey]['rb'] += $rbQty;
            $items[$itemKey]['months'][$monthKey] += $salesQty;
            $items[$itemKey]['total'] += $salesQty;
            $items[$itemKey]['total_sales'] += $salesQty;
            $items[$itemKey]['total_rg'] += $rgQty;
            $items[$itemKey]['total_rb'] += $rbQty;
            $items[$itemKey]['discount_total'] += $salesDiscount;

            $monthTotalsBreakdown[$monthKey]['sales'] += $salesQty;
            $monthTotalsBreakdown[$monthKey]['rg'] += $rgQty;
            $monthTotalsBreakdown[$monthKey]['rb'] += $rbQty;
            $monthTotals[$monthKey] += $salesQty;
            $monthDiscountTotals[$monthKey] += $salesDiscount;
        }

        $grandTotal = array_sum($monthTotals);
        $yearDiscountTotal = array_sum($monthDiscountTotals);
        $groupedItems = collect($items)->groupBy('item_group');
        $year = (int) $periodStart->format('Y');

        return [
            'months' => $months,
            'groupedItems' => $groupedItems,
            'monthTotals' => $monthTotals,
            'monthTotalsBreakdown' => $monthTotalsBreakdown,
            'monthDiscountTotals' => $monthDiscountTotals,
            'grandTotal' => $grandTotal,
            'yearDiscountTotal' => $yearDiscountTotal,
            'year' => $year,
            'periodTitle' => (string) ($filters['period_title'] ?? ('YEAR ' . $year)),
        ];
    }

    private function buildGroupProductSalesByAgentData(array $filters): array
    {
        $fromDate = $filters['from_date'] ?? now()->startOfMonth()->toDateString();
        $toDate = $filters['to_date'] ?? now()->toDateString();
        $fromDateForQuery = strlen($fromDate) === 10 ? $fromDate . ' 00:00:00' : $fromDate;
        $toDateForQuery = strlen($toDate) === 10 ? $toDate . ' 23:59:59' : $toDate;

        // 1) Base list: include all products from master item table
        $baseItemsQuery = DB::table('icitem as i')
            ->selectRaw("
                COALESCE(i.`GROUP` COLLATE utf8mb4_unicode_ci, '') as item_group,
                i.ITEMNO COLLATE utf8mb4_unicode_ci as item_code,
                COALESCE(NULLIF(i.DESP COLLATE utf8mb4_unicode_ci, ''), i.ITEMNO COLLATE utf8mb4_unicode_ci) as item_description
            ")
            ->whereNotNull('i.GROUP')
            ->whereRaw("TRIM(i.`GROUP`) != ''");

        if (!empty($filters['group'])) {
            $baseItemsQuery->whereRaw(
                "COALESCE(i.`GROUP` COLLATE utf8mb4_unicode_ci, '') = CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci",
                [$filters['group']]
            );
        }
        if (!empty($filters['product_search'])) {
            $search = $filters['product_search'];
            $baseItemsQuery->where(function ($q) use ($search) {
                $q->whereRaw("i.ITEMNO COLLATE utf8mb4_unicode_ci LIKE CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci", ["%{$search}%"])
                    ->orWhereRaw("COALESCE(i.DESP, '') COLLATE utf8mb4_unicode_ci LIKE CAST(? AS CHAR CHARACTER SET utf8mb4) COLLATE utf8mb4_unicode_ci", ["%{$search}%"]);
            });
        }

        $baseItems = $baseItemsQuery
            ->orderByRaw("COALESCE(i.`GROUP`, '')")
            ->orderBy('i.ITEMNO')
            ->get();

        // 2) Sales qty aggregated by product + agent
        $aggQuery = DB::table('order_items as oi')
            ->join('orders as o', 'o.reference_no', '=', 'oi.reference_no')
            ->whereIn('o.type', ['INV', 'CN'])
            ->where(function ($q) {
                $q->where('o.type', 'INV')
                    ->orWhere(function ($q2) {
                        $q2->where('o.type', 'CN')
                            ->where('o.created_at', '>', '2025-12-14 23:59:59');
                    });
            })
            ->whereBetween('o.order_date', [$fromDateForQuery, $toDateForQuery])
            ->whereNotNull('o.agent_no')
            ->whereRaw("TRIM(o.agent_no) != ''");

        if (!empty($filters['agent_no'])) {
            $aggQuery->where('o.agent_no', $filters['agent_no']);
        }

        $rows = $aggQuery
            ->selectRaw("
                oi.product_no as item_code,
                COALESCE(NULLIF(TRIM(o.agent_no), ''), 'N/A') as agent_no,
                SUM(IF(o.type = 'INV', COALESCE(oi.quantity, 0), 0)) as inv_qty,
                SUM(IF(o.type = 'CN' AND COALESCE(oi.trade_return_is_good, 1) = 1, COALESCE(oi.quantity, 0), 0)) as rg_qty,
                SUM(IF(o.type = 'CN' AND COALESCE(oi.trade_return_is_good, 1) = 0, COALESCE(oi.quantity, 0), 0)) as rb_qty,
                SUM(IF(o.type = 'INV', COALESCE(oi.discount, 0), 0)) as inv_discount
            ")
            ->groupBy('oi.product_no')
            ->groupBy('o.agent_no')
            ->get();

        $agentColumns = $rows->pluck('agent_no')->unique()->sort()->values()->all();
        $items = [];
        $itemKeyByCode = [];
        $agentTotals = [];
        $agentDiscountTotals = [];
        $agentTotalsBreakdown = [];
        foreach ($agentColumns as $agent) {
            $agentTotals[$agent] = 0;
            $agentDiscountTotals[$agent] = 0;
            $agentTotalsBreakdown[$agent] = ['inv' => 0.0, 'rg' => 0.0, 'rb' => 0.0];
        }

        foreach ($baseItems as $baseItem) {
            $itemKey = $baseItem->item_group . '|' . $baseItem->item_code;
            $items[$itemKey] = [
                'item_group' => $baseItem->item_group,
                'item_code' => $baseItem->item_code,
                'item_description' => $baseItem->item_description,
                'agents' => array_fill_keys($agentColumns, 0),
                'agent_breakdown' => array_fill_keys($agentColumns, ['inv' => 0.0, 'rg' => 0.0, 'rb' => 0.0]),
                'total' => 0,
                'agent_discounts' => array_fill_keys($agentColumns, 0),
                'discount_total' => 0,
            ];
            $itemKeyByCode[(string) $baseItem->item_code] = $itemKey;
        }

        foreach ($rows as $row) {
            $code = (string) $row->item_code;
            if (!isset($itemKeyByCode[$code])) {
                continue;
            }
            $itemKey = $itemKeyByCode[$code];
            $agent = $row->agent_no;
            $invQty = (float) ($row->inv_qty ?? 0);
            $rgQty = (float) ($row->rg_qty ?? 0);
            $rbQty = (float) ($row->rb_qty ?? 0);
            $discount = (float) ($row->inv_discount ?? 0);
            if (!array_key_exists($agent, $items[$itemKey]['agents'])) {
                $items[$itemKey]['agents'][$agent] = 0;
                $items[$itemKey]['agent_discounts'][$agent] = 0;
                if (!isset($agentTotals[$agent])) {
                    $agentTotals[$agent] = 0;
                }
                if (!isset($agentDiscountTotals[$agent])) {
                    $agentDiscountTotals[$agent] = 0;
                }
                if (!isset($agentTotalsBreakdown[$agent])) {
                    $agentTotalsBreakdown[$agent] = ['inv' => 0.0, 'rg' => 0.0, 'rb' => 0.0];
                }
            }
            $items[$itemKey]['agent_breakdown'][$agent]['inv'] += $invQty;
            $items[$itemKey]['agent_breakdown'][$agent]['rg'] += $rgQty;
            $items[$itemKey]['agent_breakdown'][$agent]['rb'] += $rbQty;
            // Keep sold quantity based on INV only; RB is displayed separately in the UI.
            $items[$itemKey]['agents'][$agent] += $invQty;
            $items[$itemKey]['total'] += $invQty;
            $items[$itemKey]['agent_discounts'][$agent] += $discount;
            $items[$itemKey]['discount_total'] += $discount;
            $agentTotalsBreakdown[$agent]['inv'] += $invQty;
            $agentTotalsBreakdown[$agent]['rg'] += $rgQty;
            $agentTotalsBreakdown[$agent]['rb'] += $rbQty;
            $agentTotals[$agent] += $invQty;
            $agentDiscountTotals[$agent] += $discount;
        }

        $grandTotal = array_sum($agentTotals);
        $grandDiscountTotal = array_sum($agentDiscountTotals);
        $grandTotalsBreakdown = [
            'inv' => array_sum(array_map(fn($v) => (float) ($v['inv'] ?? 0), $agentTotalsBreakdown)),
            'rg' => array_sum(array_map(fn($v) => (float) ($v['rg'] ?? 0), $agentTotalsBreakdown)),
            'rb' => array_sum(array_map(fn($v) => (float) ($v['rb'] ?? 0), $agentTotalsBreakdown)),
        ];

        // Hide synthetic N/A column when displayed quantities are zero (INV and RB).
        $naAgentKey = null;
        foreach ($agentColumns as $agentCol) {
            if (strtoupper(trim((string) $agentCol)) === 'N/A') {
                $naAgentKey = $agentCol;
                break;
            }
        }
        if ($naAgentKey !== null) {
            $naBreakdown = $agentTotalsBreakdown[$naAgentKey] ?? ['inv' => 0.0, 'rg' => 0.0, 'rb' => 0.0];
            $eps = 0.00001;
            $naDisplayZero = (abs((float) ($naBreakdown['inv'] ?? 0)) < $eps)
                && (abs((float) ($naBreakdown['rb'] ?? 0)) < $eps);
            if ($naDisplayZero) {
                $agentColumns = array_values(array_filter($agentColumns, fn($a) => $a !== $naAgentKey));
                unset($agentTotals[$naAgentKey], $agentDiscountTotals[$naAgentKey], $agentTotalsBreakdown[$naAgentKey]);
                foreach ($items as &$item) {
                    unset($item['agents'][$naAgentKey], $item['agent_discounts'][$naAgentKey], $item['agent_breakdown'][$naAgentKey]);
                }
                unset($item);
            }
        }

        $groupedItems = collect($items)->groupBy('item_group');

        return [
            'groupedItems' => $groupedItems,
            'agentColumns' => $agentColumns,
            'agentTotals' => $agentTotals,
            'agentTotalsBreakdown' => $agentTotalsBreakdown,
            'grandTotalsBreakdown' => $grandTotalsBreakdown,
            'agentDiscountTotals' => $agentDiscountTotals,
            'grandTotal' => $grandTotal,
            'grandDiscountTotal' => $grandDiscountTotal,
            'fromDate' => substr($fromDate, 0, 10),
            'toDate' => substr($toDate, 0, 10),
            'periodLabel' => $filters['period_label'] ?? 'CUSTOM',
        ];
    }

    private function getItemGroups()
    {
        return DB::table('icitem')
            ->selectRaw('DISTINCT COALESCE(`GROUP`, \'\') as group_name')
            ->whereNotNull('GROUP')
            ->whereRaw('TRIM(`GROUP`) != \'\'')
            ->orderBy('group_name')
            ->pluck('group_name');
    }

    private function renderGroupProductSalesByAgentPdfCells(\TCPDF $pdf, array $report, array $filters): void
    {
        $groupedItems = $report['groupedItems'];
        $agentColumns = $report['agentColumns'];
        $agentTotals = $report['agentTotals'];
        $agentTotalsBreakdown = $report['agentTotalsBreakdown'] ?? [];
        $grandTotalsBreakdown = $report['grandTotalsBreakdown'] ?? [];
        $fromDate = $report['fromDate'];
        $toDate = $report['toDate'];
        $grandTotal = $report['grandTotal'];

        $formatQty = function ($qty) {
            $v = (float) $qty;
            if (abs($v - round($v)) < 0.00001) {
                return (string) (int) round($v);
            }
            return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        };
        $displayQty = function ($inv, $rb) use ($formatQty) {
            $invText = $formatQty($inv);
            if ((float) $rb <= 0) {
                return $invText;
            }
            return $invText . ' (-' . $formatQty($rb) . ')';
        };
        $agentHeaderColors = [
            [0, 255, 51],   // green
            [255, 0, 255],  // magenta
            [0, 229, 255],  // cyan
            [255, 176, 0],  // orange
            [95, 143, 220], // blue
        ];

        $pageWidth = $pdf->getPageWidth() - $pdf->getMargins()['left'] - $pdf->getMargins()['right'];
        $colCode = 17.0;
        $colDesc = 68.0;
        $remaining = max(40, $pageWidth - $colCode - $colDesc);
        $agentCount = max(1, count($agentColumns));
        $colOther = $remaining / ($agentCount + 1); // +1 total column
        $colTotal = $colOther;

        // Add slight inner left/right spacing for better readability in cells.
        // $pdf->setCellPaddings(1.2, 0.5, 1.2, 0.5);

        $drawTableHeader = function () use (
            $pdf,
            $fromDate,
            $toDate,
            $agentColumns,
            $agentTotals,
            $agentTotalsBreakdown,
            $grandTotal,
            $grandTotalsBreakdown,
            $report,
            $formatQty,
            $displayQty,
            $agentHeaderColors,
            $colCode,
            $colDesc,
            $colOther,
            $colTotal
        ) {
            $year = (int) date('Y', strtotime($fromDate));
            $periodLabel = $report['periodLabel'] ?? 'CUSTOM';

            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->Cell(0, 6, 'PERKHIDMATAN DAN JUALAN KANESAN BERSAUDARA', 0, 1, 'C');
            $pdf->Cell(0, 6, 'GROUP PRODUCT SALES REPORT - YEAR ' . $year, 0, 1, 'C');
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 6, date('d/m/Y', strtotime($fromDate)) . ' - ' . date('d/m/Y', strtotime($toDate)), 0, 1, 'C');
            $pdf->Ln(1);

            // Totals row with period badge at right
            $pdf->SetFont('helvetica', '', 7);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Cell($colCode, 6, '', 0, 0, 'C', true);
            $pdf->Cell($colDesc, 6, '', 0, 0, 'C', true);
            foreach ($agentColumns as $agent) {
                $pdf->Cell($colOther, 6, $displayQty($agentTotals[$agent] ?? 0, $agentTotalsBreakdown[$agent]['rb'] ?? 0), 0, 0, 'C', true);
            }
            $pdf->SetFillColor(0, 0, 0);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->Cell($colTotal, 6, $periodLabel, 1, 1, 'C', true);
            $pdf->SetTextColor(0, 0, 0);

            // Row: CODE / ITEM DESCRIPTION / QTY SOLD span
            $pdf->SetFont('helvetica', 'BI', 9);
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($colCode, 7, 'CODE', 1, 0, 'C', true);
            $pdf->Cell($colDesc, 7, 'ITEM DESCRIPTION', 1, 0, 'C', true);
            $pdf->Cell($colOther * count($agentColumns), 7, 'QTY SOLD', 1, 0, 'C', true);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell($colTotal, 7, '', 1, 1, 'C', true);

            // Agent headers row
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell($colCode, 10, '', 1, 0, 'C', true);
            $pdf->Cell($colDesc, 10, '', 1, 0, 'C', true);
            foreach ($agentColumns as $idx => $agent) {
                $c = $agentHeaderColors[$idx % count($agentHeaderColors)];
                $pdf->SetFillColor($c[0], $c[1], $c[2]);
                $pdf->Cell($colOther, 10, $agent, 1, 0, 'C', true);
            }
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($colTotal, 10, 'TOTAL', 1, 1, 'C', true);
        };

        $ensureSpace = function ($neededHeight) use ($pdf, $drawTableHeader) {
            $bottomLimit = $pdf->getPageHeight() - $pdf->getMargins()['bottom'];
            if (($pdf->GetY() + $neededHeight) > $bottomLimit) {
                $pdf->AddPage();
                $drawTableHeader();
            }
        };

        $drawTableHeader();

        foreach ($groupedItems as $groupName => $items) {
            $ensureSpace(7);
            $pdf->SetFont('helvetica', 'B', 11);
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($colCode + $colDesc + ($colOther * count($agentColumns)) + $colTotal, 7, 'Group :' . $groupName, 1, 1, 'L', true);

            foreach ($items as $item) {
                $ensureSpace(6);
                $pdf->SetFont('helvetica', '', 9);
                $pdf->SetFillColor(255, 255, 255);
                $pdf->Cell($colCode, 6, (string) $item['item_code'], 1, 0, 'L', true);
                $pdf->Cell($colDesc, 6, (string) $item['item_description'], 1, 0, 'L', true);

                foreach ($agentColumns as $agent) {
                    $pdf->SetFont('helvetica', '', 8);
                    $pdf->Cell($colOther, 6, $displayQty($item['agents'][$agent] ?? 0, $item['agent_breakdown'][$agent]['rb'] ?? 0), 1, 0, 'C', true);
                }

                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell($colTotal, 6, $displayQty($item['total'] ?? 0, collect($item['agent_breakdown'] ?? [])->sum('rb')), 1, 1, 'C', true);
            }

            $ensureSpace(6);
            $pdf->SetFont('helvetica', '', 9);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Cell($colCode + $colDesc + ($colOther * count($agentColumns)) + $colTotal, 6, '', 1, 1, 'L', true);
        }

        // Grand total footer row
        $ensureSpace(7);
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(245, 245, 245);
        $grandRowH = 8;
        $pdf->Cell($colCode + $colDesc, $grandRowH, 'GRAND TOTAL', 1, 0, 'R', true);
        foreach ($agentColumns as $agent) {
            $invVal = $agentTotals[$agent] ?? 0;
            $rbVal = (float) ($agentTotalsBreakdown[$agent]['rb'] ?? 0);
            $x = $pdf->GetX();
            $y = $pdf->GetY();
            $pdf->Cell($colOther, $grandRowH, '', 1, 0, 'C', true);

            $lineH = $grandRowH / 2;
            $pdf->SetXY($x, $y);
            $pdf->SetFont('helvetica', 'B', 8);
            $pdf->Cell($colOther, $lineH, $formatQty($invVal), 0, 0, 'C', false);
            if ($rbVal > 0) {
                $pdf->SetXY($x, $y + $lineH);
                $pdf->SetFont('helvetica', '', 7);
                $pdf->Cell($colOther, $lineH, '(-' . $formatQty($rbVal) . ')', 0, 0, 'C', false);
            }
            $pdf->SetXY($x + $colOther, $y);
        }
        $x = $pdf->GetX();
        $y = $pdf->GetY();
        $grandRb = (float) ($grandTotalsBreakdown['rb'] ?? 0);
        $pdf->Cell($colTotal, $grandRowH, '', 1, 1, 'C', true);
        $lineH = $grandRowH / 2;
        $pdf->SetXY($x, $y);
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->Cell($colTotal, $lineH, $formatQty($grandTotal), 0, 0, 'C', false);
        if ($grandRb > 0) {
            $pdf->SetXY($x, $y + $lineH);
            $pdf->SetFont('helvetica', '', 7);
            $pdf->Cell($colTotal, $lineH, '(-' . $formatQty($grandRb) . ')', 0, 0, 'C', false);
        }
        $pdf->SetXY($x + $colTotal, $y);
    }

    private function resolveDateRangeByPreset(?string $preset, ?string $fromDate, ?string $toDate): array
    {
        $allowed = ['this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year', 'custom'];
        $preset = in_array($preset, $allowed, true) ? $preset : 'this_month';
        $now = Carbon::now();

        switch ($preset) {
            case 'this_month':
                return [$now->copy()->startOfMonth()->toDateString(), $now->copy()->endOfMonth()->toDateString(), $preset];
            case 'last_month':
                $lastMonth = $now->copy()->subMonthNoOverflow();
                return [$lastMonth->copy()->startOfMonth()->toDateString(), $lastMonth->copy()->endOfMonth()->toDateString(), $preset];
            case 'this_quarter':
                return [$now->copy()->startOfQuarter()->toDateString(), $now->copy()->endOfQuarter()->toDateString(), $preset];
            case 'last_quarter':
                $lastQuarter = $now->copy()->subQuarter();
                return [$lastQuarter->copy()->startOfQuarter()->toDateString(), $lastQuarter->copy()->endOfQuarter()->toDateString(), $preset];
            case 'this_year':
                return [$now->copy()->startOfYear()->toDateString(), $now->copy()->endOfYear()->toDateString(), $preset];
            case 'last_year':
                $lastYear = $now->copy()->subYear();
                return [$lastYear->copy()->startOfYear()->toDateString(), $lastYear->copy()->endOfYear()->toDateString(), $preset];
            case 'custom':
            default:
                $from = $fromDate ?: $now->copy()->startOfMonth()->toDateString();
                $to = $toDate ?: $now->copy()->toDateString();
                return [$from, $to, 'custom'];
        }
    }

    private function resolveYearMonthFilters(Request $request): array
    {
        $allowedPresets = ['this_month', 'last_month', 'this_quarter', 'last_quarter', 'this_year', 'last_year', 'custom', 'year_month'];
        $fromInput = trim((string) $request->input('from_date', ''));
        $toInput = trim((string) $request->input('to_date', ''));
        $hasPresetParam = $request->has('date_preset');
        $requestedPreset = trim((string) $request->input('date_preset', 'this_month'));
        $requestedPreset = in_array($requestedPreset, $allowedPresets, true) ? $requestedPreset : 'this_month';

        $year = (int) $request->input('year', now()->year);
        if ($year < 2000 || $year > 2100) {
            $year = (int) now()->year;
        }

        $month = (int) $request->input('month', now()->month);
        if ($month < 1 || $month > 12) {
            $month = (int) now()->month;
        }

        if (!$hasPresetParam && ($fromInput !== '' || $toInput !== '')) {
            $datePreset = 'custom';
            $fromDate = $fromInput !== '' ? $fromInput : null;
            $toDate = $toInput !== '' ? $toInput : null;
        } elseif ($requestedPreset === 'custom') {
            $datePreset = 'custom';
            $fromDate = $fromInput !== '' ? $fromInput : null;
            $toDate = $toInput !== '' ? $toInput : null;
        } elseif ($requestedPreset === 'year_month') {
            $datePreset = 'year_month';
            $start = Carbon::create($year, $month, 1)->startOfMonth();
            $end = $start->copy()->endOfMonth();
            $fromDate = $start->toDateString();
            $toDate = $end->toDateString();
        } else {
            [$fromDate, $toDate, $datePreset] = $this->resolveDateRangeByPreset(
                $requestedPreset,
                $request->input('from_date'),
                $request->input('to_date')
            );
        }

        if ($datePreset === 'custom') {
            if (empty($fromDate) || empty($toDate)) {
                [$defaultFrom, $defaultTo] = $this->resolveDateRangeByPreset('custom', null, null);
                $fromDate = $fromDate ?: $defaultFrom;
                $toDate = $toDate ?: $defaultTo;
            }
        }

        $periodStart = Carbon::parse((string) $fromDate);
        $periodEnd = Carbon::parse((string) $toDate);
        $resolvedYear = (int) $periodStart->format('Y');
        $resolvedMonth = (int) $periodStart->format('n');

        $periodTitle = match ($datePreset) {
            'this_month', 'last_month', 'year_month' => 'MONTH ' . strtoupper($periodStart->format('M Y')),
            'this_quarter', 'last_quarter' => 'QUARTER ' . $periodStart->format('Y') . ' Q' . $periodStart->quarter,
            'this_year', 'last_year' => 'YEAR ' . $periodStart->format('Y'),
            default => 'CUSTOM ' . $periodStart->format('d/m/Y') . ' - ' . $periodEnd->format('d/m/Y'),
        };

        if ($datePreset === 'year_month') {
            $periodKey = $periodStart->format('Y_m');
        } else {
            $periodKey = $periodStart->format('Ymd') . '_to_' . $periodEnd->format('Ymd');
        }

        return [
            'date_preset' => $datePreset,
            'year' => $resolvedYear,
            'month' => $resolvedMonth,
            'from_date' => (string) $fromDate,
            'to_date' => (string) $toDate,
            'period_title' => $periodTitle,
            'period_key' => $periodKey,
        ];
    }

    private function getAgentPeriodLabel(string $preset, string $fromDate, string $toDate): string
    {
        $from = Carbon::parse($fromDate);

        return match ($preset) {
            'this_month', 'last_month' => strtoupper($from->format('M')),
            'this_quarter', 'last_quarter' => $from->format('Y') . 'Q' . $from->quarter,
            'this_year', 'last_year' => $from->format('Y'),
            default => 'CUSTOM',
        };
    }

    private function renderGroupProductSalesByYearPdfCells(\TCPDF $pdf, array $report, array $filters): void
    {
        $groupedItems = $report['groupedItems'];
        $months = $report['months'];
        $monthTotalsBreakdown = $report['monthTotalsBreakdown'] ?? [];
        $grandTotal = $report['grandTotal'];
        $periodTitle = (string) ($report['periodTitle'] ?? ('YEAR ' . $report['year']));

        $formatQty = function ($qty) {
            $v = (float) $qty;
            if (abs($v - round($v)) < 0.00001) {
                return (string) (int) round($v);
            }
            return rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.');
        };

        $pageWidth = $pdf->getPageWidth() - $pdf->getMargins()['left'] - $pdf->getMargins()['right'];
        $colCode = 15.0;
        $colDesc = 62.0;
        $monthColumnCount = (count($months) * 3) + 3; // Per month RG/RB/Sales + Total RG/RB/Sales
        $colMonth = ($pageWidth - $colCode - $colDesc) / max(1, $monthColumnCount);
        $tableWidth = $colCode + $colDesc + ($colMonth * $monthColumnCount);

        $agentLabel = trim((string) ($filters['agent_no'] ?? ''));
        $agentLabel = $agentLabel !== '' ? $agentLabel : 'ALL AGENTS';

        $drawHeader = function () use (
            $pdf,
            $periodTitle,
            $months,
            $monthTotalsBreakdown,
            $grandTotal,
            $formatQty,
            $colCode,
            $colDesc,
            $colMonth,
            $tableWidth,
            $agentLabel
        ) {
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($tableWidth, 7, 'PERKHIDMATAN DAN JUALAN KANESAN BERSAUDARA', 1, 1, 'C', true);
            $pdf->Cell($tableWidth, 7, 'GROUP PRODUCT SALES REPORT - ' . $periodTitle, 1, 1, 'C', true);

            $pdf->SetFillColor(235, 0, 235);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->Cell($tableWidth, 7, $agentLabel, 1, 1, 'C', true);

            $pdf->SetFont('helvetica', '', 9);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Cell($colCode + $colDesc, 7, '', 1, 0, 'C', true);
            foreach ($months as $monthNo => $monthLabel) {
                $pdf->CellSM($colMonth, 7, $formatQty($monthTotalsBreakdown[$monthNo]['rg'] ?? 0), 1, 0, 'C', true);
                $pdf->CellSM($colMonth, 7, $formatQty($monthTotalsBreakdown[$monthNo]['rb'] ?? 0), 1, 0, 'C', true);
                $pdf->CellSM($colMonth, 7, $formatQty($monthTotalsBreakdown[$monthNo]['sales'] ?? 0), 1, 0, 'C', true);
            }
            $pdf->CellSM($colMonth, 7, $formatQty(collect($monthTotalsBreakdown)->sum('rg')), 1, 0, 'C', true);
            $pdf->CellSM($colMonth, 7, $formatQty(collect($monthTotalsBreakdown)->sum('rb')), 1, 0, 'C', true);
            $pdf->CellSM($colMonth, 7, $formatQty($grandTotal), 1, 1, 'C', true);

            // Row: CODE / ITEM DESCRIPTION / QTY SOLD span
            $pdf->SetFont('helvetica', 'BI', 9);
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($colCode, 6, 'CODE', 1, 0, 'C', true);
            $pdf->Cell($colDesc, 6, 'ITEM DESCRIPTION', 1, 0, 'C', true);
            foreach ($months as $monthNo => $monthLabel) {
                $pdf->CellSM($colMonth * 3, 6, $monthLabel, 1, 0, 'C', true);
            }
            $pdf->CellSM($colMonth * 3, 6, 'TOTAL', 1, 1, 'C', true);

            // Months header row
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell($colCode + $colDesc, 6, '', 1, 0, 'C', true);
            foreach ($months as $monthNo => $monthLabel) {
                $pdf->CellSM($colMonth, 6, 'RG', 1, 0, 'C', true);
                $pdf->CellSM($colMonth, 6, 'RB', 1, 0, 'C', true);
                $pdf->CellSM($colMonth, 6, 'Sales', 1, 0, 'C', true);
            }
            $pdf->CellSM($colMonth, 6, 'RG', 1, 0, 'C', true);
            $pdf->CellSM($colMonth, 6, 'RB', 1, 0, 'C', true);
            $pdf->CellSM($colMonth, 6, 'Sales', 1, 1, 'C', true);
        };

        $ensureSpace = function ($neededHeight) use ($pdf, $drawHeader) {
            $bottomLimit = $pdf->getPageHeight() - $pdf->getMargins()['bottom'];
            if (($pdf->GetY() + $neededHeight) > $bottomLimit) {
                $pdf->AddPage();
                $drawHeader();
            }
        };

        $drawHeader();

        foreach ($groupedItems as $groupName => $items) {
            $ensureSpace(7);
            $pdf->SetFont('helvetica', 'B', 10);
            $pdf->SetFillColor(245, 245, 245);
            $pdf->Cell($tableWidth, 7, 'Group :' . $groupName, 1, 1, 'L', true);

            foreach ($items as $item) {
                $ensureSpace(6.5);
                $pdf->SetFont('helvetica', '', 8);
                $pdf->SetFillColor(255, 255, 255);
                $pdf->Cell($colCode, 6.5, (string) $item['item_code'], 1, 0, 'L', true);
                $pdf->Cell($colDesc, 6.5, (string) $item['item_description'], 1, 0, 'L', true);
                foreach ($months as $monthNo => $monthLabel) {
                    $pdf->Cell($colMonth, 6.5, $formatQty($item['month_breakdown'][$monthNo]['rg'] ?? 0), 1, 0, 'C', true);
                    $pdf->Cell($colMonth, 6.5, $formatQty($item['month_breakdown'][$monthNo]['rb'] ?? 0), 1, 0, 'C', true);
                    $pdf->Cell($colMonth, 6.5, $formatQty($item['month_breakdown'][$monthNo]['sales'] ?? 0), 1, 0, 'C', true);
                }
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell($colMonth, 6.5, $formatQty($item['total_rg'] ?? 0), 1, 0, 'C', true);
                $pdf->Cell($colMonth, 6.5, $formatQty($item['total_rb'] ?? 0), 1, 0, 'C', true);
                $pdf->Cell($colMonth, 6.5, $formatQty($item['total_sales'] ?? ($item['total'] ?? 0)), 1, 1, 'C', true);
            }

            $ensureSpace(6.5);
            $pdf->SetFont('helvetica', '', 8);
            $pdf->SetFillColor(255, 255, 255);
            $pdf->Cell($tableWidth, 6.5, '', 1, 1, 'L', true);
        }
    }

    /**
     * Get agents for filter dropdown
     */
    private function getAgents()
    {
        return User::select('id', 'name', 'username', 'email')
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
    }
}
