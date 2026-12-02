<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Models\Unit;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->user()?->isSdsAdmin()) {
            return [
                'first_name' => ['required', 'string', 'max:100', 'regex:/^[A-Za-zÑñÁÉÍÓÚáéíóúüÇç\- ]+$/'],
                'middle_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-zÑñÁÉÍÓÚáéíóúüÇç\- ]+$/'],
                'last_name' => ['nullable', 'string', 'max:100', 'regex:/^[A-Za-zÑñÁÉÍÓÚáéíóúüÇç\- ]+$/'],
                'extension' => ['nullable', 'string', 'max:20'],
                'email' => [
                    'required', 'string', 'email', 'regex:/\A[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\z/', 'max:255',
                    Rule::unique(User::class)->ignore($this->user()->id),
                ],
                'username' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9-]+$/', Rule::unique(User::class)->ignore($this->user()->id)],
                'unit' => [
                    'nullable',
                    'string',
                    Rule::exists('units', 'name'),
                ],
                'designation' => [
                    'nullable',
                    'string',
                    Rule::exists('unit_designations', 'name')->where(function ($query) {
                        $unitId = Unit::query()
                            ->where('name', $this->input('unit'))
                            ->value('id');

                        $query->where('unit_id', $unitId);
                    }),
                ],
            ];
        }

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'regex:/\A[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+\z/',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            'username' => ['sometimes', 'required', 'string', 'max:255', Rule::unique(User::class)->ignore($this->user()->id)],
            'staff_id' => ['sometimes', 'required', 'string', 'max:255', 'regex:/^[A-Za-z0-9-]+$/'],
            'unit' => ['sometimes', 'required', 'string', 'max:255'],
            'designation' => ['sometimes', 'required', 'string', 'max:255'],
        ];

        return $rules;
    }

    public function messages(): array
    {
        return [
            'first_name.required' => 'This field is required.',
            'first_name.regex' => 'First name may only contain letters, spaces, and hyphen.',
            'middle_name.regex' => 'Middle name may only contain letters, spaces, and hyphen.',
            'last_name.required' => 'This field is required.',
            'last_name.regex' => 'Last name may only contain letters, spaces, and hyphen.',
            'email.required' => 'This field is required.',
            'username.required' => 'This field is required.',
            'username.regex' => 'Staff ID may only contain letters, numbers, and hyphens.',
            'staff_id.regex' => 'Staff ID may only contain letters, numbers, and hyphens.',
            'unit.required' => 'This field is required.',
            'designation.required' => 'This field is required.',
        ];
    }
}
