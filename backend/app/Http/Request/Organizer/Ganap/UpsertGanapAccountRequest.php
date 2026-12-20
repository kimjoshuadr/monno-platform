<?php

declare(strict_types=1);

namespace HiEvents\Http\Request\Organizer\Ganap;

use HiEvents\Http\Request\BaseRequest;

class UpsertGanapAccountRequest extends BaseRequest
{
    public function rules(): array
    {
        return [
            'checkout_project_uuid' => ['required', 'string', 'max:255'],
            'checkout_secret' => ['nullable', 'string', 'max:1024'],
            'webhook_secret' => ['nullable', 'string', 'max:1024'],
        ];
    }

    public function messages(): array
    {
        return [
            'checkout_project_uuid.required' => __('The checkout project UUID is required.'),
        ];
    }
}
