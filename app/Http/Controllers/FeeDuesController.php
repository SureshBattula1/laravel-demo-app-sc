<?php

namespace App\Http\Controllers;

use App\Http\Traits\PaginatesAndSorts;
use App\Models\FeeDue;
use App\Models\Student;
use App\Services\FeeDuesService;
use App\Support\GenericListExport;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class FeeDuesController extends Controller
{
    use PaginatesAndSorts;

    protected $duesService;

    public function __construct(FeeDuesService $duesService)
    {
        $this->duesService = $duesService;
    }

    /**
     * List all dues with filters grouped by fee_type
     */
    public function index(Request $request)
    {
        try {
            $query = FeeDue::with([
                'student:id,user_id,branch_id,grade,section,admission_number,roll_number',
                'student.user:id,first_name,last_name',
                'feeStructure:id,fee_type,grade,academic_year',
            ]);

            // Branch filtering
            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $query->whereHas('student', function ($q) use ($accessibleBranchIds) {
                        $q->whereIn('branch_id', $accessibleBranchIds);
                    });
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            // Apply filters
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('fee_type')) {
                $query->where('fee_type', $request->fee_type);
            }

            if ($request->has('grade')) {
                $query->where('current_grade', $request->grade);
            }

            if ($request->filled('academic_year') || $request->filled('academic_year_id')) {
                [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
                $this->applyAcademicYearScope($query, $academicYearId, $academicYearName);
            } elseif ($request->attributes->get('academic_year_id')) {
                [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
                $this->applyAcademicYearScope($query, $academicYearId, $academicYearName);
            }

            // Sorting
            $sortBy = $request->get('sort_by', 'due_date');
            $sortOrder = $request->get('sort_order', 'asc');
            $query->orderBy($sortBy, $sortOrder);

            // Pagination
            $perPage = $request->get('per_page', 25);
            $dues = $query->paginate($perPage);

            // Group by fee_type for summary
            $allDues = FeeDue::whereIn('id', $dues->pluck('id'))->get();
            $grouped = $allDues->groupBy('fee_type')->map(function ($group) {
                return [
                    'count' => $group->count(),
                    'total_balance' => $group->sum('balance_amount'),
                ];
            });

            return response()->json([
                'success' => true,
                'data' => $dues->items(),
                'grouped_by_fee_type' => $grouped,
                'meta' => [
                    'current_page' => $dues->currentPage(),
                    'per_page' => $dues->perPage(),
                    'total' => $dues->total(),
                    'last_page' => $dues->lastPage(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching dues', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error fetching dues',

            ], 500);
        }
    }

    /**
     * Get dues for specific student with fee_type breakdown
     */
    public function getStudentDues($studentId)
    {
        try {
            $student = $this->findStudentForFeeRead($studentId);

            if (! $student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found',
                ], 404);
            }

            if ($this->deniesStudentFeeRead(request(), $student)) {
                return $this->studentFeeReadDeniedResponse();
            }

            $result = $this->duesService->getStudentDues($student->user_id, request()->all());

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching student dues', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error fetching student dues',

            ], 500);
        }
    }

    /**
     * Get dues grouped by fee_type for a student
     */
    public function getDuesByFeeType($studentId)
    {
        try {
            $student = $this->findStudentForFeeRead($studentId);

            if (! $student) {
                return response()->json([
                    'success' => false,
                    'message' => 'Student not found',
                ], 404);
            }

            if ($this->deniesStudentFeeRead(request(), $student)) {
                return $this->studentFeeReadDeniedResponse();
            }

            $result = $this->duesService->getStudentDues($student->user_id);

            return response()->json([
                'success' => true,
                'data' => $result['dues_by_type'],
            ]);

        } catch (\Exception $e) {
            Log::error('Error fetching dues by fee type', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error fetching dues by fee type',

            ], 500);
        }
    }

    /**
     * Apply payment to specific dues
     */
    public function applyPayment(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'payment_id' => 'required|exists:fee_payments,id',
                'due_ids' => 'required|array',
                'amounts' => 'required|array|size:'.count($request->due_ids ?? []),
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $this->duesService->applyPaymentToDues(
                $request->payment_id,
                $request->due_ids,
                $request->amounts
            );

            return response()->json([
                'success' => true,
                'message' => 'Payment applied to dues successfully',
            ]);

        } catch (\Exception $e) {
            Log::error('Error applying payment to dues', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error applying payment to dues',

            ], 500);
        }
    }

    /**
     * Waive a due (with approval workflow)
     */
    public function waiveDue(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'reason' => 'required|string|max:500',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $due = FeeDue::findOrFail($id);
            $amountBefore = $due->balance_amount;

            $due->update([
                'status' => 'Waived',
                'balance_amount' => 0,
                'metadata' => array_merge($due->metadata ?? [], [
                    'waived_reason' => $request->reason,
                    'waived_by' => $request->user()->id,
                    'waived_at' => now()->toDateTimeString(),
                ]),
            ]);

            // Log audit trail
            try {
                $auditService = new \App\Services\AuditService;
                $auditService->log('Waiver', $due->student_id, [
                    'fee_due_id' => $due->id,
                    'amount_before' => $amountBefore,
                    'amount_after' => 0,
                    'action_amount' => $amountBefore,
                    'reason' => $request->reason,
                    'metadata' => [
                        'fee_type' => $due->fee_type,
                        'waived_by' => $request->user()->id,
                    ],
                    'user_id' => $request->user()->id,
                ], $request);
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to log audit for waiver', ['error' => $e->getMessage()]);
            }

            return response()->json([
                'success' => true,
                'message' => 'Due waived successfully',
                'data' => $due,
            ]);

        } catch (\Exception $e) {
            Log::error('Error waiving due', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error waiving due',

            ], 500);
        }
    }

    /**
     * Revert / cancel a due (syncing back to student record for Transport/Hostel/Concession)
     */
    public function revertDue(Request $request, $id)
    {
        try {
            $due = FeeDue::with('student')->findOrFail($id);
            $student = $due->student;
            $feeType = $due->fee_type;
            $reason = $request->input('reason', 'Reverted from fee dues module');

            if ($student) {
                $autoAssignService = app(\App\Services\StudentFeeAutoAssignService::class);
                if (strcasecmp($feeType, 'Transport') === 0 || strcasecmp($feeType, 'Transport Fee') === 0) {
                    $autoAssignService->revertTransportFee($student, $reason);
                } elseif (strcasecmp($feeType, 'Hostel') === 0 || strcasecmp($feeType, 'Hostel Fee') === 0) {
                    $autoAssignService->revertHostelFee($student, $reason);
                } elseif (strcasecmp($feeType, 'Concession') === 0 || strcasecmp($feeType, 'Scholarship') === 0) {
                    $autoAssignService->revertConcession($student, $reason);
                } else {
                    if ((float) $due->paid_amount <= 0) {
                        $due->delete();
                    } else {
                        $due->update([
                            'status' => 'Waived',
                            'balance_amount' => 0,
                            'metadata' => array_merge($due->metadata ?? [], [
                                'reverted_at' => now()->toIso8601String(),
                                'reverted_reason' => $reason,
                            ]),
                        ]);
                    }
                }
            } else {
                if ((float) $due->paid_amount <= 0) {
                    $due->delete();
                } else {
                    $due->update([
                        'status' => 'Waived',
                        'balance_amount' => 0,
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => "{$feeType} fee due reverted successfully",
            ]);
        } catch (\Exception $e) {
            Log::error('Error reverting due: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error reverting fee due',

            ], 500);
        }
    }

    /**
     * Update due amount and due date (syncing back to student profile)
     */
    public function updateDue(Request $request, $id)
    {
        try {
            $validator = Validator::make($request->all(), [
                'amount' => 'required|numeric|min:0',
                'due_date' => 'nullable|date',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $due = FeeDue::with('student')->findOrFail($id);
            if (! $due->student || ! $this->canAccessBranch($request, (int) $due->student->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to this campus',
                ], 403);
            }
            $amount = (float) $request->amount;
            $dueDate = $request->due_date ? Carbon::parse($request->due_date)->toDateString() : $due->due_date;
            $paid = (float) $due->paid_amount;
            $balance = max(0, $amount - $paid);
            $status = $balance <= 0 ? 'Paid' : ($paid > 0 ? 'PartiallyPaid' : 'Pending');

            $due->update([
                'original_amount' => $amount,
                'balance_amount' => $balance,
                'due_date' => $dueDate,
                'status' => $status,
            ]);

            // Sync back to student profile
            if ($due->student) {
                if (strcasecmp($due->fee_type, 'Transport') === 0 || strcasecmp($due->fee_type, 'Transport Fee') === 0) {
                    $due->student->update([
                        'transport_fee' => $amount,
                        'transport_due_date' => $dueDate,
                    ]);
                } elseif (strcasecmp($due->fee_type, 'Hostel') === 0 || strcasecmp($due->fee_type, 'Hostel Fee') === 0) {
                    $due->student->update([
                        'hostel_fee' => $amount,
                        'hostel_due_date' => $dueDate,
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Fee due updated successfully',
                'data' => $due->fresh(),
            ]);
        } catch (\Exception $e) {
            Log::error('Error updating due: '.$e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Error updating fee due',

            ], 500);
        }
    }

    /**
     * Export dues report
     */
    public function exportReport(Request $request)
    {
        try {
            $filters = $request->all();
            $enabledBranchIds = $this->enabledBranchIdsForPermission($request, 'fees.report');
            if (empty($filters['branch_id'])) {
                $filters['branch_ids'] = $enabledBranchIds;
            } else {
                $requestedBranchId = (string) $filters['branch_id'];
                $enabled = array_map('strval', $enabledBranchIds);
                if (! in_array($requestedBranchId, $enabled, true)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You do not have access to this campus',
                    ], 403);
                }
            }
            if (empty($filters['academic_year_id']) && empty($filters['academic_year'])) {
                $yearId = $request->attributes->get('academic_year_id');
                if ($yearId) {
                    $filters['academic_year_id'] = $yearId;
                }
            }
            $report = $this->duesService->generateDuesReport($filters);
            $rows = collect($report['dues'] ?? [])->map(function ($due) {
                return [
                    'id' => $due->id,
                    'student' => trim(($due->student?->user?->first_name ?? '').' '.($due->student?->user?->last_name ?? '')),
                    'branch' => $due->student?->branch?->name,
                    'grade' => $due->current_grade,
                    'section' => $due->student?->section,
                    'fee_type' => $due->fee_type,
                    'academic_year' => $due->academic_year,
                    'original_amount' => $due->original_amount,
                    'paid_amount' => $due->paid_amount,
                    'balance_amount' => $due->balance_amount,
                    'status' => $due->status,
                    'due_date' => optional($due->due_date)->format('Y-m-d') ?? $due->due_date,
                ];
            });

            return GenericListExport::download(
                $rows,
                $request,
                'fee-dues',
                [
                    'student' => 'Student',
                    'branch' => 'Branch',
                    'grade' => 'Grade',
                    'section' => 'Section',
                    'fee_type' => 'Fee type',
                    'academic_year' => 'Academic year',
                    'original_amount' => 'Original amount',
                    'paid_amount' => 'Paid amount',
                    'balance_amount' => 'Balance',
                    'status' => 'Status',
                    'due_date' => 'Due date',
                ],
                'Fee Dues Report'
            );

        } catch (\Exception $e) {
            Log::error('Error exporting dues report', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error exporting dues report',

            ], 500);
        }
    }

    /**
     * Get aging analysis data by fee_type
     */
    public function getAgingAnalysis(Request $request)
    {
        try {
            $result = $this->duesService->getOverdueFees($request->all());

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            Log::error('Error getting aging analysis', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error getting aging analysis',

            ], 500);
        }
    }

    /**
     * Get overdue fees grouped by fee_type
     */
    public function getOverdueFees(Request $request)
    {
        try {
            $result = $this->duesService->getOverdueFees($request->all());

            return response()->json([
                'success' => true,
                'data' => $result,
            ]);

        } catch (\Exception $e) {
            Log::error('Error getting overdue fees', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error getting overdue fees',

            ], 500);
        }
    }
}
