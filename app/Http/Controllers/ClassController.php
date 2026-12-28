<?php

namespace App\Http\Controllers;

use App\Http\Traits\OrdersGradesByValue;
use App\Models\Branch;
use App\Models\ClassModel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class ClassController extends Controller
{
    use OrdersGradesByValue;

    /**
     * Get all classes
     */
    public function index(Request $request)
    {
        try {
            $query = ClassModel::with(['branch', 'classTeacher']);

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

            // Filters
            // Allow branch_id filter if user has access to all branches OR if the requested branch is in accessible branches
            if ($request->has('branch_id')) {
                $requestedBranchId = (int) $request->branch_id;
                if ($accessibleBranchIds === 'all' || in_array($requestedBranchId, $accessibleBranchIds)) {
                    $query->where('branch_id', $requestedBranchId);
                } else {
                    // If a specific branch_id is requested but not accessible, return no results
                    $query->whereRaw('1 = 0');
                }
            }

            if ($request->has('grade')) {
                $query->where('grade', $request->grade);
            }

            if ($request->has('section')) {
                $query->where('section', $request->section);
            }

            if ($request->filled('academic_year') || $request->filled('academic_year_id')) {
                [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
                $this->applyAcademicYearScope($query, $academicYearId, $academicYearName);
            } elseif ($request->attributes->get('academic_year_id')) {
                [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
                $this->applyAcademicYearScope($query, $academicYearId, $academicYearName);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->has('search')) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('class_name', 'like', '%'.$search.'%')
                        ->orWhere('grade', 'like', '%'.$search.'%')
                        ->orWhere('section', 'like', '%'.$search.'%')
                        ->orWhere('room_number', 'like', '%'.$search.'%');
                });
            }

            $classes = $query->orderBy('grade', 'asc')
                ->orderBy('section', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $classes,
                'count' => $classes->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Get classes error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch classes',

            ], 500);
        }
    }

    /**
     * Create new class
     */
    public function store(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'branch_id' => 'required|exists:branches,id',
                'grade' => 'required|string|max:20',
                'section' => 'nullable|string|max:10',
                'academic_year' => 'required_without:academic_year_id|nullable|string|max:20',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'class_teacher_id' => 'nullable|exists:users,id',
                'capacity' => 'required|integer|min:1|max:100',
                'room_number' => 'nullable|string|max:50',
                'description' => 'nullable|string',
                'is_active' => 'boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            if (! $this->canAccessBranch($request, (int) $request->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to the selected branch',
                ], 403);
            }

            DB::beginTransaction();

            // Generate class name
            $className = 'Grade '.$request->grade;
            if ($request->section) {
                $className .= '-'.$request->section;
            }

            [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
            $academicYearName = $academicYearName ?? strip_tags((string) $request->academic_year);

            // Check for duplicate
            $exists = ClassModel::where('branch_id', $request->branch_id)
                ->where('grade', $request->grade)
                ->where('section', $request->section)
                ->where('academic_year', $academicYearName)
                ->exists();

            if ($exists) {
                return response()->json([
                    'success' => false,
                    'message' => 'A class with this grade and section already exists for this branch and academic year',
                ], 400);
            }

            $branch = Branch::find($request->branch_id);
            $class = ClassModel::create([
                'branch_id' => $request->branch_id,
                'school_id' => $branch ? $branch->school_id : null,
                'grade' => strip_tags($request->grade),
                'section' => $request->section ? strip_tags($request->section) : null,
                'class_name' => $className,
                'academic_year' => $academicYearName,
                'academic_year_id' => $academicYearId,
                'class_teacher_id' => $request->class_teacher_id,
                'capacity' => $request->capacity,
                'current_strength' => 0,
                'room_number' => $request->room_number ? strip_tags($request->room_number) : null,
                'description' => $request->description ? strip_tags($request->description) : null,
                'is_active' => $request->boolean('is_active', true),
            ]);

            DB::commit();

            Log::info('Class created', ['class_id' => $class->id]);

            return response()->json([
                'success' => true,
                'message' => 'Class created successfully',
                'data' => $class->load(['branch', 'classTeacher']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create class error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create class',

            ], 500);
        }
    }

    /**
     * Get single class
     */
    public function show($id)
    {
        try {
            $class = ClassModel::with(['branch', 'classTeacher'])
                ->findOrFail($id);

            return response()->json([
                'success' => true,
                'data' => $class,
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Class not found',
            ], 404);
        } catch (\Exception $e) {
            Log::error('Get class error', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch class',

            ], 500);
        }
    }

    /**
     * Update class
     */
    public function update(Request $request, $id)
    {
        try {
            $class = ClassModel::findOrFail($id);

            if (! $this->canAccessBranch($request, (int) $class->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to the selected branch',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'grade' => 'sometimes|string|max:20',
                'section' => 'nullable|string|max:10',
                'academic_year' => 'sometimes|string|max:20',
                'academic_year_id' => 'nullable|exists:academic_years,id',
                'class_teacher_id' => 'nullable|exists:users,id',
                'capacity' => 'sometimes|integer|min:1|max:100',
                'room_number' => 'nullable|string|max:50',
                'description' => 'nullable|string',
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
                'grade', 'section', 'academic_year', 'academic_year_id', 'class_teacher_id',
                'capacity', 'room_number', 'description', 'is_active',
            ]);

            if ($request->filled('academic_year') || $request->filled('academic_year_id')) {
                [$resolvedYearId, $resolvedYearName] = $this->resolveAcademicYearFromRequest($request);
                if ($resolvedYearId) {
                    $updateData['academic_year_id'] = $resolvedYearId;
                }
                if ($resolvedYearName) {
                    $updateData['academic_year'] = $resolvedYearName;
                }
            }

            // Sanitize strings
            foreach (['grade', 'section', 'academic_year', 'room_number', 'description'] as $field) {
                if (isset($updateData[$field])) {
                    $updateData[$field] = strip_tags($updateData[$field]);
                }
            }

            // Update class name if grade or section changed
            if (isset($updateData['grade']) || isset($updateData['section'])) {
                $grade = $updateData['grade'] ?? $class->grade;
                $section = $updateData['section'] ?? $class->section;
                $updateData['class_name'] = 'Grade '.$grade.($section ? '-'.$section : '');
            }

            $class->update($updateData);

            DB::commit();

            Log::info('Class updated', ['class_id' => $id]);

            return response()->json([
                'success' => true,
                'message' => 'Class updated successfully',
                'data' => $class->fresh(['branch', 'classTeacher']),
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Class not found',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Update class error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update class',
            ], 500);
        }
    }

    /**
     * Delete class
     */
    public function destroy(Request $request, $id)
    {
        try {
            DB::beginTransaction();

            $class = ClassModel::findOrFail($id);

            if (! $this->canAccessBranch($request, (int) $class->branch_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have access to the selected branch',
                ], 403);
            }

            // Check if class has students
            if ($class->current_strength > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete class with enrolled students',
                ], 400);
            }

            $class->delete();

            DB::commit();

            Log::info('Class deleted', ['class_id' => $id]);

            return response()->json([
                'success' => true,
                'message' => 'Class deleted successfully',
            ]);

        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Class not found',
            ], 404);
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete class error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete class',
            ], 500);
        }
    }

    /**
     * Resolve the requested branch_id to an integer.
     *
     * The DecodeHashids middleware normally rewrites the hashid token to an int
     * before we get here, but a stale token (minted under a different salt) can
     * arrive undecoded. Casting such a string with (int) silently yields 0 and
     * makes every branch-scoped query return nothing. Decode defensively instead.
     */
    private function resolveBranchId(Request $request): ?int
    {
        $raw = $request->query('branch_id') ?? $request->input('branch_id');

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_string($raw) && ! ctype_digit($raw)) {
            $decoded = app(\App\Support\IdHasher::class)->decode($raw);

            return $decoded ?: null;
        }

        return (int) $raw ?: null;
    }

    /**
     * Get available grades with statistics
     * OPTIMIZED: Reduced from O(N) queries to O(1) using aggregation
     */
    public function getGrades(Request $request)
    {
        try {
            $branchId = $this->resolveBranchId($request);
            $schoolId = $this->getCurrentSchoolId($request);

            // Grades are tiered: branch-specific -> school-level -> global template.
            // Resolve the selected branch's school so we can fall back to the
            // school's grades when the branch has no branch-specific rows yet
            // (e.g. a newly created branch, or one created before the backfill).
            $branchSchoolId = $schoolId;
            if ($branchId) {
                $branchSchoolId = DB::table('branches')->where('id', $branchId)->value('school_id') ?: $schoolId;
            }

            $gradesFromDb = collect();

            // 1. Branch-specific grades (when a branch is selected).
            if ($branchId) {
                $gradesFromDb = $this->orderGradeValue(
                    DB::table('grades')
                        ->where('branch_id', $branchId)
                        ->where('is_active', true),
                    'desc'
                )->get();
            }

            // 2. Fall back to the school's grades (branch had none, or no branch given).
            if ($gradesFromDb->isEmpty() && $branchSchoolId) {
                $gradesFromDb = $this->orderGradeValue(
                    DB::table('grades')
                        ->where('school_id', $branchSchoolId)
                        ->whereNull('branch_id')
                        ->where('is_active', true),
                    'desc'
                )->get();
            }

            // 3. Final fall back to global template grades (no school, no branch).
            if ($gradesFromDb->isEmpty()) {
                $gradesFromDb = $this->orderGradeValue(
                    DB::table('grades')
                        ->whereNull('school_id')
                        ->whereNull('branch_id')
                        ->where('is_active', true),
                    'desc'
                )->get();
            }

            // OPTIMIZATION: Get all student counts in ONE query instead of N queries
            $studentCountsQuery = DB::table('students')
                ->select('grade', DB::raw('COUNT(*) as count'))
                ->where('student_status', 'Active')
                ->groupBy('grade');

            if ($branchId) {
                $studentCountsQuery->where('branch_id', $branchId);
            }

            $studentCounts = $studentCountsQuery->pluck('count', 'grade')->toArray();

            // OPTIMIZATION: Get all class counts in ONE query
            $classCountsQuery = DB::table('classes')
                ->select('grade', DB::raw('COUNT(*) as count'))
                ->where('is_active', true)
                ->groupBy('grade');

            if ($branchId) {
                $classCountsQuery->where('branch_id', $branchId);
            }

            $classCounts = $classCountsQuery->pluck('count', 'grade')->toArray();

            // OPTIMIZATION: Get all sections in ONE query from classes table
            $sectionsFromClassesQuery = DB::table('classes')
                ->select('grade', 'section')
                ->whereNotNull('section')
                ->where('is_active', true)
                ->distinct();

            if ($branchId) {
                $sectionsFromClassesQuery->where('branch_id', $branchId);
            }

            $sectionsFromClasses = $sectionsFromClassesQuery->get()
                ->groupBy('grade')
                ->map(function ($items) {
                    return $items->pluck('section')->filter()->unique()->values()->toArray();
                })
                ->toArray();

            // OPTIMIZATION: Get all sections in ONE query from sections table
            $sectionsFromTableQuery = DB::table('sections')
                ->select('grade_level', 'name')
                ->where('is_active', true)
                ->whereNull('deleted_at')
                ->distinct();

            if ($branchId) {
                $sectionsFromTableQuery->where('branch_id', $branchId);
            }

            $sectionsFromTable = $sectionsFromTableQuery->get()
                ->groupBy('grade_level')
                ->map(function ($items) {
                    return $items->pluck('name')->filter()->unique()->values()->toArray();
                })
                ->toArray();

            // Now build the response array - NO MORE QUERIES IN LOOP!
            $grades = [];
            foreach ($gradesFromDb as $gradeRecord) {
                $gradeValue = $gradeRecord->value;

                // Merge sections from both sources
                $sectionsClass = $sectionsFromClasses[$gradeValue] ?? [];
                $sectionsTable = $sectionsFromTable[$gradeValue] ?? [];
                $sections = collect(array_merge($sectionsClass, $sectionsTable))
                    ->unique()
                    ->sort()
                    ->values()
                    ->toArray();

                $grades[] = [
                    'value' => $gradeValue,
                    'label' => $gradeRecord->label,
                    'description' => $gradeRecord->description ?? null,
                    'students_count' => $studentCounts[$gradeValue] ?? 0,
                    'sections' => $sections,
                    'classes_count' => $classCounts[$gradeValue] ?? 0,
                    'is_active' => (bool) $gradeRecord->is_active,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => $grades,
                'count' => count($grades),
            ]);

        } catch (\Exception $e) {
            Log::error('Get grades error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch grades',

            ], 500);
        }
    }

    /**
     * Get statistics for a specific grade
     */
    public function getGradeStats($grade)
    {
        try {
            // Get total students in this grade
            $totalStudents = DB::table('students')
                ->where('grade', $grade)
                ->where('student_status', 'Active')
                ->count();

            // Get total sections (classes) in this grade
            $totalSections = ClassModel::where('grade', $grade)
                ->where('is_active', true)
                ->count();

            // Get teachers teaching this grade
            $totalTeachers = ClassModel::where('grade', $grade)
                ->where('is_active', true)
                ->whereNotNull('class_teacher_id')
                ->distinct('class_teacher_id')
                ->count('class_teacher_id');

            // Calculate average attendance for this grade (last 30 days)
            $averageAttendance = DB::table('student_attendance')
                ->where('grade_level', $grade)
                ->where('date', '>=', now()->subDays(30))
                ->where('status', 'Present')
                ->count();

            $totalAttendanceRecords = DB::table('student_attendance')
                ->where('grade_level', $grade)
                ->where('date', '>=', now()->subDays(30))
                ->count();

            $attendancePercentage = $totalAttendanceRecords > 0
                ? round(($averageAttendance / $totalAttendanceRecords) * 100, 2)
                : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'total_students' => $totalStudents,
                    'total_sections' => $totalSections,
                    'total_teachers' => $totalTeachers,
                    'average_attendance' => $attendancePercentage,
                    'pass_percentage' => 0, // Placeholder - implement when exam results are available
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get grade stats error', [
                'grade' => $grade,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch grade statistics',

            ], 500);
        }
    }

    /**
     * Get available sections (with dynamic filtering by grade and branch)
     * OPTIMIZED: Check both classes and sections tables efficiently
     */
    public function getSections(Request $request)
    {
        try {
            $grade = $request->query('grade');
            $branchId = $this->resolveBranchId($request);

            // If grade and/or branch specified, return sections from existing data
            if ($grade || $branchId) {
                // OPTIMIZATION: Query both tables with UNION instead of separate queries
                $query = DB::table('classes')
                    ->select('section as name')
                    ->whereNotNull('section')
                    ->where('is_active', true);

                if ($grade) {
                    $query->where('grade', $grade);
                }
                if ($branchId) {
                    $query->where('branch_id', $branchId);
                }

                // Also get from sections table
                $sectionsQuery = DB::table('sections')
                    ->select('name')
                    ->where('is_active', true)
                    ->whereNull('deleted_at');

                if ($grade) {
                    $sectionsQuery->where('grade_level', $grade);
                }
                if ($branchId) {
                    $sectionsQuery->where('branch_id', $branchId);
                }

                // Merge and get unique sections
                $classSection = $query->pluck('name')->toArray();
                $tableSections = $sectionsQuery->pluck('name')->toArray();

                $existingSections = collect(array_merge($classSection, $tableSections))
                    ->filter()
                    ->unique()
                    ->sort()
                    ->values()
                    ->map(function ($section) {
                        return [
                            'value' => $section,
                            'label' => 'Section '.$section,
                        ];
                    });

                // When grade and branch are specified: return only existing sections (no generic fallback)
                if ($grade && $branchId) {
                    return response()->json([
                        'success' => true,
                        'data' => $existingSections->values()->all(),
                    ]);
                }

                // Grade or branch only: return existing sections if any
                if ($existingSections->isNotEmpty()) {
                    return response()->json([
                        'success' => true,
                        'data' => $existingSections->values()->all(),
                    ]);
                }
            }

            return response()->json([
                'success' => true,
                'data' => [],
            ]);

        } catch (\Exception $e) {
            Log::error('Get sections error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch sections',

            ], 500);
        }
    }
}
