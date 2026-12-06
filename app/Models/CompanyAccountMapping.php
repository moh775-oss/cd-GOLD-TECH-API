<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CompanyAccountMapping extends Model
{
    protected $table = 'company_account_mappings';
    protected $guarded = [];

    public function company()
    {
        return $this->belongsTo(Company::class, 'company_id');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
