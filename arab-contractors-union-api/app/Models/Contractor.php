<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class Contractor extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    /**
     * مسميات التصنيف بالأحرف القديمة (REQ-07). التصنيف العام صار يُخزَّن برمز الدرجة نفسه
     * (contractor_grades.code، مثل "ثانية" — deriveOverallClassification)، وهذه تبقى لسجلات
     * قديمة لم تُحدَّث بعد ولخيارات overall_grades.
     */
    public const CLASSIFICATION_LABELS = [
        'أ'  => 'درجة أولى',
        'ب'  => 'درجة ثانية',
        'ج'  => 'درجة ثالثة',
        'د'  => 'درجة رابعة',
        'هـ' => 'درجة خامسة',
    ];

    protected $fillable = [
        'membership_number', 'name', 'name_en', 'address_en', 'authorized_person', 'authorized_person_title',
        'authorized_person_id_number', 'authorized_person_phone', 'authorized_person_whatsapp',
        'commercial_register',
        'license_number', 'classification', 'owner_name',
        'email', 'phone', 'phone_verified_at', 'city', 'governorate_id', 'city_id', 'district', 'address',
        'classification_decision_number', 'classification_decision_date',
        'status', 'status_override', 'status_override_year', 'is_frozen', 'is_test', 'profile_completed', 'profile_approved_by',
        'cr_file', 'id_file', 'notes',
        'password', 'remember_token', 'last_login_at', 'fcm_token',
        // New Extended Fields
        'partners', 'fax', 'building', 'floor', 'capital', 'registration_date',
        'legal_form', 'company_purposes',
        // New Files
        'authorized_signature', 'logo', 'lease_or_ownership_contract', 'company_approval_letter',
        'municipal_license', 'company_register', 'articles_of_association',
        'internal_bylaws', 'bank_dealing_letter', 'secretary_contract',
        'full_time_engineer_certificate', 'accountant_certificate_or_contract', 'partners_ids', 'authorization_letter',
        // Auto-fields and specialized types
        'field_lk_type', 'specialization_lk_type', 'established_date', 'specialties', 'terms_accepted_at',
        'equipment_disclaimer_accepted_at', 'equipment_banned_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected static function booted(): void
    {
        // التصنيف العام يُشتق من التخصصات — أي قيمة مُرسَلة تُستبدَل بالمشتقّة متى أمكن اشتقاقها.
        // لا يُحسب إلا عند الإنشاء أو تغيّر التخصصات/التصنيف، حتى لا يتبدّل تصنيف سجل قديم
        // بحفظ لا علاقة له به (لتلك السجلات: contractor:sync-overall-classification).
        static::saving(function (self $contractor) {
            if ($contractor->exists && ! $contractor->isDirty(['specialties', 'classification'])) {
                return;
            }
            // null (لا تخصصات، أو درجة غير معروفة): تبقى القيمة اليدوية كما هي
            $derived = $contractor->deriveOverallClassification();
            if ($derived !== null) {
                $contractor->classification = $derived;
            }
        });

        // تغيّر الاسم/العنوان الإنجليزي: النسخ الإنجليزية من شهاداته صارت قديمة — بنمسحها
        // وبتتولّد من جديد عند أول فتح (CertificateRequestController::englishFilePath).
        static::updated(function (self $contractor) {
            if (! $contractor->wasChanged(['name_en', 'address_en'])) {
                return;
            }
            $contractor->certificateRequests()->whereNotNull('certificate_path_en')->get()
                ->each(function ($cert) {
                    \Illuminate\Support\Facades\Storage::disk('public')->delete($cert->certificate_path_en);
                    $cert->forceFill(['certificate_path_en' => null])->saveQuietly();
                });
        });
    }

    /** أسماء أعمدة الملفات المخزّنة على القرص — تُستخدم لبناء رابط `<field>_url` كامل تلقائيًا. */
    public const FILE_FIELDS = [
        'cr_file', 'id_file', 'authorized_signature', 'logo',
        'lease_or_ownership_contract', 'company_approval_letter', 'municipal_license',
        'company_register', 'articles_of_association', 'internal_bylaws',
        'bank_dealing_letter', 'secretary_contract', 'full_time_engineer_certificate',
        'accountant_certificate_or_contract', 'partners_ids', 'authorization_letter',
    ];

    protected $appends = ['has_app_account'];

    /** يبني تلقائيًا `<field>_url` (رابط كامل عبر Storage::url) لأي حقل ملف عند الوصول له كمفتاح ديناميكي. */
    public function getAttribute($key)
    {
        if (str_ends_with($key, '_url')) {
            $field = substr($key, 0, -4);
            if (in_array($field, self::FILE_FIELDS, true)) {
                $path = $this->getAttributeFromArray($field);

                return $path ? url(\Illuminate\Support\Facades\Storage::url($path)) : null;
            }
        }

        return parent::getAttribute($key);
    }

    /** يُفعَّل بصفحة show/update فقط — تفاديًا لحساب 15 رابط لكل صف بقوائم/pagination. */
    public bool $withFileUrls = false;

    /** append() لا يصلح مع getAttribute() الديناميكي لأن Eloquent يطلب method get{Field}Attribute() فعلي — فبنحقن الروابط يدويًا بعد toArray(). */
    public function toArray()
    {
        $array = parent::toArray();

        if ($this->withFileUrls) {
            foreach (self::FILE_FIELDS as $field) {
                $array["{$field}_url"] = $this->getAttribute("{$field}_url");
            }
        }

        return $array;
    }

    protected $casts = [
        'field_lk_type'          => 'integer',
        'specialization_lk_type' => 'integer',
        'established_date'       => 'date',
        'classification_decision_date' => 'date',
        'specialties'            => 'array',
        'last_login_at'          => 'datetime',
        'phone_verified_at'      => 'datetime',
        'terms_accepted_at'      => 'datetime',
        'is_frozen'              => 'boolean',
        'is_test'                => 'boolean',
        'profile_completed'      => 'boolean',
        'equipment_disclaimer_accepted_at' => 'datetime',
        'equipment_banned_at'    => 'datetime',
    ];

    // ─── Relations ───────────────────────────────────────────────────────────

    public function governorate()
    {
        return $this->belongsTo(Governorate::class);
    }

    /**
     * علاقة المدينة — الاسم cityModel لأن العمود النصي القديم `city` ما زال موجوداً
     * (يُحدَّث تلقائياً باسم المدينة للتوافق مع الداشبورد وتصدير الـ PDF).
     */
    public function cityModel()
    {
        return $this->belongsTo(City::class, 'city_id');
    }

    public function memberships()
    {
        return $this->hasMany(Membership::class);
    }

    public function activeMembership()
    {
        return $this->hasOne(Membership::class)
            ->where('status', 'active')
            ->latestOfMany();
    }

    /**
     * آخر عضوية فعلية (نشطة أو منتهية) بحسب تاريخ الانتهاء — لعرض تاريخ الانتهاء
     * حتى لما تكون العضوية منتهية (مثلاً 31/12/2025) بدل null.
     */
    public function latestMembership()
    {
        return $this->hasOne(Membership::class)
            ->ofMany(['expires_at' => 'max', 'id' => 'max'], function ($q) {
                $q->whereIn('status', ['active', 'expired'])->whereNotNull('expires_at');
            });
    }

    /** العضوية النشطة إن وُجدت، وإلا آخر عضوية منتهية. */
    public function getDisplayMembershipAttribute(): ?Membership
    {
        return $this->activeMembership ?? $this->latestMembership;
    }

    public function payments()
    {
        return $this->hasMany(Payment::class);
    }

    public function penalties()
    {
        return $this->hasMany(Penalty::class);
    }

    public function certificateRequests()
    {
        return $this->hasMany(CertificateRequest::class);
    }

    public function dues()
    {
        return $this->hasMany(ContractorDue::class);
    }

    public function documents()
    {
        return $this->hasMany(Document::class);
    }

    public function equipment()
    {
        return $this->hasMany(Equipment::class);
    }

    public function equipmentSubscriptions()
    {
        return $this->hasMany(ContractorEquipmentSubscription::class);
    }

    /** حجوزات الآليات التي طلبها هذا المقاول كمستأجر (لا آلياته الخاصة كمالك) */
    public function equipmentReservations()
    {
        return $this->hasMany(EquipmentReservation::class);
    }

    public function activeEquipmentSubscription()
    {
        return $this->hasOne(ContractorEquipmentSubscription::class)
            ->where('expires_at', '>=', now())
            ->latestOfMany('expires_at');
    }

    /** وصول مجاني مؤقت لسوق الآليات (لم تنتهِ equipment_marketplace_free_until) أو اشتراك مدفوع ساري */
    public function hasActiveEquipmentMarketplaceAccess(): bool
    {
        $freeUntil = Setting::get('equipment_marketplace_free_until');
        $hasFreeTrialAccess = ! $freeUntil || now()->lte(\Carbon\Carbon::parse($freeUntil));

        return $hasFreeTrialAccess || (bool) $this->activeEquipmentSubscription;
    }

    public function bookmarkedTenders()
    {
        return $this->belongsToMany(Tender::class, 'tender_bookmarks');
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    /**
     * المسمى الرسمي للتصنيف (درجة أولى، درجة ثانية...) — يقبل الحرف أو المسمى نفسه.
     */
    public function getClassificationLabelAttribute(): ?string
    {
        if (! $this->classification) {
            return null;
        }

        return self::CLASSIFICATION_LABELS[$this->classification]
            ?? \App\Support\ContractorLookups::specialtyGradeLabels()[$this->classification]
            ?? $this->classification;
    }

    /**
     * رمز أعلى درجة بين التخصصات (الأقل level بـ contractor_grades)، أو null لو لا تخصصات أو
     * فيها درجة غير معروفة (نفس قاعدة MembershipFeeCalculator: لا تخمين).
     */
    public function deriveOverallClassification(): ?string
    {
        $levels = \App\Support\ContractorLookups::gradeLevels();
        $best = null;

        foreach ($this->specialties ?? [] as $spec) {
            $code = $spec['classification'] ?? '';
            if (! isset($levels[$code])) {
                return null;
            }
            if ($best === null || $levels[$code] < $levels[$best]) {
                $best = $code;
            }
        }

        return $best;
    }

    /**
     * الحقول المطلوبة لـ "اكتمال الملف" — نفس الحقول المعلّمة بنجمة بفورم المقاول بلوحة
     * التحكم (مؤشر "اكتمال الملف %")، حتى ما تقول اللوحة 100% والتطبيق يرفض طلب الشهادة.
     * خارج القائمة عن قصد (قرار المالك): رقم الهاتف، الشعار، اسم صاحب المنشأة، اسم المفوض
     * بالتوقيع، رأس المال، الشكل القانوني، تاريخ التسجيل، غايات الشركة.
     */
    private const REQUIRED_PROFILE_FIELDS = [
        'address'           => 'العنوان التفصيلي',
        'license_number'    => 'رقم رخصة البلدية',
        'established_date'  => 'تاريخ التأسيس',
    ];

    /**
     * الاسم الرسمي لكل مستند — مصدر واحد لعنوان حقل الرفع ولاسم المرفق عند المعاينة
     * ولرسائل التحقق وقائمة "المستندات الناقصة" بالتطبيق. كانت هذه الأسماء مكرّرة
     * بصيغ مختلفة في كل مكان ("كتاب البنك" / "تعامل البنك" / "شهادة تعامل بنكي")،
     * فلا يعرف الأدمن أن المرفق المعروض هو نفسه الحقل الذي رفعه. نسختها بالواجهة:
     * resources/ts/utils/contractorDocuments.ts — أي تعديل هنا يُعدَّل هناك أيضاً.
     */
    public const DOCUMENT_LABELS = [
        'cr_file'                       => 'السجل التجاري',
        'id_file'                       => 'صورة الهوية الشخصية للمفوض',
        'company_register'              => 'مستخرج عن سجل الشركة',
        'municipal_license'             => 'رخصة المهن (الحرف) سارية المفعول',
        'bank_dealing_letter'           => 'شهادة تعامل للشركة مع بنك',
        'articles_of_association'       => 'عقد تأسيس الشركة',
        'internal_bylaws'               => 'النظام الداخلي',
        'lease_or_ownership_contract'   => 'عقد الإيجار أو الملكية لمقر الشركة',
        'partners_ids'                  => 'صور هويات الشركاء',
        'authorization_letter'          => 'كتاب تفويض المعتمد بالتوقيع',
        'company_approval_letter'       => 'كتاب من الشركة بالموافقة على الانتساب',
        'full_time_engineer_certificate'=> 'شهادة مهندس متفرغ',
        'accountant_certificate_or_contract' => 'شهادة تفرغ محاسب من نقابة المحاسبين / أو عقد مع مكتب محاسبين معتمد',
        'secretary_contract'            => 'عقد سكرتير',
        'authorized_signature'          => 'كتاب اعتماد التوقيع',
    ];

    /** المستندات المطلوبة لاكتمال الملف (بترتيب نموذج التسجيل) — أسماؤها من DOCUMENT_LABELS. */
    private const REQUIRED_PROFILE_FILES = [
        'cr_file', 'company_register', 'municipal_license', 'bank_dealing_letter',
        'articles_of_association', 'internal_bylaws', 'lease_or_ownership_contract',
        'partners_ids', 'authorization_letter', 'company_approval_letter',
        'full_time_engineer_certificate', 'accountant_certificate_or_contract', 'secretary_contract',
    ];

    /** أسماء الحقول والملفات الناقصة لإكمال الملف التعريفي (فارغة يعني الملف مكتمل). */
    public function getMissingProfileFieldsAttribute(): array
    {
        $missing = [];

        foreach (self::REQUIRED_PROFILE_FIELDS as $field => $label) {
            if (empty($this->$field)) {
                $missing[] = $label;
            }
        }

        if (empty($this->governorate_id) && empty($this->city_id) && empty($this->city)) {
            $missing[] = 'المحافظة / المدينة';
        }

        foreach (self::REQUIRED_PROFILE_FILES as $field) {
            if (empty($this->$field)) {
                $missing[] = self::DOCUMENT_LABELS[$field];
            }
        }

        return $missing;
    }

    public function getProfileDataCompleteAttribute(): bool
    {
        return count($this->missing_profile_fields) === 0;
    }

    /** جوال المفوض بيتخزن بصيغة موحّدة (05XXXXXXXX) — لأنه صار معرّف دخول للتطبيق. */
    public function setAuthorizedPersonPhoneAttribute($value): void
    {
        $this->attributes['authorized_person_phone'] = \App\Support\PhoneNumber::normalize($value);
    }

    /**
     * رقم الجوال اللي بنبعت عليه رموز التحقق: جوال المفوض بالتوقيع أولاً (هو الرقم اللي بتعدّله
     * اللوحة)، وإلا جوال الحساب القديم — خانته انشالت من الفورم وبتضل بس عند المقاولين القدامى.
     */
    public function getSmsPhoneAttribute(): ?string
    {
        return $this->authorized_person_phone ?: $this->phone;
    }

    /**
     * مقاول التسجيل/استعادة كلمة السر برقم جواله — الرقم المُدخل لازم يكون نفس الرقم اللي بيوصله
     * الرمز (sms_phone): جوال الحساب القديم لمقاول ما إله جوال مفوض، وإلا جوال المفوض بالتوقيع
     * بشرط يكون المفوض لشركة وحدة بس، حتى ما نبعت الرمز لشركة غلط.
     */
    public static function findByRegistrationPhone(string $phone): ?self
    {
        $phone = trim($phone);
        if ($phone === '') {
            return null;
        }

        $contractor = self::whereIn('phone', self::accountPhoneForms($phone))
            ->where(fn ($q) => $q->whereNull('authorized_person_phone')->orWhere('authorized_person_phone', ''))
            ->first();
        if ($contractor) {
            return $contractor;
        }

        $normalized = \App\Support\PhoneNumber::normalize($phone);
        if (! $normalized) {
            return null;
        }

        $candidates = self::where('authorized_person_phone', $normalized)
            ->limit(2)
            ->get();

        return $candidates->count() === 1 ? $candidates->first() : null;
    }

    /**
     * المقاولين اللي ممكن يدخلوا برقم الجوال هاد: جوال الحساب أو جوال المفوض بالتوقيع، نفس
     * اللي بتدوّر فيه استعادة كلمة السر — وإلا بيقدر يسترجع كلمة السر برقم ما بيقدر يدخل فيه.
     */
    public static function loginPhoneCandidates(string $phone)
    {
        $normalized = \App\Support\PhoneNumber::normalize($phone);

        return self::where(function ($q) use ($phone, $normalized) {
            $q->whereIn('phone', self::accountPhoneForms($phone));
            if ($normalized) {
                $q->orWhere('authorized_person_phone', $normalized);
            }
        })->get();
    }

    /**
     * جوال الحساب (contractors.phone) مش موحَّد الصيغة — قديماً 592860416 وحديثاً 0592860416 —
     * فبنطابق المُدخل بكل صيغه: كما كُتب، والموحَّد، وبدون الصفر.
     *
     * @return string[]
     */
    private static function accountPhoneForms(string $phone): array
    {
        $normalized = (string) \App\Support\PhoneNumber::normalize($phone);

        return array_values(array_unique(array_filter([
            trim($phone),
            $normalized,
            ltrim($normalized, '0'),
        ])));
    }

    /** فتح حساب على التطبيق = أكمل التحقق من الهوية وضبط كلمة مرور (نفس شرط تسجيل الدخول). */
    public function getHasAppAccountAttribute(): bool
    {
        return (bool) $this->password && (bool) $this->phone_verified_at;
    }

    /**
     * يحفظ نوع جهاز التطبيق (app_platform) من الطلب الحالي — راجع AppPlatform::detect.
     * الإشارة الصريحة (device_name/platform) بتغيّر القيمة دايماً (المقاول ممكن يغيّر جواله)،
     * أما تخمين User-Agent فبيعبّي الفاضي بس. saveQuietly لأنه مش تعديل بيانات من المقاول.
     */
    public function recordAppPlatform(\Illuminate\Http\Request $request): void
    {
        [$platform, $explicit] = \App\Support\AppPlatform::detect($request);

        if ($platform && ($explicit || ! $this->app_platform) && $platform !== $this->app_platform) {
            $this->forceFill(['app_platform' => $platform])->saveQuietly();
        }
    }

    /**
     * توليد رقم العضوية التالي بالهيكلية الجديدة (928_g فما فوق).
     * مصدر واحد يستخدمه الأدمن وأمر إنشاء اليوزر الاختباري.
     */
    public static function nextMembershipNumber(): string
    {
        $suffix = \App\Rules\MembershipNumber::NEW_SUFFIX;
        $maxNum = \App\Rules\MembershipNumber::OLD_MAX;

        self::withTrashed()
            ->where('membership_number', 'like', '%' . $suffix)
            ->pluck('membership_number')
            ->each(function ($number) use (&$maxNum, $suffix) {
                if (preg_match('/^([0-9]+)' . $suffix . '$/', $number, $matches)) {
                    $maxNum = max($maxNum, (int) $matches[1]);
                }
            });

        return ($maxNum + 1) . $suffix;
    }

    /** المقاولين الحقيقيين بس — بدون الحسابات التجريبية (للإحصائيات والتقارير). */
    public function scopeReal($query)
    {
        return $query->where($this->qualifyColumn('is_test'), false);
    }

    /**
     * رقم الحساب التجريبي التالي: T1، T2... — برا تسلسل المقاولين ({n}_g) فما بيحجز رقم مقاول
     * حقيقي. المحذوفين (T3_deleted_12) محسوبين حتى ما يرجع رقم مستخدم سابقاً.
     */
    public static function nextTestMembershipNumber(): string
    {
        $prefix = \App\Rules\MembershipNumber::TEST_PREFIX;

        $max = self::withTrashed()
            ->where('membership_number', 'like', $prefix . '%')
            ->pluck('membership_number')
            ->map(fn ($n) => preg_match('/^' . $prefix . '([0-9]+)/', $n, $m) ? (int) $m[1] : 0)
            ->max() ?? 0;

        return $prefix . ($max + 1);
    }

    /**
     * هل المقاول مؤهل لتسجيل الدخول؟
     * مصدر واحد لشروط الحظر — أي تغيير مستقبلي يحصل هنا فقط.
     *
     * @return array{eligible: bool, reason: ?string, error_key: ?string, http_code: ?int}
     */
    public function loginEligibility(): array
    {
        if ($this->is_frozen) {
            return [
                'eligible'  => false,
                'reason'    => \App\Support\ApiMessages::ACCOUNT_FROZEN,
                'error_key' => 'account_frozen',
                'http_code' => 403,
            ];
        }

        if (! $this->phone_verified_at) {
            return [
                'eligible'  => false,
                'reason'    => \App\Support\ApiMessages::PHONE_NOT_VERIFIED,
                'error_key' => 'phone_not_verified',
                'http_code' => 403,
            ];
        }

        return ['eligible' => true, 'reason' => null, 'error_key' => null, 'http_code' => null];
    }

    /**
     * يسمح بتسجيل الدخول بالبريد الإلكتروني أو رقم الهاتف.
     */
    public function findForPassport(string $identifier): ?self
    {
        return self::where('email', $identifier)
            ->orWhere('phone', $identifier)
            ->first();
    }
}
