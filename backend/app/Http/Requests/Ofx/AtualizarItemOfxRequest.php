<?php

namespace App\Http\Requests\Ofx;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class AtualizarItemOfxRequest extends FormRequest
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
            'descricao' => 'nullable|string|max:255',
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('user_id', Auth::id())],
            'category_id' => ['nullable', 'integer', Rule::exists('categories', 'id')->where('user_id', Auth::id())],
            'budget_id' => ['nullable', 'integer', Rule::exists('budgets', 'id')->where('user_id', Auth::id())],
            'selecionada' => 'nullable|boolean',
        ];
    }
}
