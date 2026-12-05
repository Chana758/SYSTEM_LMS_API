<?php

namespace App\Http\Requests\Catalog;

use Illuminate\Foundation\Http\FormRequest;

class AddCopiesRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            // Either a number of new copies (barcodes generated, labels to print) …
            'quantity'   => ['required_without:barcodes', 'integer', 'min:1', 'max:50'],
            // … or the barcodes already stuck on the books (old system labels: nothing to print)
            'barcodes'   => ['sometimes', 'array', 'min:1', 'max:50'],
            'barcodes.*' => ['required', 'string', 'distinct', 'regex:/^[A-Za-z0-9][A-Za-z0-9\-\.\/]{2,39}$/', 'unique:book_copies,barcode'],
        ];
    }

    /**
     *  Custom error messages — quantity uses Laravel's built-in
     * :attribute placeholder so no dedicated lang key is needed;
     * only the two edge-case messages are worth customizing.
     */
    public function messages(): array
    {
        return [
            'quantity.required' => __('validation.custom.book.copies.required') ?: 'Please enter the quantity to add.',
            'barcodes.*.unique' => 'Barcode :input is already used by another copy.',
            'barcodes.*.regex'  => 'Barcode :input is not valid (letters, numbers, - . / ; 3–40 characters).',
            'barcodes.*.distinct' => 'Barcode :input was scanned twice.',
            'quantity.max' => __('validation.custom.book.copies.max') ?: 'You can add at most 50 copies at a time.',
        ];
    }
}