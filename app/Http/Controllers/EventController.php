<?php

namespace App\Http\Controllers;

use App\Http\Traits\PaginatesAndSorts;
use App\Models\Event;
use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class EventController extends Controller
{
    use PaginatesAndSorts;
    // ==================== EVENTS MANAGEMENT ====================

    /**
     * Get all events
     */
    public function index(Request $request)
    {
        try {
            $query = Event::with(['branch']);
            $this->applyBranchFilter($query, $request);

            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            if ($request->filled('event_type') || $request->filled('type')) {
                $query->where('type', $this->normalizeEventType($request->input('event_type', $request->input('type'))));
            }

            if ($request->has('from_date')) {
                $query->whereDate('start_date', '>=', $request->from_date);
            }

            if ($request->has('to_date')) {
                $query->whereDate('start_date', '<=', $request->to_date);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "{$search}%")
                        ->orWhere('type', 'like', "{$search}%")
                        ->orWhere('location', 'like', "{$search}%");
                });
            }

            // Define sortable columns
            $sortableColumns = [
                'id',
                'title',
                'type',
                'start_date',
                'start_time',
                'location',
                'is_active',
                'created_at',
            ];

            // Apply pagination and sorting (default: 25 per page, sorted by start_date asc)
            $events = $this->paginateAndSort($query, $request, $sortableColumns, 'start_date', 'asc');

            return response()->json([
                'success' => true,
                'message' => 'Events retrieved successfully',
                'data' => $events->items(),
                'meta' => [
                    'current_page' => $events->currentPage(),
                    'per_page' => $events->perPage(),
                    'total' => $events->total(),
                    'last_page' => $events->lastPage(),
                    'from' => $events->firstItem(),
                    'to' => $events->lastItem(),
                    'has_more_pages' => $events->hasMorePages(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get events error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch events',

            ], 500);
        }
    }

    /**
     * Store new event
     */
    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            $validator = Validator::make($request->all(), [
                'branch_id' => 'required|exists:branches,id',
                'title' => 'required|string|max:255',
                'description' => 'nullable|string|max:1000',
                'event_type' => 'nullable|string|in:Academic,Sports,Cultural,Meeting,Holiday,Other,Event',
                'type' => 'nullable|string|in:Academic,Sports,Cultural,Meeting,Holiday,Other,Event',
                'event_date' => 'nullable|date',
                'start_date' => 'nullable|date',
                'end_date' => 'nullable|date',
                'start_time' => 'nullable|date_format:H:i',
                'end_time' => 'nullable|date_format:H:i|after:start_time',
                'venue' => 'nullable|string|max:255',
                'location' => 'nullable|string|max:255',
                'organizer' => 'nullable|string|max:255',
                'is_active' => 'boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $startDate = $request->input('event_date', $request->input('start_date'));
            $eventType = $request->input('event_type', $request->input('type'));
            if (! $startDate || ! $eventType) {
                return response()->json([
                    'success' => false,
                    'errors' => [
                        'event_date' => $startDate ? [] : ['Event date is required'],
                        'event_type' => $eventType ? [] : ['Event type is required'],
                    ],
                ], 422);
            }

            if (! $this->canManageBranch($request, (int) $request->branch_id)) {
                return $this->forbiddenResponse('You do not have access to this branch');
            }

            $branch = \App\Models\Branch::find($request->branch_id);
            $event = Event::create([
                'branch_id' => $request->branch_id,
                'school_id' => $branch ? $branch->school_id : null,
                'title' => strip_tags($request->title),
                'description' => strip_tags($request->description ?? ''),
                'type' => $this->normalizeEventType($eventType),
                'start_date' => $startDate,
                'end_date' => $request->input('end_date', $startDate),
                'start_time' => $request->start_time,
                'end_time' => $request->end_time,
                'location' => strip_tags($request->input('venue', $request->input('location', ''))),
                'is_active' => $request->is_active ?? true,
            ]);

            DB::commit();

            Log::info('Event created', ['event_id' => $event->id]);

            return response()->json([
                'success' => true,
                'message' => 'Event created successfully',
                'data' => $event->load(['branch']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create event error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create event',

            ], 500);
        }
    }

    /**
     * Get specific event
     */
    public function show(string $id)
    {
        try {
            $event = Event::with(['branch'])->findOrFail($id);
            if (! empty($event->branch_id) && ! $this->canAccessBranch(request(), (int) $event->branch_id)) {
                return $this->forbiddenResponse('This permission is disabled for this branch');
            }

            return response()->json([
                'success' => true,
                'data' => $event,
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Event not found',
            ], 404);
        }
    }

    /**
     * Update event
     */
    public function update(Request $request, string $id)
    {
        DB::beginTransaction();
        try {
            $event = Event::findOrFail($id);
            if (! $this->canManageBranch($request, (int) $event->branch_id)) {
                return $this->forbiddenResponse('You do not have access to this branch');
            }

            $validator = Validator::make($request->all(), [
                'title' => 'string|max:255',
                'description' => 'nullable|string|max:1000',
                'event_type' => 'string|in:Academic,Sports,Cultural,Meeting,Holiday,Other,Event',
                'type' => 'string|in:Academic,Sports,Cultural,Meeting,Holiday,Other,Event',
                'event_date' => 'date',
                'start_date' => 'date',
                'end_date' => 'date',
                'start_time' => 'nullable|date_format:H:i',
                'end_time' => 'nullable|date_format:H:i',
                'venue' => 'nullable|string|max:255',
                'location' => 'nullable|string|max:255',
                'organizer' => 'nullable|string|max:255',
                'is_active' => 'boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            $updateData = [];
            if ($request->has('title')) {
                $updateData['title'] = strip_tags($request->title);
            }
            if ($request->has('description')) {
                $updateData['description'] = strip_tags($request->description);
            }
            if ($request->has('event_type') || $request->has('type')) {
                $updateData['type'] = $this->normalizeEventType($request->input('event_type', $request->input('type')));
            }
            if ($request->has('event_date') || $request->has('start_date')) {
                $updateData['start_date'] = $request->input('event_date', $request->input('start_date'));
                if (! $request->has('end_date')) {
                    $updateData['end_date'] = $updateData['start_date'];
                }
            }
            if ($request->has('end_date')) {
                $updateData['end_date'] = $request->end_date;
            }
            if ($request->has('start_time')) {
                $updateData['start_time'] = $request->start_time;
            }
            if ($request->has('end_time')) {
                $updateData['end_time'] = $request->end_time;
            }
            if ($request->has('venue') || $request->has('location')) {
                $updateData['location'] = strip_tags($request->input('venue', $request->input('location')));
            }
            if ($request->has('is_active')) {
                $updateData['is_active'] = $request->is_active;
            }

            $event->update($updateData);

            DB::commit();

            Log::info('Event updated', ['event_id' => $event->id]);

            return response()->json([
                'success' => true,
                'message' => 'Event updated successfully',
                'data' => $event->load(['branch']),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Update event error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to update event',

            ], 500);
        }
    }

    /**
     * Delete event
     */
    public function destroy(Request $request, string $id)
    {
        DB::beginTransaction();
        try {
            $event = Event::findOrFail($id);
            if (! $this->canManageBranch($request, (int) $event->branch_id)) {
                return $this->forbiddenResponse('You do not have access to this branch');
            }
            $event->delete();
            DB::commit();

            Log::info('Event deleted', ['event_id' => $id]);

            return response()->json([
                'success' => true,
                'message' => 'Event deleted successfully',
            ]);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Delete event error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete event',

            ], 500);
        }
    }

    /**
     * Get upcoming events
     */
    public function getUpcoming(Request $request)
    {
        try {
            $query = Event::with(['branch'])
                ->where('start_date', '>=', Carbon::today())
                ->where('is_active', true);
            $this->applyBranchFilter($query, $request);
            $events = $query->orderBy('start_date', 'asc')
                ->limit(10)
                ->get();

            return response()->json([
                'success' => true,
                'data' => $events,
            ]);

        } catch (\Exception $e) {
            Log::error('Get upcoming events error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch upcoming events',

            ], 500);
        }
    }

    /**
     * Get events by type - OPTIMIZED with pagination
     */
    public function getByType(Request $request, string $type)
    {
        try {
            $query = Event::select([
                'id', 'branch_id', 'title', 'description', 'type',
                'start_date', 'end_date', 'start_time', 'end_time', 'location',
                'is_active', 'created_at', 'updated_at',
            ])
                ->with(['branch:id,name,code'])
                ->where('type', $this->normalizeEventType($type))
                ->where('is_active', true);
            $this->applyBranchFilter($query, $request);

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('title', 'like', "{$search}%")
                        ->orWhere('location', 'like', "{$search}%");
                });
            }

            // Define sortable columns
            $sortableColumns = [
                'id',
                'title',
                'start_date',
                'start_time',
                'location',
                'created_at',
            ];

            // Apply pagination and sorting (default: 25 per page, sorted by start_date desc)
            $events = $this->paginateAndSort($query, $request, $sortableColumns, 'start_date', 'desc');

            return response()->json([
                'success' => true,
                'data' => $events->items(),
                'meta' => [
                    'current_page' => $events->currentPage(),
                    'per_page' => $events->perPage(),
                    'total' => $events->total(),
                    'last_page' => $events->lastPage(),
                    'from' => $events->firstItem(),
                    'to' => $events->lastItem(),
                    'has_more_pages' => $events->hasMorePages(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get events by type error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch events',

            ], 500);
        }
    }

    // ==================== HOLIDAYS MANAGEMENT ====================

    /**
     * Get holidays by year
     */
    public function getHolidaysByYear(int $year)
    {
        try {
            $holidays = Holiday::with(['branch', 'creator'])
                ->whereYear('holiday_date', $year)
                ->orderBy('holiday_date', 'asc')
                ->get();

            return response()->json([
                'success' => true,
                'data' => $holidays,
            ]);

        } catch (\Exception $e) {
            Log::error('Get holidays error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch holidays',

            ], 500);
        }
    }

    private function normalizeEventType(?string $type): string
    {
        $value = $type ?: 'Other';
        if (in_array($value, ['Holiday', 'Event'], true)) {
            return 'Other';
        }

        return in_array($value, ['Academic', 'Sports', 'Cultural', 'Meeting', 'Other'], true)
            ? $value
            : 'Other';
    }
}
