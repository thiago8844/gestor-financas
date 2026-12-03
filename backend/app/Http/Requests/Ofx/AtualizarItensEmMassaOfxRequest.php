<?php

namespace App\Http\Requests\Ofx;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AtualizarItensEmMassaOfxRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer',

            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('user_id', Auth::id())],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', Auth::id())],
            'budget_id' => ['nullable', 'integer', Rule::exists('budgets', 'id')->where('user_id', Auth::id())],
            'selecionada' => 'nullable|boolean',
        ];
    }

    /**
     * Configure the validator instance.
     */
    public function withValidator($validator)
    {
        $validator->after(function ($validator) {
            if (
                !$this->filled('account_id')
                && !$this->filled('category_id')
                && !$this->filled('budget_id')
                && is_null($this->input('selecionada'))
            ) {
                $validator->errors()->add('ids', 'Informe ao menos uma alteração a aplicar (conta, categoria, orçamento ou seleção).');
            }
        });
    }
}
