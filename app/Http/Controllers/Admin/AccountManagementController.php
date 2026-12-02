<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Imports\AccountsImport;
use App\Models\Recipient;
use App\Models\Unit;
use App\Models\Student;
use App\Models\AuditLog;
use App\Models\User as AppUser;
use App\Notifications\AccountUpdateNotification;
use App\Services\TicketAssignmentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;

class AccountManagementController extends Controller
{
    protected function normalizeMiddleName(mixed $middleName): string
    {
        $middleName = trim((string) $middleName);
        $middleName = rtrim($middleName, '.');

        if ($middleName === '') {
            return '';
        }

        return preg_match('/^[A-Za-z]$/', $middleName) === 1 ? '' : $middleName;
    }

    protected function buildFullName(Request $request, ?string $fallback = null): string
    {
        $firstName = trim((string) $request->input('first_name', ''));
        $middleName = $this->normalizeMiddleName($request->input('middle_name', ''));
        $lastName = trim((string) $request->input('last_name', ''));

        $candidate = implode(' ', array_filter([$firstName, $middleName, $lastName], fn ($value) => $value !== ''));

        return $candidate !== '' ? $candidate : trim((string) ($fallback ?? $request->input('name', '')));
    }

    /**
     * A student's college must be configured in System Settings, and the program must be one it offers.
     */
    protected function collegeAndProgramRules(Request $request): array
    {
        $collegeId = Unit::query()->colleges()->where('name', $request->input('college'))->value('id');

        return [
            'college' => ['required', 'string', Rule::exists('units', 'name')->where('type', Unit::TYPE_COLLEGE)],
            'program' => ['required', 'string', Rule::exists('programs', 'name')->where('unit_id', $collegeId)],
        ];
    }

    /**
     * Display all accounts.
     */
    public function index(Request $request): View
    {
        $applyFilters = function ($query) use ($request) {
            if ($request->filled('search')) {
                $search = trim($request->input('search'));

                $query->where(function ($query) use ($search) {
                    $query->where('name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%')
                        ->orWhereHas('student', fn ($studentQuery) => $studentQuery->where('student_id', 'like', '%' . $search . '%'))
                        ->orWhereHas('recipient', fn ($recipientQuery) => $recipientQuery->where('staff_id', 'like', '%' . $search . '%'));
                });
            }

            if ($request->filled('status_filter')) {
                $query->where('is_active', $request->input('status_filter') === 'active');
            }

            if ($request->filled('unit_filter')) {
                $unit = $request->input('unit_filter');

                if ($request->input('category_filter', 'students') === 'recipients') {
                    $query->whereHas('recipient', fn ($recipientQuery) => $recipientQuery->where('unit', $unit));
                } else {
                    $query->whereHas('student', fn ($studentQuery) => $studentQuery->where('college', $unit));
                }
            }

            if ($request->filled('program_filter')) {
                $query->whereHas('student', fn ($studentQuery) => $studentQuery->where('program', $request->input('program_filter')));
            }

            if ($request->filled('year_filter')) {
                $query->whereHas('student', fn ($studentQuery) => $studentQuery->where('year_level', $request->input('year_filter')));
            }

            if ($request->filled('block_filter')) {
                $query->whereHas('student', fn ($studentQuery) => $studentQuery->where('block', $request->input('block_filter')));
            }

            return $query;
        };

        $studentUsers = $applyFilters(AppUser::with(['student', 'recipient'])
            ->where('role', AppUser::ROLE_STUDENT));

        $direction = $request->input('sort_id', 'asc') === 'asc' ? 'asc' : 'desc';
        $studentUsers = $studentUsers
            ->leftJoin('students', 'students.user_id', '=', 'users.id')
            ->orderByRaw("CAST(students.student_id AS UNSIGNED) {$direction}")
            ->orderBy('users.id', $direction)
            ->select('users.*');

        $studentUsers = $studentUsers->paginate(15, ['*'], 'students_page')
            ->appends(array_merge($request->query(), ['category_filter' => 'students']));

        $recipientUsers = $applyFilters(AppUser::with(['student', 'recipient'])
            ->whereIn('role', [AppUser::ROLE_RECIPIENT, AppUser::ROLE_SDS_ADMIN]));

        $recipientUsers = $recipientUsers
            ->leftJoin('recipients', 'recipients.user_id', '=', 'users.id')
            ->orderBy('recipients.staff_id', $direction)
            ->orderBy('users.id', $direction)
            ->select('users.*');

        $recipientUsers = $recipientUsers
            ->paginate(15, ['*'], 'recipients_page')
            ->appends(array_merge($request->query(), ['category_filter' => 'recipients']));

        // Students pick from the colleges; recipients may belong to a college or an office.
        $units = Unit::query()
            ->with(['designations', 'programs'])
            ->orderBy('name')
            ->get();
        $colleges = $units->where('type', Unit::TYPE_COLLEGE)->values();

        return view('admin.accounts.index', compact('studentUsers', 'recipientUsers', 'units', 'colleges'));
    }

    /**
     * Store a new account.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:255', 'regex:/^[\p{L}-]+$/u'],
            'last_name' => ['required', 'string', 'max:255', 'regex:/^[\p{L}-]+$/u'],
            'middle_name' => ['nullable', 'string', 'max:255', 'regex:/^[\p{L}-]+$/u'],
            'email' => ['required', 'email', 'regex:/\A[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\z/', 'unique:users,email'],
            'role' => 'required|in:student,recipient',
        ]);

        $fullName = $this->buildFullName($request);
        $username = null;

        if ($validated['role'] === AppUser::ROLE_STUDENT) {
            $studentData = $request->validate([
                'student_id' => ['required', 'regex:/^\d{8}$/'],
                ...$this->collegeAndProgramRules($request),
                'year_level' => 'required|integer|between:1,4',
                'block' => 'nullable|integer|min:1',
            ]);
            $username = $request->student_id;
        }

        if ($validated['role'] === AppUser::ROLE_RECIPIENT) {
            $recipientData = $request->validate([
                'staff_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9-]+$/'],
                'unit' => ['required', 'string', Rule::exists('units', 'name')],
                'designation' => ['required', 'string', 'max:255'],
            ]);
            $username = $request->staff_id;
        }

        $defaultPassword = $username ?? $validated['email'];

        $user = AppUser::create([
            'name' => $fullName,
            'first_name' => $request->input('first_name'),
            'middle_name' => $request->input('middle_name'),
            'last_name' => $request->input('last_name'),
            'username' => $username,
            'email' => $validated['email'],
            'password' => Hash::make($defaultPassword),
            'must_change_password' => true,
            'role' => $validated['role'],
            'is_active' => false,
            'email_verified_at' => null,
        ]);

        if ($validated['role'] === AppUser::ROLE_STUDENT) {

            Student::create([
                'user_id' => $user->id,
                'student_id' => $studentData['student_id'],
                'college' => $studentData['college'],
                'program' => $studentData['program'],
                'year_level' => $studentData['year_level'],
                'block' => $studentData['block'] ?? '',
            ]);

        }

        if ($validated['role'] === AppUser::ROLE_RECIPIENT) {

            Recipient::create([
                'user_id' => $user->id,
                'staff_id' => $recipientData['staff_id'],
                'unit' => $recipientData['unit'],
                'designation' => $recipientData['designation'],
            ]);

        }

        $category = $validated['role'] === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students';

        AuditLog::activity(
            'account_created',
            details: sprintf('Created %s account for %s.', $validated['role'], $user->name)
        );

        return redirect()
            ->route('admin.accounts.index', ['category_filter' => $category]);
    }

    /**
     * Update an account.
     */
    public function update(Request $request, AppUser $user)
    {
        $validated = $request->validate([
            'first_name' => 'required|string|max:255',
            'last_name' => 'required|string|max:255',
            'middle_name' => 'nullable|string|max:255',
            'email' => ['required', 'email', 'regex:/\A[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\z/', 'unique:users,email,' . $user->id],
        ]);

        $fullName = $this->buildFullName($request, $user->name);

        $user->update([
            'name' => $fullName,
            'first_name' => $request->input('first_name'),
            'middle_name' => $request->input('middle_name'),
            'last_name' => $request->input('last_name'),
            'email' => $validated['email'],
        ]);

        if ($user->role === AppUser::ROLE_STUDENT) {
            $studentData = $request->validate([
                'student_id' => ['required', 'regex:/^\d{8}$/'],
                ...$this->collegeAndProgramRules($request),
                'year_level' => 'required|integer|between:1,4',
                'block' => 'nullable|integer|min:1',
            ]);

            $user->update([
                'username' => $studentData['student_id'],
                ...$this->firstTimePassword($user, $studentData['student_id']),
            ]);

            if ($user->student) {
                $user->student->update([
                    'student_id' => $studentData['student_id'],
                    'college' => $studentData['college'],
                    'program' => $studentData['program'],
                    'year_level' => $studentData['year_level'],
                    'block' => $studentData['block'] ?? '',
                ]);
            } else {
                $user->student()->create([
                    'student_id' => $studentData['student_id'],
                    'college' => $studentData['college'],
                    'program' => $studentData['program'],
                    'year_level' => $studentData['year_level'],
                    'block' => $studentData['block'] ?? '',
                ]);
            }
        }

        if ($user->role === AppUser::ROLE_RECIPIENT) {
            $recipientData = $request->validate([
                'staff_id' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9-]+$/'],
                'unit' => ['required', 'string', Rule::exists('units', 'name')],
                'designation' => ['required', 'string', 'max:255'],
            ]);
            $user->update([
                'username' => $recipientData['staff_id'],
                ...$this->firstTimePassword($user, $recipientData['staff_id']),
            ]);

            if ($user->recipient) {
                $user->recipient->update([
                    'staff_id' => $recipientData['staff_id'],
                    'unit' => $recipientData['unit'],
                    'designation' => $recipientData['designation'],
                ]);
            } else {
                $user->recipient()->create([
                    'staff_id' => $recipientData['staff_id'],
                    'unit' => $recipientData['unit'],
                    'designation' => $recipientData['designation'],
                ]);
            }
        }

        $category = $user->role === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students';

        AuditLog::activity(
            'account_updated',
            details: sprintf('Updated %s account for %s.', $user->role, $user->name)
        );

        if ($user->email) {
            $user->notify(new AccountUpdateNotification(
                'Your SORSUPPORT account was updated',
                'An administrator updated your account information.'
            ));
        }

        return redirect()
            ->route('admin.accounts.index', ['category_filter' => $category]);
    }

    /**
     * Deactivate an account.
     */
    public function deactivate(AppUser $user, TicketAssignmentService $assignments)
    {
        if ($user->isRecipient()) {
            $openTickets = $assignments->openTicketsHandledBy($user);

            if ($openTickets->isNotEmpty()) {
                return redirect()
                    ->route('admin.accounts.index', ['category_filter' => 'recipients'])
                    ->withErrors(['account' => 'Reassign these open tickets using the Assign action before deactivating this account.'])
                    ->with('blocked_deactivation_tickets', $openTickets
                        ->map(fn ($ticket) => [
                            'reference' => $ticket->complaint?->reference_number ?? "Ticket #{$ticket->id}",
                            'url' => $ticket->complaint
                                ? route('admin.complaints.show', $ticket->complaint)
                                : route('admin.tickets.review.index'),
                        ])
                        ->all());
            }
        }

        $user->update([
            'is_active' => false,
            'deactivated_at' => now(),
        ]);

        $category = $user->role === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students';

        AuditLog::activity(
            'account_deactivated',
            details: sprintf('Deactivated %s account for %s.', $user->role, $user->name)
        );

        if ($user->email) {
            $user->notify(new AccountUpdateNotification(
                'Your SORSUPPORT account was deactivated',
                'Your account has been deactivated by an administrator. Contact Student Development Services if you need assistance.'
            ));
        }

        return redirect()
            ->route('admin.accounts.index', ['category_filter' => $category]);
    }

    /**
     * Reactivate an account.
     */
    public function reactivate(AppUser $user)
    {
        if (! $user->hasCompleteProfile()) {
            return redirect()
                ->route('admin.accounts.index', ['category_filter' => $user->role === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students'])
                ->withErrors(['account' => 'Complete the account information before activating it.']);
        }

        // Activating an account also verifies it, so the user goes straight to creating a password.
        $user->forceFill([
            'is_active' => true,
            'deactivated_at' => null,
            'email_verified_at' => $user->email_verified_at ?? now(),
        ])->save();

        $category = $user->role === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students';

        AuditLog::activity(
            'account_activated',
            details: sprintf('Activated %s account for %s.', $user->role, $user->name)
        );

        if ($user->email) {
            $user->notify(new AccountUpdateNotification(
                'Your SORSUPPORT account was activated',
                'Your account has been activated and is available for use.'
            ));
        }

        return redirect()
            ->route('admin.accounts.index', ['category_filter' => $category]);
    }

    /**
     * Show upload form.
     */
    public function showUploadForm()
    {
        return view('admin.accounts.upload');
    }

    /**
     * Import student accounts.
     */
    public function upload(Request $request)
    {
        $validated = $request->validate([
            'account_type' => 'nullable|in:student,recipient',
            'file' => 'required|file|mimes:csv,xlsx,xls|max:10240',
        ]);
        $explicitAccountType = $request->filled('account_type');
        $validated['account_type'] ??= AppUser::ROLE_STUDENT;

        $import = new AccountsImport($validated['account_type']);

        try {
            DB::transaction(function () use ($import, $request): void {
                Excel::import($import, $request->file('file'));
                $import->synchronizeStudentEnrollment();
            });
            $summary = $import->summary();
        } catch (\Throwable $exception) {
            return back()->withErrors(['file' => 'The uploaded file could not be read. Use the provided template and try again.']);
        }

        $redirectParameters = $explicitAccountType
            ? ['category_filter' => $validated['account_type'] === AppUser::ROLE_RECIPIENT ? 'recipients' : 'students']
            : [];

        AuditLog::activity(
            'accounts_imported',
            details: sprintf(
                'Imported %d %s account(s); created %d, updated %d, reactivated %d, deactivated %d, rejected %d row(s).',
                $summary['imported'],
                $validated['account_type'],
                $summary['created'],
                $summary['updated'],
                $summary['reactivated'],
                $summary['deactivated'],
                $summary['failed']
            )
        );

        // The summary is flashed for the toast and expires after the redirect.
        // Keep the latest report separately so the subsequent download still works.
        if (! empty($summary['errors'])) {
            $request->session()->put('account_upload_errors', $summary['errors']);
        } else {
            $request->session()->forget('account_upload_errors');
        }

        return redirect()
            ->route('admin.accounts.index', $redirectParameters)
            ->with('success', sprintf(
                'Upload complete: %d created, %d updated, %d reactivated, %d deactivated, %d rejected row(s).%s',
                $summary['created'], $summary['updated'], $summary['reactivated'], $summary['deactivated'], $summary['failed'],
                $validated['account_type'] === AppUser::ROLE_STUDENT && ($summary['failed'] > 0 || $summary['imported'] === 0)
                    ? ' Missing students were not deactivated because the roster was empty or contained errors.'
                    : ''
            ))
            ->with('upload_summary', $summary)
            ->with('upload_account_type', $validated['account_type']);
    }

    public function downloadUploadErrors(Request $request)
    {
        $errors = $request->session()->get('account_upload_errors');
        abort_unless(is_array($errors) && ! empty($errors), 404);

        return response()->streamDownload(function () use ($errors): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['Row', 'Error']);
            foreach ($errors as $error) {
                fputcsv($handle, [$error['row'], implode(' ', $error['messages'])]);
            }
            fclose($handle);
        }, 'bulk-upload-errors.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * An account that has not set its own password yet signs in with its ID, so when the admin
     * corrects the ID the first-time password follows it. A password the user chose is left alone.
     */
    protected function firstTimePassword(AppUser $user, string $id): array
    {
        return $user->must_change_password ? ['password' => Hash::make($id)] : [];
    }
}
