<?php

namespace App\Http\Controllers;

use App\Http\Traits\PaginatesAndSorts;
use App\Models\AcademicYear;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AcademicYearController extends Controller
{
    use PaginatesAndSorts;

    /**
     * Get the current (is_current = true) academic year for this tenant.
     */
    public function current(Request $request)
    {
        try {
            $academicYear = app(\App\Services\AcademicYearContext::class)->current(false);
            if (! $academicYear) {
                return response()->json([
                    'success' => false,
                    'message' => 'No current academic year is set.',
                    'data' => null,
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $academicYear,
            ]);
        } catch (\Exception $e) {
            Log::error('Academic year current error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch current academic year',

            ], 500);
        }
    }

    public function index(Request $request)
    {
        try {
            $query = AcademicYear::query();
            $this->applyAcademicYearTenantFilter($query, $request);

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }
            if ($request->boolean('active')) {
                $query->where('is_active', true);
            }
            if (! $request->boolean('include_past')) {
                // By default exclude past years for dropdowns; use include_past=1 to get all
                $query->where('end_date', '>=', now()->toDateString());
            }
            if ($request->has('search') && $request->search) {
                $search = '%'.$request->search.'%';
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', $search)
                        ->orWhere('description', 'like', $search);
                });
            }

            $sortableColumns = ['name', 'start_date', 'end_date', 'is_current', 'is_active', 'created_at'];
            $defaultSort = $request->get('sort_by') ? null : 'start_date';
            $paginated = $this->paginateAndSort($query, $request, $sortableColumns, $defaultSort ?? 'start_date', 'desc');

            return response()->json([
                'success' => true,
                'message' => 'Academic years retrieved successfully',
                'data' => $paginated->items(),
                'meta' => [
                    'current_page' => $paginated->currentPage(),
                    'per_page' => $paginated->perPage(),
                    'total' => $paginated->total(),
                    'last_page' => $paginated->lastPage(),
                    'from' => $paginated->firstItem(),
                    'to' => $paginated->lastItem(),
                    'has_more_pages' => $paginated->hasMorePages(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Academic years index error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch academic years',

            ], 500);
        }
    }

    public function show(Request $request, $id)
    {
        try {
            $query = AcademicYear::query()->whereKey($id);
            $this->applyAcademicYearTenantFilter($query, $request);
            $academicYear = $query->firstOrFail();

            return response()->json([
                'success' => true,
                'data' => $academicYear,
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Academic year not found'], 404);
        }
    }

    public function store(Request $request)
    {
        $companyId = $this->getCurrentCompanyId($request);
        if (! $companyId && $request->user()?->role === 'SuperAdmin' && empty($request->user()?->company_id)) {
            // Platform SuperAdmin must still attach years to a company when creating
            $companyId = $request->filled('company_id') ? (int) $request->company_id : null;
        }

        $validated = $request->validate([
            'name' => 'required|string|max:50',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'is_current' => 'boolean',
            'is_active' => 'boolean',
            'description' => 'nullable|string|max:500',
            'company_id' => 'nullable|exists:companies,id',
        ]);

        if (! $companyId && ! empty($validated['company_id'])) {
            $companyId = (int) $validated['company_id'];
        }
        if (! $companyId) {
            return response()->json([
                'success' => false,
                'message' => 'Company context is required to create an academic year.',
            ], 422);
        }

        if ($request->filled('company_id')
            && (int) $request->company_id !== (int) $companyId
            && ! $request->user()?->isSuperAdmin()) {
            return response()->json([
                'success' => false,
                'message' => 'You can only manage academic years for your own company',
            ], 403);
        }

        $validated['company_id'] = $companyId;

        if (! empty($validated['is_current'])) {
            AcademicYear::query()
                ->where('company_id', $companyId)
                ->update(['is_current' => false]);
            \App\Services\AcademicYearContext::clearCurrentCache($companyId);
        }

        $academicYear = AcademicYear::create($validated);

        return response()->json([
            'success' => true,
            'message' => 'Academic year created successfully',
            'data' => $academicYear,
        ], 201);
    }

    public function update(Request $request, $id)
    {
        $query = AcademicYear::query()->whereKey($id);
        $this->applyAcademicYearTenantFilter($query, $request);
        $academicYear = $query->firstOrFail();

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:50',
            'start_date' => 'sometimes|required|date',
            'end_date' => 'sometimes|required|date|after_or_equal:start_date',
            'is_current' => 'boolean',
            'is_active' => 'boolean',
            'description' => 'nullable|string|max:500',
        ]);

        if (! empty($validated['is_current'])) {
            AcademicYear::query()
                ->where('company_id', $academicYear->company_id)
                ->where('id', '!=', $id)
                ->update(['is_current' => false]);
            \App\Services\AcademicYearContext::clearCurrentCache($academicYear->company_id);
        }
        $academicYear->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Academic year updated successfully',
            'data' => $academicYear->fresh(),
        ]);
    }

    public function destroy(Request $request, $id)
    {
        try {
            $query = AcademicYear::query()->whereKey($id);
            $this->applyAcademicYearTenantFilter($query, $request);
            $academicYear = $query->firstOrFail();
            $inUse = false;
            foreach ([
                'student_enrollments', 'fee_dues', 'exams', 'students', 'timetables',
                'assignments', 'id_cards', 'sms_bulk_queue', 'book_issues',
                'account_categories', 'fee_types',
            ] as $table) {
                if (\Illuminate\Support\Facades\Schema::hasTable($table)
                    && \Illuminate\Support\Facades\Schema::hasColumn($table, 'academic_year_id')
                    && \Illuminate\Support\Facades\DB::table($table)->where('academic_year_id', $academicYear->id)->exists()) {
                    $inUse = true;
                    break;
                }
            }
            if (! $inUse && \Illuminate\Support\Facades\Schema::hasTable('promotion_batches')) {
                $inUse = \Illuminate\Support\Facades\DB::table('promotion_batches')
                    ->where(function ($q) use ($academicYear) {
                        if (\Illuminate\Support\Facades\Schema::hasColumn('promotion_batches', 'from_academic_year_id')) {
                            $q->orWhere('from_academic_year_id', $academicYear->id);
                        }
                        if (\Illuminate\Support\Facades\Schema::hasColumn('promotion_batches', 'to_academic_year_id')) {
                            $q->orWhere('to_academic_year_id', $academicYear->id);
                        }
                    })
                    ->exists();
            }
            if ($inUse) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete an academic year that already has enrollments, fees, or exams',
                ], 422);
            }
            $companyId = $academicYear->company_id;
            $academicYear->delete();
            \App\Services\AcademicYearContext::clearCurrentCache($companyId);

            return response()->json([
                'success' => true,
                'message' => 'Academic year deleted successfully',
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Academic year not found'], 404);
        }
    }
}
