<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class PayrollRunItem extends Model
{
    protected $fillable = [
        'payroll_run_id',
        'employee_profile_id',
        'salary_currency',
        'exchange_rate',
        'base_salary',
        'earnings',
        'gross_pay',
        'deductions',
        'total_deductions',
        'employer_contributions',
        'total_employer_contributions',
        'net_pay',
    ];

    protected function casts(): array
    {
        return [
            'exchange_rate' => 'decimal:8',
            'base_salary' => 'decimal:2',
            'earnings' => 'array',
            'gross_pay' => 'decimal:2',
            'deductions' => 'array',
            'total_deductions' => 'decimal:2',
            'employer_contributions' => 'array',
            'total_employer_contributions' => 'decimal:2',
            'net_pay' => 'decimal:2',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(PayrollRun::class, 'payroll_run_id');
    }

    public function employeeProfile(): BelongsTo
    {
        return $this->belongsTo(EmployeeProfile::class);
    }

    public function payout(): HasOne
    {
        return $this->hasOne(PayrollPayout::class);
    }
}
