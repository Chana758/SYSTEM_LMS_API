<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;

class RegisterRequest extends FormRequest
{
    /**
     * Determine whether the user is allowed
     * to make this registration request.
     */
    public function authorize(): bool
    {
        // Allow anyone to register
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    /** Trim and lower-case the e-mail before checking it (Gmail etc. ignore case). */
    protected function prepareForValidation(): void
    {
        if ($this->has('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
        // Same number, one way of writing it (+855 97… = 097…)
        if ($this->has('phone')) {
            $this->merge(['phone' => \App\Support\Phone::normalize($this->input('phone'))]);
        }
    }

    /**
     * K4 (05/12): one person = one account. If the e-mail / phone belongs to a student the school
     * already imported, say "activate your account" instead of a confusing "already taken".
     */
    private function notTaken(string $field): \Closure
    {
        return function (string $attribute, $value, \Closure $fail) use ($field) {
            $user = \App\Models\User::withTrashed()->with('member')
                ->when($field === 'email', fn ($q) => $q->whereRaw('LOWER(email) = ?', [strtolower((string) $value)]))
                ->when($field === 'phone', fn ($q) => $q->where('phone', $value))
                ->first();
            if (! $user) {
                return;
            }
            if (! $user->trashed() && $user->status === 'inactive' && $user->member?->source === 'import') {
                $fail(__('account.ACCOUNT_EXISTS_ACTIVATE'));

                return;
            }
            $fail($field === 'email' ? __('validation.custom.email.unique') : __('account.PHONE_TAKEN'));
        };
    }

    public function rules(): array
    {
        return [
            'name'              => ['required', 'string', 'max:100'],
            // Standard address (RFC, no spaces / odd characters), one account per e-mail
            'email'             => ['required', 'string', 'email:rfc,strict', 'max:255', $this->notTaken('email')],
            'password'          => ['required', 'confirmed', \Illuminate\Validation\Rules\Password::defaults()],
            // One person = one account: the same phone cannot sign up twice
            'phone'             => ['required', 'string', 'min:8', 'max:20', $this->notTaken('phone')],
            // "school" = says they belong to this institution (staff still check),
            // "external" = from outside: deposit is asked for right away.
            'origin'            => ['nullable', 'in:school,external'],
            // Photo of the national ID / student card, only for staff while approving.
            'id_document'       => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,heif', 'max:6144'],
        ];
    }

    /**
     * Custom error messages — same lang-file pattern as LoginRequest.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => __('validation.custom.name.required'),
            'name.max' => __('validation.custom.name.max'),
            'email.required' => __('validation.custom.email.required'),
            'email.email' => __('validation.custom.email.email'),
            'email.unique' => __('validation.custom.email.unique'),
            'password.required' => __('validation.custom.password.required'),
            'password.min' => __('validation.custom.password.min'),
            'password.confirmed' => __('validation.custom.password.confirmed'),
            'phone.required' => __('validation.custom.phone.required'),
            'phone.max' => __('validation.custom.phone.max'),
            'phone.unique' => __('account.PHONE_TAKEN'),
        ];
    }
}