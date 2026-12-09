<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class PizzaUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $merges = [];

        if (! $this->has('price') && $this->has('selling_price')) {
            $merges['price'] = $this->input('selling_price');
        }
        if (! $this->has('status') && $this->has('is_active')) {
            $merges['status'] = $this->input('is_active');
        }
        if (is_string($this->input('extras'))) {
            $decoded = json_decode($this->input('extras'), true);
            if (is_array($decoded)) {
                $merges['extras'] = $decoded;
            }
        }

        if (! empty($merges)) {
            $this->merge($merges);
        }
    }

    public function rules(): array
    {
        return [
            'category_id' => ['required', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'price' => ['required', 'numeric', 'min:0'],
            'image' => ['nullable', 'string', 'max:1000'],
            'image_file' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,gif', 'max:5120'],
            'size' => ['nullable', 'string', 'max:255'],
            'extras' => ['nullable', 'array'],
            'extras.*.name' => ['required_with:extras', 'string', 'max:100'],
            'extras.*.price' => ['required_with:extras', 'numeric', 'min:0'],
            'stock' => ['nullable', 'integer', 'min:0'],
            'status' => ['nullable', 'boolean'],
        ];
    }
}
