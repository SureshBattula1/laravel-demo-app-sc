<?php

namespace App\Http\Controllers;

use App\Exports\HolidaysExport;
use App\Models\Holiday;
use App\Services\AcademicYearContext;
use App\Services\CsvExportService;
use App\Services\ExportService;
use App\Services\PdfExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Maatwebsite\Excel\Facades\Excel;

class HolidayController extends Controller
{
    public function __construct(
        protected AcademicYearContext $academicYearContext
    ) {}

    /**
     * Get all holidays with role-based filtering
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::user();
            $query = Holiday::with(['branch', 'createdBy']);
            $academicYearId = $this->academicYearContext->id(false);

            // Restrict to company holidays only: holidays in user's accessible branches (no National/State or branch-null)
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (empty($accessibleBranchIds)) {
                    $query->whereRaw('1 = 0'); // no branches = no holidays
                } else {
                    $query->whereIn('branch_id', $accessibleBranchIds);
                }
            }

            // Apply filters
            if ($request->has('type')) {
                $query->where('type', $request->type);
            }

            if ($academicYearId) {
                $query->where('academic_year_id', (int) $academicYearId);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->filled('from_date') || $request->filled('to_date')) {
                $query->inDateRange(
                    $request->input('from_date', '1000-01-01'),
                    $request->input('to_date', '9999-12-31')
                );
            }

            if ($request->has('month')) {
                $month = $request->month;
                $query->where(function ($q) use ($month) {
                    $q->whereRaw('MONTH(start_date) = ?', [$month])
                        ->orWhereRaw('MONTH(end_date) = ?', [$month]);
                });
            }

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "{$search}%")
                        ->orWhere('description', 'like', "{$search}%");
                });
            }

            // OPTIMIZED: Add pagination and calculate duration in SQL
            $perPage = $request->get('per_page', 25);
            $page = $request->get('page', 1);

            $holidays = $query->orderBy('start_date', 'asc')->paginate($perPage, ['*'], 'page', $page);

            // Duration is computed via model accessor; branch_name appended from model

            return response()->json([
                'success' => true,
                'data' => $holidays->items(),
                'meta' => [
                    'current_page' => $holidays->currentPage(),
                    'per_page' => $holidays->perPage(),
                    'total' => $holidays->total(),
                    'last_page' => $holidays->lastPage(),
                    'from' => $holidays->firstItem(),
                    'to' => $holidays->lastItem(),
                    'has_more_pages' => $holidays->hasMorePages(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get holidays error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch holidays',

            ], 500);
        }
    }

    /**
     * Create new holiday (Admin only)
     */
    public function store(Request $request)
    {
        try {
            $user = Auth::user();
            if (! in_array($user->role, ['SuperAdmin', 'BranchAdmin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied. Only administrators can create holidays.',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'start_date' => 'required|date',
                'end_date' => 'required|date|after_or_equal:start_date',
                'type' => 'required|in:National,State,School,Optional,Restricted,Event',
                'color' => 'nullable|string|max:20',
                'branch_id' => 'nullable|exists:branches,id',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'is_recurring' => 'boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Use academic_year_id from request body (form selection) or fall back to context/toolbar
            $academicYearId = $request->filled('academic_year_id')
                ? (int) $request->academic_year_id
                : $this->academicYearContext->id(false);
            $academicYearModel = $academicYearId
                ? \App\Models\AcademicYear::query()->find($academicYearId)
                : null;
            $academicYearName = $academicYearModel?->name;

            DB::beginTransaction();

            // Branch admin can only create for their branch
            $branchId = $request->branch_id;
            if ($user->role === 'BranchAdmin') {
                $branchId = $user->branch_id;
            }

            $title = strip_tags($request->title);
            $startDate = $request->start_date;

            $branch = $branchId ? \App\Models\Branch::find($branchId) : null;
            $holiday = Holiday::create([
                'branch_id' => $branchId ?: 1, // Default to branch 1 if null (for old schema)
                'school_id' => $branch ? $branch->school_id : null,
                'name' => $title, // Old schema column
                'title' => $title,
                'date' => $startDate, // Old schema column
                'description' => $request->description ?: '', // Empty string instead of null
                'start_date' => $startDate,
                'end_date' => $request->end_date,
                'type' => $request->type,
                'color' => $request->color ?: $this->getDefaultColor($request->type),
                'is_recurring' => $request->boolean('is_recurring', false),
                'academic_year_id' => $academicYearId ? (int) $academicYearId : null,
                'academic_year' => $academicYearName,
                'is_active' => $request->boolean('is_active', true),
                'created_by' => $user->id,
            ]);

            DB::commit();

            Log::info('Holiday created', ['holiday_id' => $holiday->id, 'user_id' => $user->id]);

            return response()->json([
                'success' => true,
                'message' => 'Holiday created successfully',
                'data' => $holiday->load(['branch', 'createdBy']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create holiday error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create holiday',
            ], 500);
        }
    }

    /**
     * Get single holiday
     */
    public function show($id)
    {
        try {
            $holiday = Holiday::with(['branch', 'createdBy'])->findOrFail($id);
            if ($holiday->branch_id && ! $this->canAccessBranch(request(), (int) $holiday->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Holiday not found',
                ], 404);
            }
            $holiday->append('duration');

            return response()->json([
                'success' => true,
                'data' => $holiday,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Holiday not found',
            ], 404);
        }
    }

    /**
     * Update holiday (Admin only, with ownership check)
     */
    public function update(Request $request, $id)
    {
        try {
            $user = Auth::user();
            $holiday = Holiday::findOrFail($id);

            if ($holiday->branch_id && ! $this->canAccessBranch($request, (int) $holiday->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This permission is disabled for this branch',
                ], 403);
            }

            // Check permissions
            if ($user->role === 'BranchAdmin' && $holiday->branch_id !== $user->branch_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'You can only edit holidays for your branch',
                ], 403);
            }

            if (! in_array($user->role, ['SuperAdmin', 'BranchAdmin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'title' => 'sometimes|string|max:255',
                'start_date' => 'sometimes|date',
                'end_date' => 'sometimes|date|after_or_equal:start_date',
                'type' => 'sometimes|in:National,State,School,Optional,Restricted,Event',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'is_active' => 'sometimes|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $updateData = $request->only([
                'title', 'description', 'start_date', 'end_date',
                'type', 'color', 'is_recurring', 'is_active', 'academic_year_id',
            ]);

            if ($request->has('academic_year_id')) {
                $ayId = $request->academic_year_id ? (int) $request->academic_year_id : null;
                $updateData['academic_year_id'] = $ayId;
                $updateData['academic_year'] = $ayId
                    ? (\App\Models\AcademicYear::query()->find($ayId)?->name ?? null)
                    : null;
            }

            foreach (['title', 'description'] as $field) {
                if (isset($updateData[$field])) {
                    $updateData[$field] = strip_tags($updateData[$field]);
                }
            }

            // Also update old schema columns for compatibility
            if (isset($updateData['title'])) {
                $updateData['name'] = $updateData['title'];
            }
            if (isset($updateData['start_date'])) {
                $updateData['date'] = $updateData['start_date'];
            }

            $holiday->update($updateData);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Holiday updated successfully',
                'data' => $holiday->fresh(['branch', 'createdBy']),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update holiday',
            ], 500);
        }
    }

    /**
     * Delete holiday (SuperAdmin only)
     */
    public function destroy($id)
    {
        try {
            $user = Auth::user();

            if ($user->role !== 'SuperAdmin') {
                return response()->json([
                    'success' => false,
                    'message' => 'Only Super Admin can delete holidays',
                ], 403);
            }

            $holiday = Holiday::findOrFail($id);
            if ($holiday->branch_id && ! $this->canAccessBranch(request(), (int) $holiday->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This permission is disabled for this branch',
                ], 403);
            }
            $holiday->delete();

            return response()->json([
                'success' => true,
                'message' => 'Holiday deleted successfully',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete holiday',
            ], 500);
        }
    }

    /**
     * Get calendar data for a specific month
     */
    public function getCalendarData($year, $month)
    {
        try {
            $startDate = date('Y-m-01', strtotime("$year-$month-01"));
            $endDate = date('Y-m-t', strtotime("$year-$month-01"));

            $query = Holiday::active()
                ->with(['branch'])
                ->inDateRange($startDate, $endDate);

            $this->applyHolidayBranchScope($query, request());

            $holidays = $query->orderBy('start_date')->get();

            return response()->json([
                'success' => true,
                'data' => $holidays->map(fn (Holiday $h) => $this->calendarItem($h))->values(),
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load calendar data',
            ], 500);
        }
    }

    /**
     * Get upcoming holidays
     */
    public function getUpcoming(Request $request)
    {
        try {
            $user = Auth::user();
            $limit = $request->get('limit', 10);

            $query = Holiday::active()->upcoming();

            $this->applyHolidayBranchScope($query, $request);

            $holidays = $query->orderBy('start_date', 'asc')
                ->limit($limit)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $holidays,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load upcoming holidays',
            ], 500);
        }
    }

    /**
     * Company holidays only: restrict to the user's accessible branches.
     * Parents usually have no branch of their own, so they see their children's branches.
     */
    private function applyHolidayBranchScope($query, Request $request): void
    {
        $branchIds = $this->permissionScopedBranchIds($request);
        if ($branchIds === 'all') {
            return;
        }

        $user = $request->user();
        if (empty($branchIds) && $user && $user->role === 'Parent') {
            $branchIds = DB::table('students')
                ->where('parent_id', $user->id)
                ->whereNotNull('branch_id')
                ->distinct()
                ->pluck('branch_id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        empty($branchIds) ? $query->whereRaw('1 = 0') : $query->whereIn('branch_id', $branchIds);
    }

    /** Calendar payload with plain Y-m-d dates (avoids timezone shifts in clients). */
    private function calendarItem(Holiday $holiday): array
    {
        return [
            'id' => $holiday->id,
            'title' => $holiday->title ?: $holiday->name,
            'description' => $holiday->description ?: null,
            'start_date' => $holiday->start_date?->format('Y-m-d'),
            'end_date' => ($holiday->end_date ?? $holiday->start_date)?->format('Y-m-d'),
            'type' => $holiday->type,
            'color' => $holiday->color ?: $this->getDefaultColor($holiday->type),
            'duration' => $holiday->duration,
            'is_recurring' => (bool) $holiday->is_recurring,
            'branch_name' => $holiday->branch_name,
        ];
    }

    /**
     * Get default color for holiday type
     */
    private function getDefaultColor($type): string
    {
        return match ($type) {
            'National' => '#FF5733',
            'State' => '#FFA500',
            'School' => '#3498DB',
            'Optional' => '#9B59B6',
            'Restricted' => '#95A5A6',
            'Event' => '#16A085',
            default => '#3498DB'
        };
    }

    // Academic year context is resolved centrally via AcademicYearContext (Option A)

    /**
     * Export holidays data
     * Supports Excel, PDF, and CSV formats with filtering
     */
    public function export(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'format' => 'required|in:excel,pdf,csv',
                'columns' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Build query with same filters as index method
            $query = $this->buildHolidayQuery($request);

            // Get all matching records
            $holidays = \App\Support\ExportSelection::constrain($query->get(), $request);

            // Transform data for export
            $exportData = collect($holidays)->map(function ($holiday) {
                $createdByName = '';
                if ($holiday->createdBy) {
                    $createdByName = $holiday->createdBy->first_name.' '.$holiday->createdBy->last_name;
                }

                // Calculate duration
                $duration = $holiday->start_date->diffInDays($holiday->end_date) + 1;

                return [
                    'id' => $holiday->id,
                    'title' => $holiday->title,
                    'start_date' => $holiday->start_date,
                    'end_date' => $holiday->end_date,
                    'duration' => $duration,
                    'type' => $holiday->type,
                    'branch_name' => $holiday->branch->name ?? 'All Branches',
                    'description' => $holiday->description ?? '',
                    'academic_year' => $holiday->academic_year,
                    'is_recurring' => $holiday->is_recurring,
                    'color' => $holiday->color,
                    'is_active' => $holiday->is_active,
                    'created_by_name' => $createdByName,
                    'created_at' => $holiday->created_at,
                ];
            });

            $format = $request->format;
            $columns = $request->columns;

            return match ($format) {
                'excel' => $this->exportExcel($exportData, $columns),
                'pdf' => $this->exportPdf($exportData, $columns),
                'csv' => $this->exportCsv($exportData, $columns),
            };

        } catch (\Exception $e) {
            Log::error('Export holidays error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to export holidays',

            ], 500);
        }
    }

    /**
     * Build holiday query with filters (reusable for index and export)
     */
    protected function buildHolidayQuery(Request $request)
    {
        $query = Holiday::with(['branch', 'createdBy']);
        $academicYearId = $this->academicYearContext->id(false);

        // Restrict to company holidays only (branches accessible to user)
        $accessibleBranchIds = $this->permissionScopedBranchIds($request);
        if ($accessibleBranchIds !== 'all') {
            if (empty($accessibleBranchIds)) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('branch_id', $accessibleBranchIds);
            }
        }

        // Filter by type
        if ($request->has('type') && $request->type !== '') {
            $query->where('type', $request->type);
        }

        if ($academicYearId) {
            $query->where('academic_year_id', (int) $academicYearId);
        }

        // Filter by active status
        if ($request->has('is_active') && $request->is_active !== '') {
            $query->where('is_active', $request->boolean('is_active'));
        }

        // Inclusive start-to-end date range
        if ($request->filled('from_date') || $request->filled('to_date')) {
            $query->inDateRange(
                $request->input('from_date', '1000-01-01'),
                $request->input('to_date', '9999-12-31')
            );
        }

        // Filter by month
        if ($request->has('month') && $request->month !== '') {
            $month = $request->month;
            $query->where(function ($q) use ($month) {
                $q->whereRaw('MONTH(start_date) = ?', [$month])
                    ->orWhereRaw('MONTH(end_date) = ?', [$month]);
            });
        }

        // OPTIMIZED Global search - prefix search for better index usage
        if ($request->has('search') && $request->search !== '') {
            $searchTerm = strip_tags($request->search);
            $query->where(function ($q) use ($searchTerm) {
                $q->where('title', 'like', "{$searchTerm}%")
                    ->orWhere('description', 'like', "{$searchTerm}%");
            });
        }

        return $query;
    }

    /**
     * Export to Excel
     */
    protected function exportExcel($data, ?array $columns)
    {
        $export = new HolidaysExport($data, $columns);
        $filename = (new ExportService('holidays'))->generateFilename('xlsx');

        return Excel::download($export, $filename);
    }

    /**
     * Export to PDF
     */
    protected function exportPdf($data, ?array $columns)
    {
        $pdfService = new PdfExportService('holidays');

        if ($columns) {
            $pdfService->setColumns($columns);
        }

        // Use A3 paper for holidays to accommodate more columns
        $pdfService->setPaperSize('a3');
        $pdfService->setOrientation('landscape');

        $pdf = $pdfService->generate($data, 'Holidays Report');
        $filename = (new ExportService('holidays'))->generateFilename('pdf');

        return $pdf->download($filename);
    }

    /**
     * Export to CSV
     */
    protected function exportCsv($data, ?array $columns)
    {
        $csvService = new CsvExportService('holidays');

        if ($columns) {
            $csvService->setColumns($columns);
        }

        $filename = (new ExportService('holidays'))->generateFilename('csv');

        return $csvService->generate($data, $filename);
    }
}
