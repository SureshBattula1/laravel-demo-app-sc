<?php

namespace App\Http\Controllers;

use App\Http\Traits\PaginatesAndSorts;
use App\Models\FeeDue;
use App\Models\FeePayment;
use App\Models\FeeStructure;
use App\Models\StudentTransport;
use App\Services\AcademicYearContext;
use App\Services\StudentTransportFeeSyncService;
use App\Support\StudentEnrollmentScope;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class FeeController extends Controller
{
    use PaginatesAndSorts;

    public function __construct(
        protected AcademicYearContext $academicYearContext
    ) {}

    // Fee Structures with server-side pagination
    public function indexStructures(Request $request)
    {
        try {
            $query = FeeStructure::with(['branch', 'creator']);
            // Use academic_year_id from request if provided, otherwise from context
            $academicYearId = $request->filled('academic_year_id')
                ? (int) $request->academic_year_id
                : $this->academicYearContext->id(false);

            // 🔥 APPLY SCHOOL FILTERING - School-level isolation
            $schoolId = $this->getCurrentSchoolId($request);
            if ($schoolId) {
                $query->where('school_id', $schoolId);
            }

            // 🔥 APPLY BRANCH FILTERING - Restrict to accessible branches
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $query->whereIn('branch_id', $accessibleBranchIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            // Apply branch filter from advanced search when provided
            if ($request->filled('branch_id')) {
                $requestedBranchId = (int) $request->branch_id;
                if ($accessibleBranchIds === 'all') {
                    $query->where('branch_id', $requestedBranchId);
                } elseif (is_array($accessibleBranchIds) && in_array($requestedBranchId, $accessibleBranchIds)) {
                    $query->where('branch_id', $requestedBranchId);
                }
            }

            if ($request->has('grade')) {
                $query->where('grade', $request->grade);
            }

            if ($academicYearId) {
                $query->where('academic_year_id', (int) $academicYearId);
            }

            if ($request->has('fee_type')) {
                $query->where('fee_type', $request->fee_type);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('grade', 'like', "{$search}%")
                        ->orWhere('fee_type', 'like', "{$search}%")
                        ->orWhere('academic_year', 'like', "{$search}%");
                });
            }

            // Define sortable columns
            $sortableColumns = ['id', 'grade', 'fee_type', 'amount', 'academic_year', 'due_date', 'is_active', 'created_at'];

            // Apply pagination and sorting (default: 25 per page)
            $structures = $this->paginateAndSort($query, $request, $sortableColumns, 'grade', 'asc');

            // Resolve branch-specific grade labels in one query (grades are per branch)
            $items = collect($structures->items());
            $pairs = $items->filter(fn ($f) => $f->branch_id !== null && $f->grade !== null && $f->grade !== '')
                ->map(fn ($f) => ['branch_id' => $f->branch_id, 'value' => (string) $f->grade])
                ->unique(fn ($p) => $p['branch_id'].'|'.$p['value'])
                ->values();
            $gradeLabels = [];
            if ($pairs->isNotEmpty()) {
                $gradeQuery = DB::table('grades')->select('branch_id', 'value', 'label');
                $gradeQuery->where(function ($q) use ($pairs) {
                    foreach ($pairs as $p) {
                        $q->orWhere(function ($q2) use ($p) {
                            $q2->where('branch_id', $p['branch_id'])->where('value', $p['value']);
                        });
                    }
                });
                $gradeLabels = $gradeQuery->get()->keyBy(fn ($g) => $g->branch_id.'|'.$g->value)->map(fn ($g) => $g->label)->toArray();
            }

            // Map data: fee_type fallback and branch-specific grade_label
            $data = $items->map(function ($fee) use ($gradeLabels) {
                if (empty($fee->fee_type)) {
                    $fee->fee_type = 'General Fee';
                }
                $key = $fee->branch_id.'|'.$fee->grade;
                $fee->grade_label = $gradeLabels[$key] ?? ('Grade '.$fee->grade);

                return $fee;
            });

            // Return standardized paginated response
            return response()->json([
                'success' => true,
                'message' => 'Fee structures retrieved successfully',
                'data' => $data,
                'meta' => [
                    'current_page' => $structures->currentPage(),
                    'per_page' => $structures->perPage(),
                    'total' => $structures->total(),
                    'last_page' => $structures->lastPage(),
                    'from' => $structures->firstItem(),
                    'to' => $structures->lastItem(),
                    'has_more_pages' => $structures->hasMorePages(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching fee structures: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error fetching fee structures',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Store a newly created fee structure
     *
     * NOTE: This method accepts optional breakdown fields (tuition_fee, admission_fee, etc.)
     * These fields are stored in the database but are optional. The main 'amount' field
     * is the primary fee amount. Breakdown fields can be used for detailed fee reporting.
     */
    public function storeStructure(Request $request)
    {
        // Validate the year being assigned to the structure (form body), not only the toolbar year.
        $targetAcademicYearId = $request->filled('academic_year_id')
            ? (int) $request->academic_year_id
            : null;
        $this->academicYearContext->rejectIfPastForId(
            $targetAcademicYearId,
            'Creating fee structure is not allowed for past academic years.'
        );

        DB::beginTransaction();
        try {
            // Use academic_year_id from request if provided, otherwise from context
            $academicYearId = $targetAcademicYearId ?? $this->academicYearContext->id(false);
            $academicYearName = $academicYearId
                ? (\App\Models\AcademicYear::query()->where('id', (int) $academicYearId)->value('name') ?? null)
                : null;

            $validator = Validator::make($request->all(), [
                'branch_id' => 'required|exists:branches,id',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'grade' => 'required|string|max:50',
                'fee_type' => 'required|string|max:255',
                'amount' => 'required|numeric|min:0',
                'due_date' => 'nullable|date',
                'description' => 'nullable|string',
                'is_recurring' => 'boolean',
                'recurrence_period' => 'nullable|string|in:Monthly,Quarterly,Annually',
                'is_active' => 'boolean',
                // Optional breakdown fields
                'tuition_fee' => 'nullable|numeric|min:0',
                'admission_fee' => 'nullable|numeric|min:0',
                'exam_fee' => 'nullable|numeric|min:0',
                'library_fee' => 'nullable|numeric|min:0',
                'transport_fee' => 'nullable|numeric|min:0',
                'sports_fee' => 'nullable|numeric|min:0',
                'lab_fee' => 'nullable|numeric|min:0',
                'other_fees' => 'nullable|array',
                'total_amount' => 'nullable|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Tenant guard.
            if (! $this->canManageBranch($request, (int) $request->branch_id)) {
                DB::rollBack();

                return response()->json(['success' => false, 'message' => 'You do not have access to this branch'], 403);
            }

            $branch = \App\Models\Branch::find($request->branch_id);
            $structure = FeeStructure::create([
                ...$request->all(),
                'school_id' => $branch ? $branch->school_id : null,
                'created_by' => $request->user()->id,
                'academic_year_id' => $academicYearId ? (int) $academicYearId : null,
                'academic_year' => $academicYearName,
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'data' => $structure->load(['branch', 'creator']),
                'message' => 'Fee structure created successfully',
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating fee structure: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error creating fee structure',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function updateStructure(Request $request, string $id)
    {
        DB::beginTransaction();
        try {
            $structure = FeeStructure::findOrFail($id);

            // Tenant guard.
            if (! $this->canManageBranch($request, (int) $structure->branch_id)) {
                return response()->json(['success' => false, 'message' => 'Fee structure not found'], 404);
            }

            // Prevent editing a fee structure once any payments exist for it.
            if ($structure->payments()->count() > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot edit fee structure with existing payments',
                ], 422);
            }

            // Use academic_year_id from request if provided, otherwise keep existing
            $academicYearId = $request->filled('academic_year_id')
                ? (int) $request->academic_year_id
                : ($structure->academic_year_id ?? $this->academicYearContext->id(false));

            $this->academicYearContext->rejectIfPastForId(
                $academicYearId ? (int) $academicYearId : null,
                'Updating fee structure is not allowed for past academic years.'
            );
            $academicYearName = $academicYearId
                ? (\App\Models\AcademicYear::query()->where('id', (int) $academicYearId)->value('name') ?? null)
                : $structure->academic_year;

            $validator = Validator::make($request->all(), [
                'grade' => 'string|max:50',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'fee_type' => 'string|max:255',
                'amount' => 'numeric|min:0',
                'due_date' => 'nullable|date',
                'description' => 'nullable|string',
                'is_recurring' => 'boolean',
                'recurrence_period' => 'nullable|string|in:Monthly,Quarterly,Annually',
                'is_active' => 'boolean',
                // Optional breakdown fields
                'tuition_fee' => 'nullable|numeric|min:0',
                'admission_fee' => 'nullable|numeric|min:0',
                'exam_fee' => 'nullable|numeric|min:0',
                'library_fee' => 'nullable|numeric|min:0',
                'transport_fee' => 'nullable|numeric|min:0',
                'sports_fee' => 'nullable|numeric|min:0',
                'lab_fee' => 'nullable|numeric|min:0',
                'other_fees' => 'nullable|array',
                'total_amount' => 'nullable|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $structure->update([
                ...$request->all(),
                'academic_year_id' => $academicYearId ? (int) $academicYearId : $structure->academic_year_id,
                'academic_year' => $academicYearName ?? $structure->academic_year,
                'updated_by' => $request->user()->id,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'data' => $structure->load(['branch', 'creator', 'updater']),
                'message' => 'Fee structure updated successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error updating fee structure: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error updating fee structure',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function destroyStructure(Request $request, string $id)
    {
        DB::beginTransaction();
        try {
            $structure = FeeStructure::findOrFail($id);

            // Tenant guard.
            if (! $this->canManageBranch($request, (int) $structure->branch_id)) {
                DB::rollBack();

                return response()->json(['success' => false, 'message' => 'Fee structure not found'], 404);
            }

            if ($structure->payments()->count() > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete fee structure with existing payments',
                ], 422);
            }

            $structure->delete();
            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Fee structure deleted successfully',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error deleting fee structure: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error deleting fee structure',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get payments dashboard overview with date range filtering
     * ✅ OPTIMIZED: Returns aggregated data for dashboard view
     * Supports: today, week, month, custom date range
     */
    public function getTodayPayments(Request $request)
    {
        try {
            // Parse date range from request (similar to DashboardController)
            $dateRange = $this->parsePaymentDateRange($request);
            $fromDate = $dateRange['from'];
            $toDate = $dateRange['to'];
            $period = $request->get('period', 'today');

            // Log for debugging
            Log::info('Payments Dashboard Request', [
                'period' => $period,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'filters' => $request->all(),
            ]);

            // Base query for payments (including Completed and Partial payments)
            // Get branch_id from fee_structure (more reliable than student record)
            $baseQuery = DB::table('fee_payments as fp')
                ->join('users as u', 'fp.student_id', '=', 'u.id')
                ->leftJoin('students as s', 'u.id', '=', 's.user_id')
                ->leftJoin('fee_structures as fs', 'fp.fee_structure_id', '=', 'fs.id')
                ->leftJoin('branches as b', 'fs.branch_id', '=', 'b.id') // Get branch from fee_structure
                ->leftJoin('grades as g', function ($join) {
                    $join->on('s.grade', '=', 'g.value');
                    $join->on('s.branch_id', '=', 'g.branch_id'); // grades are branch-specific: one row per (grade, section)
                })
                ->where('fp.payment_date', '>=', $fromDate)
                ->where('fp.payment_date', '<=', $toDate)
                ->whereIn('fp.payment_status', ['Completed', 'Partial']);

            // Exclude soft-deleted fee structures from dashboard calculations
            $baseQuery->whereNull('fs.deleted_at');

            // 🔥 APPLY SCHOOL FILTERING - Only current school's data
            $schoolId = $this->getCurrentSchoolId($request);
            if ($schoolId) {
                $baseQuery->where(function ($q) use ($schoolId) {
                    $q->where('fp.school_id', $schoolId)
                        ->orWhere('fs.school_id', $schoolId);
                });
            }

            // 🔥 APPLY BRANCH FILTERING - Restrict to accessible branches
            // Use branch_id from fee_structure (more reliable)
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $baseQuery->whereIn('fs.branch_id', $accessibleBranchIds);
                } else {
                    $baseQuery->whereRaw('1 = 0');
                }
            }

            // Filter by branch
            if ($request->has('branch_id') && $request->branch_id) {
                $baseQuery->where('fs.branch_id', $request->branch_id);
            }

            // Filter by academic year (string name) to keep paid aggregation consistent
            if ($request->has('academic_year') && $request->academic_year) {
                $ay = $request->academic_year;
                $baseQuery->where('fs.academic_year', $ay)
                    ->where(function ($q) use ($ay) {
                        $q->where('s.academic_year', $ay)
                            ->orWhereNull('s.academic_year')
                            ->orWhere('s.academic_year', '');
                    });
            }

            // Filter by grade/class
            if ($request->has('grade') && $request->grade) {
                $baseQuery->where('fs.grade', $request->grade);
            }

            // Filter by section
            if ($request->has('section') && $request->section) {
                $section = $request->section;
                $baseQuery->where(function ($q) use ($section) {
                    $q->where('s.section', $section);
                    if (\Illuminate\Support\Facades\Schema::hasTable('student_enrollments')) {
                        $q->orWhereExists(function ($sub) use ($section) {
                            $sub->select(DB::raw(1))
                                ->from('student_enrollments as se_fee')
                                ->whereColumn('se_fee.student_id', 's.id')
                                ->whereColumn('se_fee.academic_year_id', 'fs.academic_year_id')
                                ->where('se_fee.section', $section);
                        });
                    }
                });
            }

            // Filter by payment method
            if ($request->has('payment_method') && $request->payment_method) {
                $baseQuery->where('fp.payment_method', $request->payment_method);
            }

            // ✅ Totals in a SINGLE aggregate query (was 4 separate full-join scans).
            $totals = (clone $baseQuery)->selectRaw(
                'COALESCE(SUM(fp.amount_paid), 0) as total_amount, '
                .'COALESCE(SUM(fp.discount_amount), 0) as total_discount, '
                .'COALESCE(SUM(fp.late_fee), 0) as total_late_fee, '
                .'COUNT(fp.id) as total_count'
            )->first();
            $totalAmount = (float) ($totals->total_amount ?? 0);
            $totalDiscount = (float) ($totals->total_discount ?? 0);
            $totalLateFee = (float) ($totals->total_late_fee ?? 0);
            $totalCount = (int) ($totals->total_count ?? 0);

            // ✅ Get breakdown by payment status
            $byStatus = (clone $baseQuery)
                ->select(
                    'fp.payment_status',
                    DB::raw('COUNT(DISTINCT fp.id) as payment_count'),
                    DB::raw('SUM(fp.amount_paid) as total_amount')
                )
                ->groupBy('fp.payment_status')
                ->orderBy('fp.payment_status')
                ->get()
                ->map(function ($item) {
                    return [
                        'payment_status' => $item->payment_status,
                        'payment_count' => (int) $item->payment_count,
                        'total_amount' => (float) $item->total_amount,
                    ];
                });

            // Log for debugging
            Log::info('Payments Summary', [
                'total_amount' => $totalAmount,
                'total_count' => $totalCount,
                'period' => $period,
                'from_date' => $fromDate,
                'to_date' => $toDate,
                'includes_partial' => true,
            ]);

            // ✅ Get Class/Grade Wise Breakdown (with pending payments)
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);

            // Get paid amounts by grade from payments (including discount and late fee)
            $paidByGrade = (clone $baseQuery)
                ->select(
                    's.grade',
                    DB::raw('COALESCE(g.label, CONCAT("Grade ", s.grade)) as grade_label'),
                    DB::raw('COUNT(DISTINCT fp.id) as payment_count'),
                    DB::raw('SUM(fp.amount_paid) as total_amount'),
                    DB::raw('SUM(COALESCE(fp.discount_amount, 0)) as total_discount'),
                    DB::raw('SUM(COALESCE(fp.late_fee, 0)) as total_late_fee'),
                    DB::raw('COUNT(DISTINCT s.id) as student_count')
                )
                ->groupBy('s.grade', 'g.label')
                ->get()
                ->keyBy('grade');

            // Calculate pending amounts by grade
            // Use subquery to aggregate payments per (fee_structure_id, student_id) to avoid
            // double-counting expected_amount when students have multiple (partial) payments
            // Pending = (fee_amount - total_discount) - amount_paid (late fee not counted)
            $paidAggregateSubquery = DB::table('fee_payments')
                // Include Pending amounts as paid against due.
                // The dashboard "pending_amount" represents remaining due, not approval status.
                ->whereIn('payment_status', ['Completed', 'Partial', 'Pending'])
                ->select(
                    'fee_structure_id',
                    'student_id',
                    DB::raw('SUM(COALESCE(amount_paid, 0)) as amount_paid'),
                    DB::raw('SUM(COALESCE(discount_amount, 0)) as total_discount')
                )
                ->groupBy('fee_structure_id', 'student_id');

            $pendingQuery = DB::table('fee_structures as fs')
                ->join('students as s', function ($join) {
                    $join->where('s.student_status', '=', 'Active')
                        ->where(function ($q) {
                            $q->whereColumn('fs.grade', 's.grade')
                                ->orWhereRaw('fs.grade = CONCAT("Grade ", s.grade)')
                                ->orWhereRaw('s.grade = CONCAT("Grade ", TRIM(fs.grade))')
                                ->orWhereRaw('TRIM(REPLACE(s.grade, "Grade ", "")) = TRIM(fs.grade)')
                                ->orWhereRaw('TRIM(REPLACE(fs.grade, "Grade ", "")) = TRIM(s.grade)');
                        });
                })
                ->where(function ($q) use ($request) {
                    if ($request->has('academic_year') && $request->academic_year) {
                        $ay = $request->academic_year;
                        $q->where('fs.academic_year', $ay)
                            ->where(function ($q2) use ($ay) {
                                $q2->where('s.academic_year', $ay)
                                    ->orWhereNull('s.academic_year')
                                    ->orWhere('s.academic_year', '');
                            });
                    } else {
                        $q->whereColumn('fs.academic_year', 's.academic_year');
                    }
                })
                ->whereColumn('fs.branch_id', 's.branch_id')
                ->leftJoinSub($paidAggregateSubquery, 'paid', function ($join) {
                    $join->on('fs.id', '=', 'paid.fee_structure_id')
                        ->on('s.user_id', '=', 'paid.student_id');
                })
                ->leftJoin('grades as g', 's.grade', '=', 'g.value')
                ->where('fs.is_active', true)
                ->whereNull('fs.deleted_at')
                ->select(
                    's.grade',
                    DB::raw('COALESCE(g.label, CONCAT("Grade ", s.grade)) as grade_label'),
                    DB::raw('COUNT(DISTINCT s.id) as total_students'),
                    DB::raw('SUM(fs.amount) as expected_amount'),
                    DB::raw('SUM(COALESCE(paid.amount_paid, 0)) as paid_amount'),
                    DB::raw('SUM(COALESCE(paid.total_discount, 0)) as total_discount')
                )
                ->groupBy('s.grade', 'g.label');

            // Apply school filtering to pending query
            if ($schoolId) {
                $pendingQuery->where(function ($q) use ($schoolId) {
                    $q->where('fs.school_id', $schoolId)
                        ->orWhere('s.school_id', $schoolId);
                });
            }

            // Apply branch filtering
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $pendingQuery->whereIn('fs.branch_id', $accessibleBranchIds)
                        ->whereIn('s.branch_id', $accessibleBranchIds);
                } else {
                    $pendingQuery->whereRaw('1 = 0');
                }
            }

            // Filter by branch if specified; also use branch's current_academic_year when no academic_year in request
            if ($request->has('branch_id') && $request->branch_id) {
                $pendingQuery->where('fs.branch_id', $request->branch_id)
                    ->where('s.branch_id', $request->branch_id);
                if (! $request->has('academic_year') || ! $request->academic_year) {
                    $branch = \App\Models\Branch::find($request->branch_id);
                    if ($branch && $branch->current_academic_year) {
                        $pendingQuery->where('fs.academic_year', $branch->current_academic_year)
                            ->where(function ($q) use ($branch) {
                                $q->where('s.academic_year', $branch->current_academic_year)
                                    ->orWhereNull('s.academic_year')
                                    ->orWhere('s.academic_year', '');
                            });
                    }
                }
            }

            $pendingByGrade = $pendingQuery->get()->keyBy('grade');

            // Merge paid and pending data
            $allGrades = $paidByGrade->keys()->merge($pendingByGrade->keys())->unique();

            $byGrade = $allGrades->map(function ($grade) use ($paidByGrade, $pendingByGrade) {
                $paid = $paidByGrade->get($grade);
                $pending = $pendingByGrade->get($grade);

                $expectedAmount = $pending ? (float) $pending->expected_amount : 0;
                $totalDiscountPending = $pending ? (float) ($pending->total_discount ?? 0) : 0;
                $paidAmount = $pending ? (float) $pending->paid_amount : 0;
                $expectedAfterDiscount = max(0, $expectedAmount - $totalDiscountPending);
                $pendingAmount = max(0, $expectedAfterDiscount - $paidAmount);

                return [
                    'grade' => $grade,
                    'grade_label' => $paid ? $paid->grade_label : ($pending ? $pending->grade_label : "Grade $grade"),
                    'payment_count' => $paid ? (int) $paid->payment_count : 0,
                    'total_amount' => $paid ? (float) $paid->total_amount : 0,
                    'total_discount' => $paid ? (float) ($paid->total_discount ?? 0) : 0,
                    'total_late_fee' => $paid ? (float) ($paid->total_late_fee ?? 0) : 0,
                    'student_count' => $paid ? (int) $paid->student_count : ($pending ? (int) $pending->total_students : 0),
                    'pending_amount' => round($pendingAmount, 2),
                    'pending_count' => $pendingAmount > 0 ? 1 : 0,
                ];
            })->sortBy('grade')->values();

            // ✅ Get Section Wise Breakdown
            $bySection = (clone $baseQuery)
                ->select(
                    's.grade',
                    DB::raw('COALESCE(g.label, CONCAT("Grade ", s.grade)) as grade_label'),
                    's.section',
                    DB::raw('COUNT(DISTINCT fp.id) as payment_count'),
                    DB::raw('SUM(fp.amount_paid) as total_amount'),
                    DB::raw('COUNT(DISTINCT fp.student_id) as student_count')
                )
                ->whereNotNull('s.section')
                ->whereNotNull('s.grade')
                ->groupBy('s.grade', 'g.label', 's.section')
                ->orderBy('s.grade')
                ->orderBy('s.section')
                ->get()
                ->map(function ($item) {
                    return [
                        'grade' => $item->grade,
                        'grade_label' => $item->grade_label,
                        'section' => $item->section,
                        'payment_count' => (int) $item->payment_count,
                        'total_amount' => (float) $item->total_amount,
                        'student_count' => (int) $item->student_count,
                    ];
                });

            // ✅ Get Branch Wise Breakdown
            // Use branch_id from fee_structure
            $byBranch = (clone $baseQuery)
                ->select(
                    'fs.branch_id',
                    'b.name as branch_name',
                    'b.code as branch_code',
                    DB::raw('COUNT(DISTINCT fp.id) as payment_count'),
                    DB::raw('SUM(fp.amount_paid) as total_amount'),
                    DB::raw('COUNT(DISTINCT fp.student_id) as student_count')
                )
                ->whereNotNull('fs.branch_id')
                ->groupBy('fs.branch_id', 'b.name', 'b.code')
                ->orderBy('b.name')
                ->get()
                ->map(function ($item) {
                    return [
                        'branch_id' => $item->branch_id,
                        'branch_name' => $item->branch_name,
                        'branch_code' => $item->branch_code,
                        'payment_count' => (int) $item->payment_count,
                        'total_amount' => (float) $item->total_amount,
                        'student_count' => (int) $item->student_count,
                    ];
                });

            // ✅ Get Payment Method Breakdown
            $byPaymentMethod = (clone $baseQuery)
                ->select(
                    'fp.payment_method',
                    DB::raw('COUNT(DISTINCT fp.id) as payment_count'),
                    DB::raw('SUM(fp.amount_paid) as total_amount')
                )
                ->groupBy('fp.payment_method')
                ->orderBy('fp.payment_method')
                ->get()
                ->map(function ($item) {
                    return [
                        'payment_method' => $item->payment_method,
                        'payment_count' => (int) $item->payment_count,
                        'total_amount' => (float) $item->total_amount,
                    ];
                });

            return response()->json([
                'success' => true,
                'message' => 'Payments dashboard retrieved successfully (includes Completed and Partial payments)',
                'data' => [
                    'summary' => [
                        'total_amount' => round($totalAmount, 2),
                        'total_discount' => round($totalDiscount, 2),
                        'total_late_fee' => round($totalLateFee, 2),
                        'total_count' => $totalCount,
                        'period' => $period,
                        'from_date' => $fromDate,
                        'to_date' => $toDate,
                        'date' => $fromDate === $toDate ? $fromDate : $fromDate.' to '.$toDate,
                        'includes_partial_payments' => true,
                    ],
                    'by_status' => $byStatus,
                    'by_grade' => $byGrade,
                    'by_section' => $bySection,
                    'by_branch' => $byBranch,
                    'by_payment_method' => $byPaymentMethod,
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching today\'s payments dashboard: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error fetching today\'s payments dashboard',

            ], 500);
        }
    }

    // Fee Payments
    public function indexPayments(Request $request)
    {
        try {
            $query = FeePayment::with([
                'feeStructure:id,fee_type,grade,academic_year,branch_id,amount',
                'feeStructure.branch:id,name',
                'student:id,first_name,last_name,email,phone',
                'creator:id,first_name,last_name',
            ]);

            // 🔥 APPLY SCHOOL FILTERING - School-level isolation
            $schoolId = $this->getCurrentSchoolId($request);
            if ($schoolId) {
                $query->where('school_id', $schoolId);
            }

            // 🔥 APPLY BRANCH FILTERING - Restrict to accessible branches
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $query->whereIn('branch_id', $accessibleBranchIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            // Advanced search: filter by specific branch when requested
            if ($request->filled('branch_id')) {
                $requestedBranchId = (int) $request->branch_id;
                if ($accessibleBranchIds === 'all' || (is_array($accessibleBranchIds) && in_array($requestedBranchId, $accessibleBranchIds, true))) {
                    $query->where('branch_id', $requestedBranchId);
                }
            }

            if ($request->filled('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->filled('payment_status')) {
                $query->where('payment_status', $request->payment_status);
            }

            if ($request->filled('payment_method')) {
                $query->where('payment_method', $request->payment_method);
            }

            if ($request->filled('academic_year_id')) {
                $query->where('academic_year_id', (int) $request->academic_year_id);
            }

            if ($request->filled('from_date')) {
                $query->whereDate('payment_date', '>=', $request->from_date);
            }

            if ($request->filled('to_date')) {
                $query->whereDate('payment_date', '<=', $request->to_date);
            }

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('transaction_id', 'like', "{$search}%")
                        ->orWhere('payment_method', 'like', "{$search}%");
                });
            }

            // Define sortable columns
            $sortableColumns = ['id', 'student_id', 'payment_date', 'amount_paid', 'payment_method', 'payment_status', 'created_at'];

            // Apply pagination and sorting (default: created_at desc)
            $payments = $this->paginateAndSort($query, $request, $sortableColumns, 'created_at', 'desc');

            // Aggregate paid/discount per (student, fee structure) so each row can show a
            // fee-settlement status that is consistent with the remaining balance. A single
            // transaction may be "Completed", but if money is still due on the fee the row
            // should read "Partial" (not "Completed").
            $items = collect($payments->items());
            $aggs = [];
            $pairs = $items
                ->map(fn ($p) => ['s' => $p->student_id, 'f' => $p->fee_structure_id])
                ->unique(fn ($x) => $x['s'].'|'.$x['f'])
                ->values();
            if ($pairs->isNotEmpty()) {
                $rows = DB::table('fee_payments')
                    ->whereNull('deleted_at')
                    ->whereIn('payment_status', ['Completed', 'Partial'])
                    ->where(function ($w) use ($pairs) {
                        foreach ($pairs as $p) {
                            $w->orWhere(function ($x) use ($p) {
                                $x->where('student_id', $p['s'])->where('fee_structure_id', $p['f']);
                            });
                        }
                    })
                    ->select('student_id', 'fee_structure_id',
                        DB::raw('SUM(COALESCE(amount_paid,0)) as paid'),
                        DB::raw('SUM(COALESCE(discount_amount,0)) as disc'))
                    ->groupBy('student_id', 'fee_structure_id')
                    ->get();
                foreach ($rows as $r) {
                    $aggs[$r->student_id.'|'.$r->fee_structure_id] = $r;
                }
            }

            // Map data: ensure fee_type, branch_name, and the derived fee_status / remaining_amount
            $data = $items->map(function ($payment) use ($aggs) {
                if ($payment->feeStructure && empty($payment->feeStructure->fee_type)) {
                    $payment->feeStructure->fee_type = 'General Fee';
                }
                $payment->branch_name = $payment->feeStructure && $payment->feeStructure->branch
                    ? $payment->feeStructure->branch->name
                    : null;

                $agg = $aggs[$payment->student_id.'|'.$payment->fee_structure_id] ?? null;
                $feeAmount = (float) ($payment->feeStructure->amount ?? 0);
                $paid = $agg ? (float) $agg->paid : 0.0;
                $disc = $agg ? (float) $agg->disc : 0.0;
                $remaining = max(0, round($feeAmount - $paid - $disc, 2));
                $payment->remaining_amount = $remaining;

                $txnStatus = $payment->payment_status;
                if (in_array($txnStatus, ['Failed', 'Refunded'], true)) {
                    $payment->fee_status = $txnStatus;
                } elseif ($paid <= 0) {
                    $payment->fee_status = 'Pending';
                } else {
                    $payment->fee_status = $remaining > 0 ? 'Partial' : 'Completed';
                }

                return $payment;
            });

            return response()->json([
                'success' => true,
                'message' => 'Fee payments retrieved successfully',
                'data' => $data,
                'meta' => [
                    'current_page' => $payments->currentPage(),
                    'per_page' => $payments->perPage(),
                    'total' => $payments->total(),
                    'last_page' => $payments->lastPage(),
                    'from' => $payments->firstItem(),
                    'to' => $payments->lastItem(),
                    'has_more_pages' => $payments->hasMorePages(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching fee payments: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error fetching fee payments',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function recordPayment(Request $request)
    {
        DB::beginTransaction();
        try {
            $academicYearId = $this->academicYearContext->id(false);
            $academicYearName = $academicYearId
                ? (\App\Models\AcademicYear::query()->where('id', (int) $academicYearId)->value('name') ?? null)
                : null;

            $validator = Validator::make($request->all(), [
                'fee_structure_id' => 'required|exists:fee_structures,id',
                'student_id' => 'required|exists:users,id',
                'amount_paid' => 'required|numeric|min:0',
                'payment_date' => 'required|date',
                'payment_method' => 'required|string|in:Cash,Card,Online,Cheque,Other',
                'transaction_id' => 'nullable|string',
                'discount_amount' => 'nullable|numeric|min:0',
                'late_fee' => 'nullable|numeric|min:0',
                'payment_status' => 'required|string|in:Pending,Partial,Completed,Failed,Refunded',
                'remarks' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $feeStructure = FeeStructure::find($request->fee_structure_id);

            // Tenant guard: only record payments against a fee structure in a branch the user can manage.
            if (! $feeStructure || ! $this->canManageBranch($request, (int) $feeStructure->branch_id)) {
                DB::rollBack();

                return response()->json(['success' => false, 'message' => 'Fee structure not found'], 404);
            }

            // Identity guard: the student must belong to the same branch as the fee structure
            // (prevents attaching a payment to an unrelated student in another branch).
            $studentRecord = \App\Models\Student::where('user_id', $request->student_id)->first();
            if ($studentRecord && (int) $studentRecord->branch_id !== (int) $feeStructure->branch_id) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'Student does not belong to the branch of this fee structure',
                ], 422);
            }

            $lateFee = (float) ($request->late_fee ?? 0);
            $amountPaid = (float) $request->amount_paid;

            // Overpayment validation: Amount Paid must not exceed Remaining + Late Fee (already paid excludes late fee).
            // lockForUpdate serializes concurrent payments for the same (student, structure) so two
            // requests can't both pass the remaining-balance check and overpay.
            $previousPayments = FeePayment::where('student_id', $request->student_id)
                ->where('fee_structure_id', $request->fee_structure_id)
                ->whereIn('payment_status', ['Completed', 'Partial'])
                ->lockForUpdate()
                ->get();
            $alreadyPaid = (float) $previousPayments->sum('amount_paid');
            $totalDiscount = (float) $previousPayments->sum('discount_amount') + (float) ($request->discount_amount ?? 0);
            $remainingBeforePayment = max(0, (float) $feeStructure->amount - $alreadyPaid - $totalDiscount);
            $maxAllowed = $remainingBeforePayment + $lateFee;

            if ($amountPaid > $maxAllowed) {
                DB::rollBack();

                return response()->json([
                    'success' => false,
                    'message' => 'You entered more than the actual amount. Maximum allowed: ₹'.number_format($maxAllowed, 2).' (Remaining: ₹'.number_format($remainingBeforePayment, 2).' + Late Fee: ₹'.number_format($lateFee, 2).')',
                ], 422);
            }

            // Total collected in this payment (discount applies to fee amount, not this payment)
            $totalAmount = $amountPaid + $lateFee;

            // Keep the `status` column in sync with `payment_status` (the two enums were drifting:
            // payment_status stayed correct while status defaulted to 'Pending').
            $statusMap = [
                'Completed' => 'Paid',
                'Partial' => 'Partial',
                'Pending' => 'Pending',
                'Failed' => 'Cancelled',
                'Refunded' => 'Cancelled',
            ];
            $status = $statusMap[$request->payment_status] ?? 'Pending';

            $branchId = $feeStructure ? (int) $feeStructure->branch_id : null;
            $schoolId = $feeStructure?->school_id
                ?? ($branchId ? \App\Models\Branch::find($branchId)?->school_id : null)
                ?? $this->getCurrentSchoolId($request);
            if ($schoolId !== null) {
                $schoolId = (int) $schoolId;
            }

            $paymentData = [
                'fee_structure_id' => $request->fee_structure_id,
                'student_id' => $request->student_id,
                'branch_id' => $branchId,
                'school_id' => $schoolId,
                'amount_paid' => $request->amount_paid,
                'payment_date' => $request->payment_date,
                'payment_method' => $request->payment_method,
                'transaction_id' => $request->transaction_id,
                'discount_amount' => $request->discount_amount ?? 0,
                'late_fee' => $request->late_fee ?? 0,
                'total_amount' => $totalAmount,
                'payment_status' => $request->payment_status,
                'status' => $status,
                'remarks' => $request->remarks,
                'academic_year_id' => $academicYearId ? (int) $academicYearId : null,
                'academic_year' => $academicYearName,
                'created_by' => $request->user()->id,
            ];

            $payment = FeePayment::create($paymentData);

            // Update corresponding FeeDue record if one exists for this student and structure
            if ($studentRecord) {
                $matchedDue = FeeDue::where('student_id', $studentRecord->id)
                    ->where('fee_structure_id', $request->fee_structure_id)
                    ->lockForUpdate()
                    ->first();

                if ($matchedDue) {
                    $newPaid = (float) $matchedDue->paid_amount + (float) $request->amount_paid;
                    $discountTotal = (float) $previousPayments->sum('discount_amount') + (float) ($request->discount_amount ?? 0);
                    $newBalance = max(0, (float) $matchedDue->original_amount - $newPaid - $discountTotal);
                    $matchedDue->update([
                        'paid_amount' => $newPaid,
                        'balance_amount' => $newBalance,
                        'status' => $newBalance <= 0 ? 'Paid' : 'PartiallyPaid',
                    ]);
                }
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'data' => $payment->load(['feeStructure', 'student', 'creator']),
                'message' => 'Payment recorded successfully',
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error recording payment: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error recording payment',
            ], 500);
        }
    }

    public function getStudentFees(string $studentId)
    {
        try {
            // Get student details to filter fee structures by branch and grade
            // studentId here is actually the user_id
            $student = $this->findStudentForFeeRead($studentId);
            if ($student) {
                $studentId = (string) $student->user_id;
            }

            if ($student && $this->deniesStudentFeeRead(request(), $student)) {
                return $this->studentFeeReadDeniedResponse();
            }

            // If no student record exists, return empty data instead of error
            if (! $student) {
                Log::warning('No student record found for user_id or student id', ['identifier' => $studentId]);

                return response()->json([
                    'success' => true,
                    'data' => [
                        'payments' => [],
                        'pending_fees' => [],
                        'total_paid' => 0,
                        'pending_count' => 0,
                    ],
                    'message' => 'No student record found for this user',
                ]);
            }

            // Log student details for debugging
            Log::info('Getting fees for student', [
                'user_id' => $studentId,
                'student_id' => $student->id,
                'branch_id' => $student->branch_id,
                'grade' => $student->grade,
            ]);

            $academicYearId = request()->attributes->get('academic_year_id') ?? request()->input('academic_year_id');
            $academicYearName = $academicYearId
                ? (\App\Models\AcademicYear::query()->where('id', $academicYearId)->value('name') ?? null)
                : null;

            // OPTIMIZED: Use SQL aggregation - Count completed AND partial payments (scoped to academic year when set)
            $totalPaidQuery = FeePayment::query()
                ->where('student_id', $studentId)
                ->whereIn('payment_status', ['Completed', 'Partial']);
            $this->applyAcademicYearScopeToPayments($totalPaidQuery, $academicYearName, $academicYearId);
            $totalPaid = $totalPaidQuery->sum('total_amount');

            // Check all fee structures for this branch (filter by academic year when toolbar year is set)
            $allBranchFeesQuery = FeeStructure::where('is_active', true)
                ->where('branch_id', $student->branch_id);
            if ($academicYearId && \Illuminate\Support\Facades\Schema::hasColumn('fee_structures', 'academic_year_id')) {
                $allBranchFeesQuery->where('academic_year_id', $academicYearId);
            } elseif ($academicYearName) {
                $allBranchFeesQuery->where('academic_year', $academicYearName);
            }
            $allBranchFees = $allBranchFeesQuery->get();

            Log::info('Fee structures debugging', [
                'student_user_id' => $studentId,
                'student_branch_id' => $student->branch_id,
                'student_grade' => $student->grade,
                'student_grade_type' => gettype($student->grade),
                'total_branch_fees' => $allBranchFees->count(),
                'grades_in_fee_structures' => $allBranchFees->pluck('grade')->unique()->toArray(),
            ]);

            // OPTIMIZED: Get pending fees - Only for student's branch and grade (scoped to academic year when set)
            // Exclude grade-wide generic transport fees so non-transport students are not charged transport
            $pendingQuery = FeeStructure::where('is_active', true)
                ->where('branch_id', $student->branch_id)
                ->whereNotIn('fee_type', ['Transport', 'Transport Fee', 'Hostel', 'Hostel Fee'])
                ->where(function ($q) use ($student) {
                    $q->where('grade', $student->grade)
                        ->orWhere('grade', 'Grade '.$student->grade)
                        ->orWhere('grade', str_replace('Grade ', '', $student->grade));
                });
            if ($academicYearId && \Illuminate\Support\Facades\Schema::hasColumn('fee_structures', 'academic_year_id')) {
                $pendingQuery->where('academic_year_id', $academicYearId);
            } elseif ($academicYearName) {
                $pendingQuery->where('academic_year', $academicYearName);
            }
            $pending = $pendingQuery
                ->get()
                ->map(function ($fee) use ($studentId, $academicYearName, $academicYearId) {
                    if (empty($fee->fee_type)) {
                        $fee->fee_type = 'General Fee';
                    }
                    $amountPaidQuery = FeePayment::query()
                        ->where('student_id', $studentId)
                        ->where('fee_structure_id', $fee->id)
                        ->whereIn('payment_status', ['Completed', 'Partial']);
                    $this->applyAcademicYearScopeToPayments($amountPaidQuery, $academicYearName, $academicYearId);
                    $amountPaid = (float) $amountPaidQuery->sum('amount_paid');
                    $discountQuery = FeePayment::query()
                        ->where('student_id', $studentId)
                        ->where('fee_structure_id', $fee->id)
                        ->whereIn('payment_status', ['Completed', 'Partial']);
                    $this->applyAcademicYearScopeToPayments($discountQuery, $academicYearName, $academicYearId);
                    $discount = (float) $discountQuery->sum('discount_amount');
                    $fee->amount_paid = $amountPaid;
                    $fee->remaining_amount = max(0, (float) $fee->amount - $amountPaid - $discount);

                    return $fee;
                })
                ->filter(fn ($fee) => ($fee->remaining_amount ?? (float) $fee->amount) > 0)
                ->values();

            // Check student-specific transport dues (from fee_dues or active transport assignment)
            $transportDuesQuery = FeeDue::where('student_id', $student->id)
                ->where('fee_type', 'Transport')
                ->whereNull('deleted_at');
            if ($academicYearName) {
                $transportDuesQuery->where(function ($q) use ($academicYearName) {
                    $q->where('academic_year', $academicYearName)
                        ->orWhereNull('academic_year')
                        ->orWhere('academic_year', '');
                });
            }
            $transportDues = $transportDuesQuery->get();

            // Self-heal: If student has active transport in profile/assignment but no fee_due yet, sync immediately
            if ($transportDues->isEmpty() && ($student->transport_required || StudentTransport::where('student_id', $student->user_id)->where('status', 'Active')->exists())) {
                app(StudentTransportFeeSyncService::class)->syncFromStudentProfile($student);
                $transportDues = $transportDuesQuery->get();
            }

            $transportItems = $transportDues->map(function ($due) use ($student) {
                $balance = (float) $due->balance_amount;
                if ($balance <= 0) {
                    return null;
                }

                return (object) [
                    'id' => $due->fee_structure_id ?: $due->id,
                    'fee_structure_id' => $due->fee_structure_id ?: $due->id,
                    'fee_due_id' => $due->id,
                    'grade' => $student->grade,
                    'grade_label' => 'Grade '.$student->grade,
                    'fee_type' => 'Transport Fee',
                    'amount' => (float) $due->original_amount,
                    'amount_paid' => (float) $due->paid_amount,
                    'remaining_amount' => $balance,
                    'due_date' => $due->due_date ? Carbon::parse($due->due_date)->format('Y-m-d') : null,
                    'academic_year' => $due->academic_year,
                    'is_transport' => true,
                ];
            })->filter()->values();

            $pending = $pending->concat($transportItems)->values();

            // Check student-specific hostel dues (from fee_dues)
            $hostelDuesQuery = FeeDue::where('student_id', $student->id)
                ->where('fee_type', 'Hostel')
                ->whereNull('deleted_at');
            if ($academicYearName) {
                $hostelDuesQuery->where(function ($q) use ($academicYearName) {
                    $q->where('academic_year', $academicYearName)
                        ->orWhereNull('academic_year')
                        ->orWhere('academic_year', '');
                });
            }
            $hostelDues = $hostelDuesQuery->get();

            // Self-heal: If student has active hostel in profile but no fee_due yet, sync immediately
            if ($hostelDues->isEmpty() && ($student->hostel_required && (float) $student->hostel_fee > 0)) {
                app(\App\Services\StudentFeeAutoAssignService::class)->syncHostelFee($student);
                $hostelDues = $hostelDuesQuery->get();
            }

            $hostelItems = $hostelDues->map(function ($due) use ($student) {
                $balance = (float) $due->balance_amount;
                if ($balance <= 0) {
                    return null;
                }

                return (object) [
                    'id' => $due->fee_structure_id ?: $due->id,
                    'fee_structure_id' => $due->fee_structure_id ?: $due->id,
                    'fee_due_id' => $due->id,
                    'grade' => $student->grade,
                    'grade_label' => 'Grade '.$student->grade,
                    'fee_type' => 'Hostel Fee',
                    'amount' => (float) $due->original_amount,
                    'amount_paid' => (float) $due->paid_amount,
                    'remaining_amount' => $balance,
                    'due_date' => $due->due_date ? Carbon::parse($due->due_date)->format('Y-m-d') : null,
                    'academic_year' => $due->academic_year,
                    'is_hostel' => true,
                ];
            })->filter()->values();

            $pending = $pending->concat($hostelItems)->values();

            // OPTIMIZED: Get payments with pagination (limit to recent 50, scoped to academic year when set)
            $paymentsQuery = FeePayment::with(['feeStructure', 'creator'])
                ->where('student_id', $studentId);
            $this->applyAcademicYearScopeToPayments($paymentsQuery, $academicYearName, $academicYearId);
            $payments = $paymentsQuery
                ->orderBy('payment_date', 'desc')
                ->limit(50)
                ->get()
                ->map(function ($payment) {
                    // Ensure fee_type is never null in fee_structure relationship
                    if ($payment->feeStructure && empty($payment->feeStructure->fee_type)) {
                        $payment->feeStructure->fee_type = 'General Fee';
                    }

                    return $payment;
                });

            Log::info('Fee data summary', [
                'pending_fees_count' => $pending->count(),
                'payments_count' => $payments->count(),
                'total_paid' => $totalPaid,
                'pending_fee_types' => $pending->pluck('fee_type')->toArray(),
            ]);

            return response()->json([
                'success' => true,
                'data' => [
                    'payments' => $payments,
                    'pending_fees' => $pending,
                    'total_paid' => (float) $totalPaid,
                    'pending_count' => $pending->count(),
                ],
                'message' => 'Student fees retrieved successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching student fees: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error fetching student fees',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    // Show single fee structure
    public function show(Request $request, string $id)
    {
        try {
            $structure = FeeStructure::with(['branch', 'creator', 'updater'])->findOrFail($id);

            // Tenant guard.
            if (! $this->canAccessBranch($request, (int) $structure->branch_id)) {
                return response()->json(['success' => false, 'message' => 'Fee structure not found'], 404);
            }

            // Ensure fee_type is never empty
            if (empty($structure->fee_type)) {
                $structure->fee_type = 'General Fee';
            }

            return response()->json([
                'success' => true,
                'data' => $structure,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching fee structure: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Fee structure not found',
                'error' => $e->getMessage(),
            ], 404);
        }
    }

    // Show single fee payment
    public function showPayment(Request $request, string $id)
    {
        try {
            $payment = FeePayment::with(['feeStructure', 'student', 'creator'])->findOrFail($id);

            // Tenant guard (payment branch, falling back to its fee structure's branch).
            $payBranch = $payment->branch_id ?? $payment->feeStructure?->branch_id;
            if (! $this->canAccessBranch($request, (int) $payBranch)) {
                return response()->json(['success' => false, 'message' => 'Fee payment not found'], 404);
            }

            // Ensure fee_type is never empty in feeStructure relationship
            if ($payment->feeStructure && empty($payment->feeStructure->fee_type)) {
                $payment->feeStructure->fee_type = 'General Fee';
            }

            // Load all past transactions for this student + fee structure
            $pastTransactions = FeePayment::where('student_id', $payment->student_id)
                ->where('fee_structure_id', $payment->fee_structure_id)
                ->orderBy('payment_date', 'asc')
                ->orderBy('created_at', 'asc')
                ->get(['id', 'receipt_number', 'payment_date', 'payment_method', 'amount_paid', 'discount_amount', 'late_fee', 'total_amount', 'payment_status'])
                ->toArray();

            $payment->past_transactions = $pastTransactions;

            // Add student grade name and section for receipt display
            $studentRecord = \App\Models\Student::where('user_id', $payment->student_id)->first();
            if ($studentRecord) {
                $payment->student_grade_label = null;
                $payment->student_section = $studentRecord->section ?? null;
                if (! empty($studentRecord->grade) && ! empty($studentRecord->branch_id)) {
                    $gradeRow = DB::table('grades')
                        ->where('branch_id', $studentRecord->branch_id)
                        ->where('value', $studentRecord->grade)
                        ->first();
                    $payment->student_grade_label = $gradeRow ? $gradeRow->label : ('Grade '.$studentRecord->grade);
                } elseif (! empty($studentRecord->grade)) {
                    $payment->student_grade_label = 'Grade '.$studentRecord->grade;
                }
            } else {
                $payment->student_grade_label = $payment->feeStructure ? ('Grade '.($payment->feeStructure->grade ?? '')) : null;
                $payment->student_section = null;
            }

            return response()->json([
                'success' => true,
                'data' => $payment,
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching fee payment: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Fee payment not found',
                'error' => $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Download a single fee payment receipt as PDF.
     */
    public function downloadReceipt(Request $request, string $id)
    {
        try {
            $payment = FeePayment::with(['feeStructure', 'student', 'creator'])->findOrFail($id);
            $isOwner = (int) $payment->student_id === (int) $request->user()->id;
            if (! $isOwner && ! $request->user()->hasPermission('fees.view')) {
                return response()->json(['success' => false, 'message' => 'You do not have permission to perform this action'], 403);
            }

            // Tenant guard — don't leak another school's receipt PDF. The payer can download their own receipt.
            $payBranch = $payment->branch_id ?? $payment->feeStructure?->branch_id;
            if (! $isOwner && ! $this->canAccessBranch($request, (int) $payBranch)) {
                return response()->json(['success' => false, 'message' => 'Fee payment not found'], 404);
            }

            if ($payment->feeStructure && empty($payment->feeStructure->fee_type)) {
                $payment->feeStructure->fee_type = 'General Fee';
            }

            $studentName = $payment->student
                ? trim(($payment->student->first_name ?? '').' '.($payment->student->last_name ?? ''))
                : 'Student';

            $receiptNumber = $payment->receipt_number ?? ('PAYMENT-'.$payment->id);

            // Student grade/section for receipt (use branch-specific grade label when available)
            $studentGradeLabel = null;
            $studentSection = null;
            $studentRecord = \App\Models\Student::where('user_id', $payment->student_id)->first();
            if ($studentRecord) {
                $studentSection = $studentRecord->section ?? null;
                if (! empty($studentRecord->grade) && ! empty($studentRecord->branch_id)) {
                    $gradeRow = DB::table('grades')
                        ->where('branch_id', $studentRecord->branch_id)
                        ->where('value', (string) $studentRecord->grade)
                        ->first();
                    $studentGradeLabel = $gradeRow ? $gradeRow->label : ('Grade '.$studentRecord->grade);
                } elseif (! empty($studentRecord->grade)) {
                    $studentGradeLabel = 'Grade '.$studentRecord->grade;
                }
            } elseif ($payment->feeStructure && ! empty($payment->feeStructure->grade)) {
                $studentGradeLabel = 'Grade '.$payment->feeStructure->grade;
            }

            // Load all payments for this student & fee structure to show history
            $paymentHistory = FeePayment::where('student_id', $payment->student_id)
                ->where('fee_structure_id', $payment->fee_structure_id)
                ->orderBy('payment_date', 'asc')
                ->orderBy('created_at', 'asc')
                ->get();

            $previousPayments = $paymentHistory->where('id', '!=', $payment->id);
            $alreadyPaid = (float) $paymentHistory->sum('amount_paid');
            $alreadyPaidExcludingCurrent = (float) $previousPayments->sum('amount_paid');
            $totalLateFee = (float) $paymentHistory->sum('late_fee');

            $branding = [];
            if ($studentRecord) {
                $studentRecord->loadMissing(['user', 'branch.school']);
                $branding = app(\App\Services\StudentReportBrandingService::class)
                    ->forStudent($studentRecord, 'PAYMENT RECEIPT');
            } else {
                $branding = [
                    'school' => [
                        'name' => strtoupper(config('app.name', 'School')),
                        'branch_line' => null,
                        'tagline' => '',
                        'address_lines' => [],
                        'logo_data_uri' => null,
                    ],
                    'student' => [
                        'name' => $studentName,
                        'photo_data_uri' => null,
                        'class' => $studentGradeLabel ?? '—',
                        'admission_number' => optional($payment->student)->admission_number ?? '—',
                        'academic_year' => optional($payment->feeStructure)->academic_year ?? '—',
                    ],
                    'report' => [
                        'title' => 'PAYMENT RECEIPT',
                        'academic_year' => optional($payment->feeStructure)->academic_year ?? '—',
                    ],
                    'signatures' => [
                        'class_teacher' => 'Class Teacher',
                        'principal' => 'Principal',
                    ],
                ];
            }

            $html = view('pdf.fee_receipt', array_merge($branding, [
                'payment' => $payment,
                'studentName' => $studentName,
                'studentGradeLabel' => $studentGradeLabel,
                'studentSection' => $studentSection,
                'receiptNumber' => $receiptNumber,
                'previousPayments' => $previousPayments,
                'paymentHistory' => $paymentHistory,
                'alreadyPaid' => $alreadyPaid,
                'alreadyPaidExcludingCurrent' => $alreadyPaidExcludingCurrent,
                'totalLateFee' => $totalLateFee,
                'generatedAt' => now()->format('d M Y'),
            ]))->render();

            $pdf = app('dompdf.wrapper');
            $pdf->loadHTML($html);
            $pdf->setPaper('a4', 'portrait');

            $filename = sprintf('fee-receipt-%s.pdf', str_replace([' ', '#'], ['-', ''], $receiptNumber));

            return $pdf->download($filename);
        } catch (\Exception $e) {
            Log::error('Error generating fee payment receipt PDF: '.$e->getMessage(), [
                'payment_id' => $id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Unable to generate receipt PDF',

            ], 500);
        }
    }

    /**
     * Per-student fee details for a Grade & Section (name, phone, paid, due, status).
     * Mirrors the attendance "Grade & Section" view but for fees.
     */
    public function getStudentFeesByClass(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'branch_id' => 'required|exists:branches,id',
                'grade' => 'required|string',
                'section' => 'nullable|string',
                'academic_year_id' => 'nullable|integer',
            ]);
            if ($validator->fails()) {
                return response()->json(['success' => false, 'message' => 'Validation failed', 'errors' => $validator->errors()], 422);
            }

            $branchId = (int) $request->branch_id;
            if (! $this->canAccessBranch($request, $branchId)) {
                return response()->json(['success' => false, 'message' => 'You do not have access to this branch'], 403);
            }

            $grade = (string) $request->grade;
            $section = $request->filled('section') ? (string) $request->section : null;
            $academicYearId = $request->filled('academic_year_id')
                ? (int) $request->academic_year_id
                : $this->academicYearContext->id(false);

            // Fee structures applicable to this branch + grade (+ academic year). These are shared
            // by all students in the grade; their total is the expected fee per student.
            $structQuery = DB::table('fee_structures')
                ->whereNull('deleted_at')
                ->where('branch_id', $branchId)
                ->where('grade', $grade)
                ->where('is_active', 1);
            if ($academicYearId) {
                $structQuery->where('academic_year_id', $academicYearId);
            }
            $structures = $structQuery->get(['id', 'amount']);
            $structureIds = $structures->pluck('id')->all();
            $totalFee = (float) $structures->sum('amount');

            // Students in this branch/grade(/section)
            $studentQuery = DB::table('students as s')
                ->join('users as u', 's.user_id', '=', 'u.id')
                ->whereNull('s.deleted_at')
                ->where('s.student_status', 'Active')
                ->where('s.branch_id', $branchId);
            StudentEnrollmentScope::whereInClass(
                $studentQuery,
                's',
                $academicYearId ? (int) $academicYearId : null,
                $grade,
                $section
            );
            // Students' own users.phone/mobile is usually empty; the reachable number lives on
            // the students record (father/guardian/emergency). Fall back through them.
            $students = $studentQuery
                ->select('u.id as student_id', 'u.first_name', 'u.last_name', 's.section',
                    DB::raw('NULLIF(TRIM(COALESCE(u.mobile, u.phone, s.father_phone, s.guardian_phone, s.mother_phone, s.emergency_contact_phone)), "") as phone'))
                ->orderBy('u.first_name')
                ->get();

            // Aggregate each student's paid + discount across the applicable structures (one query).
            $paidByStudent = [];
            if (! empty($structureIds) && $students->isNotEmpty()) {
                $rows = DB::table('fee_payments')
                    ->whereNull('deleted_at')
                    ->whereIn('fee_structure_id', $structureIds)
                    ->whereIn('payment_status', ['Completed', 'Partial'])
                    ->whereIn('student_id', $students->pluck('student_id')->all())
                    ->select('student_id',
                        DB::raw('SUM(COALESCE(amount_paid,0)) as paid'),
                        DB::raw('SUM(COALESCE(discount_amount,0)) as disc'))
                    ->groupBy('student_id')
                    ->get();
                foreach ($rows as $r) {
                    $paidByStudent[$r->student_id] = $r;
                }
            }

            $totalPaidAll = 0.0;
            $totalDueAll = 0.0;
            $data = $students->map(function ($s) use ($paidByStudent, $totalFee, &$totalPaidAll, &$totalDueAll) {
                $agg = $paidByStudent[$s->student_id] ?? null;
                $paid = $agg ? (float) $agg->paid : 0.0;
                $disc = $agg ? (float) $agg->disc : 0.0;
                $due = max(0, round($totalFee - $paid - $disc, 2));
                $status = $paid <= 0 ? 'Pending' : ($due > 0 ? 'Partial' : 'Paid');
                $totalPaidAll += $paid;
                $totalDueAll += $due;

                return [
                    'student_id' => $s->student_id,
                    'student_name' => trim(($s->first_name ?? '').' '.($s->last_name ?? '')),
                    'phone' => $s->phone ?: '-',
                    'section' => $s->section,
                    'total_fee' => $totalFee,
                    'paid_amount' => $paid,
                    'due_amount' => $due,
                    'status' => $status,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $data,
                'summary' => [
                    'student_count' => $students->count(),
                    'fee_per_student' => $totalFee,
                    // Expected total across all students so Paid + Due reconciles with it.
                    'total_fee' => round($totalFee * $students->count(), 2),
                    'total_paid' => round($totalPaidAll, 2),
                    'total_due' => round($totalDueAll, 2),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching student fees by class: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error fetching student fees by class',

            ], 500);
        }
    }

    /**
     * Parse date range from request parameters (similar to DashboardController)
     */
    private function parsePaymentDateRange(Request $request): array
    {
        $period = $request->get('period', 'today');

        switch ($period) {
            case 'today':
                return [
                    'from' => \Carbon\Carbon::today()->toDateString(),
                    'to' => \Carbon\Carbon::today()->toDateString(),
                ];

            case 'week':
                return [
                    'from' => \Carbon\Carbon::now()->startOfWeek()->toDateString(),
                    'to' => \Carbon\Carbon::now()->endOfWeek()->toDateString(),
                ];

            case 'month':
                return [
                    'from' => \Carbon\Carbon::now()->startOfMonth()->toDateString(),
                    'to' => \Carbon\Carbon::now()->endOfMonth()->toDateString(),
                ];

            case 'custom':
                $from = $request->get('from_date', \Carbon\Carbon::today()->toDateString());
                $to = $request->get('to_date', \Carbon\Carbon::today()->toDateString());
                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }

                return [
                    'from' => $from,
                    'to' => $to,
                ];

            default:
                return [
                    'from' => \Carbon\Carbon::today()->toDateString(),
                    'to' => \Carbon\Carbon::today()->toDateString(),
                ];
        }
    }

    // Legacy methods for compatibility
    public function index()
    {
        return $this->indexStructures(request());
    }

    public function store(Request $request)
    {
        return $this->storeStructure($request);
    }

    public function update(Request $request, string $id)
    {
        return $this->updateStructure($request, $id);
    }

    public function destroy(string $id)
    {
        return $this->destroyStructure(request(), $id);
    }

    /**
     * Include payments tagged for the year, or untagged payments whose fee structure belongs to that year.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     */
    private function applyAcademicYearScopeToPayments($query, ?string $academicYearName, ?int $academicYearId): void
    {
        if ($academicYearName === null && $academicYearId === null) {
            return;
        }

        $query->where(function ($outer) use ($academicYearName, $academicYearId) {
            if ($academicYearName) {
                $outer->where('academic_year', $academicYearName);
            }
            if ($academicYearId) {
                $outer->orWhere('academic_year_id', $academicYearId);
            }
            $outer->orWhere(function ($untagged) use ($academicYearName, $academicYearId) {
                $untagged->where(function ($blank) {
                    $blank->whereNull('academic_year')->orWhere('academic_year', '');
                })->whereHas('feeStructure', function ($structure) use ($academicYearName, $academicYearId) {
                    if ($academicYearId && \Illuminate\Support\Facades\Schema::hasColumn('fee_structures', 'academic_year_id')) {
                        $structure->where('academic_year_id', $academicYearId);
                    } elseif ($academicYearName) {
                        $structure->where('academic_year', $academicYearName);
                    }
                });
            });
        });
    }
}
