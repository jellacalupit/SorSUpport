<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ComplaintCategory;
use App\Models\Complaint;
use App\Models\Ticket;
use App\Exports\AnalyticsReportExport;
use App\Services\AnalyticsService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Maatwebsite\Excel\Facades\Excel;

class AnalyticsController extends Controller
{
    /**
     * The parts of the analytics report the admin can choose to generate, in printing order.
     */
    public const REPORT_SECTIONS = [
        'summary' => 'Summary',
        'performance' => 'Recipient performance',
        'categories' => 'Tickets by category',
        'statuses' => 'Status and classification',
        'colleges' => 'Tickets by college',
        'programs' => 'Tickets by program',
        'year_levels' => 'Tickets by year level',
        'origin' => 'Identified and anonymous origin',
        'resolution_types' => 'Resolution outcomes',
        'closure_reasons' => 'Closure reasons',
        'escalation_levels' => 'Escalation levels',
        'satisfaction' => 'Student satisfaction',
    ];

    public function index(Request $request, AnalyticsService $analytics)
    {
        $request->mergeIfMissing([
            'year' => now()->year,
            'filter_year' => now()->year,
            'period' => 'all_time',
        ]);

        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'category_id' => ['nullable', 'exists:complaint_categories,id'],
            'classification' => ['nullable', 'in:needs_resolution,informational,invalid,unclassified'],
            'status' => ['nullable', 'in:submitted,needs_clarification,assigned,in_progress,escalated,referred,resolved,closed'],
            'unit' => ['nullable', 'string', 'max:255'],
            'recipient_id' => ['nullable', 'exists:users,id'],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'filter_year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'period' => ['nullable', 'in:all_time,this_month,last_month,last_3_months,this_year,custom_range'],
            'filter_month' => ['nullable', 'in:custom,1,2,3,4,5,6,7,8,9,10,11,12'],
        ]);
        $filters = $this->keepEnabledStatusFilter($filters);

        $filters['period'] = $request->input('period', 'all_time');
        $filters['year'] = (int) ($request->input('year', $request->input('filter_year', now()->year)));
        $filters['filter_year'] = $filters['year'];

        if ($request->filled('start_date') === false && $request->filled('end_date') === false) {
            $period = $filters['period'];
            $year = $filters['year'];

            if ($period === 'this_month') {
                $start = now()->setYear($year)->startOfMonth();
                $end = now()->setYear($year)->endOfMonth();
            } elseif ($period === 'last_month') {
                $start = now()->setYear($year)->subMonth()->startOfMonth();
                $end = now()->setYear($year)->subMonth()->endOfMonth();
            } elseif ($period === 'last_3_months') {
                $start = now()->setYear($year)->subMonths(2)->startOfMonth();
                $end = now()->setYear($year)->endOfMonth();
            } elseif ($period === 'this_year') {
                $start = now()->setYear($year)->startOfYear();
                $end = now()->setYear($year)->endOfYear();
            } else {
                $start = null;
                $end = null;
            }

            if ($start !== null && $end !== null) {
                $filters['start_date'] = $start->toDateString();
                $filters['end_date'] = $end->toDateString();
            }
        }

        $categoryOptions = ComplaintCategory::query()
            ->orderBy('name')
            ->get();

        $dashboard = $analytics->getDashboardData($filters);

        $staffOptions = $request->validate([
            'staff_page' => ['nullable', 'integer', 'min:1'],
            'staff_sort' => ['nullable', 'in:name,designation,assigned_tickets,open_tickets,oldest_open_ticket_age_days,resolved_tickets,acknowledgment_average_days,handling_average_days,rating_average'],
            'staff_direction' => ['nullable', 'in:asc,desc'],
        ]);
        $staffSort = $staffOptions['staff_sort'] ?? 'assigned_tickets';
        $staffDirection = $staffOptions['staff_direction'] ?? 'desc';
        $allStaffRows = collect($dashboard['performanceMetrics']['handler_rows'])
            ->sort(function ($left, $right) use ($staffSort, $staffDirection) {
                $comparison = in_array($staffSort, ['name', 'designation'], true)
                    ? strnatcasecmp($left[$staffSort], $right[$staffSort])
                    : ($left[$staffSort] ?? -1) <=> ($right[$staffSort] ?? -1);

                if ($comparison !== 0) {
                    return $staffDirection === 'asc' ? $comparison : -$comparison;
                }

                $openTicketOrder = $right['open_tickets'] <=> $left['open_tickets'];
                if ($openTicketOrder !== 0) {
                    return $openTicketOrder;
                }

                $nameOrder = strcmp($left['name'], $right['name']);

                return $nameOrder !== 0 ? $nameOrder : $left['user_id'] <=> $right['user_id'];
            })->values();
        $staffPage = min((int) ($staffOptions['staff_page'] ?? 1), max(1, (int) ceil($allStaffRows->count() / 10)));
        $staffRows = new LengthAwarePaginator($allStaffRows->forPage($staffPage, 10)->values(), $allStaffRows->count(), 10, $staffPage, [
            'path' => $request->url(),
            'pageName' => 'staff_page',
            'query' => $request->except('staff_page'),
            'fragment' => 'staff',
        ]);

        return view('admin.analytics.dashboard', [
            'staffRows' => $staffRows,
            'staffSort' => $staffSort,
            'staffDirection' => $staffDirection,
            'filters' => $filters,
            'categoryOptions' => $categoryOptions,
            'dashboard' => $dashboard,
            'unitOptions' => \App\Models\Recipient::query()
                ->whereNotNull('unit')
                ->where('unit', '<>', '')
                ->distinct()
                ->orderBy('unit')
                ->pluck('unit'),
        ]);
    }

    public function exportPdf(Request $request, AnalyticsService $analytics)
    {
        $filters = $this->validatedExportFilters($request);

        $reportData = $analytics->getReportData($filters);
        $fileName = 'analytics-report-' . now()->format('YmdHis') . '.pdf';

        // Only the parts the admin ticked are printed; a plain link prints all of them.
        $sections = array_values(array_intersect(array_keys(self::REPORT_SECTIONS), (array) $request->input('sections', array_keys(self::REPORT_SECTIONS))));

        if ($sections === []) {
            return back()->withErrors(['sections' => 'Choose at least one part of the report to generate.']);
        }

        $pdf = Pdf::loadView('admin.analytics.report', [
            'reportData' => $reportData,
            'filters' => $filters,
            'sections' => $sections,
            'preparedBy' => $request->user()?->table_name,
        ])->setPaper([0, 0, 612, 936]);

        return $pdf->download($fileName);
    }

    public function exportExcel(Request $request, AnalyticsService $analytics)
    {
        $filters = $this->validatedExportFilters($request);

        $reportData = $analytics->getReportData($filters);
        $fileName = 'analytics-report-' . now()->format('YmdHis') . '.xlsx';

        return Excel::download(new AnalyticsReportExport($reportData), $fileName);
    }

    /**
     * @return array<string, mixed>
     */
    protected function validatedExportFilters(Request $request): array
    {
        $request->mergeIfMissing([
            'year' => now()->year,
            'filter_year' => now()->year,
            'period' => 'all_time',
        ]);

        $filters = $request->validate([
            'start_date' => ['nullable', 'date'],
            'end_date' => ['nullable', 'date', 'after_or_equal:start_date'],
            'category_id' => ['nullable', 'exists:complaint_categories,id'],
            'classification' => ['nullable', 'in:needs_resolution,informational,invalid,unclassified'],
            'status' => ['nullable', 'in:submitted,needs_clarification,assigned,in_progress,escalated,referred,resolved,closed'],
            'unit' => ['nullable', 'string', 'max:255'],
            'recipient_id' => ['nullable', 'exists:users,id'],
            'year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'filter_year' => ['nullable', 'integer', 'min:2020', 'max:2100'],
            'period' => ['nullable', 'in:all_time,this_month,last_month,last_3_months,this_year,custom_range'],
            'date_range' => ['nullable', 'string'],
        ]);
        $filters = $this->keepEnabledStatusFilter($filters);

        $period = $request->input('period', $request->input('date_range', 'all_time'));
        $year = (int) $request->input('year', $request->input('filter_year', now()->year));

        $filters['period'] = $period;
        $filters['year'] = $year;
        $filters['filter_year'] = $year;

        if ($request->filled('start_date') === false && $request->filled('end_date') === false && $period !== 'all_time') {
            if ($period === 'this_month') {
                $start = now()->setYear($year)->startOfMonth();
                $end = now()->setYear($year)->endOfMonth();
            } elseif ($period === 'last_month') {
                $start = now()->setYear($year)->subMonth()->startOfMonth();
                $end = now()->setYear($year)->subMonth()->endOfMonth();
            } elseif ($period === 'last_3_months') {
                $start = now()->setYear($year)->subMonths(2)->startOfMonth();
                $end = now()->setYear($year)->endOfMonth();
            } else {
                $start = now()->setYear($year)->startOfYear();
                $end = now()->setYear($year)->endOfYear();
            }

            $filters['start_date'] = $start->toDateString();
            $filters['end_date'] = $end->toDateString();
        }

        return $filters;
    }

    /**
     * Status is a display filter only for Needs Resolution and Unclassified tickets.
     */
    protected function keepEnabledStatusFilter(array $filters): array
    {
        $classification = $filters['classification'] ?? null;
        if (in_array($classification, [\App\Models\Ticket::CLASSIFICATION_NEEDS_RESOLUTION, 'unclassified'], true) === false
            || ($classification === 'unclassified'
                && filled($filters['status'] ?? null) === true
                && in_array($filters['status'], \App\Models\Ticket::UNCLASSIFIED_DISPLAY_STATUSES, true) === false)) {
            unset($filters['status']);
        }

        return $filters;
    }
}
