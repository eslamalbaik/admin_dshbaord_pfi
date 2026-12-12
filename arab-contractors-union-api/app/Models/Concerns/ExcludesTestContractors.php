<?php

namespace App\Models\Concerns;

use App\Models\Contractor;

/**
 * سجلات مالية (دفعات، عضويات، غرامات، ذمم) تابعة لمقاول — بدون سجلات الحسابات التجريبية
 * (contractors.is_test)، للإحصائيات والتقارير والملخصات. القوائم نفسها بتضل تعرضها.
 * السجلات بلا مقاول (contractor_id = NULL) بتضل محسوبة.
 */
trait ExcludesTestContractors
{
    public function scopeExcludingTestContractors($query)
    {
        $column = $this->qualifyColumn('contractor_id');

        return $query->where(fn ($q) => $q->whereNull($column)->orWhereNotIn(
            $column,
            Contractor::withTrashed()->where('is_test', true)->select('id'),
        ));
    }
}
