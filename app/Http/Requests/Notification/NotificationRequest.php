<?php

namespace App\Http\Requests\Notification;

use Illuminate\Foundation\Http\FormRequest;

class NotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true; // gated by role:admin,librarian middleware in api.php
    }

    public function rules(): array
    {
        return [
            'title'     => ['required', 'string', 'max:150'],
            'message'   => ['required', 'string', 'max:1000'],
            'type'      => ['required', 'string', 'in:overdue,reservation,fine,announcement,system'],
            'link'      => ['nullable', 'string', 'max:255'],
            'broadcast' => ['required', 'boolean'],
            // required only when NOT broadcasting to everyone
            'user_id'   => ['required_if:broadcast,false', 'nullable', 'exists:users,id'],
            // 05/12: where to send — 🔔 in the app and/or 📧 e-mail (at least one)
            'channels'   => ['sometimes', 'array', 'min:1'],
            'channels.*' => ['in:app,email'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required'      => __('validation.custom.notification.title.required'),
            'message.required'    => __('validation.custom.notification.message.required'),
            'user_id.required_if' => __('validation.custom.notification.user_id.required_if'),
            'user_id.exists'      => __('validation.custom.notification.user_id.exists'),
        ];
    }
}