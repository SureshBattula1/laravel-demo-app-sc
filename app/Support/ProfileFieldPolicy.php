<?php

namespace App\Support;

use App\Models\User;

class ProfileFieldPolicy
{
    /** @var list<string> */
    public const STUDENT_RESTRICTED_FIELDS = [
        'aadhaar_number',
        'pen_number',
        'birth_certificate_number',
        'passport_number',
        'passport_expiry',
        'student_id_card_number',
        'voter_id',
        'ration_card_number',
        'domicile_certificate_number',
        'income_certificate_number',
        'caste_certificate_number',
        'father_aadhaar',
        'mother_aadhaar',
        'father_annual_income',
        'mother_annual_income',
        'guardian_annual_income',
        'family_annual_income',
        'economic_status',
        'income_certificate_number',
        'remarks',
        'counselor_notes',
        'behavior_records',
        'special_instructions',
    ];

    /** @var list<string> */
    public const TEACHER_FINANCE_FIELDS = [
        'bank_name',
        'bank_account_number',
        'bank_ifsc_code',
        'ifsc_code',
        'account_title',
        'bank_branch_name',
        'basic_salary',
        'ctc',
        'salary_grade',
        'salary_components',
        'deductions',
        'epf_number',
        'pf_number',
        'esi_number',
        'uan_number',
        'gratuity_number',
        'income_tax_pan',
    ];

    /** @var list<string> */
    public const TEACHER_IDENTITY_FIELDS = [
        'pan_number',
        'aadhar_number',
        'aadhaar_number',
        'passport_number',
        'passport_expiry',
        'driving_license_number',
        'driving_license_expiry',
        'voter_id',
        'national_id',
        'documents',
        'resume',
        'id_proof',
        'attachments',
    ];

    /** @var list<string> */
    public const TEACHER_DIRECTORY_FIELDS = [
        'id',
        'user_id',
        'branch_id',
        'department_id',
        'school_id',
        'employee_id',
        'category_type',
        'designation',
        'gender',
        'joining_date',
        'teacher_status',
        'is_active',
        'qualification',
        'experience_years',
        'experience',
        'teaching_experience_years',
        'specialization',
        'subjects',
        'subject_expertise',
        'class_teacher_of_grade',
        'class_teacher_of_section',
        'is_class_teacher',
        'profile_picture',
        'title',
        'educational_qualifications',
        'created_at',
        'updated_at',
        'deleted_at',
        'user',
        'branch',
        'department',
    ];

    /** @var list<string> */
    public const TEACHER_DIRECTORY_USER_FIELDS = [
        'id',
        'first_name',
        'last_name',
        'email',
        'is_active',
        'avatar',
        'profile_picture',
    ];

    /** @var list<string> */
    public const TEACHER_ACCOUNTANT_HIDDEN_FIELDS = [
        'date_of_birth',
        'place_of_birth',
        'blood_group',
        'religion',
        'caste',
        'sub_caste',
        'mother_tongue',
        'nationality',
        'handicap_status',
        'handicap_details',
        'father_name',
        'mother_name',
        'spouse_name',
        'husband_name',
        'spouse_date_of_birth',
        'spouse_occupation',
        'spouse_phone',
        'spouse_email',
        'number_of_children',
        'children_details',
        'current_address',
        'permanent_address',
        'current_city',
        'current_state',
        'current_pincode',
        'permanent_city',
        'permanent_state',
        'permanent_pincode',
        'city',
        'state',
        'pincode',
        'medical_history',
        'allergies',
        'current_medications',
        'family_doctor_name',
        'family_doctor_phone',
        'family_doctor_address',
        'emergency_contact_name',
        'emergency_contact_phone',
        'emergency_contact_number',
        'emergency_contact_relation',
        'emergency_contact_2_name',
        'emergency_contact_2_phone',
        'emergency_contact_2_relation',
        'emergency_contact_2_address',
        'alternate_phone',
        'whatsapp_number',
        'landline_number',
        'notes',
        'remarks',
        'additional_notes',
    ];

    public static function normalizeRole(?string $role): string
    {
        return strtolower(str_replace([' ', '_', '-'], '', (string) $role));
    }

    public static function isAdmin(?User $user): bool
    {
        $role = self::normalizeRole($user?->role);

        return in_array($role, ['superadmin', 'branchadmin', 'admin'], true);
    }

    public static function canSeeStudentRestricted(?User $user, bool $ownRecord = false): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }

        return $ownRecord && self::normalizeRole($user?->role) === 'student';
    }

    public static function canSeeTeacherFinance(?User $user, bool $ownRecord = false): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }

        $role = self::normalizeRole($user?->role);
        if ($role === 'accountant') {
            return true;
        }

        return $ownRecord && $role === 'teacher';
    }

    public static function canSeeTeacherIdentity(?User $user, bool $ownRecord = false): bool
    {
        if (self::isAdmin($user)) {
            return true;
        }

        return $ownRecord && self::normalizeRole($user?->role) === 'teacher';
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function filterStudent(array $data, ?User $user, bool $ownRecord = false): array
    {
        if (self::canSeeStudentRestricted($user, $ownRecord)) {
            if (! self::isAdmin($user)) {
                unset($data['counselor_notes'], $data['behavior_records'], $data['special_instructions'], $data['remarks']);
                unset(
                    $data['father_annual_income'],
                    $data['mother_annual_income'],
                    $data['guardian_annual_income'],
                    $data['family_annual_income'],
                    $data['economic_status']
                );
            }

            return $data;
        }

        foreach (self::STUDENT_RESTRICTED_FIELDS as $field) {
            unset($data[$field]);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function filterTeacher(array $data, ?User $user, bool $ownRecord = false): array
    {
        $role = self::normalizeRole($user?->role);

        if ($role === 'teacher' && ! $ownRecord && ! self::isAdmin($user)) {
            return self::filterTeacherDirectory($data);
        }

        if (! self::canSeeTeacherFinance($user, $ownRecord)) {
            foreach (self::TEACHER_FINANCE_FIELDS as $field) {
                unset($data[$field]);
            }
        }

        if (! self::canSeeTeacherIdentity($user, $ownRecord)) {
            foreach (self::TEACHER_IDENTITY_FIELDS as $field) {
                unset($data[$field]);
            }
        }

        if ($role === 'accountant' && ! self::isAdmin($user)) {
            foreach (self::TEACHER_ACCOUNTANT_HIDDEN_FIELDS as $field) {
                unset($data[$field]);
            }
            if (isset($data['user']) && is_array($data['user'])) {
                foreach (['phone', 'alternate_phone', 'address', 'current_address', 'permanent_address', 'dob', 'date_of_birth', 'emergency_contact'] as $field) {
                    unset($data['user'][$field]);
                }
            }
        }

        if (isset($data['extended_profile']) && is_array($data['extended_profile'])) {
            $data['extended_profile'] = self::filterTeacher($data['extended_profile'], $user, $ownRecord);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function filterTeacherDirectory(array $data): array
    {
        $filtered = [];
        foreach (self::TEACHER_DIRECTORY_FIELDS as $field) {
            if (array_key_exists($field, $data)) {
                $filtered[$field] = $data[$field];
            }
        }

        if (isset($filtered['user']) && is_array($filtered['user'])) {
            $user = [];
            foreach (self::TEACHER_DIRECTORY_USER_FIELDS as $field) {
                if (array_key_exists($field, $filtered['user'])) {
                    $user[$field] = $filtered['user'][$field];
                }
            }
            $filtered['user'] = $user;
        }

        if (isset($data['extended_profile']) && is_array($data['extended_profile'])) {
            $filtered['extended_profile'] = self::filterTeacherDirectory($data['extended_profile']);
        }

        return $filtered;
    }
}
