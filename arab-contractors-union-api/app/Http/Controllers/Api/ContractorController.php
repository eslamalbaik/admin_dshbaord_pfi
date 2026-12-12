<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponseTrait;
use App\Models\City;
use App\Models\Contractor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

class ContractorController extends Controller
{
    use ApiResponseTrait;

    // GET /api/contractors
    public function index(Request $request)
    {
        $query = Contractor::query();

        if ($request->filled('search')) {
            $q = trim($request->search);
            $phone = $this->normalizePhoneSearch($q);
            $words = preg_split('/\s+/u', $this->normalizeArabic($q), -1, PREG_SPLIT_NO_EMPTY);
            $query->where(function ($qb) use ($q, $phone, $words) {
                // بحث ذكي بالأسماء (الشركة، الإنجليزي، المفوّض): كل كلمة لازم تطلع بأي اسم منهم،
                // بأي ترتيب، ومن غير ما يفرق أ/إ/آ/ا ولا ة/ه ولا ى/ي — "خالد ظاهر" بيلاقي "خالد فتحي ظاهر"
                $qb->where(function ($all) use ($words) {
                    foreach ($words as $word) {
                        $all->where(function ($any) use ($word) {
                            foreach (['name', 'name_en', 'authorized_person'] as $col) {
                                $any->orWhereRaw($this->normalizedArabicSql($col) . ' LIKE ?', ["%{$word}%"]);
                            }
                        });
                    }
                })
                   ->orWhere('license_number', 'like', "%{$q}%")
                   ->orWhere('email', 'like', "%{$q}%")
                   ->orWhere('membership_number', 'like', "%{$q}%")
                   ->orWhere('commercial_register', 'like', "%{$q}%")
                   ->orWhere('phone', 'like', "%{$q}%")
                   ->orWhere('authorized_person_phone', 'like', "%{$q}%");

                if ($phone !== null) {
                    $qb->orWhere('phone', 'like', "%{$phone}%")
                       ->orWhere('authorized_person_phone', 'like', "%{$phone}%");
                }
            });
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('is_test')) {
            $query->where('is_test', filter_var($request->is_test, FILTER_VALIDATE_BOOLEAN));
        }

        // فلترة "حالة الحساب" (فاتح حساب / لم يفتح بعد) — نفس شرط getHasAppAccountAttribute،
        // لازم يبقيا متطابقين لأن الفلتر لازم يطابق العمود المعروض بالجدول.
        if ($request->filled('has_app_account')) {
            $hasAccount = filter_var($request->has_app_account, FILTER_VALIDATE_BOOLEAN);
            $query->when($hasAccount,
                fn ($qb) => $qb->whereNotNull('password')->whereNotNull('phone_verified_at'),
                fn ($qb) => $qb->where(fn ($w) => $w->whereNull('password')->orWhereNull('phone_verified_at')),
            );
        }

        $perPage = (int) $request->get('per_page', 10);

        // القايمة (وتصدير CSV اللي بيضرب نفس الـ endpoint بـ per_page=10000) بيستخدموا
        // الأعمدة دي بس — تفاصيل المقاول الكاملة (14 حقل ملف + notes + ...) بتتجاب من
        // show() بـ endpoint منفصل، فمفيش داعٍ نحمّلها هنا على كل صف بكل صفحة.
        $query->select([
            'id', 'name', 'email', 'phone', 'membership_number', 'commercial_register',
            'status', 'is_frozen', 'is_test', 'password', 'phone_verified_at', 'created_at',
            'specialties', 'classification', 'authorized_person', 'authorized_person_id_number', 'authorized_person_phone', 'city',
        ]);

        $page = $query->latest()->paginate($perPage);

        // نفس "حالة العضوية" المعروضة بصفحة الأرصدة، حتى ما تطلع الشركة "منتهية" هناك و"فعّالة" هون
        $balances = app(ContractorBalanceController::class);
        $rows = \Illuminate\Support\Facades\DB::query()->fromSub($balances->balancesQuery(), 'b')
            ->whereIn('id', $page->getCollection()->pluck('id'))->get()->keyBy('id');
        $page->getCollection()->each(fn ($c) => $c->setAttribute(
            'membership_status',
            isset($rows[$c->id]) ? $balances->membershipStatus($rows[$c->id]) : $c->status,
        ));

        return $this->paginated($page);
    }

    /**
     * قيد unique على عمود يتجاهل صفوف soft-deleted — بدون whereNull('deleted_at') يمنع
     * قاعدة Laravel الخام إعادة استخدام قيمة (جوال، بريد، رقم عضوية...) لمقاول محذوف سابقاً،
     * لأنها تتحقق من كل الصفوف بالجدول مباشرة بدون المرور بـ global scope الخاص بـ SoftDeletes.
     */
    // الجوال مخزن 9 أرقام بدون صفر ("599123456")، والأدمن بيكتبه "0599 123 456" أو "+970599..."
    // أو بأرقام عربية — نحوّله لنفس الصيغة. أقل من 4 أرقام = مش بحث جوال (يطابق كل شي تقريباً).
    private function normalizePhoneSearch(string $q): ?string
    {
        $d = preg_replace('/\D/', '', strtr($q, [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]));

        if (str_starts_with($d, '00970')) {
            $d = substr($d, 5);
        } elseif (str_starts_with($d, '970') && strlen($d) > 9) {
            $d = substr($d, 3);
        }
        $d = ltrim($d, '0');

        return strlen($d) >= 4 ? $d : null;
    }

    // توحيد الحروف اللي بتنكتب بأكثر من شكل — نفس الاستبدالات بـ normalizedArabicSql() لازم يبقوا متطابقين
    private const ARABIC_VARIANTS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', 'ـ' => ''];

    private function normalizeArabic(string $s): string
    {
        return strtr($s, self::ARABIC_VARIANTS);
    }

    private function normalizedArabicSql(string $col): string
    {
        $sql = $col;
        foreach (self::ARABIC_VARIANTS as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }

    // رقم مكتوب بدون لاحقة ("184") يُكمَل إلى "184_g" قبل التحقق — كل الأرقام بصيغة _g
    private function normalizeMembershipNumber(Request $request): void
    {
        if ($request->filled('membership_number')) {
            $request->merge(['membership_number' => \App\Rules\MembershipNumber::normalize($request->input('membership_number'))]);
        }
    }

    private function uniqueIgnoringSoftDeleted(string $column, $isUpdate, $contractorId): \Illuminate\Validation\Rules\Unique
    {
        $rule = Rule::unique('contractors', $column)->whereNull('deleted_at');

        return $isUpdate ? $rule->ignore($contractorId) : $rule;
    }

    // خانات الأرقام: أرقام فقط (مع + اختيارية في أول رقم الجوال/الفاكس للصيغة الدولية)؛ جوال وواتساب
    // المفوض بيتفحصوا على مقدمات الدول المفعّلة (App\Rules\DialCodePhone)،
    // والأسماء بدون أرقام. نفس الأنماط في الواجهة (utils/contractorValidation.ts).
    private const PHONE_PATTERN     = '/^\+?[0-9]{9,15}$/';
    private const FAX_PATTERN       = '/^\+?[0-9]{6,15}$/';
    private const ID_NUMBER_PATTERN = '/^[0-9]{9}$/';
    private const NO_DIGITS         = '/[0-9\x{0660}-\x{0669}\x{06F0}-\x{06F9}]/u';

    /** خانات تُحوَّل أرقامها العربية (٠١٢) للاتينية وتُزال منها المسافات والشرطات قبل التحقق. */
    private const NUMERIC_INPUTS = [
        'commercial_register', 'license_number', 'phone', 'fax', 'capital',
        'authorized_person_id_number', 'authorized_person_phone', 'authorized_person_whatsapp',
    ];

    private function normalizeNumericInputs(Request $request): void
    {
        $clean = [];
        foreach (self::NUMERIC_INPUTS as $field) {
            $value = $request->input($field);
            if (! is_string($value)) {
                continue;
            }
            $value = strtr($value, [
                '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
                '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
                '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
                '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            ]);
            // رأس المال قد يحمل فاصلة آلاف (10,000)؛ باقي الخانات مسافات/شرطات تنسيق فقط.
            $value = preg_replace($field === 'capital' ? '/[\s,_]+/u' : '/[\s\-()]+/u', '', $value);
            $clean[$field] = $value;
        }
        $request->merge($clean);
    }

    private function getValidationRules($isUpdate = false, $contractorId = null, bool $isTest = false)
    {
        // السقف مشتق من UploadLimits لا رقماً ثابتاً: 10240 السابقة كانت تَعِد بـ10MB
        // بينما upload_max_filesize على الخادم 2M، فكل ملف أكبر كان يُسقَط قبل التحقق
        // دون أي رسالة حجم (TASK-16 #2/#3).
        $fileRule = \App\Support\UploadLimits::documentRule();

        return [
            'name'                          => 'required|string|max:255',
            // اسم الشركة وعنوانها بالإنجليزي — لشهادة العضوية الإنجليزية، الأدمن بس بيعبّيهم
            'name_en'                       => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9 .,&\'()\/\-]+$/'],
            'address_en'                    => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9 .,&\'()\/\-#]+$/'],
            'membership_number'             => [
                'required',
                'string',
                $this->uniqueIgnoringSoftDeleted('membership_number', $isUpdate, $contractorId),
                new \App\Rules\MembershipNumber($isTest),
            ],
            // اختياري عند الإنشاء من لوحة التحكم، ويبقى إلزامياً عند التعديل كما كان
            'commercial_register'           => [
                $isUpdate ? 'required' : 'nullable',
                'digits:9',
                $this->uniqueIgnoringSoftDeleted('commercial_register', $isUpdate, $contractorId),
            ],
            'license_number'                => [
                'nullable',
                'digits:5',
                $this->uniqueIgnoringSoftDeleted('license_number', $isUpdate, $contractorId),
            ],
            // "معلّق" ما بينختار يدوياً: المقاول إما نشط أو منتهي أو موقوف (طلبات العضوية
            // المعلّقة مكانها جدول memberships مش حالة المقاول)
            'status'                        => 'sometimes|in:active,expired,suspended',
            'classification'                => 'nullable|string|max:10',
            'field_lk_type'                 => 'nullable|integer',
            'specialization_lk_type'        => 'nullable|integer',
            'established_date'              => 'nullable|date|before_or_equal:today',
            'specialties'                   => 'nullable|string',
            'owner_name'                    => ['nullable', 'string', 'max:255', 'not_regex:' . self::NO_DIGITS],
            'email'                         => [
                'nullable', 'email',
                $this->uniqueIgnoringSoftDeleted('email', $isUpdate, $contractorId),
            ],
            // جوال الحساب انشال من فورم اللوحة (يكفي جوال المفوض) — بيضل اختياري هون للتوافق،
            // وما بنرسله من الفورم فالقيمة المحفوظة عند المقاولين القدامى ما بتنمسح.
            'phone'                         => [
                'nullable', 'string', 'regex:' . self::PHONE_PATTERN,
                $this->uniqueIgnoringSoftDeleted('phone', $isUpdate, $contractorId),
            ],
            'city'                          => 'nullable|string|max:100',
            // العنوان اختياري من لوحة الاتحاد (طلب المالك 3/11/2026): المقاول هو اللي بيعبّيه
            // من التطبيق، وملفه بيضل ناقص (missing_profile_fields) لحد ما يكمّله.
            'governorate_id'                => 'nullable|integer|exists:governorates,id',
            'city_id'                       => 'nullable|integer|exists:cities,id',
            'district'                      => 'nullable|string|max:100',
            'address'                       => 'nullable|string',
            'notes'                         => 'nullable|string',

            // Text fields
            'partners'                      => ['nullable', 'string', 'not_regex:' . self::NO_DIGITS],
            'fax'                           => ['nullable', 'string', 'regex:' . self::FAX_PATTERN],
            'building'                      => 'nullable|string|max:100',
            'floor'                         => 'nullable|string|max:50',
            'capital'                       => 'nullable|numeric|min:0|max:999999999999',
            // تاريخ التسجيل حتى أمس فقط بتوقيت غزة (التطبيق يعمل بـ UTC فيتأخر "اليوم" حتى 3 ساعات)
            'registration_date'             => 'nullable|date|before:' . now('Asia/Gaza')->toDateString(),
            'legal_form'                    => 'nullable|string|max:100',
            'company_purposes'              => 'nullable|string',
            'authorized_person'             => ['nullable', 'string', 'max:255', 'not_regex:' . self::NO_DIGITS],
            'authorized_person_id_number'   => ['nullable', 'string', 'regex:' . self::ID_NUMBER_PATTERN],
            // جوال المفوض إلزامي عند إنشاء مقاول من اللوحة (طلب المالك 17/11/2026)؛ بالتعديل يبقى اختيارياً لأن بعض السجلات القديمة بدونه
            'authorized_person_phone'       => [$isUpdate ? 'nullable' : 'required', 'string', new \App\Rules\DialCodePhone()],
            'authorized_person_whatsapp'    => ['nullable', 'string', new \App\Rules\DialCodePhone()],

            // Files
            'cr_file'                       => $fileRule,
            'id_file'                       => $fileRule,
            'lease_or_ownership_contract'   => $fileRule,
            'company_approval_letter'       => $fileRule,
            'municipal_license'             => $fileRule,
            'company_register'              => $fileRule,
            'articles_of_association'       => $fileRule,
            'internal_bylaws'               => $fileRule,
            'bank_dealing_letter'           => $fileRule,
            'secretary_contract'            => $fileRule,
            'full_time_engineer_certificate'=> $fileRule,
            'accountant_certificate_or_contract' => $fileRule,
            'partners_ids'                  => $fileRule,
            'authorization_letter'          => $fileRule,
            'authorized_signature'          => $fileRule,

            // حذف مستندات قائمة (TASK-16 #4) — محصور بمفاتيح FILE_FIELDS حتى لا يُمرَّر
            // اسم عمود عشوائي فيُفرَّغ من قاعدة البيانات.
            'remove_documents'              => 'nullable|array',
            'remove_documents.*'            => ['string', Rule::in(array_keys(self::FILE_FIELDS))],
        ];
    }

    /**
     * حقول المستندات ومسار تخزين كلٍّ منها. كانت مصفوفة محلية داخل handleFileUploads()،
     * ورُفعت لثابت ليشتقّ منه قيد remove_documents قائمته البيضاء من نفس المصدر
     * بدل تكرار الأسماء الأربعة عشر مرتين.
     */
    private const FILE_FIELDS = [
        'cr_file'                       => 'contractors/cr',
        'id_file'                       => 'contractors/id',
        'lease_or_ownership_contract'   => 'contractors/leases',
        'company_approval_letter'       => 'contractors/approvals',
        'municipal_license'             => 'contractors/licenses',
        'company_register'              => 'contractors/registers',
        'articles_of_association'       => 'contractors/articles',
        'internal_bylaws'               => 'contractors/bylaws',
        'bank_dealing_letter'           => 'contractors/bank_letters',
        'secretary_contract'            => 'contractors/secretary_contracts',
        'full_time_engineer_certificate'=> 'contractors/engineer_certs',
        'accountant_certificate_or_contract' => 'contractors/accountant_certs',
        'partners_ids'                  => 'contractors/partners_ids',
        'authorization_letter'          => 'contractors/authorization_letters',
        // نفس مسار رفع التطبيق (ContractorFileService) — كان ناقصاً هنا فما في طريقة ترفعه من اللوحة.
        'authorized_signature'          => 'contractors/signatures',
    ];

    private function handleFileUploads(Request $request, &$validated, $contractor = null)
    {
        $uploaded = [];

        foreach (self::FILE_FIELDS as $field => $path) {
            if ($request->hasFile($field)) {
                // الملف القديم ما بينحذف: بيضل مؤرشف ومربوط بسجل التغييرات (contractor_field_history)
                $validated[$field] = \App\Support\UploadLimits::storeDocument($request->file($field), $path);
                $uploaded[] = $field;
            }
        }

        $this->handleDocumentRemovals($request, $validated, $contractor, $uploaded);
    }

    /**
     * حذف مستندات صراحةً عبر remove_documents[] (TASK-16 #4) — سابقاً كان الاستبدال
     * هو السبيل الوحيد لإزالة مستند.
     *
     * قائمة صريحة عمداً لا "القيمة الفارغة تعني الحذف": VFileInput يُرجع [] عند تفريغه،
     * وتفسير الفراغ كحذف يُعيد كسر إصلاح TASK-01 #4 الذي أوقف إرسال تلك المصفوفة أصلاً.
     */
    private function handleDocumentRemovals(Request $request, &$validated, $contractor, array $uploaded): void
    {
        // ليس عموداً في الجدول — يُزال صراحةً بدل الاتّكال على حماية mass-assignment وحدها.
        unset($validated['remove_documents']);

        if (! $contractor) {
            return;
        }

        foreach ((array) $request->input('remove_documents', []) as $field) {
            // رفعُ ملف جديد لنفس الحقل في الطلب ذاته يتقدّم على علامة حذف قديمة —
            // الاستبدال حذف أصلاً للملف السابق أعلاه، وتطبيق الحذف بعده يمسح الجديد.
            if (! isset(self::FILE_FIELDS[$field]) || in_array($field, $uploaded, true)) {
                continue;
            }

            // الإزالة بتفضّي الحقل بس — الملف نفسه بيضل مؤرشف ومربوط بسجل التغييرات
            $validated[$field] = null;
        }
    }

    private function getValidationMessages()
    {
        return [
            'required' => 'حقل :attribute مطلوب.',
            'string'   => 'يجب أن يكون حقل :attribute نصاً.',
            'max'      => [
                'numeric' => 'يجب ألا يكون حقل :attribute أكبر من :max.',
                'file'    => 'يجب ألا يتجاوز حجم ملف :attribute :max كيلوبايت.',
                'string'  => 'يجب ألا يتجاوز حقل :attribute :max حرف.',
                'array'   => 'يجب ألا يحتوي حقل :attribute على أكثر من :max عناصر.',
            ],
            'unique'   => 'قيمة :attribute هذه مستخدمة مسبقاً (مسجلة لدينا).',
            'email'    => 'يجب أن يكون حقل :attribute عنوان بريد إلكتروني صالحاً.',
            'date'     => 'حقل :attribute ليس تاريخاً صحيحاً.',
            'integer'  => 'يجب أن يكون حقل :attribute رقماً صحيحاً.',
            'min'      => [
                'numeric' => 'يجب أن يكون حقل :attribute على الأقل :min.',
            ],
            'file'     => 'يجب أن يكون حقل :attribute ملفاً.',
            'image'    => 'يجب أن يكون حقل :attribute صورة.',
            'numeric'  => 'حقل :attribute يقبل أرقاماً فقط.',
            'digits'   => 'حقل :attribute يجب أن يتكون من :digits أرقام فقط.',
            'not_regex' => 'حقل :attribute لا يقبل أرقاماً.',
            'before_or_equal' => 'حقل :attribute لا يمكن أن يكون تاريخاً في المستقبل.',
            'registration_date.before' => 'تاريخ التسجيل يجب أن يكون قبل تاريخ اليوم (أمس أو أقدم).',
            'name_en.regex'                     => 'اسم الشركة بالإنجليزي يقبل حروفاً إنجليزية وأرقاماً فقط.',
            'address_en.regex'                  => 'العنوان بالإنجليزي يقبل حروفاً إنجليزية وأرقاماً فقط.',
            'phone.regex'                       => 'رقم الجوال يقبل أرقاماً فقط (9 إلى 15 رقماً).',
            'fax.regex'                         => 'الهاتف / الفاكس يقبل أرقاماً فقط (6 إلى 15 رقماً).',
            'authorized_person_phone.required' => 'رقم جوال المفوض مطلوب.',
            'authorized_person_id_number.regex' => 'رقم هوية المفوض يجب أن يتكون من 9 أرقام فقط.',
            'mimes'    => 'يجب أن يكون ملف :attribute من نوع: :values.',
        ] + \App\Support\UploadLimits::documentMessages(Contractor::DOCUMENT_LABELS);
    }

    private function getValidationAttributes()
    {
        // أسماء المستندات من Contractor::DOCUMENT_LABELS حتى تطابق رسالة الخطأ عنوان الحقل نفسه
        return Contractor::DOCUMENT_LABELS + [
            'name'                          => 'الاسم',
            'membership_number'             => 'رقم العضوية',
            'commercial_register'           => 'رقم السجل التجاري',
            'license_number'                => 'رقم الترخيص',
            'status'                        => 'الحالة',
            'classification'                => 'التصنيف',
            'established_date'              => 'تاريخ التأسيس',
            'owner_name'                    => 'اسم المالك',
            'email'                         => 'البريد الإلكتروني',
            'phone'                         => 'الجوال',
            'city'                          => 'المدينة',
            'governorate_id'                => 'المحافظة',
            'city_id'                       => 'المدينة',
            'district'                      => 'الحي',
            'address'                       => 'العنوان',
            'name_en'                       => 'اسم الشركة بالإنجليزي',
            'address_en'                    => 'العنوان بالإنجليزي',
            'partners'                      => 'الشركاء',
            'fax'                           => 'الفاكس',
            'building'                      => 'العمارة',
            'floor'                         => 'الطابق',
            'capital'                       => 'رأس المال',
            'registration_date'             => 'تاريخ التسجيل',
            'legal_form'                    => 'الشكل القانوني',
            'company_purposes'              => 'غايات الشركة',
            'authorized_person'             => 'المفوض بالتوقيع',
            'authorized_person_id_number'   => 'رقم هوية المفوض',
            'authorized_person_phone'       => 'رقم جوال المفوض',
            'authorized_person_whatsapp'    => 'رقم واتساب المفوض',
        ];
    }

    /** مزامنة المحافظة والعمود النصي القديم `city` عند الإرسال بالـ ID */
    private function syncLocation(array &$validated): void
    {
        if (! empty($validated['city_id'])) {
            $city = City::find($validated['city_id']);
            if ($city) {
                $validated['governorate_id'] = $city->governorate_id;
                $validated['city']           = $city->name;
            }
        }
    }

    // POST /api/contractors
    public function store(Request $request)
    {
        $this->normalizeMembershipNumber($request);
        $this->normalizeNumericInputs($request);
        $validated = $request->validate($this->getValidationRules(),$this->getValidationMessages(), $this->getValidationAttributes());
        // مقاول قديم بننقله للنظام: آخر سنة عضوية مدفوعة إله بتحدد حالته من أول يوم
        // (2025 والحالية 2026 ← منتهية). عضو جديد جداً (بدون التأشير) بيضل "قيد المراجعة" متل قبل.
        $membershipHistory = $request->validate([
            'is_existing_member'   => 'nullable|boolean',
            'last_membership_year' => 'required_if_accepted:is_existing_member|nullable|integer|min:1990|max:' . now()->year,
        ], [
            'last_membership_year.required_if_accepted' => 'حدد آخر سنة عضوية للعضو القديم.',
        ], ['last_membership_year' => 'آخر سنة عضوية']);
        $lastYear = $request->boolean('is_existing_member') ? ($membershipHistory['last_membership_year'] ?? null) : null;
        $this->handleFileUploads($request, $validated);
        $this->syncLocation($validated);

        if (isset($validated['specialties'])) {
            $validated['specialties'] = json_decode($validated['specialties'], true);
        }

        // المقاول اللي بتضيفه الإدارة بيبدأ "نشط" (عمود الـDB افتراضه pending، وكان يخلّيه
        // يطلع "معلّق" لحد ما يفتح حساب بالتطبيق)
        $validated['status'] ??= 'active';

        $contractor = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $lastYear) {
            $contractor = Contractor::create($validated);

            if ($lastYear) {
                $this->applyLastMembershipYear($contractor, (int) $lastYear);
            }

            return $contractor;
        });

        \App\Services\AuditLogService::record($request->user(), 'contractor.created', $contractor, ['name' => $contractor->name, 'membership_number' => $contractor->membership_number]);

        return $this->success($contractor->toArray(), 'تم إضافة المقاول بنجاح.', 201);
    }

    /**
     * عضوية تاريخية لمقاول منقول: بتغطي 1/1–31/12 من آخر سنة دفعها. لو السنة الحالية
     * عضويته فعّالة، ولو أقدم بتنحفظ منتهية وحالته "منتهية" لحد ما يدفع رسوم سنة جديدة.
     */
    private function applyLastMembershipYear(Contractor $contractor, int $year): void
    {
        $isCurrent = $year >= now()->year;

        $contractor->memberships()->create([
            'type'        => 'new',
            'status'      => $isCurrent ? 'active' : 'expired',
            'starts_at'   => \Carbon\Carbon::create($year, 1, 1)->startOfDay(),
            'expires_at'  => \Carbon\Carbon::create($year, 12, 31)->startOfDay(),
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
            'notes'       => "آخر عضوية قبل النقل للنظام ({$year})",
        ]);

        // الحالة بتنقرر هون بغض النظر عن قيمة status بالفورم
        $contractor->update(['status' => $isCurrent ? 'active' : 'expired']);
    }

    // GET /api/contractors/{id}
    public function show(Contractor $contractor)
    {
        $contractor->withFileUrls = true;

        return $this->success($contractor->load(['activeMembership', 'latestMembership', 'governorate:id,name'])->toArray());
    }

    // PUT/PATCH /api/contractors/{id}
    public function update(Request $request, Contractor $contractor)
    {
        $this->normalizeMembershipNumber($request);
        $this->normalizeNumericInputs($request);
        $validated = $request->validate($this->getValidationRules(true, $contractor->id, (bool) $contractor->is_test), $this->getValidationMessages(), $this->getValidationAttributes());
        $this->handleFileUploads($request, $validated, $contractor);
        $this->syncLocation($validated);

        if (isset($validated['specialties'])) {
            $validated['specialties'] = json_decode($validated['specialties'], true);
        }
        
        $contractor->update($validated);
        $contractor->withFileUrls = true;

        \App\Services\AuditLogService::record($request->user(), 'contractor.updated', $contractor, ['name' => $contractor->name]);

        return $this->success($contractor->toArray(), 'تم تحديث بيانات المقاول بنجاح.');
    }

    // DELETE /api/contractors/{id}
    public function destroy(Request $request, Contractor $contractor)
    {
        // الأعمدة الفريدة (phone, email, license_number, commercial_register, membership_number)
        // تبقى بجدول contractors بعد الحذف الناعم وتصطدم بقيد unique عند إعادة تسجيل نفس البيانات —
        // نلحق بها لاحقة بمعرّف السجل حتى تتحرر القيمة الأصلية لإعادة الاستخدام مع بقاء أثرها بالسجل المؤرشف.
        $suffix = '_deleted_' . $contractor->id;
        $mangled = collect(['phone', 'email', 'license_number', 'commercial_register', 'membership_number'])
            ->mapWithKeys(fn ($field) => [$field => $contractor->{$field} ? $contractor->{$field} . $suffix : null])
            ->all();

        $name = $contractor->name;

        $contractor->update($mangled);
        $contractor->delete();

        \App\Services\AuditLogService::record($request->user(), 'contractor.deleted', $contractor, ['name' => $name]);

        return $this->success(message: 'تم حذف المقاول بنجاح.');
    }

    // PATCH /api/contractors/{id}/status — تغيير سريع للحالة (نشط/معلّق/موقوف/منتهي) بدون المرور بفورم الملف الكامل
    public function changeStatus(Request $request, Contractor $contractor)
    {
        $validated = $request->validate([
            'status' => 'required|in:active,expired,suspended',
        ]);

        $oldStatus = $contractor->status;

        // فعّالة/منتهية من هون اختيار يدوي بيغلب الحالة المحسوبة من الرصيد لهالسنة (membershipStatus)؛
        // "موقوف" بيلغي الاختيار لأنه بينعرض كما هو أصلاً
        $manual = in_array($validated['status'], ['active', 'expired'], true);
        $contractor->update($validated + [
            'status_override'      => $manual ? $validated['status'] : null,
            'status_override_year' => $manual ? now()->year : null,
        ]);

        \App\Services\AuditLogService::record($request->user(), 'contractor.status_changed', $contractor, ['old_status' => $oldStatus, 'new_status' => $contractor->status]);

        return $this->success($contractor->fresh()->toArray(), 'تم تحديث حالة المقاول بنجاح.');
    }

    /**
     * PATCH /api/contractors/{id}/freeze — تجميد/رفع تجميد الحساب.
     * منفصل عن status (نشط/معلّق/موقوف/منتهي): التجميد يقفل الدخول للتطبيق
     * بالكامل، بينما status=suspended يمنع تجديد العضوية فقط ولا يقفل الدخول
     * (راجع Contractor::loginEligibility و ContractorRequirements::renewalBlockers).
     */
    public function freeze(Request $request, Contractor $contractor)
    {
        $data = $request->validate(['frozen' => 'required|boolean']);

        $contractor->update(['is_frozen' => $data['frozen']]);

        // تجميد فوري: نُبطل كل التوكنات الآن بدل الانتظار لأول طلب تالٍ يمر
        // عبر EnsureContractorIsActive — بدون هذا يقدر يستمر يستخدم التطبيق
        // بالتوكن الحالي لحد ما يعمل طلب جديد.
        if ($data['frozen']) {
            $contractor->tokens()->delete();
        }

        \App\Services\AuditLogService::record(
            $request->user(),
            $data['frozen'] ? 'contractor.frozen' : 'contractor.unfrozen',
            $contractor,
        );

        return $this->success(
            ['is_frozen' => $contractor->is_frozen],
            $data['frozen'] ? 'تم تجميد حساب المقاول.' : 'تم رفع التجميد عن حساب المقاول.',
        );
    }

    /**
     * PATCH /api/contractors/{id}/test-account — تعليم/إلغاء تعليم الحساب كتجريبي.
     * الحساب التجريبي بيضل شغال عادي بالتطبيق، بس ما بيظهر بدليل "أعضاء الاتحاد" العام ولا ببحثه
     * ولا بعدّاد الأعضاء بالصفحة الرئيسية (LandingController)، وبياخد رقم عضوية برا تسلسل المقاولين
     * (T1، T2...). إلغاء التعليم بيعطيه رقم المقاول التالي. الرقم الجديد هو اللي بيدخل فيه للتطبيق.
     */
    public function setTestAccount(Request $request, Contractor $contractor)
    {
        $data = $request->validate(['is_test' => 'required|boolean']);
        $oldNumber = $contractor->membership_number;

        if ((bool) $contractor->is_test !== $data['is_test']) {
            $contractor->update([
                'is_test'           => $data['is_test'],
                'membership_number' => $data['is_test'] ? Contractor::nextTestMembershipNumber() : Contractor::nextMembershipNumber(),
            ]);

            \App\Services\AuditLogService::record(
                $request->user(),
                $data['is_test'] ? 'contractor.marked_test' : 'contractor.unmarked_test',
                $contractor,
                ['old_membership_number' => $oldNumber, 'new_membership_number' => $contractor->membership_number],
            );
        }

        return $this->success(
            ['is_test' => $contractor->is_test, 'membership_number' => $contractor->membership_number],
            $data['is_test']
                ? "تم تعليم الحساب كتجريبي برقم عضوية {$contractor->membership_number} — لن يظهر في دليل أعضاء الاتحاد."
                : "تم إلغاء تعليم الحساب كتجريبي — رقم عضويته الآن {$contractor->membership_number}.",
        );
    }

    // PATCH /api/contractors/{id}/contact — تعديل سريع لاسم المفوض ورقم التواصل من شاشة
    // "عرض" (أيقونة العين) بدون المرور بفورم الملف الكامل (يتطلب حقولاً إلزامية أخرى)
    public function updateContact(Request $request, Contractor $contractor)
    {
        $this->normalizeNumericInputs($request);
        $validated = $request->validate([
            'authorized_person' => ['nullable', 'string', 'max:255', 'not_regex:' . self::NO_DIGITS],
            'authorized_person_id_number' => ['nullable', 'string', 'regex:' . self::ID_NUMBER_PATTERN],
            'authorized_person_phone'     => ['nullable', 'string', new \App\Rules\DialCodePhone()],
            'authorized_person_whatsapp'  => ['nullable', 'string', new \App\Rules\DialCodePhone()],
            'phone'              => [
                'nullable', 'string', 'regex:' . self::PHONE_PATTERN,
                $this->uniqueIgnoringSoftDeleted('phone', true, $contractor->id),
            ],
        ], $this->getValidationMessages(), $this->getValidationAttributes());

        $contractor->update($validated);

        \App\Services\AuditLogService::record($request->user(), 'contractor.contact_updated', $contractor);

        return $this->success($contractor->fresh()->toArray(), 'تم تحديث بيانات التواصل بنجاح.');
    }

    public function nextMembershipNumber()
    {
        return $this->success(
            ['next_membership_number' => Contractor::nextMembershipNumber()],
            'تم توليد رقم العضوية التالي بنجاح',
        );
    }

    // POST /api/contractors/{id}/qr
    public function generateQR(Contractor $contractor)
    {
        $expiresAt = now()->addHours(24);

        $payload = Crypt::encryptString(json_encode([
            'contractor_id' => $contractor->id,
            'name'          => $contractor->name,
            'license'       => $contractor->license_number,
            'expires_at'    => $expiresAt->toISOString(),
        ]));

        $qrSvg = base64_encode(QrCode::format('svg')->size(300)->generate($payload));
        $qrUrl = 'data:image/svg+xml;base64,' . $qrSvg;

        return $this->success([
            'contractor_id' => $contractor->id,
            'token'         => $payload,
            'qr_url'        => $qrUrl,
            'expires_at'    => $expiresAt->toISOString(),
        ]);
    }

    /**
     * PATCH /api/v1/dashboard/contractors/{contractor}/equipment-ban
     * حظر/رفع حظر مقاول من النشر بسوق الآليات فقط — منفصل عن status/is_frozen العامين (REQ-08).
     */
    public function equipmentBan(Request $request, Contractor $contractor)
    {
        $data = $request->validate(['banned' => 'required|boolean']);

        $contractor->update(['equipment_banned_at' => $data['banned'] ? now() : null]);

        \App\Services\AuditLogService::record(
            $request->user(),
            $data['banned'] ? 'contractor.equipment_banned' : 'contractor.equipment_unbanned',
            $contractor,
        );

        return $this->success(
            ['equipment_banned_at' => $contractor->equipment_banned_at],
            $data['banned'] ? 'تم حظر المقاول من سوق الآليات.' : 'تم رفع الحظر عن المقاول.',
        );
    }
}
