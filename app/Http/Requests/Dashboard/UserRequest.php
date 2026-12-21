<?php

namespace App\Http\Requests\Dashboard;

use App\Enums\UserType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    public function rules()
    {
        return $this->personalRules() + [
            'profile' => ['required', 'integer', Rule::in(array_keys(UserType::choices()))],
        ];
    }

    protected function personalRules(): array
    {
        $user = $this->route('user');

        return [
            'name' => 'required|string|max:191',
            'email' => ['required', 'email', 'max:255', Rule::unique('users')->ignore($user)],
            'password' => [$user ? 'nullable' : 'required', 'string', 'confirmed', 'min:6'],
        ];
    }

    public function attributesToSave(): array
    {
        $data = $this->validated();
        if (isset($data['password'])) {
            $data['password'] = bcrypt($data['password']);
        } else {
            unset($data['password']);
        }

        return $data;
    }
}
