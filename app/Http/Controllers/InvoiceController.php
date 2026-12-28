<?php

namespace App\Http\Controllers;

use App\Http\Traits\PaginatesAndSorts;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Student;
use App\Models\Transaction;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

/**
 * Invoice module is unused in the current school app.
 * Fees and Accounts cover finance. APIs stay available if the module is restored later.
 */
class InvoiceController extends Controller
{
    use PaginatesAndSorts;

    /**
     * Get all invoices - OPTIMIZED with pagination
     */
    public function index(Request $request)
    {
        try {
            $user = Auth::user();

            // 🚀 OPTIMIZED: Select only needed columns and limit eager loading
            $query = Invoice::select([
                'id', 'invoice_number', 'branch_id', 'student_id', 'customer_name',
                'customer_email', 'customer_phone', 'invoice_date', 'due_date',
                'invoice_type', 'subtotal', 'tax_amount', 'discount_amount',
                'total_amount', 'paid_amount', 'balance_amount', 'status',
                'payment_status', 'payment_method', 'payment_date', 'academic_year', 'academic_year_id', 'created_by',
                'created_at', 'updated_at',
            ])
                ->with([
                    'branch:id,name,code',
                    'createdBy:id,first_name,last_name,email',
                    'items:id,invoice_id,description,quantity,unit_price,amount',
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

            // Filters
            if ($request->has('status')) {
                $query->where('status', $request->status);
            }

            if ($request->has('payment_status')) {
                $query->where('payment_status', $request->payment_status);
            }

            if ($request->has('student_id')) {
                $query->where('student_id', $request->student_id);
            }

            if ($request->filled('from_date') || $request->filled('to_date')) {
                \App\Support\InclusiveDateRange::apply(
                    $query,
                    'invoice_date',
                    $request->input('from_date'),
                    $request->input('to_date')
                );
            }

            if ($request->has('overdue') && $request->boolean('overdue')) {
                $query->overdue();
            }

            if ($request->filled('academic_year') || $request->filled('academic_year_id') || $request->attributes->get('academic_year_id')) {
                [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
                $this->applyAcademicYearScope($query, $academicYearId, $academicYearName);
            }

            // OPTIMIZED Search filter - prefix search for better index usage
            if ($request->has('search') && ! empty($request->search)) {
                $search = strip_tags($request->search);
                $query->where(function ($q) use ($search) {
                    $q->where('invoice_number', 'like', "{$search}%")
                        ->orWhere('customer_name', 'like', "{$search}%");
                });
            }

            // Define sortable columns
            $sortableColumns = [
                'id',
                'invoice_number',
                'invoice_date',
                'due_date',
                'customer_name',
                'total_amount',
                'status',
                'payment_status',
                'created_at',
            ];

            // Apply pagination and sorting (default: 25 per page, sorted by invoice_date desc)
            $invoices = $this->paginateAndSort($query, $request, $sortableColumns, 'invoice_date', 'desc');

            return response()->json([
                'success' => true,
                'message' => 'Invoices retrieved successfully',
                'data' => $invoices->items(),
                'meta' => [
                    'current_page' => $invoices->currentPage(),
                    'per_page' => $invoices->perPage(),
                    'total' => $invoices->total(),
                    'last_page' => $invoices->lastPage(),
                    'from' => $invoices->firstItem(),
                    'to' => $invoices->lastItem(),
                    'has_more_pages' => $invoices->hasMorePages(),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Get invoices error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch invoices',

            ], 500);
        }
    }

    /**
     * Search transactions for invoice generation
     * Supports: Student name/roll, Teacher name, Expense names, Date range
     */
    public function searchTransactions(Request $request)
    {
        try {
            $query = Transaction::with(['branch', 'category'])
                ->where('status', 'Approved');

            // Filter by transaction type (Income or Expense)
            if ($request->has('type')) {
                $query->where('type', $request->type);
            } else {
                // Default: both income and expense
                $query->whereIn('type', ['Income', 'Expense']);
            }

            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            // OPTIMIZED Enhanced search: Student name, roll number, teacher name, expense name
            // Use prefix search where possible for better index usage
            if ($request->has('search_term')) {
                $searchTerm = strip_tags($request->search_term);

                $query->where(function ($q) use ($searchTerm) {
                    // Search by party name - prefix search when possible
                    $q->where('party_name', 'like', $searchTerm.'%')
                        ->orWhere('description', 'like', $searchTerm.'%');

                    // Search by student roll number or name - prefix search for roll_number and admission_number
                    $q->orWhereExists(function ($subQ) use ($searchTerm) {
                        $subQ->select(DB::raw(1))
                            ->from('students')
                            ->whereColumn('students.id', 'transactions.party_id')
                            ->where('transactions.party_type', 'Student')
                            ->where(function ($studentQ) use ($searchTerm) {
                                $studentQ->where('roll_number', 'like', $searchTerm.'%')
                                    ->orWhere('admission_number', 'like', $searchTerm.'%')
                                    ->orWhere('first_name', 'like', $searchTerm.'%')
                                    ->orWhere('last_name', 'like', $searchTerm.'%');
                            });
                    });

                    // Search by teacher name - prefix search
                    $q->orWhereExists(function ($subQ) use ($searchTerm) {
                        $subQ->select(DB::raw(1))
                            ->from('users')
                            ->whereColumn('users.id', 'transactions.party_id')
                            ->where('transactions.party_type', 'Teacher')
                            ->where('role', 'Teacher')
                            ->where(function ($teacherQ) use ($searchTerm) {
                                $teacherQ->where('first_name', 'like', $searchTerm.'%')
                                    ->orWhere('last_name', 'like', $searchTerm.'%');
                            });
                    });
                });
            }

            // Legacy party_name filter (for backward compatibility) - OPTIMIZED to prefix search
            if ($request->has('party_name')) {
                $query->where('party_name', 'like', $request->party_name.'%');
            }

            if ($request->has('category_id')) {
                $query->where('category_id', $request->category_id);
            }

            // Inclusive start-to-end date range
            \App\Support\InclusiveDateRange::apply(
                $query,
                'transaction_date',
                $request->input('from_date'),
                $request->input('to_date')
            );

            // Exclude transactions already invoiced (unless explicitly requested)
            if (! $request->has('include_invoiced') || ! $request->boolean('include_invoiced')) {
                $query->whereDoesntHave('invoices');
            }

            $transactions = $query->orderBy('transaction_date', 'desc')
                ->limit($request->get('limit', 100))
                ->get();

            // OPTIMIZED: Batch load students and teachers to avoid N+1 queries
            $studentIds = $transactions->filter(function ($t) {
                return $t->party_type === 'Student' && $t->party_id;
            })->pluck('party_id')->unique()->filter();

            $teacherIds = $transactions->filter(function ($t) {
                return $t->party_type === 'Teacher' && $t->party_id;
            })->pluck('party_id')->unique()->filter();

            // Single query for all students
            $students = $studentIds->isEmpty() ? collect() : DB::table('students')
                ->whereIn('id', $studentIds)
                ->get()
                ->keyBy('id');

            // Single query for all teachers
            $teachers = $teacherIds->isEmpty() ? collect() : DB::table('users')
                ->whereIn('id', $teacherIds)
                ->get()
                ->keyBy('id');

            // Map to transactions (0 queries in loop)
            $transactions->each(function ($transaction) use ($students, $teachers) {
                if ($transaction->party_type === 'Student') {
                    $student = $students->get($transaction->party_id);
                    if ($student) {
                        $transaction->student_details = [
                            'name' => $student->first_name.' '.$student->last_name,
                            'roll_number' => $student->roll_number,
                            'admission_number' => $student->admission_number,
                        ];
                    }
                }

                if ($transaction->party_type === 'Teacher') {
                    $teacher = $teachers->get($transaction->party_id);
                    if ($teacher) {
                        $transaction->teacher_details = [
                            'name' => $teacher->first_name.' '.$teacher->last_name,
                            'email' => $teacher->email,
                        ];
                    }
                }
            });

            return response()->json([
                'success' => true,
                'data' => $transactions,
                'count' => $transactions->count(),
            ]);

        } catch (\Exception $e) {
            Log::error('Search transactions error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to search transactions',

            ], 500);
        }
    }

    /**
     * Generate invoice from transactions
     */
    public function generateFromTransactions(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'transaction_ids' => 'required|array|min:1',
                'transaction_ids.*' => 'exists:transactions,id',
                'invoice_date' => 'required|date',
                'due_date' => 'required|date|after_or_equal:invoice_date',
                'customer_name' => 'required|string',
                'tax_percentage' => 'nullable|numeric|min:0|max:100',
                'discount_percentage' => 'nullable|numeric|min:0|max:100',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            $transactions = Transaction::with('category')->whereIn('id', $request->transaction_ids)->get();

            if ($transactions->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No valid transactions found',
                ], 404);
            }

            // Calculate amounts
            $subtotal = $transactions->sum('amount');
            $taxPercentage = $request->tax_percentage ?? 0;
            $discountPercentage = $request->discount_percentage ?? 0;

            $taxAmount = ($subtotal * $taxPercentage) / 100;
            $discountAmount = ($subtotal * $discountPercentage) / 100;
            $totalAmount = $subtotal + $taxAmount - $discountAmount;

            [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);

            // Create invoice
            $invoice = Invoice::create([
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'branch_id' => $request->branch_id ?? $transactions->first()->branch_id,
                'student_id' => $request->student_id,
                'customer_name' => $request->customer_name,
                'customer_email' => $request->customer_email,
                'customer_phone' => $request->customer_phone,
                'customer_address' => $request->customer_address,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'invoice_type' => $request->invoice_type ?? 'Fee Payment',
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'tax_percentage' => $taxPercentage,
                'discount_amount' => $discountAmount,
                'discount_percentage' => $discountPercentage,
                'total_amount' => $totalAmount,
                'paid_amount' => 0,
                'balance_amount' => $totalAmount,
                'status' => 'Draft',
                'payment_status' => 'Unpaid',
                'notes' => $request->notes,
                'terms_conditions' => $request->terms_conditions ?? 'Payment due within 30 days',
                'academic_year' => $academicYearName ?? date('Y').'-'.(date('Y') + 1),
                'academic_year_id' => $academicYearId,
                'created_by' => auth()->id(),
            ]);

            // Create invoice items from transactions
            foreach ($transactions as $transaction) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'transaction_id' => $transaction->id,
                    'item_type' => 'Service',
                    'description' => $transaction->description ?? $transaction->category->name,
                    'quantity' => 1,
                    'unit_price' => $transaction->amount,
                    'amount' => $transaction->amount,
                ]);

                // Link transaction to invoice
                DB::table('invoice_transaction')->insert([
                    'invoice_id' => $invoice->id,
                    'transaction_id' => $transaction->id,
                    'amount' => $transaction->amount,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::commit();

            // Manually load student data if needed
            if ($invoice->student_id) {
                $student = DB::table('students')
                    ->leftJoin('users', 'students.user_id', '=', 'users.id')
                    ->where('students.id', $invoice->student_id)
                    ->select('students.id', 'students.admission_number', 'users.first_name', 'users.last_name', 'users.email', 'users.phone')
                    ->first();
                if ($student) {
                    $invoice->student = [
                        'id' => $student->id,
                        'first_name' => $student->first_name,
                        'last_name' => $student->last_name,
                        'admission_number' => $student->admission_number ?? null,
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice generated successfully from '.count($transactions).' transaction(s)',
                'data' => $invoice->load(['items', 'transactions']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Generate invoice error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate invoice',

            ], 500);
        }
    }

    /**
     * Create manual invoice (without transactions)
     */
    public function store(Request $request)
    {
        try {
            $user = Auth::user();

            if (! in_array($user->role, ['SuperAdmin', 'BranchAdmin', 'Accountant'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'branch_id' => 'required|exists:branches,id',
                'customer_name' => 'required|string',
                'invoice_date' => 'required|date',
                'due_date' => 'required|date|after_or_equal:invoice_date',
                'invoice_type' => 'required',
                'items' => 'required|array|min:1',
                'items.*.description' => 'required|string',
                'items.*.quantity' => 'required|integer|min:1',
                'items.*.unit_price' => 'required|numeric|min:0',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            DB::beginTransaction();

            // Calculate amounts
            $subtotal = 0;
            foreach ($request->items as $item) {
                $subtotal += $item['quantity'] * $item['unit_price'];
            }

            $taxPercentage = $request->tax_percentage ?? 0;
            $discountPercentage = $request->discount_percentage ?? 0;

            $taxAmount = ($subtotal * $taxPercentage) / 100;
            $discountAmount = ($subtotal * $discountPercentage) / 100;
            $totalAmount = $subtotal + $taxAmount - $discountAmount;

            $branchId = $user->role === 'BranchAdmin' ? $user->branch_id : $request->branch_id;
            [$academicYearId, $academicYearName] = $this->resolveAcademicYearFromRequest($request);
            $schoolId = $branchId
                ? (\App\Models\Branch::query()->where('id', $branchId)->value('school_id') ?? $this->getCurrentSchoolId($request))
                : $this->getCurrentSchoolId($request);

            $invoice = Invoice::create([
                'invoice_number' => Invoice::generateInvoiceNumber(),
                'school_id' => $schoolId,
                'branch_id' => $branchId,
                'student_id' => $request->student_id,
                'customer_name' => $request->customer_name,
                'customer_email' => $request->customer_email,
                'customer_phone' => $request->customer_phone,
                'customer_address' => $request->customer_address,
                'invoice_date' => $request->invoice_date,
                'due_date' => $request->due_date,
                'invoice_type' => $request->invoice_type,
                'subtotal' => $subtotal,
                'tax_amount' => $taxAmount,
                'tax_percentage' => $taxPercentage,
                'discount_amount' => $discountAmount,
                'discount_percentage' => $discountPercentage,
                'total_amount' => $totalAmount,
                'paid_amount' => 0,
                'balance_amount' => $totalAmount,
                'status' => 'Draft',
                'payment_status' => 'Unpaid',
                'notes' => $request->notes,
                'terms_conditions' => $request->terms_conditions ?? 'Payment due within 30 days',
                'academic_year' => $academicYearName ?? date('Y').'-'.(date('Y') + 1),
                'academic_year_id' => $academicYearId,
                'created_by' => $user->id,
            ]);

            // Create items
            foreach ($request->items as $itemData) {
                InvoiceItem::create([
                    'invoice_id' => $invoice->id,
                    'item_type' => $itemData['item_type'] ?? 'Service',
                    'description' => strip_tags($itemData['description']),
                    'quantity' => $itemData['quantity'],
                    'unit_price' => $itemData['unit_price'],
                    'amount' => $itemData['quantity'] * $itemData['unit_price'],
                ]);
            }

            DB::commit();

            // Manually load student data if needed
            if ($invoice->student_id) {
                $student = DB::table('students')
                    ->leftJoin('users', 'students.user_id', '=', 'users.id')
                    ->where('students.id', $invoice->student_id)
                    ->select('students.id', 'students.admission_number', 'users.first_name', 'users.last_name', 'users.email', 'users.phone')
                    ->first();
                if ($student) {
                    $invoice->student = [
                        'id' => $student->id,
                        'first_name' => $student->first_name,
                        'last_name' => $student->last_name,
                        'admission_number' => $student->admission_number ?? null,
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'data' => $invoice->load(['items', 'branch']),
            ], 201);

        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Create invoice error', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to create invoice',
            ], 500);
        }
    }

    /**
     * Get single invoice
     */
    public function mine(Request $request)
    {
        $student = Student::query()->where('user_id', $request->user()->id)->first();
        if (! $student) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $rows = Invoice::query()
            ->with('items:id,invoice_id,description,quantity,unit_price,amount')
            ->where('student_id', $student->id)
            ->latest('id')
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $rows]);
    }

    public function printPdf($id)
    {
        $invoice = Invoice::with(['branch', 'items'])->findOrFail($id);
        if (! $this->canReadInvoice(request(), $invoice)) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to perform this action',
            ], 403);
        }

        $rows = '';
        foreach ($invoice->items as $item) {
            $rows .= '<tr><td>'.e($item->description).'</td><td>'.e($item->quantity).'</td><td>'.e($item->unit_price).'</td><td>'.e($item->amount).'</td></tr>';
        }
        $html = '<html><body style="font-family:sans-serif"><h1>Invoice '.e($invoice->invoice_number).'</h1>'
            .'<p>'.e($invoice->branch?->name).'</p>'
            .'<p>Bill to: '.e($invoice->customer_name).'</p>'
            .'<p>Date: '.e(optional($invoice->invoice_date)->toDateString()).' · Due: '.e(optional($invoice->due_date)->toDateString()).'</p>'
            .'<p>Status: '.e($invoice->status).' · '.e($invoice->payment_status).'</p>'
            .'<table width="100%" cellpadding="6" border="1" cellspacing="0"><tr><th>Description</th><th>Qty</th><th>Price</th><th>Amount</th></tr>'.$rows.'</table>'
            .'<p>Total: '.e($invoice->total_amount).'</p><p>Paid: '.e($invoice->paid_amount).'</p><p>Balance: '.e($invoice->balance_amount).'</p>'
            .'</body></html>';

        return Pdf::loadHTML($html)->download('invoice-'.$invoice->invoice_number.'.pdf');
    }

    private function canReadInvoice(Request $request, Invoice $invoice): bool
    {
        $user = $request->user();
        $student = Student::query()->where('user_id', $user->id)->first();
        if ($student && (int) $invoice->student_id === (int) $student->id) {
            return true;
        }
        if (! $user->hasPermission('invoices.view')) {
            return false;
        }

        return ! $invoice->branch_id || $this->canAccessBranch($request, (int) $invoice->branch_id);
    }

    public function show($id)
    {
        try {
            $invoice = Invoice::with(['branch', 'createdBy', 'items', 'transactions'])->findOrFail($id);
            if (! $this->canReadInvoice(request(), $invoice)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to perform this action',
                ], 403);
            }

            // Manually load student data if student_id exists
            if ($invoice->student_id) {
                $student = DB::table('students')
                    ->leftJoin('users', 'students.user_id', '=', 'users.id')
                    ->where('students.id', $invoice->student_id)
                    ->select('students.id', 'students.admission_number', 'users.first_name', 'users.last_name', 'users.email', 'users.phone')
                    ->first();
                if ($student) {
                    $invoice->student = [
                        'id' => $student->id,
                        'first_name' => $student->first_name,
                        'last_name' => $student->last_name,
                        'admission_number' => $student->admission_number ?? null,
                        'email' => $student->email ?? null,
                        'phone' => $student->phone ?? null,
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'data' => $invoice,
            ]);

        } catch (\Exception $e) {
            Log::error('Get invoice error', ['error' => $e->getMessage(), 'line' => $e->getLine()]);

            return response()->json([
                'success' => false,
                'message' => 'Invoice not found',

            ], 500);
        }
    }

    /**
     * Update invoice
     */
    public function update(Request $request, $id)
    {
        try {
            $invoice = Invoice::findOrFail($id);
            if (! $this->canReadInvoice($request, $invoice)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to perform this action',
                ], 403);
            }

            if ($invoice->status === 'Paid') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot edit paid invoice',
                ], 403);
            }

            DB::beginTransaction();

            $updateData = $request->only([
                'customer_name', 'customer_email', 'customer_phone', 'customer_address',
                'due_date', 'notes', 'terms_conditions', 'status',
            ]);

            // Update items if provided
            if ($request->has('items')) {
                $invoice->items()->delete();

                $subtotal = 0;
                foreach ($request->items as $itemData) {
                    $amount = $itemData['quantity'] * $itemData['unit_price'];
                    $subtotal += $amount;

                    InvoiceItem::create([
                        'invoice_id' => $invoice->id,
                        'description' => strip_tags($itemData['description']),
                        'quantity' => $itemData['quantity'],
                        'unit_price' => $itemData['unit_price'],
                        'amount' => $amount,
                    ]);
                }

                $taxAmount = ($subtotal * $invoice->tax_percentage) / 100;
                $discountAmount = ($subtotal * $invoice->discount_percentage) / 100;
                $totalAmount = $subtotal + $taxAmount - $discountAmount;

                $updateData['subtotal'] = $subtotal;
                $updateData['tax_amount'] = $taxAmount;
                $updateData['discount_amount'] = $discountAmount;
                $updateData['total_amount'] = $totalAmount;
                $updateData['balance_amount'] = $totalAmount - $invoice->paid_amount;
            }

            $invoice->update($updateData);

            DB::commit();

            $invoice = $invoice->fresh(['items', 'branch']);

            // Manually load student data if needed
            if ($invoice->student_id) {
                $student = DB::table('students')
                    ->leftJoin('users', 'students.user_id', '=', 'users.id')
                    ->where('students.id', $invoice->student_id)
                    ->select('students.id', 'students.admission_number', 'users.first_name', 'users.last_name', 'users.email', 'users.phone')
                    ->first();
                if ($student) {
                    $invoice->student = [
                        'id' => $student->id,
                        'first_name' => $student->first_name,
                        'last_name' => $student->last_name,
                        'admission_number' => $student->admission_number ?? null,
                    ];
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice updated successfully',
                'data' => $invoice,
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to update invoice',
            ], 500);
        }
    }

    /**
     * Delete invoice
     */
    public function destroy($id)
    {
        try {
            $user = Auth::user();

            if (! in_array($user->role, ['SuperAdmin', 'BranchAdmin'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Access denied',
                ], 403);
            }

            $invoice = Invoice::findOrFail($id);
            if (! $this->canReadInvoice(request(), $invoice)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to perform this action',
                ], 403);
            }

            if ($invoice->status === 'Paid') {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot delete paid invoice',
                ], 403);
            }

            $invoice->delete();

            return response()->json([
                'success' => true,
                'message' => 'Invoice deleted successfully',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete invoice',
            ], 500);
        }
    }

    /**
     * Record payment
     */
    public function recordPayment(Request $request, $id)
    {
        try {
            $invoice = Invoice::findOrFail($id);
            if (! $this->canReadInvoice($request, $invoice)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to perform this action',
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'amount' => 'required|numeric|min:0',
                'payment_method' => 'required|string',
                'payment_date' => 'required|date',
                'payment_reference' => 'nullable|string',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            if ((float) $request->amount > (float) $invoice->balance_amount) {
                return response()->json([
                    'success' => false,
                    'message' => 'Payment cannot exceed the remaining invoice balance',
                ], 422);
            }

            DB::beginTransaction();

            $newPaidAmount = $invoice->paid_amount + $request->amount;
            $newBalance = max(0, $invoice->total_amount - $newPaidAmount);

            $paymentStatus = 'Unpaid';
            $status = $invoice->status;

            if ($newPaidAmount >= $invoice->total_amount) {
                $paymentStatus = 'Paid';
                $status = 'Paid';
            } elseif ($newPaidAmount > 0) {
                $paymentStatus = 'Partial';
                $status = 'Partial';
            }

            $invoice->update([
                'paid_amount' => $newPaidAmount,
                'balance_amount' => $newBalance,
                'payment_status' => $paymentStatus,
                'status' => $status,
                'payment_method' => $request->payment_method,
                'payment_reference' => $request->payment_reference,
                'payment_date' => $request->payment_date,
            ]);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Payment recorded successfully',
                'data' => $invoice->fresh(['items']),
            ]);

        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'success' => false,
                'message' => 'Failed to record payment',
            ], 500);
        }
    }

    /**
     * Send invoice
     */
    public function sendInvoice($id)
    {
        try {
            $invoice = Invoice::findOrFail($id);
            if (! $this->canReadInvoice(request(), $invoice)) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to perform this action',
                ], 403);
            }

            $invoice->update([
                'status' => 'Sent',
                'sent_at' => now(),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Invoice marked as sent',
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send invoice',
            ], 500);
        }
    }

    /**
     * Get invoice statistics
     */
    public function getStats(Request $request)
    {
        try {
            $query = Invoice::query();
            $schoolId = $this->getCurrentSchoolId($request);
            if ($schoolId) {
                $query->where('school_id', $schoolId);
            }

            $accessibleBranchIds = $this->permissionScopedBranchIds($request);
            if ($accessibleBranchIds !== 'all') {
                if (! empty($accessibleBranchIds)) {
                    $query->whereIn('branch_id', $accessibleBranchIds);
                } else {
                    $query->whereRaw('1 = 0');
                }
            }

            if ($request->has('branch_id')) {
                $query->where('branch_id', $request->branch_id);
            }

            $totalInvoices = $query->count();
            $totalAmount = $query->sum('total_amount');
            $paidAmount = $query->sum('paid_amount');
            $pendingAmount = $query->sum('balance_amount');

            $overdueInvoices = (clone $query)->overdue()->count();
            $draftInvoices = (clone $query)->where('status', 'Draft')->count();
            $paidInvoices = (clone $query)->where('payment_status', 'Paid')->count();
            $partialInvoices = (clone $query)->where('payment_status', 'Partial')->count();

            return response()->json([
                'success' => true,
                'data' => [
                    'total_invoices' => $totalInvoices,
                    'total_amount' => (float) $totalAmount,
                    'paid_amount' => (float) $paidAmount,
                    'pending_amount' => (float) $pendingAmount,
                    'overdue_invoices' => $overdueInvoices,
                    'draft_invoices' => $draftInvoices,
                    'paid_invoices' => $paidInvoices,
                    'partial_invoices' => $partialInvoices,
                ],
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch statistics',
            ], 500);
        }
    }
}
