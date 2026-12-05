<?php

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateBookCopyRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'status'         => ['sometimes', 'in:available,damaged,lost,archived'],
            'condition'      => ['sometimes', 'in:new,good,worn,damaged,lost'],
            'shelf_location' => ['nullable', 'string', 'max:50'],
            // 05/12: use the barcode already stuck on the book (e.g. old system label)
            'barcode'        => ['sometimes', 'string', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\.\/]{2,39}$/',
                Rule::unique('book_copies', 'barcode')->ignore($this->route('copy'))],
            'notes'          => ['nullable', 'string', 'max:2000'],
            'reason'         => ['nullable', 'string', 'max:255'],
        ];
    }
}