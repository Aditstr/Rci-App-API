<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\CaseCategory;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConsultationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('category') && is_string($this->input('category'))) {
            $this->merge(['category' => strtolower(trim($this->input('category')))]);
        }
    }

    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'category' => ['required', 'string', Rule::in(CaseCategory::inputs())],
            'consent' => ['required', 'accepted'],
        ];
    }

    public function messages(): array
    {
        return [
            'title.required' => 'Judul konsultasi wajib diisi.',
            'title.max' => 'Judul konsultasi maksimal 255 karakter.',
            'description.required' => 'Deskripsi konsultasi wajib diisi.',
            'description.max' => 'Deskripsi konsultasi maksimal 2000 karakter.',
            'category.required' => 'Kategori konsultasi wajib diisi.',
            'category.in' => 'Kategori konsultasi tidak valid.',
            'consent.required' => 'Persetujuan konsultasi wajib diberikan.',
            'consent.accepted' => 'Persetujuan konsultasi wajib diberikan.',
        ];
    }
}
