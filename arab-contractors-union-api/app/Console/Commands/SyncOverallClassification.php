<?php

namespace App\Console\Commands;

use App\Models\Contractor;
use Illuminate\Console\Command;

class SyncOverallClassification extends Command
{
    protected $signature = 'contractor:sync-overall-classification
                            {--fix : كتابة التصنيف المحسوب فعلياً (بدونها العرض تقرير فقط dry-run)}';

    protected $description = 'إعادة حساب التصنيف العام (contractors.classification) من أعلى درجة بين التخصصات للسجلات الموجودة';

    public function handle(): int
    {
        $fix = (bool) $this->option('fix');

        $changes      = [];
        $unresolvable = [];

        Contractor::withTrashed()
            ->chunkById(200, function ($contractors) use (&$changes, &$unresolvable, $fix) {
                foreach ($contractors as $contractor) {
                    $derived = $contractor->deriveOverallClassification();

                    if ($derived === null) {
                        // لا تخصصات أو درجة غير معروفة — يبقى التصنيف اليدوي كما هو
                        if (! empty($contractor->specialties)) {
                            $unresolvable[] = [$contractor->id, $contractor->membership_number, $contractor->classification ?? '—'];
                        }
                        continue;
                    }

                    if ($derived === $contractor->classification) {
                        continue;
                    }

                    $changes[] = [$contractor->id, $contractor->membership_number, $contractor->classification ?? '—', $derived];

                    if ($fix) {
                        $contractor->classification = $derived;
                        $contractor->save();
                    }
                }
            });

        $this->info('عدد المقاولين الذين يتغيّر تصنيفهم العام: ' . count($changes) . ($fix ? '' : ' (dry-run — لم يُكتب شيء بعد)'));

        if ($changes) {
            $this->table(['ID', 'رقم العضوية', 'الحالي', 'المحسوب'], $changes);
        }

        if ($unresolvable) {
            $this->warn('تخصصات بدرجة غير معروفة (تُرك تصنيفها كما هو — شغّل contractor:normalize-specialty-grades): ' . count($unresolvable));
            $this->table(['ID', 'رقم العضوية', 'الحالي'], $unresolvable);
        }

        if (! $fix) {
            $this->line('هذا عرض فقط (dry-run). لكتابة التصنيف المحسوب فعلياً شغّل الأمر مع --fix');
        }

        return self::SUCCESS;
    }
}
