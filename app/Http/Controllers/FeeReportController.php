<?php

namespace App\Http\Controllers;

use App\Services\FeeReportService;
use App\Support\GenericListExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class FeeReportController extends Controller
{
    protected $reportService;

    public function __construct(FeeReportService $reportService)
    {
        $this->reportService = $reportService;
    }

    /**
     * Generate dues report grouped by fee_type
     */
    public function duesReport(Request $request)
    {
        try {
            $report = $this->reportService->duesReport($this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating dues report', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating dues report',

            ], 500);
        }
    }

    /**
     * Generate promotion-related dues report
     */
    public function promotionDuesReport(Request $request)
    {
        try {
            $report = $this->reportService->promotionDuesReport($this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating promotion dues report', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating promotion dues report',

            ], 500);
        }
    }

    /**
     * Generate collection report by fee_type
     */
    public function collectionReport(Request $request)
    {
        try {
            $report = $this->reportService->collectionReport($this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating collection report', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating collection report',

            ], 500);
        }
    }

    /**
     * Generate overdue report grouped by fee_type
     */
    public function overdueReport(Request $request)
    {
        try {
            $report = $this->reportService->overdueReport($this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating overdue report', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating overdue report',

            ], 500);
        }
    }

    /**
     * Generate student fee statement with fee_type details
     */
    public function studentStatement($studentId, Request $request)
    {
        try {
            $report = $this->reportService->studentStatement($studentId, $this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating student statement', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating student statement',

            ], 500);
        }
    }

    /**
     * Generate aging analysis by fee_type
     */
    public function agingAnalysis(Request $request)
    {
        try {
            $report = $this->reportService->agingAnalysis($this->reportFilters($request));
            
            return response()->json([
                'success' => true,
                'data' => $report
            ]);

        } catch (\Exception $e) {
            Log::error('Error generating aging analysis', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Error generating aging analysis',

            ], 500);
        }
    }

    public function exportReport(Request $request, string $report)
    {
        try {
            $filters = $this->reportFilters($request);
            $payload = match ($report) {
                'dues' => $this->reportService->duesReport($filters),
                'collection' => $this->reportService->collectionReport($filters),
                'overdue' => $this->reportService->overdueReport($filters),
                'aging-analysis' => $this->reportService->agingAnalysis($filters),
                default => null,
            };

            if ($payload === null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unknown fee report',
                ], 404);
            }

            $records = \Illuminate\Database\Eloquent\Collection::make($payload['data'] ?? []);
            if ($report !== 'collection') {
                $records->loadMissing(['student.branch']);
            }

            $rows = $records->map(function ($row) use ($report) {
                if ($report === 'collection') {
                    $student = $row->student;

                    return [
                        'id' => $row->id,
                        'student' => trim(($student?->first_name ?? '').' '.($student?->last_name ?? '')),
                        'fee_type' => $row->feeStructure?->fee_type ?? 'General Fee',
                        'amount_paid' => $row->amount_paid,
                        'payment_date' => optional($row->payment_date)->format('Y-m-d') ?? $row->payment_date,
                        'payment_status' => $row->payment_status,
                        'academic_year' => $row->academic_year,
                    ];
                }

                return [
                    'id' => $row->id,
                    'student' => trim(($row->student?->user?->first_name ?? '').' '.($row->student?->user?->last_name ?? '')),
                    'branch' => $row->student?->branch?->name,
                    'grade' => $row->current_grade,
                    'section' => $row->student?->section,
                    'fee_type' => $row->fee_type,
                    'balance_amount' => $row->balance_amount,
                    'due_date' => optional($row->due_date)->format('Y-m-d') ?? $row->due_date,
                    'status' => $row->status,
                    'academic_year' => $row->academic_year,
                ];
            });

            $columns = $report === 'collection'
                ? [
                    'student' => 'Student',
                    'fee_type' => 'Fee type',
                    'amount_paid' => 'Collected',
                    'payment_date' => 'Payment date',
                    'payment_status' => 'Status',
                    'academic_year' => 'Academic year',
                ]
                : [
                    'student' => 'Student',
                    'branch' => 'Branch',
                    'grade' => 'Grade',
                    'section' => 'Section',
                    'fee_type' => 'Fee type',
                    'balance_amount' => 'Balance',
                    'due_date' => 'Due date',
                    'status' => 'Status',
                    'academic_year' => 'Academic year',
                ];

            return GenericListExport::download(
                $rows,
                $request,
                'fee-'.$report,
                $columns,
                'Fee '.ucfirst(str_replace('-', ' ', $report)).' Report'
            );
        } catch (\Exception $e) {
            Log::error('Error exporting fee report', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Error exporting fee report',
            ], 500);
        }
    }

    private function reportFilters(Request $request): array
    {
        $filters = $request->all();
        $enabledBranchIds = $this->enabledBranchIdsForPermission($request, 'fees.report');

        if (empty($filters['academic_year_id']) && empty($filters['academic_year'])) {
            $yearId = $request->attributes->get('academic_year_id');
            if ($yearId) {
                $filters['academic_year_id'] = $yearId;
            }
        }

        if (empty($filters['branch_id'])) {
            $filters['branch_ids'] = $enabledBranchIds;

            return $filters;
        }

        $requestedBranchId = (string) $filters['branch_id'];
        $enabled = array_map('strval', $enabledBranchIds);
        if (! in_array($requestedBranchId, $enabled, true)) {
            unset($filters['branch_id']);
            $filters['branch_ids'] = [];
        }

        return $filters;
    }
}
