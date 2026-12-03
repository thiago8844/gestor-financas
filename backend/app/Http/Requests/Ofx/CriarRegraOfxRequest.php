<?php

namespace App\Http\Requests\Ofx;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class CriarRegraOfxRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Trata "0" (opção "Sem categoria/orçamento") como vazio.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'category_id' => $this->input('category_id') ?: null,
            'budget_id' => $this->input('budget_id') ?: null,
        ]);
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'name' => 'nullable|string|max:255',
            'descricao_contains' => 'required|string|max:255',
            'tipo' => 'nullable|in:INCOME,EXPENSE',

            'descricao' => 'nullable|string|max:255',
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', Auth::id())],
            'budget_id' => ['nullable', 'integer', Rule::exists('budgets', 'id')->where('user_id', Auth::id())],

            'ofx_import_id' => ['nullable', 'integer', Rule::exists('ofx_imports', 'id')->where('user_id', Auth::id())],
            'aplicar_ao_lote' => 'nullable|boolean',
        ];
    }

    /**
     * Get custom messages for validator errors.
     */
    public function messages(): array
    {
        return [
            'descricao_contains.required' => 'Informe o texto que a descrição do OFX deve conter.',
            'tipo.in' => 'O tipo deve ser INCOME ou EXPENSE.',
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if (!$this->filled('descricao') && !$this->filled('category_id') && !$this->filled('budget_id')) {
                $validator->errors()->add('descricao', 'Defina ao menos uma ação: descrição, categoria ou orçamento.');
            }
        });
    }
}
