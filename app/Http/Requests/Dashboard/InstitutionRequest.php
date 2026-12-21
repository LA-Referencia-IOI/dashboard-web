<?php

namespace App\Http\Requests\Dashboard;

use Illuminate\Foundation\Http\FormRequest;

class InstitutionRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     *
     * @return bool
     */
    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {

        $rules = [
            'name' => 'required|max:255',
            'phone' => 'nullable|string|max:255',
            'address' => 'nullable|string|max:255',
            'country' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:255',
            'state' => 'nullable|string|max:255',
            'type' => 'required|max:255',
            'latitude' => 'required|max:255',
            'longitude' => 'required|max:255',
            'responsible' => 'required|max:255',
            'email' => 'required|email|max:255',
        ];
        // Select an existing authority at creation. Editing cannot change ownership.
        if ($this->routeIs('institutions.store')) {
            $rules['authority_id'] = 'required|uuid|exists:authorities,id';
        }

        return $rules;
    }

    public function attributes()
    {
        return [
            'name' => 'Name',
            'type' => 'Type',
            'latitude' => 'Latitude',
            'longitude' => 'Longitude',
            'responsible' => 'Responsible',
            'email' => 'Email',
        ];
    }
}
