<?php

namespace App\Http\Requests\Dashboard;

class SettingRequest extends UserRequest
{
    public function authorize()
    {
        return $this->user()->is($this->route('user')) && !$this->has('profile');
    }

    public function rules()
    {
        return $this->personalRules();
    }
}
