<?php

namespace Tests\Feature\Auth;

use App\Models\Complaint;
use App\Models\ComplaintCategory;
use App\Models\Recipient;
use App\Models\Student;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DefaultPasswordTest extends TestCase
{
    use RefreshDatabase;

    /**
     * An account the admin activated manually: verified and active, still on its default password.
     */
    protected function activatedStudent(array $attributes = []): User
    {
        $user = User::factory()->create($attributes + [
            'role' => User::ROLE_STUDENT,
            'name' => 'Maria Santos',
            'first_name' => 'Maria',
            'last_name' => 'Santos',
            'username' => '20240001',
            'password' => Hash::make('20240001'),
            'must_change_password' => true,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);

        Student::create([
            'user_id' => $user->id,
            'student_id' => '20240001',
            'college' => 'CICT',
            'program' => 'BSIT',
            'year_level' => '1',
            'block' => '1',
        ]);

        return $user;
    }

    public function test_logging_in_with_the_id_as_password_leads_to_the_create_password_page(): void
    {
        $this->activatedStudent();

        $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
            ->assertRedirect(route('password.force'));
    }

    public function test_an_account_the_admin_activated_skips_email_verification(): void
    {
        $admin = User::factory()->create([
            'role' => User::ROLE_SDS_ADMIN,
            'is_active' => true,
            'email_verified_at' => now(),
            'must_change_password' => false,
        ]);
        $student = $this->activatedStudent(['is_active' => false, 'email_verified_at' => null]);

        $this->actingAs($admin)->patch(route('admin.accounts.reactivate', $student))->assertSessionHasNoErrors();

        $student->refresh();
        $this->assertTrue((bool) $student->is_active);
        $this->assertNotNull($student->email_verified_at);

        $this->app['auth']->logout();

        $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
            ->assertRedirect(route('password.force'));
    }

    public function test_a_session_started_before_in_person_activation_requires_a_fresh_login(): void
    {
        $student = $this->activatedStudent(['is_active' => false, 'email_verified_at' => null]);
        $credentials = ['username' => $student->username, 'password' => $student->username, 'remember' => true];
        $this->post(route('login'), $credentials)->assertRedirect(route('verification.notice'))
            ->assertCookieMissing(auth()->guard('web')->getRecallerName());

        $student->forceFill(['is_active' => true, 'email_verified_at' => now()])->save();
        $this->get(route('password.force'))->assertRedirect(route('login'));
        $this->assertGuest();
        $this->post(route('login'), $credentials)->assertRedirect(route('password.force'));
    }

    public function test_an_active_account_left_unverified_still_goes_to_create_password(): void
    {
        $student = $this->activatedStudent(['email_verified_at' => null]);

        $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
            ->assertRedirect(route('password.force'));

        $this->assertNotNull($student->fresh()->email_verified_at);
    }

    public function test_an_inactive_account_still_goes_to_email_verification(): void
    {
        $this->activatedStudent(['is_active' => false, 'email_verified_at' => null]);

        $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
            ->assertRedirect(route('verification.notice'));
    }

    public function test_new_inactive_account_cannot_open_ticket_profile_or_password_pages_before_verification(): void
    {
        $student = $this->activatedStudent(['is_active' => false, 'email_verified_at' => null]);
        $category = ComplaintCategory::create(['name' => 'General', 'is_active' => true]);
        $complaint = Complaint::create([
            'reference_number' => Complaint::generateReferenceNumber(),
            'student_id' => $student->student->id,
            'category_id' => $category->id,
            'subject_title' => 'Verification test ticket',
            'description' => 'A ticket for access testing.',
            'is_anonymous' => false,
            'status' => Ticket::STATUS_SUBMITTED,
        ]);
        Ticket::create([
            'complaint_id' => $complaint->id,
            'status' => Ticket::STATUS_SUBMITTED,
        ]);

        $protectedPages = [
            route('student.complaints.show', $complaint),
            route('profile.edit'),
            route('password.force'),
        ];

        foreach ($protectedPages as $page) {
            $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
                ->assertRedirect(route('verification.notice'));
            $this->get($page)->assertRedirect(route('login'));
        }

        $this->assertFalse($student->fresh()->is_active);
        $this->assertFalse($student->fresh()->hasVerifiedEmail());
    }

    public function test_a_student_on_the_default_password_cannot_open_any_page_first(): void
    {
        $student = $this->activatedStudent();

        $this->actingAs($student)->get(route('student.dashboard'))->assertRedirect(route('password.force'));
        $this->actingAs($student)->get(route('student.complaints.create'))->assertRedirect(route('password.force'));
    }

    public function test_a_recipient_on_the_default_password_cannot_open_any_page_first(): void
    {
        $user = User::factory()->create([
            'role' => User::ROLE_RECIPIENT,
            'username' => 'STAFF-01',
            'password' => Hash::make('STAFF-01'),
            'must_change_password' => true,
            'is_active' => true,
            'email_verified_at' => now(),
        ]);
        Recipient::create(['user_id' => $user->id, 'staff_id' => 'STAFF-01', 'unit' => 'Registrar', 'designation' => 'Registrar']);

        $this->actingAs($user)->get(route('recipient.dashboard'))->assertRedirect(route('password.force'));
    }

    public function test_the_id_as_password_is_caught_even_when_the_account_was_not_flagged(): void
    {
        $student = $this->activatedStudent(['must_change_password' => false]);

        $this->post(route('login'), ['username' => '20240001', 'password' => '20240001'])
            ->assertRedirect(route('password.force'));

        $this->assertTrue((bool) $student->fresh()->must_change_password);
    }

    public function test_the_new_password_cannot_be_the_id_and_a_real_one_opens_the_homepage(): void
    {
        $student = $this->activatedStudent();

        $this->actingAs($student)
            ->post(route('password.force.update'), ['password' => '20240001', 'password_confirmation' => '20240001'])
            ->assertSessionHasErrors('password');

        $this->assertTrue((bool) $student->fresh()->must_change_password);

        $this->actingAs($student)
            ->post(route('password.force.update'), ['password' => 'NewPass@2026', 'password_confirmation' => 'NewPass@2026'])
            ->assertRedirect(route('student.dashboard'));

        $this->assertFalse((bool) $student->fresh()->must_change_password);
        $this->actingAs($student->fresh())->get(route('student.dashboard'))->assertOk();
    }

    public function test_the_header_shows_initials_when_there_is_no_photo(): void
    {
        $student = $this->activatedStudent(['must_change_password' => false]);

        $this->actingAs($student)->get(route('student.dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['Account menu', 'MS']);
    }
}
