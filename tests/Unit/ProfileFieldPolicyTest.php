<?php

namespace Tests\Unit;

use App\Models\User;
use App\Support\ProfileFieldPolicy;
use PHPUnit\Framework\TestCase;

class ProfileFieldPolicyTest extends TestCase
{
    public function test_staff_cannot_see_student_income_or_ids(): void
    {
        $staff = $this->user('Staff');
        $filtered = ProfileFieldPolicy::filterStudent($this->studentPayload(), $staff);

        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertArrayNotHasKey('father_annual_income', $filtered);
        $this->assertArrayNotHasKey('family_annual_income', $filtered);
        $this->assertSame('Aarav', $filtered['first_name']);
        $this->assertSame('9999999999', $filtered['father_phone']);
    }

    public function test_teacher_cannot_see_student_income_or_ids(): void
    {
        $teacher = $this->user('Teacher');
        $filtered = ProfileFieldPolicy::filterStudent($this->studentPayload(), $teacher);

        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertArrayNotHasKey('father_aadhaar', $filtered);
        $this->assertSame('Grade 2', $filtered['grade_label']);
    }

    public function test_accountant_cannot_see_student_income_or_ids(): void
    {
        $accountant = $this->user('Accountant');
        $filtered = ProfileFieldPolicy::filterStudent($this->studentPayload(), $accountant);

        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertArrayNotHasKey('father_annual_income', $filtered);
        $this->assertSame('9999999999', $filtered['father_phone']);
    }

    public function test_admin_keeps_full_student_record(): void
    {
        $admin = $this->user('BranchAdmin');
        $filtered = ProfileFieldPolicy::filterStudent($this->studentPayload(), $admin);

        $this->assertSame('123412341234', $filtered['aadhaar_number']);
        $this->assertSame('500000', $filtered['father_annual_income']);
        $this->assertSame('Internal note', $filtered['remarks']);
    }

    public function test_student_self_can_see_own_aadhaar_but_not_income(): void
    {
        $student = $this->user('Student');
        $filtered = ProfileFieldPolicy::filterStudent($this->studentPayload(), $student, true);

        $this->assertSame('123412341234', $filtered['aadhaar_number']);
        $this->assertArrayNotHasKey('father_annual_income', $filtered);
        $this->assertArrayNotHasKey('counselor_notes', $filtered);
    }

    public function test_staff_cannot_see_teacher_bank_or_salary(): void
    {
        $staff = $this->user('Staff');
        $filtered = ProfileFieldPolicy::filterTeacher($this->teacherPayload(), $staff);

        $this->assertArrayNotHasKey('bank_account_number', $filtered);
        $this->assertArrayNotHasKey('basic_salary', $filtered);
        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertSame('T-01', $filtered['employee_id']);
    }

    public function test_teacher_self_can_see_own_bank_salary_and_ids(): void
    {
        $teacher = $this->user('Teacher');
        $filtered = ProfileFieldPolicy::filterTeacher($this->teacherPayload(), $teacher, true);

        $this->assertSame('1234567890', $filtered['bank_account_number']);
        $this->assertSame('45000', $filtered['basic_salary']);
        $this->assertSame('ABCDE1234F', $filtered['pan_number']);
    }

    public function test_teacher_sees_other_teacher_directory_only(): void
    {
        $teacher = $this->user('Teacher');
        $filtered = ProfileFieldPolicy::filterTeacher($this->teacherPayload(), $teacher, false);

        $this->assertSame('T-01', $filtered['employee_id']);
        $this->assertSame('teacher@example.com', $filtered['user']['email']);
        $this->assertArrayNotHasKey('date_of_birth', $filtered);
        $this->assertArrayNotHasKey('bank_account_number', $filtered);
        $this->assertArrayNotHasKey('basic_salary', $filtered);
        $this->assertArrayNotHasKey('pan_number', $filtered);
        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertArrayNotHasKey('phone', $filtered['user']);
    }

    public function test_accountant_can_see_teacher_bank_and_salary_but_not_personal(): void
    {
        $accountant = $this->user('Accountant');
        $filtered = ProfileFieldPolicy::filterTeacher($this->teacherPayload(), $accountant);

        $this->assertSame('1234567890', $filtered['bank_account_number']);
        $this->assertSame('45000', $filtered['basic_salary']);
        $this->assertArrayNotHasKey('date_of_birth', $filtered);
        $this->assertArrayNotHasKey('aadhaar_number', $filtered);
        $this->assertArrayHasKey('user', $filtered);
        $this->assertArrayNotHasKey('phone', $filtered['user']);
    }

    public function test_admin_keeps_full_teacher_record(): void
    {
        $admin = $this->user('SuperAdmin');
        $filtered = ProfileFieldPolicy::filterTeacher($this->teacherPayload(), $admin);

        $this->assertSame('1234567890', $filtered['bank_account_number']);
        $this->assertSame('45000', $filtered['basic_salary']);
        $this->assertSame('ABCDE1234F', $filtered['pan_number']);
        $this->assertSame('1990-01-01', $filtered['date_of_birth']);
    }

    private function user(string $role): User
    {
        $user = new User();
        $user->role = $role;

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function studentPayload(): array
    {
        return [
            'first_name' => 'Aarav',
            'grade_label' => 'Grade 2',
            'father_phone' => '9999999999',
            'aadhaar_number' => '123412341234',
            'father_aadhaar' => '999988887777',
            'father_annual_income' => '500000',
            'family_annual_income' => '800000',
            'remarks' => 'Internal note',
            'counselor_notes' => 'Private',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function teacherPayload(): array
    {
        return [
            'employee_id' => 'T-01',
            'designation' => 'Teacher',
            'date_of_birth' => '1990-01-01',
            'bank_account_number' => '1234567890',
            'basic_salary' => '45000',
            'pan_number' => 'ABCDE1234F',
            'aadhaar_number' => '123412341234',
            'user' => [
                'email' => 'teacher@example.com',
                'phone' => '8888888888',
            ],
        ];
    }
}
