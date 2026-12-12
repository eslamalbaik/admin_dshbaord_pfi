<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponseTrait;
use App\Models\Contractor;
use App\Models\ContractorDue;
use App\Models\Payment;
use App\Models\Penalty;
use App\Http\Requests\ContractorDue\PayContractorDueRequest;
use App\Http\Requests\ContractorDue\ImportContractorDuesRequest;
use App\Http\Requests\ContractorDue\StoreContractorDueRequest;
use App\Http\Requests\ContractorDue\UpdateContractorDueRequest;
use App\Http\Requests\ContractorDue\SettleContractorDueRequest;
use App\Http\Requests\ContractorDue\GenerateFeeRequest;
use App\Http\Requests\ContractorDue\GenerateFeeBulkRequest;
use App\Http\Requests\ContractorDue\ApplyDiscountRequest;
use App\Http\Requests\ContractorDue\ApplyDiscountBulkRequest;
use App\Http\Resources\ContractorDueResource;
use App\Services\DuesPaymentService;
use App\Services\DuesDiscountService;
use App\Services\DuesGenerationService;
use App\Services\LegacyDuesImporter;
use App\Services\AuditLogService;
use App\Jobs\GeneratePaymentReceiptJob;
use App\Notifications\PaymentConfirmedNotification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class ContractorDueController extends Controller
{
    use ApiResponseTrait;

    public function __construct(
        private DuesPaymentService $paymentService,
        private DuesDiscountService $discountService,
        private DuesGenerationService $generationService,
        private \App\Services\ContractorFinancialService $financialService
    ) {}

    private function financeLog(string $action, array $context = []): void
    {
        Log::channel('finance')->info($action, array_merge([
            'user_id' => Auth::id(),
        ], $context));
    }

    /** GET /api/v1/dashboard/dues */
    public function index(Request $request)
    {
        $query = ContractorDue::with(['contractor:id,name,membership_number,is_test', 'createdBy:id,name']);

        if ($request->filled('contractor_id')) {
            $query->where('contractor_id', $request->contractor_id);
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('year')) {
            $query->where('year', $request->year);
        }
        if ($request->filled('source')) {
            $query->where('source', $request->source);
        }
        if ($request->filled('search')) {
            $q = $request->search;
            $query->whereHas('contractor', fn ($c) => $c
                ->where('name', 'like', "%{$q}%")
                ->orWhere('membership_number', 'like', "%{$q}%"));
        }

        return $this->paginated(
            $query->latest()
                ->paginate(min($request->integer('per_page', 15), 100))
                ->through(fn ($d) => new ContractorDueResource($d))
        );
    }

    /** GET /api/v1/dashboard/dues/by-contractor */
    public function byContractor(Request $request)
    {
        // الغرامات تُحتسَب ضمن الذمم بنفس قاعدة ContractorFinancialService::totalObligations():
        // المرفوضة مستبعَدة كلياً، والباقي يُحتسَب بمبلغه وما سُدِّد منه.
        $activePenalties = fn ($q) => $q->where('status', '!=', 'rejected');

        $query = Contractor::query()
            ->where(fn ($w) => $w->whereHas('dues')->orWhereHas('penalties', $activePenalties))
            ->withCount('dues')
            ->withCount(['penalties as penalties_count' => $activePenalties])
            ->withSum('dues as dues_total_jod', 'amount_jod')
            ->withSum('dues as dues_paid_jod', 'paid_jod')
            ->withSum(['penalties as penalties_total' => $activePenalties], 'amount')
            ->withSum(['penalties as penalties_paid' => $activePenalties], 'paid_amount');

        if ($request->filled('search')) {
            $q = $request->search;
            $query->where(fn ($qb) => $qb
                ->where('name', 'like', "%{$q}%")
                ->orWhere('membership_number', 'like', "%{$q}%"));
        }

        if ($request->boolean('outstanding_only')) {
            $query->where(fn ($w) => $w
                ->whereHas('dues', fn ($d) => $d->where('status', '!=', 'paid'))
                ->orWhereHas('penalties', fn ($p) => $p->whereIn('status', ['unpaid', 'partially_paid'])));
        }

        // الافتراضي "recent": آخر شركة انضافلها/تعدّلت لها ذمة أو غرامة بتطلع أول؛ "remaining" الأعلى متبقياً أولاً
        if ($request->input('sort') === 'remaining') {
            $query->orderByRaw('(COALESCE(dues_total_jod,0) - COALESCE(dues_paid_jod,0) + COALESCE(penalties_total,0) - COALESCE(penalties_paid,0)) desc');
        }
        else {
            $query->orderByRaw(\App\Support\ContractorBalances::lastActivitySql() . ' desc');
        }

        $paginator = $query->orderBy('contractors.id')
            ->paginate(min($request->integer('per_page', 15), 100))
            ->through(function ($c) {
                $total = (float) $c->dues_total_jod + (float) $c->penalties_total;
                $paid  = (float) $c->dues_paid_jod + (float) $c->penalties_paid;

                return [
                    'contractor_id'          => $c->id,
                    'name'                   => $c->name,
                    'membership_number'      => $c->membership_number,
                    'is_test'                => (bool) $c->is_test,
                    'dues_count'             => $c->dues_count,
                    'penalties_count'        => $c->penalties_count,
                    'penalties_remaining_jod'=> round((float) $c->penalties_total - (float) $c->penalties_paid, 2),
                    'total_jod'              => round($total, 2),
                    'paid_jod'               => round($paid, 2),
                    'remaining_jod'          => round($total - $paid, 2),
                ];
            });

        return $this->paginated($paginator);
    }

    /** POST /api/v1/dashboard/contractors/{contractor}/dues/pay */
    public function payForContractor(PayContractorDueRequest $request, Contractor $contractor)
    {
        $data = $request->validated();

        if ($request->hasFile('receipt_image')) {
            $data['receipt_image'] = $request->file('receipt_image')->store('payment-receipts', 'public');
        }

        try {
            $result = $this->paymentService->processPayment($contractor, $data, Auth::id());
        } catch (\Throwable $e) {
            if (! empty($data['receipt_image'])) {
                Storage::disk('public')->delete($data['receipt_image']);
            }
            throw $e;
        }

        $this->financeLog('due.contractor_payment', [
            'contractor_id' => $contractor->id,
            'payment_id'    => $result['payment_id'],
            'amount'        => $data['amount'],
            'currency'      => $result['currency'],
            'exchange_rate' => $result['exchange_rate'],
            'amount_jod'    => $result['amount_jod'],
            'applied'       => $result['applied'],
        ]);

        AuditLogService::record(Auth::user(), 'due.contractor_payment', $contractor, ['amount' => $data['amount'], 'amount_jod' => $result['amount_jod']]);

        // نفس مسار صفحة المدفوعات (storeManual): فاتورة PDF للدفعة + إشعار المقاول بتأكيدها
        GeneratePaymentReceiptJob::dispatch($result['payment_id']);
        $contractor->notify(new PaymentConfirmedNotification(Payment::findOrFail($result['payment_id'])));

        return $this->success(
            $result + ['remaining_total_jod' => $this->financialService->outstandingDuesTotal($contractor)],
            'تم تسجيل الدفعة وتوزيعها على الذمم بنجاح.',
            201,
        );
    }

    /** POST /api/v1/dashboard/dues/import */
    public function import(ImportContractorDuesRequest $request, LegacyDuesImporter $importer)
    {
        $dryRun        = $request->boolean('dry_run');
        $force         = $request->boolean('force');
        $createMissing = $request->boolean('create_missing', true);

        if ($importer->hasPreviousImport() && ! $force && ! $dryRun) {
            return $this->error(
                'يوجد استيراد سابق — فعّل خيار "استبدال الاستيراد السابق" لإعادة الاستيراد.',
                409,
                null,
                'previous_import_exists',
            );
        }

        @set_time_limit(300);
        $path = $request->file('file')->storeAs(
            'imports',
            'dues-import-' . now()->format('Ymd-His') . '.' . $request->file('file')->getClientOriginalExtension(),
            'local',
        );
        $fullPath = Storage::disk('local')->path($path);

        try {
            $analysis = $importer->analyze($fullPath);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            return $this->error('تعذّرت قراءة الملف: ' . $e->getMessage(), 422);
        }

        $imported = ['dues' => 0, 'contractors_created' => 0];
        if (! $dryRun) {
            $imported = $importer->import($analysis['matched'], $analysis['unmatched'], $force, Auth::id(), $createMissing);
            $this->financeLog('due.excel_imported', [
                'imported'            => $imported['dues'],
                'contractors_created' => $imported['contractors_created'],
                'matched'             => count($analysis['matched']),
                'unmatched'           => count($analysis['unmatched']),
                'force'               => $force,
            ]);
            AuditLogService::record(Auth::user(), 'due.excel_imported', null, ['imported' => $imported['dues'], 'contractors_created' => $imported['contractors_created']]);
        }

        $importer->logReport($analysis, $dryRun, Auth::id());

        return $this->success([
            'dry_run'             => $dryRun,
            'create_missing'      => $createMissing,
            'imported_count'      => $imported['dues'],
            'contractors_created' => $imported['contractors_created'],
            'companies_total'    => count($analysis['companies']),
            'matched_count'      => count($analysis['matched']),
            'unmatched_count'    => count($analysis['unmatched']),
            'total_sheet_jod'    => $analysis['total_sheet_jod'],
            'total_matched_jod'  => $analysis['total_matched_jod'],
            'matched'            => collect($analysis['matched'])->map(fn ($c) => [
                'seq'               => $c['seq'],
                'membership_number' => $c['membership_number'],
                'name'              => $c['name'],
                'dues'              => $c['dues'],
            ])->values(),
            'unmatched'          => collect($analysis['unmatched'])->map(fn ($c) => [
                'seq'               => $c['seq'],
                'membership_number' => $c['membership_number'],
                'name'              => $c['name'],
                'dues'              => $c['dues'],
            ])->values(),
        ], $dryRun
            ? 'معاينة الاستيراد — لم يُكتب أي شيء.'
            : "تم استيراد {$imported['dues']} ذمة" . ($imported['contractors_created'] > 0 ? " وإنشاء {$imported['contractors_created']} شركة جديدة" : '') . ' بنجاح.');
    }

    /** GET /api/v1/dashboard/dues/summary */
    public function summary()
    {
        $base = ContractorDue::query()->ofActiveContractors();

        // ذمم سنة 2024 وما قبل تُجمّع تحت "رسوم متراكمة" بدون تفصيل بالسنة
        $byYear = (clone $base)
            ->selectRaw('year, COALESCE(SUM(amount_jod), 0) as total_jod, COALESCE(SUM(amount_jod - paid_jod), 0) as outstanding_jod')
            ->groupBy('year')
            ->where(function ($q) {
                $q->where('year', '>=', 2025)->orWhereNull('year');
            })
            ->orderBy('year')
            ->get()
            ->toArray();

        // إجمالي ذمم ما قبل 2025
        $preBefore2025 = (clone $base)
            ->where(function ($q) {
                $q->where('year', '<', 2025)->whereNotNull('year');
            })
            ->selectRaw('COALESCE(SUM(amount_jod), 0) as total_jod, COALESCE(SUM(amount_jod - paid_jod), 0) as outstanding_jod')
            ->first();

        if ($preBefore2025 && ($preBefore2025->total_jod > 0 || $preBefore2025->outstanding_jod > 0)) {
            array_unshift($byYear, [
                'year' => null,
                'total_jod' => (float) $preBefore2025->total_jod,
                'outstanding_jod' => (float) $preBefore2025->outstanding_jod,
            ]);
        }

        // الغرامات جزء من ذمم المقاول (نفس قاعدة جدول الذمم والأرصدة): المفتوحة بمتبقيها،
        // والمرفوضة مستبعَدة. بدونها كانت غرامة 100 ما تبيّن بإجمالي الذمم القائمة.
        // الحسابات التجريبية برا الملخص (نفس ofActiveContractors).
        $penalties = Penalty::query()->whereHas('contractor', fn ($q) => $q->where('is_test', false))->where('status', '!=', 'rejected');
        $openPenalties = (clone $penalties)->whereIn('status', ['unpaid', 'partially_paid']);

        $outstandingContractors = (clone $base)->outstanding()->distinct()->pluck('contractor_id')
            ->merge((clone $openPenalties)->distinct()->pluck('contractor_id'))
            ->unique();

        return $this->success([
            'outstanding_total_jod' => round((float) (clone $base)->outstanding()
                ->selectRaw('COALESCE(SUM(amount_jod - paid_jod), 0) as t')->value('t')
                + (float) (clone $openPenalties)
                ->selectRaw('COALESCE(SUM(amount - COALESCE(paid_amount, 0)), 0) as t')->value('t'), 2),
            'collected_total_jod'   => round((float) (clone $base)
                ->selectRaw('COALESCE(SUM(paid_jod), 0) as t')->value('t')
                + (float) (clone $penalties)
                ->selectRaw('COALESCE(SUM(paid_amount), 0) as t')->value('t'), 2),
            'contractors_with_dues' => $outstandingContractors->count(),
            'open_penalties_count'  => (clone $openPenalties)->count(),
            'outstanding_dues_count' => (clone $base)->outstanding()->count(),
            'dues_count'             => (clone $base)->count(),
            'by_year' => $byYear,
            'registration_fees' => ContractorDue::registrationFeesSummary(),
        ]);
    }

    /** POST /api/v1/dashboard/dues */
    public function store(StoreContractorDueRequest $request)
    {
        $data = $request->validated();

        // ليسا عمودين بالجدول — يُستخرجان قبل الإنشاء ويُسجَّلان بسجل المالية وبالملاحظات،
        // حتى يبقى للتاريخ السابق أثر مكتوب يُسأل عنه لاحقاً (TASK-17 #7).
        $allowBackdate  = (bool) ($data['allow_backdate'] ?? false);
        $backdateReason = $data['backdate_reason'] ?? null;
        unset($data['allow_backdate'], $data['backdate_reason'], $data['due_kind']);

        if ($allowBackdate && $backdateReason) {
            $data['notes'] = trim(($data['notes'] ?? '') . "\nذمة متأخّرة سابقة — سبب التاريخ السابق: {$backdateReason}");
        }

        $due = ContractorDue::create($data + [
            'status'     => 'unpaid',
            'source'     => 'manual',
            'created_by' => Auth::id(),
        ]);
        $due->update(['reference_number' => ContractorDue::generateReferenceNumber($due)]);

        $this->financeLog('due.created', [
            'due_id'          => $due->id,
            'contractor_id'   => $due->contractor_id,
            'amount_jod'      => $due->amount_jod,
            'due_date'        => $due->due_date?->toDateString(),
            'backdated'       => $allowBackdate,
            'backdate_reason' => $allowBackdate ? $backdateReason : null,
        ]);

        AuditLogService::record(Auth::user(), 'due.created', $due, ['contractor_id' => $due->contractor_id, 'amount_jod' => $due->amount_jod]);

        // رصيد سابق للمقاول (فائض دفعة/دفعة مقدمة) بينصرف عالذمة الجديدة فوراً
        app(\App\Services\ContractorCreditService::class)->applyAvailableCredit($due->contractor, Auth::user());
        $due->refresh();

        return $this->success(
            new ContractorDueResource($due->load('contractor:id,name,membership_number')),
            'تمت إضافة الذمة المالية بنجاح.',
            201,
        );
    }

    /** PATCH /api/v1/dashboard/dues/{due} */
    public function update(UpdateContractorDueRequest $request, ContractorDue $due)
    {
        $data = $request->validated();

        if ($due->source === 'fee_engine' && array_key_exists('amount_jod', $data)) {
            return $this->error(
                'هذه الذمة صادرة عن محرّك احتساب الرسوم — استخدم مسار إعادة التوليد أو مسار الخصم بدل تعديل المبلغ مباشرة.',
                422,
            );
        }

        $due->update($data);
        $due->applyPayment(0); // إعادة احتساب الحالة إن تغيّر المبلغ

        $this->financeLog('due.updated', ['due_id' => $due->id, 'changes' => $data]);
        AuditLogService::record(Auth::user(), 'due.updated', $due, ['contractor_id' => $due->contractor_id]);

        return $this->success(new ContractorDueResource($due->fresh(['contractor:id,name,membership_number'])), 'تم تحديث الذمة.');
    }

    /** POST /api/v1/dashboard/dues/{due}/settle */
    public function settle(SettleContractorDueRequest $request, ContractorDue $due)
    {
        $data = $request->validated();

        $amount = DB::transaction(function () use ($data, $due) {
            // قفل الذمة لمنع تسويتين متزامنتين لنفس المبلغ المتبقي
            $due = ContractorDue::query()->lockForUpdate()->findOrFail($due->id);

            if ($due->status === 'paid') {
                abort(409, 'هذه الذمة مسدَّدة بالكامل مسبقاً.');
            }

            $payment = null;

            if (! empty($data['payment_id'])) {
                // قفل الدفعة لمنع تسوية ذمتين من نفس الرصيد في نفس اللحظة
                $payment = Payment::query()->lockForUpdate()->find($data['payment_id']);

                if ($payment->contractor_id !== $due->contractor_id) {
                    abort(422, 'معاملة الدفع لا تعود لنفس المقاول.');
                }
                if ($payment->status !== 'paid') {
                    abort(422, 'لا يمكن التسوية بمعاملة دفع غير مؤكّدة.');
                }
            }

            $amount = (float) ($data['amount_jod'] ?? $due->remaining_jod);

            if ($amount > $due->remaining_jod) {
                abort(422, 'المبلغ المراد تسويته يتجاوز المتبقي على هذه الذمة.');
            }

            if ($payment) {
                $available = $payment->amount_jod - $payment->used_amount_jod;
                if ($amount > $available) {
                    abort(422, 'المبلغ المراد تسويته يتجاوز الرصيد المتاح في الدفعة.');
                }
                $payment->increment('used_amount_jod', $amount);
            }

            $due->applyPayment($amount);

            if ($payment) {
                \App\Models\PaymentAllocation::record($payment, $due, $amount);
            }

            app(\App\Services\MembershipRenewalService::class)->activateIfFeeSettled($due, Auth::id());

            if (! empty($data['notes'])) {
                $due->update(['notes' => trim($due->notes . "\n" . $data['notes'])]);
            }

            return $amount;
        });

        $due->refresh();

        $this->financeLog('due.settled', [
            'due_id'     => $due->id,
            'amount_jod' => $amount,
            'payment_id' => $data['payment_id'] ?? null,
            'new_status' => $due->status,
        ]);
        AuditLogService::record(Auth::user(), 'due.settled', $due, ['contractor_id' => $due->contractor_id, 'amount_jod' => $amount]);

        return $this->success(new ContractorDueResource($due->fresh(['contractor:id,name,membership_number'])), 'تمت تسوية الذمة بنجاح.');
    }

    /** DELETE /api/v1/dashboard/dues/{due} */
    public function destroy(ContractorDue $due)
    {
        $contractorId = $due->contractor_id;

        // حذف ذمة عليها سداد يُضيّع المبلغ المسدَّد: الدفعة تبقى "مستخدمة" ولا تعود رصيداً للمقاول
        if ((float) $due->paid_jod > 0) {
            return $this->error('لا يمكن حذف ذمة عليها مبالغ مسدَّدة (' . $due->paid_jod . ' د.أ).', 422);
        }

        $due->delete();

        $this->financeLog('due.deleted', ['due_id' => $due->id, 'contractor_id' => $contractorId]);
        AuditLogService::record(Auth::user(), 'due.deleted', null, ['due_id' => $due->id, 'contractor_id' => $contractorId]);

        return $this->success(message: 'تم حذف الذمة.');
    }

    /**
     * POST /api/v1/dashboard/dues/bulk-delete
     * حذف عدة ذمم دفعة واحدة — يُستخدم لسطر "إجمالي الرسوم المتراكمة" الذي يجمع ذمم 2025 وما قبل.
     * الكل أو لا شيء: إن كانت أي ذمة عليها سداد لا يُحذف شيء.
     */
    public function bulkDestroy(Request $request)
    {
        $data = $request->validate([
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $dues = ContractorDue::whereIn('id', $data['ids'])->get();

        if ($dues->count() !== count($data['ids'])) {
            return $this->error('بعض الذمم المحدَّدة غير موجودة أو محذوفة مسبقاً.', 404);
        }

        $paid = $dues->filter(fn (ContractorDue $d) => (float) $d->paid_jod > 0);
        if ($paid->isNotEmpty()) {
            return $this->error(
                'لا يمكن الحذف: ' . $paid->count() . ' من الذمم المحدَّدة عليها مبالغ مسدَّدة (' . number_format($paid->sum('paid_jod'), 2, '.', '') . ' د.أ).',
                422,
            );
        }

        DB::transaction(fn () => ContractorDue::whereIn('id', $dues->pluck('id'))->delete());

        $context = ['due_ids' => $dues->pluck('id')->all(), 'contractor_ids' => $dues->pluck('contractor_id')->unique()->values()->all()];
        $this->financeLog('due.deleted_bulk', $context);
        AuditLogService::record(Auth::user(), 'due.deleted_bulk', null, $context);

        return $this->success(['deleted_count' => $dues->count()], 'تم حذف ' . $dues->count() . ' ذمة.');
    }

    /** POST /api/v1/dashboard/contractors/{contractor}/dues/calculate-fee */
    public function calculateFee(GenerateFeeRequest $request, Contractor $contractor)
    {
        $data = $request->validated();

        try {
            $result = $this->generationService->calculateFee($contractor, $data['year'], $data['discount_type'] ?? null, $data['discount_value'] ?? null);
            return $this->success($result);
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/v1/dashboard/contractors/{contractor}/dues/generate-fee */
    public function generateFee(GenerateFeeRequest $request, Contractor $contractor)
    {
        $data = $request->validated();
        $force = $request->boolean('force');

        try {
            $result = $this->generationService->generateFee($contractor, $data['year'], $data, $force, Auth::id());
            $this->financeLog('due.fee_generated', ['due_id' => $result['due']->id, 'contractor_id' => $contractor->id, 'year' => $data['year'], 'force' => $force]);
            AuditLogService::record(Auth::user(), 'due.fee_generated', $result['due'], ['contractor_id' => $contractor->id, 'year' => $data['year']]);

            return $this->success([
                'due'     => new ContractorDueResource($result['due']),
                'warning' => $result['warning'],
            ], 'تم توليد ذمة الرسوم بنجاح.');
        } catch (\Exception $e) {
            return $this->error($e->getMessage(), $e->getCode() ?: 422);
        }
    }

    /** POST /api/v1/dashboard/dues/generate-fee/bulk */
    public function generateFeeBulk(GenerateFeeBulkRequest $request)
    {
        $data = $request->validated();
        $dryRun = $request->boolean('dry_run');

        $result = $this->generationService->generateFeeBulk($data['contractor_ids'] ?? [], $data['year'], $dryRun, Auth::id());

        $this->financeLog('due.fee_generated_bulk', ['year' => $data['year'], 'created' => $result['created_count'], 'dry_run' => $dryRun]);
        if (! $dryRun) {
            AuditLogService::record(Auth::user(), 'due.fee_generated_bulk', null, ['year' => $data['year'], 'created' => $result['created_count']]);
        }

        return $this->success($result);
    }

    /** POST /api/v1/dashboard/dues/{due}/discount */
    public function applyDiscount(ApplyDiscountRequest $request, ContractorDue $due)
    {
        $data = $request->validated();

        $discountFields = ['amount_jod', 'original_amount_jod', 'discount_type', 'discount_value', 'discount_amount_jod'];
        $before = $due->only($discountFields);

        try {
            DB::transaction(function () use ($due, $data) {
                $due->applyDiscount($data['discount_type'], $data['discount_value'], $data['discount_reason'] ?? null, Auth::id());
                // لو الخصم رجّع جزء من المسدَّد رصيداً، بينصرف على ذمم المقاول المفتوحة
                app(\App\Services\ContractorCreditService::class)->applyAvailableCredit($due->contractor, Auth::user());
            });
        } catch (\InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }

        $this->financeLog('due.discount_applied', [
            'due_id' => $due->id, 'discount_type' => $data['discount_type'], 'discount_value' => $data['discount_value'],
        ]);
        // سجل المحددات الهامة — تعديل رسوم العضوية (خصم على ذمة مقاول)
        $due->load('contractor:id,name,membership_number');
        AuditLogService::recordCritical(
            Auth::user(),
            'due.discount_applied',
            $due,
            before: $before,
            after: $due->only($discountFields),
            reason: $data['discount_reason'] ?? null,
            context: [
                'contractor_id'     => $due->contractor_id,
                'contractor_name'   => $due->contractor?->name,
                'membership_number' => $due->contractor?->membership_number,
                'year'              => $due->year,
            ],
        );

        return $this->success(new ContractorDueResource($due->fresh(['contractor:id,name,membership_number'])), 'تم تطبيق الخصم بنجاح.');
    }

    /** POST /api/v1/dashboard/dues/discount/bulk */
    public function applyDiscountBulk(ApplyDiscountBulkRequest $request)
    {
        $data = $request->validated();
        $dryRun = $request->boolean('dry_run');

        $result = $this->discountService->applyBulk($data['mode'] === 'ids' ? ['ids' => $data['ids']] : $data['criteria'], $data['mode'], $data, $dryRun, Auth::id());

        if (! $dryRun) {
            $this->financeLog('due.discount_applied_bulk', [
                'mode'        => $data['mode'],
                'criteria'    => $data['mode'] === 'criteria' ? $data['criteria'] : null,
                'matched'     => $result['matched_count'],
                'applicable'  => $result['applicable_count'],
                'contractors' => $result['contractors_count'],
                'applied'     => $result['applied_count'],
                'skipped'     => count($result['skipped']),
            ]);
            // سجل المحددات الهامة — خصم جماعي على رسوم العضوية
            AuditLogService::recordCritical(
                Auth::user(),
                'due.discount_applied_bulk',
                null,
                before: [],
                after: ['discount_type' => $data['discount_type'], 'discount_value' => $data['discount_value']],
                reason: $data['discount_reason'] ?? null,
                context: array_filter([
                    'mode'        => $data['mode'],
                    'ids'         => $data['mode'] === 'ids' ? $data['ids'] : null,
                    'criteria'    => $data['mode'] === 'criteria' ? $data['criteria'] : null,
                    'applied'     => $result['applied_count'],
                    'contractors' => $result['contractors_count'],
                ], fn ($v) => $v !== null),
            );
            return $this->success($result, 'تم تطبيق الخصم الجماعي بنجاح.');
        }

        return $this->success($result);
    }
}
