<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class NaanRequest extends FormRequest
{
    public function rules(): array
    {
        $unique = Rule::unique('naans', 'naan');
        if ($this->routeIs('naans.update')) {
            $unique->ignore($this->route('naan'));
        }

        // Treat the number as text so that leading zeros survive both forms.
        return [
            'naan' => ['required', 'string', 'max:255', $unique],
            'organization_name' => 'required|string|max:255',
            'organization_acronym' => 'nullable|string|max:255',
            'target_url_template' => 'nullable|string|max:255',
            'contact_name' => 'nullable|string|max:255',
            'contact_email' => 'nullable|email|max:255',
            'status' => 'sometimes|required|string|max:255',
            'registered_at' => 'nullable|date',
        ];
    }
}
