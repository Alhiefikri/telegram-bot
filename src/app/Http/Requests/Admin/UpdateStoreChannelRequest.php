<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\RedirectsWithValidationErrors;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\RedirectResponse;

class UpdateStoreChannelRequest extends FormRequest
{
    use RedirectsWithValidationErrors;

    public function authorize(): bool
    {
        $user = $this->attributes->get('adminUser');

        return (bool) $user?->role?->canManagePaymentSettings();
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'channel_username' => ['nullable', 'string', 'max:255'],
            'channel_link' => ['nullable', 'string', 'max:255'],
            'sales_proof_enabled' => ['nullable', 'boolean'],
            'log_group_chat_id' => ['nullable', 'string', 'regex:/^-[1-9][0-9]{0,14}$/D'],
            'log_group_link' => ['nullable', 'string', 'max:255', 'regex:~\Ahttps://t\.me/(?:[A-Za-z][A-Za-z0-9_]{4,31}|(?:\+|joinchat/)[A-Za-z0-9_-]+)\z~'],
            'require_log_group_join' => ['sometimes', 'boolean'],
            'wallet_log_banner' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120', 'dimensions:max_width=6000,max_height=6000', 'prohibits:remove_wallet_log_banner'],
            'remove_wallet_log_banner' => ['nullable', 'boolean'],
        ];
    }

    public function messages(): array
    {
        return [
            'log_group_chat_id.regex' => 'Chat ID grup harus berupa angka negatif.',
            'log_group_link.regex' => 'Masukkan tautan grup Telegram atau tautan undangan dari https://t.me/.',
        ];
    }

    protected function validationErrorRedirect(Validator $validator): RedirectResponse
    {
        return redirect()
            ->route('admin.dashboard', ['tab' => 'telegram-channel'])
            ->withErrors($validator, 'storeChannel')
            ->withInput();
    }
}
