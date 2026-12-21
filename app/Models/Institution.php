<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Enums\InstitutionType;
use App\Models\Authority;

class Institution extends Model
{
    use HasFactory;

    protected $fillable = [
        'authority_id',
        'type',
        'name',
        'address',
        'phone',
        'email',
        'responsible',
        'latitude',
        'longitude',
        'country',
        'city',
        'state',
        'status',
        'description',
    ];

    public function authority()
    {
        return $this->belongsTo(Authority::class, 'authority_id', 'id');
    }

    public function getTypeAlias()
    {
        return InstitutionType::getDescription($this->type);
    }

    public function getStatus()
    {
        switch ($this->status) {
            case '0':
                return '<span class="badge badge-success">Enabled</span>';
            case '1':
                return '<span class="badge badge-danger">Disabled</span>';
            case '3':
                return '<span class="badge badge-info">Enabled and with account</span>';
            default:
                return '<span class="badge badge-warning">Undefined</span>';
        }
    }
}
