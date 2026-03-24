<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Capture;
use App\Models\Category;
use App\Models\User;
use App\Models\ViewLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Carbon\Carbon;
use DateTime;

class CaptureController extends Controller
{
    /**
     * Upload a photo capture
     *
     * EDUCATION: This receives a photo from the mobile app, stores it in S3,
     * and saves metadata to the database.
     */
    public function store(Request $request)
    {
        try {
            $user = $request->user();

            // Log incoming request for debugging
            \Log::info('Capture upload attempt', [
                'user_id' => $user->id,
                'capture_type' => $request->input('capture_type'),
                'has_photo' => $request->hasFile('photo'),
                'has_video' => $request->hasFile('video'),
                'timestamp' => $request->input('timestamp'),
                'all_fields' => array_keys($request->all()),
            ]);

            // Validate input with user context
            // Support both photo and video uploads
            try {
                $validated = $request->validate([
                'capture_type' => 'required|in:photo,video', // 'photo' or 'video'
                'photo' => 'required_if:capture_type,photo|image|max:5120', // 5MB max for photos
                'video' => 'required_if:capture_type,video|file|mimetypes:video/mp4,video/webm|max:51200', // 50MB max for videos
                'video_duration' => 'required_if:capture_type,video|numeric|min:1|max:30', // 30 second limit
                'timestamp' => 'required|string', // Accept string format and parse separately
                'latitude' => 'required|numeric',
                'longitude' => 'required|numeric',
                'address' => 'nullable|string',
                'name' => 'nullable|string|max:255',
                'remarks' => 'nullable|string|max:1000',
                'device_model' => 'nullable|string',
                'category_id' => 'nullable|exists:categories,id,organization_id,' . $user->organization_id,
                ]);
            } catch (\Illuminate\Validation\ValidationException $e) {
                \Log::warning('Validation failed', [
                    'errors' => $e->errors(),
                    'request_data' => array_keys($request->all()),
                ]);
                throw $e;
            }

            $organization = $user->organization;

            // Store capture (photo or video) in local storage
            $captureType = $validated['capture_type'];
            $file = $captureType === 'photo' ? $request->file('photo') : $request->file('video');

            $path = $file->store(
                "captures/{$organization->id}/{$user->id}/" . now()->format('Y-m-d'),
                'local' // MVP: use local storage, later: 's3'
            );

            // Get media URL - using API route instead of direct storage access to avoid symlink issues
            $mediaUrl = url('/api/images/' . $path);

            // Get file size for tracking
            $fileSize = $file->getSize();

            // Use address from request if provided, otherwise use reverse geocoding as fallback
            $address = $validated['address'] ?? $this->reverseGeocode($validated['latitude'], $validated['longitude']);

            // Get today's photo count to determine sequence
            $sequenceNumber = Capture::where('user_id', $user->id)
                ->where('capture_date', now()->format('Y-m-d'))
                ->count() + 1;

            // Generate automatic name if not provided
            $name = $validated['name'] ?? null;
            if (empty($name)) {
                // Auto-generate name with timestamp and location
                // Frontend sends UTC timestamp (toISOString() format)
                // Just use it as-is - it's the same time user saw in watermark preview
                $timestamp = new DateTime($validated['timestamp']);
                $name = "Capture " . $timestamp->format('M j, Y H:i') . " - " . ($validated['address'] ? substr($validated['address'], 0, 50) : 'Location');
            }

            // Create capture record
            $capture = Capture::create([
                'organization_id' => $organization->id,
                'category_id' => $validated['category_id'] ?? null,
                'user_id' => $user->id,
                'photo_url' => $mediaUrl,
                'capture_type' => $captureType,
                'video_duration' => $validated['video_duration'] ?? null,
                'file_size' => $fileSize,
                'timestamp' => $validated['timestamp'],
                'latitude' => $validated['latitude'],
                'longitude' => $validated['longitude'],
                'address' => $address,
                'name' => $name,
                'remarks' => $validated['remarks'] ?? null,
                'device_model' => $validated['device_model'] ?? 'Unknown',
                'capture_date' => now()->format('Y-m-d'),
                'sequence_number' => $sequenceNumber,
                'server_timestamp' => now(),
            ]);

            // Dispatch async job to compress image (photos only, not videos)
            if ($captureType === 'photo') {
                \App\Jobs\CompressCapture::dispatch($capture);
            }

            $mediaType = $captureType === 'photo' ? 'Photo' : 'Video';
            return response()->json([
                'message' => $mediaType . ' captured successfully',
                'capture' => $capture,
            ], 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Capture store error', [
                'message' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
            return response()->json([
                'message' => 'Photo capture failed',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get today's captures for logged-in user
     *
     * EDUCATION: This returns all photos the employee took today,
     * organized chronologically. Excludes soft-deleted captures
     * (deleted photos appear in the trash section instead).
     */
    public function today(Request $request)
    {
        $user = $request->user();

        // Get date from query parameter, default to today
        $date = $request->query('date', now()->format('Y-m-d'));

        \Log::info('Captures today endpoint called', [
            'user_id' => $user->id,
            'requested_date' => $date,
        ]);

        // Exclude soft-deleted captures by default (only non-deleted)
        // Use whereDate() to compare just the date part, ignoring time
        $captures = Capture::where('user_id', $user->id)
            ->whereDate('capture_date', $date)
            ->with('category:id,name,description,parent_id') // Include category info with parent for hierarchy
            ->orderBy('timestamp', 'asc')
            ->get();

        \Log::info('Captures found', [
            'user_id' => $user->id,
            'date' => $date,
            'count' => $captures->count(),
            'capture_ids' => $captures->pluck('id')->toArray(),
        ]);

        return response()->json([
            'count' => $captures->count(),
            'captures' => $captures,
        ]);
    }

    /**
     * Get captures within a date range
     *
     * EDUCATION: This endpoint supports filtering captures across multiple days.
     * Used for "This Week", "This Month", and custom date range filters on the dashboard.
     */
    public function range(Request $request)
    {
        $user = $request->user();

        // Validate date range parameters
        $validated = $request->validate([
            'start_date' => 'required|date_format:Y-m-d',
            'end_date' => 'required|date_format:Y-m-d|after_or_equal:start_date',
        ]);

        // Get captures within the date range
        $captures = Capture::where('user_id', $user->id)
            ->whereBetween('capture_date', [$validated['start_date'], $validated['end_date']])
            ->with('category:id,name,description,parent_id') // Include category info with parent for hierarchy
            ->orderBy('capture_date', 'desc')
            ->orderBy('timestamp', 'desc')
            ->get();

        return response()->json([
            'count' => $captures->count(),
            'captures' => $captures,
        ]);
    }

    /**
     * Get captures for a specific date
     *
     * EDUCATION: Used by admin to view employee's photos from a specific date
     * Note: This endpoint is for admin viewing and should include soft-deleted captures
     * so they can see what was deleted. However, for consistency with the admin dashboard,
     * soft-deleted captures are shown in byOrgAndDate() instead.
     */
    public function byDate(Request $request, $date)
    {
        $validated = $request->validate([
            'user_id' => 'required|integer',
        ]);

        // Authorization: Only supervisors/admins of same org can view
        $user = $request->user();
        if (!in_array($user->role, ['org_admin', 'supervisor'])) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Include soft-deleted captures so admins can see deleted photos with deleted_at indicator
        $captures = Capture::withTrashed()
            ->where('user_id', $validated['user_id'])
            ->where('organization_id', $user->organization_id)
            ->where('capture_date', $date)
            ->with('category:id,name,description,parent_id') // Include category info with parent for hierarchy
            ->orderBy('sequence_number', 'asc')
            ->get();

        // Log view (audit trail)
        foreach ($captures as $capture) {
            ViewLog::create([
                'capture_id' => $capture->id,
                'viewed_by_user_id' => $user->id,
                'viewed_at' => now(),
                'ip_address' => $request->ip(),
            ]);
        }

        return response()->json([
            'count' => $captures->count(),
            'captures' => $captures,
        ]);
    }

    /**
     * Get all captures for an organization on a date
     *
     * EDUCATION: Admin dashboard uses this to get all photos from all employees
     * Note: Includes soft-deleted captures so supervisors/admins can see deleted photos
     * with a deleted_at indicator showing they were deleted by the employee
     */
    public function byOrgAndDate(Request $request, $date)
    {
        $user = $request->user();

        // Authorization: Only org admin/supervisor
        if (!in_array($user->role, ['org_admin', 'supervisor'])) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Build query for captures - withTrashed() includes soft-deleted captures
        $query = Capture::withTrashed()
            ->where('organization_id', $user->organization_id)
            ->where('capture_date', $date);

        // If supervisor, only show captures from employees assigned to them
        if ($user->role === 'supervisor') {
            $query->whereIn('user_id', function($q) use ($user) {
                $column = \Schema::hasColumn('supervisor_relationships', 'supervised_user_id')
                    ? 'supervised_user_id'
                    : 'employee_id';
                $q->select($column)
                  ->from('supervisor_relationships')
                  ->where('supervisor_id', $user->id);
            });
        }

        // Get captures with user and category info
        $captures = $query->with(['user:id,name', 'category:id,name,description'])
            ->orderBy('user_id')
            ->orderBy('sequence_number')
            ->get()
            ->groupBy('user_id');

        // Transform to organized format
        $organized = $captures->map(function ($userCaptures, $userId) {
            return [
                'user_id' => $userId,
                'user_name' => $userCaptures->first()->user->name,
                'photo_count' => $userCaptures->count(),
                'captures' => $userCaptures,
            ];
        })->values();

        return response()->json([
            'date' => $date,
            'employees' => $organized,
        ]);
    }

    /**
     * Update capture with category assignment
     */
    public function updateCategory(Request $request, $id)
    {
        $user = $request->user();

        $validator = Validator::make($request->all(), [
            'category_id' => 'nullable|exists:categories,id,organization_id,' . $user->organization_id,
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => 'Validation failed',
                'errors' => $validator->errors(),
            ], 422);
        }

        // If category_id provided, validate it's a leaf node
        if ($request->category_id) {
            $category = Category::find($request->category_id);

            if (!$category || $category->organization_id !== $user->organization_id) {
                return response()->json([
                    'message' => 'Invalid category for your organization.',
                ], 422);
            }

            // Check if category is a leaf node (can receive captures)
            if (!$category->isLeaf()) {
                return response()->json([
                    'message' => 'Cannot assign captures to parent categories with subcategories. Please select a subcategory.',
                    'errors' => ['category_id' => ['Cannot assign to parent categories.']],
                ], 422);
            }
        }

        // Find the capture and ensure it belongs to the user's organization
        $capture = Capture::where('id', $id)
            ->where('organization_id', $user->organization_id)
            ->firstOrFail();

        // Authorization: Only org_admin and supervisor can update categories for any capture
        // Employee can only update their own captures
        if ($user->role === 'employee' && $capture->user_id !== $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $capture->update([
            'category_id' => $request->category_id ?? null,
        ]);

        // Reload with category info
        $capture->load('category:id,name,description');

        return response()->json([
            'message' => 'Photo category updated successfully',
            'capture' => $capture,
        ]);
    }

    /**
     * Soft delete a capture
     *
     * EDUCATION: Employee can delete their own photos. Deleted photos are soft-deleted
     * (not permanently removed) so managers/admins can still see them with a deleted indicator.
     */
    public function destroy(Request $request, $id)
    {
        $user = $request->user();

        // Find the capture
        $capture = Capture::where('id', $id)
            ->where('organization_id', $user->organization_id)
            ->firstOrFail();

        // Authorization: Only the employee who took the photo or org_admin can delete
        if ($user->role === 'employee' && $capture->user_id !== $user->id) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        // Soft delete the capture
        $capture->delete();

        return response()->json([
            'message' => 'Photo deleted successfully',
            'capture_id' => $capture->id,
            'deleted_at' => $capture->deleted_at,
        ]);
    }

    /**
     * Get employee's deleted (trashed) captures
     *
     * EDUCATION: Employee can view their deleted photos in a trash section
     */
    public function trashed(Request $request)
    {
        $user = $request->user();

        // Only employees can view their own trash
        $captures = Capture::where('user_id', $user->id)
            ->onlyTrashed()
            ->with('category:id,name,description')
            ->orderBy('deleted_at', 'desc')
            ->get();

        return response()->json([
            'count' => $captures->count(),
            'captures' => $captures,
        ]);
    }

    /**
     * Restore a soft-deleted capture
     *
     * EDUCATION: Employee can restore their deleted photos from trash
     */
    public function restore(Request $request, $id)
    {
        $user = $request->user();

        // Find the soft-deleted capture (including trashed)
        $capture = Capture::where('id', $id)
            ->where('organization_id', $user->organization_id)
            ->where('user_id', $user->id)
            ->onlyTrashed()
            ->firstOrFail();

        // Restore the capture
        $capture->restore();

        return response()->json([
            'message' => 'Photo restored successfully',
            'capture' => $capture->load('category:id,name,description'),
        ]);
    }

    /**
     * Get monthly summary of captures for calendar view
     *
     * Returns the number of captures per day for a specific month.
     * Used by the frontend calendar to show which days have captures.
     */
    public function getMonthSummary(Request $request)
    {
        $validated = $request->validate([
            'year' => 'required|integer|min:2020|max:2030',
            'month' => 'required|integer|min:1|max:12',
        ]);

        $user = $request->user();
        $year = $validated['year'];
        $month = $validated['month'];

        // Get capture counts grouped by date for the month
        // Exclude soft-deleted captures to match the behavior of the 'today' endpoint
        $captures = Capture::where('user_id', $user->id)
            ->whereYear('capture_date', $year)
            ->whereMonth('capture_date', $month)
            ->whereNull('deleted_at')
            ->selectRaw('capture_date, COUNT(*) as count')
            ->groupBy('capture_date')
            ->get();

        // Debug logging
        \Log::info('Calendar month summary', [
            'user_id' => $user->id,
            'year' => $year,
            'month' => $month,
            'capture_count' => $captures->count(),
            'captures' => $captures->toArray(),
        ]);

        // Convert to key-value format: { "2025-12-09": 3, "2025-12-13": 5 }
        // Format capture_date as YYYY-MM-DD string
        $summary = $captures->mapWithKeys(function ($item) {
            $dateStr = Carbon::parse($item->capture_date)->format('Y-m-d');
            return [$dateStr => $item->count];
        });

        return response()->json([
            'year' => $year,
            'month' => $month,
            'summary' => $summary,
        ]);
    }

    /**
     * Reverse geocoding fallback
     * For MVP, just return coordinates as address string
     * In production, implement with Google Maps API or similar service
     */
    private function reverseGeocode($latitude, $longitude)
    {
        return "Coordinates: {$latitude}, {$longitude}";
    }
}
