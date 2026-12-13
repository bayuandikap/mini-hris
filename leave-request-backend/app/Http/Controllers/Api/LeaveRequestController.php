<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LeaveRequest;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LeaveRequestController extends Controller
{
    // GET /api/leaves (Untuk HR di Next.js)
    public function index()
    {
        return response()->json(LeaveRequest::with('employee')->latest()->get());
    }

    // POST /api/leaves (Dari Flutter)
    public function store(Request $request)
    {
        $validated = $request->validate([
            'employee_id' => 'required|integer|exists:employees,id',
            'reason'      => 'required|string',
            'start_date'  => 'required|date',
            'end_date'    => 'required|date|after_or_equal:start_date',
        ]);

        return DB::transaction(function () use ($validated) {
            // Lock the parent employee row so concurrent submissions from the same user serialize
            $employee = Employee::where('id', $validated['employee_id'])
                ->lockForUpdate()
                ->firstOrFail();

            // Prevent overlapping pending/approved leave requests
            $hasOverlap = LeaveRequest::where('employee_id', $employee->id)
                ->whereIn('status', ['pending', 'approved'])
                ->where(function ($query) use ($validated) {
                    $query->where('start_date', '<=', $validated['end_date'])
                          ->where('end_date', '>=', $validated['start_date']);
                })
                ->exists();

            if ($hasOverlap) {
                throw ValidationException::withMessages([
                    'start_date' => ['You already have a pending or approved leave request overlapping these dates.'],
                ]);
            }

            $leave = LeaveRequest::create($validated);

            return response()->json($leave, 201);
        });
    }

    // PATCH /api/leaves/{id}/status (Approval dari HR di Next.js)
    public function updateStatus(Request $request, $id)
    {
        $validated = $request->validate([
            'status'           => 'required|in:approved,rejected',
            'rejection_reason' => 'nullable|string|required_if:status,rejected',
        ]);

        return DB::transaction(function () use ($validated, $id) {
            // Lock the leave request row to prevent simultaneous HR approvals
            $leave = LeaveRequest::where('id', $id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($leave->status !== 'pending') {
                throw ValidationException::withMessages([
                    'status' => ['This leave request has already been processed.'],
                ]);
            }

            // If your employees table tracks leave quota, lock and deduct atomically here:
            if ($validated['status'] === 'approved') {
                $employee = Employee::where('id', $leave->employee_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $days = Carbon::parse($leave->start_date)->diffInDays(Carbon::parse($leave->end_date)) + 1;

                if (isset($employee->leave_balance) && $employee->leave_balance < $days) {
                    throw ValidationException::withMessages([
                        'status' => ['Insufficient leave balance.'],
                    ]);
                }

                if (isset($employee->leave_balance)) {
                    $employee->decrement('leave_balance', $days);
                }
            }

            $leave->status = $validated['status'];
            $leave->rejection_reason = $validated['status'] === 'rejected'
                ? $validated['rejection_reason']
                : null;
            $leave->save();

            return response()->json($leave);
        });
    }
}
